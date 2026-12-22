<?php

namespace App\Domain\KnowledgeGraph\Adapters;

use App\Domain\AI\Support\SchemaCache;
use App\Services\Graph\GraphSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Reads the 4 confirmed, read-only touchpoints into Enterprise Brain's
 * `hpbrain_*` tables and shapes them into `CrossRefRecord`s for
 * `G2gGraphProjector::upsertCrossReferenceNode()`.
 *
 * Column shapes below were verified directly against the live database on
 * 2026-12-08 (`information_schema.columns`, plus sample rows) — not
 * transcribed from the earlier code-usage-only inference. Two real findings
 * from that verification shape this class:
 *
 * 1. **`tenant_id` is NOT always a real G2G tenant.** `hpbrain_signals` is
 *    clean (5/5 rows, all `tenant_id=22`, a real `school_setup.id`), but
 *    `hpbrain_evidence` is 25,540/25,953 rows (98.4%) stamped with tenant
 *    ids like `1000000`/`1000010` that do not exist in `school_setup` at
 *    all — Enterprise Brain's own standalone pilot datasets (FiberValley,
 *    Lions School, etc., per the sales-training content's own description),
 *    sharing this physical database but having nothing to do with any real
 *    G2G tenant. `hpbrain_entity_mappings` is 78% real / 22% foreign the
 *    same way. `resolveTenant()` validates every tenant_id against a live
 *    `school_setup` snapshot and SKIPS (not fabricates) a row whose tenant
 *    doesn't exist here — see its own docblock.
 * 2. **A `signal_id`/`related_entity_id` can dangle.** Only 5/25,953
 *    evidence rows and 9/41 reasoning_steps rows reference one of the 5
 *    real `hpbrain_signals` rows; the rest point at signal ids with no
 *    corresponding row in this `hpbrain_signals` table at all (a larger EB
 *    universe this table is only a fragment of). `G2gGraphProjector`'s
 *    edge-write `MERGE ... ON CREATE SET` would otherwise silently create an
 *    empty stub `EbSignal` node just to satisfy the edge target — exactly
 *    the "do not fabricate missing nodes" this must not do. `edgeTargets()`
 *    verifies a target actually exists (or will be synced) before emitting
 *    an edge; otherwise the node itself still syncs, edge-less, and the
 *    omission is counted/logged, not silently dropped.
 */
class EnterpriseBrainGraphAdapter implements ProductGraphAdapter
{
    private const SCHEMA_VERSION = 'hpbrain-v1';

    /** @var array<int, true>|null cached once per instance: every real school_setup.id */
    private ?array $validTenantIds = null;

    /**
     * Column existence MUST go through SchemaCache, never
     * `Illuminate\Support\Facades\Schema::hasColumn()` directly — that
     * (and `getColumnListing()`/`getColumns()`) crashes on this estate's
     * live MariaDB 10.1, which lacks the `generation_expression` column
     * Laravel's introspection query asks for post-10.2. See
     * `App\Database\Schema\LegacyMariaDbSchemaGrammar` and
     * `SchemaCache`'s own docblock. `Schema::hasTable()` is unaffected, but
     * this class uses `$schema->hasTable()` too, for the shared
     * per-request memoisation every other AI reader already gets.
     */
    public function __construct(private readonly SchemaCache $schema)
    {
    }

    public function productKey(): string
    {
        return 'enterprise_brain';
    }

    public function schemaVersion(): string
    {
        return self::SCHEMA_VERSION;
    }

    public function touchpoints(): array
    {
        return ['hpbrain_signals', 'hpbrain_evidence', 'hpbrain_reasoning_steps', 'hpbrain_entity_mappings'];
    }

    public function pullNodes(string $touchpoint, ?string $afterCursor, int $limit): CrossRefBatch
    {
        return match ($touchpoint) {
            'hpbrain_signals' => $this->pullSignals($afterCursor, $limit),
            'hpbrain_evidence' => $this->pullEvidence($afterCursor, $limit),
            'hpbrain_reasoning_steps' => $this->pullReasoningSteps($afterCursor, $limit),
            'hpbrain_entity_mappings' => $this->pullEntityMappings($afterCursor, $limit),
            default => throw new RuntimeException("EnterpriseBrainGraphAdapter does not know touchpoint '{$touchpoint}'."),
        };
    }

    /**
     * `hpbrain_signals.id` is a UUID (confirmed live: e.g.
     * `102e80ec-67d9-5aca-bde5-7ca67cda3365`) — no reliable numeric
     * ordering, so cursor pagination orders by `created_date` (the REAL
     * timestamp column on every one of these 4 tables — NOT `created_at`,
     * which none of them have; an earlier version of this class checked for
     * `created_at` and always missed, silently degrading to the riskier
     * id-only fallback every single run) plus `id` as a tiebreaker.
     *
     * Real, confirmed columns used: `id`, `tenant_id`, `related_entity_type`,
     * `related_entity_id`, `department_id`, `classification`, `severity`,
     * `priority`, `source`, `status`, `metadata` (JSON; `title` extracted
     * defensively). `metadata.title` and the rest are genuinely present on
     * the live table — not a guess.
     */
    private function pullSignals(?string $afterCursor, int $limit): CrossRefBatch
    {
        $select = ['id', 'tenant_id', 'related_entity_type', 'related_entity_id', 'department_id'];
        $optional = ['classification', 'severity', 'priority', 'source', 'status', 'metadata'];

        $result = $this->paginate('hpbrain_signals', 'id', $afterCursor, $limit, $select, $optional);

        $records = [];
        $skipped = [];
        $edgeOmissions = [];

        foreach ($result['items'] as $row) {
            [$tenantId, $skipReason] = $this->resolveTenant($row->tenant_id, allowGlobal: false);

            if ($skipReason !== null) {
                $skipped[] = $skipReason;

                continue;
            }

            $props = [
                'signalId' => (string) $row->id,
                'relatedEntityType' => $row->related_entity_type ?? null,
                'relatedEntityId' => $row->related_entity_id !== null ? (string) $row->related_entity_id : null,
            ];
            $this->copyOptional($row, $props, [
                'classification' => 'classification', 'severity' => 'severity',
                'priority' => 'priority', 'source' => 'source', 'status' => 'status',
            ]);

            if (isset($row->metadata)) {
                $decoded = json_decode((string) $row->metadata, true);
                if (is_array($decoded) && isset($decoded['title']) && is_string($decoded['title'])) {
                    $props['title'] = $decoded['title'];
                }
            }

            $edges = [];
            $label = (string) ($row->related_entity_type ?? '');

            if ($label !== '' && $row->related_entity_id !== null && GraphSchema::knowsLabel($label)) {
                if ($this->g2gNodeExists($label, $tenantId, (string) $row->related_entity_id)) {
                    $edges[] = new CrossRefEdge('ABOUT', $label, (string) $row->related_entity_id, 'g2g');
                } else {
                    $edgeOmissions[] = 'about_target_not_found';
                }
            }

            // department_id is a SEPARATE column from related_entity_id even
            // when related_entity_type is already 'Department' with the same
            // value (confirmed: both set on every one of the 5 live rows) —
            // kept as its own edge rather than deduplicated against ABOUT, so
            // a signal whose related_entity_type is 'Person' still links to
            // its department too.
            if ($row->department_id !== null) {
                if ($this->g2gNodeExists('Department', $tenantId, (string) $row->department_id)) {
                    $edges[] = new CrossRefEdge('IN_DEPARTMENT', 'Department', (string) $row->department_id, 'g2g');
                } else {
                    $edgeOmissions[] = 'department_target_not_found';
                }
            }

            $records[] = new CrossRefRecord('EbSignal', (string) $row->id, $tenantId, $props, $edges);
        }

        return new CrossRefBatch($records, $result['nextCursor'], $result['hasMore'], count($result['items']), $skipped, $edgeOmissions);
    }

    /**
     * Real, confirmed columns: `id`, `tenant_id` (own column — confirmed
     * present, no join-via-signal fallback needed), `signal_id`,
     * `evidence_type`, `content` (JSON; kept as a bounded preview, not
     * projected verbatim — see class docblock on sensitive/unreviewed
     * foreign text), `provenance` (JSON), `confidence`, `hash`,
     * `ledger_sequence`.
     */
    private function pullEvidence(?string $afterCursor, int $limit): CrossRefBatch
    {
        $select = ['id', 'tenant_id', 'signal_id', 'evidence_type', 'provenance', 'confidence', 'hash', 'ledger_sequence'];
        $result = $this->paginate('hpbrain_evidence', 'id', $afterCursor, $limit, $select, ['content']);

        $knownSignals = $this->existingSignalIds(array_filter(array_column($result['items'], 'signal_id')));

        $records = [];
        $skipped = [];
        $edgeOmissions = [];

        foreach ($result['items'] as $row) {
            [$tenantId, $skipReason] = $this->resolveTenant($row->tenant_id, allowGlobal: false);

            if ($skipReason !== null) {
                $skipped[] = $skipReason;

                continue;
            }

            $props = [
                'evidenceId' => (string) $row->id,
                'evidenceType' => $row->evidence_type ?? null,
                'provenance' => $row->provenance ?? null,
                'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                'hash' => $row->hash ?? null,
                'ledgerSequence' => isset($row->ledger_sequence) ? (int) $row->ledger_sequence : null,
            ];

            if (isset($row->content)) {
                $props['contentPreview'] = mb_substr((string) $row->content, 0, 280);
            }

            // Only point at a signal that actually exists (or will be
            // synced) — most hpbrain_evidence rows reference a signal_id
            // with NO row in hpbrain_signals at all (see class docblock);
            // pointing at it anyway would fabricate an empty stub EbSignal.
            // The row still syncs as its own real node either way — this is
            // an edge omission, NOT a row skip.
            $edges = ($row->signal_id !== null && isset($knownSignals[$row->signal_id]))
                ? [new CrossRefEdge('EVIDENCE_FOR', 'EbSignal', (string) $row->signal_id, 'enterprise_brain')]
                : [];

            if ($row->signal_id !== null && $edges === []) {
                $edgeOmissions[] = 'dangling_signal_id';
            }

            $records[] = new CrossRefRecord('EbEvidence', (string) $row->id, $tenantId, $props, $edges);
        }

        return new CrossRefBatch($records, $result['nextCursor'], $result['hasMore'], count($result['items']), $skipped, $edgeOmissions);
    }

    /**
     * Real, confirmed columns: `id`, `tenant_id` (own column), `case_id`,
     * `signal_id`, `mental_model_id`, `step_order`, `description`,
     * `confidence_score`. An earlier version of this method guessed at
     * `step_type`/`conclusion`/`confidence` (none of which exist); the
     * correct names come from a live `information_schema.columns` read.
     */
    private function pullReasoningSteps(?string $afterCursor, int $limit): CrossRefBatch
    {
        $select = ['id', 'tenant_id', 'case_id', 'signal_id', 'mental_model_id', 'step_order', 'description', 'confidence_score'];
        $result = $this->paginate('hpbrain_reasoning_steps', 'id', $afterCursor, $limit, $select, []);

        $knownSignals = $this->existingSignalIds(array_filter(array_column($result['items'], 'signal_id')));

        $records = [];
        $skipped = [];
        $edgeOmissions = [];

        foreach ($result['items'] as $row) {
            [$tenantId, $skipReason] = $this->resolveTenant($row->tenant_id, allowGlobal: false);

            if ($skipReason !== null) {
                $skipped[] = $skipReason;

                continue;
            }

            $props = [
                'reasoningStepId' => (string) $row->id,
                'caseId' => $row->case_id !== null ? (string) $row->case_id : null,
                'signalId' => $row->signal_id !== null ? (string) $row->signal_id : null,
                'mentalModelId' => $row->mental_model_id !== null ? (string) $row->mental_model_id : null,
                'stepOrder' => $row->step_order !== null ? (int) $row->step_order : null,
                'description' => $row->description ?? null,
                'confidenceScore' => $row->confidence_score !== null ? (float) $row->confidence_score : null,
            ];

            $edges = ($row->signal_id !== null && isset($knownSignals[$row->signal_id]))
                ? [new CrossRefEdge('REASONING_FOR', 'EbSignal', (string) $row->signal_id, 'enterprise_brain')]
                : [];

            if ($row->signal_id !== null && $edges === []) {
                $edgeOmissions[] = 'dangling_signal_id';
            }

            $records[] = new CrossRefRecord('EbReasoningStep', (string) $row->id, $tenantId, $props, $edges);
        }

        return new CrossRefBatch($records, $result['nextCursor'], $result['hasMore'], count($result['items']), $skipped, $edgeOmissions);
    }

    /**
     * `tenant_id` here is a STRING, and live data confirms the `'*'`
     * wildcard convention exists in the column's design even though 0 of
     * the 1,083 live rows currently use it (843 have a real G2G tenant,
     * 240 belong to Enterprise Brain's own foreign/pilot tenants — see
     * class docblock). `'*'` is the only value treated as "global"
     * (`tenantId: null`, visible only to an unscoped read); a foreign
     * numeric tenant is skipped exactly like the other 3 touchpoints, not
     * silently promoted to global.
     */
    private function pullEntityMappings(?string $afterCursor, int $limit): CrossRefBatch
    {
        $select = ['id', 'universal_entity', 'universal_field', 'source_system', 'source_entity', 'source_field', 'tenant_id', 'mapping_type', 'is_active'];
        $result = $this->paginate('hpbrain_entity_mappings', 'id', $afterCursor, $limit, $select, []);

        $records = [];
        $skipped = [];

        foreach ($result['items'] as $row) {
            [$tenantId, $skipReason] = $this->resolveTenant($row->tenant_id, allowGlobal: true);

            if ($skipReason !== null) {
                $skipped[] = $skipReason;

                continue;
            }

            $props = [
                'entityMappingId' => (string) $row->id,
                'universalEntity' => $row->universal_entity ?? null,
                'universalField' => $row->universal_field ?? null,
                'sourceSystem' => $row->source_system ?? null,
                'sourceEntity' => $row->source_entity ?? null,
                'sourceField' => $row->source_field ?? null,
                'tenantScope' => (string) $row->tenant_id,
            ];
            $this->copyOptional($row, $props, ['mapping_type' => 'mappingType', 'is_active' => 'isActive']);

            $records[] = new CrossRefRecord('EbEntityMapping', (string) $row->id, $tenantId, $props);
        }

        return new CrossRefBatch($records, $result['nextCursor'], $result['hasMore'], count($result['items']), $skipped);
    }

    /**
     * Validates one `hpbrain_*` `tenant_id` against a live snapshot of real
     * `school_setup.id`s (cached per instance — this class is
     * request/command-scoped, not long-lived).
     *
     * @return array{0: ?int, 1: ?string} [resolved tenantId or null, skip reason or null — exactly one side is null]
     */
    private function resolveTenant(?string $rawTenantId, bool $allowGlobal): array
    {
        if ($rawTenantId === null) {
            return [null, 'missing_tenant_id'];
        }

        if ($allowGlobal && $rawTenantId === '*') {
            return [null, null];
        }

        if (! ctype_digit($rawTenantId)) {
            Log::warning('EnterpriseBrainGraphAdapter: unrecognized tenant_id format, skipping row.', ['tenant_id' => $rawTenantId]);

            return [null, 'invalid_tenant_format'];
        }

        $tenantId = (int) $rawTenantId;

        if (! isset($this->validTenantIds()[$tenantId])) {
            // Not a warning-level log: this is the EXPECTED shape of most
            // hpbrain_evidence/hpbrain_entity_mappings rows (Enterprise
            // Brain's own standalone pilot tenants), not a surprise.
            return [null, 'foreign_tenant'];
        }

        return [$tenantId, null];
    }

    /** @return array<int, true> */
    private function validTenantIds(): array
    {
        if ($this->validTenantIds !== null) {
            return $this->validTenantIds;
        }

        if (! $this->schema->hasTable('school_setup')) {
            return $this->validTenantIds = [];
        }

        $ids = DB::table('school_setup')->pluck('id')->all();

        return $this->validTenantIds = array_fill_keys(array_map('intval', $ids), true);
    }

    /** @param list<string> $signalIds @return array<string, true> the subset that actually exist in hpbrain_signals */
    private function existingSignalIds(array $signalIds): array
    {
        $signalIds = array_values(array_unique($signalIds));

        if ($signalIds === [] || ! $this->schema->hasTable('hpbrain_signals')) {
            return [];
        }

        return array_fill_keys(
            DB::table('hpbrain_signals')->whereIn('id', $signalIds)->pluck('id')->all(),
            true
        );
    }

    /**
     * Whether a G2G node this record would point at (via ABOUT/IN_DEPARTMENT)
     * actually exists, scoped to the SAME tenant the signal resolved to —
     * prevents fabricating a stub Person/Department node for a dangling or
     * cross-tenant reference. Only Person/Department are ever queried here
     * (the only two `related_entity_type` values seen live, and the only
     * target of `department_id`), so a tiny direct query per call is fine —
     * this is not a hot path (≤500 rows per sync batch).
     */
    private function g2gNodeExists(string $label, ?int $tenantId, string $pk): bool
    {
        if ($tenantId === null || ! ctype_digit($pk)) {
            return false;
        }

        return match ($label) {
            'Person' => $this->schema->hasTable('tbluser')
                && DB::table('tbluser')->where('id', (int) $pk)->where('sub_institute_id', $tenantId)->exists(),
            'Department' => $this->schema->hasTable('hrms_departments')
                && DB::table('hrms_departments')->where('id', (int) $pk)->where('sub_institute_id', $tenantId)->exists(),
            default => false,
        };
    }

    /**
     * Cursor-paginates `$table` by `$pkColumn`, ordered by `created_date`
     * (the real timestamp column every one of these 4 tables has — see
     * class docblock) when present, plus `$pkColumn` as a tiebreaker, and
     * returns plain `stdClass` rows for `$select` plus any of
     * `$optionalColumns` that actually exist.
     *
     * @return array{items: list<object>, nextCursor: ?string, hasMore: bool}
     */
    private function paginate(string $table, string $pkColumn, ?string $afterCursor, int $limit, array $select, array $optionalColumns): array
    {
        if (! $this->schema->hasTable($table) || ! $this->schema->hasColumn($table, $pkColumn)) {
            return ['items' => [], 'nextCursor' => null, 'hasMore' => false];
        }

        foreach ($optionalColumns as $maybe) {
            if ($this->schema->hasColumn($table, $maybe)) {
                $select[] = $maybe;
            }
        }

        $select = array_values(array_unique($select));
        $hasCreatedDate = $this->schema->hasColumn($table, 'created_date');

        if ($hasCreatedDate && ! in_array('created_date', $select, true)) {
            $select[] = 'created_date';
        }

        $query = DB::table($table);

        if ($hasCreatedDate) {
            $query->orderBy('created_date')->orderBy($pkColumn);

            if ($afterCursor !== null) {
                [$cursorCreatedDate, $cursorPk] = array_pad(explode('|', $afterCursor, 2), 2, null);

                if ($cursorCreatedDate !== null && $cursorPk !== null) {
                    $query->where(function ($q) use ($cursorCreatedDate, $cursorPk, $pkColumn) {
                        $q->where('created_date', '>', $cursorCreatedDate)
                            ->orWhere(function ($q2) use ($cursorCreatedDate, $cursorPk, $pkColumn) {
                                $q2->where('created_date', '=', $cursorCreatedDate)->where($pkColumn, '>', $cursorPk);
                            });
                    });
                }
            }
        } else {
            Log::warning("EnterpriseBrainGraphAdapter: '{$table}' has no created_date column — falling back to {$pkColumn}-only cursor pagination, which can miss a row inserted with a {$pkColumn} that sorts before an already-passed cursor.");

            $query->orderBy($pkColumn);

            if ($afterCursor !== null) {
                $query->where($pkColumn, '>', $afterCursor);
            }
        }

        $items = $query->limit($limit + 1)->get($select)->all();
        $hasMore = count($items) > $limit;
        $items = array_slice($items, 0, $limit);

        $nextCursor = null;

        if ($items !== []) {
            $last = $items[count($items) - 1];
            $nextCursor = $hasCreatedDate ? ($last->created_date . '|' . $last->{$pkColumn}) : (string) $last->{$pkColumn};
        }

        return ['items' => $items, 'nextCursor' => $nextCursor, 'hasMore' => $hasMore];
    }

    /** @param array<string, string> $map source column => destination property key, copied only when the column actually exists on $row */
    private function copyOptional(object $row, array &$props, array $map): void
    {
        foreach ($map as $column => $property) {
            if (property_exists($row, $column)) {
                $props[$property] = $row->{$column};
            }
        }
    }
}
