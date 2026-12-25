<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Unit\Uploaders;

use Ahmednour\StreamBackup\DTOs\BackupMetadata;
use Ahmednour\StreamBackup\Exceptions\PipelineException;
use Ahmednour\StreamBackup\Uploaders\LocalDiskUploader;
use Ahmednour\StreamBackup\Uploaders\Sessions\WriteSession;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class LocalDiskUploaderTest extends TestCase
{
    private string $root;

    private string $final;

    private LocalDiskUploader $uploader;

    protected function setUp(): void
    {
        $this->root     = sys_get_temp_dir() . '/sbr_local_uploader_' . bin2hex(random_bytes(6));
        $this->final    = $this->root . '/db/backup.sql.gz';
        $this->uploader = new LocalDiskUploader($this->root);
        mkdir($this->root . '/db', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function start(string $contents): WriteSession
    {
        $session = $this->uploader->initiate(new BackupMetadata(
            backupId:  1,
            tenantId:  null,
            bucket:    '',
            path:      'db/backup.sql.gz',
            disk:      'local',
            startedAt: CarbonImmutable::now(),
        ));

        $chunk = fopen('php://temp', 'r+b');
        fwrite($chunk, $contents);
        rewind($chunk);
        $this->uploader->uploadChunk($session, 1, $chunk, strlen($contents));

        return $session;
    }

    public function test_the_final_path_only_appears_on_complete(): void
    {
        $session = $this->start('new');

        self::assertFileDoesNotExist($this->final);
        self::assertFileExists($this->final . '.part');

        $result = $this->uploader->complete($session);

        self::assertSame($this->final, $result->key);
        self::assertStringEqualsFile($this->final, 'new');
        self::assertFileDoesNotExist($this->final . '.part');
    }

    public function test_a_retry_replaces_a_stale_part_file_and_an_existing_final_file(): void
    {
        file_put_contents($this->final . '.part', 'much longer leftover from a killed worker');
        file_put_contents($this->final, 'object from an earlier attempt');

        $this->uploader->complete($this->start('new'));

        self::assertStringEqualsFile($this->final, 'new');
    }

    public function test_abort_removes_only_the_part_file(): void
    {
        file_put_contents($this->final, 'object from an earlier attempt');

        $this->uploader->abort($this->start('new'));

        self::assertFileDoesNotExist($this->final . '.part');
        self::assertStringEqualsFile($this->final, 'object from an earlier attempt');
    }

    public function test_a_failed_rename_throws_and_can_still_be_aborted(): void
    {
        $session = $this->start('new');
        mkdir($this->final); // rename() cannot replace a directory with a file

        try {
            @$this->uploader->complete($session);
            self::fail('Expected PipelineException');
        } catch (PipelineException) {
            $this->uploader->abort($session);
        }

        self::assertFileDoesNotExist($this->final . '.part');
    }
}
