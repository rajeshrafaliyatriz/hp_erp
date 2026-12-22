<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Ai\AiRequestScope;

final class AgentSelector
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly OrchestrationGraphService $graph,
    ) {
    }

    public function select(
        string $request,
        AiRequestScope $scope,
        ?string $product = null,
        array $entities = [],
        array $capabilities = [],
        int $limit = 6
    ): array {
        $text = mb_strtolower(trim($request));
        $inferredEntities = $entities !== [] ? $entities : $this->inferEntities($text);
        $inferredCapabilities = $capabilities !== [] ? $capabilities : $this->inferCapabilities($text);

        $all = $this->registry->all($scope->selectedInstituteId, $product);
        $graphResult = $this->graph->discoverCandidates($product, $inferredEntities, $inferredCapabilities, 20);
        $graphByKey = [];
        foreach ($graphResult['candidates'] as $c) {
            $graphByKey[$c['agent_key']] = $c;
        }

        $scored = [];
        $rejected = [];

        foreach ($all as $descriptor) {
            if ($descriptor->key === CentralAgentRegistry::MASTER_AGENT_KEY) {
                continue;
            }
            if (! $descriptor->available) {
                $rejected[] = ['agent_key' => $descriptor->key, 'reason' => $descriptor->unavailableReason ?? 'Unavailable'];
                continue;
            }
            if (! $descriptor->permitsRole($scope->role)) {
                $rejected[] = ['agent_key' => $descriptor->key, 'reason' => "Role '{$scope->role}' not authorized."];
                continue;
            }

            $score = 0.0;
            $reasons = [];

            foreach ($descriptor->keywords as $kw) {
                $needle = mb_strtolower($kw);
                if ($needle !== '' && str_contains($text, $needle)) {
                    $score += str_contains($needle, ' ') ? 4.5 : 3.0;
                    $reasons[] = "keyword:{$kw}";
                }
            }

            foreach ($inferredEntities as $e) {
                if (in_array($e, $descriptor->entities, true)) {
                    $score += 2.5;
                    $reasons[] = "entity:{$e}";
                }
            }

            foreach ($inferredCapabilities as $cap) {
                if (in_array($cap, $descriptor->capabilities, true)) {
                    $score += 3.5;
                    $reasons[] = "capability:{$cap}";
                }
            }

            if (isset($graphByKey[$descriptor->key])) {
                $gScore = (int) $graphByKey[$descriptor->key]['graph_score'];
                if ($gScore > 0) {
                    $score += min($gScore * 0.5, 6.0);
                    $reasons[] = "neo4j_graph_score:{$gScore}";
                }
            }

            if ($score > 0.0) {
                $scored[] = [
                    'descriptor' => $descriptor,
                    'score' => round($score, 2),
                    'reasons' => array_values(array_unique($reasons)),
                    'graph_dependencies' => $graphByKey[$descriptor->key]['dependencies'] ?? $descriptor->dependencies,
                ];
            }
        }

        usort($scored, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return [
            'knowledge_graph_used' => (bool) $graphResult['knowledge_graph_used'],
            'selected' => array_slice($scored, 0, max(1, $limit)),
            'rejected' => $rejected,
        ];
    }

    private function inferEntities(string $text): array
    {
        $map = [
            'org_account' => ['organisation', 'organization', 'account', 'company'],
            'gtm_accounts' => ['gtm', 'prospect', 'outreach', 'deal', 'revops', 'renewal', 'pipeline'],
            'crm_organizations' => ['crm', 'lead', 'opportunity', 'contact'],
            'task_management' => ['task', 'tasks', 'kra', 'kpa', 'overdue'],
            'capability_library' => ['skill', 'competency', 'job role', 'capability'],
            'talent_recruitment' => ['recruit', 'hiring', 'candidate', 'applicant', 'talent'],
            'lms_course_builder' => ['course', 'lms', 'enrolment', 'assessment'],
        ];
        $found = [];
        foreach ($map as $entity => $terms) {
            foreach ($terms as $t) {
                if (str_contains($text, $t)) {
                    $found[] = $entity;
                    break;
                }
            }
        }

        return array_values(array_unique($found));
    }

    private function inferCapabilities(string $text): array
    {
        $map = [
            'gtm_intelligence' => ['gtm', 'prospect', 'outreach', 'deal', 'revops', 'customer success'],
            'organisation_briefing' => ['organisation', 'organization', 'account brief'],
            'crm_ai' => ['crm', 'opportunity', 'lead'],
            'data_source_read' => ['readiness', 'coverage', 'pipeline', 'tasks', 'report'],
        ];
        $found = [];
        foreach ($map as $cap => $terms) {
            foreach ($terms as $t) {
                if (str_contains($text, $t)) {
                    $found[] = $cap;
                    break;
                }
            }
        }

        return array_values(array_unique($found));
    }
}
