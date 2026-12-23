<?php

namespace App\Services\Help;

use RuntimeException;

/**
 * A refusal somebody chose the words of: safe to show a person as it is. Anything that is NOT one of these (a database error, say, which is also a RuntimeException) is the
 * program's problem and is answered with a fixed sentence by HelpGuideController::handle().
 */
final class HelpGuideRefusal extends RuntimeException
{
    /** @param  array<string, mixed>  $errors */
    public function __construct(public readonly string $sentence, public readonly int $status = 422, public readonly array $errors = [])
    {
        parent::__construct($sentence, $status);
    }

    public static function notFound(string $what = 'That guide'): self
    {
        return new self($what . ' was not found.', 404);
    }

    public static function forbidden(string $sentence = 'Your role may not do this.'): self
    {
        return new self($sentence, 403);
    }
}
