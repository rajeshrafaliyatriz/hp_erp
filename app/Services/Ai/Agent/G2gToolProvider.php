<?php

namespace App\Services\Ai\Agent;

use App\Domain\AI\Agent\AppApiTools;
use App\Domain\AI\Agent\DataTools;
use App\Domain\AI\Agent\Tool;
use App\Domain\AI\Agent\ToolProvider;
use App\Domain\AI\ModuleAutomation\G2gDataReader;
use App\Services\GraphIntelligence\GraphIntelligenceService;

/** G2G's tools: its knowledge graph, its own records (a change waits for a yes), and every screen action of the application. */
final class G2gToolProvider implements ToolProvider
{
    public function tools(object $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $graph = static fn (string $method) => static fn (array $args): array => app(GraphIntelligenceService::class)->{$method}($args, $scope);
        $tools = [
            new Tool('graph.search', 'Search the knowledge graph (job roles, skills, competencies, people and how they link).', ['q' => 'text to search', 'limit' => 'number up to 30'], false, $graph('search')),
            new Tool('graph.traverse', 'Follow the links of one knowledge-graph node found by graph.search.', ['entityKey' => 'string', 'id' => 'string', 'depth' => '1 or 2'], false, $graph('traverse')),
            new Tool('graph.root_cause', 'Likely root causes of capability gaps, from the knowledge graph.', [], false, $graph('rootCause')),
            new Tool('graph.risks', 'Capability risk indicators from the knowledge graph.', [], false, $graph('riskIndicators')),
        ];
        // Published procedures: running one is the common way to do a job (administrators only, like the engine itself).
        if ($scope->isAdmin || $scope->isPlatformOwner) {
            $tools = array_merge($tools, EsoTools::tools($scope));
        }
        // Screen actions are for everyone: the application checks each person's own permissions. The tools are the shared ones.
        $app = AppApiTools::tools(
            $scope,
            static fn () => true,
            fn () => ['sub_institute_id' => $inst, 'user_id' => $scope->userId, 'type' => 'API'] + $this->yearOf($inst),
        );
        // Reading tables goes around the screens' permissions, so it is for administrators only.
        if (! $scope->isAdmin && ! $scope->isPlatformOwner) {
            return array_merge($tools, $app);
        }
        $data = new G2gDataReader();

        return array_merge($tools, DataTools::tools($data, $scope, (bool) config('ai.agent.direct_changes', true)), $app);
    }

    /** Some screens also want the academic year; it is the organisation's current one, never the model's. */
    private function yearOf(int $inst): array
    {
        try {
            $year = \App\Services\Group\GroupAccess::currentSyear($inst);
        } catch (\Throwable) {
            $year = null;
        }

        return $year === null ? [] : ['syear' => $year];
    }
}
