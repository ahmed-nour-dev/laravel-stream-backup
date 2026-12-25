<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Jobs;

use Ahmednour\StreamBackup\Enums\BackupStatus;
use Ahmednour\StreamBackup\Enums\RetentionTier;
use Ahmednour\StreamBackup\Events\BackupCleanupFailed;
use Ahmednour\StreamBackup\Exceptions\CleanupFailedException;
use Ahmednour\StreamBackup\Models\Backup;
use Ahmednour\StreamBackup\Support\RemoteObjectDeleter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Deletes completed backups that exceed the per-tier keep limit, which
 * applies to each database separately.
 *
 * A backup whose remote object can't be deleted keeps its row, so the next
 * run retries it. Every such failure is logged; once all tiers have been
 * processed the job fires BackupCleanupFailed and throws, so the run lands
 * in failed_jobs instead of passing silently.
 */
class BackupCleanupJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Retrying won't fix a broken disk, and failed deletes are retried on
     * the next scheduled run anyway.
     */
    public int $tries = 1;

    /** Together these identify one database across backups. */
    private const DATABASE_COLUMNS = ['tenant_id', 'connection_name', 'database_name'];

    /** @var list<array{backup_id: int|string, disk: ?string, path: string, retention_tier: string, tenant_id: ?string, error: string}> */
    private array $failures = [];

    private ?\Throwable $firstError = null;

    private int $attempted = 0;

    public function handle(Config $config, RemoteObjectDeleter $deleter): void
    {
        $this->failures   = [];
        $this->firstError = null;
        $this->attempted  = 0;

        foreach (RetentionTier::cases() as $tier) {
            $limit = (int) $config->get("stream-backup.retention.{$tier->value}", 0);
            if ($limit <= 0) {
                continue;
            }

            // `tenant_id` is optional, so on its own it would make unrelated
            // databases share one limit and push out each other's backups.
            $databases = Backup::query()
                ->where('status', BackupStatus::Completed->value)
                ->where('retention_tier', $tier->value)
                ->select(self::DATABASE_COLUMNS)
                ->distinct()
                ->get();

            foreach ($databases as $database) {
                $this->pruneTierForDatabase($deleter, $tier, $database, $limit);
            }
        }

        if ($this->failures !== []) {
            $this->reportFailures();
        }
    }

    private function pruneTierForDatabase(RemoteObjectDeleter $deleter, RetentionTier $tier, Backup $database, int $keep): void
    {
        $query = Backup::query()
            ->where('status', BackupStatus::Completed->value)
            ->where('retention_tier', $tier->value);

        foreach (self::DATABASE_COLUMNS as $column) {
            $value = $database->getAttribute($column);
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        $stale = $query->orderByDesc('finished_at')
            ->skip($keep)
            ->take(PHP_INT_MAX)
            ->get();

        foreach ($stale as $backup) {
            if (is_string($backup->path) && $backup->path !== '') {
                $this->attempted++;

                try {
                    $deleter->delete($backup);
                } catch (\Throwable $e) {
                    $this->recordFailure($backup, $tier, $e);
                    continue;
                }
            }

            $backup->delete();
        }
    }

    private function recordFailure(Backup $backup, RetentionTier $tier, \Throwable $error): void
    {
        $failure = [
            'backup_id'      => $backup->id,
            'disk'           => $backup->disk,
            'path'           => $backup->path,
            'retention_tier' => $tier->value,
            'tenant_id'      => $backup->tenant_id,
            'error'          => $error->getMessage(),
        ];

        Log::warning('stream-backup: failed to delete expired backup', $failure);

        $this->failures[] = $failure;
        $this->firstError ??= $error;
    }

    private function reportFailures(): void
    {
        event(new BackupCleanupFailed($this->failures));

        throw new CleanupFailedException(
            sprintf(
                'Retention cleanup could not delete %d of %d expired backup(s); their rows were kept. First error: %s',
                count($this->failures),
                $this->attempted,
                $this->failures[0]['error'],
            ),
            0,
            $this->firstError,
        );
    }
}
