<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Unit\Streams;

use Ahmednour\StreamBackup\Exceptions\DumpPartialException;
use Ahmednour\StreamBackup\Exceptions\DumpFailedException;
use Ahmednour\StreamBackup\Streams\ProcessBackupStream;
use PHPUnit\Framework\TestCase;

/**
 * Covers the onProcessEnded cleanup hook used by dumpers to release
 * resources (e.g. a MySQL credential file) tied to the process's lifetime —
 * see AbstractProcessDumper::releaseResources().
 */
final class ProcessBackupStreamTest extends TestCase
{
    /**
     * @return array{0: resource, 1: resource, 2: resource}
     */
    private function spawn(string $script): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(['sh', '-c', $script], $descriptors, $pipes);

        if (! is_resource($process)) {
            self::fail('Failed to start test process.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return [$process, $pipes[1], $pipes[2]];
    }

    public function test_close_invokes_the_callback_exactly_once_on_a_successful_exit(): void
    {
        [$process, $stdout, $stderr] = $this->spawn('printf hi');

        $calls  = 0;
        $stream = new ProcessBackupStream($process, $stdout, $stderr, 'test', function () use (&$calls): void {
            $calls++;
        });

        while ($stream->read() !== null) {
            // drain
        }

        $stream->close();
        $stream->close(); // idempotent — must not invoke the callback again

        self::assertSame(1, $calls);
    }

    public function test_close_invokes_the_callback_even_when_the_exit_code_is_non_zero(): void
    {
        [$process, $stdout, $stderr] = $this->spawn('exit 1');

        $calls  = 0;
        $stream = new ProcessBackupStream($process, $stdout, $stderr, 'test', function () use (&$calls): void {
            $calls++;
        });

        while ($stream->read() !== null) {
            // drain
        }

        try {
            $stream->close();
            self::fail('Expected DumpFailedException was not thrown.');
        } catch (DumpFailedException) {
            // expected — cleanup must still have run
        }

        self::assertSame(1, $calls);
    }

    public function test_callback_fires_via_destructor_when_the_process_is_killed_without_calling_close(): void
    {
        // Mirrors StreamPipeline's cancellation/timeout path, which
        // terminates and closes the raw process resource directly instead
        // of calling BackupStream::close().
        [$process, $stdout, $stderr] = $this->spawn('sleep 5');

        $calls  = 0;
        $stream = new ProcessBackupStream($process, $stdout, $stderr, 'test', function () use (&$calls): void {
            $calls++;
        });

        proc_terminate($process);
        proc_close($process);

        unset($stream);

        self::assertSame(1, $calls);
    }

    public function test_no_callback_means_close_does_not_error(): void
    {
        [$process, $stdout, $stderr] = $this->spawn('printf hi');

        $stream = new ProcessBackupStream($process, $stdout, $stderr, 'test');

        while ($stream->read() !== null) {
            // drain
        }

        $stream->close();

        self::assertTrue($stream->isEof());
    }

    /**
     * Runs a script to its end and returns the closed stream's stderr, or the
     * error that close() raised.
     */
    private function stderrOf(string $script): string
    {
        [$process, $stdout, $stderr] = $this->spawn($script);
        $stream = new ProcessBackupStream($process, $stdout, $stderr, 'test');

        while ($stream->read() !== null) {
            usleep(500);
        }

        try {
            $stream->close();
        } catch (DumpPartialException $e) {
            return $e->getMessage();
        }

        return $stream->stderr();
    }

    public function test_only_the_end_of_very_long_stderr_output_is_kept(): void
    {
        $stderr = $this->stderrOf('yes "some warning" | head -c 5000000 >&2; echo "last line" >&2');

        self::assertLessThan(40 * 1024, strlen($stderr));
        self::assertStringEndsWith("last line\n", $stderr);
    }

    public function test_an_early_error_is_still_reported_after_very_long_stderr_output(): void
    {
        $message = $this->stderrOf('echo "mysqldump: Got error 1146 on t" >&2; yes "some warning" | head -c 5000000 >&2');

        self::assertStringContainsString('reported errors on stderr: mysqldump: Got error 1146 on t', $message);
        self::assertLessThan(40 * 1024, strlen($message));
    }

    /**
     * The trim runs on a buffer whose only newline is its last byte.
     */
    public function test_the_end_of_a_very_long_line_is_kept(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'stderr');
        file_put_contents($file, str_repeat('w', 5 * 8192 - 14) . " last message\n");

        try {
            $stderr = $this->stderrOf('cat ' . escapeshellarg($file) . ' >&2');
        } finally {
            unlink($file);
        }

        self::assertStringEndsWith("last message\n", $stderr);
        self::assertGreaterThan(8 * 1024, strlen($stderr));
        self::assertLessThan(40 * 1024, strlen($stderr));
    }

    public function test_very_long_multibyte_stderr_output_stays_valid_utf8(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'stderr');
        file_put_contents($file, str_repeat('€', 1000) . ' ERROR ' . str_repeat('€', 50_000));

        try {
            $message = $this->stderrOf('cat ' . escapeshellarg($file) . ' >&2');
        } finally {
            unlink($file);
        }

        self::assertStringContainsString(' ERROR ', $message);
        self::assertTrue(mb_check_encoding($message, 'UTF-8'));
    }
}
