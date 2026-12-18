<?php

namespace App\Console\Commands;

use App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset;
use App\Domain\GraphRag\Evaluation\GraphRagEvaluationService;
use Illuminate\Console\Command;

/**
 * Runs the Shared Evidence Contract's versioned evaluation dataset
 * (`GraphRagEvaluationDataset`) through `GraphRagEvaluationService` and writes
 * `docs/shared-graph-rag/EVALUATION_BASELINE.md`.
 *
 * `{tenantId}` IS A SYNTHETIC FIXTURE STAMP, NEVER A REAL ORGANISATION'S ID —
 * see `GraphRagEvaluationService`'s own docblock: the whole run happens inside
 * a throwaway SQLite `:memory:` connection it opens and tears down itself,
 * exactly like this product's own `phpunit.xml` already does for the test
 * suite. Nothing this command does ever reaches the configured application
 * database.
 */
class GraphRagEvaluateCommand extends Command
{
    protected $signature = 'graphrag:evaluate {tenantId : A synthetic fixture tenant id — never a real organisation; the whole run is isolated in an in-memory database}';

    protected $description = 'Run the Shared Evidence Contract evaluation dataset and write docs/shared-graph-rag/EVALUATION_BASELINE.md';

    public function handle(GraphRagEvaluationService $service): int
    {
        $tenantId = (int) $this->argument('tenantId');

        if ($tenantId <= 0) {
            $this->error('tenantId must be a positive integer (a synthetic fixture stamp, not a real organisation id).');

            return self::INVALID;
        }

        $this->line("Running GraphRag evaluation dataset v" . GraphRagEvaluationDataset::DATASET_VERSION . " (synthetic tenant {$tenantId}, isolated in-memory database)...");

        $report = $service->evaluate($tenantId);

        $this->table(
            ['Case', 'Type', 'Retrieval', 'Grounding', 'Workflow', 'Passed'],
            array_map(static function (array $result): array {
                $scores = $result['scores'];

                return [
                    $result['id'],
                    $result['case_type'],
                    $scores['retrieval_relevance'] === null ? 'n/a' : number_format($scores['retrieval_relevance'], 2),
                    $scores['grounding_validity'] === null ? 'n/a' : number_format($scores['grounding_validity'], 2),
                    number_format($scores['workflow_success'], 2),
                    $scores['passed'] ? 'YES' : 'no',
                ];
            }, $report['cases']),
        );

        $aggregate = $report['aggregate'];
        $this->line(sprintf(
            '%d/%d cases passed (%.0f%%). avg retrieval=%s avg grounding=%s avg workflow=%.2f',
            $aggregate['passed_cases'],
            $aggregate['total_cases'],
            $aggregate['pass_rate'] * 100,
            $aggregate['average_retrieval_relevance'] === null ? 'n/a' : number_format($aggregate['average_retrieval_relevance'], 2),
            $aggregate['average_grounding_validity'] === null ? 'n/a' : number_format($aggregate['average_grounding_validity'], 2),
            $aggregate['average_workflow_success'],
        ));

        $path = $this->writeReport($report);
        $this->line("Report written to {$path}");

        return self::SUCCESS;
    }

    private function writeReport(array $report): string
    {
        $path = base_path('docs/shared-graph-rag/EVALUATION_BASELINE.md');
        $lines = [];

        $lines[] = '# Evaluation Baseline — G2G';
        $lines[] = '';
        $lines[] = '**Generated, not hand-typed** — by `php artisan graphrag:evaluate ' . $report['tenant_id'] . '` on ' . $report['generated_at'] . '.';
        $lines[] = '';
        $lines[] = 'Dataset version: `' . $report['dataset_version'] . '` (`App\\Domain\\GraphRag\\Evaluation\\GraphRagEvaluationDataset::DATASET_VERSION`).';
        $lines[] = '';
        $lines[] = 'Every case runs through the real `EvidenceOrchestrator` -> `EvidenceRagController` flow over an HTTP-level round trip ';
        $lines[] = '(`Illuminate\\Contracts\\Http\\Kernel::handle()`, the same mechanism `TestCase::postJson()` uses), with a deterministic fake ';
        $lines[] = 'Gemini response (`Http::fake()`, same technique as `EvidenceHttpIntegrationTest`) and, for document evidence, the REAL, ';
        $lines[] = 'unmodified `App\\Services\\Documents\\DocumentAccess::visibleTo()` — see `GraphRagEvaluationDataset`\'s own docblock for why ';
        $lines[] = 'FULLTEXT term-matching itself is not exercised a second time here (MariaDB-only SQL that SQLite cannot run at all).';
        $lines[] = '';
        $lines[] = '## Aggregate scores';
        $lines[] = '';
        $aggregate = $report['aggregate'];
        $lines[] = sprintf('- **Pass rate**: %d/%d cases (%.0f%%)', $aggregate['passed_cases'], $aggregate['total_cases'], $aggregate['pass_rate'] * 100);
        $lines[] = sprintf('- **Average retrieval relevance**: %s', $aggregate['average_retrieval_relevance'] === null ? 'n/a' : number_format($aggregate['average_retrieval_relevance'], 3));
        $lines[] = sprintf('- **Average grounding/citation validity**: %s', $aggregate['average_grounding_validity'] === null ? 'n/a' : number_format($aggregate['average_grounding_validity'], 3));
        $lines[] = sprintf('- **Average workflow success**: %.3f', $aggregate['average_workflow_success']);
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
        $lines[] = '| Case | Type | Workflow category | Retrieval | Grounding | Workflow | Passed |';
        $lines[] = '|---|---|---|---|---|---|---|';
        foreach ($report['cases'] as $result) {
            $scores = $result['scores'];
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s | %s | %.2f | %s |',
                $result['id'],
                $result['case_type'],
                $result['workflow_category'],
                $scores['retrieval_relevance'] === null ? 'n/a' : number_format($scores['retrieval_relevance'], 2),
                $scores['grounding_validity'] === null ? 'n/a' : number_format($scores['grounding_validity'], 2),
                $scores['workflow_success'],
                $scores['passed'] ? 'YES' : 'no',
            );
        }
        $lines[] = '';
        $lines[] = '## Proposed acceptance thresholds (pending team sign-off)';
        $lines[] = '';
        $lines[] = 'Not final — a starting proposal for whoever owns the go/no-go decision on this dataset, not a gate this repository';
        $lines[] = 'enforces anywhere today (no CI step fails a build on these numbers):';
        $lines[] = '';
        $lines[] = '- Pass rate >= 90% of cases (currently ' . sprintf('%.0f%%', $aggregate['pass_rate'] * 100) . ').';
        $lines[] = '- Average retrieval relevance >= 0.95 on cases where it applies.';
        $lines[] = '- Average grounding/citation validity >= 0.95 on cases where it applies — this one arguably deserves a HIGHER bar than';
        $lines[] = '  retrieval relevance, since a fabricated or ungrounded citation is a worse failure mode than a merely incomplete answer.';
        $lines[] = '- Workflow success (answer_status / HTTP status matches expectation) = 1.0 on every `ambiguous_scope`/`unauthorized` case —';
        $lines[] = '  these are fail-closed security boundaries, not a tunable quality metric, so no threshold below 100% is proposed for them.';
        $lines[] = '- Any proposed threshold here failing twice in a row on an unchanged dataset version should block a release, not just be noted.';
        $lines[] = '';
        $lines[] = '## What this does NOT claim';
        $lines[] = '';
        $lines[] = '- This is 10 hand-written cases, not a statistically powered sample — a low pass rate is diagnostic, a high one is not a';
        $lines[] = '  guarantee of production quality.';
        $lines[] = '- No real AI provider is called (`Http::fake()`, deterministic) — this measures the RETRIEVAL/CITATION/WORKFLOW pipeline\'s';
        $lines[] = '  own correctness, never a real model\'s answer quality.';
        $lines[] = '- Document evidence here is permission-filtered by the real `DocumentAccess::visibleTo()`, but matched without the real';
        $lines[] = '  FULLTEXT term-matching SQL (SQLite cannot run it) — see `GraphRagEvaluationDataset`\'s docblock.';

        file_put_contents($path, implode("\n", $lines) . "\n");

        return $path;
    }
}
