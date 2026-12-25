<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Streams;

use Ahmednour\StreamBackup\Contracts\BackupStream;
use Ahmednour\StreamBackup\Exceptions\DumpFailedException;
use Ahmednour\StreamBackup\Exceptions\DumpPartialException;

/**
 * Wraps the stdout pipe of a proc_open()'d child process as a non-blocking
 * BackupStream. Stderr is drained on every read(), but read() may not be
 * called until stdout has data, so a caller that waits on stdout must also
 * call drainStderr() while it waits. Otherwise the child can fill the stderr
 * pipe and block before it writes any data.
 *
 * On close(), the process exit code is validated:
 *  - non-zero exit  => DumpFailedException
 *  - zero exit but stderr contains "ERROR" patterns => DumpPartialException
 */
final class ProcessBackupStream implements BackupStream
{
    /**
     * Upper bound for one drainStderr() call, so a child that writes to
     * stderr without pause cannot keep the caller from its timeout checks.
     */
    private const MAX_DRAIN_BYTES = 1024 * 1024;

    /**
     * How much of the end of stderr is kept. The buffer is trimmed back to
     * this size once it holds twice as much. Error messages quote all of it,
     * and must fit the 64 KB `error_message` column.
     */
    private const MAX_STDERR_BYTES = 16 * 1024;

    /** A failure that mysqldump reports on stderr while still exiting with 0. */
    private const ERROR_PATTERN = '/\b(ERROR|error\s+\d+)\b/';

    /** @var resource */
    private $process;

    /** @var resource */
    private $stdout;

    /** @var resource|null */
    private $stderr;

    private string $stderrBuffer = '';

    /** The first error line among the stderr output that was trimmed away. */
    private ?string $trimmedError = null;

    private bool $eof = false;

    private bool $closed = false;

    private ?\Closure $onProcessEnded;

    /**
     * @param resource      $process        proc_open handle
     * @param resource      $stdout         pipe 1 (already set non-blocking)
     * @param resource|null $stderr         pipe 2 (already set non-blocking), may be null if not captured
     * @param \Closure|null $onProcessEnded invoked exactly once, once the process has exited and its
     *                                      pipes/handle are closed — whether via close() or, when a
     *                                      caller kills the process resource directly without calling
     *                                      close(), via __destruct() as a safety net. Used by dumpers to
     *                                      release resources tied to the process (e.g. a credential file).
     */
    public function __construct(
        $process,
        $stdout,
        $stderr,
        private readonly string $label = 'process',
        ?\Closure $onProcessEnded = null,
    ) {
        $this->process        = $process;
        $this->stdout         = $stdout;
        $this->stderr         = $stderr;
        $this->onProcessEnded = $onProcessEnded;
    }

    public function __destruct()
    {
        $this->runOnProcessEnded();
    }

    public function read(int $length = 65536): ?string
    {
        $this->drainStderr();

        if ($this->eof) {
            return null;
        }

        $data = @fread($this->stdout, $length);

        if ($data === false) {
            return '';
        }

        if ($data === '' && feof($this->stdout)) {
            $this->eof = true;
            return null;
        }

        return $data;
    }

    public function isEof(): bool
    {
        return $this->eof;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        $this->drainStderr();

        if (is_resource($this->stdout)) {
            @fclose($this->stdout);
        }
        if (is_resource($this->stderr)) {
            @fclose($this->stderr);
        }

        try {
            $exitCode = $this->waitForExit();
        } finally {
            // The process has exited (or been terminated) and proc_close()
            // has run by this point — safe to release tied resources
            // regardless of whether the exit code check below throws.
            $this->runOnProcessEnded();
        }

        if ($exitCode !== 0) {
            throw new DumpFailedException(sprintf(
                '%s exited with code %d. stderr: %s',
                $this->label,
                $exitCode,
                trim($this->stderr()),
            ));
        }

        // mysqldump writes table-level failures to stderr while still
        // returning 0. Treat any "ERROR" marker as a hard failure.
        if ($this->trimmedError !== null || preg_match(self::ERROR_PATTERN, $this->stderrBuffer) === 1) {
            throw new DumpPartialException(sprintf(
                '%s reported errors on stderr: %s',
                $this->label,
                trim($this->stderr()),
            ));
        }
    }

    /**
     * What the process wrote to stderr. For very long output only the end is
     * kept, after the first error line of the part that was dropped.
     */
    public function stderr(): string
    {
        return $this->trimmedError === null
            ? $this->stderrBuffer
            : $this->trimmedError . "\n[...]\n" . $this->stderrBuffer;
    }

    public function label(): string
    {
        return $this->label;
    }

    /**
     * Expose the raw process and pipe resources for stream_select().
     *
     * This replaces the Reflection-based extractPipes() hack in
     * StreamPipeline, restoring Liskov compliance for BackupStream.
     */
    public function pipes(): PipeSet
    {
        return new PipeSet($this->process, $this->stdout, $this->stderr);
    }

    /**
     * Move whatever the child has written to stderr into the buffer, without
     * blocking. Safe to call at any time, including after close().
     */
    public function drainStderr(): void
    {
        if (! is_resource($this->stderr)) {
            return;
        }

        $drained = 0;

        while (
            $drained < self::MAX_DRAIN_BYTES
            && ($chunk = @fread($this->stderr, 8192)) !== false
            && $chunk !== ''
        ) {
            $this->stderrBuffer .= $chunk;
            $drained += strlen($chunk);

            if (strlen($this->stderrBuffer) > 2 * self::MAX_STDERR_BYTES) {
                $this->trimStderr();
            }
        }
    }

    private function trimStderr(): void
    {
        // Cut after a newline where there is one nearby. One further on is
        // ignored, since cutting there would leave little or nothing.
        $cut     = strlen($this->stderrBuffer) - self::MAX_STDERR_BYTES;
        $newline = strpos($this->stderrBuffer, "\n", $cut);

        if ($newline !== false && $newline - $cut < self::MAX_STDERR_BYTES / 2) {
            $cut = $newline + 1;
        }

        // Search the whole buffer, so an error that the cut splits is found.
        if (
            $this->trimmedError === null
            && preg_match(self::ERROR_PATTERN, $this->stderrBuffer, $match, PREG_OFFSET_CAPTURE) === 1
            && $match[0][1] < $cut
        ) {
            $offset = $match[0][1];
            $before = strrpos(substr($this->stderrBuffer, 0, $offset), "\n");
            $start  = max($before === false ? 0 : $before + 1, $offset - 500);
            $length = min(strcspn($this->stderrBuffer, "\n", $start), 1000);

            $this->trimmedError = mb_scrub(substr($this->stderrBuffer, $start, $length), 'UTF-8');
        }

        // Drop the rest of a UTF-8 character that the cut split, because the
        // error_message column would reject it.
        $this->stderrBuffer = ltrim(substr($this->stderrBuffer, $cut), "\x80..\xBF");
    }

    private function runOnProcessEnded(): void
    {
        if ($this->onProcessEnded === null) {
            return;
        }

        $callback             = $this->onProcessEnded;
        $this->onProcessEnded = null;
        $callback();
    }

    private function waitForExit(): int
    {
        $status = proc_get_status($this->process);

        $waitStart = microtime(true);
        while ($status['running'] && microtime(true) - $waitStart < 5.0) {
            usleep(50_000);
            $status = proc_get_status($this->process);
        }

        if ($status['running']) {
            proc_terminate($this->process);
            return -1;
        }

        $code = $status['exitcode'];
        proc_close($this->process);

        return is_int($code) ? $code : -1;
    }
}
