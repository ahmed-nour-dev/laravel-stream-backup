<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Support;

use Ahmednour\StreamBackup\Models\Backup;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes a backup's remote object from wherever the uploader put it.
 *
 * SFTP uploads go to the server in `stream-backup.destination`, not to a
 * Laravel disk, so they must be deleted there too. Every other destination
 * goes through the backup's own disk.
 */
final class RemoteObjectDeleter
{
    public function __construct(
        private readonly Config $config,
        private readonly SftpConnectionFactory $sftpConnections,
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
        if ($this->config->get('stream-backup.destination.driver', 's3') === 'sftp') {
            $this->deleteFromSftp((string) $backup->path);

            return;
        }

        // A disk with `'throw' => false` returns false instead of throwing.
        if (Storage::disk($backup->disk)->delete($backup->path) === false) {
            throw new \RuntimeException(sprintf(
                "Disk '%s' reported that '%s' could not be deleted.",
                (string) $backup->disk,
                $backup->path,
            ));
        }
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
