<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Feature;

use Ahmednour\StreamBackup\DTOs\BackupContext;
use Ahmednour\StreamBackup\Enums\BackupStatus;
use Ahmednour\StreamBackup\Events\BackupStarting;
use Ahmednour\StreamBackup\Jobs\RunBackupJob;
use Ahmednour\StreamBackup\Models\Backup;
use Ahmednour\StreamBackup\Support\BackupSemaphore;
use Ahmednour\StreamBackup\Tests\TestCase;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * Issue #65: re-queued backups must stay on the backup queue, and one
 * logical backup must never run in two workers at once.
 */
final class RunBackupJobQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(__DIR__ . '/../../database/migrations/*.php') as $file) {
            (require $file)->up();
        }

        Queue::fake();
    }

    private function context(string $driver = 'mysql'): BackupContext
    {
        return new BackupContext(
            tenantId:       null,
            databaseName:   'sbr_queue_db',
            connectionName: 'testing',
            disk:           'local_test',
            driver:         $driver,
        );
    }

    private function runJob(RunBackupJob $job): void
    {
        $this->app->call([$job, 'handle']);
    }

    private function lockKey(BackupContext $context): string
    {
        return 'stream_backup:run_lock:' . $context->attemptGroupId;
    }

    private function fillSlots(): void
    {
        $semaphore = $this->app->make(BackupSemaphore::class);
        while ($semaphore->acquire() !== null) {
        }

    }

    public function test_a_busy_slot_requeues_on_the_configured_connection_and_queue(): void
    {
        $this->app['config']->set('stream-backup.queue.connection', 'redis');
        $this->app['config']->set('stream-backup.queue.queue', 'backups');
        $this->fillSlots();
        $context = $this->context();

        $this->runJob(new RunBackupJob($context));

        Queue::assertPushed(RunBackupJob::class, fn (RunBackupJob $job) => $job->connection === 'redis'
            && $job->queue === 'backups'
            && $job->delay !== null
            && $job->context->attemptGroupId === $context->attemptGroupId);
        self::assertTrue(Cache::lock($this->lockKey($context), 1)->get(), 'The run lock must be free for the re-queued job.');
    }

    public function test_a_busy_slot_requeues_where_the_job_was_originally_dispatched(): void
    {
        $this->fillSlots();

        $this->runJob((new RunBackupJob($this->context()))->onConnection('database')->onQueue('big-backups'));

        Queue::assertPushed(RunBackupJob::class, fn (RunBackupJob $job) => $job->connection === 'database'
            && $job->queue === 'big-backups');
    }

    public function test_a_second_delivery_is_released_until_the_running_workers_lock_expires(): void
    {
        $context = $this->context();
        self::assertTrue(Cache::lock($this->lockKey($context), 1000)->get());
        Cache::put($this->lockKey($context) . ':expires_at', now()->getTimestamp() + 1000, 1000);

        $queueJob = $this->createMock(Job::class);
        $queueJob->expects(self::once())->method('release')
            ->with(self::logicalAnd(self::greaterThanOrEqual(1000), self::lessThanOrEqual(1005)));

        $job = new RunBackupJob($context);
        $job->setJob($queueJob);
        $this->runJob($job);

        self::assertSame(0, Backup::count(), 'The running backup\'s row must not be touched.');
        self::assertSame(0, $this->app->make(BackupSemaphore::class)->active(), 'No slot may be used.');
        Queue::assertNothingPushed();
    }

    public function test_the_lock_is_released_after_a_failure_so_a_retry_can_run(): void
    {
        $context = $this->context('no-such-driver');

        try {
            $this->runJob(new RunBackupJob($context));
            self::fail('Expected the backup to fail.');
        } catch (\Throwable) {
            // expected
        }

        self::assertFalse(Cache::has($this->lockKey($context) . ':expires_at'));
        self::assertTrue(Cache::lock($this->lockKey($context), 1)->get());
        self::assertSame(0, $this->app->make(BackupSemaphore::class)->active());
    }

    /**
     * Otherwise the queue worker ignores SIGTERM from its first backup on.
     */
    public function test_every_way_out_puts_the_workers_sigterm_handler_back(): void
    {
        if (! function_exists('pcntl_signal')) {
            self::markTestSkipped('Requires the pcntl extension.');
        }

        $original = pcntl_signal_get_handler(SIGTERM);
        $worker   = static function (): void {
        };
        pcntl_signal(SIGTERM, $worker);

        try {
            try {
                $this->runJob(new RunBackupJob($this->context('no-such-driver')));
            } catch (\Throwable) {
                // expected
            }
            self::assertSame($worker, pcntl_signal_get_handler(SIGTERM), 'after a failure');

            $context = $this->context();
            Cache::lock($this->lockKey($context), 1000)->get();
            $job = new RunBackupJob($context);
            $job->setJob($this->createMock(Job::class));
            $this->runJob($job);
            self::assertSame($worker, pcntl_signal_get_handler(SIGTERM), 'while another worker runs it');

            $this->fillSlots();
            $this->runJob(new RunBackupJob($this->context()));
            self::assertSame($worker, pcntl_signal_get_handler(SIGTERM), 'when all slots are busy');

            $cache = new CacheRepository(new class () extends ArrayStore {
                public function lock($name, $seconds = 0, $owner = null)
                {
                    throw new \RuntimeException('Cache is down.');
                }
            });
            try {
                $this->app->call([new RunBackupJob($this->context()), 'handle'], ['cache' => $cache]);
                self::fail('Expected the cache failure.');
            } catch (\RuntimeException $e) {
                self::assertSame('Cache is down.', $e->getMessage());
            }
            self::assertSame($worker, pcntl_signal_get_handler(SIGTERM), 'when the cache fails');
        } finally {
            pcntl_signal(SIGTERM, $original);
        }
    }

    public function test_sigterm_during_a_backup_marks_it_as_aborted_and_reaches_the_worker(): void
    {
        if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
            self::markTestSkipped('Requires the pcntl and posix extensions.');
        }

        $original = pcntl_signal_get_handler(SIGTERM);
        $signals  = 0;
        pcntl_signal(SIGTERM, static function () use (&$signals): void {
            $signals++;
        });

        // Something has to end the backup after the signal: a failing listener.
        Event::listen(BackupStarting::class, static function (): void {
            posix_kill(getmypid(), SIGTERM);
            throw new \RuntimeException('Stop here.');
        });

        try {
            $this->runJob(new RunBackupJob($this->context()));
            self::fail('Expected the listener to end the backup.');
        } catch (\RuntimeException $e) {
            self::assertSame('Stop here.', $e->getMessage());
        } finally {
            pcntl_signal(SIGTERM, $original);
        }

        self::assertSame(BackupStatus::Aborted, Backup::sole()->status);
        self::assertSame(1, $signals);
    }
}
