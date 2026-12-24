<?php

namespace App\Domain\MasterSetup;

use RuntimeException;

/**
 * A policy could not be saved or read for a reason a person can act on. `$reason` is a short machine code (a test pins it); the message is plain words and is what the screen shows.
 * `$fields` maps a setting key to its own message, so the form can put the words next to the box.
 */
class PolicyException extends RuntimeException
{
    /**
     * @param  array<string, string>  $fields
     */
    public function __construct(public readonly string $reason, string $message, public readonly array $fields = [], public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    /** @param array<string, string> $fields */
    public static function invalid(string $message, array $fields = []): self
    {
        return new self('invalid', $message, $fields);
    }

    public static function notFound(string $message): self
    {
        return new self('not_found', $message, [], 404);
    }
}
