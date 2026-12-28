<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\GraphIntelligence\Evaluation\IntelligenceEvaluationDataset;
use App\Domain\GraphIntelligence\Evaluation\IntelligenceEvaluationService;
use App\Domain\GraphIntelligence\Evaluation\QualityBaseline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Engine 8 ("Graph Intelligence Evaluation and Controlled Self-Improvement")
 * for G2G. Repeatable, scored evaluation of the Universal Graph Intelligence
 * API's contract (tenant isolation and permission checks) plus live metrics
 * across Engines 1, 2, 4, 5, 6 and 7 — see `QualityBaseline`'s own docblock
 * for exactly what each metric measures and why.
 *
 * Named `intelligence:evaluate` to match the sibling K-12 (`next_lms_erp`)
 * command 1:1 — the name is free here: `php artisan list` has no existing
 * `intelligence:*` command (only `routes/intelligence.php`'s REST controller
 * uses that word, a different concept — G2G's own rule-based signal-detector
 * API, not an Artisan command). Deliberately NOT named in the
 * `graphrag:*`/`graph-health:*` families: this command is broader than
 * either of those two (which it reuses, not duplicates — see
 * `IntelligenceEvaluationService::reuseSiblingEvaluators()`).
 *
 * THE SUPPORTING CLASSES ARE NOT in the identically-named
 * `App\Domain\Intelligence\Evaluation` namespace K-12 uses — they live in
 * `App\Domain\GraphIntelligence\Evaluation` instead. Confirmed, not assumed:
 * `tests/Unit/Intelligence/Adversarial/ForbiddenDataStaticScanTest.php`
 * recursively scans the WHOLE `app/Domain/Intelligence` tree and enforces
 * that it stays the side-effect-free, no-HTTP, no-config,
 * no-payroll/PII-naming InsightService/detector subsystem it already is —
 * rules this evaluation harness cannot honour (it dispatches real HTTP
 * requests, reads config, and creates real Sanctum tokens/passwords for
 * fixture identities, by design). Carving out an exemption in that scanner
 * for new code would weaken an existing security-discipline test rather
 * than respect it, so this subsystem lives one level up instead, named
 * after `App\Services\GraphIntelligence\GraphIntelligenceService` — the
 * actual capability most of what this command evaluates belongs to.
 *
 * MUST only ever run as a dedicated Artisan process — never from a web
 * request or a `$schedule->call()` closure. The contract suite dispatches
 * real HTTP requests through this application's own booted kernel several
 * times within one process, and `G2G`'s queue is `sync` (confirmed live via
 * `phpunit.xml`'s own `QUEUE_CONNECTION=sync` and this repo's `.env`) — a
 * queued job runs inline in whatever request dispatched it, so this guard
 * also stops this command from ever running inside a process also serving
 * real traffic.
 *
 *   php artisan intelligence:evaluate --suite=contract
 *   php artisan intelligence:evaluate --suite=live --tenant=1
 *   php artisan intelligence:evaluate --tenant=1 --update-baseline
 */
class IntelligenceEvaluateCommand extends Command
{
    protected $signature = 'intelligence:evaluate
        {--suite=all : all|contract|live}
        {--tenant= : sub_institute_id for the live suite}
        {--update-baseline : promote this run to the committed quality-baseline.json}
        {--fail-on-gate : exit non-zero if any gate metric breaches}
        {--no-write : skip writing QUALITY_REPORT.md}
        {--format=table : table|json}';

    protected $description = 'Scored evaluation of the Universal Graph Intelligence API contract and live KG metrics, with baseline/regression comparison';

    private const BASELINE_PATH = 'docs/intelligence-api/quality-baseline.json';

    private const REPORT_PATH = 'docs/intelligence-api/QUALITY_REPORT.md';

    /**
     * `tbluserprofilemaster.sub_institute_id` carries a REAL foreign key to
     * `school_setup.id` (confirmed live — an out-of-range id like K-12's
     * 900001/900002 fails with a 1452 constraint violation, not a graceful
     * refusal), so the primary fixture tenant must be a real, existing
     * institute. Tenant 1 is used elsewhere in this very evaluation
     * (`collectLive()`'s own real data), so it is already well understood,
     * not a shot in the dark. Safety here comes entirely from the
     * surrounding `DB::beginTransaction()`/`rollBack()` (plain DML inserts
     * on InnoDB, no DDL, nothing that implicitly commits) — every fixture
     * row created under it is gone before this command returns.
     */
    private const FIXTURE_PRIMARY_TENANT = 1;

    /**
     * `g2g_competency_relationship_candidates.sub_institute_id` carries NO
     * foreign key (confirmed live — its migration declares a plain
     * `unsignedBigInteger`), so the ONE case that needs a genuinely separate
     * tenant (X01, cross-tenant isolation) can use a safe, out-of-range id
     * that can never collide with a real institute's own candidate rows.
     */
    private const FIXTURE_SECONDARY_TENANT = 900002;

    public function handle(IntelligenceEvaluationService $service, QualityBaseline $baseline): int
    {
        $this->guardAgainstWebOrSchedulerContext();

        $suite = (string) $this->option('suite');
        $tenant = $this->option('tenant') !== null ? (int) $this->option('tenant') : null;

        if (! in_array($suite, ['all', 'contract', 'live'], true)) {
            $this->error('--suite must be one of: all, contract, live.');

            return self::FAILURE;
        }

        $metrics = [];
        $contractReport = null;

        if (in_array($suite, ['all', 'contract'], true)) {
            DB::beginTransaction();
            try {
                $contractReport = $service->runContract(
                    IntelligenceEvaluationDataset::cases(),
                    self::FIXTURE_PRIMARY_TENANT,
                    self::FIXTURE_SECONDARY_TENANT
                );
            } finally {
                DB::rollBack();
            }

            // Reused sibling evaluators (Engines 2 and 6) — each manages its
            // own isolation (GraphRag: a throwaway SQLite connection;
            // GraphHealth: a pure in-memory governance service), so this
            // runs OUTSIDE the transaction above rather than nested inside it.
            $sibling = $service->reuseSiblingEvaluators(self::FIXTURE_PRIMARY_TENANT);
            if ($sibling['evidence_rag_pass_rate'] !== null) {
                $metrics['evidence_rag.retrieval_pipeline_pass_rate'] = $sibling['evidence_rag_pass_rate'];
            }
            if ($sibling['graph_health_pass_rate'] !== null) {
                $metrics['graph_health.governance_case_pass_rate'] = $sibling['graph_health_pass_rate'];
            }

            $isolationTypes = ['unauthenticated', 'no_right', 'cross_tenant_isolation'];
            $isolationIds = array_column(array_filter(
                IntelligenceEvaluationDataset::cases(),
                static fn (array $c): bool => in_array($c['caseType'], $isolationTypes, true)
            ), 'id');
            $isolationCases = array_values(array_filter(
                $contractReport['cases'],
                static fn (array $c): bool => in_array($c['id'], $isolationIds, true)
            ));
            $isolationPassed = count(array_filter($isolationCases, static fn (array $c): bool => $c['passed']));

            $metrics['isolation.case_pass_rate'] = $isolationCases !== [] ? round($isolationPassed / count($isolationCases), 4) : null;
            $metrics['contract.case_pass_rate'] = $contractReport['aggregate']['pass_rate'];
        }

        if (in_array($suite, ['all', 'live'], true)) {
            if ($tenant === null) {
                $this->error('--tenant is required for the live suite (e.g. --tenant=1).');

                return self::FAILURE;
            }

            $metrics = array_merge($metrics, $service->collectLive($tenant));
        }

        $metrics = array_filter($metrics, static fn ($v): bool => $v !== null);

        $baselinePath = base_path(self::BASELINE_PATH);
        $stored = $baseline->load($baselinePath);
        $comparison = $baseline->compare($metrics, $stored);

        if ($this->option('update-baseline')) {
            $baseline->save($baselinePath, $metrics, $tenant ?? 0);
            $this->info("Baseline updated: {$baselinePath}");
        }

        if (! $this->option('no-write')) {
            $this->writeReport($comparison, $contractReport, $tenant, $stored);
        }

        $this->render($comparison, $contractReport);

        $gateBreach = ! empty(array_filter($comparison, static fn (array $row): bool => $row['status'] === 'gate_breach'));

        if ($gateBreach) {
            $this->error('One or more gate metrics breached their required value.');

            if ($this->option('fail-on-gate')) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function guardAgainstWebOrSchedulerContext(): void
    {
        if (! app()->runningInConsole() && php_sapi_name() !== 'cli') {
            throw new \RuntimeException('intelligence:evaluate must only run as a dedicated Artisan process.');
        }
    }

    /** @param  array<string, array<string, mixed>>  $comparison */
    private function render(array $comparison, ?array $contractReport): void
    {
        if ($this->option('format') === 'json') {
            $this->line((string) json_encode([
                'dataset_version' => QualityBaseline::DATASET_VERSION,
                'metrics' => $comparison,
                'contract_cases' => $contractReport['cases'] ?? null,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return;
        }

        $this->table(
            ['Metric', 'Status', 'Current', 'Baseline', 'Delta'],
            array_map(static fn (string $key, array $row): array => [
                $key,
                strtoupper($row['status']),
                $row['current'] !== null ? (string) $row['current'] : '—',
                $row['baseline'] !== null ? (string) $row['baseline'] : '—',
                $row['delta'] !== null ? (string) $row['delta'] : '—',
            ], array_keys($comparison), $comparison)
        );

        if ($contractReport !== null) {
            $failed = array_filter($contractReport['cases'], static fn (array $c): bool => ! $c['passed']);
            if ($failed !== []) {
                $this->warn('Failed contract cases:');
                $this->table(
                    ['ID', 'Surface', 'Expected', 'Actual'],
                    array_map(static fn (array $c): array => [$c['id'], $c['surface'], $c['expected'], $c['actual']], $failed)
                );
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $comparison
     * @param  array<string, mixed>|null  $baseline
     */
    private function writeReport(array $comparison, ?array $contractReport, ?int $tenant, ?array $baseline): void
    {
        $lines = [
            '# G2G Graph Intelligence Quality Report',
            '',
            '_Generated by `php artisan intelligence:evaluate`. Regenerated every run — the committed baseline '
                . '(`quality-baseline.json`) only changes via `--update-baseline`._',
            '',
            '- Dataset version: `' . QualityBaseline::DATASET_VERSION . '`',
            '- Tenant (live suite): ' . ($tenant !== null ? (string) $tenant : '_not run_'),
            '- Generated at: ' . now()->toAtomString(),
            '- Baseline on file: ' . ($baseline !== null ? (string) ($baseline['generated_at'] ?? 'unknown date') : '_none yet — every metric below is `no_baseline`_'),
            '',
            '## Metrics',
            '',
            '| Metric | Area | Status | Current | Baseline | Delta |',
            '|---|---|---|---|---|---|',
        ];

        foreach (QualityBaseline::METRICS as $key => $spec) {
            $row = $comparison[$key] ?? ['status' => 'not_measurable', 'current' => null, 'baseline' => null, 'delta' => null];
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s | %s | %s |',
                $key, $spec['area'], strtoupper((string) $row['status']),
                $row['current'] !== null ? (string) $row['current'] : '—',
                $row['baseline'] !== null ? (string) $row['baseline'] : '—',
                $row['delta'] !== null ? (string) $row['delta'] : '—',
            );
        }

        $notMeasurable = array_filter($comparison, static fn (array $r): bool => $r['status'] === 'not_measurable');
        if ($notMeasurable !== []) {
            $lines[] = '';
            $lines[] = '## Not measurable today';
            $lines[] = '';
            foreach ($notMeasurable as $key => $row) {
                // Two different reasons a metric shows up here, not conflated:
                // a registry entry with measurable_today=false has a genuine,
                // permanent gap (its own unblock_action); one with
                // measurable_today=true has a real mechanism that simply
                // produced no value THIS run — --suite=contract never calling
                // collectLive(), or a transient condition like Neo4j being
                // unreachable (see QualityBaseline's own docblock).
                $fallback = (QualityBaseline::METRICS[$key]['measurable_today'] ?? false)
                    ? 'A real mechanism exists for this metric, but this run produced no value — likely --suite=contract (collectLive() was not called) or a transient real-world condition. Run --suite=live or --suite=all with --tenant to attempt it.'
                    : 'No real mechanism to compute this exists yet for this run.';
                $lines[] = sprintf('- `%s`: %s', $key, $row['unblock_action'] ?? $fallback);
            }
        }

        $regressions = array_filter($comparison, static fn (array $r): bool => in_array($r['status'], ['regressed', 'gate_breach'], true));
        $lines[] = '';
        $lines[] = '## Regressions';
        $lines[] = '';
        $lines[] = $regressions === [] ? '_None._' : implode("\n", array_map(
            static fn (string $k, array $r): string => sprintf('- `%s`: %s (baseline %s → current %s)', $k, strtoupper($r['status']), $r['baseline'], $r['current']),
            array_keys($regressions), $regressions
        ));

        if ($contractReport !== null) {
            $lines[] = '';
            $lines[] = '## Contract/isolation cases';
            $lines[] = '';
            $lines[] = sprintf('%d cases, %s%% passed.', $contractReport['aggregate']['total_cases'], number_format(($contractReport['aggregate']['pass_rate'] ?? 0) * 100, 1));
            $failed = array_filter($contractReport['cases'], static fn (array $c): bool => ! $c['passed']);
            if ($failed !== []) {
                $lines[] = '';
                $lines[] = '| Case | Surface | Expected | Actual |';
                $lines[] = '|---|---|---|---|';
                foreach ($failed as $c) {
                    $lines[] = sprintf('| `%s` | %s | %s | %s |', $c['id'], $c['surface'], $c['expected'], $c['actual']);
                }
            }
        }

        $lines[] = '';
        $lines[] = '## What is NOT claimed';
        $lines[] = '';
        $lines[] = '- The contract/isolation case set is a representative subset, not an exhaustive security audit — the exhaustive, '
            . 'per-assertion version is `tests/Feature/Intelligence/GraphIntelligenceEndpointsTest.php` (one test per `/api/ai/v1/*` endpoint '
            . 'x {happy path, bounds, unauthorized}) and `tests/Unit/Intelligence/Adversarial/TenantIsolationMatrixTest.php` (23 InsightService '
            . 'detectors x 10 roles x hostile cross-tenant data), both already CI-run.';
        $lines[] = '- `evidence_rag.retrieval_pipeline_pass_rate` and `graph_health.governance_case_pass_rate` are read from the sibling '
            . '`graphrag:evaluate`/`graph-health:evaluate` evaluators, not recomputed — see those commands\' own `docs/shared-graph-rag/EVALUATION_BASELINE.md` '
            . '/ `docs/graph-health/EVALUATION_BASELINE.md` for the detailed per-case breakdown behind each number.';
        $lines[] = '- A metric marked `not_measurable` is not assumed to be 0% or 100% — it is genuinely unknown until its `unblock_action` happens, '
            . 'or (for `graph_health.overall_quality_score`) until Neo4j at dev.triz.co.in:7687 is reachable again.';
        $lines[] = '- Proposed thresholds and gate values here are pending team sign-off, the same convention `graphrag:evaluate`\'s own baseline doc uses.';
        $lines[] = '- "Regression"/"improved" is a correlation against the committed baseline, not a causal claim about any specific code change.';

        file_put_contents(base_path(self::REPORT_PATH), implode("\n", $lines) . "\n");
        $this->info('Report written: ' . self::REPORT_PATH);
    }
}
