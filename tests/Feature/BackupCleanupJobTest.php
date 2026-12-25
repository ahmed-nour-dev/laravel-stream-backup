<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Feature;

use Aws\S3\S3ClientInterface;
use Ahmednour\StreamBackup\Contracts\UploadDriver;
use Ahmednour\StreamBackup\Enums\BackupStatus;
use Ahmednour\StreamBackup\Events\BackupCleanupFailed;
use Ahmednour\StreamBackup\Exceptions\CleanupFailedException;
use Ahmednour\StreamBackup\Jobs\BackupCleanupJob;
use Ahmednour\StreamBackup\Models\Backup;
use Ahmednour\StreamBackup\Support\BackupReconciler;
use Ahmednour\StreamBackup\Support\PreflightChecker;
use Ahmednour\StreamBackup\Support\SftpConnectionFactory;
use Ahmednour\StreamBackup\Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use phpseclib3\Net\SFTP;

/**
 * Regression tests for issue #55: retention cleanup must never fail
 * silently, and must never drop a row whose remote object is still there.
 */
final class BackupCleanupJobTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/sbr_cleanup_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);

        foreach (glob(__DIR__ . '/../../database/migrations/*.php') as $file) {
            (require $file)->up();
        }

        $this->app['config']->set('filesystems.disks.local_test', [
            'driver' => 'local',
            'root'   => $this->root,
        ]);

        // A disk with `'throw' => false` whose delete() always fails.
        Storage::extend('always_false', static function (): Filesystem {
            $disk = Mockery::mock(Filesystem::class);
            $disk->shouldReceive('delete')->andReturn(false);

            return $disk;
        });
        $this->app['config']->set('filesystems.disks.false_disk', ['driver' => 'always_false']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('stream-backup.retention', ['daily' => 1, 'weekly' => 0, 'monthly' => 0]);
    }

    private function makeCompleted(string $path, int $daysAgo, string $disk = 'local_test', bool $writeFile = true): Backup
    {
        if ($writeFile) {
            @mkdir(dirname($this->root . '/' . $path), 0777, true);
            file_put_contents($this->root . '/' . $path, 'dump');
        }

        return Backup::create([
            'attempt_group_id' => (string) Str::uuid(),
            'database_name'    => 'sbr_test_db',
            'disk'             => $disk,
            'path'             => $path,
            'status'           => BackupStatus::Completed->value,
            'retention_tier'   => 'daily',
            'started_at'       => CarbonImmutable::now()->subDays($daysAgo),
            'finished_at'      => CarbonImmutable::now()->subDays($daysAgo),
        ]);
    }

    private function runJob(): void
    {
        dispatch_sync(new BackupCleanupJob());
    }

    public function test_it_deletes_expired_backups_and_their_files(): void
    {
        $keep = $this->makeCompleted('db/today.sql.gz', 0);
        $old1 = $this->makeCompleted('db/old1.sql.gz', 1);
        $old2 = $this->makeCompleted('db/old2.sql.gz', 2);

        $this->runJob();

        self::assertNotNull(Backup::find($keep->id));
        self::assertNull(Backup::find($old1->id));
        self::assertNull(Backup::find($old2->id));
        self::assertFileExists($this->root . '/db/today.sql.gz');
        self::assertFileDoesNotExist($this->root . '/db/old1.sql.gz');
        self::assertFileDoesNotExist($this->root . '/db/old2.sql.gz');
    }

    public function test_unresolvable_disk_is_logged_reported_and_keeps_the_row(): void
    {
        Event::fake([BackupCleanupFailed::class]);
        Log::spy();

        $this->makeCompleted('db/today.sql.gz', 0, 'missing_disk', writeFile: false);
        $stale = $this->makeCompleted('db/old.sql.gz', 1, 'missing_disk', writeFile: false);

        try {
            $this->runJob();
            self::fail('Expected CleanupFailedException');
        } catch (CleanupFailedException $e) {
            self::assertStringContainsString('could not delete 1 of 1', $e->getMessage());
            self::assertNotNull($e->getPrevious());
        }

        self::assertNotNull(Backup::find($stale->id), 'Row must be kept so the next run retries it.');

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx) => $msg === 'stream-backup: failed to delete expired backup'
                && $ctx['backup_id'] === $stale->id
                && $ctx['disk'] === 'missing_disk'
                && $ctx['path'] === 'db/old.sql.gz')
            ->once();

        Event::assertDispatched(
            BackupCleanupFailed::class,
            fn (BackupCleanupFailed $event) => count($event->failures) === 1
                && $event->failures[0]['backup_id'] === $stale->id,
        );
    }

    public function test_delete_returning_false_is_treated_as_a_failure(): void
    {
        Event::fake([BackupCleanupFailed::class]);
        Log::spy();

        $this->makeCompleted('db/today.sql.gz', 0, 'false_disk', writeFile: false);
        $stale = $this->makeCompleted('db/old.sql.gz', 1, 'false_disk', writeFile: false);

        $this->expectException(CleanupFailedException::class);

        try {
            $this->runJob();
        } finally {
            self::assertNotNull(Backup::find($stale->id), 'A false delete() must not drop the row.');
            Log::shouldHaveReceived('warning')->once();
            Event::assertDispatched(BackupCleanupFailed::class);
        }
    }

    public function test_one_failing_disk_does_not_stop_other_deletes(): void
    {
        Event::fake([BackupCleanupFailed::class]);

        $this->makeCompleted('db/today.sql.gz', 0);
        $good = $this->makeCompleted('db/good.sql.gz', 1);
        $bad  = $this->makeCompleted('db/bad.sql.gz', 2, 'missing_disk', writeFile: false);

        try {
            $this->runJob();
            self::fail('Expected CleanupFailedException');
        } catch (CleanupFailedException $e) {
            self::assertStringContainsString('could not delete 1 of 2', $e->getMessage());
        }

        self::assertNull(Backup::find($good->id));
        self::assertFileDoesNotExist($this->root . '/db/good.sql.gz');
        self::assertNotNull(Backup::find($bad->id));
    }

    public function test_preflight_fails_when_the_s3_cleanup_disk_cannot_be_built(): void
    {
        $this->app['config']->set('stream-backup.destination.driver', 's3');
        $this->app['config']->set('stream-backup.default_disk', 'broken_s3');
        $this->app['config']->set('filesystems.disks.broken_s3', ['driver' => 'not-installed']);

        $uploader = Mockery::mock(UploadDriver::class);
        $uploader->shouldNotReceive('preflight');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('composer require league/flysystem-aws-s3-v3');

        (new PreflightChecker($uploader, $this->app['config']))->check();
    }

    public function test_preflight_passes_when_the_s3_disk_resolves(): void
    {
        $this->app['config']->set('stream-backup.destination.driver', 's3');
        $this->app['config']->set('stream-backup.default_disk', 's3');

        $uploader = Mockery::mock(UploadDriver::class);
        $uploader->shouldReceive('preflight')->once();

        (new PreflightChecker($uploader, $this->app['config']))->check();
    }

    public function test_preflight_skips_the_disk_check_for_non_s3_destinations(): void
    {
        $this->app['config']->set('stream-backup.destination.driver', 'sftp');
        $this->app['config']->set('stream-backup.default_disk', 'not_a_laravel_disk');

        $uploader = Mockery::mock(UploadDriver::class);
        $uploader->shouldReceive('preflight')->once();

        (new PreflightChecker($uploader, $this->app['config']))->check();
    }

    public function test_reconciler_cleanup_orphan_reports_a_false_delete(): void
    {
        Log::spy();

        $backup = Backup::create([
            'attempt_group_id' => (string) Str::uuid(),
            'database_name'    => 'sbr_test_db',
            'disk'             => 'false_disk',
            'path'             => 'db/orphan.sql.gz',
            'status'           => BackupStatus::Uploading->value,
            'started_at'       => CarbonImmutable::now()->subHour(),
        ]);

        $reconciler = $this->app->make(BackupReconciler::class);

        self::assertFalse($reconciler->cleanupOrphan($backup));
        Log::shouldHaveReceived('warning')->once();
    }

    private function useSftpDestination(SFTP $sftp): void
    {
        $this->app['config']->set('stream-backup.destination', ['driver' => 'sftp', 'root' => '/srv/backups/']);

        $this->app->instance(SftpConnectionFactory::class, new class($this->app['config'], $sftp) extends SftpConnectionFactory {
            public function __construct(\Illuminate\Contracts\Config\Repository $config, private readonly SFTP $sftp)
            {
                parent::__construct($config);
            }

            public function connect(): SFTP
            {
                return $this->sftp;
            }
        });
    }

    public function test_sftp_backups_are_deleted_from_the_sftp_server_not_the_disk(): void
    {
        $sftp = $this->createMock(SFTP::class);
        $sftp->expects(self::once())->method('delete')->with('/srv/backups/db/old.sql.gz', false)->willReturn(true);
        $this->useSftpDestination($sftp);

        $this->makeCompleted('db/today.sql.gz', 0);
        $old = $this->makeCompleted('db/old.sql.gz', 1);

        $this->runJob();

        self::assertNull(Backup::find($old->id));
        self::assertFileExists($this->root . '/db/old.sql.gz', 'The Laravel disk must not be touched.');
    }

    public function test_an_already_missing_sftp_file_counts_as_deleted(): void
    {
        $sftp = $this->createMock(SFTP::class);
        $sftp->method('delete')->willReturn(false);
        $sftp->method('file_exists')->willReturn(false);
        $sftp->method('getLastSFTPError')->willReturn('NET_SFTP_STATUS_NO_SUCH_FILE: No such file');
        $this->useSftpDestination($sftp);

        $this->makeCompleted('db/today.sql.gz', 0);
        $old = $this->makeCompleted('db/old.sql.gz', 1);

        $this->runJob();

        self::assertNull(Backup::find($old->id));
    }

    /**
     * phpseclib's file_exists() is false for a dropped connection too, which
     * must not be mistaken for "already deleted".
     *
     * @dataProvider failedSftpDeletes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failedSftpDeletes')]
    public function test_a_failed_sftp_delete_keeps_the_row(bool $stillExists, string $error): void
    {
        $sftp = $this->createMock(SFTP::class);
        $sftp->method('delete')->willReturn(false);
        $sftp->method('file_exists')->willReturn($stillExists);
        $sftp->method('getLastSFTPError')->willReturn($error);
        $this->useSftpDestination($sftp);

        $this->makeCompleted('db/today.sql.gz', 0);
        $old = $this->makeCompleted('db/old.sql.gz', 1);

        try {
            $this->runJob();
            self::fail('Expected CleanupFailedException');
        } catch (CleanupFailedException) {
            self::assertNotNull(Backup::find($old->id));
        }

        self::assertFalse($this->app->make(BackupReconciler::class)->cleanupOrphan($old));
    }

    public static function failedSftpDeletes(): array
    {
        return [
            'permission denied'  => [true, 'NET_SFTP_STATUS_PERMISSION_DENIED: Permission denied'],
            'dropped connection' => [false, ''],
        ];
    }

    public function test_the_limit_applies_to_each_database_when_there_is_no_tenant_id(): void
    {
        $orders = $this->makeCompleted('orders/today.sql.gz', 0);
        $users  = $this->makeCompleted('users/today.sql.gz', 0);
        $old    = $this->makeCompleted('users/old.sql.gz', 1);
        $orders->update(['connection_name' => 'orders', 'database_name' => 'orders']);
        $users->update(['connection_name' => 'users', 'database_name' => 'users']);
        $old->update(['connection_name' => 'users', 'database_name' => 'users']);

        $this->runJob();

        self::assertNotNull(Backup::find($orders->id));
        self::assertNotNull(Backup::find($users->id));
        self::assertNull(Backup::find($old->id));
    }

    public function test_a_local_backup_of_a_tenant_with_its_own_disk_is_deleted_from_where_it_was_written(): void
    {
        mkdir($this->root . '/tenant');
        $this->app['config']->set('stream-backup.destination.driver', 'local');
        $this->app['config']->set('stream-backup.default_disk', 'local_test');
        $this->app['config']->set('filesystems.disks.tenant_disk', ['driver' => 'local', 'root' => $this->root . '/tenant']);

        $this->makeCompleted('db/today.sql.gz', 0, 'tenant_disk');
        $this->makeCompleted('db/old.sql.gz', 1, 'tenant_disk');

        $this->runJob();

        self::assertFileExists($this->root . '/db/today.sql.gz');
        self::assertFileDoesNotExist($this->root . '/db/old.sql.gz');
    }

    public function test_an_s3_disk_with_a_root_still_deletes_the_key_that_was_uploaded(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('delete')->once()->andReturn(true);
        Storage::set('rooted', $disk);
        $this->app['config']->set('filesystems.disks.rooted', ['driver' => 's3', 'bucket' => 'backups', 'root' => 'prod']);

        $deleted = [];
        $s3 = $this->createMock(S3ClientInterface::class);
        $s3->method('__call')->willReturnCallback(function (string $name, array $args) use (&$deleted): array {
            self::assertSame('deleteObject', $name);
            $deleted[] = $args[0];

            return [];
        });
        $this->app->instance(S3ClientInterface::class, $s3);

        $this->makeCompleted('db/today.sql.gz', 0, 'rooted', writeFile: false);
        $this->makeCompleted('db/old.sql.gz', 1, 'rooted', writeFile: false);

        $this->runJob();

        self::assertSame([['Bucket' => 'backups', 'Key' => 'db/old.sql.gz']], $deleted);
    }
}
