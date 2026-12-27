<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Restore;

use Ahmednour\StreamBackup\Contracts\DumpRestorer;
use Ahmednour\StreamBackup\DTOs\RestoreResult;
use Ahmednour\StreamBackup\Exceptions\PipelineCancelledException;
use Ahmednour\StreamBackup\Exceptions\RestoreFailedException;
use Ahmednour\StreamBackup\Support\RestoreCancellation;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Executes parsed table SQL blocks against a database connection.
 *
 * ROLLBACK GUARANTEE (shadow tables)
 * ----------------------------------
 * MySQL/InnoDB implicitly commits on DDL (DROP/CREATE/ALTER/TRUNCATE), so a
 * plain DB transaction CANNOT roll back a restore that contains structure
 * changes — the previous implementation's beginTransaction()/rollBack() was a
 * false promise for the default path (structure + data).
 *
 * Instead, each table being restored that already exists in the target
 * database is renamed aside to a `_sbr_*` "shadow" name BEFORE its dump block
 * runs; the dump's own DROP/CREATE/INSERT then execute unmodified against the
 * real table name. On any failure, `rollbackShadows()` drops the partially
 * created new table and renames the shadow back, restoring the original —
 * across all tables processed so far. This gives real cross-table rollback
 * for the DDL path.
 *
 * VISIBILITY TRADE-OFF (not a single atomic swap)
 * -----------------------------------------------
 * Unlike a build-into-shadows-then-swap design, each table goes live under
 * its real name as soon as its own loop iteration finishes. Live traffic
 * during a long restore can therefore observe a half-old/half-new database
 * (e.g. an already-restored `orders` referencing a not-yet-restored
 * `customers`). This is the accepted cost of the simpler, no-SQL-rewrite
 * mechanism; restore against a database with no live traffic if you need
 * snapshot visibility.
 *
 * FK CAVEAT + DEPENDENCY ORDERING
 * -------------------------------
 * InnoDB auto-updates a child table's FK metadata to follow a RENAME TABLE of
 * the parent. The shadow-table mechanism is only safe if every FK PARENT is
 * renamed-aside + recreated BEFORE any child that references it: otherwise
 * the parent's later rename repoints the already-created child's fresh FK to
 * the `_sbr_*` shadow, which is dropped at the end → permanently orphaned FK
 * metadata.
 *
 * mysqldump emits tables alphabetically, which does NOT match FK-dependency
 * order in general (child tables often sort before their parents). So before
 * the restore loop the table blocks are topologically sorted parents-first,
 * driven by two merged edge sources: the existing schema's
 * information_schema.referential_constraints, AND FK declarations parsed
 * directly out of the dump's own CREATE TABLE statements (SqlDumpParser's
 * getForeignKeys(), passed in as $dumpFkEdges). The second source is what
 * makes a table newly introduced by this restore order correctly: it has no
 * constraint row on the target yet, so information_schema alone can't see
 * it, but its FK is right there in the CREATE TABLE text. Dump order is
 * preserved for tables with no FK relationship in either source.
 *
 * NAMED CONSTRAINT COLLISION (own shadow vs. own fresh table)
 * -------------------------------------------------------------
 * A RENAME TABLE does not rename the constraints defined ON the renamed
 * table — a table's own named foreign keys keep their exact names once it
 * becomes a `_sbr_*` shadow. mysqldump reproduces constraint names verbatim,
 * so the dump's CREATE TABLE for that SAME table is about to declare a
 * constraint with the identical name its own shadow still carries. MySQL
 * enforces FK constraint name uniqueness per SCHEMA, not per table, so the
 * CREATE fails with "Duplicate foreign key constraint name" (error 1826) —
 * the shadow's own past self blocks its replacement. Before executing a
 * table's dump block, `detachOutboundForeignKeys()` renames the shadow's own
 * outbound FK constraints to collision-free temporary names (captured via
 * information_schema, then DROP FOREIGN KEY + ADD CONSTRAINT); on rollback,
 * `reattachOutboundForeignKeys()` restores the original names before the
 * shadow is renamed back. A shadow that is instead dropped (clean success)
 * simply takes its temp-named constraints with it — no restoration needed.
 *
 * TRIGGERS (own shadow vs. own fresh table)
 * -----------------------------------------
 * Trigger names are unique per schema too, and a RENAME TABLE carries a
 * table's triggers along, so the dump's CREATE TRIGGER would fail with error
 * 1359 against the shadow's copy. Triggers cannot be renamed, so
 * `detachTriggers()` saves each definition and drops the trigger before the
 * table is renamed aside, and a rollback recreates them once every table is
 * back under its own name.
 *
 * CHECK CONSTRAINTS (own shadow vs. own fresh table)
 * --------------------------------------------------
 * On MySQL 8.0.16 and later their names are unique per schema as well, so the
 * dump's CREATE TABLE would fail with error 3822 against the shadow's copy.
 * `detachCheckConstraints()` drops them from the shadow, and a rollback adds
 * them back. MariaDB scopes these names to the table, so nothing is done there.
 *
 * SESSION STATE
 * -------------
 * mysqldump's header sets the session state its data depends on, but the
 * parser only keeps table sections. The restore therefore sets it itself:
 * NO_AUTO_VALUE_ON_ZERO as the only sql_mode (a row with id 0 keeps its id,
 * zero-date defaults are accepted) and the header's time zone, if it had one
 * (TIMESTAMP values are dumped in UTC). Both are put back afterwards.
 *
 * VIEWS, ROUTINES AND EVENTS
 * --------------------------
 * These arrive in one block (SqlDumpParser::POST_TABLES_KEY) that runs after
 * every table, because a view needs all of its tables to exist. If that block
 * fails, the tables are rolled back but the views, routines and events it had
 * already replaced are not.
 *
 * SELECTIVE RESTORE FK-BOUNDARY GUARD
 * ------------------------------------
 * A selective restore of a table that is an FK parent of a table NOT
 * included in the restore would repoint the unrestored child's FK to
 * `_sbr_*`, which is dropped on success → permanently orphaned FK metadata.
 * The same risk exists in reverse (a restored child whose FK references an
 * unrestored parent) and for tables that mutually reference each other
 * across the boundary. Rather than attempt to reason about which direction
 * is actually safe under shadow-table replacement, `assertNoForeignKeyBoundaryViolations()`
 * fails fast, before any destructive work, whenever a requested table has
 * ANY foreign-key relationship — as parent or child — with a table outside
 * the restore set. The dependency graph is read from both the live schema
 * (information_schema.referential_constraints) and the dump's own declared
 * FKs (SqlDumpParser::getForeignKeys(), which now covers every table in the
 * dump, not only ones being restored, so a live child excluded from the
 * restore is still visible even on a target where it doesn't exist yet).
 * Disable `restore.atomic_restore` to opt out of shadow tables entirely — the
 * boundary guard still applies, since a plain (non-shadow) selective restore
 * is not immune to the underlying DROP+CREATE re-pointing children's FKs
 * either.
 *
 * SKIP-ON-ERROR INTERACTION
 * -------------------------
 * When `skip_on_error` swallows statements (`skippedCount > 0`) the restore is
 * known-incomplete, so the `_sbr_*` shadows are RETAINED (not dropped) so the
 * last-known-good data survives for manual recovery. Only a fully-clean
 * restore auto-drops the superseded originals.
 *
 * Execution flow:
 *   1. Fail fast if any stale `_sbr_*` shadows exist (a previous crashed
 *      restore) — never silently destroy what could be an original.
 *   2. Disable FK checks (SET FOREIGN_KEY_CHECKS = 0) and set the session
 *      sql_mode and time zone the dump expects.
 *   3. Reorder the table blocks parents-first (FK dependency sort) so every
 *      FK parent is renamed-aside + recreated before any child referencing it.
 *   4. For each table (in dependency order): detach its triggers and rename
 *      the original aside (if atomic_restore + exists), then execute its dump
 *      block via executeBuffer(). Then run the views/routines/events block.
 *   5. On clean success: drop the renamed-aside originals.
 *      On incomplete success (skipped > 0): retain shadows + warn.
 *   6. On any Throwable: rollbackShadows(), then re-throw. A cancelled restore
 *      (withCancellation(), e.g. SIGTERM) takes this path too: it stops before
 *      the next statement and throws PipelineCancelledException.
 *   7. finally: restore the session state, re-enable FK checks + close buffers.
 */
final class TableRestorer implements DumpRestorer
{
    private readonly DefinerStripper $definerStripper;
    private readonly StatementFilter $statementFilter;
    private readonly bool $stripDefiners;
    private readonly bool $skipOnError;
    private readonly bool $shadowTables;

    /** @var array<int, int> */
    private readonly array $skippableCodes;

    private int $skippedCount = 0;

    /**
     * Map of real table name => its rename-aside shadow name, populated only
     * for tables whose original was renamed aside during the current restore.
     *
     * @var array<string, string>
     */
    private array $shadows = [];

    /**
     * Map of real table name => the shadow's own outbound FK constraints
     * (i.e. where the shadow is the FK CHILD) that were renamed to a
     * collision-free temporary name by detachOutboundForeignKeys(), one
     * entry per table whose shadow had at least one such constraint. See
     * that method's docblock for why this is necessary.
     *
     * @var array<string, array<int, array{originalName: string, tempName: string, columns: string[], referencedTable: string, referencedColumns: string[], updateRule: string, deleteRule: string}>>
     */
    private array $detachedForeignKeys = [];

    /**
     * Map of real table name => the triggers dropped from it by
     * detachTriggers(), in the order they must be recreated on rollback.
     *
     * @var array<string, array<int, array{name: string, statement: string, sqlMode: string, collation: string}>>
     */
    private array $detachedTriggers = [];

    /**
     * Map of real table name => the CHECK constraints dropped from its shadow
     * by detachCheckConstraints(), as constraint name => "CHECK (...)" clause.
     *
     * @var array<string, array<string, string>>
     */
    private array $detachedChecks = [];

    /** Session time zone to load the dump in; null leaves the connection's own. */
    private ?string $dumpTimeZone = null;

    private ?RestoreCancellation $cancellation = null;

    public function __construct(Config $config)
    {
        $this->definerStripper = new DefinerStripper();
        $this->statementFilter = new StatementFilter();
        $this->stripDefiners   = (bool) $config->get('stream-backup.restore.strip_definers', true);
        $this->skipOnError     = (bool) $config->get('stream-backup.restore.skip_on_error', true);
        $this->skippableCodes  = array_map('intval', (array) $config->get('stream-backup.restore.skippable_error_codes', [1227]));
        $this->shadowTables   = (bool) $config->get('stream-backup.restore.atomic_restore', true);
    }

    /**
     * A copy of this restorer that loads the dump in the given session time
     * zone (see SqlDumpParser::dumpTimeZone()). Null leaves the connection's
     * time zone alone, which is right for a --skip-tz-utc dump.
     *
     * @throws \InvalidArgumentException If the value can't be a time zone; it
     *                                   ends up inside a SQL statement.
     */
    public function withDumpTimeZone(?string $timeZone): self
    {
        if ($timeZone !== null && preg_match('/\A[A-Za-z0-9_+:\/\-]+\z/', $timeZone) !== 1) {
            throw new \InvalidArgumentException("Invalid dump time zone: '{$timeZone}'.");
        }

        $restorer = clone $this;
        $restorer->dumpTimeZone = $timeZone;

        return $restorer;
    }

    /**
     * A copy of this restorer that stops and rolls back once the cancellation
     * is requested. The statement that is running then is finished first.
     */
    public function withCancellation(RestoreCancellation $cancellation): self
    {
        $restorer = clone $this;
        $restorer->cancellation = $cancellation;

        return $restorer;
    }

    /**
     * @throws PipelineCancelledException
     */
    private function assertNotCancelled(): void
    {
        if ($this->cancellation?->isRequested()) {
            throw new PipelineCancelledException($this->shadowTables
                ? 'Restore cancelled, rolling back.'
                : 'Restore cancelled. Nothing was rolled back, because restore.atomic_restore is off.');
        }
    }

    /**
     * Restore the given table blocks into the target database.
     *
     * @param array<string, resource>              $tableBlocks Map of table_name => php://temp stream,
     *                                              plus an optional SqlDumpParser::POST_TABLES_KEY block
     * @param string                                $connection  Laravel DB connection name
     * @param array<int, array{0: string, 1: string}> $dumpFkEdges FK [parent, child] edges parsed
     *                                              directly out of the dump's own CREATE TABLE
     *                                              statements (see SqlDumpParser::getForeignKeys()),
     *                                              merged with the existing-schema graph so a table
     *                                              newly introduced by this restore still orders
     *                                              after a parent it references.
     * @param bool                                  $selective   True when $tableBlocks represents a
     *                                              caller-requested subset of tables rather than a
     *                                              full restore. Only then is the FK restore-boundary
     *                                              guard run — a full restore has no "outside the
     *                                              set" tables to worry about by definition, and must
     *                                              keep working unchanged.
     * @return RestoreResult
     *
     * @throws RestoreFailedException If any SQL execution fails, if stale
     *                                shadow tables from a previous crashed
     *                                restore are detected, or if a selective
     *                                restore's tables have a foreign-key
     *                                relationship crossing the restore
     *                                boundary.
     * @throws PipelineCancelledException If it was cancelled, see withCancellation().
     */
    public function restore(array $tableBlocks, string $connection, float $startTime, array $dumpFkEdges = [], bool $selective = false): RestoreResult
    {
        $db = DB::connection($connection);
        $totalRows      = 0;
        $tablesRestored = [];
        $currentTable   = null;
        $this->skippedCount = 0;
        $this->shadows      = [];
        $this->detachedForeignKeys = [];
        $this->detachedTriggers    = [];
        $this->detachedChecks      = [];
        $sessionStateSaved = false;
        $runningPostTables = false;

        $postTablesBuffer = $tableBlocks[SqlDumpParser::POST_TABLES_KEY] ?? null;
        unset($tableBlocks[SqlDumpParser::POST_TABLES_KEY]);

        /** @var array<string, bool> $processed table => hadOriginalRenamedAside */
        $processed = [];

        try {
            $driver = $this->driverName($db);

            if ($driver !== 'mysql') {
                throw new RestoreFailedException(
                    'Streaming restore currently targets MySQL only (detected driver: '
                    . ($driver ?? 'unknown')
                    . '). The dump replay, FK-check handling and shadow-table '
                    . 'rollback rely on MySQL-specific SQL.'
                );
            }

            $this->assertNoStaleShadows($db);

            if ($selective) {
                $this->assertNoForeignKeyBoundaryViolations($db, array_keys($tableBlocks), $dumpFkEdges);
            }

            $this->execSql($db, 'SET FOREIGN_KEY_CHECKS = 0');
            Log::info('[Restore] Disabled foreign key checks.');

            $this->execSql($db, 'SET @sbr_tz = @@SESSION.time_zone, @sbr_mode = @@SESSION.sql_mode');
            $sessionStateSaved = true;
            $this->execSql($db, "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
            if ($this->dumpTimeZone !== null) {
                $this->execSql($db, "SET SESSION time_zone = '{$this->dumpTimeZone}'");
            }

            // Restore FK parents before children: mysqldump emits tables
            // alphabetically, which does not match FK-dependency order. If a
            // child is recreated before its parent is renamed aside, the
            // parent's later rename repoints the child's fresh FK to the
            // _sbr_* shadow (dropped at the end) → orphaned FK metadata.
            $tableBlocks = $this->orderTablesByDependency($db, $tableBlocks, $dumpFkEdges);

            foreach ($tableBlocks as $tableName => $buffer) {
                $this->assertNotCancelled();

                $currentTable = $tableName;
                Log::info("[Restore] Restoring table `{$tableName}`...");

                $hadOriginal = false;
                if ($this->shadowTables && $this->tableExists($db, $tableName)) {
                    // Not in $processed yet: if this or the rename fails, the
                    // original is still under its own name and must not be
                    // dropped. rollbackShadows() recreates its triggers.
                    $this->detachTriggers($db, $tableName);
                    $this->renameAside($db, $tableName);
                    $hadOriginal = true;

                    // Recorded before detachOutboundForeignKeys() runs so a
                    // failure there still rolls back this table's rename
                    // (see rollbackShadows()).
                    $processed[$tableName] = $hadOriginal;

                    $this->detachedForeignKeys[$tableName] = $this->detachOutboundForeignKeys(
                        $db,
                        $this->shadows[$tableName],
                    );
                    $this->detachCheckConstraints($db, $tableName, $this->shadows[$tableName]);
                }
                $processed[$tableName] = $hadOriginal;

                $rowsForTable = $this->executeBuffer($db, $buffer, $tableName);
                $totalRows += $rowsForTable;
                $tablesRestored[] = $tableName;

                Log::info("[Restore] Table `{$tableName}` restored ({$rowsForTable} rows affected).");
            }

            if ($postTablesBuffer !== null) {
                $currentTable = null;
                $runningPostTables = true;
                Log::info('[Restore] Restoring views, routines and events...');
                $totalRows += $this->executeBuffer($db, $postTablesBuffer, 'views/routines/events');
                $runningPostTables = false;
            }

            // Success: the renamed-aside originals are now superseded by the
            // freshly-restored tables. Drop them — UNLESS the restore is known
            // to be incomplete (skipped statements), in which case retain the
            // shadows so the last-known-good data survives for manual recovery.
            if ($this->shadows === []) {
                // atomic_restore disabled (or no pre-existing tables) — nothing to clean up.
            } elseif ($this->skippedCount > 0) {
                $retained = array_map(
                    static fn (string $shadow): string => "`{$shadow}`",
                    array_values($this->shadows),
                );
                Log::warning(
                    '[Restore] Restore completed with ' . $this->skippedCount
                    . ' skipped statement(s); retaining rollback shadow tables '
                    . 'for manual inspection: ' . implode(', ', $retained)
                    . ($this->detachedTriggers === [] ? '' : '. Their triggers were dropped; '
                        . 'the definitions are in the "Detached trigger" log entries.')
                    . ($this->detachedChecks === [] ? '' : '. Their CHECK constraints were dropped; '
                        . 'the definitions are in the "Detached CHECK constraints" log entries.')
                );
            } else {
                $this->dropShadows($db, $processed);
            }
        } catch (\Throwable $e) {
            // DDL cannot be rolled back by a DB transaction (MySQL implicitly
            // commits on DROP/CREATE). Rollback is achieved manually by
            // restoring each renamed-aside original and dropping any
            // partially-created new table.
            $this->rollbackShadows($db, $processed);

            if ($e instanceof RestoreFailedException || $e instanceof PipelineCancelledException) {
                throw $e;
            }

            $message = match (true) {
                $runningPostTables     => "Restore failed on views, routines and events: {$e->getMessage()}",
                $currentTable !== null => "Restore failed on table `{$currentTable}`: {$e->getMessage()}",
                default                => "Restore failed: {$e->getMessage()}",
            };

            throw new RestoreFailedException($message, 0, $e);
        } finally {
            // Only once saved: the variables are NULL before that, and MySQL
            // rejects NULL here with error 1231.
            if ($sessionStateSaved) {
                try {
                    $this->execSql($db, 'SET SESSION time_zone = @sbr_tz, SESSION sql_mode = @sbr_mode');
                } catch (\Throwable) {
                    Log::warning('[Restore] Failed to restore the session time zone and sql_mode.');
                }
            }

            try {
                $this->execSql($db, 'SET FOREIGN_KEY_CHECKS = 1');
                Log::info('[Restore] Re-enabled foreign key checks.');
            } catch (\Throwable) {
                Log::warning('[Restore] Failed to re-enable foreign key checks.');
            }

            // Close all php://temp buffers.
            foreach ($tableBlocks as $buffer) {
                if (is_resource($buffer)) {
                    @fclose($buffer);
                }
            }
            if (is_resource($postTablesBuffer)) {
                @fclose($postTablesBuffer);
            }
        }

        $duration = microtime(true) - $startTime;

        if ($this->skippedCount > 0) {
            Log::warning("[Restore] Completed with {$this->skippedCount} skipped statement(s) due to skippable errors.");
        }

        return new RestoreResult(
            tablesRestored:    $tablesRestored,
            totalRowsAffected: $totalRows,
            durationSeconds:   $duration,
            skippedStatements: $this->skippedCount,
        );
    }

    /**
     * Execute SQL statements from a php://temp buffer against the connection.
     *
     * Reads the buffer line-by-line through a {@see DelimiterAwareStatementReader},
     * which tracks the active `DELIMITER`, quoted strings/identifiers, and
     * comments — so stored procedures/functions/triggers/events containing
     * internal semicolons (and their `DELIMITER $$ ... DELIMITER ;` wrapper)
     * restore correctly instead of being chopped at every line-ending `;`.
     *
     * @param ConnectionInterface $db
     * @param resource           $buffer
     * @param string             $tableName
     * @return int Rows affected
     */
    private function executeBuffer(ConnectionInterface $db, $buffer, string $tableName): int
    {
        $totalRows = 0;
        $reader = new DelimiterAwareStatementReader();

        while (($line = fgets($buffer)) !== false) {
            foreach ($reader->feedLine($line) as $statement) {
                $totalRows += $this->executeStatement($db, $statement, $tableName);
            }
        }

        $remaining = $reader->flush();
        if ($remaining !== null) {
            $totalRows += $this->executeStatement($db, $remaining, $tableName);
        }

        return $totalRows;
    }

    /**
     * Execute a single SQL statement, applying DEFINER stripping and the
     * configurable skip-on-error safety net.
     *
     * @param ConnectionInterface $db
     * @param string              $statement
     * @param string              $tableName
     * @return int Rows affected
     */
    private function executeStatement(ConnectionInterface $db, string $statement, string $tableName): int
    {
        $this->assertNotCancelled();

        if ($this->statementFilter->shouldSkip($statement)) {
            return 0;
        }

        if ($this->stripDefiners) {
            $statement = $this->definerStripper->stripDefiner($statement);
        }

        try {
            // Use PDO::exec() directly instead of $db->unprepared() to bypass
            // Laravel's query logging and event system. This avoids two issues:
            //
            // 1. Query listeners that format SQL with sprintf() crash on
            //    statements containing literal '%' characters (URLs, LIKE
            //    patterns, etc.), producing "The arguments array must contain
            //    N items, 0 given" errors.
            //
            // 2. PDO::exec() returns the actual number of affected rows,
            //    whereas unprepared() only returns true/false, giving
            //    inaccurate row counts.
            $pdo = method_exists($db, 'getPdo') ? $db->getPdo() : null;

            if ($pdo !== null) {
                $result = $pdo->exec($statement);

                return $result === false ? 0 : (int) $result;
            }

            return (int) $db->unprepared($statement);
        } catch (\Throwable $e) {
            $code = MySqlErrorExtractor::code($e);

            if ($this->skipOnError && $code !== null && in_array($code, $this->skippableCodes, true)) {
                Log::warning(
                    "[Restore] Skipped statement in `{$tableName}` due to skippable MySQL error (code {$code}): {$e->getMessage()}",
                    ['statement' => mb_substr($statement, 0, 500)]
                );

                $this->skippedCount++;

                return 0;
            }

            throw $e;
        }
    }

    /**
     * Run a raw DDL/admin statement (RENAME/DROP/SET), bypassing Laravel's
     * query logging/events for the same reason as executeStatement() — query
     * listeners that format SQL with sprintf() crash on literal '%'.
     */
    private function execSql(ConnectionInterface $db, string $sql): void
    {
        $pdo = method_exists($db, 'getPdo') ? $db->getPdo() : null;

        if ($pdo !== null) {
            $pdo->exec($sql);
            return;
        }

        $db->unprepared($sql);
    }

    /**
     * Normalised PDO driver name of the connection ('mysql', 'pgsql',
     * 'sqlite', ...) or null if it cannot be determined. Used to gate the
     * MySQL-specific shadow-table logic.
     */
    private function driverName(ConnectionInterface $db): ?string
    {
        $pdo = method_exists($db, 'getPdo') ? $db->getPdo() : null;

        if ($pdo === null) {
            return null;
        }

        $name = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

        return is_string($name) ? $name : null;
    }

    /**
     * Does the given table currently exist in the target database?
     *
     * Uses the WRITE connection ($useReadPdo = false): a read-replica false
     * negative would skip the rename-aside, leaving the dump's DROP TABLE to
     * destroy the original with no shadow to recover.
     */
    private function tableExists(ConnectionInterface $db, string $table): bool
    {
        $row = $db->selectOne(
            'SELECT 1 FROM information_schema.tables '
            . 'WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
            [$table],
            false,
        );

        return $row !== null;
    }

    /**
     * Deterministic, length-bounded shadow table name for a real table.
     *
     * MySQL caps identifiers at 64 chars; when `_sbr_` + the table name would
     * overflow, a stable hash suffix is used so the name is still bounded and
     * collision-free in practice.
     */
    public static function shadowName(string $table): string
    {
        $prefix = '_sbr_';

        if (strlen($prefix . $table) <= 64) {
            return $prefix . $table;
        }

        return $prefix . substr(sha1($table), 0, 16);
    }

    /**
     * Rename the existing original table aside to its shadow name so the
     * dump's DROP/CREATE/INSERT can run against the real name without
     * destroying the original. Records the mapping in $shadows.
     */
    private function renameAside(ConnectionInterface $db, string $table): void
    {
        $shadow = self::shadowName($table);

        $this->execSql($db, "RENAME TABLE `{$table}` TO `{$shadow}`");

        $this->shadows[$table] = $shadow;
    }

    /**
     * Save and drop the triggers of a table that is about to be renamed
     * aside. See the class docblock's "TRIGGERS" section.
     *
     * Every definition is read before anything is dropped, and logged, so it
     * can still be recovered by hand if the process dies mid-restore.
     */
    private function detachTriggers(ConnectionInterface $db, string $table): void
    {
        // ACTION_ORDER: SHOW CREATE TRIGGER does not report FOLLOWS/PRECEDES,
        // so the recreation order is what preserves the firing order.
        $rows = $db->select(
            'SELECT TRIGGER_NAME AS name FROM information_schema.TRIGGERS '
            . 'WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ? '
            . 'ORDER BY ACTION_ORDER, TRIGGER_NAME',
            [$table],
            false,
        );

        $triggers = [];

        foreach ($rows as $row) {
            $name    = self::rowString($row, 'name');
            $created = $db->selectOne('SHOW CREATE TRIGGER ' . self::quoteIdentifier($name), [], false);

            $trigger = [
                'name'      => $name,
                'statement' => self::rowString($created, 'SQL Original Statement'),
                'sqlMode'   => self::rowString($created, 'sql_mode'),
                'collation' => self::rowString($created, 'collation_connection'),
            ];

            if ($trigger['statement'] === '') {
                throw new RestoreFailedException(
                    "Could not read the definition of trigger `{$name}` on table `{$table}`, "
                    . 'so it could not be recreated if the restore had to roll back.'
                );
            }

            $triggers[] = $trigger;
        }

        foreach ($triggers as $trigger) {
            Log::info("[Restore] Detached trigger `{$trigger['name']}` from `{$table}`.", $trigger);
            $this->execSql($db, 'DROP TRIGGER IF EXISTS ' . self::quoteIdentifier($trigger['name']));
            $this->detachedTriggers[$table][] = $trigger;
        }
    }

    /**
     * Recreate the triggers dropped by detachTriggers(), under the sql_mode
     * and collation they were created with. Best-effort per trigger.
     *
     * character_set_client is deliberately left alone: SHOW CREATE TRIGGER
     * returned the text in this connection's character set, so declaring the
     * trigger's original one (e.g. latin1) would garble non-ASCII literals.
     * MySQL moves character_set_connection along with collation_connection.
     */
    private function reattachTriggers(ConnectionInterface $db): void
    {
        foreach ($this->detachedTriggers as $table => $triggers) {
            foreach ($triggers as $trigger) {
                try {
                    $this->execSql($db, 'SET @sbr_trigger_mode = @@SESSION.sql_mode, @sbr_trigger_collation = @@SESSION.collation_connection');
                    try {
                        if ($trigger['collation'] !== '') {
                            $this->execSql($db, "SET SESSION collation_connection = '{$trigger['collation']}'");
                        }
                        $this->execSql($db, "SET SESSION sql_mode = '{$trigger['sqlMode']}'");
                        $this->createTrigger($db, $trigger['statement']);
                    } finally {
                        $this->execSql($db, 'SET SESSION sql_mode = @sbr_trigger_mode, SESSION collation_connection = @sbr_trigger_collation');
                    }
                } catch (\Throwable $triggerError) {
                    Log::error(
                        "[Restore] Rollback could not recreate trigger `{$trigger['name']}` on `{$table}`: "
                        . $triggerError->getMessage(),
                        $trigger,
                    );
                }
            }
        }
    }

    /**
     * Create a trigger with its original definer. If the restore user may not
     * do that (error 1227) and strip_definers is on, create it without one.
     */
    private function createTrigger(ConnectionInterface $db, string $statement): void
    {
        try {
            $this->execSql($db, $statement);
        } catch (\Throwable $e) {
            if (! $this->stripDefiners || MySqlErrorExtractor::code($e) !== 1227) {
                throw $e;
            }

            $this->execSql($db, $this->definerStripper->stripDefiner($statement));
        }
    }

    /**
     * Drop the named CHECK constraints of a shadow table. See the class
     * docblock's "CHECK CONSTRAINTS" section.
     */
    private function detachCheckConstraints(ConnectionInterface $db, string $table, string $shadow): void
    {
        $version = self::rowString($db->selectOne('SELECT VERSION() AS version', [], false), 'version');

        if (stripos($version, 'mariadb') !== false || version_compare($version, '8.0.16', '<')) {
            return;
        }

        $created = $db->selectOne('SHOW CREATE TABLE ' . self::quoteIdentifier($shadow), [], false);

        // One constraint per line; newlines inside string literals are escaped.
        preg_match_all(
            '/^\s*CONSTRAINT `((?:[^`]|``)+)` (CHECK \(.*?),?$/m',
            self::rowString($created, 'Create Table'),
            $matches,
            PREG_SET_ORDER,
        );

        $checks = [];
        foreach ($matches as $match) {
            $name = str_replace('``', '`', $match[1]);

            // RENAME TABLE renames generated names along with the table.
            if (! str_starts_with($name, $shadow . '_chk_')) {
                $checks[$name] = $match[2];
            }
        }

        if ($checks === []) {
            return;
        }

        Log::info("[Restore] Detached CHECK constraints from `{$table}`.", $checks);
        $this->execSql($db, 'ALTER TABLE ' . self::quoteIdentifier($shadow) . ' ' . implode(', ', array_map(
            static fn (int|string $name): string => 'DROP CHECK ' . self::quoteIdentifier((string) $name),
            array_keys($checks),
        )));
        $this->detachedChecks[$table] = $checks;
    }

    /**
     * Add back the CHECK constraints dropped by detachCheckConstraints(), once
     * each table is back under its own name. Best-effort per table: a missing
     * constraint must not keep the original data out of place.
     */
    private function reattachCheckConstraints(ConnectionInterface $db): void
    {
        foreach ($this->detachedChecks as $table => $checks) {
            $clauses = [];
            foreach ($checks as $name => $definition) {
                $clauses[] = 'ADD CONSTRAINT ' . self::quoteIdentifier((string) $name) . ' ' . $definition;
            }

            try {
                $this->execSql($db, 'ALTER TABLE ' . self::quoteIdentifier((string) $table) . ' ' . implode(', ', $clauses));
            } catch (\Throwable $e) {
                Log::error(
                    "[Restore] Rollback could not add the CHECK constraints back to `{$table}`: " . $e->getMessage(),
                    $checks,
                );
            }
        }
    }

    private static function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Rename a shadow's own OUTBOUND foreign-key constraints (i.e. ones
     * where the shadow is the FK CHILD) to collision-free temporary names.
     *
     * mysqldump reproduces a table's named constraints verbatim, so the
     * dump's own CREATE TABLE for this same table is about to declare a
     * constraint with the SAME name the shadow still carries (a RENAME
     * TABLE does not rename the constraints defined on it). MySQL enforces
     * foreign-key constraint name uniqueness per SCHEMA, not per table, so
     * without this the CREATE fails with "Duplicate foreign key constraint
     * name" (error 1826) — the shadow's own past self blocks its
     * replacement. Returns the renamed definitions so
     * reattachOutboundForeignKeys() can restore the original names if this
     * table is later rolled back; a shadow that is instead dropped (clean
     * success) simply takes its temp-named constraints with it.
     *
     * @return array<int, array{originalName: string, tempName: string, columns: string[], referencedTable: string, referencedColumns: string[], updateRule: string, deleteRule: string}>
     */
    private function detachOutboundForeignKeys(ConnectionInterface $db, string $shadowTable): array
    {
        $definitions = $this->fetchOutboundForeignKeyDefinitions($db, $shadowTable);

        if ($definitions === []) {
            return [];
        }

        $renamed = [];

        foreach ($definitions as $originalName => $definition) {
            // PHP turns numeric-string array keys (MariaDB auto-names FKs "1", "2")
            // into ints; restore the string type the constraint name really is.
            $originalName = (string) $originalName;
            $tempName = self::temporaryForeignKeyName($shadowTable, $originalName);

            $this->execSql($db, "ALTER TABLE `{$shadowTable}` DROP FOREIGN KEY `{$originalName}`");
            $this->execSql($db, "ALTER TABLE `{$shadowTable}` ADD CONSTRAINT `{$tempName}` "
                . self::foreignKeyDefinitionSql($definition));

            $renamed[] = array_merge($definition, [
                'originalName' => $originalName,
                'tempName'     => $tempName,
            ]);
        }

        return $renamed;
    }

    /**
     * Reverse of detachOutboundForeignKeys(): restore each temporarily
     * renamed constraint to its original name. Called only while rolling a
     * table back — right before the shadow (still under its shadow name at
     * this point) is renamed back to the real table name.
     *
     * @param array<int, array{originalName: string, tempName: string, columns: string[], referencedTable: string, referencedColumns: string[], updateRule: string, deleteRule: string}> $renamedFks
     */
    private function reattachOutboundForeignKeys(ConnectionInterface $db, string $shadowTable, array $renamedFks): void
    {
        foreach ($renamedFks as $fk) {
            $this->execSql($db, "ALTER TABLE `{$shadowTable}` DROP FOREIGN KEY `{$fk['tempName']}`");
            $this->execSql($db, "ALTER TABLE `{$shadowTable}` ADD CONSTRAINT `{$fk['originalName']}` "
                . self::foreignKeyDefinitionSql($fk));
        }
    }

    /**
     * The shadow's own outbound FK constraints (where it is the FK CHILD),
     * grouped by constraint name so a composite (multi-column) FK is
     * captured as one definition rather than one per column. Sourced from
     * KEY_COLUMN_USAGE + REFERENTIAL_CONSTRAINTS — available on every MySQL
     * version this package targets, unlike newer ALTER TABLE constraint-
     * rename syntax.
     *
     * @return array<string, array{columns: string[], referencedTable: string, referencedColumns: string[], updateRule: string, deleteRule: string}>
     */
    private function fetchOutboundForeignKeyDefinitions(ConnectionInterface $db, string $table): array
    {
        $rows = $db->select(
            'SELECT kcu.CONSTRAINT_NAME AS constraint_name, '
            . 'kcu.COLUMN_NAME AS column_name, '
            . 'kcu.REFERENCED_TABLE_NAME AS referenced_table, '
            . 'kcu.REFERENCED_COLUMN_NAME AS referenced_column, '
            . 'rc.UPDATE_RULE AS update_rule, '
            . 'rc.DELETE_RULE AS delete_rule '
            . 'FROM information_schema.KEY_COLUMN_USAGE kcu '
            . 'JOIN information_schema.REFERENTIAL_CONSTRAINTS rc '
            . '  ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA '
            . '  AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME '
            . '  AND rc.TABLE_NAME = kcu.TABLE_NAME '
            . 'WHERE kcu.CONSTRAINT_SCHEMA = DATABASE() '
            . '  AND kcu.TABLE_NAME = ? '
            . '  AND kcu.REFERENCED_TABLE_NAME IS NOT NULL '
            . 'ORDER BY kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION',
            [$table],
            false,
        );

        $definitions = [];

        foreach ($rows as $row) {
            $name       = self::rowString($row, 'constraint_name');
            $column     = self::rowString($row, 'column_name');
            $refTable   = self::rowString($row, 'referenced_table');
            $refColumn  = self::rowString($row, 'referenced_column');
            $updateRule = self::rowString($row, 'update_rule');
            $deleteRule = self::rowString($row, 'delete_rule');

            if ($name === '' || $column === '' || $refTable === '' || $refColumn === '') {
                continue;
            }

            if (! isset($definitions[$name])) {
                $definitions[$name] = [
                    'columns'           => [],
                    'referencedTable'   => $refTable,
                    'referencedColumns' => [],
                    'updateRule'        => $updateRule !== '' ? $updateRule : 'RESTRICT',
                    'deleteRule'        => $deleteRule !== '' ? $deleteRule : 'RESTRICT',
                ];
            }

            $definitions[$name]['columns'][]           = $column;
            $definitions[$name]['referencedColumns'][] = $refColumn;
        }

        return $definitions;
    }

    /**
     * Read a named column off an information_schema result row, tolerating
     * both stdClass (PDO default fetch mode) and array rows.
     */
    private static function rowString(mixed $row, string $column): string
    {
        if (is_object($row) && isset($row->{$column})) {
            return (string) $row->{$column};
        }

        if (is_array($row) && isset($row[$column])) {
            return (string) $row[$column];
        }

        return '';
    }

    /**
     * Render the "FOREIGN KEY (...) REFERENCES `t` (...) ON DELETE ... ON
     * UPDATE ..." clause for a captured definition, for use in both
     * detachOutboundForeignKeys() and reattachOutboundForeignKeys().
     *
     * @param array{columns: string[], referencedTable: string, referencedColumns: string[], updateRule: string, deleteRule: string} $definition
     */
    private static function foreignKeyDefinitionSql(array $definition): string
    {
        $columns    = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $definition['columns']));
        $refColumns = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $definition['referencedColumns']));

        return sprintf(
            'FOREIGN KEY (%s) REFERENCES `%s` (%s) ON DELETE %s ON UPDATE %s',
            $columns,
            $definition['referencedTable'],
            $refColumns,
            $definition['deleteRule'],
            $definition['updateRule'],
        );
    }

    /**
     * Deterministic, length-bounded temporary constraint name — same
     * rationale as shadowName(): MySQL caps identifiers at 64 chars, and a
     * stable hash keeps this collision-free across the tables in a single
     * restore without needing to track allocated names.
     */
    private static function temporaryForeignKeyName(string $table, string $constraintName): string
    {
        return '_sbr_fk_' . substr(sha1($table . '::' . $constraintName), 0, 16);
    }

    /**
     * Drop the renamed-aside originals now that the fresh tables supersede
     * them. Best-effort per table: a failure leaves a shadow behind (the next
     * restore fail-fasts on it via assertNoStaleShadows) rather than aborting.
     *
     * @param array<string, bool> $processed
     */
    private function dropShadows(ConnectionInterface $db, array $processed): void
    {
        foreach ($processed as $table => $hadOriginal) {
            if (! $hadOriginal || ! isset($this->shadows[$table])) {
                continue;
            }

            $shadow = $this->shadows[$table];

            try {
                $this->execSql($db, "DROP TABLE IF EXISTS `{$shadow}`");
            } catch (\Throwable $dropError) {
                Log::error(
                    "[Restore] Failed to drop shadow `{$shadow}` for `{$table}`: "
                    . $dropError->getMessage()
                );
            }
        }
    }

    /**
     * Manual compensating rollback: for each processed table, drop the
     * partially-created new table and (if it had an original) rename the
     * shadow back to the real name. Processed in reverse order to respect FK
     * dependencies where possible. Each step is best-effort so one failure
     * does not prevent restoring the next original. CHECK constraints and
     * triggers come last: the dump may define one of the same name on a
     * different table, which is only gone once every new table has been dropped.
     *
     * With atomic_restore off there are no originals to put back, so nothing
     * is dropped either: it would only delete tables that restored fine, or a
     * live table the dump had not replaced yet.
     *
     * @param array<string, bool> $processed
     */
    private function rollbackShadows(ConnectionInterface $db, array $processed): void
    {
        if (! $this->shadowTables) {
            return;
        }

        foreach (array_reverse($processed, true) as $table => $hadOriginal) {
            try {
                $this->execSql($db, "DROP TABLE IF EXISTS `{$table}`");

                if ($hadOriginal && isset($this->shadows[$table])) {
                    $shadow = $this->shadows[$table];

                    if (! empty($this->detachedForeignKeys[$table])) {
                        $this->reattachOutboundForeignKeys($db, $shadow, $this->detachedForeignKeys[$table]);
                    }

                    $this->execSql($db, "RENAME TABLE `{$shadow}` TO `{$table}`");
                    Log::warning("[Restore] Rolled back table `{$table}` from shadow `{$shadow}`.");
                } else {
                    Log::warning("[Restore] Dropped partially-created table `{$table}` during rollback.");
                }
            } catch (\Throwable $rollbackError) {
                // Never let one rollback failure block restoring the next
                // original. The original (if any) is still under its _sbr_
                // name for manual recovery; assertNoStaleShadows will surface
                // it on the next restore attempt.
                Log::error(
                    "[Restore] Rollback step failed for `{$table}`: "
                    . $rollbackError->getMessage()
                );
            }
        }

        $this->reattachCheckConstraints($db);
        $this->reattachTriggers($db);
    }

    /**
     * Fail fast if any `_sbr_*` shadow tables already exist in the target
     * database — they indicate a previous restore crashed before cleanup.
     * Never silently drop them: a shadow may hold an original that must be
     * renamed back manually.
     */
    private function assertNoStaleShadows(ConnectionInterface $db): void
    {
        $rows = $db->select(
            'SELECT table_name AS name FROM information_schema.tables '
            . 'WHERE table_schema = DATABASE()',
            [],
            false,
        );

        $stale = [];
        foreach ($rows as $row) {
            $name = is_object($row) && isset($row->name)
                ? (string) $row->name
                : (is_array($row) ? (string) ($row['name'] ?? '') : '');

            if (str_starts_with($name, '_sbr_')) {
                $stale[] = $name;
            }
        }

        if ($stale === []) {
            return;
        }

        throw new RestoreFailedException(
            'A previous restore appears to have crashed and left rollback shadow '
            . 'tables ('
            . implode(', ', array_map(static fn (string $t): string => "`{$t}`", $stale))
            . '). Resolve them manually (rename back to restore originals, or drop '
            . 'if disposable) before starting a new restore.'
        );
    }

    /**
     * Order the table blocks so that every FK parent is restored (renamed
     * aside + recreated) before any child that references it. See the class
     * docblock's "FK CAVEAT + DEPENDENCY ORDERING" section for why this is
     * required for correctness — mysqldump's alphabetical order does not
     * match FK-dependency order in general.
     *
     * The graph is read from the EXISTING schema's
     * information_schema.referential_constraints, merged with FK edges parsed
     * directly out of the dump's own CREATE TABLE statements ($dumpFkEdges) —
     * this second source covers a table newly introduced by this restore,
     * which has no constraint row on the target yet and so would otherwise be
     * invisible to the existing-schema query. Tables with no FK relationship
     * (in either source) keep their dump order.
     *
     * @param array<string, resource>                 $tableBlocks
     * @param array<int, array{0: string, 1: string}> $dumpFkEdges
     * @return array<string, resource>
     */
    private function orderTablesByDependency(ConnectionInterface $db, array $tableBlocks, array $dumpFkEdges = []): array
    {
        $tables = array_values(array_keys($tableBlocks));

        if (count($tables) < 2) {
            return $tableBlocks;
        }

        $edges = array_merge(
            $this->fkEdges($db, $tables),
            self::filterEdgesToTableSet($dumpFkEdges, $tables),
        );

        $ordered = self::orderTables($tables, $edges);

        $result = [];
        foreach ($ordered as $table) {
            if (isset($tableBlocks[$table])) {
                $result[$table] = $tableBlocks[$table];
            }
        }

        return $result;
    }

    /**
     * FK parent→child edges among the tables being restored, as they exist in
     * the target schema right now. Only edges whose BOTH endpoints are in the
     * restore set are returned — a parent outside the set is never renamed
     * aside, so it cannot trigger the rename-follows-FK repointing this
     * ordering exists to prevent.
     *
     * @param string[] $tables
     * @return array<int, array{0: string, 1: string}> list of [parent, child]
     */
    private function fkEdges(ConnectionInterface $db, array $tables): array
    {
        if ($tables === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($tables), '?'));

        $rows = $db->select(
            'SELECT referenced_table_name AS parent, table_name AS child '
            . 'FROM information_schema.referential_constraints '
            . 'WHERE constraint_schema = DATABASE() '
            . "AND referenced_table_name IN ({$placeholders}) "
            . "AND table_name IN ({$placeholders})",
            array_merge($tables, $tables),
            false,
        );

        $edges = [];
        foreach ($rows as $row) {
            $parent = is_object($row) && isset($row->parent) ? (string) $row->parent : '';
            $child  = is_object($row) && isset($row->child) ? (string) $row->child : '';

            if ($parent !== '' && $child !== '') {
                $edges[] = [$parent, $child];
            }
        }

        return $edges;
    }

    /**
     * Fail fast, before any destructive work, if a selective restore's
     * tables have a foreign-key relationship — as parent or child — with a
     * table outside the requested restore set. See the class docblock's
     * "SELECTIVE RESTORE FK-BOUNDARY GUARD" section for the rationale.
     *
     * @param string[]                                 $tables      The restore set (array_keys($tableBlocks)).
     * @param array<int, array{0: string, 1: string}>  $dumpFkEdges FK edges parsed out of the dump (SqlDumpParser::getForeignKeys()).
     *
     * @throws RestoreFailedException If a cross-boundary relationship is found.
     */
    private function assertNoForeignKeyBoundaryViolations(ConnectionInterface $db, array $tables, array $dumpFkEdges): void
    {
        if ($tables === []) {
            return;
        }

        $violations = self::findForeignKeyBoundaryViolations(
            $tables,
            $this->liveForeignKeyEdgesTouching($db, $tables),
            $dumpFkEdges,
        );

        if ($violations === []) {
            return;
        }

        throw new RestoreFailedException(self::formatForeignKeyBoundaryError($tables, $violations));
    }

    /**
     * FK parent→child edges, as they exist in the target schema right now,
     * where AT LEAST ONE endpoint is in $tables — i.e. every live FK that
     * could possibly cross the restore boundary. Unlike fkEdges() (used for
     * dependency ordering), this deliberately does NOT require both
     * endpoints to be in $tables: an edge with exactly one endpoint inside
     * the set is precisely the cross-boundary case the guard is looking for.
     *
     * @param string[] $tables
     * @return array<int, array{0: string, 1: string}> list of [parent, child]
     */
    private function liveForeignKeyEdgesTouching(ConnectionInterface $db, array $tables): array
    {
        $placeholders = implode(',', array_fill(0, count($tables), '?'));

        $rows = $db->select(
            'SELECT referenced_table_name AS parent, table_name AS child '
            . 'FROM information_schema.referential_constraints '
            . 'WHERE constraint_schema = DATABASE() '
            . "AND (referenced_table_name IN ({$placeholders}) OR table_name IN ({$placeholders}))",
            array_merge($tables, $tables),
            false,
        );

        $edges = [];
        foreach ($rows as $row) {
            $parent = is_object($row) && isset($row->parent) ? (string) $row->parent : '';
            $child  = is_object($row) && isset($row->child) ? (string) $row->child : '';

            if ($parent !== '' && $child !== '') {
                $edges[] = [$parent, $child];
            }
        }

        return $edges;
    }

    /**
     * Pure (no DB) core of the FK restore-boundary guard: merges live-schema
     * edges with dump-declared edges and returns the deduplicated [parent,
     * child] pairs that cross the restore boundary — i.e. exactly one
     * endpoint is in $tables. An edge with both endpoints inside the set is
     * dependency-closed (safe); an edge with both endpoints outside is
     * irrelevant to this restore; a self-reference imposes no boundary.
     * Directly unit-testable, same style as orderTables()/filterEdgesToTableSet().
     *
     * @param string[]                                 $tables
     * @param array<int, array{0: string, 1: string}>  $liveEdges
     * @param array<int, array{0: string, 1: string}>  $dumpFkEdges
     * @return array<int, array{0: string, 1: string}> deduplicated [parent, child] violations
     */
    public static function findForeignKeyBoundaryViolations(array $tables, array $liveEdges, array $dumpFkEdges): array
    {
        if ($tables === []) {
            return [];
        }

        $set = array_flip($tables);
        $violations = [];

        foreach (array_merge($liveEdges, $dumpFkEdges) as [$parent, $child]) {
            if ($parent === $child) {
                continue;
            }

            $parentIn = isset($set[$parent]);
            $childIn  = isset($set[$child]);

            if ($parentIn === $childIn) {
                // Both inside (dependency-closed) or both outside (irrelevant).
                continue;
            }

            $violations["{$parent}\0{$child}"] = [$parent, $child];
        }

        return array_values($violations);
    }

    /**
     * Render a clear, actionable error naming every table involved in a
     * cross-boundary FK relationship and which side of it falls outside the
     * requested restore set.
     *
     * @param string[]                                 $tables     The requested restore set.
     * @param array<int, array{0: string, 1: string}>  $violations As returned by findForeignKeyBoundaryViolations().
     */
    private static function formatForeignKeyBoundaryError(array $tables, array $violations): string
    {
        $set = array_flip($tables);
        $lines = [];

        foreach ($violations as [$parent, $child]) {
            $lines[] = isset($set[$parent])
                ? "`{$parent}` (requested) is referenced by a foreign key on `{$child}` (not requested)"
                : "`{$child}` (requested) has a foreign key referencing `{$parent}` (not requested)";
        }

        return sprintf(
            'Selective restore aborted: the requested tables (%s) have a foreign-key '
            . 'relationship crossing the restore boundary: %s. Include the related '
            . 'table(s) in the restore, or remove the foreign key, before retrying. '
            . '(A future version may support automatic dependency closure.)',
            implode(', ', array_map(static fn (string $t): string => "`{$t}`", $tables)),
            implode('; ', $lines),
        );
    }

    /**
     * Restrict a list of [parent, child] edges to those whose BOTH endpoints
     * are in the restore set — same rationale as fkEdges(): a parent outside
     * the set is never renamed aside, so it cannot trigger the
     * rename-follows-FK repointing the dependency sort exists to prevent.
     * Pure (no DB), so it is directly unit-testable.
     *
     * @param array<int, array{0: string, 1: string}> $edges
     * @param string[]                                $tables
     * @return array<int, array{0: string, 1: string}>
     */
    public static function filterEdgesToTableSet(array $edges, array $tables): array
    {
        $set = array_flip($tables);

        return array_values(array_filter(
            $edges,
            static fn (array $edge): bool => isset($set[$edge[0]], $set[$edge[1]]),
        ));
    }

    /**
     * Stable topological sort: parents before children. Pure (no DB), so it is
     * directly unit-testable. Edges are [parent, child] pairs — a child's FK
     * references a parent, so the parent must be restored first. Tables not
     * involved in any edge keep their original order; a cycle (mutual FK)
     * falls back to insertion order rather than deadlocking.
     *
     * @param string[]                                           $tables Ordered table names (dump order).
     * @param array<int, array{0: string, 1: string}> $edges  [parent, child] pairs.
     * @return string[] Tables ordered parents-first, stable on dump order.
     */
    public static function orderTables(array $tables, array $edges): array
    {
        if (count($tables) < 2) {
            return $tables;
        }

        /** @var array<string, array<string, true>> $parentsOf child => [parent => true] */
        $parentsOf = [];
        foreach ($edges as [$parent, $child]) {
            if ($parent === $child) {
                continue; // self-reference imposes no ordering.
            }
            $parentsOf[$child][$parent] = true;
        }

        $emitted   = [];
        $ordered    = [];
        $remaining = array_values($tables);

        while ($remaining !== []) {
            $progress = false;
            foreach ($remaining as $i => $table) {
                $ready = true;
                foreach (array_keys($parentsOf[$table] ?? []) as $parent) {
                    if (! isset($emitted[$parent])) {
                        $ready = false;
                        break;
                    }
                }

                if ($ready) {
                    $ordered[] = $table;
                    $emitted[$table] = true;
                    unset($remaining[$i]);
                    $progress = true;
                }
            }

            $remaining = array_values($remaining);

            if (! $progress) {
                // No table is ready (mutual-FK cycle, or a parent missing
                // from the restore set that fkEdges should have filtered).
                // Emit the rest in dump order rather than deadlocking.
                foreach ($remaining as $table) {
                    $ordered[] = $table;
                }
                break;
            }
        }

        return $ordered;
    }
}
