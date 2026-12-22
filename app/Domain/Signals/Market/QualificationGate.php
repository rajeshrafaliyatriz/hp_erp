<?php

namespace App\Domain\Signals\Market;

use App\Domain\Signals\Support\PlacePlaceholders;
use Illuminate\Support\Carbon;

/**
 * The qualification gates for one imported demand-side record. Pure: no database, no clock
 * beyond `now()`, so every rule is unit-testable.
 *
 * `evaluate()` returns either a rejection ("code" + "reason") or a normalised record ready to
 * store, plus any evidence downgrade it applied. A record with no issuing authority, no date or
 * no named trigger is a rumour, and is rejected rather than stored.
 */
final class QualificationGate
{
    public const TRIGGER_TYPES = ['tender', 'rfp', 'eoi', 'rfq', 'programme', 'regulation', 'expansion', 'funding', 'acquisition', 'leadership', 'hiring', 'partnership', 'vendor_search', 'pain_point', 'other'];
    public const BUYER_TYPES = ['government', 'institutional', 'sme', 'school', 'enterprise', 'other', 'school_group', 'college', 'university', 'public_sector', 'hospital', 'training_institute'];
    public const CLAIM_LEVELS = ['confirmed' => 3, 'inference' => 2, 'hypothesis' => 1];
    public const FETCH_LEVELS = ['full_document' => 3, 'page_text' => 2, 'search_snippet' => 1, 'blocked' => 0];
    public const BUSINESS_FIT = ['eb', 'scholar', 'g2g', 'multiple'];

    /** @var list<string> product values the running research has registered for ITS OWN product (an organisation's own product), set by server code only */
    private static array $ownProductFits = [];

    /**
     * Lets the gate accept the business-fit value of the organisation's own product that is being researched right now. Nothing outside the
     * server can add one (a record cannot name its own allowed values), the value must be a well-formed product key, and the built-in list is
     * unchanged. Every other rule of the gate still applies to the record.
     */
    public static function allowOwnProductFit(?string $fit): void
    {
        if ($fit !== null && preg_match('/^[a-z][a-z0-9_]{2,19}$/', $fit) === 1 && ! in_array($fit, self::BUSINESS_FIT, true) && ! in_array($fit, self::$ownProductFits, true)) {
            self::$ownProductFits[] = $fit;
        }
    }

    public static function forgetOwnProductFits(): void
    {
        self::$ownProductFits = [];
    }

    /** @return list<string> */
    private function businessFits(): array
    {
        return [...self::BUSINESS_FIT, ...self::$ownProductFits];
    }
    public const ENTRY_POINTS = ['discovery_meeting', 'pilot', 'poc', 'paid_assessment', 'workshop', 'si_partnership', 'rfp_response', 'other'];
    public const SCALES = ['small', 'medium', 'large', 'strategic'];
    public const CONTEXTS = ['market', 'competitor'];
    public const SCORE_KEYS = ['buying_signal', 'problem_fit', 'product_fit', 'accessibility', 'urgency', 'potential_value', 'evidence_quality'];

    /** Closing-date style tenders: their expiry is the closing date. */
    private const TENDER_TYPES = ['tender', 'rfp', 'eoi', 'rfq'];

    private const GOV_TRACK = '/\b(?i:mission\s+karmayogi|karmayogi|capacity\s+building\s+commission|igot)\b|\b(?:CBP|CBC)\b/u';

    /**
     * The first date field that is not an ISO calendar date, as a sentence a person can act on; null when every date given is acceptable.
     * event_date, expires_at, closing_date and deadline are YYYY-MM-DD; observed_at may also carry a time (ISO 8601). Blank fields are not checked here:
     * a missing date is its own rejection.
     *
     * @param  array<string, mixed>  $r
     */
    private function strictDateProblem(array $r): ?string
    {
        $isoDate = fn (string $v): bool => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        $isoDateTime = fn (string $v): bool => preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ]([01]\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d+)?)?(Z|[+-]([01]\d|2[0-3]):?[0-5]\d)?$/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);

        foreach (['event_date' => false, 'observed_at' => true, 'expires_at' => false, 'closing_date' => false, 'deadline' => false] as $field => $allowsTime) {
            if (! array_key_exists($field, $r) || $r[$field] === null || (is_string($r[$field]) && trim($r[$field]) === '')) {
                continue;
            }
            $value = $r[$field];
            $text = is_scalar($value) ? trim((string) $value) : null;
            if ($text !== null && ($isoDate($text) || ($allowsTime && $isoDateTime($text)))) {
                continue;
            }
            $shown = $text !== null ? '"' . mb_substr($text, 0, 60) . '"' : 'that value';

            return "{$field} {$shown} is not a date G2G can accept. Write it as " . ($allowsTime ? 'YYYY-MM-DD, or YYYY-MM-DDTHH:MM:SS+05:30 with a time' : 'YYYY-MM-DD')
                . ', for example 2026-11-24. Relative or ambiguous dates such as "last Tuesday", "yesterday", "24/11/2026" or "Nov 24" are refused: G2G would otherwise work them out '
                . 'from the day it imports the signal, not the day the event happened.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $r  one raw record, in the documented import schema
     * @return array{ok: false, code: string, reason: string}|array{ok: true, record: array<string, mixed>, notes: list<string>}
     */
    public function evaluate(array $r, bool $strictDates = false): array
    {
        $buyer = is_array($r['buyer'] ?? null) ? $r['buyer'] : [];
        $name = $this->str($buyer['name'] ?? null);
        $summary = $this->str($r['trigger_summary'] ?? null);
        $url = $this->str($r['source_url'] ?? null);

        if ($name === null) {
            return $this->reject('missing_buyer', 'No issuing/buyer organisation. An item with no issuing authority is a rumour.');
        }
        if ($summary === null) {
            return $this->reject('missing_trigger', 'No named trigger event (trigger_summary).');
        }

        // A pack's hard rule (coaching centre, college, edtech vendor, ...) removes the lead however strong it looks.
        $outside = $this->str($r['icp_disqualifier'] ?? null);
        if ($outside !== null) {
            return $this->reject('outside_icp', "Outside the ideal customer profile: {$outside}.");
        }

        // Opt-in (the AI signal sources use it): a date must be written as an ISO calendar date. A phrase such as "last Tuesday" is otherwise worked out
        // from the day the signal is IMPORTED, which silently gives the wrong event date. Every other import path keeps its existing, more lenient reading.
        if ($strictDates && ($problem = $this->strictDateProblem($r)) !== null) {
            return $this->reject('invalid_date', $problem);
        }

        $eventDate = $this->date($r['event_date'] ?? null);
        $observedAt = $this->date($r['observed_at'] ?? null);
        if ($this->str($r['event_date'] ?? null) !== null && $eventDate === null) {
            return $this->reject('invalid_date', 'event_date is not a valid date.');
        }
        if ($eventDate === null && $observedAt === null) {
            return $this->reject('missing_date', 'No date: provide event_date or observed_at.');
        }

        if ($url === null || ! preg_match('#^https?://\S+$#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return $this->reject('missing_source_url', 'source_url is required and must be an http(s) URL.');
        }

        // A record that carries an `evidence` block (the web-research path) never states its own
        // claim_level: it is DERIVED by EvidenceGrader. A record without one (the daily-scan import)
        // supplies claim_level as before and is only ever downgraded, never upgraded.
        $evidence = is_array($r['evidence'] ?? null) ? $r['evidence'] : null;
        $claim = $this->enum($r['claim_level'] ?? null, array_keys(self::CLAIM_LEVELS));
        if ($claim === null && $evidence === null) {
            return $this->reject('invalid_claim_level', 'claim_level must be one of: ' . implode(', ', array_keys(self::CLAIM_LEVELS)) . '.');
        }
        $fetch = $this->enum($r['fetch_level'] ?? null, array_keys(self::FETCH_LEVELS));
        if ($fetch === null) {
            $rawFetch = $r['fetch_level'] ?? null;
            $shownFetch = is_scalar($rawFetch) ? mb_substr(trim((string) $rawFetch), 0, 80) : get_debug_type($rawFetch);

            return $this->reject('invalid_fetch_level', 'Unsupported fetch_level ' . json_encode($shownFetch, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                . '. Use one of: ' . implode(', ', array_keys(self::FETCH_LEVELS)) . '.');
        }

        $trigger = $this->enum($r['trigger_type'] ?? 'other', self::TRIGGER_TYPES);
        if ($trigger === null) {
            return $this->reject('invalid_trigger_type', 'trigger_type must be one of: ' . implode(', ', self::TRIGGER_TYPES) . '.');
        }

        foreach (['business_fit' => $this->businessFits(), 'entry_point' => self::ENTRY_POINTS, 'scale' => self::SCALES] as $field => $allowed) {
            if ($this->str($r[$field] ?? null) !== null && $this->enum($r[$field], $allowed) === null) {
                return $this->reject('invalid_' . $field, "{$field} must be one of: " . implode(', ', $allowed) . '.');
            }
        }

        $context = $this->enum($r['context'] ?? null, self::CONTEXTS);
        if ($this->str($r['context'] ?? null) !== null && $context === null) {
            return $this->reject('invalid_context', 'context must be one of: ' . implode(', ', self::CONTEXTS) . '.');
        }

        // BACKSTOP: an organisation that sells what we sell is never a buyer, even if the model forgot to say so. It becomes a
        // context item (a possible partner), and a context item can never land in immediate action or the watchlist
        // (SectionAssigner). A competitor the model already marked stays a competitor.
        if ($context === null && filter_var($r['icp_vendor'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $context = 'market';
        }

        $entryReason = $this->str($r['entry_point_reason'] ?? null);
        if ($this->enum($r['entry_point'] ?? null, self::ENTRY_POINTS) === 'other' && ($entryReason === null || mb_strlen($entryReason) < 10)) {
            return $this->reject('entry_point_other_needs_reason', "entry_point 'other' needs a stated reason (entry_point_reason, at least 10 characters). A dump bucket is not an entry point.");
        }

        $sellLine = $this->str($r['what_we_could_sell'] ?? null);
        if ($sellLine !== null && $this->isVagueSellLine($sellLine)) {
            return $this->reject('vague_sell_line', "what_we_could_sell is too vague (\"{$sellLine}\"). Name the concrete deliverable, scope and buyer unit, e.g. 'capability mapping pilot for 3 departments'.");
        }

        $buyerType = $this->str($buyer['type'] ?? null);
        if ($buyerType !== null && $this->enum($buyerType, self::BUYER_TYPES) === null) {
            return $this->reject('invalid_buyer_type', 'buyer.type must be one of: ' . implode(', ', self::BUYER_TYPES) . '.');
        }
        $buyerType = $buyerType === null ? null : strtolower($buyerType);

        $codes = $this->needCodes($r['candidate_need_codes'] ?? []);
        if ($codes === null) {
            return $this->reject('invalid_need_code', 'candidate_need_codes must be codes from N01 to N20.');
        }

        $scores = $this->scores($r['scores'] ?? null);
        if ($scores === false) {
            return $this->reject('invalid_scores', 'scores must contain all seven keys (' . implode(', ', self::SCORE_KEYS) . '), each an integer from 1 to 5.');
        }

        // Expiry: explicit, else a tender's closing date, else none ("no expiry").
        $expires = $this->date($r['expires_at'] ?? null)
            ?? (in_array($trigger, self::TENDER_TYPES, true) ? $this->date($r['closing_date'] ?? ($r['deadline'] ?? null)) : null);

        // A tender whose closing date has passed is not an opportunity any more, whichever path it arrives by.
        if (in_array($trigger, self::TENDER_TYPES, true) && $expires !== null && $expires->lt(now()->startOfDay())) {
            return $this->reject('expired_tender', 'The closing date of the tender (' . $expires->toDateString() . ') has passed.');
        }

        // A record that states its `intent` comes from the ScholarClone signal engine: how hot it is comes from
        // SignalStrength (plain rules), not from seven scores the model gave itself.
        $intent = $this->enum($r['intent'] ?? null, SignalStrength::INTENTS);
        $strength = null;

        // Buying intent (decided from verified indicators by BuyingIntent) must reach the configured floor to enter the feed at all.
        $buyingIntent = $this->enum($r['buying_intent'] ?? null, array_keys(\App\Domain\Signals\Scholar\BuyingIntent::LEVELS));
        $floor = (string) config('sales_pull.qualification.min_intent_for_feed', 'unconfirmed');
        // A researched record with no intent assessment is 'unconfirmed', not exempt: leaving the intent out never gets past the floor.
        $judgedIntent = $buyingIntent ?? (is_array($r['evidence'] ?? null) ? 'unconfirmed' : null);
        if ($judgedIntent !== null && $context === null && ! \App\Domain\Signals\Scholar\BuyingIntent::atLeast($judgedIntent, $floor)) {
            return $this->reject('below_intent_floor', "Buying intent is '{$judgedIntent}', below the configured minimum '{$floor}'.");
        }

        $notes = [];
        $evidenceNote = null;

        if ($evidence !== null) {
            $graded = (new EvidenceGrader())->grade($evidence, $fetch, $url, ['name' => $name, 'website' => $this->url($buyer['website'] ?? null)]);
            $claim = $graded['claim_level'];
            $evidenceNote = $graded['note'];
        }

        // Evidence grade: a snippet or a blocked page can never support a "confirmed" claim.
        if ($claim === 'confirmed' && self::FETCH_LEVELS[$fetch] < self::FETCH_LEVELS['page_text']) {
            $claim = 'inference';
            $evidenceNote = "Downgraded from confirmed to inference: the source was only seen as '{$fetch}'.";
            $notes[] = $evidenceNote;
        }

        if ($evidence !== null) {
            if ($context === null) {
                $missing = array_keys(array_filter([
                    'what_we_could_sell' => $sellLine === null,
                    'entry_point' => $this->enum($r['entry_point'] ?? null, self::ENTRY_POINTS) === null,
                    'soft_marketing_angle' => $this->str($r['soft_marketing_angle'] ?? null) === null,
                    'likely_problem' => $this->str($r['likely_problem'] ?? null) === null,
                ]));
                if ($missing !== []) {
                    return $this->reject('incomplete_card', 'Every lead must carry the full card; missing: ' . implode(', ', $missing) . '.');
                }
            }
            if ($scores === null && $intent === null) {
                return $this->reject('missing_scores', 'A researched lead must carry all seven 1-5 scores.');
            }
            // The face of the card must read as plain English (jargon_on_card, sentence_too_long, missing_so_what).
            $plain = $this->faceViolations($r + ['context' => $context]);
            if ($plain !== []) {
                return $this->reject($plain[0]['code'], $plain[0]['reason']);
            }
            if ($intent !== null) {
                $strength = (new SignalStrength())->assess([
                    'trigger_type' => $trigger, 'intent' => $intent, 'buying_intent' => $buyingIntent, 'event_date' => $eventDate?->toDateString(),
                    'source_published_at' => $this->date($r['source_published_at'] ?? null)?->toDateString(),
                    'observed_at' => ($observedAt ?? $eventDate)?->toDateString(), 'expires_at' => $expires?->toDateString(),
                    'quote_verified' => (bool) filter_var($evidence['quote_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ]);
                // The deterministic fit (see OpportunityFit): a candidate that fits its product too little is refused, and a weak fit is never shown
                // as a hot signal, whatever the intent and trigger alone would say.
                $fit = is_array($r['assessment']['fit'] ?? null) && isset($r['assessment']['fit']['total']) ? (int) $r['assessment']['fit']['total'] : null;
                if ($context === null && $fit !== null) {
                    $minFit = (int) config('signals.qualification.min_fit', 25);
                    if ($fit < $minFit) {
                        return $this->reject('below_fit_floor', "Fit with the product is {$fit} of 100, below the minimum of {$minFit}.");
                    }
                    $hotFit = (int) config('signals.qualification.min_fit_for_hot', 60);
                    if (($strength['strength'] ?? null) === 'hot' && $fit < $hotFit) {
                        $strength['strength'] = 'warm';
                        $strength['reason'] = rtrim((string) ($strength['reason'] ?? ''), '. ') . ". Rated warm, not hot: fit with the product is {$fit} of 100 (hot needs {$hotFit}).";
                    }
                }
            } else {
                $bar = (new SectionAssigner())->assign(['claim_level' => $claim, 'fetch_level' => $fetch, 'score_total' => $scores['total'], 'context' => $context]);
                if ($bar === null) {
                    return $this->reject('below_score_bar', "Scored {$scores['total']} with {$claim} evidence: below the bar for the feed.");
                }
            }
        }

        // Government track: central capacity-building bodies are reached through an SI partner.
        // The place the record names (GEO-CONTRACT part 3). A placeholder ("Identified from Source", "N/A") is no place: it is dropped here, so nothing after the gate stores it as
        // words or reads it as a place. Each part is kept as the producer wrote it (cut to what the columns hold); the importer resolves it into ids.
        $place = fn (string $key, int $max): ?string => ($t = PlacePlaceholders::clean($buyer[$key] ?? null)) === null ? null : mb_substr($t, 0, $max);
        $state = $place('state', 100);
        $placeSource = ($buyer['place_source'] ?? null) === 'evidence' ? 'evidence' : null;
        $haystack = implode(' ', array_filter([$name, $summary, $this->str($r['what_happened'] ?? null), $this->str($r['source_title'] ?? null)]));
        // "A government buyer with no state": a state the buyer DECLARED (a producer's `state`) says it is a state body. A state the extraction only READ out of a source text
        // (place_source 'evidence') says where the page puts it, not that it is a state body, so it never cancels the flag (a central body "in New Delhi" stays flagged).
        $govTrack = filter_var($r['is_government_track'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || ($buyerType === 'government' && ($state === null || $placeSource === 'evidence') && preg_match(self::GOV_TRACK, $haystack) === 1);

        $entry = $this->enum($r['entry_point'] ?? null, self::ENTRY_POINTS) ?? ($govTrack ? 'si_partnership' : null);

        $record = [
            'buyer' => [
                'name' => $name, 'type' => $buyerType, 'state' => $state, 'website' => $this->url($buyer['website'] ?? null),
                'industry' => $this->str($buyer['industry'] ?? null), 'location' => $place('location', 191),
                'aliases' => $this->aliases($buyer['aliases'] ?? []),
                // The rest of the place (null where the record states none): the importer turns it into the company's and the signal's state and city ids.
                'city' => $place('city', 100), 'pincode' => $place('pincode', 20) ?? $place('postal_code', 20), 'address' => $place('address', 255), 'country' => $place('country', 80),
                'state_id' => $this->wholeId($buyer['state_id'] ?? null), 'city_id' => $this->wholeId($buyer['city_id'] ?? null), 'place_source' => $placeSource,
            ],
            'trigger_type' => $trigger,
            'trigger_summary' => $summary,
            'headline' => ($h = $this->str($r['headline'] ?? null)) === null ? null : mb_substr($h, 0, 191),
            'what_happened' => $this->str($r['what_happened'] ?? null),
            'source_url' => $url,
            'source_title' => $this->str($r['source_title'] ?? null),
            'source_published_at' => $this->date($r['source_published_at'] ?? null)?->toDateString(),
            'reference_no' => $this->str($r['reference_no'] ?? null),
            'event_date' => $eventDate?->toDateString(),
            'observed_at' => ($observedAt ?? $eventDate)?->toDateTimeString(),
            'expires_at' => $expires?->toDateString(),
            'claim_level' => $claim,
            'fetch_level' => $fetch,
            'evidence_note' => $evidenceNote,
            'business_fit' => $this->enum($r['business_fit'] ?? null, $this->businessFits()),
            'candidate_need_codes' => $codes,
            'buyer_segment' => $this->str($r['buyer_segment'] ?? null),
            'likely_problem' => $this->str($r['likely_problem'] ?? null),
            'likely_stakeholder' => $this->str($r['likely_stakeholder'] ?? null),
            'what_we_could_sell' => $this->str($r['what_we_could_sell'] ?? null),
            'entry_point' => $entry,
            'scale' => $this->enum($r['scale'] ?? null, self::SCALES),
            'estimated_value' => $this->str($r['estimated_value'] ?? null),
            'is_government_track' => $govTrack,
            'partner_route_note' => $this->str($r['partner_route_note'] ?? null),
            'soft_marketing_angle' => $this->str($r['soft_marketing_angle'] ?? null),
            'scores' => $scores ?: null,
            'score_reasoning' => is_array($r['scores'] ?? null) ? $this->str($r['scores']['reasoning'] ?? null) : null,
            'is_sample' => filter_var($r['is_sample'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'context' => $context,
            'entry_point_reason' => $entryReason,
            'content_hash' => $this->str($r['content_hash'] ?? null),
            'source_excerpt' => ($e = $this->str($r['source_excerpt'] ?? null)) === null ? null : mb_substr($e, 0, 1000),
            'intent' => $intent,
            'buying_intent' => $buyingIntent,
            'assessment' => is_array($r['assessment'] ?? null) ? $r['assessment'] + ['opportunity' => $strength ? ['strength' => $strength['strength'], 'reason' => $strength['reason'], 'age_days' => $strength['age_days']] : null] : null,
            'strength' => $strength['strength'] ?? null,
            'strength_reason' => $strength['reason'] ?? null,
            'evidence_derived' => $evidence !== null,
            'evidence_input' => $evidence,
        ];

        return ['ok' => true, 'record' => $record, 'notes' => $notes];
    }

    /** Does `$new` represent real progress over a stored signal? (a later date, escalation, amendment) */
    public static function hasAdvanced(array $stored, array $new): bool
    {
        if ($new['event_date'] !== null && ($stored['event_date'] ?? null) === null) {
            return true;
        }
        if ($new['event_date'] !== null && $new['event_date'] > $stored['event_date']) {
            return true;
        }
        if ($new['expires_at'] !== null && $new['expires_at'] !== ($stored['expires_at'] ?? null)) {
            return true; // amendment: the deadline moved
        }
        if ((self::CLAIM_LEVELS[$new['claim_level']] ?? 0) > (self::CLAIM_LEVELS[$stored['claim_level'] ?? ''] ?? 0)) {
            return true;
        }
        if ((self::FETCH_LEVELS[$new['fetch_level']] ?? 0) > (self::FETCH_LEVELS[$stored['fetch_level'] ?? ''] ?? -1)) {
            return true;
        }

        return false;
    }

    /**
     * A sell line must name something concrete. It fails when it is, or after removing vague terms
     * and filler words reduces to, fewer than `min_specific_words` words ("AI solution",
     * "digital transformation", "our platform"). Word lists live in config('signals.card.sell_line').
     */
    public function isVagueSellLine(string $line): bool
    {
        $cfg = (array) config('signals.card.sell_line');
        $clean = fn (string $t): string => trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s]+/', ' ', mb_strtolower($t)) ?? '') ?? '');

        $norm = $clean($line);
        $vague = array_map(fn ($t) => $clean((string) $t), (array) ($cfg['vague_terms'] ?? []));
        if ($norm === '' || in_array($norm, $vague, true)) {
            return true;
        }

        // Strip vague phrases first (longest first), then filler words; what is left is specific.
        usort($vague, fn ($a, $b) => strlen($b) <=> strlen($a));
        $rest = ' ' . $norm . ' ';
        foreach ($vague as $term) {
            if ($term !== '') {
                $rest = str_replace(' ' . $term . ' ', '  ', $rest);
            }
        }
        $filler = (array) ($cfg['filler_words'] ?? []);
        $specific = array_filter(preg_split('/\s+/', trim($rest)) ?: [], fn ($w) => $w !== '' && ! in_array($w, $filler, true));

        return count($specific) < (int) ($cfg['min_specific_words'] ?? 3);
    }

    /**
     * Plain-English violations on the face of a researched lead. Public so the researcher can give
     * the model one fair second attempt; the gate still enforces them in evaluate().
     *
     * @param  array<string, mixed>  $r
     * @return list<array{code: string, field: string, reason: string}>
     */
    public function faceViolations(array $r): array
    {
        return (new PlainLanguageRules())->violations([
            'headline' => $this->str($r['headline'] ?? null),
            'what_happened' => $this->str($r['what_happened'] ?? null),
            'likely_problem' => $this->str($r['likely_problem'] ?? null),
            'soft_marketing_angle' => $this->str($r['soft_marketing_angle'] ?? null),
        ], $this->enum($r['context'] ?? null, self::CONTEXTS) === null);
    }

    private function reject(string $code, string $reason): array
    {
        return ['ok' => false, 'code' => $code, 'reason' => $reason];
    }

    private function str(mixed $v): ?string
    {
        if (! is_string($v) && ! is_numeric($v)) {
            return null;
        }
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    /** A positive whole number (one of OUR place ids a producer sent), else null. */
    private function wholeId(mixed $v): ?int
    {
        return (is_int($v) && $v > 0) || (is_string($v) && ctype_digit($v) && (int) $v > 0) ? (int) $v : null;
    }

    private function url(mixed $v): ?string
    {
        $v = $this->str($v);

        return $v !== null && preg_match('#^https?://\S+$#i', $v) ? $v : null;
    }

    /** @return list<string> */
    private function aliases(mixed $v): array
    {
        if (is_string($v)) {
            $v = explode('|', $v);
        }

        return array_values(array_filter(array_map(fn ($a) => $this->str($a), (array) $v)));
    }

    /** @param list<string> $allowed */
    private function enum(mixed $v, array $allowed): ?string
    {
        $v = $this->str($v);
        $v = $v === null ? null : strtolower($v);

        return $v !== null && in_array($v, $allowed, true) ? $v : null;
    }

    private function date(mixed $v): ?Carbon
    {
        $v = $this->str($v);
        if ($v === null) {
            return null;
        }
        try {
            return Carbon::parse($v);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string>|null null when any code is invalid */
    private function needCodes(mixed $v): ?array
    {
        if (is_string($v)) {
            $v = preg_split('/[\s,;|]+/', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $out = [];
        foreach ((array) $v as $code) {
            $code = strtoupper(trim((string) $code));
            if ($code === '') {
                continue;
            }
            if (! preg_match('/^N(0[1-9]|1\d|20)$/', $code)) {
                return null;
            }
            $out[$code] = $code;
        }

        return array_values($out);
    }

    /** @return array<string, int>|false|null null = no scores supplied; false = invalid; else the seven scores plus 'total' */
    private function scores(mixed $v): array|false|null
    {
        if ($v === null || $v === []) {
            return null;
        }
        if (! is_array($v)) {
            return false;
        }
        if (array_intersect(self::SCORE_KEYS, array_keys($v)) === []) {
            return null; // only a reasoning note: no scores were supplied
        }

        $out = [];
        foreach (self::SCORE_KEYS as $key) {
            $s = $v[$key] ?? null;
            if (! (is_int($s) || (is_string($s) && ctype_digit($s))) || (int) $s < 1 || (int) $s > 5) {
                return false;
            }
            $out[$key] = (int) $s;
        }
        $out['total'] = array_sum($out);

        return $out;
    }
}
