<?php

namespace App\Services\Ai\Improvement;

use App\Domain\AI\Improvement\ImprovementTarget;
use App\Domain\AI\Improvement\SampleCases;
use App\Domain\AI\ModuleAutomation\G2gIntent;

/** Decides what a person's request on the engine page means. A case checks `route` with an `equals` check. */
final class IntentRouterTarget implements ImprovementTarget, SampleCases
{
    public const KEY = 'g2g.intent_router';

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
        return 'Understanding what a request asks for';
    }

    public function basePrompt(): string
    {
        return G2gIntent::basePrompt();
    }

    public function wantsJson(): bool
    {
        return true;
    }

    public function suggestedRules(): string
    {
        return '';
    }

    public function sampleCases(): array
    {
        return array_map(static fn (array $c): array => [
            'split' => $c[0], 'input' => $c[1], 'checks' => [['type' => 'equals', 'path' => 'route', 'value' => $c[2]]],
        ], [
            ['learn', 'ketla employee na task pending chhe?', 'question'],
            ['learn', 'darroj savare overdue task ni yaadi banave evo agent banavo', 'agent'],
            ['learn', 'puru thayela daily task tapasi ne approve karo', 'task_review'],
            ['learn', 'employee na calendar task ne job role ni jawabdari sathe jodo', 'task_mapping'],
            ['learn', 'HR Manager job role mathi ek agent banavo', 'role_agent'],
            ['learn', 'Accountant na badha task kari aapo', 'role_tasks'],
            ['select', 'badhi skill mate course potani mele banavo', 'courses'],
            ['select', 'Excel par ek quiz banavi aapo', 'one_course_or_assessment'],
            ['select', 'aa application ma bug shodho', 'qa_test'],
            ['select', 'which department has the most employees?', 'question'],
            ['final', 'have a look at finished work and send back the weak ones', 'task_review'],
            ['final', 'Sales Executive nu kaam karo', 'role_tasks'],
            ['final', 'communication skill par ek course banavo', 'one_course_or_assessment'],
            ['final', 'દર સોમવારે હાજરી નો રિપોર્ટ મોકલે તેવું કંઈક ગોઠવો', 'agent'],
        ]);
    }
}
