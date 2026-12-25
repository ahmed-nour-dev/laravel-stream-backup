<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Support;

use Ahmednour\StreamBackup\Models\Backup;
use Aws\S3\S3ClientInterface;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes a backup's remote object from wherever the uploader put it.
 *
 * SFTP uploads go to the server in `stream-backup.destination`, not to a
 * Laravel disk, so they must be deleted there too. Every other destination
 * goes through the backup's own disk, plus the place the uploader really used
 * where that differs. Deleting a file that is already gone counts as success,
 * so looking only in the wrong place would lose track of the file.
 */
final class RemoteObjectDeleter
{
    public function __construct(
        private readonly Config $config,
        private readonly SftpConnectionFactory $sftpConnections,
        private readonly Container $container,
    ) {
    }

    /**
     * Returns normally only when the object is gone (including when it was
     * already missing).
     *
     * @throws \Throwable when the object could not be deleted
     */
    public function delete(Backup $backup): void
    {
        $driver = $this->config->get('stream-backup.destination.driver', 's3');

        if ($driver === 'sftp') {
            $this->deleteFromSftp((string) $backup->path);

            return;
        }

        $this->deleteFromDisk((string) $backup->disk, (string) $backup->path);

        if ($driver === 'local') {
            // LocalDiskUploader always writes below the default disk's root,
            // also for a tenant that has its own `disk`.
            $defaultDisk = (string) $this->config->get('stream-backup.default_disk', 'local');

            if ($defaultDisk !== (string) $backup->disk) {
                $this->deleteFromDisk($defaultDisk, (string) $backup->path);
            }
        } elseif ($driver === 's3') {
            $this->deleteExactS3Key($backup);
        }
    }

    private function deleteFromDisk(string $disk, string $path): void
    {
        // A disk with `'throw' => false` returns false instead of throwing.
        if (Storage::disk($disk)->delete($path) === false) {
            throw new \RuntimeException("Disk '{$disk}' reported that '{$path}' could not be deleted.");
        }
    }

    /**
     * S3MultipartUploader uses the path as the key, as is. A Laravel S3 disk
     * adds its `root` or `prefix` and collapses "//", so it can point at a
     * different key and report success without deleting the backup.
     */
    private function deleteExactS3Key(Backup $backup): void
    {
        $disk = (array) $this->config->get("filesystems.disks.{$backup->disk}", []);
        $path = (string) $backup->path;

        if (($disk['driver'] ?? null) !== 's3'
            || (trim((string) ($disk['root'] ?? ''), '/') === ''
                && trim((string) ($disk['prefix'] ?? ''), '/') === ''
                && ! str_contains($path, '//'))
        ) {
            return;
        }

        $this->container->make(S3ClientInterface::class)->deleteObject([
            'Bucket' => $disk['bucket'] ?? $backup->disk,
            'Key'    => $path,
        ]);
    }

    private function deleteFromSftp(string $path): void
    {
        $sftp       = $this->sftpConnections->connect();
        $remotePath = $this->sftpConnections->resolvePath($path);

        if ($sftp->delete($remotePath, false)) {
            return;
        }

        $error = (string) $sftp->getLastSFTPError();

        // file_exists() also returns false on a dropped connection or a
        // permission error, so only an explicit "no such file" from the
        // server counts as already deleted.
        if (! $sftp->file_exists($remotePath) && $this->isMissingFileError((string) $sftp->getLastSFTPError())) {
            return;
        }

        throw new \RuntimeException(sprintf(
            "SFTP server could not delete '%s': %s",
            $remotePath,
            $error !== '' ? $error : 'unknown error',
        ));
    }

    private function isMissingFileError(string $error): bool
    {
        return str_contains($error, 'NO_SUCH_FILE') || str_contains($error, 'NO_SUCH_PATH');
    }
}
