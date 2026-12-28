<?php

namespace App\Console\Commands;

use App\Domain\GraphHealth\Evaluation\GraphHealthEvaluationDataset;
use App\Domain\GraphHealth\Evaluation\GraphHealthEvaluationService;
use Illuminate\Console\Command;

/**
 * Evaluation & Integration layer, Graph Health module — runs
 * `GraphHealthEvaluationDataset::cases()` through the real governance
 * lifecycle (`GraphHealthEvaluationService`), prints the per-case and
 * aggregate scores, and writes the full result to
 * `docs/graph-health/EVALUATION_BASELINE.md`. Named and shaped after
 * `graphrag:evaluate`/`GraphRagEvaluateCommand` — this repo's own
 * established evaluation-harness convention (a plain-array report, not
 * typed Result/CaseResult value objects — unlike `hpbrain_backend`'s own,
 * independently built port of this same module).
 *
 * NO `{tenantId}` ARGUMENT, unlike `graphrag:evaluate {tenantId}` — see
 * `GraphHealthEvaluationDataset`'s own docblock: every case already embeds
 * its own synthetic tenant id(s), because cross-tenant refusal is the
 * thing half of them exist to prove.
 */
class GraphHealthEvaluateCommand extends Command
{
    protected $signature = 'graph-health:evaluate';

    protected $description = 'Run the versioned Graph Health governance evaluation dataset against the real governance lifecycle and write EVALUATION_BASELINE.md';

    public function handle(GraphHealthEvaluationService $service): int
    {
        $this->line('Running Graph Health evaluation dataset v' . GraphHealthEvaluationDataset::DATASET_VERSION . '...');

        $report = $service->evaluate();

        $this->table(
            ['Case', 'Type', 'Steps', 'Passed'],
            array_map(static function (array $case): array {
                $steps = implode(' -> ', array_map(
                    static fn (array $s): string => $s['action'] . ':' . ($s['passed'] ? 'OK' : 'FAIL(' . $s['actual'] . ')'),
                    $case['steps'],
                ));

                return [$case['id'], $case['case_type'], $steps, $case['passed'] ? 'YES' : 'no'];
            }, $report['cases']),
        );

        $aggregate = $report['aggregate'];
        $this->line(sprintf('%d/%d cases passed (%.0f%%).', $aggregate['passed_cases'], $aggregate['total_cases'], $aggregate['pass_rate'] * 100));

        $path = $this->writeReport($report);
        $this->line("Report written to {$path}");

        return self::SUCCESS;
    }

    private function writeReport(array $report): string
    {
        $path = base_path('docs/graph-health/EVALUATION_BASELINE.md');
        $aggregate = $report['aggregate'];
        $lines = [];

        $lines[] = '# Graph Health Evaluation Baseline — G2G';
        $lines[] = '';
        $lines[] = '**Generated, not hand-typed** — by `php artisan graph-health:evaluate` on ' . $report['generated_at'] . '.';
        $lines[] = '';
        $lines[] = 'Dataset version: `' . $report['dataset_version'] . '` (`App\\Domain\\GraphHealth\\Evaluation\\GraphHealthEvaluationDataset::DATASET_VERSION`).';
        $lines[] = '';
        $lines[] = 'Every case runs through the real `GraphChangeGovernanceService` (propose/approve/reject/apply/rollback) or';
        $lines[] = '`GraphHealthDashboardService` — never a reimplementation of either. No real `graph_health_proposals` table';
        $lines[] = 'row and no live Neo4j connection are touched to produce these numbers — see "What this does NOT claim" below.';
        $lines[] = '';
        $lines[] = '## Aggregate scores';
        $lines[] = '';
        $lines[] = '| Metric | Score |';
        $lines[] = '|---|---|';
        $lines[] = '| Total cases | ' . $aggregate['total_cases'] . ' |';
        $lines[] = '| Passed cases | ' . $aggregate['passed_cases'] . ' |';
        $lines[] = '| **Overall pass rate** | **' . sprintf('%.0f%%', $aggregate['pass_rate'] * 100) . '** |';
        $lines[] = '';
        $lines[] = '### By case type';
        $lines[] = '';
        $lines[] = '| Case type | Passed | Total |';
        $lines[] = '|---|---|---|';
        foreach ($aggregate['by_case_type'] as $type => $counts) {
            $lines[] = "| {$type} | {$counts['passed']} | {$counts['total']} |";
        }
        $lines[] = '';
        $lines[] = '## Per-case results';
        $lines[] = '';
        $lines[] = '| Case | Type | Overall | Steps | Error |';
        $lines[] = '|---|---|---|---|---|';
        foreach ($report['cases'] as $case) {
            $steps = implode('<br>', array_map(
                static fn (array $s): string => sprintf('%s: expected `%s`, got `%s` — %s', $s['action'], $s['expected'], $s['actual'], $s['passed'] ? 'PASS' : 'FAIL'),
                $case['steps'],
            ));
            $lines[] = sprintf('| `%s` | %s | %s | %s | %s |', $case['id'], $case['case_type'], $case['passed'] ? 'PASS' : 'FAIL', $steps, $case['error'] ?? '');
        }
        $lines[] = '';
        $lines[] = '## Proposed acceptance thresholds (pending team sign-off)';
        $lines[] = '';
        $lines[] = 'Not yet agreed with the team — proposed here as a starting point for discussion, not a merged';
        $lines[] = 'policy or a CI gate, the same convention `graphrag:evaluate`\'s own baseline doc uses:';
        $lines[] = '';
        $lines[] = '- `lifecycle_normal` pass rate: **100%** (a normal propose/approve/apply/rollback sequence failing';
        $lines[] = '  is a regression, not a tunable quality target).';
        $lines[] = '- `cross_tenant_refused` pass rate: **100%** (a tenant-isolation refusal that stops working is a';
        $lines[] = '  security regression — see `app/Domain/Graph/Health/GraphChangeGovernanceService.php`\'s own docblock';
        $lines[] = '  for the gap this dataset exists to catch again).';
        $lines[] = '- `invalid_state_transition` pass rate: **100%**.';
        $lines[] = '- `quality_scan_smoke` pass rate: **100%** (an unavailable scan must never report a fabricated score).';
        $lines[] = '';
        $lines[] = 'These numbers are a proposal only. They have not been reviewed or approved by the team that owns';
        $lines[] = 'this product, and nothing in CI currently enforces them.';
        $lines[] = '';
        $lines[] = '## What this does NOT claim';
        $lines[] = '';
        $lines[] = '- Route middleware (`AiAuth`, `platformright:...`) never runs here — `GraphHealthEvaluationService`';
        $lines[] = '  calls `GraphChangeGovernanceService` directly, not through `GraphHealthController`. That layer is';
        $lines[] = '  covered separately by `tests/Feature/GraphHealthGovernanceTenantIsolationTest.php` and';
        $lines[] = '  `tests/Feature/GraphHealthGovernanceRoutesAccessControlTest.php`.';
        $lines[] = '- The write-error/write-noop paths of `Neo4jGraphCorrectionWriter` are not covered by this dataset —';
        $lines[] = '  they need a fake Neo4j client, reasonable inside a PHPUnit test';
        $lines[] = '  (`tests/Unit/Graph/Health/Neo4jGraphCorrectionWriterTest.php`) but not from this production';
        $lines[] = '  evaluation harness.';
        $lines[] = '- No real tenant\'s data is read; every tenant id here (`eval-tenant-a`/`eval-tenant-b`) is a';
        $lines[] = '  synthetic evaluation fixture.';
        $lines[] = '';

        file_put_contents($path, implode("\n", $lines) . "\n");

        return $path;
    }
}
