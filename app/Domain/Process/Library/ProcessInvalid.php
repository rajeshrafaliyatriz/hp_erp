<?php

namespace App\Domain\Process\Library;

use RuntimeException;

/** The request cannot be done as asked; `errors()` says where, field by field or step by step. (HTTP 422) */
class ProcessInvalid extends RuntimeException
{
    /** @param  array<string, mixed>|list<mixed>|null  $errors */
    public function __construct(string $message, private readonly ?array $errors = null)
    {
        parent::__construct($message);
    }

    /** @return array<string, mixed>|list<mixed>|null */
    public function errors(): ?array
    {
        return $this->errors;
    }
}
