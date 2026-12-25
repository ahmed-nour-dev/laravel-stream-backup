<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Restore;

use Ahmednour\StreamBackup\Contracts\DumpRestorer;
use Ahmednour\StreamBackup\DTOs\RestoreResult;
use Ahmednour\StreamBackup\Exceptions\RestoreFailedException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Replays PgSqlDumpParser output into a PostgreSQL connection.
 *
 * ROLLBACK MODEL: the whole restore runs in ONE transaction. PostgreSQL DDL is
 * transactional, so a failure at any point (a bad statement, a COPY error, a
 * constraint that no longer holds) rolls back the drops, creates and loaded
 * data together and leaves the target as it was. There are no shadow tables;
 * `restore.atomic_restore` and `restore.skip_on_error` do not apply, because a
 * failed statement aborts a PostgreSQL transaction and cannot be skipped.
 *
 * ORDERING: stage 1 replays every table's pre-data part (CREATE TABLE,
 * sequences, defaults, data); stage 2 adds primary/unique keys, indexes and
 * triggers; stage 3 attaches partition indexes to the parent's index, which
 * makes the parent's index valid; stage 4 adds foreign keys, which need the
 * referenced tables' valid keys from stages 2 and 3. Each stage finishes for all tables before the next begins, so no
 * dependency ordering is needed and cyclic foreign keys work.
 *
 * LOADING DATA: COPY ... FROM stdin cannot go through PDO::exec(). Rows are
 * streamed through PDO's copyFromArray() (pgsqlCopyFromArray() before PHP 8.4)
 * in bounded batches, on the same connection and transaction as everything
 * else. Piping to `psql` would use a second connection and could not join the
 * transaction, which would give up all-or-nothing rollback.
 *
 * FK BOUNDARY GUARD: tables are dropped without CASCADE, and a foreign key
 * crossing the restore set (a restored table referenced by, or referencing, a
 * table that is not being restored) aborts the restore before anything is
 * touched, as in the MySQL restorer.
 *
 * PARTITION BOUNDARY GUARD: the same check runs on pg_inherits. DROP TABLE on
 * a partitioned table drops its partitions without CASCADE, so a partition
 * that is not being restored would be lost; and a partition restored without
 * its parent would come back as a standalone table.
 */
final class PgSqlRestorer implements DumpRestorer
{
    private const COPY_BATCH_ROWS = 1000;

    private const COPY_BATCH_BYTES = 4 * 1024 * 1024;

    public function restore(array $tableBlocks, string $connection, float $startTime, array $dumpFkEdges = [], bool $selective = false): RestoreResult
    {
        $db = DB::connection($connection);

        if ($db->getDriverName() !== 'pgsql') {
            throw new RestoreFailedException(
                'PostgreSQL restore requires a pgsql connection (detected driver: ' . $db->getDriverName() . ').'
            );
        }

        $tables     = array_keys($tableBlocks);
        $totalRows  = 0;
        $current    = null;

        try {
            $this->assertNoForeignKeyBoundaryViolations($db, $tables, $dumpFkEdges);
            $this->assertNoInheritanceBoundaryViolations($db, $tables);

            $db->beginTransaction();

            try {
                foreach ($this->schemasOf($tables) as $schema) {
                    $db->unprepared('CREATE SCHEMA IF NOT EXISTS ' . PgSqlIdentifier::quote($schema));
                }

                if ($tables !== []) {
                    $db->unprepared('DROP TABLE IF EXISTS ' . implode(', ', array_map(
                        [PgSqlIdentifier::class, 'qualifiedFromKey'],
                        $tables,
                    )));
                }

                // Four stages, each across ALL tables before the next starts:
                // tables + data, then primary/unique keys, indexes and
                // triggers, then partition index attachments, then foreign
                // keys (which need the referenced tables' valid keys).
                /** @var array<string, int> $resume stream offset where the next stage continues */
                $resume = [];

                foreach ($tableBlocks as $table => $stream) {
                    $current = $table;
                    rewind($stream);
                    [$rows, $offset] = $this->replay($db, $stream);
                    $totalRows += $rows;
                    if ($offset !== null) {
                        $resume[$table] = $offset;
                    }
                }

                for ($stage = 2; $stage <= 4 && $resume !== []; $stage++) {
                    foreach ($resume as $table => $offset) {
                        $current = $table;
                        fseek($tableBlocks[$table], $offset);
                        [, $next] = $this->replay($db, $tableBlocks[$table]);
                        if ($next === null) {
                            unset($resume[$table]);
                        } else {
                            $resume[$table] = $next;
                        }
                    }
                }

                $db->commit();
            } catch (\Throwable $e) {
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }

                throw $e;
            }
        } catch (RestoreFailedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[Restore] PostgreSQL restore failed and was rolled back: ' . $e->getMessage());

            throw new RestoreFailedException(
                'PostgreSQL restore failed' . ($current !== null ? " while restoring `{$current}`" : '')
                . ' and was rolled back: ' . $e->getMessage(),
                0,
                $e,
            );
        } finally {
            foreach ($tableBlocks as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        return new RestoreResult(
            tablesRestored: $tables,
            totalRowsAffected: $totalRows,
            durationSeconds: microtime(true) - $startTime,
        );
    }

    /**
     * Replay one table's stream from its current position up to the next
     * stage marker (or the end), returning the offset just after the marker.
     *
     * @param  resource $stream
     * @return array{0: int, 1: ?int} [rows copied, offset after the marker, null at end of stream]
     */
    private function replay(Connection $db, $stream): array
    {
        $reader = new PgSqlStatementReader();
        $rows   = 0;

        while (($line = fgets($stream)) !== false) {
            if ($reader->isIdle()) {
                $text = rtrim($line, "\r\n");

                if ($text === PgSqlDumpParser::POST_DATA_MARKER
                    || $text === PgSqlDumpParser::INDEX_ATTACH_MARKER
                    || $text === PgSqlDumpParser::FOREIGN_KEYS_MARKER
                ) {
                    return [$rows, (int) ftell($stream)];
                }

                if (preg_match('/^COPY (.+?) \((.*)\) FROM stdin;$/', $text, $m) === 1) {
                    $rows += $this->copyRows($db, $stream, $m[1], $m[2]);
                    continue;
                }
            }

            foreach ($reader->push($line) as $statement) {
                $this->execute($db, $statement);
            }
        }

        foreach ($reader->finalize() as $statement) {
            $this->execute($db, $statement);
        }

        return [$rows, null];
    }

    private function execute(Connection $db, string $statement): void
    {
        // Ownership and privileges refer to roles that may not exist here.
        if (preg_match('/^(?:GRANT|REVOKE)\b/i', $statement) === 1
            || preg_match('/^ALTER\s+(?:TABLE|SEQUENCE)\s+(?:ONLY\s+)?[^;]*?\sOWNER\s+TO\s/is', $statement) === 1
        ) {
            return;
        }

        // Preamble SETs must not outlive the restore's transaction.
        if (preg_match('/^SET\s+(?!LOCAL\b)/i', $statement) === 1) {
            $statement = 'SET LOCAL ' . substr($statement, 4);
        }

        $db->unprepared($statement);
    }

    /**
     * Stream COPY rows (everything up to the `\.` terminator) into the table.
     *
     * @param  resource $stream
     */
    private function copyRows(Connection $db, $stream, string $table, string $columns): int
    {
        $pdo   = $db->getPdo();
        $batch = [];
        $bytes = 0;
        $total = 0;

        $flush = function () use (&$batch, &$bytes, $pdo, $table, $columns): void {
            if ($batch === []) {
                return;
            }

            // Separator and NULL marker are left at their defaults (tab and \N,
            // which is what COPY text format in pg_dump output uses): the
            // extension interpolates an explicit NULL marker into an E'' literal
            // without escaping it, so passing `\N` would load the text `N`.
            $ok = method_exists($pdo, 'copyFromArray')
                ? $pdo->copyFromArray($table, $batch, fields: $columns)
                : $pdo->pgsqlCopyFromArray($table, $batch, fields: $columns);

            if ($ok === false) {
                throw new RestoreFailedException("COPY into {$table} failed: " . implode(' ', (array) $pdo->errorInfo()));
            }

            $batch = [];
            $bytes = 0;
        };

        while (($line = fgets($stream)) !== false) {
            $row = rtrim($line, "\n");

            if (rtrim($row, "\r") === '\.') {
                break;
            }

            $batch[] = $row;
            $bytes  += strlen($row);
            $total++;

            if (count($batch) >= self::COPY_BATCH_ROWS || $bytes >= self::COPY_BATCH_BYTES) {
                $flush();
            }
        }

        $flush();

        return $total;
    }

    /**
     * @param  string[] $tables
     * @return string[]
     */
    private function schemasOf(array $tables): array
    {
        $schemas = [];
        foreach ($tables as $table) {
            [$schema] = PgSqlIdentifier::splitKey($table);
            if ($schema !== 'public') {
                $schemas[$schema] = $schema;
            }
        }

        return array_values($schemas);
    }

    /**
     * @param string[]                                $tables
     * @param array<int, array{0: string, 1: string}> $dumpFkEdges
     */
    private function assertNoForeignKeyBoundaryViolations(Connection $db, array $tables, array $dumpFkEdges): void
    {
        if ($tables === []) {
            return;
        }

        $violations = TableRestorer::findForeignKeyBoundaryViolations(
            $tables,
            $this->liveForeignKeyEdges($db),
            $dumpFkEdges,
        );

        if ($violations === []) {
            return;
        }

        $set   = array_flip($tables);
        $lines = [];
        foreach ($violations as [$parent, $child]) {
            $lines[] = isset($set[$parent])
                ? "`{$parent}` (restored) is referenced by a foreign key on `{$child}` (not restored)"
                : "`{$child}` (restored) has a foreign key referencing `{$parent}` (not restored)";
        }

        throw new RestoreFailedException(sprintf(
            'Restore aborted: the restored tables (%s) have a foreign-key relationship crossing the restore boundary: %s. '
            . 'Include the related table(s) in the restore, or remove the foreign key, before retrying.',
            implode(', ', array_map(static fn (string $t): string => "`{$t}`", $tables)),
            implode('; ', $lines),
        ));
    }

    /**
     * @return array<int, array{0: string, 1: string}> live [parent, child] edges
     */
    private function liveForeignKeyEdges(Connection $db): array
    {
        $rows = $db->select(
            'SELECT pn.nspname AS parent_schema, p.relname AS parent, cn.nspname AS child_schema, c.relname AS child '
            . 'FROM pg_constraint k '
            . 'JOIN pg_class c ON c.oid = k.conrelid JOIN pg_namespace cn ON cn.oid = c.relnamespace '
            . 'JOIN pg_class p ON p.oid = k.confrelid JOIN pg_namespace pn ON pn.oid = p.relnamespace '
            . "WHERE k.contype = 'f'",
            [],
            false,
        );

        $edges = [];
        foreach ($rows as $row) {
            $edges[] = [
                PgSqlIdentifier::tableKey((string) $row->parent_schema, (string) $row->parent),
                PgSqlIdentifier::tableKey((string) $row->child_schema, (string) $row->child),
            ];
        }

        return $edges;
    }

    /**
     * Only the target's live edges matter: the danger is what DROP TABLE does
     * to partitions that exist there now, not what the dump declares.
     *
     * @param string[] $tables
     */
    private function assertNoInheritanceBoundaryViolations(Connection $db, array $tables): void
    {
        if ($tables === []) {
            return;
        }

        // The check is a pure set-boundary test on [parent, child] pairs.
        $violations = TableRestorer::findForeignKeyBoundaryViolations($tables, $this->liveInheritanceEdges($db), []);

        if ($violations === []) {
            return;
        }

        $set   = array_flip($tables);
        $lines = [];
        foreach ($violations as [$parent, $child]) {
            $lines[] = isset($set[$parent])
                ? "`{$child}` (not restored) is a partition or child table of `{$parent}` (restored)"
                : "`{$child}` (restored) is a partition or child table of `{$parent}` (not restored)";
        }

        throw new RestoreFailedException(sprintf(
            'Restore aborted: the restored tables have a partition or inheritance relationship crossing the restore boundary: %s. '
            . 'Continuing could drop partitions that are not being restored, or detach restored ones from their parent. '
            . 'Restore the parent together with all of its partitions. If a partition is not in the backup, detach it first '
            . '(ALTER TABLE ... DETACH PARTITION, or NO INHERIT for an inherited table) and attach it again after the restore.',
            implode('; ', $lines),
        ));
    }

    /**
     * @return array<int, array{0: string, 1: string}> live [parent, child] edges
     */
    private function liveInheritanceEdges(Connection $db): array
    {
        // pg_inherits also links partitioned indexes; relkind keeps tables only
        // (r: table, p: partitioned table, f: foreign table).
        $rows = $db->select(
            'SELECT pn.nspname AS parent_schema, p.relname AS parent, cn.nspname AS child_schema, c.relname AS child '
            . 'FROM pg_inherits i '
            . 'JOIN pg_class p ON p.oid = i.inhparent JOIN pg_namespace pn ON pn.oid = p.relnamespace '
            . 'JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_namespace cn ON cn.oid = c.relnamespace '
            . "WHERE c.relkind IN ('r', 'p', 'f')",
            [],
            false,
        );

        $edges = [];
        foreach ($rows as $row) {
            $edges[] = [
                PgSqlIdentifier::tableKey((string) $row->parent_schema, (string) $row->parent),
                PgSqlIdentifier::tableKey((string) $row->child_schema, (string) $row->child),
            ];
        }

        return $edges;
    }
}
