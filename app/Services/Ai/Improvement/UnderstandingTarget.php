<?php

namespace App\Services\Ai\Improvement;

use App\Domain\AI\Improvement\ImprovementTarget;
use App\Domain\AI\ModuleAutomation\G2gUnderstanding;

final class UnderstandingTarget implements ImprovementTarget
{
    public const KEY = 'g2g.understanding';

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
        return 'Saying what will be done before starting';
    }

    public function basePrompt(): string
    {
        return G2gUnderstanding::basePrompt();
    }

    public function wantsJson(): bool
    {
        return true;
    }
}
