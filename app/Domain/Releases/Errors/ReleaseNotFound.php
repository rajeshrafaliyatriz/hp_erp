<?php

namespace App\Domain\Releases\Errors;

use RuntimeException;

/**
 * Nothing this person may know about: an unknown version, a draft or a withdrawn release asked for by a reader, a document of a module the reader cannot open. The answer is the
 * same for all of them (404, never 403), so asking cannot reveal that a hidden release or page exists.
 */
final class ReleaseNotFound extends RuntimeException
{
    public function __construct(string $message = 'That could not be found')
    {
        parent::__construct($message);
    }
}
