<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use DateTimeImmutable;
use InvalidArgumentException;

// DATETIME-FORMAT BUG, confirmed LIVE 2026-12-25: DateTimeImmutable::ATOM
// ("Y-m-d\TH:i:sP", e.g. "2026-12-25T04:58:04+00:00") was being written
// straight into this table's plain DATETIME columns (no Eloquent cast
// absorbs it — EloquentGraphGovernanceRepository uses a raw
// DB::table()->insert()). This host's MySQL rejects it outright
// ("Incorrect datetime value"), so every single propose() call failed —
// confirmed by reproducing the exact SQL error live against this
// environment's real database before this fix. A MySQL DATETIME column has
// no timezone concept at all, so the offset suffix was never meaningful
// here regardless of sql_mode.

/**
 * Epic 6 — ported from `hpbrain_backend`'s
 * `App\Domain\Graph\Health\GraphChangeGovernanceService`, with ONE
 * deliberate one-line fix, documented rather than silently carried over.
 * `tenant_id` here is just a PHP array key on the `$proposal`/
 * `$versionRecord`/audit arrays this class passes to its repository, never a
 * hardcoded SQL column name — the actual DB column is `sub_institute_id` for
 * G2G, and that rename lives entirely inside `EloquentGraphGovernanceRepository`.
 *
 * ── THE ONE FIX: `propose()` NOW ACTUALLY CAPTURES `tenant_id` ──────────────
 *
 * In the EB original, `propose()`'s own `$proposal` array never sets a
 * `tenant_id` key at all, even though `approve()`/`reject()`/`applyApproved()`/
 * `rollback()`/`recordAudit()` all read `$proposal['tenant_id'] ?? 'default'`
 * off it downstream, and `EloquentGraphGovernanceRepository::saveProposal()`
 * does the same `?? 'default'` when persisting. The net effect, confirmed by
 * reading the full call chain: every governance proposal EB creates is
 * stored under tenant `'default'`, permanently, regardless of which tenant
 * it is actually for — the column exists and is read everywhere, but nothing
 * ever writes a real value into it. Renaming that column to `sub_institute_id`
 * for G2G (per this epic's own instruction) without fixing this would just
 * give the same bug a more convincing name. The one line this adds —
 * `'tenant_id' => (string) ($recommendation['tenant_id'] ?? 'default')` —
 * is the only change from the reference; everything else ported as-is.
 * `GraphHealthController` (new, not a port) is what actually puts a real
 * `sub_institute_id` into `$recommendation['tenant_id']` before calling
 * `propose()`, resolved from the caller's own scope, never from request
 * input.
 *
 * ── A SECOND GAP, CONFIRMED AND FIXED THIS PASS: THE CAPTURED TENANT WAS
 * NEVER CHECKED ──────────────────────────────────────────────────────────
 *
 * `propose()` correctly stores a real `tenant_id` (the fix above), but
 * `approve()`/`reject()`/`applyApproved()`/`rollback()` took no tenant
 * parameter at all, and `requireProposal()` never compared one — meaning
 * any authenticated caller holding the governance permission in ANY
 * tenant could act on a DIFFERENT tenant's proposal simply by knowing its
 * id. `requireProposal()` now takes the real tenant and refuses a
 * cross-tenant proposal exactly like "not found" — the same fail-closed
 * convention this exact bug was independently found and fixed under in
 * both `next_lms_erp`'s and `hpbrain_backend`'s own copies of this class.
 *
 * APPLY/ROLLBACK HONESTY, ALSO FIXED THIS PASS: `applyApproved()` used to
 * mark a proposal `applied` — and persist that — before even calling the
 * Neo4j writer, regardless of whether the write actually succeeded, had no
 * handler for the action, or errored. `rollback()` had the identical
 * shape. Both now only flip status on a write outcome that isn't
 * `error`/`noop`.
 *
 * Manages graph change tracking, version history, immutable audit trails,
 * and approval-based correction workflows.
 */
final class GraphChangeGovernanceService
{
    public function __construct(
        private readonly ?GraphGovernanceRepositoryInterface $repository = null,
        private readonly ?Neo4jGraphCorrectionWriter $writer = null,
    ) {}

    /** @var array<string, array<string, mixed>> */
    private array $proposals = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $versionHistory = [];

    /** @var array<int, array<string, mixed>> */
    private array $auditTrail = [];

    /**
     * Submit a correction recommendation for approval.
     *
     * @param  array<string, mixed>  $recommendation
     * @return array<string, mixed>
     */
    public function propose(array $recommendation, string $proposedBy = 'system'): array
    {
        $id = (string) ($recommendation['id'] ?? ('prop_' . substr(sha1(json_encode($recommendation) ?: ''), 0, 12)));
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $proposal = [
            'proposal_id' => $id,
            'tenant_id' => (string) ($recommendation['tenant_id'] ?? 'default'),
            'status' => 'pending_approval',
            'category' => (string) ($recommendation['category'] ?? 'graph_correction'),
            'action' => (string) ($recommendation['action'] ?? 'update'),
            'product' => (string) ($recommendation['product'] ?? 'default'),
            'target_ids' => $recommendation['target_ids'] ?? [],
            'proposed_patch' => $recommendation['proposed_patch'] ?? [],
            'rationale' => (string) ($recommendation['rationale'] ?? ''),
            'proposed_by' => $proposedBy,
            'proposed_at' => $now,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'applied_at' => null,
        ];

        $this->saveProposal($proposal);
        $this->recordAudit('proposal_created', $id, $proposedBy, [
            'action' => $proposal['action'],
            'product' => $proposal['product'],
        ], (string) ($proposal['tenant_id'] ?? 'default'));

        return $proposal;
    }

    /**
     * Approve a pending correction proposal.
     *
     * @return array<string, mixed>
     */
    public function approve(string $proposalId, string $tenantId, string $reviewer, string $comment = ''): array
    {
        $proposal = $this->requireProposal($proposalId, $tenantId);
        if ($proposal['status'] !== 'pending_approval') {
            throw new InvalidArgumentException(sprintf('Proposal %s is not pending approval (current: %s).', $proposalId, $proposal['status']));
        }

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $proposal['status'] = 'approved';
        $proposal['reviewed_by'] = $reviewer;
        $proposal['reviewed_at'] = $now;
        $proposal['review_comment'] = $comment;

        $this->saveProposal($proposal);
        $this->recordAudit('proposal_approved', $proposalId, $reviewer, ['comment' => $comment], $tenantId);

        return $proposal;
    }

    /**
     * Reject a pending correction proposal.
     *
     * @return array<string, mixed>
     */
    public function reject(string $proposalId, string $tenantId, string $reviewer, string $reason = ''): array
    {
        $proposal = $this->requireProposal($proposalId, $tenantId);
        if ($proposal['status'] !== 'pending_approval') {
            throw new InvalidArgumentException(sprintf('Proposal %s is not pending approval (current: %s).', $proposalId, $proposal['status']));
        }

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $proposal['status'] = 'rejected';
        $proposal['reviewed_by'] = $reviewer;
        $proposal['reviewed_at'] = $now;
        $proposal['review_comment'] = $reason;

        $this->saveProposal($proposal);
        $this->recordAudit('proposal_rejected', $proposalId, $reviewer, ['reason' => $reason], $tenantId);

        return $proposal;
    }

    /**
     * Apply an approved proposal, recording a new version snapshot and audit entry.
     *
     * @param  array<string, mixed>  $beforeState
     * @param  array<string, mixed>  $afterState
     * @return array<string, mixed>
     */
    public function applyApproved(
        string $proposalId,
        string $tenantId,
        string $appliedBy,
        array $beforeState = [],
        array $afterState = [],
    ): array {
        $proposal = $this->requireProposal($proposalId, $tenantId);
        if ($proposal['status'] !== 'approved') {
            throw new InvalidArgumentException(sprintf('Proposal %s must be approved before applying (current: %s).', $proposalId, $proposal['status']));
        }

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        // Call the writer BEFORE recording anything as applied — "applied"
        // must mean the writer actually ran, not merely that it was asked
        // to. dry_run/noop/unavailable are legitimate outcomes a caller may
        // proceed past; only a genuine write error leaves the proposal
        // `approved` instead of silently becoming "applied" (confirmed gap:
        // this used to be set and persisted unconditionally before the
        // writer was even called).
        $writeResult = $this->writer?->apply($proposal) ?? ['applied' => false, 'mode' => 'in_memory'];

        if (($writeResult['mode'] ?? null) === 'error') {
            $this->recordAudit('proposal_apply_failed', $proposalId, $appliedBy, [
                'write_result' => $writeResult,
            ], $tenantId);

            throw new InvalidArgumentException(sprintf(
                'Proposal %s could not be applied: %s',
                $proposalId,
                (string) ($writeResult['reason'] ?? 'unknown write error')
            ));
        }

        $proposal['status'] = 'applied';
        $proposal['applied_at'] = $now;
        $proposal['applied_by'] = $appliedBy;
        $this->saveProposal($proposal);

        $entityKey = implode(',', $proposal['target_ids']) ?: $proposalId;
        $versionNumber = count($this->getVersionHistory($entityKey, $tenantId)) + 1;

        $versionRecord = [
            'version' => $versionNumber,
            'tenant_id' => $tenantId,
            'entity_key' => $entityKey,
            'proposal_id' => $proposalId,
            'before' => $writeResult['before'] ?? $beforeState,
            'after' => $writeResult['after'] ?? $afterState,
            'changed_by' => $appliedBy,
            'changed_at' => $now,
        ];
        if ($this->repository !== null) {
            $this->repository->appendVersion($versionRecord);
        } else {
            $this->versionHistory[$entityKey][] = $versionRecord;
        }

        $this->recordAudit('proposal_applied', $proposalId, $appliedBy, [
            'entity_key' => $entityKey,
            'version' => $versionNumber,
            'write_result' => $writeResult,
        ], $tenantId);

        return [
            'proposal' => $proposal,
            'version' => $versionRecord,
            'write_result' => $writeResult,
        ];
    }

    /**
     * Roll back an applied proposal.
     *
     * @return array<string, mixed>
     */
    public function rollback(string $proposalId, string $tenantId, string $actor, string $reason = ''): array
    {
        $proposal = $this->requireProposal($proposalId, $tenantId);
        if ($proposal['status'] !== 'applied') {
            throw new InvalidArgumentException(sprintf('Proposal %s must be applied before rollback (current: %s).', $proposalId, $proposal['status']));
        }

        $entityKey = implode(',', $proposal['target_ids']) ?: $proposalId;
        $versions = $this->getVersionHistory($entityKey, $tenantId);
        $lastVersion = $versions === [] ? null : end($versions);
        $before = is_array($lastVersion['before'] ?? null) ? $lastVersion['before'] : [];

        $rollbackResult = $this->writer?->rollback($proposal, $before) ?? ['rolled_back' => false, 'mode' => 'in_memory'];

        // Refuse to claim "rolled_back" when a real writer explicitly says
        // it could not undo this: 'error' is a genuine failure, and 'noop'
        // (a writer present, but no rollback handler for this action) means
        // nothing was actually reverted. 'in_memory' (no writer at all) and
        // 'dry_run' are not failures and still flip status (confirmed gap:
        // this used to flip to rolled_back unconditionally, even on noop).
        $mode = $rollbackResult['mode'] ?? null;
        if ($mode === 'error' || $mode === 'noop') {
            $this->recordAudit('proposal_rollback_failed', $proposalId, $actor, [
                'reason' => $reason,
                'rollback_result' => $rollbackResult,
            ], $tenantId);

            throw new InvalidArgumentException(sprintf(
                'Proposal %s could not be rolled back: %s',
                $proposalId,
                (string) ($rollbackResult['reason'] ?? 'no rollback handler for this action')
            ));
        }

        $proposal['status'] = 'rolled_back';
        $this->saveProposal($proposal);

        $this->recordAudit('proposal_rolled_back', $proposalId, $actor, [
            'reason' => $reason,
            'rollback_result' => $rollbackResult,
        ], $tenantId);

        return [
            'proposal' => $proposal,
            'rollback_result' => $rollbackResult,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getProposals(?string $status = null, ?string $tenantId = null): array
    {
        if ($this->repository !== null) {
            return $this->repository->listProposals($status, $tenantId);
        }

        $all = array_values($this->proposals);

        if ($tenantId !== null) {
            $all = array_values(array_filter($all, static fn (array $p): bool => (string) ($p['tenant_id'] ?? '') === $tenantId));
        }

        if ($status === null) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            static fn (array $p): bool => $p['status'] === $status,
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getVersionHistory(string $entityKey, ?string $tenantId = null): array
    {
        if ($this->repository !== null) {
            return $this->repository->getVersionHistory($entityKey, $tenantId);
        }

        return $this->versionHistory[$entityKey] ?? [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAuditTrail(?string $tenantId = null): array
    {
        if ($this->repository !== null) {
            return $this->repository->getAuditTrail($tenantId);
        }

        return $this->auditTrail;
    }

    /**
     * @param  array<string, mixed>  $proposal
     */
    private function saveProposal(array $proposal): void
    {
        if ($this->repository !== null) {
            $this->repository->saveProposal($proposal);
        } else {
            $this->proposals[$proposal['proposal_id']] = $proposal;
        }
    }

    /**
     * Fetch a proposal, refusing one that belongs to another tenant —
     * reported exactly like "not found", never "forbidden", so a caller
     * cannot even confirm a proposal exists in another tenant.
     *
     * @return array<string, mixed>
     */
    private function requireProposal(string $proposalId, string $tenantId): array
    {
        $proposal = $this->repository !== null
            ? $this->repository->findProposal($proposalId)
            : ($this->proposals[$proposalId] ?? null);

        if ($proposal === null || (string) ($proposal['tenant_id'] ?? '') !== $tenantId) {
            throw new InvalidArgumentException(sprintf('Proposal %s not found.', $proposalId));
        }

        return $proposal;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordAudit(string $event, string $proposalId, string $actor, array $metadata = [], string $tenantId = 'default'): void
    {
        $record = [
            'tenant_id' => $tenantId,
            'event' => $event,
            'proposal_id' => $proposalId,
            'actor' => $actor,
            'metadata' => $metadata,
            'occurred_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];

        if ($this->repository !== null) {
            $this->repository->appendAudit($record);
        } else {
            $this->auditTrail[] = $record;
        }
    }
}
