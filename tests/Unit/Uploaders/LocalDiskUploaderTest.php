<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Unit\Uploaders;

use Ahmednour\StreamBackup\Contracts\UploadDriver;
use Ahmednour\StreamBackup\DTOs\BackupMetadata;
use Ahmednour\StreamBackup\Exceptions\PipelineException;
use Ahmednour\StreamBackup\Tests\TestCase;
use Ahmednour\StreamBackup\Uploaders\LocalDiskUploader;
use Ahmednour\StreamBackup\Uploaders\Sessions\WriteSession;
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
        file_put_contents($this->root . '/' . self::PATH, 'object from an earlier attempt');
        file_put_contents($this->root . '/' . self::PATH . '.part', 'partial dump from a crashed run');
        self::assertSame(0644, $this->mode(self::PATH));
        self::assertSame(0644, $this->mode(self::PATH . '.part'));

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

    public function test_the_final_path_only_appears_on_complete(): void
    {
        $uploader = new LocalDiskUploader($this->root);
        $final    = $this->finalPath();
        $session = $this->start($uploader, 'new');

        self::assertFileDoesNotExist($final);
        self::assertFileExists($final . '.part');
        self::assertSame(0600, $this->mode(self::PATH . '.part'), 'A dump in progress must be owner-only too.');

        $result = $uploader->complete($session);

        self::assertSame($final, $result->key);
        self::assertStringEqualsFile($final, 'new');
        self::assertFileDoesNotExist($final . '.part');
    }

    public function test_a_retry_replaces_a_stale_part_file_and_an_existing_final_file(): void
    {
        $uploader = new LocalDiskUploader($this->root);
        $final    = $this->finalPath();
        file_put_contents($final . '.part', 'much longer leftover from a killed worker');
        file_put_contents($final, 'object from an earlier attempt');

        $uploader->complete($this->start($uploader, 'new'));

        self::assertStringEqualsFile($final, 'new');
    }

    public function test_abort_removes_only_the_part_file(): void
    {
        $uploader = new LocalDiskUploader($this->root);
        $final    = $this->finalPath();
        file_put_contents($final, 'object from an earlier attempt');

        $uploader->abort($this->start($uploader, 'new'));

        self::assertFileDoesNotExist($final . '.part');
        self::assertStringEqualsFile($final, 'object from an earlier attempt');
    }

    public function test_a_failed_rename_throws_and_can_still_be_aborted(): void
    {
        $uploader = new LocalDiskUploader($this->root);
        $final    = $this->finalPath();
        $session = $this->start($uploader, 'new');
        mkdir($final); // rename() cannot replace a directory with a file

        try {
            @$uploader->complete($session);
            self::fail('Expected PipelineException');
        } catch (PipelineException) {
            $uploader->abort($session);
        }

        self::assertFileDoesNotExist($final . '.part');
    }

    private function finalPath(): string
    {
        $path = $this->root . '/' . self::PATH;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        return $path;
    }

    private function write(LocalDiskUploader $uploader, string $contents): void
    {
        $uploader->complete($this->start($uploader, $contents));
    }

    private function start(LocalDiskUploader $uploader, string $contents): WriteSession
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

        return $session;
    }

    private function mode(string $path): int
    {
        clearstatcache();

        return fileperms($this->root . '/' . $path) & 0777;
    }
}
