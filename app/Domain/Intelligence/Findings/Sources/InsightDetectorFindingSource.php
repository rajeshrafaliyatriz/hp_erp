<?php

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Access\IntelligenceCaller;
use App\Domain\Intelligence\Access\IntelligenceDenied;
use App\Domain\Intelligence\Access\MenuRightsChecker;
use App\Domain\Intelligence\Access\RightsChecker;
use App\Domain\Intelligence\DetectorRegistry;
use App\Domain\Intelligence\Evidence;
use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\Intelligence\Insight;
use App\Domain\Intelligence\InsightService;
use App\Domain\Intelligence\Support\SmallGroupGuard;
use App\Domain\Intelligence\Support\Thresholds;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Draft findings from InsightService/DetectorRegistry's 21 HR/Commercial/Platform/Cross
 * detectors. Added 2026-12-31: the other 5 registered FindingSources in this directory
 * all wrap knowledge-graph/competency-gap engines (`CompetencyGap*Engine`,
 * `GraphHealthProposal*`) -- none of them ever touch InsightService, so an Insight never
 * reached the Finding contract before this. Closes that gap; does not replace
 * `IntelligenceController`'s own dedicated REST surface (`routes/intelligence.php`),
 * which stays the native, unclassified `Insight::toArray()` shape for its existing
 * callers.
 *
 * Every current detector is deterministic over counted DB aggregates -- Taxonomy.php's
 * own docblock states Phase 1 detectors never emit `ai_estimate` -- so every draft here
 * is `claim_kind = observation`, which FindingClassifier::classifyObservation() resolves
 * to VALIDATED_FACT as long as the evidence is marked verified and not AI-generated,
 * which it honestly is: a COUNT/SUM over `tbluser`/`hrms_*`/`gtm_*` etc., not a model
 * guess.
 *
 * Scoping is deliberately NOT widened: the caller's own real role (self/team/department/
 * organization, the exact rule `IntelligenceCaller::fromUser()` already applies) decides
 * what InsightService returns here, same as it would through the dedicated Intelligence
 * REST endpoint -- this source is a second way to reach the same, already-governed
 * answer, never a privilege escalation. A platform-owner caller is refused outright,
 * matching FindingComposer's own fail-closed rule for this product.
 */
final class InsightDetectorFindingSource implements FindingSource
{
    public function key(): string
    {
        return 'g2g_insight_detector';
    }

    public function fetch(array $filters, AiRequestScope $scope): array
    {
        if ($scope->isPlatformOwner || $scope->selectedInstituteId <= 0) {
            return ['available' => false, 'reason' => 'platform_owner_not_scoped', 'drafts' => []];
        }

        $owner = DB::table('tbluser')->where('id', $scope->userId)->first(['sub_institute_id', 'department_id', 'user_profile_id']);

        if ($owner === null || (int) $owner->sub_institute_id !== $scope->selectedInstituteId) {
            return ['available' => false, 'reason' => 'caller_not_in_tenant', 'drafts' => []];
        }

        $profileId = $scope->userProfileId ?? (int) $owner->user_profile_id;

        try {
            $caller = new IntelligenceCaller(
                $scope->selectedInstituteId,
                $scope->userId,
                $profileId,
                IntelligenceCaller::roleKeyForProfile($profileId),
                isset($owner->department_id) && (int) $owner->department_id > 0 ? (int) $owner->department_id : null,
                app()->bound(RightsChecker::class) ? app(RightsChecker::class) : new MenuRightsChecker,
            );
        } catch (IntelligenceDenied) {
            return ['available' => false, 'reason' => 'caller_has_no_organisation', 'drafts' => []];
        }

        $detectorFilters = array_filter([
            'domain' => $filters['domain'] ?? null,
            'severity' => $filters['severity'] ?? null,
            'category' => $filters['category'] ?? null,
            'surface' => $filters['surface'] ?? null,
            'detector' => $filters['detector'] ?? null,
        ], static fn ($v) => $v !== null);

        try {
            $thresholds = Thresholds::with((array) config('intelligence.thresholds', []));
            $service = new InsightService(DetectorRegistry::resolve(DB::connection(), $thresholds), SmallGroupGuard::fromThresholds($thresholds));
            $result = $service->run($caller, $detectorFilters);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'insight_service_unavailable', 'drafts' => []];
        }

        $insights = $result['insights'] ?? [];

        if ($insights === []) {
            return ['available' => true, 'reason' => null, 'drafts' => []];
        }

        return [
            'available' => true,
            'reason' => null,
            'drafts' => array_map(fn (Insight $insight) => $this->toDraft($insight, $scope->selectedInstituteId), $insights),
        ];
    }

    /** @return array<string, mixed> */
    private function toDraft(Insight $insight, int $tenantId): array
    {
        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => null, 'id' => null],
            'tenant_scope' => ['sub_institute_id' => $tenantId, 'module' => $insight->domain],
            'finding_type' => FindingVocabulary::TYPE_OPERATIONAL_SIGNAL,
            'claim_kind' => FindingVocabulary::OBSERVATION,
            'statement' => $insight->whatHappened,
            // FindingSufficiency's "who_is_affected" question needs this non-empty. Specific
            // entity references when the caller may see them (the detector already withheld
            // entity evidence otherwise, via IntelligenceCaller::mayReferenceIndividuals());
            // the organisation itself as the fallback subject for an aggregate-only finding --
            // every Insight is about SOME scope, even when it names no individual record.
            'entities' => $this->entitiesFor($insight, $tenantId),
            'evidence' => array_map(fn (Evidence $e) => $this->toEvidence($e), $insight->evidence),
            'evidence_status' => FindingVocabulary::EVIDENCE_SUPPORTED,
            'confidence' => null,
            'confidence_basis' => [
                // Insight::confidence is G2G's own Taxonomy::CONFIDENCES value (measured|rule_based|
                // ai_estimate) -- the exact vocabulary this contract's own CONFIDENCE_* constants
                // reuse verbatim, so no translation is needed here.
                'kind' => $insight->confidence,
                'method' => $insight->detector,
                'explanation' => $insight->whyItMatters,
            ],
            'detected_at' => $insight->asOf,
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => $insight->provisional
                ? ['This detector\'s thresholds are still provisional (Phase 1, uncalibrated) -- see Insight.php::$provisional.']
                : [],
            'falsifiable_by' => 'If the underlying records this detector counted change on a re-run (e.g. the flagged items are resolved), this finding no longer holds.',
            'reasoning' => null,
            '_dedupe_key' => $insight->key,
        ];
    }

    /** @return array<string, mixed> */
    private function toEvidence(Evidence $evidence): array
    {
        $arr = $evidence->toArray(); // {kind, label, ...data}

        return [
            'ref_type' => $arr['kind'] === 'entity' ? ($arr['entity_type'] ?? 'record') : 'inline_computation',
            'id' => $arr['entity_id'] ?? null,
            'kind' => $arr['kind'],
            'role' => 'supporting',
            'summary' => $this->evidenceSummary($arr),
            // A COUNT/SUM straight off the connection, or the entity's own id -- never a model
            // guess (hasGeneratedEvidence stays false for every draft this source produces).
            'verified' => true,
            'is_generated' => false,
            'graph_backed' => false,
            'observed_at' => now()->toIso8601String(),
        ];
    }

    /** @param  array<string, mixed>  $arr */
    private function evidenceSummary(array $arr): string
    {
        return match ($arr['kind']) {
            'metric' => sprintf(
                '%s: %s%s%s',
                $arr['label'],
                $arr['value'] ?? '',
                isset($arr['unit']) ? ' '.$arr['unit'] : '',
                isset($arr['source']) ? ' ('.$arr['source'].')' : ''
            ),
            'window' => sprintf('%s: %s to %s', $arr['label'], $arr['from'] ?? '', $arr['to'] ?? ''),
            default => (string) ($arr['label'] ?? 'Evidence'),
        };
    }

    /** @return list<array{entity: string, id: int|string, label: ?string, role: string}> */
    private function entitiesFor(Insight $insight, int $tenantId): array
    {
        $entities = [];

        foreach ($insight->evidence as $evidence) {
            $arr = $evidence->toArray();

            if ($arr['kind'] === 'entity') {
                $entities[] = [
                    'entity' => $arr['entity_type'],
                    'id' => $arr['entity_id'],
                    'label' => null,
                    'role' => 'subject',
                ];
            }
        }

        if ($entities === []) {
            $entities[] = ['entity' => 'Organization', 'id' => $tenantId, 'label' => null, 'role' => 'subject'];
        }

        return $entities;
    }
}
