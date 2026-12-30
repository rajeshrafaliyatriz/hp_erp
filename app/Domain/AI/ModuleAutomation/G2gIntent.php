<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Improvement\RunLog;
use App\Domain\AI\Improvement\ActiveRules;
use App\Services\Ai\Improvement\IntentRouterTarget;
use Throwable;

/**
 * Reads the whole requirement and says what the person means, before any keyword rule gets a say. Words like "agent",
 * "job role" or "task" appear in very different requests; only the meaning tells them apart.
 *
 * Null when the model cannot say: the engine then falls back to its wording rules.
 */
class G2gIntent
{
    public const ROUTES = [
        'question' => 'wants information, a list, a count, a check or a report from the data, or wants one piece of work done now',
        'agent' => 'wants an agent or automation built (for example something repeated every day or week) for work that none of the routes below does',
        'task_review' => 'wants completed daily tasks checked and then approved, or sent back with remarks',
        'task_mapping' => 'wants employees\' daily or calendar tasks linked / mapped to the official tasks or responsibilities of their job role',
        'role_agent' => 'wants an agent made FROM a particular job role (to do what that role does), or the job roles that can become one',
        'role_tasks' => 'NAMES one job role and wants that role\'s recorded tasks carried out',
        'courses' => 'wants courses created automatically from competencies, skills or job roles',
        'one_course_or_assessment' => 'wants one course, quiz or assessment created',
        'qa_test' => 'wants this application tested for errors and bugs',
    ];

    /** @param (callable(array<int,array{role:string,content:string}>):array<string,mixed>)|null $llm a test replaces it */
    public function __construct(private readonly mixed $llm = null)
    {
    }

    /** The instructions before any approved improvement rules. */
    public static function basePrompt(): string
    {
        $list = [];
        foreach (self::ROUTES as $k => $v) {
            $list[] = "{$k}: the person {$v}";
        }

        return 'Read the whole request, in any language or mix of languages, and decide what the person wants as the RESULT. Return only JSON: {"route":""} with exactly one of these keys. '
            . 'When unsure between a specific route and "question" or "agent", choose "question" or "agent".' . "\n" . implode("\n", $list);
    }

    public function of(string $requirement, int $inst, int $userId): ?string
    {
        if (trim($requirement) === '') {
            return null;
        }
        $messages = [
            ['role' => 'system', 'content' => ActiveRules::apply((string) config('ai.improvement.directory'), 'people_competency', $inst, IntentRouterTarget::KEY, self::basePrompt())],
            ['role' => 'user', 'content' => mb_substr($requirement, 0, 1500)],
        ];
        try {
            $ai = $this->llm !== null ? (array) ($this->llm)($messages)
                : app(G2gAgentAi::class)->json($messages, $inst, $userId, ['module' => 'agent_builder', 'related_type' => 'engine_intent', 'deepseek_tables' => []]);
        } catch (Throwable) {
            return null;
        }
        $route = (string) ($ai['route'] ?? '');
        if ($this->llm === null) {
            RunLog::record((string) config('ai.improvement.directory'), 'people_competency', $inst, IntentRouterTarget::KEY, mb_substr($requirement, 0, 1500), $ai);
        }

        return isset(self::ROUTES[$route]) ? $route : null;
    }
}
