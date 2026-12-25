<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Unit\Pipelines;

use Ahmednour\StreamBackup\Contracts\CompressionDriver;
use Ahmednour\StreamBackup\Contracts\UploadDriver;
use Ahmednour\StreamBackup\DTOs\BackupContext;
use Ahmednour\StreamBackup\DTOs\BackupMetadata;
use Ahmednour\StreamBackup\DTOs\UploadResult;
use Ahmednour\StreamBackup\Dumpers\AbstractProcessDumper;
use Ahmednour\StreamBackup\Dumpers\DumperFactory;
use Ahmednour\StreamBackup\Encryption\EncryptionFactory;
use Ahmednour\StreamBackup\Exceptions\IdleTimeoutExceededException;
use Ahmednour\StreamBackup\Pipelines\StreamPipeline;
use Ahmednour\StreamBackup\Support\BinaryLocator;
use Ahmednour\StreamBackup\Support\EncryptionKeyResolver;
use Ahmednour\StreamBackup\Support\TimeoutGuard;
use Ahmednour\StreamBackup\Tests\TestCase;
use Ahmednour\StreamBackup\Uploaders\Sessions\WriteSession;
use Carbon\CarbonImmutable;

/**
 * A process that fills its stderr pipe (64 KB on Linux) before writing to
 * stdout must not block the pipeline, which waits only on stdout (issue #79).
 */
final class StreamPipelineStderrTest extends TestCase
{
    /** Writes 200 KB to stderr, more than the pipe can hold. */
    private const NOISE = 'head -c 204800 /dev/zero | tr "\0" w >&2; ';

    public function test_dump_that_fills_stderr_before_any_data_completes(): void
    {
        $uploader = $this->runPipeline(self::NOISE . 'echo data', 'cat');

        self::assertSame("data\n", $uploader->uploaded);
        self::assertTrue($uploader->completed);
    }

    public function test_compressor_that_fills_stderr_before_any_data_completes(): void
    {
        $uploader = $this->runPipeline('echo data', self::NOISE . 'cat');

        self::assertSame("data\n", $uploader->uploaded);
        self::assertTrue($uploader->completed);
    }

    public function test_idle_timeout_error_includes_the_end_of_both_processes_stderr(): void
    {
        try {
            $this->runPipeline(
                self::NOISE . 'echo waiting for lock >&2; exec sleep 30',
                'echo compressor note >&2; exec cat',
                idleTimeout: 2,
            );
            self::fail('Expected IdleTimeoutExceededException was not thrown.');
        } catch (IdleTimeoutExceededException $e) {
            self::assertStringContainsString('stalled', $e->getMessage());
            self::assertStringContainsString('waiting for lock', $e->getMessage());
            self::assertStringContainsString('fake-compressor stderr: compressor note', $e->getMessage());
            self::assertLessThan(5000, strlen($e->getMessage()));
        }
    }

    public function test_endless_stderr_output_does_not_prevent_the_idle_timeout(): void
    {
        $this->expectException(IdleTimeoutExceededException::class);

        $this->runPipeline('cat /dev/zero >&2; true', 'cat', idleTimeout: 1);
    }

    private function runPipeline(string $dumpScript, string $compressScript, int $idleTimeout = 5): RecordingUploadDriverForStderrTest
    {
        $config  = $this->app->make('config');
        $factory = $this->app->make(DumperFactory::class);
        $factory->extend('fake-script', fn () => new ScriptFakeDumper(new BinaryLocator(), $config, $dumpScript));

        $uploader = new RecordingUploadDriverForStderrTest();

        $pipeline = new StreamPipeline(
            dumperFactory:     $factory,
            compression:       new ScriptFakeCompressionDriver($compressScript),
            encryptionFactory: $this->app->make(EncryptionFactory::class),
            keyResolver:       $this->app->make(EncryptionKeyResolver::class),
            uploader:          $uploader,
            config:            $config,
        );

        $pipeline->run(
            new BackupContext(
                tenantId:       null,
                databaseName:   'fake',
                connectionName: 'testing',
                disk:           's3',
                driver:         'fake-script',
            ),
            new BackupMetadata(
                backupId:  1,
                tenantId:  null,
                bucket:    'test-bucket',
                path:      'backups/fake.sql.gz',
                disk:      's3',
                startedAt: CarbonImmutable::now(),
            ),
            timeoutGuard: new TimeoutGuard(maxRuntimeSeconds: 0, idleTimeoutSeconds: $idleTimeout),
        );

        return $uploader;
    }
}

final class ScriptFakeDumper extends AbstractProcessDumper
{
    public function __construct(BinaryLocator $locator, \Illuminate\Contracts\Config\Repository $config, private readonly string $script)
    {
        parent::__construct($locator, $config);
    }

    protected function buildCommand(BackupContext $context): array
    {
        return ['sh', '-c', $this->script];
    }

    public function name(): string
    {
        return 'fake-script';
    }
}

final class ScriptFakeCompressionDriver implements CompressionDriver
{
    public function __construct(private readonly string $script)
    {
    }

    public function buildCommand(): array
    {
        return ['sh', '-c', $this->script];
    }

    public function buildDecompressCommand(): array
    {
        return ['cat'];
    }

    public function name(): string
    {
        return 'fake-compressor';
    }
}

final class RecordingUploadDriverForStderrTest implements UploadDriver
{
    public string $uploaded = '';

    public bool $completed = false;

    public function preflight(): void
    {
    }

    public function initiate(BackupMetadata $metadata): WriteSession
    {
        return new class ($metadata) extends WriteSession {
        };
    }

    public function uploadChunk(WriteSession $session, int $chunkNumber, $body, int $size): void
    {
        $this->uploaded .= stream_get_contents($body);
    }

    public function complete(WriteSession $session): UploadResult
    {
        $this->completed = true;

        return new UploadResult(
            bucket:          $session->metadata->bucket,
            key:             $session->metadata->path,
            sizeBytes:       $session->totalBytes(),
            partCount:       $session->partCount(),
            durationSeconds: 0.0,
            checksum:        '',
        );
    }

    public function abort(WriteSession $session): void
    {
    }
}
