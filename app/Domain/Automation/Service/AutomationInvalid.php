<?php

namespace App\Domain\Automation\Service;

use RuntimeException;

/** The definition or the request is not valid. `errors()` is field => one plain sentence, exactly as the builder shows them. (HTTP 422) */
class AutomationInvalid extends RuntimeException
{
    /** @param  array<string, string>  $errors */
    public function __construct(private readonly array $errors, string $message = 'Some things need fixing before this can be saved.')
    {
        parent::__construct($message);
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
