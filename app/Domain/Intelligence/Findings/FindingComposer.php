<?php

namespace App\Domain\Intelligence\Findings;

use App\Domain\Intelligence\Findings\Sources\FindingSource;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * G2G's own FindingComposer — same orchestration as K-12's, with one
 * G2G-specific fail-closed rule: a platform-owner caller (whose
 * `isPlatformOwner` flag lets every OTHER Universal Graph Intelligence API
 * capability resolve `tenantId() => null` and scan across every tenant,
 * per GraphIntelligenceService::tenantId()) is explicitly REFUSED here.
 * Findings are evidence about one organisation — a cross-tenant "pattern"
 * would require a benchmark/anonymisation decision this contract does not
 * make, so this fails closed rather than silently scanning everyone.
 */
final class FindingComposer
{
    /** @param  array<int, FindingSource>  $sources */
    public function __construct(
        private readonly array $sources,
        private readonly FindingSufficiency $sufficiency,
        private readonly FindingClassifier $classifier,
    ) {
    }

    /** @return array<int, string> */
    public function sourceKeys(): array
    {
        return array_map(static fn (FindingSource $s) => $s->key(), $this->sources);
    }

    /**
     * @param  array<int, string>  $sourceKeys
     * @param  array<string, mixed>  $filters
     * @return array{findings: array<int, Finding>, undetermined: array<int, array<string, mixed>>, sources: array<int, array<string, mixed>>}
     */
    public function compose(array $sourceKeys, array $filters, AiRequestScope $scope): array
    {
        if ($scope->isPlatformOwner || $scope->selectedInstituteId <= 0) {
            return [
                'findings' => [],
                'undetermined' => [],
                'sources' => [[
                    'source' => '*',
                    'state' => 'access_restricted',
                    'count' => null,
                    'explanation' => 'Findings are scoped to one organisation and are not available to a platform-wide caller.',
                ]],
            ];
        }

        $known = $this->sourceKeys();
        $requested = $sourceKeys === [] ? $known : array_values(array_intersect($sourceKeys, $known));
        $unknown = array_diff($sourceKeys, $known);

        $findings = [];
        $undetermined = [];
        $sourceReports = [];
        $seenIds = [];

        foreach ($unknown as $badKey) {
            $sourceReports[] = ['source' => (string) $badKey, 'state' => 'not_applicable', 'count' => null, 'explanation' => 'This is not a registered finding source and was omitted.'];
        }

        foreach ($this->sources as $source) {
            if (! in_array($source->key(), $requested, true)) {
                continue;
            }

            [$report, $drafts] = $this->fetchSafely($source, $filters, $scope);
            $sourceReports[] = $report;

            foreach ($drafts as $draft) {
                if ((string) ($draft['tenant_scope']['sub_institute_id'] ?? '') !== (string) $scope->selectedInstituteId) {
                    continue;
                }

                $sufficiency = $this->sufficiency->check($draft);

                if ($sufficiency['status'] !== FindingSufficiency::DECIDED) {
                    $undetermined[] = [
                        'source' => $source->key(),
                        'finding_type' => $draft['finding_type'] ?? null,
                        'claim_kind' => $draft['claim_kind'] ?? null,
                        'statement' => $draft['statement'] ?? null,
                        'unanswered' => $sufficiency['unanswered'],
                        'explanation' => 'There is not yet enough recorded information to answer: '.implode(', ', $sufficiency['unanswered']).'.',
                    ];

                    continue;
                }

                $finding = $this->buildFinding($source->key(), $draft);

                if (isset($seenIds[$finding->id])) {
                    continue;
                }

                $seenIds[$finding->id] = true;
                $findings[] = $finding;
            }
        }

        return ['findings' => $findings, 'undetermined' => $undetermined, 'sources' => $sourceReports];
    }

    /** @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>} */
    private function fetchSafely(FindingSource $source, array $filters, AiRequestScope $scope): array
    {
        try {
            $result = $source->fetch($filters, $scope);
        } catch (Throwable $e) {
            Log::warning('FindingComposer: source threw', ['source' => $source->key(), 'message' => $e->getMessage()]);

            return [['source' => $source->key(), 'state' => 'error', 'count' => null, 'explanation' => 'This source could not be read right now.'], []];
        }

        if (! ($result['available'] ?? false)) {
            return [['source' => $source->key(), 'state' => 'data_unavailable', 'count' => 0, 'explanation' => $result['reason'] ?? 'This source is currently unavailable.'], []];
        }

        $drafts = $result['drafts'] ?? [];

        return [[
            'source' => $source->key(),
            'state' => $drafts === [] ? 'insufficient_data' : 'ok',
            'count' => count($drafts),
            'explanation' => $drafts === [] ? 'No qualifying records were found for this request.' : null,
        ], $drafts];
    }

    private function buildFinding(string $sourceKey, array $draft): Finding
    {
        $classified = $this->classifier->classify($draft);

        $limitations = $draft['limitations'] ?? [];
        if (($draft['confidence'] ?? null) !== null) {
            $limitations[] = FindingVocabulary::confidenceIsNotCausationNotice();
        }
        if ($limitations === []) {
            $limitations[] = 'No specific limitations were recorded for this finding.';
        }

        return new Finding(
            id: $this->idFor($sourceKey, $draft),
            persisted: ($draft['source_ref']['id'] ?? null) !== null,
            tenantScope: $draft['tenant_scope'],
            findingType: $draft['finding_type'],
            claimKind: $draft['claim_kind'],
            classification: $classified['classification'],
            classificationBasis: $classified['basis'],
            statement: $draft['statement'],
            confidence: $draft['confidence'],
            confidenceBasis: $draft['confidence_basis'],
            evidence: $draft['evidence'],
            graphPaths: $draft['graph_paths'] ?? [],
            sourceRef: $draft['source_ref'],
            detectedAt: $draft['detected_at'],
            review: $draft['review'],
            limitations: array_values(array_unique($limitations)),
            assertsCausation: $classified['asserts_causation'],
            explanation: $classified['basis']['explanation'],
        );
    }

    private function idFor(string $sourceKey, array $draft): string
    {
        $sourceId = $draft['source_ref']['id'] ?? null;

        if ($sourceId !== null) {
            return sprintf('fnd:g2g:%s:%s', $sourceKey, $sourceId);
        }

        $dedupeKey = $draft['_dedupe_key'] ?? $draft['statement'];

        return sprintf('fnd:g2g:%s:%s', $sourceKey, sha1((string) $dedupeKey));
    }
}
