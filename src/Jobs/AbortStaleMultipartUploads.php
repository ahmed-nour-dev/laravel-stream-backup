<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Jobs;

use Ahmednour\StreamBackup\Enums\BackupStatus;
use Ahmednour\StreamBackup\Models\Backup;
use Ahmednour\StreamBackup\Models\BackupAttempt;
use Aws\Exception\AwsException;
use Aws\S3\S3ClientInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled safety net that aborts S3 multipart uploads left over after a
 * worker crash. Runs hourly by default. S3 charges for in-progress
 * multipart uploads indefinitely, so letting these accumulate is a real
 * storage-cost bug.
 */
class AbortStaleMultipartUploads implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $staleHours;

    public function __construct(?int $staleHours = null)
    {
        $this->staleHours = $staleHours ?? 6;
    }

    public function handle(): void
    {
        $driver = config('stream-backup.destination.driver', 's3');

        if ($driver !== 's3') {
            return; // only S3-compatible backends have orphan multipart uploads
        }

        $s3 = app(S3ClientInterface::class);
        $threshold = now()->subHours($this->staleHours);

        Backup::query()
            ->where('status', BackupStatus::Uploading->value)
            ->whereNotNull('upload_id')
            // Every uploaded part touches updated_at. started_at is no use here:
            // retries keep the first attempt's, and a long upload can be healthy.
            ->where('updated_at', '<', $threshold)
            ->chunkById(50, function ($backups) use ($s3): void {
                foreach ($backups as $backup) {
                    $this->abort($s3, $backup);
                }
            });

        // A retry replaces the row's upload_id, and a failed attempt's own
        // abort is best-effort. Either way only the attempt still knows the id.
        BackupAttempt::query()
            ->with('backup')
            // From Verifying on, the upload is complete: nothing to abort, and
            // a long checksum verification may still be running.
            ->whereNotIn('status', [BackupStatus::Verifying->value, BackupStatus::Completed->value])
            ->whereNotNull('upload_id')
            ->where('updated_at', '<', $threshold)
            ->chunkById(50, function ($attempts) use ($s3): void {
                foreach ($attempts as $attempt) {
                    $this->abortAttempt($s3, $attempt);
                }
            });
    }

    private function abortAttempt(S3ClientInterface $s3, BackupAttempt $attempt): void
    {
        $backup = $attempt->backup;

        try {
            if ($backup !== null && (string) $backup->path !== '') {
                $this->abortUpload($s3, $backup, (string) $attempt->upload_id);
            }

            // Cleared so the next run doesn't try it again.
            $attempt->forceFill(['upload_id' => null]);
            if (! $attempt->status->isTerminal()) {
                $attempt->forceFill([
                    'status'        => BackupStatus::Aborted->value,
                    'finished_at'   => now(),
                    'error_message' => 'Aborted by stale multipart cleanup.',
                ]);
            }
            $attempt->save();
        } catch (\Throwable $e) {
            Log::warning('stream-backup: failed to abort stale multipart upload', [
                'backup_id'  => $attempt->backup_id,
                'attempt_id' => $attempt->id,
                'upload_id'  => $attempt->upload_id,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    private function abortUpload(S3ClientInterface $s3, Backup $backup, string $uploadId): void
    {
        try {
            $s3->abortMultipartUpload([
                'Bucket'   => config("filesystems.disks.{$backup->disk}.bucket", $backup->disk),
                'Key'      => $backup->path,
                'UploadId' => $uploadId,
            ]);
        } catch (AwsException $e) {
            // Already aborted or completed, so nothing is left behind.
            if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $e;
            }
        }
    }

    private function abort(S3ClientInterface $s3, Backup $backup): void
    {
        try {
            $this->abortUpload($s3, $backup, (string) $backup->upload_id);

            $backup->forceFill([
                'status'        => BackupStatus::Aborted->value,
                'finished_at'   => now(),
                'error_message' => 'Aborted by stale multipart cleanup.',
            ])->save();
        } catch (\Throwable $e) {
            Log::warning('stream-backup: failed to abort stale multipart upload', [
                'backup_id' => $backup->id,
                'path'      => $backup->path,
                'upload_id' => $backup->upload_id,
                'error'     => $e->getMessage(),
            ]);
        }
    }
}
