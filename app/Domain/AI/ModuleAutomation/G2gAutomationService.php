<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * G2G autonomous development, read-only: study a module, propose a report automation for a requirement, preview it on the
 * institute's real data, and (after an administrator approves) run it.
 *
 * The stages are the shared blueprint's reader > analyst > drafter, built by the shared BlueprintPlanner and checked by the
 * shared BlueprintValidator. This class makes the proposal READ-ONLY on purpose: whatever the planner proposes to write, the
 * approval and writer stages are removed and nothing is stored in the module. Changing data is a later, separate step.
 */
final class G2gAutomationService
{
    public function __construct(
        private readonly G2gModuleCatalogue $catalogue,
        private readonly G2gAutomationStore $store,
    ) {
    }

    /** @return array<string,mixed> the stored proposal */
    public function propose(string $module, string $instruction, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $module = strtolower(trim($module));
        $instruction = trim($instruction);

        if (! $this->catalogue->exists($module, $inst)) {
            throw new InvalidArgumentException("'{$module}' is not a module of this application.");
        }
        if (mb_strlen($instruction) < 10) {
            throw new InvalidArgumentException('Describe what the automation should report on (at least 10 characters).');
        }

        return $this->proposeFromAnalysis($module, $instruction, $this->catalogue->analyzer($inst)->analyze($module), $scope);
    }

    /**
     * Plans, makes read-only, validates and stores a proposal from an analysis (the module's real tables). The requirement
     * router passes an analysis already narrowed to the tables the AI chose, so only real tables can ever end up in it.
     *
     * @param  array<string,mixed>  $analysis
     * @return array<string,mixed>
     */
    public function proposeFromAnalysis(string $module, string $instruction, array $analysis, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        // Never let a word overlap with a built-in agent call the requirement "already covered" (see BlueprintPlanner).
        $plan = (new BlueprintPlanner())->plan($analysis, $instruction, null, false);
        if (($plan['mode'] ?? '') !== 'generate') {
            throw new InvalidArgumentException(implode(' ', (array) ($plan['notes'] ?? ['Nothing real to build on in this module.'])));
        }

        $plan = self::readOnly($plan);
        $existingKeys = array_map(static fn ($d) => $d->key, app(\App\Domain\AI\Orchestration\CentralAgentRegistry::class)->all($inst));
        $validation = (new BlueprintValidator())->validate($plan, $existingKeys);

        return $this->store->propose($inst, $scope->userId, $plan, $validation);
    }

    /** Runs the reader/analyst/drafter on the institute's real data without storing anything, and records that it worked. @return array<string,mixed> */
    public function preview(string $id, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $a = $this->store->find($inst, $id) ?? throw new InvalidArgumentException('No such automation in this institute.');
        $report = (new G2gReadOnlyRunner(DB::connection()))->run($a['blueprint'], $inst);
        $this->store->recordPreview($inst, $id, $report, $scope->userId);

        return $report;
    }

    /** @return array<string,mixed> */
    public function run(string $module, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $bp = $this->store->activeBlueprint($inst, strtolower($module));
        if ($bp === null) {
            return ['ok' => false, 'summary' => 'No active automation for this module in this institute.', 'tables' => [], 'refused' => [], 'fingerprint' => '', 'generated_at' => now()->toIso8601String()];
        }

        return (new G2gReadOnlyRunner(DB::connection()))->run($bp, $inst);
    }

    /**
     * Whatever the planner proposed to write, drop it: no approval/writer stage, no output table. The reader, analyst and
     * drafter remain; the drafter's "draft" is the report itself.
     *
     * @param  array<string,mixed>  $bp
     * @return array<string,mixed>
     */
    public static function readOnly(array $bp): array
    {
        $agents = array_values(array_filter((array) ($bp['agents'] ?? []), static fn ($a) => ! in_array($a['role'] ?? '', ['approval', 'writer'], true)));
        $bp['agents'] = array_map(static fn ($a) => array_merge($a, ['writes' => [], 'approval' => false]), $agents);
        $bp['output_target'] = null;
        $bp['read_only'] = true;
        $bp['notes'] = array_values(array_unique(array_merge((array) ($bp['notes'] ?? []), ['This automation only reports: it never writes to the module.'])));

        return $bp;
    }
}
