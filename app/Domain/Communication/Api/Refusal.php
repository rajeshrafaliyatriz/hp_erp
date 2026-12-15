<?php

namespace App\Domain\Communication\Api;

use RuntimeException;

/**
 * "No", in a sentence a person can read, with the HTTP status that goes with it and (for a form) the sentence under each field it is about. The Communication controllers turn
 * it into the platform envelope; nothing else in this folder knows what HTTP is.
 *
 * It is NOT caught by the platform base controller's own "a RuntimeException is a 422 with its message" rule on purpose: that rule would also show a database error's text to
 * a person, and this class is the only way a sentence reaches the screen from here.
 */
final class Refusal extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  bare field name => sentences (never `fields.server`)
     */
    public function __construct(public readonly string $sentence, public readonly int $status = 422, public readonly array $errors = [])
    {
        parent::__construct($sentence);
    }

    public static function notFound(string $what = 'That was not found.'): self
    {
        return new self($what, 404);
    }

    public static function conflict(string $sentence): self
    {
        return new self($sentence, 409);
    }

    /** @param  array<string, string|list<string>>  $errors */
    public static function invalid(string $sentence, array $errors): self
    {
        return new self($sentence, 422, array_map(static fn ($e): array => array_values((array) $e), $errors));
    }
}
