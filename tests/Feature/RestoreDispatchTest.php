<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Feature;

use Ahmednour\StreamBackup\BackupManager;
use Ahmednour\StreamBackup\DTOs\RestoreContext;
use Ahmednour\StreamBackup\Enums\BackupStatus;
use Ahmednour\StreamBackup\Exceptions\RestoreFailedException;
use Ahmednour\StreamBackup\Jobs\RunRestoreJob;
use Ahmednour\StreamBackup\Models\Backup;
use Ahmednour\StreamBackup\Models\Restore;
use Ahmednour\StreamBackup\Pipelines\RestorePipeline;
use Ahmednour\StreamBackup\Tests\TestCase;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Bus;
use Mockery;

/**
 * A restore overwrites live tables, so it must run once per dispatch, against
 * the right database, and only for the tables that were asked for.
 */
final class RestoreDispatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(__DIR__ . '/../../database/migrations/*.php') as $file) {
            (require $file)->up();
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.connections.restore_target_unused', ['driver' => 'mysql']);
        $app['config']->set('stream-backup.destination.driver', 'local');
        $app['config']->set('stream-backup.default_disk', 'local_test');
        $app['config']->set('filesystems.disks.local_test', ['driver' => 'local', 'root' => sys_get_temp_dir()]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function backup(array $attributes = []): Backup
    {
        return Backup::create($attributes + [
            'database_name' => 'sbr_test_db',
            'disk'          => 'local_test',
            'path'          => 'sbr-missing-file.sql.gz',
            'status'        => BackupStatus::Completed->value,
            'dump_driver'   => 'mysqldump',
        ]);
    }

    /**
     * Runs one delivery of the same queued job. The backup file is missing, so
     * a delivery that isn't skipped creates a Restore record and then fails.
     */
    private function deliver(Backup $backup, int $attempt): void
    {
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('uuid')->andReturn('11111111-2222-3333-4444-555555555555');
        $queueJob->shouldReceive('attempts')->andReturn($attempt);

        $job = new RunRestoreJob(new RestoreContext($backup->id, [], 'restore_target_unused', 'sbr_test_db', 'local_test'));
        $job->setJob($queueJob);

        try {
            $job->handle($this->app->make(RestorePipeline::class));
        } catch (\Throwable) {
            // The missing file, see above.
        }
    }

    public function test_a_second_delivery_of_a_started_restore_is_skipped(): void
    {
        $backup = $this->backup();

        $this->deliver($backup, attempt: 1);
        self::assertSame(1, Restore::count());

        $this->deliver($backup, attempt: 2);
        self::assertSame(1, Restore::count());
    }

    public function test_a_restore_that_waited_for_the_lock_still_runs(): void
    {
        $this->deliver($this->backup(), attempt: 5);

        self::assertSame(1, Restore::count());
    }

    public function test_a_restore_retried_by_hand_runs_again(): void
    {
        $backup = $this->backup();

        $this->deliver($backup, attempt: 1);
        $this->deliver($backup, attempt: 1);

        self::assertSame(2, Restore::count());
    }

    public function test_a_tenant_backup_without_a_connection_uses_the_tenants_connection(): void
    {
        Bus::fake();
        $this->app['config']->set('stream-backup.tenants', [['tenant_id' => 7, 'connection' => 'tenant_7']]);

        $this->app->make(BackupManager::class)->restore($this->backup(['tenant_id' => '7'])->id);

        Bus::assertDispatched(RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->context->connectionName === 'tenant_7');
    }

    public function test_a_tenant_backup_never_falls_back_to_the_default_connection(): void
    {
        Bus::fake();
        $backup = $this->backup(['tenant_id' => '7']);

        try {
            $this->app->make(BackupManager::class)->restore($backup->id);
            self::fail('Expected RestoreFailedException.');
        } catch (RestoreFailedException $e) {
            self::assertStringContainsString('--connection', $e->getMessage());
        }

        Bus::assertNotDispatched(RunRestoreJob::class);
    }

    /**
     * @dataProvider emptyTableLists
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('emptyTableLists')]
    public function test_an_empty_tables_option_does_not_start_a_full_restore(string $tables): void
    {
        Bus::fake();

        $this->artisan('backup:restore', ['backup' => $this->backup()->id, '--tables' => $tables])->assertExitCode(1);

        Bus::assertNotDispatched(RunRestoreJob::class);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function emptyTableLists(): array
    {
        return ['empty' => [''], 'blank' => [' '], 'only commas' => [',, ']];
    }
}
