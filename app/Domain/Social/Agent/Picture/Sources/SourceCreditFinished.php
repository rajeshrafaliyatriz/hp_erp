<?php

namespace App\Domain\Social\Agent\Picture\Sources;

use RuntimeException;

/** The source's free credit (or its daily allowance) is used up. The chain parks the source so it is not asked again for a while. */
final class SourceCreditFinished extends RuntimeException
{
    /**
     * @param  int|null  $parkMinutes  rest this many minutes (null = the configured picture.park_minutes)
     * @param  bool  $untilUtcMidnight  rest until the next UTC midnight (a daily allowance)
     * @param  string  $kind  'credit' (the credit is finished) or 'busy' (too many requests, a short rest)
     */
    public function __construct(string $message = '', public readonly ?int $parkMinutes = null, public readonly bool $untilUtcMidnight = false, public readonly string $kind = 'credit')
    {
        parent::__construct($message);
    }
}
