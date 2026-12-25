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
    public function __construct(
        private readonly string $root = '',
    ) {}

    private function resolvePath(string $path): string
    {
        $path = ltrim($path, '/');
        return $this->root !== '' ? rtrim($this->root, '/') . '/' . $path : $path;
    }

    public function preflight(): void
    {
        $testPath = $this->resolvePath('.stream-backup-preflight-' . \Illuminate\Support\Str::random(16));
        $dir = dirname($testPath);

        try {
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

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
        $dir = dirname($fullPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // Stage into a .part file so a worker killed mid-stream never leaves
        // a partial backup at the final path. 'wb' truncates a stale one.
        $partPath = $fullPath . '.part';

        $handle = fopen($partPath, 'wb');
        if (! is_resource($handle)) {
            throw new PipelineException("Cannot open local path for writing: {$partPath}");
        }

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