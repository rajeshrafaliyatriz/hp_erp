<?php

namespace App\Domain\Releases\Errors;

use RuntimeException;

/**
 * A person who is not a platform owner reached something only platform owners may do. The route refuses first (the `platform.owner` middleware answers 404); the service refuses
 * again so no other caller can skip it. The controller answers THIS as 404 as well, not 403: an owner-only operation does not admit that it exists.
 */
final class ReleaseForbidden extends RuntimeException
{
    public function __construct(string $message = 'That could not be found')
    {
        parent::__construct($message);
    }
}
