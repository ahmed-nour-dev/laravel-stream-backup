<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Tests\Unit\Support;

use Ahmednour\StreamBackup\Support\SigtermTrap;
use PHPUnit\Framework\TestCase;

final class SigtermTrapTest extends TestCase
{
    private mixed $original = null;

    private int $workerSignals = 0;

    protected function setUp(): void
    {
        if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
            self::markTestSkipped('Requires the pcntl and posix extensions.');
        }

        $this->original = pcntl_signal_get_handler(SIGTERM);
        pcntl_signal(SIGTERM, function (): void {
            $this->workerSignals++;
        });
    }

    protected function tearDown(): void
    {
        pcntl_signal(SIGTERM, $this->original ?? SIG_DFL);
    }

    public function test_a_signal_during_the_job_reaches_the_job_first_and_the_worker_afterwards(): void
    {
        $jobSignals = 0;
        $trap = new SigtermTrap(function () use (&$jobSignals): void {
            $jobSignals++;
        });

        posix_kill(getmypid(), SIGTERM);

        self::assertTrue($trap->received());
        self::assertSame([1, 0], [$jobSignals, $this->workerSignals]);

        $trap->restore();
        $trap->restore();

        self::assertSame([1, 1], [$jobSignals, $this->workerSignals]);
    }

    public function test_a_signal_after_the_job_reaches_only_the_worker(): void
    {
        $trap = new SigtermTrap(static fn () => self::fail('The job is over.'));
        $trap->restore();

        self::assertSame(0, $this->workerSignals);

        posix_kill(getmypid(), SIGTERM);

        self::assertFalse($trap->received());
        self::assertSame(1, $this->workerSignals);
    }
}
