<?php

namespace App\Services\Ai\Improvement;

use App\Domain\AI\Improvement\ImprovementTarget;
use App\Domain\AI\ModuleAutomation\G2gCourseIntent;

final class CourseIntentTarget implements ImprovementTarget
{
    public const KEY = 'g2g.course_intent';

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
        return 'Recognising a request to make courses';
    }

    public function basePrompt(): string
    {
        return G2gCourseIntent::basePrompt();
    }

    public function wantsJson(): bool
    {
        return true;
    }
}
