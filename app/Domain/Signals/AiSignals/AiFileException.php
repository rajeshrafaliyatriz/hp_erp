<?php

namespace App\Domain\Signals\AiSignals;

/** A signal file that cannot be used: a stable `code` for the screen and a message written for the person who uploaded it. */
final class AiFileException extends \RuntimeException
{
    public function __construct(public readonly string $reasonCode, string $message)
    {
        parent::__construct($message);
    }
}
