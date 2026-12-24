<?php

namespace App\Domain\GraphReason;

use App\Domain\Intelligence\Access\IntelligenceCaller;
use App\Domain\Intelligence\Access\IntelligenceDenied;
use App\Domain\Intelligence\Access\MenuRightsChecker;
use App\Domain\Intelligence\Access\RightsChecker;
use App\Domain\Intelligence\DetectorRegistry;
use App\Domain\Intelligence\Evidence;
use App\Domain\Intelligence\Insight;
use App\Domain\Intelligence\InsightService;
use App\Domain\Intelligence\Support\SmallGroupGuard;
use App\Domain\Intelligence\Support\Thresholds;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;

/**
 * graph.reason — G2G's own implementation of the cross-product Inference Engine
 * capability. A thin adapter over the pre-existing, deliberately separate
 * App\Domain\Intelligence\InsightService rule framework: no new detection logic.
 * Every finding returned here is exactly what InsightService::run() already
 * computes (authorize-first, small-group-suppress, filter/sort/paginate),
 * reshaped into the same Finding contract K-12's own `graph.reason` already
 * established (signal_key, domain, score, severity, confidence, headline,
 * narrative, graph_path, evidence, governed, persisted).
 *
 * G2G's InsightService is tenant/caller-wide, not single-subject — unlike K-12's
 * reason(), there is no `subject` to validate: `filters` (domain, severity,
 * category, surface, detector) map straight onto InsightService::run()'s own
 * filter contract, which already enforces every tenant/role/small-group rule
 * this capability needs. Nothing here duplicates that.
 */
class GraphReasoningService
{
    /**
     * @param  array<string, mixed>  $filters  domain?, severity?, category?, surface?, detector?
     * @return array{findings: array<int, array<string, mixed>>, restricted: bool, reason: null}
     *
     * @throws IntelligenceDenied the caller has no organisation of their own, or is not an active employee
     */
    public function reason(array $filters, AiRequestScope $scope): array
    {
        $caller = $this->callerFor($scope);
        $thresholds = Thresholds::with((array) config('intelligence.thresholds', []));

        $service = new InsightService(
            DetectorRegistry::resolve(DB::connection(), $thresholds),
            SmallGroupGuard::fromThresholds($thresholds)
        );

        $run = $service->run($caller, $filters);

        return [
            'findings' => array_values(array_map(fn (Insight $insight) => $this->shapeFinding($insight), $run['insights'])),
            'restricted' => false,
            'reason' => null,
        ];
    }

    /**
     * Builds the same IntelligenceCaller the dedicated /api/intelligence/* surface
     * builds (App\Http\Middleware\IntelligenceIdentity), from the already-
     * authenticated AiRequestScope rather than a second bearer-token lookup —
     * AiAuth has already verified this exact user for this request, so re-deriving
     * the SAME caller type from their own row is a different entry point into
     * IntelligenceCaller's own, unchanged construction rule, not a new trust
     * boundary. The active-employee check is repeated here explicitly (defense in
     * depth) rather than assumed from AiAuth alone, mirroring IntelligenceIdentity
     * exactly.
     */
    private function callerFor(AiRequestScope $scope): IntelligenceCaller
    {
        $user = DB::table('tbluser')->where('id', $scope->userId)->first();

        if ($user === null) {
            throw new IntelligenceDenied('No organisation.');
        }

        $active = ((int) ($user->status ?? 0) === 1 || ! empty($user->group_home_user_id ?? null))
            && empty($user->terminated_date ?? null)
            && empty($user->deleted_at ?? null);

        if (! $active) {
            throw new IntelligenceDenied('Intelligence is not available for this account.');
        }

        return IntelligenceCaller::fromUser(
            $user,
            IntelligenceCaller::roleKeyForProfile((int) ($user->user_profile_id ?? 0)),
            app()->bound(RightsChecker::class) ? app(RightsChecker::class) : new MenuRightsChecker,
        );
    }

    /** @return array<string, mixed> */
    private function shapeFinding(Insight $insight): array
    {
        return [
            'signal_key' => $insight->key,
            'domain' => $insight->domain,
            'score' => null,
            'severity' => $insight->severity,
            'confidence' => [
                'model' => 'kind',
                'value' => $insight->confidence,
                'band' => null,
                'basis' => null,
            ],
            'headline' => $insight->title,
            'narrative' => trim($insight->whatHappened . ' ' . $insight->whyItMatters),
            'graph_path' => null,
            'evidence' => array_map(fn (Evidence $e) => $e->toArray(), $insight->evidence),
            'governed' => false,
            'persisted' => false,
        ];
    }
}
