<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Restore;

use Ahmednour\StreamBackup\Contracts\DumpParser;
use Ahmednour\StreamBackup\Exceptions\InvalidBackupException;
use Ahmednour\StreamBackup\Exceptions\TableNotFoundException;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Streaming mysqldump SQL parser.
 *
 * Fed decompressed SQL incrementally, chunk by chunk, as it arrives from the
 * decompressor — it is never handed the full dump at once. It splits each
 * chunk into lines and extracts complete table blocks (DROP, CREATE, INSERT,
 * LOCK/UNLOCK) for the requested tables.
 *
 * Design constraints:
 * - O(1) memory per line — never loads the full dump into memory.
 * - Each extracted table block is written to a php://temp stream that
 *   auto-spills to disk after 2 MB, bounding RAM even for huge tables.
 * - Single pass through the stream: no seeking or re-reading. Only the
 *   requested tables' data is retained, but every table's buffer stays open
 *   until finish(), so temporary disk use is about the uncompressed size of
 *   those tables (the whole dump on a full restore).
 *
 * mysqldump boundary markers detected:
 *   -- Table structure for table `xxx`   ← start of DDL block
 *   -- Dumping data for table `xxx`      ← start of DML block
 *   -- Table structure for table `yyy`   ← end of current table, start of next
 *
 * View, routine and event sections belong to no table. mysqldump writes them
 * between and after the table sections, so without their own markers they
 * would leak into whichever table came before them. A full restore collects
 * them, in dump order, under POST_TABLES_KEY; a selective restore drops them,
 * so restoring one table never replaces a live view or routine. Triggers stay
 * with their table.
 */
final class SqlDumpParser implements DumpParser
{
    /**
     * Key of the block holding the view, routine and event sections in the
     * map returned by finish(). Only present on a full restore of a dump that
     * has such sections. It is not a table: TableRestorer runs it after every
     * table has been restored.
     */
    public const POST_TABLES_KEY = '__sbr_post_tables__';

    /**
     * Regex matching the mysqldump "Table structure" comment.
     * Captures the table name (with or without backtick quoting).
     */
    private const TABLE_STRUCTURE_PATTERN = '/^-- Table structure for table `?([^`]+)`?\s*$/';

    /**
     * Regex matching the mysqldump "Dumping data" comment.
     */
    private const TABLE_DATA_PATTERN = '/^-- Dumping data for table `?([^`]+)`?\s*$/';

    /**
     * Regex matching the start of a section that belongs to no table: views
     * (the placeholder and the final definition), routines and events.
     */
    private const OTHER_SECTION_PATTERN = '/^-- (?:Temporary (?:view|table) structure for view|Final view structure for view|Dumping (?:routines|events) for database) /';

    /**
     * Regex matching the dump header's `SET TIME_ZONE='+00:00'`, which
     * mysqldump writes unless it ran with --skip-tz-utc.
     */
    private const TIME_ZONE_PATTERN = '/\bSET\s+TIME_ZONE\s*=\s*\'([A-Za-z0-9_+:\/\-]+)\'/i';

    /**
     * Regex matching a `CONSTRAINT ... FOREIGN KEY (...) REFERENCES parent`
     * clause inside a CREATE TABLE statement. Captures the referenced
     * (parent) table name, with or without backtick quoting.
     */
    private const FOREIGN_KEY_PATTERN = '/FOREIGN\s+KEY\s*\([^)]*\)\s*REFERENCES\s+`?([A-Za-z0-9_]+)`?/i';

    /**
     * Max memory (bytes) for php://temp buffers before spilling to disk.
     * 2 MB keeps RAM bounded while avoiding unnecessary disk I/O for
     * small tables.
     */
    private const TEMP_MAX_MEMORY = 2 * 1024 * 1024;

    private readonly bool $selectAll;

    /** @var array<string, int> */
    private readonly array $requestedLookup;

    /** @var array<string, resource> Table name => php://temp resource */
    private array $buffers = [];

    /** The table we're currently capturing (null = skip). */
    private ?string $currentTable = null;

    /**
     * The table whose CREATE TABLE section is currently streaming past,
     * regardless of whether it is being captured into a buffer. Unlike
     * $currentTable, this is set for EVERY table (including ones excluded
     * from a selective restore) so getForeignKeys() can see an FK declared
     * by a table the restore is NOT touching — e.g. a live child table that
     * references a table the caller IS restoring. TableRestorer's boundary
     * guard needs that edge to detect the cross-boundary relationship even
     * when information_schema has no row for it yet (a brand-new table on a
     * fresh target).
     */
    private ?string $fkScanTable = null;

    /** Whether we are still in the dump header, before the first section. */
    private bool $inHeader = true;

    /** Session time zone set by the dump header, if any. */
    private ?string $dumpTimeZone = null;

    /** Whether we found at least one table marker so far. */
    private bool $foundAnyTable = false;

    /** Bytes fed so far that don't yet form a complete line. */
    private string $pending = '';

    private bool $finished = false;

    /**
     * FK [parent, child] edges parsed directly out of every CREATE TABLE
     * statement seen while feeding this parser — including tables excluded
     * from a selective restore, not only ones captured into a buffer.
     * Populated regardless of whether either endpoint is one of the
     * requested tables; consumers filter edges down to their own set
     * (TableRestorer::filterEdgesToTableSet() for dependency ordering,
     * TableRestorer::findForeignKeyBoundaryViolations() for the
     * cross-boundary safety guard).
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private array $foreignKeys = [];

    /**
     * @param string[] $tables Tables to extract (empty = all tables)
     */
    public function __construct(array $tables = [])
    {
        $this->selectAll = $tables === [];
        $this->requestedLookup = array_flip(array_map('trim', $tables));
    }

    /**
     * Feed the next chunk of decompressed SQL as it streams in.
     *
     * Complete lines are routed immediately into the matching table's
     * bounded buffer; any trailing partial line is held until the next
     * call. Only requested-table data is ever retained.
     */
    public function feed(string $chunk): void
    {
        if ($chunk === '') {
            return;
        }

        $this->pending .= $chunk;

        while (($pos = strpos($this->pending, "\n")) !== false) {
            $line = substr($this->pending, 0, $pos + 1);
            $this->pending = substr($this->pending, $pos + 1);
            $this->processLine($line);
        }
    }

    /**
     * Finalize parsing once the source stream has ended: flush any trailing
     * partial line, validate the result, and return the extracted table
     * blocks rewound and ready for reading. A full restore may also contain
     * a POST_TABLES_KEY block.
     *
     * @return array<string, resource> Map of table_name => php://temp stream
     *                                 containing the full SQL block for that table
     *
     * @throws TableNotFoundException  If any requested table is not found in the dump
     * @throws InvalidBackupException  If the stream is not valid mysqldump output
     */
    public function finish(): array
    {
        if ($this->finished) {
            throw new LogicException('SqlDumpParser::finish() has already been called.');
        }
        $this->finished = true;

        if ($this->pending !== '') {
            $this->processLine($this->pending);
            $this->pending = '';
        }

        if (! $this->foundAnyTable) {
            $this->closeBuffers();

            throw new InvalidBackupException(
                'No table markers found in the backup file. '
                . 'The file may be corrupt or not a valid mysqldump output.'
            );
        }

        if (! $this->selectAll) {
            $found   = array_keys($this->buffers);
            $missing = array_diff(array_keys($this->requestedLookup), $found);

            if ($missing !== []) {
                $this->closeBuffers();

                throw new TableNotFoundException(sprintf(
                    'The following tables were not found in the backup: %s',
                    implode(', ', array_map(fn (string $t) => "`{$t}`", $missing)),
                ));
            }
        }

        foreach ($this->buffers as $buf) {
            rewind($buf);
        }

        return $this->buffers;
    }

    /**
     * Process a single line (including its trailing newline, if any),
     * routing it into the currently-active table buffer.
     */
    private function processLine(string $line): void
    {
        $trimmedLine = rtrim($line, "\r\n");

        // Detect "Table structure for table `xxx`" markers.
        if (preg_match(self::TABLE_STRUCTURE_PATTERN, $trimmedLine, $matches) === 1) {
            $tableName = $matches[1];
            $this->foundAnyTable = true;
            $this->inHeader = false;
            $this->fkScanTable = $tableName;

            if ($this->selectAll || isset($this->requestedLookup[$tableName])) {
                $this->currentTable = $tableName;

                if (! isset($this->buffers[$tableName])) {
                    $this->buffers[$tableName] = fopen('php://temp/maxmemory:' . self::TEMP_MAX_MEMORY, 'r+b');
                    Log::info("[Restore] Found table `{$tableName}` in backup.");
                }
            } else {
                $this->currentTable = null;
            }

            // Write the marker line itself to the buffer if capturing.
            if ($this->currentTable !== null && isset($this->buffers[$this->currentTable])) {
                fwrite($this->buffers[$this->currentTable], $line);
            }

            return;
        }

        // Detect view, routine and event sections, which end the current table.
        if (preg_match(self::OTHER_SECTION_PATTERN, $trimmedLine) === 1) {
            $this->inHeader = false;
            $this->fkScanTable = null;
            $this->currentTable = $this->selectAll ? self::POST_TABLES_KEY : null;

            if ($this->selectAll && ! isset($this->buffers[self::POST_TABLES_KEY])) {
                $this->buffers[self::POST_TABLES_KEY] = fopen('php://temp/maxmemory:' . self::TEMP_MAX_MEMORY, 'r+b');
            }
        }

        if ($this->inHeader && preg_match(self::TIME_ZONE_PATTERN, $trimmedLine, $matches) === 1) {
            $this->dumpTimeZone = $matches[1];
        }

        // Detect "Dumping data for table `xxx`" markers.
        if (preg_match(self::TABLE_DATA_PATTERN, $trimmedLine, $matches) === 1) {
            $tableName = $matches[1];

            if ($this->selectAll || isset($this->requestedLookup[$tableName])) {
                $this->currentTable = $tableName;

                // Ensure buffer exists (in case data section appears without structure).
                if (! isset($this->buffers[$tableName])) {
                    $this->buffers[$tableName] = fopen('php://temp/maxmemory:' . self::TEMP_MAX_MEMORY, 'r+b');
                }
            } else {
                $this->currentTable = null;
            }
        }

        // Capture FK edges straight out of the CREATE TABLE text, for EVERY
        // table (not only ones being captured into a buffer) — see
        // $fkScanTable's docblock for why a skipped table's own FK
        // declaration still matters.
        if ($this->fkScanTable !== null && preg_match(self::FOREIGN_KEY_PATTERN, $line, $fkMatches) === 1) {
            $this->foreignKeys[] = [$fkMatches[1], $this->fkScanTable];
        }

        // Write the current line to the active table's buffer.
        if ($this->currentTable !== null && isset($this->buffers[$this->currentTable])) {
            fwrite($this->buffers[$this->currentTable], $line);
        }
    }

    private function closeBuffers(): void
    {
        foreach ($this->buffers as $buf) {
            if (is_resource($buf)) {
                fclose($buf);
            }
        }
    }

    /**
     * The session time zone the dump's TIMESTAMP values are written in, as
     * set by its header ('+00:00' for a default mysqldump). Null when the
     * header sets none, i.e. the dump was taken with --skip-tz-utc and its
     * values are in the source server's own time zone.
     */
    public function dumpTimeZone(): ?string
    {
        return $this->dumpTimeZone;
    }

    /**
     * FK [parent, child] edges parsed directly out of every CREATE TABLE
     * statement seen while feeding this parser, whether or not that table
     * was captured into a buffer.
     *
     * Unlike information_schema (which only knows about constraints that
     * already exist on the target), this reflects the dump's OWN declared
     * FKs — including a table the dump is introducing for the first time, so
     * TableRestorer's dependency sort can still order it after its parent,
     * and a table excluded from a selective restore whose FK still crosses
     * into the requested set, so TableRestorer's boundary guard can catch it.
     *
     * @return array<int, array{0: string, 1: string}> list of [parent, child]
     */
    public function getForeignKeys(): array
    {
        return $this->foreignKeys;
    }
}
