<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Unit\Uploaders;

use Ahmednour\StreamBackup\Contracts\UploadDriver;
use Ahmednour\StreamBackup\DTOs\BackupMetadata;
use Ahmednour\StreamBackup\Tests\TestCase;
use Ahmednour\StreamBackup\Uploaders\LocalDiskUploader;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;

final class LocalDiskUploaderTest extends TestCase
{
    private const PATH = 'tenant/db/2026/backup.sql.gz';

    private string $root;

    private int $umask;

    protected function setUp(): void
    {
        parent::setUp();

        // The usual server default, under which plain fopen() gives 0644.
        $this->umask = umask(0022);
        $this->root  = sys_get_temp_dir() . '/stream-backup-local-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0755);
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        (new Filesystem())->deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_backup_file_and_new_directories_are_owner_only_by_default(): void
    {
        $this->write(new LocalDiskUploader($this->root), 'dump');

        self::assertSame('dump', file_get_contents($this->root . '/' . self::PATH));
        self::assertSame(0600, $this->mode(self::PATH));
        self::assertSame(0700, $this->mode('tenant'));
        self::assertSame(0700, $this->mode('tenant/db'));
        self::assertSame(0700, $this->mode('tenant/db/2026'));
    }

    public function test_existing_directory_and_the_process_umask_are_left_alone(): void
    {
        $uploader = new LocalDiskUploader($this->root);
        $uploader->preflight();
        $this->write($uploader, 'dump');

        self::assertSame(0755, $this->mode(''));
        self::assertSame(0022, umask());
    }

    public function test_retry_tightens_a_file_left_by_an_earlier_attempt(): void
    {
        mkdir(dirname($this->root . '/' . self::PATH), 0755, true);
        file_put_contents($this->root . '/' . self::PATH, 'partial dump from a crashed run');
        self::assertSame(0644, $this->mode(self::PATH));

        $this->write(new LocalDiskUploader($this->root), 'dump');

        self::assertSame('dump', file_get_contents($this->root . '/' . self::PATH));
        self::assertSame(0600, $this->mode(self::PATH));
    }

    public function test_configured_modes_reach_the_uploader_through_the_container(): void
    {
        config()->set('stream-backup.destination.driver', 'local');
        config()->set('stream-backup.destination.file_mode', '0640');
        config()->set('stream-backup.destination.directory_mode', '0750');
        config()->set('stream-backup.default_disk', 'backups');
        config()->set('filesystems.disks.backups', ['driver' => 'local', 'root' => $this->root]);

        $uploader = $this->app->make(UploadDriver::class);
        self::assertInstanceOf(LocalDiskUploader::class, $uploader);
        $this->write($uploader, 'dump');

        self::assertSame(0640, $this->mode(self::PATH));
        self::assertSame(0750, $this->mode('tenant/db/2026'));
    }

    private function write(LocalDiskUploader $uploader, string $contents): void
    {
        $session = $uploader->initiate(new BackupMetadata(
            backupId:  1,
            tenantId:  null,
            bucket:    '',
            path:      self::PATH,
            disk:      'local',
            startedAt: CarbonImmutable::now(),
        ));

        $body = fopen('php://temp', 'r+b');
        fwrite($body, $contents);
        rewind($body);

        $uploader->uploadChunk($session, 1, $body, strlen($contents));
        $uploader->complete($session);
    }

    private function mode(string $path): int
    {
        clearstatcache();

        return fileperms($this->root . '/' . $path) & 0777;
    }
}
