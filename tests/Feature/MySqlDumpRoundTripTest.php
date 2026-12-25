<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Feature;

use Ahmednour\StreamBackup\DTOs\BackupContext;
use Ahmednour\StreamBackup\DTOs\RestoreContext;
use Ahmednour\StreamBackup\DTOs\RestoreResult;
use Ahmednour\StreamBackup\Dumpers\MySQLDumper;
use Ahmednour\StreamBackup\Exceptions\PipelineException;
use Ahmednour\StreamBackup\Models\Backup;
use Ahmednour\StreamBackup\Pipelines\RestorePipeline;
use Ahmednour\StreamBackup\Tests\Support\BuildsRestoreFixtures;
use Ahmednour\StreamBackup\Tests\TestCase;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Dumps a real schema with the real mysqldump, changes the live database, and
 * restores the dump through RestorePipeline. Covers what hand-written dump
 * fixtures miss: the header's session state, and view, trigger and routine
 * sections exactly as mysqldump lays them out.
 *
 * The connection runs at +05:00 with a strict sql_mode, so losing the dump's
 * time zone or sql_mode shows up whatever the server defaults are.
 *
 * Skipped unless a disposable MySQL database is configured (same gate as
 * RestoreRollbackTest) and mysqldump is on PATH.
 */
final class MySqlDumpRoundTripTest extends TestCase
{
    use BuildsRestoreFixtures;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/sbr_round_trip_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);

        if (empty(env('STREAM_BACKUP_TEST_HOST')) || empty(env('STREAM_BACKUP_TEST_USER')) || empty(env('STREAM_BACKUP_TEST_DATABASE'))) {
            self::markTestSkipped('STREAM_BACKUP_TEST_HOST/_USER/_DATABASE are not configured.');
        }

        if (trim((string) @shell_exec('command -v mysqldump 2>/dev/null')) === '') {
            self::markTestSkipped('mysqldump is not available on PATH.');
        }

        $this->cleanSchema();
        $this->seedSchema();
    }

    protected function tearDown(): void
    {
        if (! empty(env('STREAM_BACKUP_TEST_HOST'))) {
            try {
                $this->cleanSchema();
            } catch (\Throwable) {
                // Best-effort: never let cleanup mask a test failure.
            }
        }

        $this->removeDirectory($this->root);

        parent::tearDown();
    }

    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.connections.mysql_test', [
            'driver'   => 'mysql',
            'host'     => env('STREAM_BACKUP_TEST_HOST'),
            'port'     => (int) env('STREAM_BACKUP_TEST_PORT', 3306),
            'database' => env('STREAM_BACKUP_TEST_DATABASE'),
            'username' => env('STREAM_BACKUP_TEST_USER'),
            'password' => env('STREAM_BACKUP_TEST_PASSWORD', ''),
            'charset'  => 'utf8mb4',
            'timezone' => '+05:00',
            'strict'   => true,
        ]);

        $app['config']->set('stream-backup.destination.driver', 'local');
        $app['config']->set('stream-backup.default_disk', 'local_test');
        $app['config']->set('stream-backup.compression.driver', 'gzip');
        $app['config']->set('stream-backup.encryption.driver', 'none');
    }

    public function test_timestamps_zero_ids_and_zero_dates_survive_a_restore(): void
    {
        $dump = $this->dump();
        $this->db()->unprepared('UPDATE `sbr_rt_users` SET `created_at` = NULL');

        $this->restore($dump);

        $rows = $this->db()->select('SELECT `id`, `created_at` FROM `sbr_rt_users` ORDER BY `id`');
        self::assertSame([0, 1], array_map(static fn (object $r): int => (int) $r->id, $rows));
        self::assertSame('2026-01-15 12:00:00', $rows[1]->created_at);
        self::assertTrue($this->exists('TABLES', 'TABLE', 'sbr_rt_zero_dates'));
    }

    public function test_a_skip_tz_utc_dump_is_loaded_in_the_connections_own_time_zone(): void
    {
        // With --skip-tz-utc the values are in the time zone mysqldump's
        // session had, so the expected value is what the dump text says.
        $this->app['config']->set('stream-backup.dump.extra_flags', ['--skip-tz-utc']);
        $dump = $this->dump();
        self::assertStringNotContainsString("SET TIME_ZONE='", $dump);
        self::assertSame(1, preg_match("/\\(1,'alice','([^']+)'\\)/", $dump, $matches));

        $this->restore($dump);

        $row = $this->db()->selectOne('SELECT `created_at` FROM `sbr_rt_users` WHERE `id` = 1');
        self::assertSame($matches[1], $row->created_at);
    }

    public function test_the_session_time_zone_and_sql_mode_are_put_back(): void
    {
        $query  = 'SELECT @@SESSION.time_zone AS tz, @@SESSION.sql_mode AS mode';
        $before = $this->db()->selectOne($query);

        $this->restore($this->dump());
        self::assertEquals($before, $this->db()->selectOne($query));

        $this->failingRestore($this->dump() . "SELECT * FROM `sbr_rt_missing`;\n");
        self::assertEquals($before, $this->db()->selectOne($query));
    }

    public function test_restoring_one_table_leaves_live_views_alone(): void
    {
        $dump = $this->dump();
        $this->db()->unprepared('CREATE OR REPLACE VIEW `sbr_rt_orders_summary` AS SELECT 42 AS `live`');

        // sbr_rt_zones sorts last, so mysqldump writes the final view
        // definitions straight after it; sbr_rt_items precedes the placeholder.
        $result = $this->restore($dump, ['sbr_rt_items', 'sbr_rt_zones']);

        self::assertSame(['sbr_rt_items', 'sbr_rt_zones'], $result->tablesRestored);
        self::assertSame(42, (int) $this->db()->selectOne('SELECT * FROM `sbr_rt_orders_summary`')->live);
    }

    public function test_views_are_restored_after_every_table_on_an_empty_database(): void
    {
        $dump = $this->dump();
        $this->cleanSchema();

        $result = $this->restore($dump);

        self::assertEquals(30.0, (float) $this->db()->selectOne('SELECT `total` FROM `sbr_rt_orders_summary`')->total);
        self::assertSame(
            ['sbr_rt_items', 'sbr_rt_users', 'sbr_rt_zero_dates', 'sbr_rt_zones', 'sbr_rt_orders'],
            $result->tablesRestored,
            'Only real tables are reported, never the views block.',
        );
    }

    public function test_a_table_with_triggers_restores_over_itself(): void
    {
        $dump = $this->dump();
        $this->db()->unprepared('DELETE FROM `sbr_rt_orders`');

        $this->restore($dump);

        self::assertSame(['sbr_rt_orders_bi', 'sbr_rt_orders_bi2'], $this->triggerNames());
        self::assertFalse($this->exists('TABLES', 'TABLE', '_sbr_sbr_rt_orders'));
        $this->assertOrderTriggersFire();
    }

    public function test_rollback_recreates_triggers_exactly_as_they_were(): void
    {
        $dump   = $this->dump();
        $before = $this->triggerDefinitions();

        // The final statement runs in the views block, after every table.
        $message = $this->failingRestore($dump . "SELECT * FROM `sbr_rt_missing`;\n");

        self::assertStringContainsString('views, routines and events', $message);
        self::assertEquals($before, $this->triggerDefinitions());
        $this->assertOrderTriggersFire();
    }

    public function test_rollback_recreates_a_trigger_created_by_a_latin1_client(): void
    {
        // The other session's character set must neither stop the trigger from
        // being recreated nor garble the literal in it.
        $this->app['config']->set('database.connections.mysql_latin1', array_merge(
            (array) $this->app['config']->get('database.connections.mysql_test'),
            ['charset' => 'latin1', 'collation' => 'latin1_swedish_ci'],
        ));
        DB::connection('mysql_latin1')->unprepared(
            "CREATE TRIGGER `sbr_rt_zones_bi` BEFORE INSERT ON `sbr_rt_zones` FOR EACH ROW SET NEW.`name` = 'caf\xE9'"
        );
        $before = $this->triggerDefinitions();
        self::assertContains('latin1_swedish_ci', array_column($before, 'coll'));

        $this->failingRestore($this->dump() . "SELECT * FROM `sbr_rt_missing`;\n");

        self::assertEquals($before, $this->triggerDefinitions());
        $this->db()->unprepared("INSERT INTO `sbr_rt_zones` VALUES (1, 'x')");
        self::assertSame('café', $this->db()->selectOne('SELECT `name` FROM `sbr_rt_zones` WHERE `id` = 1')->name);
    }

    public function test_rollback_recreates_a_trigger_the_dump_defines_on_another_table(): void
    {
        $dump = $this->dump();
        $db   = $this->db();

        // Live, the trigger sits on a table restored before the one it is on
        // in the dump, so the names collide until both new tables are gone.
        $db->unprepared('DROP TRIGGER `sbr_rt_orders_bi2`');
        $db->unprepared('CREATE TRIGGER `sbr_rt_orders_bi2` BEFORE INSERT ON `sbr_rt_zones` FOR EACH ROW SET NEW.`name` = UPPER(NEW.`name`)');
        $before = $this->triggerDefinitions();

        $this->failingRestore($dump . "SELECT * FROM `sbr_rt_missing`;\n");

        self::assertEquals($before, $this->triggerDefinitions());
    }

    public function test_routines_and_events_are_backed_up_and_restored_when_enabled(): void
    {
        $this->app['config']->set('stream-backup.dump.drivers.mysql.include_routines', true);
        $this->app['config']->set('stream-backup.dump.drivers.mysql.include_events', true);
        $this->createRoutinesAndEvent();
        // A view calling a function only restores if the function comes first.
        $this->db()->unprepared('CREATE OR REPLACE VIEW `sbr_rt_orders_summary` AS SELECT `sbr_rt_double`(21) AS `n`');

        $dump = $this->dump();
        $this->cleanSchema();
        self::assertFalse($this->exists('ROUTINES', 'ROUTINE', 'sbr_rt_double'));

        $this->restore($dump);

        self::assertSame(42, (int) $this->db()->selectOne('SELECT `n` FROM `sbr_rt_orders_summary`')->n);
        self::assertTrue($this->exists('ROUTINES', 'ROUTINE', 'sbr_rt_add_item'));
        self::assertTrue($this->exists('EVENTS', 'EVENT', 'sbr_rt_nightly'));
    }

    public function test_restoring_one_table_leaves_live_routines_alone(): void
    {
        $this->app['config']->set('stream-backup.dump.drivers.mysql.include_routines', true);
        $this->createRoutinesAndEvent();
        $dump = $this->dump();
        self::assertStringContainsString('sbr_rt_double', $dump);

        $this->db()->unprepared('DROP FUNCTION `sbr_rt_double`');
        $this->db()->unprepared('CREATE FUNCTION `sbr_rt_double`(n INT) RETURNS INT DETERMINISTIC NO SQL RETURN -1');

        $this->restore($dump, ['sbr_rt_zones']);

        self::assertSame(-1, (int) $this->db()->selectOne('SELECT `sbr_rt_double`(21) AS n')->n);
    }

    public function test_a_trigger_that_uses_an_old_prefixed_variable_is_restored(): void
    {
        $this->db()->unprepared('CREATE TRIGGER `sbr_rt_users_bu` BEFORE UPDATE ON `sbr_rt_users` FOR EACH ROW BEGIN SET @old_name = OLD.`name`; SET NEW.`name` = CONCAT(@old_name, \'+\'); END');

        $this->restore($this->dump());

        self::assertContains('sbr_rt_users_bu', $this->triggerNames());
    }

    public function test_named_check_constraints_survive_a_restore_and_a_rollback(): void
    {
        $this->skipUnlessMySqlEnforcesChecks();
        $this->db()->unprepared("ALTER TABLE `sbr_rt_items`
            ADD COLUMN `label` VARCHAR(20) NOT NULL DEFAULT 'a)b',
            ADD CONSTRAINT `sbr_rt_chk_id` CHECK (`id` > 0 AND `label` <> 'it''s) `x`'),
            ADD CONSTRAINT `sbr_rt_chk_off` CHECK (`id` < 5) NOT ENFORCED");
        $before = $this->createTableSql('sbr_rt_items');
        $dump   = $this->dump();

        $this->restore($dump);
        self::assertSame($before, $this->createTableSql('sbr_rt_items'));

        $this->failingRestore($dump . "SELECT * FROM `sbr_rt_missing`;\n");
        self::assertEqualsCanonicalizing(explode("\n", str_replace(',', '', $before)), explode("\n", str_replace(',', '', $this->createTableSql('sbr_rt_items'))));
    }

    public function test_without_atomic_restore_a_failure_keeps_the_tables_that_were_already_restored(): void
    {
        $this->app['config']->set('stream-backup.restore.atomic_restore', false);

        $this->failingRestore($this->dump() . "SELECT * FROM `sbr_rt_missing`;\n");

        self::assertTrue($this->exists('TABLES', 'TABLE', 'sbr_rt_users'));
        self::assertSame(2, (int) $this->db()->selectOne('SELECT COUNT(*) AS n FROM `sbr_rt_orders`')->n);
    }

    public function test_without_atomic_restore_a_dump_without_drop_table_leaves_the_live_table_alone(): void
    {
        $this->app['config']->set('stream-backup.restore.atomic_restore', false);
        $dump = (string) preg_replace('/^DROP TABLE IF EXISTS.*\n/m', '', $this->dump());

        $this->db()->unprepared('INSERT INTO `sbr_rt_items` VALUES (7)');

        // The first table fails with "already exists".
        $this->failingRestore($dump);

        self::assertSame(7, (int) $this->db()->selectOne('SELECT `id` FROM `sbr_rt_items`')->id);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function skipUnlessMySqlEnforcesChecks(): void
    {
        $version = (string) $this->db()->selectOne('SELECT VERSION() AS v')->v;

        if (stripos($version, 'mariadb') !== false || version_compare($version, '8.0.16', '<')) {
            self::markTestSkipped('CHECK constraint names are unique per schema only on MySQL 8.0.16 and later.');
        }
    }

    private function createTableSql(string $table): string
    {
        return ((array) $this->db()->selectOne("SHOW CREATE TABLE `{$table}`"))['Create Table'];
    }

    private function db(): ConnectionInterface
    {
        return DB::connection('mysql_test');
    }

    private function seedSchema(): void
    {
        $db = $this->db();

        // sbr_rt_orders references sbr_rt_users, which sorts after it, so the
        // restorer has to move it behind the table mysqldump writes last.
        $db->unprepared('CREATE TABLE `sbr_rt_items` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
        $db->unprepared('CREATE TABLE `sbr_rt_users` (
            `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(50) NOT NULL,
            `created_at` TIMESTAMP NULL
        ) ENGINE=InnoDB');
        $db->unprepared('CREATE TABLE `sbr_rt_orders` (
            `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `total` DECIMAL(10,2) NOT NULL,
            `note` VARCHAR(50) NULL,
            CONSTRAINT `sbr_rt_fk_user` FOREIGN KEY (`user_id`) REFERENCES `sbr_rt_users` (`id`)
        ) ENGINE=InnoDB');
        $db->unprepared('CREATE TABLE `sbr_rt_zones` (`id` INT PRIMARY KEY, `name` VARCHAR(50) NOT NULL) ENGINE=InnoDB');

        $db->unprepared("SET @mode = @@SESSION.sql_mode, SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        $db->unprepared("CREATE TABLE `sbr_rt_zero_dates` (`id` INT PRIMARY KEY, `day` DATE NOT NULL DEFAULT '0000-00-00') ENGINE=InnoDB");
        $db->unprepared("INSERT INTO `sbr_rt_users` VALUES (0, 'system', NULL), (1, 'alice', '2026-01-15 12:00:00')");
        $db->unprepared('SET SESSION sql_mode = @mode');

        $db->unprepared("INSERT INTO `sbr_rt_orders` (`user_id`, `total`) VALUES (1, 10), (1, 20)");
        $db->unprepared('CREATE VIEW `sbr_rt_orders_summary` AS SELECT `user_id`, SUM(`total`) AS `total` FROM `sbr_rt_orders` GROUP BY `user_id`');

        // Two triggers on the same event: their order is part of the result.
        // The second also has its own sql_mode and internal semicolons.
        $db->unprepared("CREATE TRIGGER `sbr_rt_orders_bi` BEFORE INSERT ON `sbr_rt_orders` FOR EACH ROW SET NEW.`note` = 'a'");
        $db->unprepared("SET SESSION sql_mode = 'PIPES_AS_CONCAT'");
        $db->unprepared("CREATE TRIGGER `sbr_rt_orders_bi2` BEFORE INSERT ON `sbr_rt_orders` FOR EACH ROW BEGIN SET NEW.`note` = NEW.`note` || 'é%;'; END");
        $db->unprepared('SET SESSION sql_mode = @mode');
    }

    private function createRoutinesAndEvent(): void
    {
        $db = $this->db();
        $db->unprepared('CREATE FUNCTION `sbr_rt_double`(n INT) RETURNS INT DETERMINISTIC NO SQL BEGIN DECLARE r INT; SET r = n * 2; RETURN r; END');
        $db->unprepared('CREATE PROCEDURE `sbr_rt_add_item`(n INT) BEGIN INSERT INTO `sbr_rt_items` VALUES (n); END');
        $db->unprepared('CREATE EVENT `sbr_rt_nightly` ON SCHEDULE EVERY 1 DAY DISABLE DO DELETE FROM `sbr_rt_items`');
    }

    private function cleanSchema(): void
    {
        $db = $this->db();
        $db->unprepared('DROP FUNCTION IF EXISTS `sbr_rt_double`');
        $db->unprepared('DROP PROCEDURE IF EXISTS `sbr_rt_add_item`');
        $db->unprepared('DROP EVENT IF EXISTS `sbr_rt_nightly`');
        $db->unprepared('SET FOREIGN_KEY_CHECKS = 0');
        $rows = $db->select(
            'SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM information_schema.TABLES '
            . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%sbr\\_rt\\_%'"
        );
        foreach ($rows as $row) {
            $db->unprepared(($row->type === 'VIEW' ? 'DROP VIEW' : 'DROP TABLE') . " `{$row->name}`");
        }
        $db->unprepared('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function dump(): string
    {
        $stream = $this->app->make(MySQLDumper::class)->dump(new BackupContext(
            tenantId: null,
            databaseName: (string) env('STREAM_BACKUP_TEST_DATABASE'),
            connectionName: 'mysql_test',
            disk: 'local_test',
        ));

        $sql = '';
        while (($chunk = $stream->read()) !== null) {
            $sql .= $chunk;
        }
        $stream->close();

        return $sql;
    }

    /**
     * @param string[] $tables
     */
    private function restore(string $dump, array $tables = []): RestoreResult
    {
        $this->app['config']->set('filesystems.disks.local_test.root', $this->root);
        $path = $this->writeLocalBackupFile($this->root, 'backup.sql.gz', $this->gzipCompress($dump));

        return $this->app->make(RestorePipeline::class)->run(
            new RestoreContext(
                backupId: 1,
                tables: $tables,
                connectionName: 'mysql_test',
                databaseName: (string) env('STREAM_BACKUP_TEST_DATABASE'),
                disk: 'local_test',
            ),
            new Backup([
                'id'                => 1,
                'database_name'     => (string) env('STREAM_BACKUP_TEST_DATABASE'),
                'disk'              => 'local_test',
                'path'              => $path,
                'encryption_driver' => 'none',
                'dump_driver'       => 'mysqldump',
            ]),
        );
    }

    private function failingRestore(string $dump): string
    {
        try {
            $this->restore($dump);
        } catch (PipelineException $e) {
            return $e->getMessage();
        }

        self::fail('Expected the restore to fail.');
    }

    private function exists(string $view, string $kind, string $name): bool
    {
        return $this->db()->selectOne(
            "SELECT 1 FROM information_schema.{$view} WHERE {$kind}_SCHEMA = DATABASE() AND {$kind}_NAME = ?",
            [$name],
        ) !== null;
    }

    /**
     * @return string[]
     */
    private function triggerNames(): array
    {
        return array_column($this->triggerDefinitions(), 'name');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function triggerDefinitions(): array
    {
        return array_map(static fn (object $row): array => (array) $row, $this->db()->select(
            'SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS tbl, ACTION_ORDER AS ord, ACTION_STATEMENT AS body, '
            . 'SQL_MODE AS mode, DEFINER AS definer, COLLATION_CONNECTION AS coll '
            . "FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'sbr\\_rt\\_%' "
            . 'ORDER BY EVENT_OBJECT_TABLE, ACTION_ORDER'
        ));
    }

    private function assertOrderTriggersFire(): void
    {
        $this->db()->unprepared('INSERT INTO `sbr_rt_orders` (`id`, `user_id`, `total`) VALUES (99, 1, 1)');
        self::assertSame('aé%;', $this->db()->selectOne('SELECT `note` FROM `sbr_rt_orders` WHERE `id` = 99')->note);
    }
}
