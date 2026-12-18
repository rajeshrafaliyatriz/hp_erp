<?php

namespace App\Services\Fields;

use RuntimeException;

/**
 * A refusal the person should read, with the HTTP status that goes with it and, where one field is to blame, the field's name for the form to point at.
 *
 * It extends RuntimeException on purpose: the platform's own error mapper (`AiController::handle()`) turns any RuntimeException into a 422 carrying its message, so a refusal that
 * escapes a place which does not know this class still reaches the person as a sentence and never as a 500.
 */
class FieldRefusal extends RuntimeException
{
    /** @param array<string, list<string>>|null $errors field => sentences */
    public function __construct(string $message, public readonly int $status = 422, public readonly ?array $errors = null)
    {
        parent::__construct($message);
    }

    /** One field is to blame: the sentence is both the headline and the field's own message. */
    public static function field(string $field, string $message, int $status = 422): self
    {
        return new self($message, $status, [$field => [$message]]);
    }

    /** "Not found" for anything the caller may not know exists (another organisation's record or field). */
    public static function notFound(string $what = 'That field no longer exists.'): self
    {
        return new self($what, 404);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, 403);
    }
}
