<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Support;

/**
 * Tells a running restore that it should stop, and tells whoever wants to stop
 * it whether that has to wait.
 *
 * Most of a restore can be cut off at any point: nothing has touched the
 * target database yet, or an open transaction rolls back by itself. A MySQL
 * import can't, because its rollback has to be carried out by the restorer
 * (see TableRestorer). It is deferred: the restorer checks isRequested()
 * between statements, rolls back and throws PipelineCancelledException.
 */
final class RestoreCancellation
{
    private bool $requested = false;

    private bool $deferred = false;

    public function request(): void
    {
        $this->requested = true;
    }

    public function isRequested(): bool
    {
        return $this->requested;
    }

    /** From here on the restore must be left to end by itself. */
    public function defer(): void
    {
        $this->deferred = true;
    }

    public function isDeferred(): bool
    {
        return $this->deferred;
    }
}
