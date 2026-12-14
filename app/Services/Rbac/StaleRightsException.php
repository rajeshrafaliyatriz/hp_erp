<?php

namespace App\Services\Rbac;

/** Thrown when a rights save was made against a revision that is no longer the current one (RP-012). */
final class StaleRightsException extends \RuntimeException
{
    public function __construct(public readonly string $currentRevision)
    {
        parent::__construct('The rights of this role changed after they were read.');
    }
}
