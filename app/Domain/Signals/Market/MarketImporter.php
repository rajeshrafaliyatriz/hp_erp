<?php

namespace App\Domain\Signals\Market;

use App\Domain\Portfolio\MatchingEngine;
use App\Domain\Portfolio\OpportunityMatch;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ResearchRun;
use App\Domain\Signals\Opportunities\SignalStamps;
use App\Domain\Geo\GeoWriter;
use App\Domain\Signals\Support\SignalPlace;
use App\Domain\Signals\Support\SourceUrl;
use Illuminate\Support\Facades\DB;

/**
 * Imports structured demand-side records (the daily scan's output) into the opportunity
 * pipeline: g2g_company_opportunities, with the buyer in g2g_companies.
 *
 * One service behind three entry points (API endpoint, `signals:import-market`, tests), so
 * they cannot drift apart. Per record the outcome is exactly one of:
 *
 *   accepted  — new opportunity stored
 *   updated   — the same signal advanced (a later date, a moved deadline, stronger evidence)
 *   duplicate — the same signal, nothing new; never re-flagged
 *   rejected  — failed a gate; stored with its payload in g2g_signal_import_rejections
 *
 * Every import writes one g2g_signal_scan_log row. The tenant is always passed in by the caller
 * (the token, or --tenant on the command line); a record can never name its own tenant.
 */
class MarketImporter
{
    /** `import_source` of an opportunity a person added by hand (it has no research run). */
    public const MANUAL_SOURCE = 'manual-entry';

    /** Imported trigger types mapped onto the categories the existing feed and filters know. */
    private const CATEGORY = [
        'tender' => 'project', 'rfp' => 'project', 'eoi' => 'project', 'rfq' => 'project', 'programme' => 'project',
        'regulation' => 'regulatory', 'expansion' => 'expansion', 'funding' => 'funding', 'acquisition' => 'funding',
        'leadership' => 'leadership_change', 'hiring' => 'hiring', 'partnership' => 'project', 'other' => 'project',
        'vendor_search' => 'technology_change', 'pain_point' => 'pain_point',
    ];

    public function __construct(
        private readonly QualificationGate $gate,
        private readonly BuyerResolver $buyers,
        private readonly MatchingEngine $matcher,
        private readonly SectionAssigner $sections = new SectionAssigner(),
    ) {
    }

    /**
     * @param  list<mixed>  $records
     * @param  array{source_label?: ?string, origin?: string, user_id?: ?int, dry_run?: bool, ingestion_source_id?: ?int, strict_dates?: bool}  $meta
     * @return array{scan_log_id: ?int, received: int, accepted: int, updated: int, duplicate: int, rejected: int, results: list<array<string, mixed>>}
     */
    public function import(int $tenantId, array $records, array $meta = []): array
    {
        $dryRun = (bool) ($meta['dry_run'] ?? false);

        $scan = $dryRun ? null : ScanLog::create([
            'sub_institute_id' => $tenantId, 'ran_at' => now(), 'source_label' => $meta['source_label'] ?? null,
            'origin' => $meta['origin'] ?? 'api', 'records_received' => count($records), 'created_by' => $meta['user_id'] ?? null,
        ]);

        $out = ['scan_log_id' => $scan?->id, 'received' => count($records), 'accepted' => 0, 'updated' => 0, 'duplicate' => 0, 'rejected' => 0, 'results' => []];
        $notes = ['evidence_downgrades' => 0, 'buyer_suggestions' => [], 'alias_conflicts' => []];

        foreach (array_values($records) as $i => $raw) {
            $verdict = is_array($raw) ? $this->gate->evaluate($raw, (bool) ($meta['strict_dates'] ?? false)) : ['ok' => false, 'code' => 'invalid_record', 'reason' => 'The record is not an object.'];

            if (! $verdict['ok']) {
                $out['rejected']++;
                $out['results'][] = ['index' => $i, 'outcome' => 'rejected', 'reason_code' => $verdict['code'], 'reason' => $verdict['reason']];

                if (! $dryRun) {
                    ImportRejection::create([
                        'sub_institute_id' => $tenantId, 'scan_log_id' => $scan->id, 'row_index' => $i,
                        'reason_code' => $verdict['code'], 'reason' => mb_substr($verdict['reason'], 0, 500), 'payload' => is_array($raw) ? $raw : ['value' => $raw],
                    ]);
                }

                continue;
            }

            if ($dryRun) {
                $out['accepted']++;
                $out['results'][] = ['index' => $i, 'outcome' => 'valid', 'notes' => $verdict['notes']];

                continue;
            }

            $result = DB::transaction(fn () => $this->store($tenantId, $verdict['record'], $scan->id, $meta));
            $out[$result['outcome']]++;
            $out['results'][] = ['index' => $i] + $result['public'];

            $notes['evidence_downgrades'] += count($verdict['notes']);
            if ($result['suggestion'] !== null) {
                $notes['buyer_suggestions'][] = ['index' => $i, 'new_buyer' => $verdict['record']['buyer']['name']] + $result['suggestion'];
            }
            foreach ($result['alias_conflicts'] as $alias) {
                $notes['alias_conflicts'][] = ['index' => $i, 'alias' => $alias];
            }
        }

        $scan?->update([
            'records_accepted' => $out['accepted'], 'records_updated' => $out['updated'],
            'records_duplicate' => $out['duplicate'], 'records_rejected' => $out['rejected'], 'notes' => $notes,
        ]);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $r  a record that passed the gates
     * @return array{outcome: string, public: array<string, mixed>, suggestion: ?array, alias_conflicts: list<string>}
     */
    private function store(int $tenantId, array $r, int $scanLogId, array $meta): array
    {
        $resolved = $this->buyers->resolve($tenantId, $r['buyer']);
        $company = $resolved['company'];

        // The same organisation, event and page can be a signal for two products: each product keeps its own record. (The school product's
        // fingerprint formula is unchanged, so its existing records still match.)
        $fit = ($r['business_fit'] ?? null) !== 'scholar' ? ($r['business_fit'] ?? null) : null;
        $run = isset($meta['research_run_id']) ? ResearchRun::where('sub_institute_id', $tenantId)->whereKey($meta['research_run_id'])->first() : null;
        $scopeKey = $run !== null && \App\Support\ColumnExists::has('g2g_research_runs', 'scope_key') ? $run->scope_key : null;
        // The scope the run was made for, kept on the opportunity itself. Identity uses THIS (product, offer, model, region), never the run's
        // configuration hash alone: editing an ICP or an offer must not turn a re-found event into a second opportunity.
        // A record a person adds by hand has no run: the scope it was entered for comes in with the request.
        // `context_assigned` = false: the caller was given no valid Market Context (a search made without one, a document sent without one). Whatever
        // a run row or a default would say, the signal is stored UNASSIGNED: no default is ever applied silently.
        // What a caller explicitly CHOSE besides a customer type (an uploaded document's product) may still be kept on an unassigned signal (`unassigned_scope`):
        // a choice a person made is information, not a default. A customer type and a region are never kept without a valid context.
        $kept = is_array($meta['unassigned_scope'] ?? null) ? array_filter(['product_key' => $meta['unassigned_scope']['product_key'] ?? null, 'offer_id' => $meta['unassigned_scope']['offer_id'] ?? null], fn ($v) => $v !== null) : [];
        $scope = ($meta['context_assigned'] ?? true) === false
            ? ($kept === [] ? null : ['product_key' => $kept['product_key'] ?? null, 'offer_id' => $kept['offer_id'] ?? null, 'customer_model' => null, 'region_scope' => null])
            : (self::scopeOf($run) ?? (is_array($meta['scope'] ?? null) ? $meta['scope'] : null));
        $meta['scope'] = $scope;
        $stable = $scope === null ? null : implode('~', [$scope['product_key'], $scope['offer_id'], $scope['customer_model'], $scope['region_scope']]);
        // A record a person added by hand identifies its source link by what it points at (SourceUrl::identityKey: tracking parameters and
        // www / mobile hosts do not make a new link, a different video or post id does). Researched records keep the key they always had.
        $manual = ($meta['source_label'] ?? null) === self::MANUAL_SOURCE;
        $baseParts = [$tenantId, $company->id, $r['trigger_type'], $r['reference_no'] ?? ($manual ? SourceUrl::identityKey($r['source_url']) : $this->urlKey($r['source_url'])), $fit];
        $identity = fn (?string $scopePart) => hash('sha256', implode('|', array_filter(array_merge($baseParts, $scopePart !== null && $scopePart !== '' ? [$scopePart] : []), fn ($v) => $v !== null)));
        $fingerprint = $identity($stable ?? (is_string($scopeKey) ? $scopeKey : null));
        $existing = CompanyOpportunity::where('sub_institute_id', $tenantId)->where('fingerprint', $fingerprint)->first();
        // Rows saved before this existed carry the fingerprint made with the configuration hash: still recognised, never duplicated.
        if ($existing === null && $stable !== null && is_string($scopeKey) && $scopeKey !== '') {
            $existing = CompanyOpportunity::where('sub_institute_id', $tenantId)->where('fingerprint', $identity($scopeKey))->first();
        }
        $legacy = false;
        if ($existing === null) {
            // Rows the web-research pipeline wrote before it used this importer carry a different
            // fingerprint formula and no trigger_type. Match them on company + source URL so the first
            // run through the gate enriches them instead of duplicating them.
            $existing = $scopeKey === null ? $this->legacyMatch($tenantId, $company->id, $r['source_url']) : null;
            $legacy = $existing !== null;
        }

        $base = ['suggestion' => $resolved['suggestion'], 'alias_conflicts' => $resolved['alias_conflicts']];

        // Same fingerprint (for example a tender reference) but a source this opportunity does not have yet: corroboration.
        if ($existing !== null && ! $legacy && ! $this->hasSource($existing, $r['source_url'], $manual)) {
            return $this->corroborate($tenantId, $existing, $company, $r, $scanLogId, $base, $manual, $meta);
        }

        // One event reported on two sites is ONE opportunity. The fingerprint includes the source URL, so a second URL
        // never matches it: look for the same event instead (same buyer, same trigger, dates within a week; or the
        // same tender reference). A hit from a new URL corroborates the existing opportunity.
        if ($existing === null) {
            $sameEvent = $this->sameEvent($tenantId, $company->id, $r, $scopeKey, $scope, $manual);
            if ($sameEvent !== null) {
                return $this->corroborate($tenantId, $sameEvent, $company, $r, $scanLogId, $base, $manual, $meta);
            }
        }

        if ($existing === null) {
            try {
                $opportunity = CompanyOpportunity::create($this->columns($tenantId, $company->id, $r, $fingerprint, $meta) + SignalStamps::forNew($tenantId, $r, $meta['scope']['offer_id'] ?? null) + $this->placeColumns($company, $r));
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // A second import saved the same event between the lookup above and this insert (the database refuses two of the same
                // fingerprint): it is one opportunity, so this one is a duplicate of it, not an error.
                $winner = CompanyOpportunity::where('sub_institute_id', $tenantId)->where('fingerprint', $fingerprint)->first();

                return ['outcome' => 'duplicate', 'public' => ['outcome' => 'duplicate', 'id' => $winner?->id, 'reason' => 'Unchanged: the same event was saved a moment ago.'], ...$base];
            }

            $created = ['claim_level' => [null, $r['claim_level']], 'fetch_level' => [null, $r['fetch_level']]];
            if (($r['entry_point_reason'] ?? null) !== null) {
                $created['entry_point_reason'] = $r['entry_point_reason'];
            }
            $this->event($tenantId, $opportunity->id, 'created', $created, $scanLogId);
            // Contact lookup runs later, on the queue, and never affects this signal: not its saving, qualification, score or visibility.
            \App\Jobs\EnrichSignalContactsJob::dispatchFor($tenantId, (int) $opportunity->id);
            if ($r['evidence_note'] !== null) {
                $this->event($tenantId, $opportunity->id, 'evidence_downgraded', ['claim_level' => ['confirmed', 'inference'], 'note' => $r['evidence_note']], $scanLogId);
            }

            $this->flagPossibleDuplicate($tenantId, $company->id, $opportunity, $r, $scope, $scanLogId);
            $matches = $this->snapshotMatches($tenantId, $opportunity);

            return ['outcome' => 'accepted', 'public' => ['outcome' => 'accepted', 'id' => $opportunity->id, 'buyer_id' => $company->id, 'buyer_created' => $resolved['created'], 'matches' => $matches], ...$base];
        }

        $stored = [
            'event_date' => $existing->event_date?->toDateString(), 'expires_at' => $existing->expires_at?->toDateString(),
            'claim_level' => $existing->claim_level, 'fetch_level' => $existing->fetch_level,
        ];

        if (! QualificationGate::hasAdvanced($stored, $r)) {
            // Seen again: only the "last seen" marker moves. Nothing that says when or in which run the signal was generated is touched.
            CompanyOpportunity::where('sub_institute_id', $tenantId)->whereKey($existing->id)->update(['last_verified_at' => now()]);

            return ['outcome' => 'duplicate', 'public' => ['outcome' => 'duplicate', 'id' => $existing->id, 'reason' => 'Unchanged: nothing new since it was last imported.'], ...$base];
        }

        $new = $this->columns($tenantId, $company->id, $r, $fingerprint, $meta);
        // The place: only the gaps of the row (a state or city already recorded on it is never replaced by a later record).
        $new += $this->placeColumns($company, $r, $existing->getAttributes());
        $changes = [];
        foreach (['event_date', 'expires_at', 'claim_level', 'fetch_level', 'trigger_summary', 'score_total', 'entry_point', 'what_we_could_sell', 'feed_section'] as $field) {
            $old = $existing->{$field};
            $old = $old instanceof \DateTimeInterface ? $old->format('Y-m-d') : $old;
            if (($new[$field] ?? null) !== null && (string) $new[$field] !== (string) $old) {
                $changes[$field] = [$old, $new[$field]];
            }
        }

        // Re-imports refresh the evidence fields; they never touch review_status / pipeline_status
        // (what a person decided) or first_discovered_at.
        unset($new['review_status'], $new['pipeline_status'], $new['first_discovered_at']);
        // GENERATION IDENTITY is fixed at creation: the run / ingestion link defines the day the signal was generated on (the day views and
        // report dates follow it), so a re-found signal keeps its original link and never moves to the newest run. created_at is never in $new.
        // The scope columns are only filled where the row has none (an older row saved before scope was stored), never replaced: the scope
        // is part of the signal's identity. "Last seen" is last_verified_at (set by columns()) and observed_at.
        unset($new['research_run_id'], $new['ingestion_source_id'], $new['source_type'], $new['source_provider'], $new['source_ref']);
        foreach (['product_key', 'offer_id', 'customer_model', 'icp_profile_id', 'icp_version', 'region_scope'] as $scopeColumn) {
            if (array_key_exists($scopeColumn, $new) && $existing->getAttribute($scopeColumn) !== null) {
                unset($new[$scopeColumn]);
            }
        }
        if (! $legacy) {
            unset($new['fingerprint']);
        }
        // first_discovered_at is assigned to ITSELF in the UPDATE. Migration 2026_10_08_110000
        // removes the column's ON UPDATE clause, but until it has run (or if it never does) any
        // UPDATE that omits the column makes MySQL/MariaDB reset it to now(). An explicit
        // assignment prevents that, and Eloquent would drop an unchanged attribute from the SQL,
        // so this goes through the query builder with the model's own cast-encoded values.
        $existing->forceFill(array_filter($new, fn ($v) => $v !== null));
        // The date status follows the dates the row ends up with, so it is worked out here, after the refreshed values are on the model.
        $existing->forceFill(SignalStamps::forExisting($existing));
        CompanyOpportunity::where('id', $existing->id)->update(
            $existing->getDirty() + [
                'first_discovered_at' => DB::raw(DB::getQueryGrammar()->wrap('first_discovered_at')),
                'updated_at' => now(),
            ]
        );
        $this->event($tenantId, $existing->id, 'updated', $changes, $scanLogId);
        $matches = $this->snapshotMatches($tenantId, $existing->refresh());

        return ['outcome' => 'updated', 'public' => ['outcome' => 'updated', 'id' => $existing->id, 'changes' => array_keys($changes), 'matches' => $matches], ...$base];
    }

    /**
     * The signal's own place (state, city, country, how it was found): what the RECORD names, resolved to ids; when the record names no state or city, its company's (a signal never has
     * less than the company it is about); when neither names one, India only (the signals flow's default: country_code IN, state and city left empty). NEVER the scope of the run that
     * found it: a run aimed at Gujarat does not make an unplaced signal a Gujarat signal. Fills gaps only, only into columns this host has; nothing on a host that has not run the
     * database step.
     *
     * @param  array<string, mixed>  $r  the record that passed the gate
     * @param  array<string, mixed>|null  $current  the stored row (an update), null for a new signal
     * @return array<string, mixed>
     */
    private function placeColumns(\App\Domain\Signals\Opportunities\Company $company, array $r, ?array $current = null): array
    {
        if (! GeoWriter::ready('signal')) {
            return [];
        }
        $place = SignalPlace::forSignal(SignalPlace::ofBuyer(is_array($r['buyer'] ?? null) ? $r['buyer'] : []), $company->getAttributes());

        return GeoWriter::attributes('signal', $place, $current);
    }

    /**
     * The scope a research run was made for, in the columns an opportunity stores it in. Null when the run recorded none (made before scope was
     * recorded, or no run at all): that scope is unknown and is not guessed.
     *
     * @return array{product_key: ?string, offer_id: ?string, customer_model: string, icp_profile_id: ?int, icp_version: ?int, region_scope: ?string}|null
     */
    public static function scopeOf(?ResearchRun $run): ?array
    {
        $model = $run?->customer_model;
        if ($run === null || ! is_string($model) || $model === '') {
            return null;
        }

        return [
            'product_key' => $run->product_key ?: null, 'offer_id' => $run->offer_id ?: null, 'customer_model' => $model,
            'icp_profile_id' => $run->icp_profile_id ? (int) $run->icp_profile_id : null,
            'icp_version' => $run->icp_version ? (int) $run->icp_version : null,
            'region_scope' => $run->region_scope ?: null,
        ];
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function columns(int $tenantId, int $companyId, array $r, string $fingerprint, array $meta): array
    {
        $scores = $r['scores'];
        $total = $scores['total'] ?? null;
        $expires = $r['expires_at'];
        $daysLeft = $expires === null ? null : (int) now()->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse($expires)->startOfDay(), false);

        $claim = $r['claim_level'];
        $fact = $r['what_happened'] ?? $r['trigger_summary'];

        // A ScholarClone signal carries its own strength (hot | warm | watch). Everything else keeps the score-based rule.
        $strength = $r['strength'] ?? null;
        $context = $r['context'] ?? null;
        $section = $strength !== null && $context === null
            ? SignalStrength::SECTION[$strength]
            : ($this->sections->assign(['claim_level' => $claim, 'fetch_level' => $r['fetch_level'], 'score_total' => $total, 'context' => $context], $daysLeft) ?? SectionAssigner::WATCHING);

        $row = [
            'sub_institute_id' => $tenantId, 'company_id' => $companyId, 'research_run_id' => $meta['research_run_id'] ?? null,
            'ingestion_source_id' => $meta['ingestion_source_id'] ?? null,
            'title' => mb_substr($r['headline'] ?? $r['trigger_summary'], 0, 191),
            'category' => self::CATEGORY[$r['trigger_type']] ?? 'project', 'signal_kind' => 'opportunity',
            'observed_event' => $fact, 'why_indicates_need' => $r['likely_problem'] ?? $r['trigger_summary'],
            'product_fit' => $r['what_we_could_sell'] ?? '', 'recommended_action' => $r['what_we_could_sell'] ?? '',
            'priority' => $strength !== null
                ? ['hot' => 'High', 'warm' => 'Medium', 'watch' => 'Low'][$strength]
                : ($total === null ? 'Low' : ($total >= 28 ? 'High' : ($total >= 20 ? 'Medium' : 'Low'))),
            // Stored as a band (act_this_week | act_this_month | nurture); the deadline itself is expires_at.
            'urgency' => $strength !== null && $context === null
                ? SignalStrength::BAND[$strength]
                : (new CardPresenter())->band($daysLeft, $scores['urgency'] ?? null, $section),
            // Evidence decides the section, not urgency alone: only a confirmed claim read from the
            // document or page text, and not yet expired, is eligible for Immediate action. Everything
            // else (inference, hypothesis, a snippet or a blocked page) is Watchlist. Expired items are
            // hidden by the feed unless the "Expired" filter is on.
            'feed_section' => $section,
            'qualification' => $this->qualificationFor($claim, $r['trigger_type'], is_array($r['assessment'] ?? null) ? $r['assessment'] : null),
            'confidence' => $this->confidenceFor($claim),
            'review_status' => 'New', 'pipeline_status' => 'NEW',
            'sources' => [['url' => $r['source_url'], 'title' => $r['source_title'], 'published_at' => $r['event_date'], 'excerpt' => $r['source_excerpt'] ?? null, 'retrieved_at' => now()->toDateTimeString(), 'content_hash' => $r['content_hash'] ?? null]],
            'confirmed_facts' => $claim === 'confirmed' && $r['what_happened'] ? [$r['what_happened']] : [],
            'unverified_claims' => $claim !== 'confirmed' ? [$fact] : [],
            'source_published_at' => $r['source_published_at'] ?? $r['event_date'], 'event_date' => $r['event_date'], 'fingerprint' => $fingerprint,
            'first_discovered_at' => now(), 'last_verified_at' => now(),
            'trigger_type' => $r['trigger_type'], 'trigger_summary' => $r['trigger_summary'], 'reference_no' => $r['reference_no'],
            'source_url' => $r['source_url'], 'source_title' => $r['source_title'], 'observed_at' => $r['observed_at'], 'expires_at' => $expires,
            'claim_level' => $claim, 'fetch_level' => $r['fetch_level'], 'evidence_note' => $r['evidence_note'],
            'business_fit' => $r['business_fit'], 'candidate_need_codes' => $r['candidate_need_codes'], 'buyer_segment' => $r['buyer_segment'],
            'likely_problem' => $r['likely_problem'], 'likely_stakeholder' => $r['likely_stakeholder'], 'what_we_could_sell' => $r['what_we_could_sell'],
            'entry_point' => $r['entry_point'], 'scale' => $r['scale'], 'estimated_value' => $r['estimated_value'],
            'is_government_track' => $r['is_government_track'], 'partner_route_note' => $r['partner_route_note'], 'soft_marketing_angle' => $r['soft_marketing_angle'],
            'score_total' => $total, 'score_reasoning' => $r['strength_reason'] ?? $r['score_reasoning'],
            'import_source' => isset($meta['source_label']) ? mb_substr((string) $meta['source_label'], 0, 100) : null,
            'is_sample' => $r['is_sample'],
            'buying_intent' => $r['buying_intent'] ?? null,
            'assessment' => $r['assessment'] ?? null,
        ];

        foreach (QualificationGate::SCORE_KEYS as $key) {
            $row['score_' . $key] = $scores[$key] ?? null;
        }
        // Where the signal came from, kept apart from the Market Context. Only set when the caller says (older callers leave it NULL = unknown).
        foreach (['source_type' => 24, 'source_provider' => 40, 'source_ref' => 191] as $column => $max) {
            if (isset($meta[$column]) && is_string($meta[$column]) && $meta[$column] !== '' && \App\Support\ColumnExists::has('g2g_company_opportunities', $column)) {
                $row[$column] = mb_substr($meta[$column], 0, $max);
            }
        }
        // The scope this was found for (absent for ingestion and imports, which have no run: those stay unassigned, never guessed).
        foreach ((array) ($meta['scope'] ?? []) as $column => $value) {
            if ($value !== null && \App\Support\ColumnExists::has('g2g_company_opportunities', $column)) {
                $row[$column] = $value;
            }
        }

        return $row;
    }

    /**
     * Store (or refresh) the offer matches for one opportunity, with the readiness snapshot.
     *
     * Rows a person has already reviewed keep their status and notes: only the score and the
     * snapshot fields are refreshed. Readiness never changes a score; it only sets
     * is_deliverable / readiness_at_match so a strong match to an unverified offer is visible.
     *
     * @return int number of matches stored or refreshed
     */
    private function snapshotMatches(int $tenantId, CompanyOpportunity $opportunity): int
    {
        // Off by default: set SIGNALS_SCHOLAR_ONLY=true to skip offer matching entirely.
        if ((bool) config('signals.scholar_only', false)) {
            return 0;
        }

        $min = (int) config('signals.matching.store_min_score', 30);
        $count = 0;

        // The offering the research named for this signal (a child product, checked against the product's own list when it was found) is the
        // explicit match; the keyword scoring then ranks the others around it. Only a real portfolio offer counts: a part of the ICP is not one.
        $signal = $opportunity;
        $namedOffer = null;
        $named = strtolower((string) ($opportunity->assessment['product_fit']['part'] ?? ''));
        if ($named !== '') {
            $offerId = \App\Domain\Portfolio\ProductOffer::query()->forTenant($tenantId)->whereRaw('lower(offer_id) = ?', [$named])->value('offer_id');
            if ($offerId !== null) {
                $signal = clone $opportunity;   // a copy: the extra attribute is read by the matcher and never saved
                $signal->relevant_offer_id = $offerId;
                $namedOffer = $offerId;
            }
        }

        foreach ($this->matcher->matchForSignal($signal, 'opportunity', $tenantId)['offer_matches'] as $m) {
            if ($m['match_score'] < $min) {
                continue;
            }
            // Another product is kept beside the one the research named only when it matches clearly: shared keywords alone are not a match.
            if ($namedOffer !== null && $m['offer']->offer_id !== $namedOffer && $m['match_score'] < (int) config('signals.matching.secondary_min_score', 45)) {
                continue;
            }

            $offer = $m['offer'];
            $attrs = [
                'matched_need_codes' => $m['matched_need_codes'],
                'match_score' => $m['match_score'],
                'readiness_at_match' => $offer->readiness_status,
                'is_deliverable' => (bool) $offer->readiness_confirmed,
                'confidence' => round($m['match_score'] / 100, 2),
                'rationale' => mb_substr(implode(' ', $m['match_reasons']), 0, 1000),
            ];
            $where = ['sub_institute_id' => $tenantId, 'signal_type' => 'opportunity', 'signal_id' => $opportunity->id, 'offer_id' => $offer->offer_id];

            $row = OpportunityMatch::where($where)->first();
            try {
                $row ? $row->forceFill($attrs)->save() : OpportunityMatch::create($where + ['match_status' => 'Matched'] + $attrs);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // the same match was saved a moment ago by another import: it is already there
            }
            $count++;
        }

        return $count;
    }

    private const TENDER_TYPES = ['tender', 'rfp', 'eoi', 'rfq'];
    private const SAME_EVENT_DAYS = 7;

    private function qualificationFor(string $claim, string $triggerType, ?array $assessment = null): string
    {
        // OFF by default. With signals.qualification_rule.by_grade on, the label also needs a ready grade, corroborated or primary evidence (E2/E3) and an ICP
        // fit above the minimum, so it is no longer the same lookup as confidence (see QualificationRule). Off: the claim_level lookup below, unchanged.
        if ($assessment !== null && config('signals.qualification_rule.by_grade', false)) {
            return QualificationRule::label($claim, $triggerType, $assessment, self::TENDER_TYPES, (int) config('signals.qualification_rule.min_fit', 45));
        }

        return $claim === 'confirmed'
            ? (in_array($triggerType, self::TENDER_TYPES, true) ? 'Relevant Requirement Found' : 'New Opportunity')
            : ($claim === 'inference' ? 'Needs Verification' : 'Monitoring');
    }

    private function confidenceFor(string $claim): string
    {
        return ['confirmed' => 'High', 'inference' => 'Medium', 'hypothesis' => 'Low'][$claim] ?? 'Low';
    }

    /** The date an event happened, or the date its source was published when the event has none. */
    private function effectiveDate(?string $eventDate, ?string $publishedAt): ?\Illuminate\Support\Carbon
    {
        foreach ([$eventDate, $publishedAt] as $d) {
            if ($d !== null && $d !== '') {
                try {
                    return \Illuminate\Support\Carbon::parse($d)->startOfDay();
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    /**
     * Same buyer, same trigger and scope, seen in the last 60 days and worded ALIKE BUT NOT ALIKE ENOUGH to be merged (word overlap from 0.4 up to the
     * merge threshold): NOT merged, only pointed at, so a person can look. A merge needs sufficient evidence (see sameEvent); a hunch is never one.
     * A failure here never affects the saved signal.
     *
     * @param  array<string, mixed>  $r
     */
    private function flagPossibleDuplicate(int $tenantId, int $companyId, CompanyOpportunity $opportunity, array $r, ?array $scope, int $scanLogId): void
    {
        if (! \App\Support\ColumnExists::has('g2g_company_opportunities', 'possible_duplicate_of')) {
            return;
        }
        try {
            $words = fn (?string $t) => array_values(array_unique(array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower((string) $t)) ?: [], fn ($w) => strlen($w) > 3)));
            $mine = $words($r['what_happened'] ?? $r['trigger_summary'] ?? '');
            if (count($mine) < 4) {
                return;
            }
            $floor = max(0.1, (float) config('signals.possible_duplicate_similarity', 0.4));
            $ceiling = (float) config('signals.dedupe_similarity', 0.6);
            $rows = CompanyOpportunity::where('sub_institute_id', $tenantId)->where('company_id', $companyId)->where('id', '<>', $opportunity->id)
                ->where('trigger_type', $r['trigger_type'])->where('first_discovered_at', '>=', now()->subDays(60))
                ->orderByDesc('id')->limit(40)->get();
            $mineModel = $scope['customer_model'] ?? null;
            foreach ($rows as $row) {
                $theirModel = $row->customer_model === '' ? null : $row->customer_model;
                // The same context, or one side is Unassigned (the same event may be waiting for a context). Two DIFFERENT contexts are different markets.
                if ($mineModel !== null && $theirModel !== null && $mineModel !== $theirModel) {
                    continue;
                }
                $theirs = $words($row->observed_event ?: $row->trigger_summary);
                $union = count(array_unique(array_merge($mine, $theirs)));
                $score = $union > 0 ? count(array_intersect($mine, $theirs)) / $union : 0;
                // Same context: the band just under the merge threshold (above it, sameEvent has already merged it). Assigned vs Unassigned: the same
                // event is kept as two signals (the context is part of a signal's identity), so any real overlap is pointed out instead.
                $crossContext = ($mineModel === null) !== ($theirModel === null);
                if ($score >= $floor && ($crossContext || $score < $ceiling)) {
                    CompanyOpportunity::where('sub_institute_id', $tenantId)->whereKey($opportunity->id)->update(['possible_duplicate_of' => $row->id]);
                    $this->event($tenantId, $opportunity->id, 'possible_duplicate', ['of' => $row->id, 'similarity' => round($score, 2)], $scanLogId);

                    return;
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('signals.possible_duplicate_failed', ['tenant' => $tenantId, 'error' => class_basename($e)]);
        }
    }

    /**
     * An opportunity already stored for the SAME event: same tenant and buyer, and either the same tender reference
     * (tender, RFP, EOI, RFQ) or the same trigger type with an event date within 7 days. Undated records never match
     * (no basis to say it is the same event). Existing rows' fingerprints are never rewritten: this is a lookup.
     *
     * @param  array<string, mixed>  $r
     */
    private function sameEvent(int $tenantId, int $companyId, array $r, ?string $scopeKey = null, ?array $scope = null, bool $manual = false): ?CompanyOpportunity
    {
        $base = CompanyOpportunity::where('sub_institute_id', $tenantId)->where('company_id', $companyId)
            // Only the same product's records can be the same event: another product's signal about this organisation is its own.
            ->when(($r['business_fit'] ?? null) !== null, fn ($q) => $q->where('business_fit', $r['business_fit']));
        if ($scope !== null && \App\Support\ColumnExists::has('g2g_company_opportunities', 'customer_model')) {
            // The same scope by what is stored on the record; records saved before that was stored are still matched through their run's scope key.
            $base->where(function ($w) use ($tenantId, $scope, $scopeKey) {
                $w->where(function ($x) use ($scope) {
                    foreach (['product_key', 'offer_id', 'customer_model', 'region_scope'] as $c) {
                        $scope[$c] === null ? $x->whereNull($c) : $x->where($c, $scope[$c]);
                    }
                });
                if ($scopeKey !== null && \App\Support\ColumnExists::has('g2g_research_runs', 'scope_key')) {
                    $w->orWhere(fn ($x) => $x->whereNull('customer_model')->whereIn('research_run_id', ResearchRun::where('sub_institute_id', $tenantId)->where('scope_key', $scopeKey)->select('id')));
                }
            });
        } elseif ($scopeKey !== null && \App\Support\ColumnExists::has('g2g_research_runs', 'scope_key')) {
            $base->whereIn('research_run_id', ResearchRun::where('sub_institute_id', $tenantId)->where('scope_key', $scopeKey)->select('id'));
        }

        if (in_array($r['trigger_type'], self::TENDER_TYPES, true) && ($r['reference_no'] ?? null) !== null) {
            return $base->where('reference_no', $r['reference_no'])->whereIn('trigger_type', self::TENDER_TYPES)->orderBy('id')->first();
        }

        // A record a person added by hand always has trigger type "other", so "same company, same trigger, a date within a week" would merge any
        // two of a company's posts. It is matched on what it says (word overlap) and on its exact link only.
        if ($manual) {
            return $this->similarRecent($base, $r, true);
        }

        $date = $this->effectiveDate($r['event_date'] ?? null, $r['source_published_at'] ?? null);
        if ($date === null) {
            return $this->similarRecent($base, $r, $manual);
        }
        $from = $date->copy()->subDays(self::SAME_EVENT_DAYS)->toDateString();
        $to = $date->copy()->addDays(self::SAME_EVENT_DAYS)->toDateString();

        $hits = (clone $base)->where('trigger_type', $r['trigger_type'])
            ->where(fn ($q) => $q->whereBetween('event_date', [$from, $to])
                ->orWhere(fn ($w) => $w->whereNull('event_date')->whereBetween('source_published_at', [$from, $to])))
            ->orderBy('id')->limit(20)->get();

        // Both dated and outside the window: different events, however alike the words. Only an UNDATED mention falls back to wording.
        // Inside the window, a record built on a DIFFERENT product part is another need of the same buyer (a school hiring an ERP
        // administrator and, that week, a career counsellor), not the same event: it is the same event only if it is described alike.
        return $hits->first(fn ($row) => ! $this->otherNeed($row, $r));
    }

    /**
     * Is `$row` about a DIFFERENT need than candidate `$r`? True when both name the product part they are built on, the parts differ, and the
     * two are not described in nearly the same words (the model may name another part for the same story). A record without a part is never
     * "another need": nothing says it is.
     *
     * @param  array<string, mixed>  $r
     */
    private function otherNeed(CompanyOpportunity $row, array $r): bool
    {
        $mine = strtolower((string) ($r['assessment']['product_fit']['part'] ?? ''));
        $theirs = strtolower((string) ($row->assessment['product_fit']['part'] ?? ''));
        if ($mine === '' || $theirs === '' || $mine === $theirs) {
            return false;
        }
        $words = fn (?string $t) => array_values(array_unique(array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower((string) $t)) ?: [], fn ($w) => strlen($w) > 3)));
        $a = $words($r['what_happened'] ?? $r['trigger_summary'] ?? '');
        $b = $words($row->observed_event ?: $row->trigger_summary);
        $union = count(array_unique(array_merge($a, $b)));

        return ! ($union > 0 && count(array_intersect($a, $b)) / $union >= (float) config('signals.dedupe_similarity', 0.6));
    }

    /**
     * A near-duplicate: the same buyer and trigger, seen in the last 60 days, described in nearly the same words. This is how an
     * undated mention, or the same story re-worded by a second site, joins the opportunity it is about instead of becoming a
     * second one. A genuinely different event of the same kind (different words) stays separate.
     *
     * @param  array<string, mixed>  $r
     */
    private function similarRecent($base, array $r, bool $manual = false): ?CompanyOpportunity
    {
        $words = fn (?string $t) => array_values(array_unique(array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower((string) $t)) ?: [], fn ($w) => strlen($w) > 3)));
        $mine = $words($r['what_happened'] ?? $r['trigger_summary'] ?? '');
        if (count($mine) < 4) {
            return null;
        }
        // UNDATED evidence has no event identity: nothing says two pages describe different events. Same buyer, same trigger, both undated,
        // seen on the same SITE within 60 days is one standing signal, so a new page of that site corroborates it instead of repeating it.
        $host = strtolower(preg_replace('/^www\./', '', (string) parse_url((string) ($r['source_url'] ?? ''), PHP_URL_HOST)));
        // Not for a record a person added by hand: two different posts or videos of one company on the same platform (or two pages of its site)
        // are not one standing signal just because they share a host; the person chose to add them separately. Same link, or the same account of
        // it (the word overlap below), is still recognised.
        if (! $manual && $host !== '' && ($r['event_date'] ?? null) === null && ($r['source_published_at'] ?? null) === null) {
            foreach ((clone $base)->where('trigger_type', $r['trigger_type'])->whereNull('event_date')->whereNull('source_published_at')
                ->where('first_discovered_at', '>=', now()->subDays(60))->orderByDesc('id')->limit(20)->get() as $row) {
                $rowHost = strtolower(preg_replace('/^www\./', '', (string) parse_url((string) $row->source_url, PHP_URL_HOST)));
                if ($rowHost === $host && ! $this->otherNeed($row, $r)) {
                    return $row;
                }
            }
        }

        $threshold = (float) config('signals.dedupe_similarity', 0.6);

        foreach ((clone $base)->where('trigger_type', $r['trigger_type'])->where('first_discovered_at', '>=', now()->subDays(60))->orderByDesc('id')->limit(20)->get() as $row) {
            $theirs = $words($row->observed_event ?: $row->trigger_summary);
            $union = count(array_unique(array_merge($mine, $theirs)));
            if ($union > 0 && count(array_intersect($mine, $theirs)) / $union >= $threshold) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Add a new source to an opportunity that is already stored for the same event.
     *
     * The source is appended to `sources`, a "corroborated" event is recorded, and the evidence is graded again by
     * EvidenceGrader with the number of independent domains now reporting it (a higher level is kept; a level is never
     * lowered). review_status, pipeline_status and first_discovered_at are never touched. A source the opportunity
     * already has is a duplicate.
     *
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>  $base
     * @return array{outcome: string, public: array<string, mixed>, suggestion: ?array, alias_conflicts: list<string>}
     */
    private function corroborate(int $tenantId, CompanyOpportunity $existing, \App\Domain\Signals\Opportunities\Company $company, array $r, int $scanLogId, array $base, bool $manual = false, array $meta = []): array
    {
        $sources = array_values((array) $existing->sources);
        $pathKey = $manual
            ? fn (string $u) => SourceUrl::identityKey($u)
            : fn (string $u) => preg_replace('/^www\./', '', strtolower((string) parse_url($u, PHP_URL_HOST))) . rtrim((string) parse_url($u, PHP_URL_PATH), '/');
        $key = $pathKey($r['source_url']);   // query string ignored: utm_source and friends do not make a new source
        foreach ($sources as $s) {
            if (is_array($s) && isset($s['url']) && $pathKey((string) $s['url']) === $key) {
                return ['outcome' => 'duplicate', 'public' => ['outcome' => 'duplicate', 'id' => $existing->id, 'reason' => 'Unchanged: this source is already recorded.'], ...$base];
            }
        }

        $hostOf = fn (string $u) => strtolower(preg_replace('/^www\./', '', (string) parse_url($u, PHP_URL_HOST)));
        $domainsBefore = count(array_unique(array_filter(array_map(fn ($s) => $hostOf((string) ($s['url'] ?? '')), $sources))));
        $sources[] = [
            'url' => $r['source_url'], 'title' => $r['source_title'], 'published_at' => $r['source_published_at'] ?? $r['event_date'],
            'excerpt' => $r['source_excerpt'] ?? null, 'retrieved_at' => now()->toDateTimeString(), 'content_hash' => $r['content_hash'] ?? null,
            // Who brought this source (the original source of the signal is never overwritten: it stays in source_type / source_provider).
            'via' => array_filter(['type' => $meta['source_type'] ?? null, 'provider' => $meta['source_provider'] ?? null, 'ref' => $meta['source_ref'] ?? null], fn ($v) => $v !== null),
        ];
        $domains = count(array_unique(array_filter(array_map(fn ($s) => $hostOf((string) ($s['url'] ?? '')), $sources))));

        // Grade again, with every independent domain counted. Never lower what is stored.
        $rank = fn (?string $c) => QualificationGate::CLAIM_LEVELS[$c ?? ''] ?? 0;
        $fetch = (QualificationGate::FETCH_LEVELS[$r['fetch_level']] ?? 0) > (QualificationGate::FETCH_LEVELS[$existing->fetch_level ?? ''] ?? -1) ? $r['fetch_level'] : $existing->fetch_level;
        $claim = $existing->claim_level;
        $note = $existing->evidence_note;
        if (is_array($r['evidence_input'] ?? null)) {
            $g = (new EvidenceGrader())->grade(array_merge($r['evidence_input'], ['corroborating_domains' => $domains]), $r['fetch_level'], $r['source_url'], ['name' => $r['buyer']['name'], 'website' => $company->website]);
            $candidateClaim = $g['claim_level'];
            $candidateNote = $g['note'];
        } else {
            $candidateClaim = $r['claim_level'];
            $candidateNote = $r['evidence_note'];
        }
        $upgraded = $rank($candidateClaim) > $rank($claim);
        if ($upgraded) {
            $claim = $candidateClaim;
            $note = $candidateNote;
        }

        $update = ['sources' => $sources, 'fetch_level' => $fetch, 'last_verified_at' => now()];
        $changes = ['sources' => [count($sources) - 1, count($sources)], 'corroborating_domains' => [$domainsBefore, $domains], 'source_url' => $r['source_url']];
        if ($upgraded) {
            $update += ['claim_level' => $claim, 'evidence_note' => $note, 'confidence' => $this->confidenceFor($claim), 'qualification' => $this->qualificationFor($claim, $existing->trigger_type ?? $r['trigger_type'], is_array($r['assessment'] ?? null) ? $r['assessment'] : (is_array($existing->assessment ?? null) ? $existing->assessment : null))];
            // A context item (competitor / market) stays in its section; anything else is placed again on its stored score.
            if (! in_array($existing->feed_section, [SectionAssigner::MARKET, SectionAssigner::COMPETITOR], true)) {
                $daysLeft = $existing->expires_at === null ? null : (int) now()->startOfDay()->diffInDays($existing->expires_at->copy()->startOfDay(), false);
                $update['feed_section'] = $this->sections->assign(['claim_level' => $claim, 'fetch_level' => $fetch, 'score_total' => $existing->score_total], $daysLeft) ?? SectionAssigner::WATCHING;
            }
            $changes['claim_level'] = [$existing->claim_level, $claim];
        }

        // Same pattern as an update: first_discovered_at is assigned to itself so the column can never reset.
        $existing->forceFill($update);
        CompanyOpportunity::where('id', $existing->id)->update(
            $existing->getDirty() + ['first_discovered_at' => DB::raw(DB::getQueryGrammar()->wrap('first_discovered_at')), 'updated_at' => now()]
        );
        $this->event($tenantId, $existing->id, 'corroborated', $changes, $scanLogId);
        $matches = $this->snapshotMatches($tenantId, $existing->refresh());

        return ['outcome' => 'updated', 'public' => ['outcome' => 'updated', 'id' => $existing->id, 'reason' => 'corroborated', 'changes' => array_keys($changes), 'matches' => $matches], ...$base];
    }

    /** Does the opportunity already carry this source? Compared on host and path: tracking parameters do not make a new source. */
    private function hasSource(CompanyOpportunity $opp, string $url, bool $manual = false): bool
    {
        $key = $manual
            ? fn (string $u) => SourceUrl::identityKey($u)
            : fn (string $u) => preg_replace('/^www\./', '', strtolower((string) parse_url($u, PHP_URL_HOST))) . rtrim((string) parse_url($u, PHP_URL_PATH), '/');
        foreach ((array) $opp->sources as $s) {
            if (is_array($s) && isset($s['url']) && $key((string) $s['url']) === $key($url)) {
                return true;
            }
        }

        return false;
    }

    private function legacyMatch(int $tenantId, int $companyId, string $sourceUrl): ?CompanyOpportunity
    {
        $key = $this->urlKey($sourceUrl);

        foreach (CompanyOpportunity::where('sub_institute_id', $tenantId)->where('company_id', $companyId)->whereNull('trigger_type')->get() as $row) {
            foreach ((array) $row->sources as $s) {
                if (is_array($s) && isset($s['url']) && $this->urlKey((string) $s['url']) === $key) {
                    return $row;
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $changes */
    private function event(int $tenantId, int $opportunityId, string $type, array $changes, int $scanLogId): void
    {
        OpportunityEvent::create(['sub_institute_id' => $tenantId, 'opportunity_id' => $opportunityId, 'event_type' => $type, 'changes' => $changes, 'scan_log_id' => $scanLogId]);
    }

    private function urlKey(string $url): string
    {
        $p = parse_url(strtolower($url));

        return preg_replace('/^www\./', '', $p['host'] ?? '') . rtrim($p['path'] ?? '', '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    }
}
