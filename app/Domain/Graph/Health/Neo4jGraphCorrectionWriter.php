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
     * @return array{applied: bool, mode: string, reason?: string}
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
                $this->neo4j->run(
                    'MATCH (d:G2gNode {sub_institute_id: $tenantId}) WHERE d.uid IN $mergeIds '
                    . 'SET d.merged_into = $primaryId, d.archived = true',
                    [
                        'tenantId' => $tenantId,
                        'primaryId' => (string) $patch['primary_id'],
                        'mergeIds' => array_values((array) $patch['merge_ids']),
                    ],
                );

                return ['applied' => true, 'mode' => 'neo4j'];
            }

            if ($action === 'revalidate_or_refresh_knowledge' && ! empty($patch['target_id'])) {
                $this->neo4j->run(
                    'MATCH (n:G2gNode {sub_institute_id: $tenantId, uid: $targetId}) SET n.verified_at = $verifiedAt',
                    [
                        'tenantId' => $tenantId,
                        'targetId' => (string) $patch['target_id'],
                        'verifiedAt' => now()->toAtomString(),
                    ],
                );

                return ['applied' => true, 'mode' => 'neo4j'];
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
     * @return array{rolled_back: bool, mode: string, reason?: string}
     */
    public function rollback(array $proposal): array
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
