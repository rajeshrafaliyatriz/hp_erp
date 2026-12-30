<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Before any work is started for a requirement, the person is shown the agents of this organisation that already fit it, and says whether to use
 * one of them or to make a new agent. Nothing here calls an AI model: the agents are matched to the requirement by the words they share, and the
 * list says plainly whether each one is switched on and when it last ran.
 */
final class G2gAgentChooser
{
    private const MAX = 6;
    private const STOP = ['that', 'with', 'from', 'this', 'their', 'have', 'been', 'into', 'such', 'what', 'which', 'while', 'where', 'when', 'will', 'also', 'make', 'give', 'show', 'need', 'want', 'please', 'tell', 'about', 'them', 'your', 'mine', 'every', 'each', 'agent', 'agents'];
    /** Agents that are plumbing of the engine, not something to hand work to. */
    private const HIDDEN = ['ai_master_orchestrator', 'gateway:organisation'];

    public function __construct(private readonly CentralAgentRegistry $registry)
    {
    }

    /** @return list<array<string,mixed>> */
    public function candidates(string $requirement, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $words = $this->words($requirement);
        if ($words === []) {
            return [];
        }
        // Another person's own agent is never offered.
        try {
            $others = DB::table('agentic_agents')->where('sub_institute_id', $inst)->where('role', G2gPersonalAgents::ROLE)->where('created_by', '<>', $scope->userId)->pluck('id')->map(static fn ($v) => (int) $v)->all();
        } catch (Throwable) {
            $others = [];
        }
        $scored = [];
        foreach ($this->registry->all($inst) as $d) {
            if (in_array((int) ($d->metadata['agentic_id'] ?? 0), $others, true)) {
                continue;
            }
            if (in_array($d->key, self::HIDDEN, true) || str_starts_with($d->key, 'g2g:course_autopilot:') || str_starts_with($d->key, 'gtm-') || str_starts_with($d->key, 'crm:')) {
                continue;
            }
            $hay = $this->words($d->name . ' ' . $d->purpose . ' ' . $d->module . ' ' . implode(' ', $d->keywords) . ' ' . implode(' ', $d->capabilities));
            $hits = array_values(array_intersect($words, $hay));
            $nameHits = array_intersect($words, $this->words($d->name));
            $score = count($hits) + 2 * count($nameHits);
            if ($score >= 3 || (count($nameHits) >= 1 && $score >= 2)) {
                $scored[] = ['d' => $d, 'score' => $score, 'hits' => $hits];
            }
        }
        usort($scored, static fn ($a, $b) => [$b['d']->available, $b['score']] <=> [$a['d']->available, $a['score']]);
        $scored = array_slice($scored, 0, self::MAX);

        $runs = $this->lastRuns($inst, array_map(static fn ($s) => (int) ($s['d']->metadata['agentic_id'] ?? 0), $scored));
        $out = [];
        foreach ($scored as $s) {
            $d = $s['d'];
            $aid = (int) ($d->metadata['agentic_id'] ?? 0);
            $out[] = ['key' => $d->key, 'name' => $d->name, 'purpose' => mb_substr($d->purpose, 0, 220), 'module' => $d->module,
                'kind' => str_starts_with($d->key, 'agentic:') ? ($d->agentType === 'job_role' ? 'Made from a job role' : 'Agent catalogue') : 'Built in',
                'active' => (bool) $d->available, 'why_not' => $d->available ? null : ($d->unavailableReason ?: 'Not switched on yet.'),
                'last_run' => $runs[$aid] ?? null, 'matched' => array_slice($s['hits'], 0, 5)];
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int,array{at:string,status:string}> */
    private function lastRuns(int $inst, array $ids): array
    {
        $ids = array_values(array_filter($ids));
        if ($ids === []) {
            return [];
        }
        try {
            $rows = DB::table('agentic_agent_runs')->where('sub_institute_id', $inst)->whereIn('agent_id', $ids)->orderByDesc('id')->limit(200)->get(['agent_id', 'status', 'started_at']);
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->agent_id] ??= ['at' => (string) $r->started_at, 'status' => (string) $r->status];
        }

        return $out;
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}]{4,}/u', mb_strtolower($text), $m);

        return array_values(array_unique(array_diff($m[0], self::STOP)));
    }
}
