<?php

namespace App\Services\Ai\Improvement;

use App\Domain\AI\Improvement\ImprovementTarget;
use App\Domain\AI\ModuleAutomation\G2gTaskReviewer;

final class TaskReviewTarget implements ImprovementTarget
{
    public const KEY = 'g2g.task_review';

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
        return 'Checking completed tasks';
    }

    public function basePrompt(): string
    {
        return G2gTaskReviewer::basePrompt();
    }

    public function wantsJson(): bool
    {
        return true;
    }
}
