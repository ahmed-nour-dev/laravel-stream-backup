<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Feature;

use Aws\Exception\AwsException;
use Aws\Command;
use Ahmednour\StreamBackup\Enums\BackupStatus;
use Ahmednour\StreamBackup\Jobs\AbortStaleMultipartUploads;
use Ahmednour\StreamBackup\Models\Backup;
use Ahmednour\StreamBackup\Tests\TestCase;
use Aws\S3\S3ClientInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class AbortStaleMultipartUploadsTest extends TestCase
{
    /** @var list<string> */
    private array $abortedUploadIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(__DIR__ . '/../../database/migrations/*.php') as $file) {
            (require $file)->up();
        }
    }

    private function fakeS3(?\Throwable $error = null): void
    {
        $s3 = $this->createMock(S3ClientInterface::class);
        $s3->method('__call')->willReturnCallback(function (string $name, array $args) use ($error): array {
            self::assertSame('abortMultipartUpload', $name);
            if ($error !== null) {
                throw $error;
            }
            $this->abortedUploadIds[] = $args[0]['UploadId'];

            return [];
        });
        $this->app->instance(S3ClientInterface::class, $s3);
    }

    private function uploading(string $uploadId, int $startedHoursAgo, int $updatedHoursAgo): Backup
    {
        return Backup::create([
            'attempt_group_id' => (string) Str::uuid(),
            'database_name'    => 'sbr_test_db',
            'disk'             => 's3',
            'path'             => "db/{$uploadId}.sql.gz",
            'status'           => BackupStatus::Uploading->value,
            'upload_id'        => $uploadId,
            'started_at'       => CarbonImmutable::now()->subHours($startedHoursAgo),
            'updated_at'       => CarbonImmutable::now()->subHours($updatedHoursAgo),
        ]);
    }

    public function test_it_aborts_idle_uploads_and_leaves_long_running_live_ones_alone(): void
    {
        $this->fakeS3();
        $live  = $this->uploading('live', startedHoursAgo: 10, updatedHoursAgo: 0);
        $stale = $this->uploading('stale', startedHoursAgo: 10, updatedHoursAgo: 7);

        dispatch_sync(new AbortStaleMultipartUploads());

        self::assertSame(['stale'], $this->abortedUploadIds);
        self::assertSame(BackupStatus::Uploading, $live->refresh()->status);
        self::assertSame(BackupStatus::Aborted, $stale->refresh()->status);
    }

    public function test_a_failed_abort_is_logged(): void
    {
        $this->fakeS3(new \RuntimeException('Access Denied'));
        Log::spy();
        $stale = $this->uploading('stale', startedHoursAgo: 10, updatedHoursAgo: 7);

        dispatch_sync(new AbortStaleMultipartUploads());

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $context['backup_id'] === $stale->id
                && $context['error'] === 'Access Denied')
            ->once();
        self::assertSame(BackupStatus::Uploading, $stale->refresh()->status);
    }

    public function test_it_aborts_the_upload_of_an_earlier_attempt_after_a_retry(): void
    {
        $this->fakeS3();
        $backup  = $this->uploading('current', startedHoursAgo: 10, updatedHoursAgo: 0);
        $crashed = $backup->attempts()->create([
            'attempt_number' => 1,
            'status'         => BackupStatus::Uploading->value,
            'upload_id'      => 'crashed',
            'updated_at'     => CarbonImmutable::now()->subHours(7),
        ]);
        $backup->attempts()->create([
            'attempt_number' => 2,
            'status'         => BackupStatus::Uploading->value,
            'upload_id'      => 'current',
        ]);

        dispatch_sync(new AbortStaleMultipartUploads());
        dispatch_sync(new AbortStaleMultipartUploads());

        self::assertSame(['crashed'], $this->abortedUploadIds);
        self::assertSame(BackupStatus::Aborted, $crashed->refresh()->status);
        self::assertSame(BackupStatus::Uploading, $backup->refresh()->status);
    }

    public function test_an_upload_that_is_already_gone_counts_as_aborted(): void
    {
        $this->fakeS3(new AwsException('gone', new Command('AbortMultipartUpload'), ['code' => 'NoSuchUpload']));
        $stale = $this->uploading('stale', startedHoursAgo: 10, updatedHoursAgo: 7);

        dispatch_sync(new AbortStaleMultipartUploads());

        self::assertSame(BackupStatus::Aborted, $stale->refresh()->status);
    }

    public function test_it_leaves_an_attempt_that_is_still_verifying_alone(): void
    {
        $this->fakeS3();
        $attempt = $this->uploading('current', startedHoursAgo: 10, updatedHoursAgo: 0)->attempts()->create([
            'attempt_number' => 1,
            'status'         => BackupStatus::Verifying->value,
            'upload_id'      => 'verifying',
            'updated_at'     => CarbonImmutable::now()->subHours(7),
        ]);

        dispatch_sync(new AbortStaleMultipartUploads());

        self::assertSame([], $this->abortedUploadIds);
        self::assertSame(BackupStatus::Verifying, $attempt->refresh()->status);
    }
}
