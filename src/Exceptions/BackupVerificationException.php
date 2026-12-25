<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Exceptions;

use RuntimeException;

/**
 * The remote object was read successfully and is confirmed not to be the
 * backup that was streamed: wrong size, wrong checksum, or wrong leading
 * bytes.
 *
 * `backup:reconcile --clean` deletes objects on the strength of this
 * exception, so never throw it when the object could not be inspected
 * (network, authentication or configuration errors).
 */
class BackupVerificationException extends RuntimeException
{
}
