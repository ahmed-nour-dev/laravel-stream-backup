<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Jobs;

use Ahmednour\StreamBackup\Contracts\CompressionDriver;
use Ahmednour\StreamBackup\DTOs\BackupContext;
use Ahmednour\StreamBackup\DTOs\BackupMetadata;
use Ahmednour\StreamBackup\Dumpers\DumperFactory;
use Ahmednour\StreamBackup\Encryption\EncryptionFactory;
use Ahmednour\StreamBackup\Enums\BackupStatus;
use Ahmednour\StreamBackup\Exceptions\BackupTimeoutException;
use Ahmednour\StreamBackup\Models\Backup;
use Ahmednour\StreamBackup\Models\BackupAttempt;
use Ahmednour\StreamBackup\Pipelines\StreamPipeline;
use Ahmednour\StreamBackup\Support\BackupPathBuilder;
use Ahmednour\StreamBackup\Support\BackupSemaphore;
use Ahmednour\StreamBackup\Support\BackupVerifier;
use Ahmednour\StreamBackup\Events\BackupFailed as BackupFailedEvent;
use Ahmednour\StreamBackup\Events\BackupStarting;
use Ahmednour\StreamBackup\Events\BackupSuccessful;
use Ahmednour\StreamBackup\Support\PreflightChecker;
use Ahmednour\StreamBackup\Support\RetentionClassifier;
use Ahmednour\StreamBackup\Support\SigtermTrap;
use Ahmednour\StreamBackup\Support\TimeoutGuard;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Long-running backup job. `$timeout = 0` is critical — Laravel's default
 * 60-second worker timeout would SIGKILL a multi-hour backup mid-stream.
 * See README for required queue worker invocation.
 */
class RunBackupJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 0;

    public int $tries = 3;

    public function __construct(public BackupContext $context)
    {
    }

    public function handle(
        StreamPipeline $pipeline,
        BackupPathBuilder $pathBuilder,
        BackupSemaphore $semaphore,
        CompressionDriver $compression,
        DumperFactory $dumperFactory,
        EncryptionFactory $encryptionFactory,
        RetentionClassifier $classifier,
        BackupVerifier $verifier,
        PreflightChecker $preflightChecker,
        Config $config,
        CacheRepository $cache,
    ): void {
        // SIGTERM handling: Supervisor sends SIGTERM on graceful stop. We
        // mark the backup as Aborted and let `finally` release the slot.
        $aborted = false;
        $sigterm = new SigtermTrap(static function () use (&$aborted): void {
            $aborted = true;
        });

        try {
            $this->runBackup(
                $pipeline,
                $pathBuilder,
                $semaphore,
                $compression,
                $dumperFactory,
                $encryptionFactory,
                $classifier,
                $verifier,
                $preflightChecker,
                $config,
                $cache,
                $aborted,
            );
        } finally {
            // Also makes the queue worker quit if SIGTERM arrived meanwhile.
            $sigterm->restore();
        }
    }

    /**
     * @param bool $aborted Becomes true when SIGTERM arrives.
     */
    private function runBackup(
        StreamPipeline $pipeline,
        BackupPathBuilder $pathBuilder,
        BackupSemaphore $semaphore,
        CompressionDriver $compression,
        DumperFactory $dumperFactory,
        EncryptionFactory $encryptionFactory,
        RetentionClassifier $classifier,
        BackupVerifier $verifier,
        PreflightChecker $preflightChecker,
        Config $config,
        CacheRepository $cache,
        bool &$aborted,
    ): void {
        // Independent of Laravel's queue $timeout (0/unlimited above):
        // a per-tenant BackupContext::$timeoutSeconds override wins over
        // the global stream-backup.timeouts.max_runtime default.
        $maxRuntime = $this->context->timeoutSeconds > 0
            ? $this->context->timeoutSeconds
            : (int) $config->get('stream-backup.timeouts.max_runtime', 0);

        // A queue connection whose `retry_after` is shorter than the backup
        // hands this job to a second worker while the first is still running
        // it. Both would write to the same remote path.
        $lockKey = 'stream_backup:run_lock:' . $this->context->attemptGroupId;
        $lockTtl = max($maxRuntime + 300, (int) $config->get('stream-backup.queue.slot_ttl', 21600));
        $runLock = $cache->lock($lockKey, $lockTtl);
        $releaseRunLock = static function () use ($cache, $lockKey, $runLock): void {
            // Before the lock: once it is free, another worker may store its own.
            $cache->forget($lockKey . ':expires_at');
            $runLock->release();
        };

        if (! $runLock->get()) {
            // The holder is either still running or was killed without
            // releasing the lock. Returning would ack the job and lose the
            // retry in the second case, so hand it back until the lock has
            // expired. By then it is a no-op if the backup completed.
            $expiresAt = (int) $cache->get($lockKey . ':expires_at', now()->getTimestamp() + $lockTtl);
            $delay     = max(60, $expiresAt - now()->getTimestamp() + 5);

            Log::warning('stream-backup: backup is already running in another worker, released back to the queue', [
                'attempt_group_id' => $this->context->attemptGroupId,
                'retry_in_seconds' => $delay,
            ]);
            $this->release($delay);
            return;
        }

        try {
            $cache->put($lockKey . ':expires_at', now()->getTimestamp() + $lockTtl, $lockTtl);
            $token = $semaphore->acquire();
        } catch (LockTimeoutException) {
            $token = null; // Mutex contention: treat it like a busy slot.
        } catch (\Throwable $e) {
            $releaseRunLock();
            throw $e;
        }

        if ($token === null) {
            // Re-queue with a delay instead of burning a retry. A new dispatch
            // doesn't inherit this job's routing, so it has to be set again.
            $releaseRunLock();
            static::dispatch($this->context)
                ->onConnection($this->connection ?? $config->get('stream-backup.queue.connection', 'redis'))
                ->onQueue($this->queue ?? $config->get('stream-backup.queue.queue', 'backups'))
                ->delay(now()->addMinutes(5));
            return;
        }

        $backup  = null;
        $attempt = null;
        try {
            $startedAt  = CarbonImmutable::now();
            $timeoutGuard = new TimeoutGuard(
                maxRuntimeSeconds: $maxRuntime,
                idleTimeoutSeconds: (int) $config->get('stream-backup.timeouts.idle_timeout', 0),
            );
            $dumper     = $dumperFactory->make($this->context->driver);
            $encryption = $encryptionFactory->make();

            // One `backups` row per logical operation: every automatic
            // queue retry re-executes handle() with the same $this->context
            // (and therefore the same attemptGroupId), so this finds the
            // row created by an earlier attempt instead of creating a new
            // one. A failed retry never looks like an independent backup.
            $backup = Backup::firstOrCreate(
                ['attempt_group_id' => $this->context->attemptGroupId],
                [
                    'tenant_id'          => $this->context->tenantId,
                    'database_name'      => $this->context->databaseName,
                    'connection_name'    => $this->context->connectionName,
                    'disk'               => $this->context->disk,
                    'status'             => BackupStatus::Pending->value,
                    'compression_driver' => $compression->name(),
                    'dump_driver'        => $dumper->name(),
                    'encryption_driver'  => $encryption->name() !== 'none' ? $encryption->name() : null,
                    'started_at'         => $startedAt,
                ],
            );

            if ($backup->status === BackupStatus::Completed) {
                // A late/duplicate delivery of an already-succeeded logical
                // backup (e.g. a retry queued before the success was acked,
                // or an operator re-dispatch). Re-running the whole pipeline
                // here would overwrite a valid completed remote object with
                // a redundant re-upload — see BackupReconciler's docblock
                // for why that guarantee matters. Finalization for the same
                // logical backup must be idempotent, so this is a no-op.
                Log::info('stream-backup: skipping RunBackupJob — logical backup already completed', [
                    'attempt_group_id' => $this->context->attemptGroupId,
                    'backup_id'        => $backup->id,
                ]);
                return;
            }

            if (! $backup->wasRecentlyCreated) {
                // A retry of an already-attempted logical backup: reset the
                // transient state left by the previous (failed) attempt so
                // the logical record reflects this fresh run, not the last
                // one's failure. `size` and `checksum` are kept on purpose:
                // they describe the object the last attempt left at `path`,
                // and without them BackupReconciler would accept a corrupt
                // one if this attempt dies too. $beforeCommit below replaces
                // them together with the object.
                $backup->forceFill([
                    'status'            => BackupStatus::Pending->value,
                    'error_message'     => null,
                    'finished_at'       => null,
                    'duration'          => null,
                    'upload_id'         => null,
                    'upload_speed_mbps' => null,
                    'parts_uploaded'    => 0,
                ])->save();
            }

            $attempt = $backup->attempts()->create([
                'attempt_number' => $backup->attempts()->count() + 1,
                'status'         => BackupStatus::Pending->value,
                'started_at'     => $startedAt,
            ]);

            BackupStarting::dispatch($this->context, $backup);
            $preflightChecker->check();

            $extension = $encryption->name() !== 'none' ? 'sql.gz.enc' : 'sql.gz';
            // Built from $backup->started_at (the ORIGINAL attempt's start,
            // untouched by the retry-reset above), not the local $startedAt
            // (this attempt's start) — every retry of the same logical
            // backup must resolve to the exact same remote key so a crash
            // between "object written" and "row finalized" leaves a
            // deterministically-findable object instead of an orphan at a
            // path no later attempt will ever look at again. A path that is
            // already recorded is kept for the same reason.
            $path = (string) $backup->path;
            if (! str_ends_with($path, '.' . $extension)) {
                $path = $pathBuilder->build($this->context, CarbonImmutable::instance($backup->started_at), $extension);
            }
            $backup->forceFill([
                'path'           => $path,
                'retention_tier' => $classifier->classify($startedAt)->value,
            ])->save();

            // Two connections can have a database of the same name and start in
            // the same second. Checked after the save, so that of two workers
            // doing this at once at least one sees the other's row.
            if (Backup::query()->where('path', $path)->whereKeyNot($backup->id)->exists()) {
                $path = substr($path, 0, -strlen('.' . $extension)) . "-{$backup->id}.{$extension}";
                $backup->forceFill(['path' => $path])->save();
            }
            $backup->markAs(BackupStatus::Dumping);
            $attempt->markAs(BackupStatus::Dumping);

            $bucket = (string) ($config->get("filesystems.disks.{$this->context->disk}.bucket")
                ?? $this->context->disk);

            $metadata = new BackupMetadata(
                backupId:    (int) $backup->id,
                tenantId:    $this->context->tenantId,
                bucket:      $bucket,
                path:        $path,
                disk:        $this->context->disk,
                startedAt:   $startedAt,
                contentType: $encryption->name() !== 'none'
                    ? 'application/octet-stream'
                    : 'application/gzip',
                attemptId:   (int) $attempt->id,
            );

            $backup->markAs(BackupStatus::Uploading);
            $attempt->markAs(BackupStatus::Uploading);
            // NOTE: must be `use (&$aborted)`, not an arrow fn — arrow
            // functions capture by value at creation time, so they would
            // never observe the SIGTERM handler flipping $aborted later.
            $result = $pipeline->run(
                $this->context,
                $metadata,
                cancellationRequested: static function () use (&$aborted): bool {
                    return $aborted;
                },
                timeoutGuard: $timeoutGuard,
                beforeCommit: static function (int $size, string $checksum) use ($backup): void {
                    $backup->forceFill(['size' => $size, 'checksum' => $checksum])->save();
                },
            );

            if ($aborted) {
                throw new \RuntimeException('Backup aborted by SIGTERM.');
            }

            $backup->forceFill([
                'size'              => $result->sizeBytes,
                'checksum'          => $result->checksum,
                'upload_speed_mbps' => $result->speedMbps(),
            ])->save();

            // Re-checked here (status is still Uploading, which allows a
            // TimedOut transition) because verification is not itself
            // covered by the pipeline's per-iteration timeout checks.
            $timeoutGuard->checkMaxRuntime();

            if ((bool) $config->get('stream-backup.verify_after_upload', true)) {
                $backup->markAs(BackupStatus::Verifying);
                $attempt->markAs(BackupStatus::Verifying);
                $verifier->verify($backup);
            }

            $finishedAt = CarbonImmutable::now();
            $completedExtra = [
                'finished_at' => $finishedAt,
                'duration'    => $finishedAt->getTimestamp() - $startedAt->getTimestamp(),
            ];
            $backup->markAs(BackupStatus::Completed, $completedExtra);
            $attempt->markAs(BackupStatus::Completed, $completedExtra);

            // The backup is done. A listener that fails (a notification, say)
            // must not mark it as failed and make the queue take it again.
            try {
                BackupSuccessful::dispatch($this->context, $backup);
            } catch (\Throwable $e) {
                report($e);
            }
        } catch (\Throwable $e) {
            $status = match (true) {
                $aborted                             => BackupStatus::Aborted,
                $e instanceof BackupTimeoutException => BackupStatus::TimedOut,
                default                               => BackupStatus::Failed,
            };

            if ($backup !== null) {
                $failureExtra = [
                    'error_message' => $e->getMessage(),
                    'finished_at'   => now(),
                    'duration'      => now()->getTimestamp() - $startedAt->getTimestamp(),
                ];
                try {
                    $backup->markAs($status, $failureExtra);
                } catch (\Throwable) {
                    $backup->forceFill(array_merge(['status' => $status->value], $failureExtra))->save();
                }

                if ($attempt !== null) {
                    try {
                        $attempt->markAs($status, $failureExtra);
                    } catch (\Throwable) {
                        $attempt->forceFill(array_merge(['status' => $status->value], $failureExtra))->save();
                    }
                }
            }

            if (! $aborted) {
                BackupFailedEvent::dispatch($this->context, $e);
            }

            throw $e;
        } finally {
            $semaphore->release($token);
            $releaseRunLock();
        }
    }
}
