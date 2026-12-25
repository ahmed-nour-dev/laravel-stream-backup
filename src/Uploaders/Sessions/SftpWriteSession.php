<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Uploaders\Sessions;

use Ahmednour\StreamBackup\DTOs\BackupMetadata;
use phpseclib3\Net\SFTP;

final class SftpWriteSession extends WriteSession
{
    public function __construct(
        public readonly SFTP   $sftp,
        public readonly string $remotePath, // final path, only exists once complete() renames partPath to it
        public readonly string $partPath,   // staging path every chunk is written to
        BackupMetadata         $metadata,
    ) {
        parent::__construct($metadata);
    }
}