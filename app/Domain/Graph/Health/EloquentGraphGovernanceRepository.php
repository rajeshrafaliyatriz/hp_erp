<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use Illuminate\Support\Facades\DB;

/**
 * Epic 6 — ported from `hpbrain_backend`'s
 * `App\Domain\Graph\Health\EloquentGraphGovernanceRepository`, with every
 * `tenant_id` COLUMN reference renamed to `sub_institute_id` — G2G's real
 * tenant column (confirmed via `RequirePlatformRight::handle()`:
 * `$tenant = (int)($user->sub_institute_id ?? 0)`), not EB's `tenant_id`.
 *
 * This is exactly the adaptation this repo's own
 * `app/Domain/Graph/Enrichment/QuarantineRepository.php` FAILED to make —
 * that class writes to `hpbrain_kg_enrichment_quarantine` using EB's
 * `tenant_id` column name verbatim, a copy-pasted-without-adaptation
 * artifact. The PHP-side array key stays `tenant_id` throughout
 * `GraphChangeGovernanceService` (it is generic, product-agnostic naming for
 * an in-memory array, not a SQL identifier) — only the three `DB::table()`
 * calls below map that key to the real `sub_institute_id` column.
 *
 * Database-backed governance repository using Laravel's query builder.
 */
final class EloquentGraphGovernanceRepository implements GraphGovernanceRepositoryInterface
{
    public function saveProposal(array $proposal): void
    {
        $payload = [
            'proposal_id' => $proposal['proposal_id'],
            'sub_institute_id' => $proposal['tenant_id'] ?? 'default',
            'product' => $proposal['product'] ?? 'default',
            'status' => $proposal['status'],
            'category' => $proposal['category'],
            'action' => $proposal['action'],
            'target_ids' => json_encode($proposal['target_ids'] ?? [], JSON_THROW_ON_ERROR),
            'proposed_patch' => json_encode($proposal['proposed_patch'] ?? [], JSON_THROW_ON_ERROR),
            'rationale' => $proposal['rationale'] ?? '',
            'proposed_by' => $proposal['proposed_by'],
            'proposed_at' => $proposal['proposed_at'],
            'reviewed_by' => $proposal['reviewed_by'] ?? null,
            'reviewed_at' => $proposal['reviewed_at'] ?? null,
            'review_comment' => $proposal['review_comment'] ?? null,
            'applied_by' => $proposal['applied_by'] ?? null,
            'applied_at' => $proposal['applied_at'] ?? null,
            'updated_at' => now(),
        ];

        $exists = DB::table('graph_health_proposals')
            ->where('proposal_id', $proposal['proposal_id'])
            ->exists();

        if ($exists) {
            DB::table('graph_health_proposals')
                ->where('proposal_id', $proposal['proposal_id'])
                ->update($payload);
        } else {
            $payload['created_at'] = now();
            DB::table('graph_health_proposals')->insert($payload);
        }
    }

    public function findProposal(string $proposalId): ?array
    {
        $row = DB::table('graph_health_proposals')
            ->where('proposal_id', $proposalId)
            ->first();

        return $row !== null ? $this->hydrateProposal((array) $row) : null;
    }

    public function listProposals(?string $status = null, ?string $tenantId = null): array
    {
        $query = DB::table('graph_health_proposals');
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($tenantId !== null) {
            $query->where('sub_institute_id', $tenantId);
        }

        return $query->orderByDesc('proposed_at')
            ->get()
            ->map(fn (object $row): array => $this->hydrateProposal((array) $row))
            ->all();
    }

    public function appendVersion(array $versionRecord): void
    {
        DB::table('graph_entity_versions')->insert([
            'sub_institute_id' => $versionRecord['tenant_id'] ?? 'default',
            'entity_key' => $versionRecord['entity_key'],
            'version' => $versionRecord['version'],
            'proposal_id' => $versionRecord['proposal_id'],
            'before_state' => json_encode($versionRecord['before'] ?? [], JSON_THROW_ON_ERROR),
            'after_state' => json_encode($versionRecord['after'] ?? [], JSON_THROW_ON_ERROR),
            'changed_by' => $versionRecord['changed_by'],
            'changed_at' => $versionRecord['changed_at'],
        ]);
    }

    public function getVersionHistory(string $entityKey, ?string $tenantId = null): array
    {
        $query = DB::table('graph_entity_versions')->where('entity_key', $entityKey);
        if ($tenantId !== null) {
            $query->where('sub_institute_id', $tenantId);
        }

        return $query->orderBy('version')
            ->get()
            ->map(static fn (object $row): array => [
                'version' => (int) $row->version,
                'tenant_id' => (string) $row->sub_institute_id,
                'entity_key' => (string) $row->entity_key,
                'proposal_id' => (string) $row->proposal_id,
                'before' => json_decode((string) $row->before_state, true) ?? [],
                'after' => json_decode((string) $row->after_state, true) ?? [],
                'changed_by' => (string) $row->changed_by,
                'changed_at' => (string) $row->changed_at,
            ])
            ->all();
    }

    public function appendAudit(array $auditRecord): void
    {
        DB::table('graph_health_audit_logs')->insert([
            'sub_institute_id' => $auditRecord['tenant_id'] ?? 'default',
            'event' => $auditRecord['event'],
            'proposal_id' => $auditRecord['proposal_id'],
            'actor' => $auditRecord['actor'],
            'metadata' => json_encode($auditRecord['metadata'] ?? [], JSON_THROW_ON_ERROR),
            'occurred_at' => $auditRecord['occurred_at'],
        ]);
    }

    public function getAuditTrail(?string $tenantId = null): array
    {
        $query = DB::table('graph_health_audit_logs');
        if ($tenantId !== null) {
            $query->where('sub_institute_id', $tenantId);
        }

        return $query->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => [
                'event' => (string) $row->event,
                'tenant_id' => (string) $row->sub_institute_id,
                'proposal_id' => (string) $row->proposal_id,
                'actor' => (string) $row->actor,
                'metadata' => json_decode((string) $row->metadata, true) ?? [],
                'occurred_at' => (string) $row->occurred_at,
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function hydrateProposal(array $row): array
    {
        $row['target_ids'] = json_decode((string) ($row['target_ids'] ?? '[]'), true) ?? [];
        $row['proposed_patch'] = json_decode((string) ($row['proposed_patch'] ?? '[]'), true) ?? [];
        $row['tenant_id'] = $row['sub_institute_id'] ?? 'default';

        return $row;
    }
}
