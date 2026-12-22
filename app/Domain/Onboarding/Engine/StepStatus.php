<?php

namespace App\Domain\Onboarding\Engine;

use App\Domain\Onboarding\Catalogue\Step;

/**
 * What the engine found for one step and one person: `done` | `todo` | `waiting` | `skipped` (CONTRACT.md section 4), the sentence and numbers the proof gave,
 * the prerequisite a waiting step is waiting on, and the manual state that is in force (only one that is: a stale row the data has overtaken is not carried).
 */
final readonly class StepStatus
{
    public const DONE = 'done';

    public const TODO = 'todo';

    public const WAITING = 'waiting';

    public const SKIPPED = 'skipped';

    public function __construct(
        public string $status,
        public ?string $detail = null,
        public ?int $have = null,
        public ?int $need = null,
        public ?Step $waitingOn = null,
        public ?object $state = null,
    ) {
    }

    public function isFinished(): bool
    {
        return $this->status === self::DONE || $this->status === self::SKIPPED;
    }
}
