<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Uploaders;

use Ahmednour\StreamBackup\Contracts\UploadDriver;
use Ahmednour\StreamBackup\DTOs\BackupMetadata;
use Ahmednour\StreamBackup\DTOs\UploadResult;
use Ahmednour\StreamBackup\Exceptions\PipelineException;
use Ahmednour\StreamBackup\Uploaders\Sessions\LocalWriteSession;
use Ahmednour\StreamBackup\Uploaders\Sessions\WriteSession;

final class LocalDiskUploader implements UploadDriver
{
    /**
     * @param  int  $fileMode  chmod mode of every backup file (e.g. 0600).
     * @param  int  $directoryMode  chmod mode of directories created on demand
     *                              (e.g. 0700). Existing directories are left alone.
     */
    public function __construct(
        private readonly string $root = '',
        private readonly int $fileMode = 0600,
        private readonly int $directoryMode = 0700,
    ) {}

    private function resolvePath(string $path): string
    {
        $path = ltrim($path, '/');
        return $this->root !== '' ? rtrim($this->root, '/') . '/' . $path : $path;
    }

    private function ensureDirectoryExists(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        // Clear the umask so $directoryMode applies exactly, to every level.
        $umask = umask(0);

        try {
            mkdir($dir, $this->directoryMode, true);
        } finally {
            umask($umask);
        }
    }

    public function preflight(): void
    {
        $testPath = $this->resolvePath('.stream-backup-preflight-' . \Illuminate\Support\Str::random(16));
        $dir = dirname($testPath);

        try {
            $this->ensureDirectoryExists($dir);

            if (file_put_contents($testPath, 'pre-flight check') === false) {
                throw new \RuntimeException('file_put_contents() returned false.');
            }

            @unlink($testPath);
        } catch (\Throwable $e) {
            throw new \RuntimeException("Pre-flight check failed for local path '{$this->root}'. The path may be unreachable, read-only, or lack delete permissions.", 0, $e);
        }
    }

    public function initiate(BackupMetadata $metadata): WriteSession
    {
        $fullPath = $this->resolvePath($metadata->path);
        $this->ensureDirectoryExists(dirname($fullPath));

        // Stage into a .part file so a worker killed mid-stream never leaves
        // a partial backup at the final path. 'wb' truncates a stale one.
        $partPath = $fullPath . '.part';

        // Create the file owner-only from the start: with a plain fopen() + chmod(),
        // another local account could open it in between and keep reading.
        $umask = umask(0077);

        try {
            $handle = fopen($partPath, 'wb');
        } finally {
            umask($umask);
        }

        if (! is_resource($handle)) {
            throw new PipelineException("Cannot open local path for writing: {$partPath}");
        }

        // Also covers a .part left behind by an earlier attempt, which keeps its
        // old mode. complete() renames the file, so the final path gets this mode.
        @chmod($partPath, $this->fileMode);

        return new LocalWriteSession($handle, $fullPath, $partPath, $metadata);
    }

    public function uploadChunk(WriteSession $session, int $chunkNumber, $body, int $size): void
    {
        assert($session instanceof LocalWriteSession);

        if (stream_copy_to_stream($body, $session->handle) === false) {
            throw new PipelineException("Local write failed on chunk {$chunkNumber}.");
        }

        $session->recordChunk($size);
    }

    public function complete(WriteSession $session): UploadResult
    {
        assert($session instanceof LocalWriteSession);

        $flushed = fflush($session->handle);
        $closed  = fclose($session->handle);
        if (! $flushed || ! $closed) {
            throw new PipelineException("Failed to flush local backup file: {$session->partPath}");
        }

        if (! rename($session->partPath, $session->localPath)) {
            throw new PipelineException("Failed to move '{$session->partPath}' to '{$session->localPath}'.");
        }

        return $this->buildResult($session);
    }

    public function abort(WriteSession $session): void
    {
        assert($session instanceof LocalWriteSession);

        // complete() may already have closed the handle before failing.
        if (is_resource($session->handle)) {
            fclose($session->handle);
        }

        @unlink($session->partPath);
    }

    private function buildResult(LocalWriteSession $session): UploadResult
    {
        $duration = max(0.0, microtime(true) - $session->metadata->startedAt->getTimestamp());

        return new UploadResult(
            bucket:          '',
            key:             $session->localPath,
            sizeBytes:       $session->totalBytes(),
            partCount:       $session->partCount(),
            durationSeconds: $duration,
            checksum:        '',
        );
    }
}