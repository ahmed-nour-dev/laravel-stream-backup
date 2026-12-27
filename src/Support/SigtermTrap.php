<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Support;

/**
 * Handles SIGTERM for the length of one job, then hands it back.
 *
 * Laravel's queue worker has a SIGTERM handler of its own, which makes it quit
 * after the current job. A job that replaces it must put it back, or the
 * worker no longer reacts to SIGTERM (or reacts with this job's handler) for
 * as long as it lives, and must tell it about a signal that arrived meanwhile.
 *
 * Does nothing without the pcntl extension.
 */
final class SigtermTrap
{
    private bool $installed = false;

    private bool $received = false;

    /** @var callable|int|string|null */
    private mixed $previous = null;

    /**
     * @param (\Closure(): void)|null $onSignal Called each time SIGTERM arrives.
     */
    public function __construct(?\Closure $onSignal = null)
    {
        if (! function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);

        $this->previous  = pcntl_signal_get_handler(SIGTERM);
        $this->installed = true;

        pcntl_signal(SIGTERM, function () use ($onSignal): void {
            $this->received = true;

            if ($onSignal !== null) {
                $onSignal();
            }
        });
    }

    public function received(): bool
    {
        return $this->received;
    }

    /**
     * Put the previous handler back and pass on a signal that arrived since.
     */
    public function restore(): void
    {
        if (! $this->installed) {
            return;
        }

        $this->installed = false;
        pcntl_signal(SIGTERM, $this->previous ?? SIG_DFL);

        if ($this->received && is_callable($this->previous)) {
            ($this->previous)(SIGTERM);
        }
    }
}
