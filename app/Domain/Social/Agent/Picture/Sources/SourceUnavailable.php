<?php

namespace App\Domain\Social\Agent\Picture\Sources;

use RuntimeException;

/** The source did not give a picture this time (down, too slow, an error page instead of an image). Try the next source now. */
final class SourceUnavailable extends RuntimeException
{
    /**
     * @param  string  $kind  'down' (no answer, or an error answer) or 'unusable' (it answered, but not with a picture we can use: too small, too big, broken)
     */
    public function __construct(string $message = '', public readonly string $kind = 'down')
    {
        parent::__construct($message);
    }
}
