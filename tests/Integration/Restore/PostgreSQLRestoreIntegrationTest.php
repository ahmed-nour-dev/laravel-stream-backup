<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Integration\Restore;

use Ahmednour\StreamBackup\DTOs\BackupContext;
use Ahmednour\StreamBackup\Dumpers\DumperFactory;
use Ahmednour\StreamBackup\Exceptions\RestoreFailedException;
use Ahmednour\StreamBackup\Restore\PgSqlDumpParser;
use Ahmednour\StreamBackup\Restore\PgSqlRestorer;
use Ahmednour\StreamBackup\Tests\Support\BuildsIntegrationBackups;
use Ahmednour\StreamBackup\Tests\Support\BuildsPgDumpFixtures;
use Ahmednour\StreamBackup\Tests\TestCase;
use Illuminate\Support\Facades\DB;

/**
 * Restores plain-format pg_dump output into a real PostgreSQL server.
 *
 * Skipped unless STREAM_BACKUP_TEST_PGSQL_HOST / _USER / _DATABASE are set
 * (the same variables as the PostgreSQL dump integration test).
 */
final class PostgreSQLRestoreIntegrationTest extends TestCase
{
    use BuildsIntegrationBackups;
    use BuildsPgDumpFixtures;

    private const TABLES = ['sbr_pg_posts', 'sbr_pg_users', 'sbr_pg_other', 'sbr_pg_ident', 'sbr_pg_events', 'sbr_pg_events_2025', 'sbr_pg_events_2026', 'sbr_pg_base', 'sbr_pg_child', 'sbr_pg_a_ref', 'sbr_pg_log', 'sbr_pg_log_2025', 'sbr_pg_log_2025_h1'];

    protected function setUp(): void
    {
        parent::setUp();

        if (empty(env('STREAM_BACKUP_TEST_PGSQL_HOST')) || empty(env('STREAM_BACKUP_TEST_PGSQL_USER')) || empty(env('STREAM_BACKUP_TEST_PGSQL_DATABASE'))) {
            self::markTestSkipped('STREAM_BACKUP_TEST_PGSQL_* are not configured.');
        }

        if (! extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('ext-pdo_pgsql is required.');
        }

        try {
            $this->cleanUp();
        } catch (\Throwable $e) {
            self::markTestSkipped('Could not connect to the PostgreSQL test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanUp();
        } catch (\Throwable) {
            // Never let cleanup mask a test failure.
        }

        parent::tearDown();
    }

    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.connections.pgsql_test', [
            'driver'   => 'pgsql',
            'host'     => env('STREAM_BACKUP_TEST_PGSQL_HOST'),
            'port'     => (int) env('STREAM_BACKUP_TEST_PGSQL_PORT', 5432),
            'database' => env('STREAM_BACKUP_TEST_PGSQL_DATABASE'),
            'username' => env('STREAM_BACKUP_TEST_PGSQL_USER'),
            'password' => env('STREAM_BACKUP_TEST_PGSQL_PASSWORD', ''),
        ]);
    }

    /**
     * @param string[] $tables
     */
    private function restore(string $dump, array $tables = [], bool $selective = false): \Ahmednour\StreamBackup\DTOs\RestoreResult
    {
        $parser = new PgSqlDumpParser($tables);
        $parser->feed($dump);
        $blocks = $parser->finish();

        return (new PgSqlRestorer())->restore($blocks, 'pgsql_test', microtime(true), $parser->getForeignKeys(), $selective);
    }

    public function test_full_restore_loads_rows_defaults_sequences_and_constraints(): void
    {
        $result = $this->restore($this->pgDump());

        self::assertEqualsCanonicalizing(['sbr_pg_users', 'sbr_pg_posts'], $result->tablesRestored);
        self::assertSame(5, $result->totalRowsAffected);

        $users = $this->db()->table('sbr_pg_users')->orderBy('id')->get();
        self::assertSame(['alice', 'bob'], [$users[0]->name, $users[1]->name]);
        self::assertStringStartsWith('-- Name: not_a_header', $users[2]->name);
        self::assertNull($users[0]->note);
        self::assertSame("line one\nline two\ttabbed", $users[1]->note);

        // setval ran, so the default draws the next id after the restored rows.
        $this->db()->insert("INSERT INTO sbr_pg_users (name) VALUES ('carol')");
        self::assertSame(4, (int) $this->db()->table('sbr_pg_users')->where('name', 'carol')->value('id'));

        // The foreign key is enforced.
        $this->expectException(\Throwable::class);
        $this->db()->insert("INSERT INTO sbr_pg_posts (id, user_id, body) VALUES (99, 12345, 'orphan')");
    }

    public function test_restore_replaces_existing_tables(): void
    {
        $this->db()->statement('CREATE TABLE sbr_pg_users (id integer PRIMARY KEY, name text, stale text)');
        $this->db()->insert("INSERT INTO sbr_pg_users (id, name, stale) VALUES (500, 'old', 'x')");

        $this->restore($this->pgDump());

        self::assertSame(0, $this->db()->table('sbr_pg_users')->where('id', 500)->count());
        self::assertFalse($this->db()->getSchemaBuilder()->hasColumn('sbr_pg_users', 'stale'));
    }

    public function test_failed_restore_rolls_back_to_the_previous_state(): void
    {
        $this->db()->statement('CREATE TABLE sbr_pg_users (id integer PRIMARY KEY, name text)');
        $this->db()->insert("INSERT INTO sbr_pg_users (id, name) VALUES (500, 'keep-me')");

        // A duplicate primary key in the data makes pass 2 fail after
        // tables were already dropped, recreated and loaded.
        $broken = str_replace("2\tbob", "1\tbob", $this->pgDump());

        try {
            $this->restore($broken);
            self::fail('Expected the restore to fail.');
        } catch (RestoreFailedException $e) {
            self::assertStringContainsString('rolled back', $e->getMessage());
        }

        self::assertSame(['keep-me'], $this->db()->table('sbr_pg_users')->pluck('name')->all());
        self::assertFalse($this->db()->getSchemaBuilder()->hasTable('sbr_pg_posts'));
    }

    public function test_selective_restore_of_one_side_of_a_foreign_key_is_refused(): void
    {
        $this->restore($this->pgDump());
        $this->db()->update("UPDATE sbr_pg_users SET name = 'changed' WHERE id = 1");

        try {
            $this->restore($this->pgDump(), ['sbr_pg_users'], true);
            self::fail('Expected the foreign-key boundary guard to refuse.');
        } catch (RestoreFailedException $e) {
            self::assertStringContainsString('crossing the restore boundary', $e->getMessage());
        }

        self::assertSame('changed', $this->db()->table('sbr_pg_users')->where('id', 1)->value('name'));
    }

    public function test_selective_restore_of_a_dependency_closed_set_works(): void
    {
        $this->db()->statement('CREATE TABLE sbr_pg_other (id integer PRIMARY KEY)');
        $this->db()->insert('INSERT INTO sbr_pg_other (id) VALUES (7)');

        $result = $this->restore($this->pgDump(), ['sbr_pg_users', 'sbr_pg_posts'], true);

        self::assertEqualsCanonicalizing(['sbr_pg_users', 'sbr_pg_posts'], $result->tablesRestored);
        self::assertSame([7], $this->db()->table('sbr_pg_other')->pluck('id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_real_pg_dump_round_trips_through_the_restorer(): void
    {
        if (! $this->binaryAvailable('pg_dump')) {
            self::markTestSkipped('pg_dump is not available on PATH.');
        }

        $this->restore($this->pgDump());
        $this->db()->insert("INSERT INTO sbr_pg_users (name, note) VALUES ('dave', 'has \\\\ backslash')");

        $context = new BackupContext(
            tenantId:       null,
            databaseName:   (string) env('STREAM_BACKUP_TEST_PGSQL_DATABASE'),
            connectionName: 'pgsql_test',
            disk:           'unused',
            driver:         'pgsql',
        );
        $stream = $this->app->make(DumperFactory::class)->make('pgsql')->dump($context);
        $dump   = $this->drain($stream);
        $stream->close();

        $before = $this->db()->table('sbr_pg_users')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->db()->statement('DELETE FROM sbr_pg_posts');
        $this->db()->statement("UPDATE sbr_pg_users SET name = 'tampered'");

        $this->restore($dump, ['sbr_pg_users', 'sbr_pg_posts'], true);

        self::assertSame($before, $this->db()->table('sbr_pg_users')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        self::assertSame(2, $this->db()->table('sbr_pg_posts')->count());
    }

    public function test_real_pg_dump_round_trips_identity_columns_and_schema(): void
    {
        if (! $this->binaryAvailable('pg_dump')) {
            self::markTestSkipped('pg_dump is not available on PATH.');
        }

        $this->db()->statement('CREATE TABLE sbr_pg_ident (id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, payload json)');
        $this->db()->statement("INSERT INTO sbr_pg_ident (payload) VALUES ('{\"a\":1}'), ('{\"b\":2}')");

        $context = new BackupContext(
            tenantId:       null,
            databaseName:   (string) env('STREAM_BACKUP_TEST_PGSQL_DATABASE'),
            connectionName: 'pgsql_test',
            disk:           'unused',
            driver:         'pgsql',
        );
        $dumpTable = function () use ($context): string {
            $stream = $this->app->make(DumperFactory::class)->make('pgsql')->dump($context);
            $dump   = $this->drain($stream);
            $stream->close();

            return $dump;
        };

        $dump   = $dumpTable();
        $schema = fn (string $sql): string => $this->identitySchema($sql);

        $this->db()->statement('DROP TABLE sbr_pg_ident');
        $this->restore($dump, ['sbr_pg_ident'], true);

        $this->db()->insert("INSERT INTO sbr_pg_ident (payload) VALUES ('{}')");
        self::assertSame([1, 2, 3], $this->db()->table('sbr_pg_ident')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all());

        // The restored table must dump to the same definition as the original.
        $this->db()->statement('DELETE FROM sbr_pg_ident WHERE id = 3');
        $this->db()->statement('SELECT setval(pg_get_serial_sequence(\'sbr_pg_ident\', \'id\'), 2, true)');
        self::assertSame($schema($dump), $schema($dumpTable()));
    }

    public function test_full_restore_is_refused_when_the_target_has_a_newer_partition(): void
    {
        $dump = $this->partitionedDump();
        $this->db()->statement("CREATE TABLE sbr_pg_events_2026 PARTITION OF sbr_pg_events FOR VALUES FROM ('2026-01-01') TO ('2027-01-01')");
        $this->db()->insert("INSERT INTO sbr_pg_events (id, at) VALUES (3, '2026-02-01'), (4, '2026-03-01')");

        $this->assertPartitionGuardRefuses(
            fn () => $this->restore($dump),
            '`sbr_pg_events_2026` (not restored) is a partition or child table of `sbr_pg_events` (restored)',
        );

        self::assertSame([1, 2, 3, 4], $this->eventIds());
    }

    public function test_restore_of_a_single_partition_is_refused(): void
    {
        $dump = $this->partitionedDump();

        $this->assertPartitionGuardRefuses(
            fn () => $this->restore($dump, ['sbr_pg_events_2025'], true),
            '`sbr_pg_events_2025` (restored) is a partition or child table of `sbr_pg_events` (not restored)',
        );

        self::assertSame([1, 2], $this->eventIds());
    }

    public function test_restore_of_a_partitioned_parent_alone_is_refused(): void
    {
        $dump = $this->partitionedDump();

        $this->assertPartitionGuardRefuses(
            fn () => $this->restore($dump, ['sbr_pg_events'], true),
            '`sbr_pg_events_2025` (not restored) is a partition or child table of `sbr_pg_events` (restored)',
        );

        self::assertSame([1, 2], $this->eventIds());
    }

    public function test_restore_of_a_plain_inheritance_child_alone_is_refused(): void
    {
        $this->db()->statement('CREATE TABLE sbr_pg_base (id integer)');
        $this->db()->statement('CREATE TABLE sbr_pg_child (extra text) INHERITS (sbr_pg_base)');
        $this->db()->insert("INSERT INTO sbr_pg_child (id, extra) VALUES (1, 'keep')");

        $dump = "-- Name: sbr_pg_child; Type: TABLE; Schema: public; Owner: postgres\n\n"
            . "CREATE TABLE public.sbr_pg_child (\n    id integer,\n    extra text\n);\n";

        $this->assertPartitionGuardRefuses(
            fn () => $this->restore($dump, ['sbr_pg_child'], true),
            '`sbr_pg_child` (restored) is a partition or child table of `sbr_pg_base` (not restored)',
        );

        self::assertSame(1, $this->db()->table('sbr_pg_base')->count());
    }

    public function test_restore_of_a_parent_with_all_its_partitions_works(): void
    {
        $dump = $this->partitionedDump();
        $this->db()->statement('DELETE FROM sbr_pg_events');

        $this->restore($dump, ['sbr_pg_events', 'sbr_pg_events_2025'], true);

        // Reading through the parent proves the partition was re-attached.
        self::assertSame([1, 2], $this->eventIds());
    }

    public function test_an_unrelated_partitioned_table_does_not_block_a_restore(): void
    {
        $this->partitionedDump();

        $result = $this->restore($this->pgDump());

        self::assertEqualsCanonicalizing(['sbr_pg_users', 'sbr_pg_posts'], $result->tablesRestored);
        self::assertSame([1, 2], $this->eventIds());
    }

    public function test_real_pg_dump_of_partitioned_indexes_round_trips(): void
    {
        if (! $this->binaryAvailable('pg_dump')) {
            self::markTestSkipped('pg_dump is not available on PATH.');
        }

        // Two partition levels, a quoted index name, and a referencing table
        // that sorts first, so its foreign key would run before the attaches
        // if they were not in a stage of their own.
        $db = $this->db();
        $db->statement('CREATE TABLE sbr_pg_log (id integer, at date, note text, PRIMARY KEY (id, at)) PARTITION BY RANGE (at)');
        $db->statement("CREATE TABLE sbr_pg_log_2025 PARTITION OF sbr_pg_log FOR VALUES FROM ('2025-01-01') TO ('2026-01-01') PARTITION BY RANGE (at)");
        $db->statement("CREATE TABLE sbr_pg_log_2025_h1 PARTITION OF sbr_pg_log_2025 FOR VALUES FROM ('2025-01-01') TO ('2025-07-01')");
        $db->statement('CREATE INDEX "sbr pg log note" ON sbr_pg_log (note)');
        $db->statement('CREATE TABLE sbr_pg_a_ref (id integer, at date, FOREIGN KEY (id, at) REFERENCES sbr_pg_log (id, at))');
        $db->insert("INSERT INTO sbr_pg_log VALUES (1, '2025-02-01', 'a')");
        $db->insert("INSERT INTO sbr_pg_a_ref VALUES (1, '2025-02-01')");

        $stream = $this->app->make(DumperFactory::class)->make('pgsql')->dump(new BackupContext(
            tenantId:       null,
            databaseName:   (string) env('STREAM_BACKUP_TEST_PGSQL_DATABASE'),
            connectionName: 'pgsql_test',
            disk:           'unused',
            driver:         'pgsql',
        ));
        $dump = $this->drain($stream);
        $stream->close();

        $indexes = fn (): array => array_map(static fn ($row) => (array) $row, $db->select(
            'SELECT i.indexrelid::regclass::text AS name, i.indisvalid AS valid, h.inhparent::regclass::text AS parent '
            . 'FROM pg_index i LEFT JOIN pg_inherits h ON h.inhrelid = i.indexrelid '
            . "WHERE i.indrelid::regclass::text LIKE 'sbr_pg_log%' ORDER BY 1"
        ));
        $before = $indexes();
        self::assertCount(6, $before);

        $this->restore($dump, ['sbr_pg_a_ref', 'sbr_pg_log', 'sbr_pg_log_2025', 'sbr_pg_log_2025_h1'], true);

        self::assertSame($before, $indexes());
        self::assertNotContains(false, array_column($indexes(), 'valid'));

        // Needs a valid unique index on the partitioned parent.
        $db->insert("INSERT INTO sbr_pg_log VALUES (1, '2025-02-01', 'b') ON CONFLICT (id, at) DO NOTHING");
        self::assertSame(['a'], $db->table('sbr_pg_log')->pluck('note')->all());
        self::assertSame(1, $db->table('sbr_pg_a_ref')->count());
    }

    private function assertPartitionGuardRefuses(callable $restore, string $expected): void
    {
        try {
            $restore();
            self::fail('Expected the partition boundary guard to refuse.');
        } catch (RestoreFailedException $e) {
            self::assertStringContainsString('partition or inheritance relationship crossing the restore boundary', $e->getMessage());
            self::assertStringContainsString($expected, $e->getMessage());
        }
    }

    /**
     * Creates a partitioned table holding ids 1 and 2, and returns pg_dump 16
     * style output for it.
     */
    private function partitionedDump(): string
    {
        $this->db()->statement('CREATE TABLE sbr_pg_events (id integer NOT NULL, at date NOT NULL) PARTITION BY RANGE (at)');
        $this->db()->statement("CREATE TABLE sbr_pg_events_2025 PARTITION OF sbr_pg_events FOR VALUES FROM ('2025-01-01') TO ('2026-01-01')");
        $this->db()->insert("INSERT INTO sbr_pg_events (id, at) VALUES (1, '2025-02-01'), (2, '2025-03-01')");

        return <<<'SQL'
            --
            -- Name: sbr_pg_events; Type: TABLE; Schema: public; Owner: postgres
            --

            CREATE TABLE public.sbr_pg_events (
                id integer NOT NULL,
                at date NOT NULL
            )
            PARTITION BY RANGE (at);


            --
            -- Name: sbr_pg_events_2025; Type: TABLE; Schema: public; Owner: postgres
            --

            CREATE TABLE public.sbr_pg_events_2025 (
                id integer NOT NULL,
                at date NOT NULL
            );


            --
            -- Name: sbr_pg_events_2025; Type: TABLE ATTACH; Schema: public; Owner: postgres
            --

            ALTER TABLE ONLY public.sbr_pg_events ATTACH PARTITION public.sbr_pg_events_2025 FOR VALUES FROM ('2025-01-01') TO ('2026-01-01');


            --
            -- Data for Name: sbr_pg_events_2025; Type: TABLE DATA; Schema: public; Owner: postgres
            --

            COPY public.sbr_pg_events_2025 (id, at) FROM stdin;
            1	2025-02-01
            2	2025-03-01
            \.


            SQL;
    }

    /**
     * @return int[]
     */
    private function eventIds(): array
    {
        return $this->db()->table('sbr_pg_events')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    /**
     * The structural part of a dump for sbr_pg_ident: CREATE TABLE, identity and key statements.
     */
    private function identitySchema(string $dump): string
    {
        preg_match_all('/^(?:CREATE TABLE public\.sbr_pg_ident .*?\);|ALTER TABLE (?:ONLY )?public\.sbr_pg_ident .*?;)$/ms', $dump, $m);

        return implode("\n", $m[0]);
    }

    private function cleanUp(): void
    {
        $this->db()->statement('DROP TABLE IF EXISTS ' . implode(', ', self::TABLES) . ' CASCADE');
    }

    /**
     * @return \Illuminate\Database\ConnectionInterface
     */
    private function db()
    {
        return DB::connection('pgsql_test');
    }
}
