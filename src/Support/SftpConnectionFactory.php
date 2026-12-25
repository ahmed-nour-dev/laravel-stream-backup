<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Support;

use Ahmednour\StreamBackup\Exceptions\InvalidConfigException;
use Illuminate\Contracts\Config\Repository as Config;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

/**
 * Opens authenticated connections to the SFTP server configured under
 * `stream-backup.destination`, and resolves backup paths against its root.
 */
class SftpConnectionFactory
{
    public function __construct(
        private readonly Config $config,
    ) {
    }

    /**
     * Always opens a new connection: a cached one would go stale between
     * jobs in a long-lived queue worker.
     */
    public function connect(): SFTP
    {
        if (! class_exists(SFTP::class)) {
            throw new InvalidConfigException(
                'stream-backup: SFTP driver requires phpseclib/phpseclib. '
                . 'Please run `composer require phpseclib/phpseclib`.'
            );
        }

        $cfg  = (array) $this->config->get('stream-backup.destination', []);
        $sftp = new SFTP($cfg['host'], (int) ($cfg['port'] ?? 22));

        $authed = isset($cfg['private_key'])
            ? $sftp->login(
                $cfg['username'],
                PublicKeyLoader::load(
                    file_get_contents($cfg['private_key']),
                    $cfg['passphrase'] ?? false
                )
            )
            : $sftp->login($cfg['username'], $cfg['password'] ?? '');

        if (! $authed) {
            throw new InvalidConfigException(
                "stream-backup: SFTP authentication failed for host [{$cfg['host']}]. "
                . 'Check destination.username and destination.password / private_key.'
            );
        }

        return $sftp;
    }

    public function root(): string
    {
        return (string) $this->config->get('stream-backup.destination.root', '');
    }

    public function resolvePath(string $path): string
    {
        $path = ltrim($path, '/');
        $root = $this->root();

        return $root !== '' ? rtrim($root, '/') . '/' . $path : $path;
    }
}
