<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Core\Contracts\AgentRunner;
use App\Domain\AgentGateway\OrgAgentService;
use App\Domain\AI\Reports\ModuleDataSourceCatalog;
use App\Domain\Crm\Ai\CrmDealCoachAgent;
use App\Domain\Crm\Ai\CrmOutreachAgent;
use App\Domain\Crm\Ai\CrmProspectingAgent;
use App\Domain\Gtm\Agents\GtmAgentService;
use App\Services\Ai\AiRequestScope;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * G2G's agent runner: runs the agents G2gAgentProvider lists (GTM, AgentGateway, CRM, content engine, Agentic
 * Tool/Catalogue). Moved unchanged out of ExistingAgentExecutor, which now only checks role and product and then looks
 * up the runner for the agent's source in `ai.orchestration.agent_runners`.
 */
final class G2gAgentRunner implements AgentRunner
{
    public function __construct(
        private readonly Container $container,
        private readonly ModuleDataSourceCatalog $sources,
        private readonly GtmAgentService $gtm,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function run(object $descriptor, object $scope, array $input, string $runReference): array
    {
        /** @var AgentDescriptor $descriptor */
        /** @var AiRequestScope $scope */
        return match ($descriptor->source) {
            'gtm_agent' => $this->runGtm($descriptor, $scope, $input),
            'agent_gateway' => $this->runGateway($scope, $input),
            'crm_agent' => $this->runCrm($descriptor, $scope, $input),
            'content_engine' => $this->runContentEngine($scope, $input),
            'assessment_engine' => $this->runAssessmentEngine($scope, $input),
            'course_builder' => $this->runCourseBuilder($scope, $input),
            'course_team' => throw new RuntimeException("'{$descriptor->name}' works as part of the Course Builder agent (g2g:course_builder); run that one with a course requirement."),
            'course_autopilot' => $this->runCourseAutopilot($descriptor, $scope, $input),
            'qa_tester' => throw new RuntimeException("'{$descriptor->name}' tests with your own login: ask the AI engine to test the application."),
            'generated_automation' => $this->runGeneratedAutomation($descriptor, $scope),
            'agentic_tool' => $this->runAgenticTool($descriptor, $scope, $input),
            'agentic_catalogue' => $this->runAgenticCatalogue($descriptor, $scope, $input, $runReference),
            default => throw new RuntimeException("Unsupported agent source '{$descriptor->source}'."),
        };
    }

    /**
     * The shared-engine content agent. It only LISTS (dry run) unless the input says `generate: true` explicitly,
     * so a planner or goal that merely selects this agent can never spend AI credit or write a course by itself.
     * `limit` is capped at 5 per run. Real generation writes hidden draft courses (see G2gContentWriter).
     */
    private function runContentEngine(AiRequestScope $scope, array $input): array
    {
        $generate = filter_var($input['generate'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $limit = max(1, min(5, (int) ($input['limit'] ?? 5)));

        try {
            $res = \App\Services\Lms\Content\G2gContentBatch::make()->run($scope->selectedInstituteId, $limit, ! $generate);
        } catch (Throwable $e) {
            return [
                'status' => 'failed',
                'summary' => 'Content engine failed: ' . $e->getMessage(),
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => $e->getMessage(),
            ];
        }

        $summary = $generate
            ? sprintf('Drafted %d course(s), %d failed; about %d competenc%s still without a course.',
                (int) ($res['generated_count'] ?? 0), (int) ($res['failed_count'] ?? 0),
                (int) ($res['remaining_pending_estimate'] ?? 0), ((int) ($res['remaining_pending_estimate'] ?? 0)) === 1 ? 'y' : 'ies')
            : sprintf('%d competenc%s without a course (showing up to %d). Nothing was generated.',
                (int) ($res['pending_total'] ?? 0), ((int) ($res['pending_total'] ?? 0)) === 1 ? 'y' : 'ies', $limit);

        return [
            'status' => 'completed',
            'summary' => $summary,
            'result' => $res,
            'agent_run_id' => null,
            'counters' => $generate ? ['generated' => (int) ($res['generated_count'] ?? 0)] : [],
            'error' => null,
        ];
    }

    /**
     * A course autopilot (one per module: competency, skill). It only COUNTS what still has no course unless the input says
     * `generate: true`; then it runs ONE cycle of the requirements an administrator already stored for it (the same cycle the
     * scheduler runs), so a planner that merely selects this agent can never start courses by itself. Drafts only.
     */
    private function runCourseAutopilot(AgentDescriptor $descriptor, AiRequestScope $scope, array $input): array
    {
        $generate = filter_var($input['generate'] ?? false, FILTER_VALIDATE_BOOLEAN);

        try {
            $src = \App\Services\Lms\Builder\CourseSources\CourseSources::get(substr($descriptor->key, strlen('g2g:course_autopilot:')));
            $pilot = new \App\Services\Lms\Builder\G2gCompetencyAutopilot(null, null, $src);
            $inst = $scope->selectedInstituteId;
            if (! $generate) {
                $p = $pilot->preview($inst, array_filter((array) ($input['filters'] ?? []), 'is_string'));
                $res = $p + ['source' => $src->key()];
                $summary = "{$p['todo']} of {$p['total']} {$src->label()} have no course yet. Nothing was generated.";
            } else {
                if (! \App\Services\Lms\Builder\G2gCompetencyAutopilot::mayManage($scope)) {
                    throw new RuntimeException('Only an administrator can make courses with the autopilot.');
                }
                $res = $pilot->runOnce($inst, true, $scope);
                $summary = ($res['ran'] ?? false) ? count((array) $res['created']) . ' draft course(s) prepared.' . (($res['stopped'] ?? null) ? ' ' . $res['stopped'] : '') : (string) ($res['reason'] ?? 'It could not run.');
            }
        } catch (Throwable $e) {
            return ['status' => 'failed', 'summary' => 'The course autopilot could not run: ' . $e->getMessage(), 'result' => [], 'agent_run_id' => null, 'counters' => [], 'error' => $e->getMessage()];
        }

        return ['status' => 'completed', 'summary' => $summary, 'result' => $res, 'agent_run_id' => null, 'counters' => $generate ? ['generated' => count((array) ($res['created'] ?? []))] : [], 'error' => null];
    }

    /**
     * The shared-engine assessment agent. Lists job roles without a test unless the input says `generate: true`; at most
     * 3 per run. Writes DRAFT tests only (see AssessmentGenerator); publishing stays a person's action.
     */
    private function runAssessmentEngine(AiRequestScope $scope, array $input): array
    {
        $generate = filter_var($input['generate'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $limit = max(1, min(3, (int) ($input['limit'] ?? 3)));

        try {
            $res = \App\Services\Lms\Assessment\G2gAssessmentBatch::make($scope->userId)->run($scope->selectedInstituteId, $limit, ! $generate);
        } catch (Throwable $e) {
            return [
                'status' => 'failed',
                'summary' => 'The assessment agent could not run: ' . $e->getMessage(),
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => $e->getMessage(),
            ];
        }

        $summary = $generate
            ? sprintf('Drafted %d assessment(s), %d failed; about %d job role(s) still without a test.',
                (int) ($res['generated_count'] ?? 0), (int) ($res['failed_count'] ?? 0), (int) ($res['remaining_pending_estimate'] ?? 0))
            : sprintf('%d job role(s) without an assessment (showing up to %d). Nothing was generated.', (int) ($res['pending_total'] ?? 0), $limit);

        return [
            'status' => 'completed',
            'summary' => $summary,
            'result' => $res,
            'agent_run_id' => null,
            'counters' => $generate ? ['generated' => (int) ($res['generated_count'] ?? 0)] : [],
            'error' => null,
        ];
    }

    /**
     * The Course Builder agent. `step` is "plan" (the default: one AI call, writes nothing) or "create" (writes the approved
     * `plan` as a DRAFT through the LMS's own endpoints, using the caller's own token, and makes no AI call).
     */
    private function runCourseBuilder(AiRequestScope $scope, array $input): array
    {
        $agent = app(\App\Services\Lms\Builder\G2gCourseBuilderAgent::class);
        $create = ($input['step'] ?? 'plan') === 'create';

        try {
            if ($create) {
                $token = (string) (request()?->bearerToken() ?? '');
                if ($token === '') {
                    throw new RuntimeException('A signed-in session is needed to create a course.');
                }
                $res = $agent->create((array) ($input['plan'] ?? []), $scope, $token);
            } else {
                $res = $agent->plan($input, $scope);
            }
        } catch (Throwable $e) {
            return ['status' => 'failed', 'summary' => 'The course agent could not run: ' . $e->getMessage(), 'result' => [], 'agent_run_id' => null, 'counters' => [], 'error' => $e->getMessage()];
        }

        return [
            'status' => 'completed',
            'summary' => (string) ($res['message'] ?? ''),
            'result' => $res,
            'agent_run_id' => null,
            'counters' => ($res['status'] ?? '') === 'created' ? ['courses' => 1] : [],
            'error' => null,
        ];
    }

    /** A read-only automation an administrator generated and activated: runs its reader/analyst/drafter stages and returns the report. */
    private function runGeneratedAutomation(AgentDescriptor $descriptor, AiRequestScope $scope): array
    {
        $module = substr($descriptor->key, strlen('generated:'));
        try {
            $res = app(\App\Domain\AI\ModuleAutomation\G2gAutomationService::class)->run($module, $scope);
        } catch (Throwable $e) {
            return ['status' => 'failed', 'summary' => 'The automation could not run: ' . $e->getMessage(), 'result' => [], 'agent_run_id' => null, 'counters' => [], 'error' => $e->getMessage()];
        }

        return [
            'status' => $res['ok'] ? 'completed' : 'failed',
            'summary' => (string) $res['summary'],
            'result' => $res,
            'agent_run_id' => null,
            'counters' => ['tables' => count($res['tables'])],
            'error' => $res['ok'] ? null : (string) $res['summary'],
        ];
    }

    private function runGtm(AgentDescriptor $descriptor, AiRequestScope $scope, array $input): array
    {
        $res = $this->gtm->run($descriptor->key, $scope->selectedInstituteId, $scope->userId, $input);

        return [
            'status' => ! empty($res['ok']) ? 'completed' : 'failed',
            'summary' => ! empty($res['ok'])
                ? sprintf('%s completed (run #%d).', $descriptor->name, (int) ($res['run_id'] ?? 0))
                : (string) ($res['message'] ?? 'GTM agent failed.'),
            'result' => (array) ($res['data'] ?? []),
            'agent_run_id' => isset($res['run_id']) ? (int) $res['run_id'] : null,
            'counters' => [],
            'error' => ! empty($res['ok']) ? null : (string) ($res['message'] ?? 'GTM agent failed.'),
        ];
    }

    private function runGateway(AiRequestScope $scope, array $input): array
    {
        $orgId = (int) ($input['org_account_id'] ?? $input['subject_id'] ?? 0);
        if ($orgId <= 0) {
            return [
                'status' => 'failed',
                'summary' => 'Organisation Agent requires org_account_id in input.',
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => 'Missing org_account_id.',
            ];
        }

        /** @var OrgAgentService $service */
        $service = $this->container->make(OrgAgentService::class);
        $run = $service->run($scope->selectedInstituteId, $scope->userId, $orgId, 'orchestrator');

        return [
            'status' => $run->status === 'completed' ? 'completed' : 'failed',
            'summary' => $run->status === 'completed'
                ? sprintf('Organisation Agent completed for account #%d.', $orgId)
                : (string) ($run->error_message ?? "Run ended with status {$run->status}."),
            'result' => json_decode((string) ($run->output ?? '{}'), true) ?: [],
            'agent_run_id' => isset($run->id) ? (int) $run->id : null,
            'counters' => [],
            'error' => $run->status === 'completed' ? null : (string) ($run->error_message ?? $run->status),
        ];
    }

    private function runCrm(AgentDescriptor $descriptor, AiRequestScope $scope, array $input): array
    {
        $tenantId = $scope->selectedInstituteId;
        $userId = $scope->userId;

        $out = match ($descriptor->key) {
            'crm:prospecting' => $this->container->make(CrmProspectingAgent::class)->run(
                $tenantId,
                $userId,
                isset($input['organization_id']) ? (int) $input['organization_id'] : null,
                isset($input['company_name']) ? (string) $input['company_name'] : null
            ),
            'crm:outreach' => $this->container->make(CrmOutreachAgent::class)->run(
                $tenantId,
                $userId,
                isset($input['lead_id']) ? (int) $input['lead_id'] : null,
                isset($input['contact_id']) ? (int) $input['contact_id'] : null,
                isset($input['campaign_id']) ? (int) $input['campaign_id'] : null
            ),
            'crm:deal_coach' => $this->container->make(CrmDealCoachAgent::class)->run(
                $tenantId,
                $userId,
                (int) ($input['opportunity_id'] ?? $input['subject_id'] ?? 0)
            ),
            default => throw new RuntimeException("Unknown CRM agent '{$descriptor->key}'."),
        };

        return [
            'status' => 'completed',
            'summary' => sprintf('%s completed.', $descriptor->name),
            'result' => $out,
            'agent_run_id' => null,
            'counters' => [],
            'error' => null,
        ];
    }

    private function runAgenticTool(AgentDescriptor $descriptor, AiRequestScope $scope, array $input): array
    {
        $agentId = (int) ($descriptor->metadata['agentic_id'] ?? 0);
        $tools = $descriptor->tools;
        $tool = (string) ($input['tool'] ?? ($tools[0] ?? ''));
        $arguments = is_array($input['arguments'] ?? null) ? $input['arguments'] : $input;

        if ($tool === '' || ! in_array($tool, $tools, true)) {
            return [
                'status' => 'failed',
                'summary' => 'Tool not on agent allow-list.',
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => "Tool '{$tool}' is not permitted for agent '{$descriptor->key}'.",
            ];
        }

        $started = now();
        $clock = microtime(true);
        $declared = array_column($this->sources->describe($tool)['arguments'] ?? [], 'key');
        $res = $this->sources->run($tool, $scope, array_intersect_key($arguments, array_flip($declared)));
        $output = [
            'tool' => $tool,
            'total' => $res['total'],
            'truncated' => $res['truncated'],
            'rows' => array_slice($res['rows'], 0, 50),
        ];

        $runId = (int) DB::table('agentic_agent_runs')->insertGetId([
            'sub_institute_id' => $scope->selectedInstituteId,
            'agent_id' => $agentId,
            'status' => 'success',
            'trigger' => 'coordinator',
            'input' => json_encode(['tool' => $tool, 'arguments' => $arguments]),
            'output' => json_encode($output),
            'duration_ms' => (int) round((microtime(true) - $clock) * 1000),
            'started_at' => $started,
            'completed_at' => now(),
            'created_by' => $scope->userId,
            'created_at' => $started,
            'updated_at' => now(),
        ]);

        return [
            'status' => 'completed',
            'summary' => sprintf('%s read %d row(s) via %s.', $descriptor->name, (int) $res['total'], $tool),
            'result' => $output,
            'agent_run_id' => $runId,
            'counters' => ['rows' => (int) $res['total']],
            'error' => null,
        ];
    }

    private function runAgenticCatalogue(
        AgentDescriptor $descriptor,
        AiRequestScope $scope,
        array $input,
        string $runReference
    ): array {
        $agentId = (int) ($descriptor->metadata['agentic_id'] ?? 0);
        $row = DB::table('agentic_agents')->where('id', $agentId)->whereNull('deleted_at')->first();
        if (! $row) {
            return [
                'status' => 'failed',
                'summary' => 'Agentic record not found.',
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => 'Agent row missing.',
            ];
        }

        $started = now();
        $clock = microtime(true);
        $mode = (string) ($row->execution_mode ?? 'none');
        $output = null;
        $error = null;

        if ($mode === 'http' && ! empty($row->endpoint_url)) {
            try {
                $resp = Http::timeout((int) ($row->endpoint_timeout ?: 30))
                    ->send(strtoupper((string) ($row->endpoint_method ?: 'POST')), $row->endpoint_url, ['json' => $input]);
                $output = ['http_status' => $resp->status(), 'body' => $resp->json() ?? $resp->body()];
                if (! $resp->successful()) {
                    $error = 'HTTP agent returned status ' . $resp->status();
                }
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        } else {
            // Catalogue agent with prompt & tools metadata: structured execution record
            $output = [
                'agent_id' => $agentId,
                'name' => $row->name,
                'module' => $row->module,
                'sub_module' => $row->sub_module,
                'tools_declared' => $descriptor->tools,
                'input_received' => $input,
                'orchestration_reference' => $runReference,
                'note' => 'Executed via Central Orchestration Agent using declared agentic_agents metadata.',
            ];
        }

        $runId = (int) DB::table('agentic_agent_runs')->insertGetId([
            'sub_institute_id' => $scope->selectedInstituteId,
            'agent_id' => $agentId,
            'status' => $error === null ? 'success' : 'error',
            'trigger' => 'coordinator',
            'input' => json_encode($input),
            'output' => $output ? json_encode($output) : null,
            'error_message' => $error,
            'duration_ms' => (int) round((microtime(true) - $clock) * 1000),
            'started_at' => $started,
            'completed_at' => now(),
            'created_by' => $scope->userId,
            'created_at' => $started,
            'updated_at' => now(),
        ]);

        return [
            'status' => $error === null ? 'completed' : 'failed',
            'summary' => $error === null ? "{$descriptor->name} completed." : $error,
            'result' => $output ?? [],
            'agent_run_id' => $runId,
            'counters' => [],
            'error' => $error,
        ];
    }
}
