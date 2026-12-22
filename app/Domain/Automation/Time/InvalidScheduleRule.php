<?php

declare(strict_types=1);

namespace App\Domain\Automation\Time;

/**
 * A schedule rule was refused. errors() holds one plain sentence per field (the field names are the keys of the rule document), so a screen can put each
 * sentence next to the box it belongs to. The exception's own message is those sentences joined, for a log or an API answer that has no field to point at.
 */
final class InvalidScheduleRule extends \InvalidArgumentException
{
    /** @param array<string, string> $errors field => one plain sentence a non-technical person can act on */
    public function __construct(private readonly array $errors)
    {
        parent::__construct($errors === [] ? 'The schedule is not valid.' : implode(' ', array_values($errors)));
    }

    /** @return array<string, string> field => one plain sentence a non-technical person can act on */
    public function errors(): array
    {
        return $this->errors;
    }
}
