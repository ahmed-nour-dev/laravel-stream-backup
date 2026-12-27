<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Feature;

use Ahmednour\StreamBackup\DTOs\RestoreContext;
use Ahmednour\StreamBackup\Enums\BackupStatus;
use Ahmednour\StreamBackup\Enums\RestoreStatus;
use Ahmednour\StreamBackup\Exceptions\PipelineCancelledException;
use Ahmednour\StreamBackup\Jobs\RunRestoreJob;
use Ahmednour\StreamBackup\Models\Backup;
use Ahmednour\StreamBackup\Models\Restore;
use Ahmednour\StreamBackup\Pipelines\RestorePipeline;
use Ahmednour\StreamBackup\Tests\TestCase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Stopping a worker during a MySQL import must put the original tables back
 * before the worker quits. The signal is a real one, sent when the restore
 * logs a given message.
 *
 * Needs a MySQL server, see RestoreRollbackTest.
 */
final class RestoreSigtermTest extends TestCase
{
    private const TABLES = ['orders', 'customers', '_sbr_orders', '_sbr_customers'];

    private const DUMP = <<<'SQL'
        --
        -- Table structure for table `customers`
        --

        DROP TABLE IF EXISTS `customers`;
        CREATE TABLE `customers` (`id` int NOT NULL, `name` varchar(50) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB;
        INSERT INTO `customers` VALUES (1,'restored');
        --
        -- Table structure for table `orders`
        --

        DROP TABLE IF EXISTS `orders`;
        CREATE TABLE `orders` (`id` int NOT NULL, `customer_id` int NOT NULL, PRIMARY KEY (`id`), CONSTRAINT `fk_orders_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)) ENGINE=InnoDB;
        INSERT INTO `orders` VALUES (2,1);

        SQL;

    private string $directory = '';

    private mixed $originalHandler = null;

    private int $workerSignals = 0;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->directory = sys_get_temp_dir() . '/sbr-sigterm-' . bin2hex(random_bytes(4));

        $app['config']->set('database.connections.mysql_test', [
            'driver'   => 'mysql',
            'host'     => env('STREAM_BACKUP_TEST_HOST'),
            'port'     => (int) env('STREAM_BACKUP_TEST_PORT', 3306),
            'database' => env('STREAM_BACKUP_TEST_DATABASE'),
            'username' => env('STREAM_BACKUP_TEST_USER'),
            'password' => env('STREAM_BACKUP_TEST_PASSWORD', ''),
            'charset'  => 'utf8mb4',
        ]);
        $app['config']->set('stream-backup.destination.driver', 'local');
        $app['config']->set('stream-backup.default_disk', 'local_test');
        $app['config']->set('filesystems.disks.local_test', ['driver' => 'local', 'root' => $this->directory]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('STREAM_BACKUP_TEST_HOST') || ! env('STREAM_BACKUP_TEST_DATABASE') || ! env('STREAM_BACKUP_TEST_USER')) {
            self::markTestSkipped('MySQL env vars missing. Set STREAM_BACKUP_TEST_* to run.');
        }
        if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
            self::markTestSkipped('Requires the pcntl and posix extensions.');
        }

        foreach (glob(__DIR__ . '/../../database/migrations/*.php') as $file) {
            (require $file)->up();
        }

        // Stands in for the queue worker's own handler.
        $this->originalHandler = pcntl_signal_get_handler(SIGTERM);
        pcntl_signal(SIGTERM, function (): void {
            $this->workerSignals++;
        });

        $this->dropTables();
        $db = DB::connection('mysql_test');
        $db->unprepared("CREATE TABLE customers (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL) ENGINE=InnoDB");
        $db->unprepared("CREATE TABLE orders (id INT PRIMARY KEY, customer_id INT NOT NULL, CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES customers (id)) ENGINE=InnoDB");
        $db->unprepared("CREATE TRIGGER trg_orders BEFORE INSERT ON orders FOR EACH ROW SET NEW.id = NEW.id");
        $db->unprepared("INSERT INTO customers VALUES (1, 'original')");
        $db->unprepared('INSERT INTO orders VALUES (1, 1)');

        mkdir($this->directory);
        file_put_contents($this->directory . '/dump.sql.gz', gzencode(self::DUMP));
    }

    protected function tearDown(): void
    {
        if ($this->originalHandler !== null) {
            pcntl_signal(SIGTERM, $this->originalHandler);
            $this->dropTables();
            @unlink($this->directory . '/dump.sql.gz');
            @rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function test_sigterm_during_the_import_rolls_back_and_then_reaches_the_worker(): void
    {
        $this->sigtermOnLog('Restoring table `orders`');

        try {
            $this->restore();
            self::fail('Expected PipelineCancelledException.');
        } catch (PipelineCancelledException) {
        }

        self::assertSame(['customers', 'orders'], $this->tables());
        self::assertSame('original', DB::connection('mysql_test')->table('customers')->value('name'));
        self::assertSame(1, (int) DB::connection('mysql_test')->table('orders')->value('id'));
        self::assertCount(1, DB::connection('mysql_test')->select("SHOW TRIGGERS LIKE 'orders'"));

        self::assertSame(RestoreStatus::Aborted, Restore::sole()->status);
        self::assertTrue(Cache::lock('stream-backup-slot', 1)->get(), 'The restore lock must be free.');
        self::assertSame(1, $this->workerSignals);
    }

    public function test_sigterm_after_the_last_table_lets_the_restore_finish(): void
    {
        $this->sigtermOnLog('Table `orders` restored');

        $this->restore();

        self::assertSame(['customers', 'orders'], $this->tables());
        self::assertSame('restored', DB::connection('mysql_test')->table('customers')->value('name'));
        self::assertSame(RestoreStatus::Completed, Restore::sole()->status);
        self::assertSame(1, $this->workerSignals);
    }

    private function sigtermOnLog(string $message): void
    {
        $sent = false;

        Event::listen(MessageLogged::class, static function (MessageLogged $log) use ($message, &$sent): void {
            if (! $sent && str_contains($log->message, $message)) {
                $sent = true;
                posix_kill(getmypid(), SIGTERM);
            }
        });
    }

    private function restore(): void
    {
        $backup = Backup::create([
            'database_name' => 'sbr_test_db',
            'disk'          => 'local_test',
            'path'          => 'dump.sql.gz',
            'status'        => BackupStatus::Completed->value,
            'dump_driver'   => 'mysqldump',
        ]);

        (new RunRestoreJob(new RestoreContext($backup->id, [], 'mysql_test', 'sbr_test_db', 'local_test')))
            ->handle($this->app->make(RestorePipeline::class));
    }

    /**
     * @return string[]
     */
    private function tables(): array
    {
        return array_values(array_intersect(
            array_map(
                static fn (object $row): string => (string) $row->name,
                DB::connection('mysql_test')->select('SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1'),
            ),
            self::TABLES,
        ));
    }

    private function dropTables(): void
    {
        $db = DB::connection('mysql_test');
        $db->unprepared('SET FOREIGN_KEY_CHECKS = 0');
        $db->unprepared('DROP TABLE IF EXISTS ' . implode(', ', self::TABLES));
        $db->unprepared('SET FOREIGN_KEY_CHECKS = 1');
    }
}
