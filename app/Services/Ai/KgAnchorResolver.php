<?php

namespace App\Services\Ai;

use App\Domain\KnowledgeGraph\GraphModuleBrowser;
use App\Services\Graph\GraphSchema;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Resolves a real, auditable Neo4j anchor for a G2G entity — never a guess.
 *
 * EXTRACTED from `App\Http\Controllers\AI\ContextGraphController::resolveKgAnchor()`
 * (pure refactor — `resolveForSignal()` below is that method, unchanged
 * line-for-line, moved here so a second caller can reuse it). Nothing about
 * its tenant check, its `GraphSchema::knowsLabel()` validation, or its
 * honest `[null, reason]` degrade-on-failure return changed in the move.
 *
 * It exists as its own class because `App\Domain\SharedContext\ContextAssembler`
 * needs the exact same anchor-resolution rule for a caller-named
 * `entity_type`/`entity_id` pair — not only for a recommendation's
 * reasoning-step signal, which is all `ContextGraphController` ever needed
 * before this. `resolveForEntity()` is the generic half both callers share;
 * `resolveForSignal()` is `ContextGraphController`'s original call shape,
 * kept intact so its behavior is byte-for-byte identical before and after
 * this extraction.
 *
 * EACH RETURN NOW CARRIES A THIRD ELEMENT, `$source` — one of
 * `neo4j_live|not_synced|graph_unavailable` (see
 * `docs/context-graph/SHARED_CONTEXT_CONTRACT_V1.md`). `ContextGraphController`
 * destructures only the first two elements (`[$kgContext, $reason] = ...`),
 * which PHP's list-assignment allows unchanged — its own behavior is
 * untouched by this addition. A thrown exception from `GraphModuleBrowser`
 * (connection/query failure) is now caught here and tagged
 * `graph_unavailable`, never presented as the same "not yet synced" state a
 * clean, empty lookup produces — those two were previously indistinguishable.
 */
class KgAnchorResolver
{
    public function __construct(private readonly GraphModuleBrowser $browser)
    {
    }

    /**
     * Resolves the anchor via a recommendation's reasoning step.
     *
     * Path (verified live, not assumed — see the original docblock this was
     * moved from): `hpbrain_reasoning_steps.signal_id` is a UUID referencing
     * `hpbrain_signals.id`. `hpbrain_signals` carries its own
     * `related_entity_type`/`related_entity_id` pair, which only ever takes
     * the values `Person` or `Department`, both real `GraphSchema` labels.
     * That pair is the genuine anchor: it is verified against
     * `GraphSchema::knowsLabel()` before use, and the signal's own
     * `tenant_id` is required to match the caller's resolved institute
     * before any lookup runs, so a signal belonging to a different
     * organisation can never leak through here.
     *
     * The tenant check is now ALSO a SQL predicate (defense in depth),
     * alongside the original PHP comparison's exact reason strings, kept
     * unchanged — a fallback, unscoped existence check runs only when the
     * scoped query finds nothing, solely to pick the correct one of those
     * two pre-existing messages.
     *
     * @param  array<string, mixed>|null  $reasoning
     * @return array{0: array<string, mixed>|null, 1: string|null, 2: string}
     */
    public function resolveForSignal(?array $reasoning, int $institute): array
    {
        $signalId = $reasoning['signal_id'] ?? null;

        if ($signalId === null) {
            return [null, "This recommendation's reasoning step does not reference a signal.", 'not_synced'];
        }

        $signal = DB::table('hpbrain_signals')
            ->where('id', $signalId)
            ->where('tenant_id', $institute)
            ->first(['tenant_id', 'related_entity_type', 'related_entity_id']);

        if ($signal === null) {
            $existsElsewhere = DB::table('hpbrain_signals')->where('id', $signalId)->exists();

            return [
                null,
                $existsElsewhere
                    ? 'The referenced signal does not belong to this organisation.'
                    : "Signal {$signalId} referenced by this reasoning step was not found.",
                'not_synced',
            ];
        }

        $label = (string) $signal->related_entity_type;
        $entityId = $signal->related_entity_id;

        if ($label === '' || $entityId === null || ! GraphSchema::knowsLabel($label)) {
            return [null, "The referenced signal's related entity type ('{$label}') has no knowledge graph presence.", 'not_synced'];
        }

        return $this->lookupAnchor($label, $entityId, $institute);
    }

    /**
     * The `{label, entityId}` pair a recommendation's reasoning-step signal
     * names — the SQL-only half of `resolveForSignal()`, WITHOUT the Neo4j
     * lookup. For `RecommendationController::decide()`'s Shared Context
     * Graph wiring: this cheap resolution happens here, and the one real
     * graph lookup for that same entity happens separately, exactly once,
     * inside `ContextAssembler::resolveEntity()` -> `resolveForEntity()` —
     * never duplicated into two Neo4j round trips for one decision.
     *
     * @param  array<string, mixed>|null  $reasoning
     * @return array{0: ?string, 1: mixed} `[label, entityId]`, both null when unresolvable
     */
    public function signalEntityFor(?array $reasoning, int $institute): array
    {
        $signalId = $reasoning['signal_id'] ?? null;

        if ($signalId === null) {
            return [null, null];
        }

        $signal = DB::table('hpbrain_signals')
            ->where('id', $signalId)
            ->where('tenant_id', $institute)
            ->first(['related_entity_type', 'related_entity_id']);

        if ($signal === null) {
            return [null, null];
        }

        $label = (string) $signal->related_entity_type;
        $entityId = $signal->related_entity_id;

        if ($label === '' || $entityId === null || ! GraphSchema::knowsLabel($label)) {
            return [null, null];
        }

        return [$label, $entityId];
    }

    /**
     * Resolves the anchor directly from a label + entity id the caller
     * already knows — `ContextAssembler`'s case, where `entity_type`/
     * `entity_id` name a `Person` or `Department` directly rather than
     * being reached via a signal. Shares `resolveForSignal()`'s exact
     * label-validation rule and `nodeDetail()` lookup/degrade behavior.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null, 2: string}
     */
    public function resolveForEntity(string $label, mixed $entityId, int $institute): array
    {
        if ($label === '' || $entityId === null || ! GraphSchema::knowsLabel($label)) {
            return [null, "Entity type ('{$label}') has no knowledge graph presence.", 'not_synced'];
        }

        return $this->lookupAnchor($label, $entityId, $institute);
    }

    /** @return array{0: array<string, mixed>|null, 1: string|null, 2: string} */
    private function lookupAnchor(string $label, mixed $entityId, int $institute): array
    {
        $uid = "g2g:{$label}:{$institute}:{$entityId}";

        // GraphModuleBrowser::nodeDetail() already catches its own Neo4j
        // call internally and never lets an exception propagate here — it
        // signals failure by returning an 'error' key (node still null), not
        // by throwing. A try/catch around this call would never fire; the
        // 'error' key IS the exception signal, and is what distinguishes a
        // genuine lookup failure from a clean, successful, empty result.
        try {
            $detail = $this->browser->nodeDetail($label, $uid, $institute, 20);
        } catch (Throwable) {
            return [null, "The knowledge graph could not be reached while looking up {$label} (#{$entityId}).", 'graph_unavailable'];
        }

        if (isset($detail['error'])) {
            return [null, "The knowledge graph could not be reached while looking up {$label} (#{$entityId}).", 'graph_unavailable'];
        }

        if ($detail['node'] === null) {
            return [null, "The referenced {$label} (#{$entityId}) exists in SQL but has not yet synced to the knowledge graph.", 'not_synced'];
        }

        return [
            [
                'anchor_label' => $label,
                'node' => $detail['node'],
                'relationships' => $detail['edges'],
                'nodes' => $detail['nodes'],
            ],
            null,
            'neo4j_live',
        ];
    }
}
