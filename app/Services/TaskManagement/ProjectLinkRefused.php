<?php

namespace App\Services\TaskManagement;

/** Thrown inside a transaction to undo a task that could not be put in its project, carrying the HTTP code to answer with. */
class ProjectLinkRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly int $httpCode)
    {
        parent::__construct($message);
    }
}
