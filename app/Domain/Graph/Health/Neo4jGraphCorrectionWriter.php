<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use App\Services\Neo4jService;
use Throwable;

/**
 * Epic 6 — adapted from `hpbrain_backend`'s
 * `App\Domain\Graph\Health\Neo4jGraphCorrectionWriter`.
 *
 * EB's version takes an optional `ClientInterface`/`Neo4jClientFactory`
 * because EB talks to several products' separate Neo4j instances. G2G has
 * exactly one (`Neo4jService`, guarded against ever pointing at K-12's
 * instance by `Neo4jTargetGuard` — see that class), so the factory
 * indirection is dropped in favour of injecting `Neo4jService` directly,
 * same as every other Neo4j-touching class in this repo
 * (`GraphModuleBrowser`, `JobRoleGraphController`).
 *
 * Cypher also differs from the port: EB matches bare-labelled nodes by a
 * generic `id`/`tenantId` property (`MATCH (d {tenantId: $tenantId})`). G2G's
 * real convention is `:G2gNode:<Label>` plus `uid` as the MERGE key
 * (`GraphSchema::key()`) and `sub_institute_id` as the tenant property — so
 * the match clauses below use those instead. The LOGIC (which action maps to
 * which Cypher shape, the `writesEnabled()` gate, the dry-run/unavailable/
 * noop result shapes) is unchanged.
 *
 * STILL STRICTLY GATED by `config('graph.sync.writes_enabled', false)` —
 * false by default, since this repo has no `config/graph.php` declaring it
 * otherwise. Nothing in this class, and nothing in this epic's tests, ever
 * flips that on or calls a real Neo4j client: every test of this class uses
 * a fake/mocked client or exercises the `writesEnabled() === false` branch,
 * which returns before `$client->run()` is ever reached.
 *
 * Applies and rolls back approved graph health corrections in Neo4j.
 *
 * AFFECTED-COUNT (confirmed gap, fixed this pass): neither write confirmed
 * it actually matched a node before reporting success — a `merge`/
 * `revalidate` proposal for a `uid` that doesn't exist (wrong tenant,
 * already deleted, a stale id) silently reported `mode: 'neo4j'`/
 * `applied: true` with nothing actually changed. Both now `RETURN` what
 * they matched and report `noop_no_match` on zero — the same fix applied
 * to the `hpbrain_backend` original this class was adapted from.
 */
final class Neo4jGraphCorrectionWriter
{
    public function __construct(
        private readonly ?Neo4jService $neo4j = null,
    ) {}

    /**
     * Apply an approved correction proposal to Neo4j.
     *
     * @param  array<string, mixed>  $proposal
     * @return array{applied: bool, mode: string, reason?: string, before?: array<string, mixed>, after?: array<string, mixed>}
     */
    public function apply(array $proposal): array
    {
        if (! $this->writesEnabled()) {
            return ['applied' => false, 'mode' => 'dry_run', 'reason' => 'graph.sync.writes_enabled is false'];
        }

        if ($this->neo4j === null) {
            return ['applied' => false, 'mode' => 'unavailable', 'reason' => 'Neo4j client unavailable'];
        }

        $tenantId = $this->tenantIdOf($proposal);
        $action = (string) ($proposal['action'] ?? '');
        $patch = is_array($proposal['proposed_patch'] ?? null) ? $proposal['proposed_patch'] : [];

        try {
            if ($action === 'merge_duplicate_entities' && ! empty($patch['primary_id']) && ! empty($patch['merge_ids'])) {
                $result = $this->neo4j->run(
                    'MATCH (d:G2gNode {sub_institute_id: $tenantId}) WHERE d.uid IN $mergeIds '
                    . 'WITH d, d.uid AS nodeUid, d.merged_into AS priorMergedInto, d.archived AS priorArchived '
                    . 'SET d.merged_into = $primaryId, d.archived = true '
                    . 'RETURN nodeUid, priorMergedInto, priorArchived',
                    [
                        'tenantId' => $tenantId,
                        'primaryId' => (string) $patch['primary_id'],
                        'mergeIds' => array_values((array) $patch['merge_ids']),
                    ],
                );

                $before = [];
                foreach ($result as $row) {
                    $before[(string) $row->get('nodeUid')] = [
                        'merged_into' => $row->get('priorMergedInto'),
                        'archived' => $row->get('priorArchived'),
                    ];
                }

                if ($before === []) {
                    return ['applied' => false, 'mode' => 'noop_no_match', 'reason' => 'No matching node(s) found for this tenant.'];
                }

                return [
                    'applied' => true,
                    'mode' => 'neo4j',
                    'before' => $before,
                    'after' => ['merged_into' => (string) $patch['primary_id'], 'archived' => true],
                ];
            }

            if ($action === 'revalidate_or_refresh_knowledge' && ! empty($patch['target_id'])) {
                $verifiedAt = now()->toAtomString();
                $result = $this->neo4j->run(
                    'MATCH (n:G2gNode {sub_institute_id: $tenantId, uid: $targetId}) '
                    . 'WITH n, n.verified_at AS priorVerifiedAt '
                    . 'SET n.verified_at = $verifiedAt '
                    . 'RETURN priorVerifiedAt',
                    [
                        'tenantId' => $tenantId,
                        'targetId' => (string) $patch['target_id'],
                        'verifiedAt' => $verifiedAt,
                    ],
                );

                $matched = false;
                $priorVerifiedAt = null;
                foreach ($result as $row) {
                    $matched = true;
                    $priorVerifiedAt = $row->get('priorVerifiedAt');
                }

                if (! $matched) {
                    return ['applied' => false, 'mode' => 'noop_no_match', 'reason' => 'No matching node found for this tenant.'];
                }

                return [
                    'applied' => true,
                    'mode' => 'neo4j',
                    'before' => ['verified_at' => $priorVerifiedAt],
                    'after' => ['verified_at' => $verifiedAt],
                ];
            }
        } catch (Throwable $exception) {
            return ['applied' => false, 'mode' => 'error', 'reason' => 'neo4j_write_failed'];
        }

        return ['applied' => false, 'mode' => 'noop', 'reason' => 'No Neo4j write handler for action: ' . $action];
    }

    /**
     * Roll back a previously applied correction in Neo4j.
     *
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $before  The applied version's own captured
     *                                        "before" state, needed to restore a
     *                                        value (e.g. a revalidate correction's
     *                                        prior verified_at) rather than guessing one.
     * @return array{rolled_back: bool, mode: string, reason?: string}
     */
    public function rollback(array $proposal, array $before = []): array
    {
        if (! $this->writesEnabled()) {
            return ['rolled_back' => false, 'mode' => 'dry_run', 'reason' => 'graph.sync.writes_enabled is false'];
        }

        if ($this->neo4j === null) {
            return ['rolled_back' => false, 'mode' => 'unavailable', 'reason' => 'Neo4j client unavailable'];
        }

        $tenantId = $this->tenantIdOf($proposal);
        $action = (string) ($proposal['action'] ?? '');
        $patch = is_array($proposal['proposed_patch'] ?? null) ? $proposal['proposed_patch'] : [];

        try {
            if ($action === 'merge_duplicate_entities' && ! empty($patch['merge_ids'])) {
                $this->neo4j->run(
                    'MATCH (d:G2gNode {sub_institute_id: $tenantId}) WHERE d.uid IN $mergeIds '
                    . 'REMOVE d.merged_into, d.archived',
                    [
                        'tenantId' => $tenantId,
                        'mergeIds' => array_values((array) $patch['merge_ids']),
                    ],
                );

                return ['rolled_back' => true, 'mode' => 'neo4j'];
            }

            if ($action === 'revalidate_or_refresh_knowledge' && ! empty($patch['target_id'])) {
                $priorVerifiedAt = $before['verified_at'] ?? null;

                if ($priorVerifiedAt === null) {
                    $this->neo4j->run(
                        'MATCH (n:G2gNode {sub_institute_id: $tenantId, uid: $targetId}) REMOVE n.verified_at',
                        ['tenantId' => $tenantId, 'targetId' => (string) $patch['target_id']],
                    );
                } else {
                    $this->neo4j->run(
                        'MATCH (n:G2gNode {sub_institute_id: $tenantId, uid: $targetId}) SET n.verified_at = $priorVerifiedAt',
                        ['tenantId' => $tenantId, 'targetId' => (string) $patch['target_id'], 'priorVerifiedAt' => $priorVerifiedAt],
                    );
                }

                return ['rolled_back' => true, 'mode' => 'neo4j'];
            }
        } catch (Throwable $exception) {
            return ['rolled_back' => false, 'mode' => 'error', 'reason' => 'neo4j_write_failed'];
        }

        return ['rolled_back' => false, 'mode' => 'noop', 'reason' => 'No Neo4j rollback handler for action: ' . $action];
    }

    /** `tenant_id` is a string key on the proposal array end-to-end (see `GraphChangeGovernanceService`); G2G's real sub_institute_id is numeric, read back as a string here for the Cypher parameter. */
    private function tenantIdOf(array $proposal): string
    {
        return (string) ($proposal['tenant_id'] ?? 'default');
    }

    private function writesEnabled(): bool
    {
        return (bool) config('graph.sync.writes_enabled', false);
    }
}
