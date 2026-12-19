<?php

namespace App\Support\Queue;

use RuntimeException;

/**
 * What a job that handles a secret throws instead of the original exception: same class name in the message,
 * the secret replaced, and no `previous` link, because failed_jobs stores the whole exception string, chain included.
 */
final class JobFailure extends RuntimeException
{
    public function __construct(public readonly string $originalClass, string $redactedMessage)
    {
        parent::__construct($originalClass.': '.$redactedMessage);
    }
}
