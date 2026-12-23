<?php

namespace App\Domain\Releases\Errors;

use RuntimeException;

/** A save carried a `rev` that is no longer the release's: somebody saved first. Answered 409; nothing was written. */
final class ReleaseConflict extends RuntimeException
{
    public function __construct(string $message = 'Someone else changed this release. Reload it and try again')
    {
        parent::__construct($message);
    }
}
