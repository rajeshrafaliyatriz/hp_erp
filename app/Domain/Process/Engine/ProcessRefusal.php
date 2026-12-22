<?php

namespace App\Domain\Process\Engine;

/**
 * The engine said no, and why, in a sentence a person can read (Docs/platform-services/process-builder/CONTRACT.md section 5: "a domain refusal is a RuntimeException -> 422
 * with its sentence").
 *
 * It is a plain `RuntimeException`, so the new API answers 422 with the message without knowing about this class. The old Department routes keep the exact status each of their
 * refusals has always had (404 for a run that is not there, 403 for a step that is somebody else's, 500 for a version with no Start) by reading `$status`; `$errors` carries what
 * a screen can offer instead (the names of the ways a decision may go).
 */
final class ProcessRefusal extends \RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(string $message, public readonly int $status = 422, public readonly array $errors = [])
    {
        parent::__construct($message, $status);
    }

    public static function notFound(string $message): self
    {
        return new self($message, 404);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, 403);
    }

    /** @param list<string> $errors */
    public static function invalid(string $message, array $errors = []): self
    {
        return new self($message, 422, $errors);
    }
}
