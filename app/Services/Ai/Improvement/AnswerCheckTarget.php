<?php

namespace App\Services\Ai\Improvement;

use App\Domain\AI\Improvement\ImprovementTarget;
use App\Domain\AI\ModuleAutomation\G2gAnswerCheck;

final class AnswerCheckTarget implements ImprovementTarget
{
    public const KEY = 'g2g.answer_check';

    public function key(): string
    {
        return self::KEY;
    }

    public function product(): string
    {
        return 'people_competency';
    }

    public function label(): string
    {
        return 'Checking an answer before it is shown';
    }

    public function basePrompt(): string
    {
        return G2gAnswerCheck::basePrompt();
    }

    public function wantsJson(): bool
    {
        return true;
    }
}
