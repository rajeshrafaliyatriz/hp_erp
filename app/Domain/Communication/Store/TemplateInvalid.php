<?php

namespace App\Domain\Communication\Store;

use RuntimeException;

/** A template that cannot be saved, with every problem in a plain sentence (the screen shows them next to the field). */
final class TemplateInvalid extends RuntimeException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct($problems[0] ?? 'This message cannot be saved.');
    }
}
