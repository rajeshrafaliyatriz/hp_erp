<?php

namespace App\Domain\KnowledgeGraph\Analytics;

use App\Services\Graph\CypherRunner;
use App\Services\Graph\GraphSchema;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Self-Evolving KG phase 2 (G2G) — the approval/rollback half. A
 * PENDING_APPROVAL candidate never reaches Neo4j on its own; only an
 * explicit approve() does, and only a previously-approved candidate can be
 * rolled back.
 *
 * WRITES GATE: `config('graph.sync.writes_enabled', false)` — the exact
 * same key `Neo4jGraphCorrectionWriter` (Epic 6) already reads, and the
 * exact same safe default: this repo has no `config/graph.php` declaring
 * it otherwise, so it is false unless a human sets it at runtime. Unlike
 * the sibling EB product (confirmed 2026-12-22: EB's own `graph.driver`/
 * `graph.sync.writes_enabled` are ALREADY live), this gate in G2G is OFF
 * by default — approve()/rollback() report `dry_run` until someone
 * deliberately turns it on.
 *
 * `CypherRunner` is injected nullable, same pattern
 * `Neo4jGraphCorrectionWriter` already uses for `Neo4jService` — resolution
 * failure degrades to `unavailable` rather than crashing the request.
 *
 * Labels/types are re-validated here via `GraphSchema`, never trusted from
 * the stored row, before being interpolated into Cypher — the same
 * "trust does not cross a class boundary" rule `G2gGraphProjector`'s own
 * class docblock states for the identical reason.
 */
final class CompetencyRelationshipGovernanceService
{
    private const CANDIDATE_TABLE = 'g2g_competency_relationship_candidates';

    public function __construct(
        private readonly CompetencyRelationshipCandidateWriter $writer,
        private readonly ?CypherRunner $cypher = null,
    ) {
    }

    /**
     * @return array{status: string, projection: array<string, mixed>}
     */
    public function approve(int $tenantId, int $id, int $actorId, string $reason = ''): array
    {
        $row = $this->requireRow($tenantId, $id);

        if ($row['status'] !== 'PENDING_APPROVAL') {
            throw new InvalidArgumentException(sprintf('Candidate %d is not pending approval (status: %s).', $id, $row['status']));
        }

        $transitioned = $this->writer->transitionStatus($tenantId, $id, 'PENDING_APPROVAL', 'APPROVED', $actorId, $reason);
        if (! $transitioned) {
            throw new RuntimeException("Candidate {$id} could not be approved — its status changed concurrently.");
        }

        $projection = $this->project($tenantId, $id, $row, $actorId);

        return ['status' => 'approved', 'projection' => $projection];
    }

    /** @return array{status: string} */
    public function reject(int $tenantId, int $id, int $actorId, string $reason = ''): array
    {
        $row = $this->requireRow($tenantId, $id);

        if ($row['status'] !== 'PENDING_APPROVAL') {
            throw new InvalidArgumentException(sprintf('Candidate %d is not pending approval (status: %s).', $id, $row['status']));
        }

        $transitioned = $this->writer->transitionStatus($tenantId, $id, 'PENDING_APPROVAL', 'REJECTED', $actorId, $reason);
        if (! $transitioned) {
            throw new RuntimeException("Candidate {$id} could not be rejected — its status changed concurrently.");
        }

        return ['status' => 'rejected'];
    }

    /**
     * Revert a previously APPROVED candidate — refuses on anything else, so
     * an ordinary never-approved rejection is never mislabelled as a
     * rollback.
     *
     * @return array{status: string, retraction: array<string, mixed>}
     */
    public function rollback(int $tenantId, int $id, int $actorId, string $reason = ''): array
    {
        $row = $this->requireRow($tenantId, $id);

        if ($row['status'] !== 'APPROVED') {
            throw new InvalidArgumentException(sprintf(
                'Candidate %d is not currently approved (status: %s) — nothing to roll back.',
                $id,
                $row['status']
            ));
        }

        $transitioned = $this->writer->transitionStatus($tenantId, $id, 'APPROVED', 'REJECTED', $actorId, $reason);
        if (! $transitioned) {
            throw new RuntimeException("Candidate {$id} could not be rolled back — its status changed concurrently.");
        }

        $retraction = $this->retract($tenantId, $row);

        return ['status' => 'rolled_back', 'retraction' => $retraction];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{projected: bool, mode: string, reason?: string}
     */
    private function project(int $tenantId, int $id, array $row, int $actorId): array
    {
        if (! $this->writesEnabled()) {
            return ['projected' => false, 'mode' => 'dry_run', 'reason' => 'graph.sync.writes_enabled is false'];
        }
        if ($this->cypher === null) {
            return ['projected' => false, 'mode' => 'unavailable', 'reason' => 'Neo4j client unavailable'];
        }

        $sourceLabel = (string) $row['source_label'];
        $targetLabel = (string) $row['target_label'];
        $type = (string) $row['relationship_type'];

        if (! GraphSchema::knowsRelationship($type)) {
            return ['projected' => false, 'mode' => 'noop', 'reason' => "unknown relationship type in GraphSchema: {$type}"];
        }

        try {
            GraphSchema::assertLabel($sourceLabel);
            GraphSchema::assertLabel($targetLabel);

            $rows = $this->cypher->query(
                "MATCH (a:G2gNode:{$sourceLabel} {uid: \$sourceUid, sub_institute_id: \$tenantId}), "
                ."(b:G2gNode:{$targetLabel} {uid: \$targetUid, sub_institute_id: \$tenantId}) "
                ."MERGE (a)-[r:{$type} {source_table: \$sourceTable, source_pk: \$sourcePk}]->(b) "
                .'SET r.confidence = $confidence, r.candidate_id = $candidateId, r.discovery_method = $discoveryMethod, r.approved_by = $actorId '
                .'RETURN count(r) AS c',
                [
                    'sourceUid' => (string) $row['source_uid'],
                    'targetUid' => (string) $row['target_uid'],
                    'tenantId' => $tenantId,
                    'confidence' => (float) $row['confidence'],
                    'candidateId' => $id,
                    'discoveryMethod' => (string) $row['discovery_method'],
                    'sourceTable' => self::CANDIDATE_TABLE,
                    'sourcePk' => $id,
                    'actorId' => $actorId,
                ]
            );
        } catch (Throwable $e) {
            Log::warning('CompetencyRelationshipGovernanceService: Neo4j merge failed', ['id' => $id, 'message' => $e->getMessage()]);

            return ['projected' => false, 'mode' => 'error', 'reason' => $e->getMessage()];
        }

        $merged = (int) ($rows[0]['c'] ?? 0) > 0;

        return [
            'projected' => $merged,
            'mode' => $merged ? 'neo4j' : 'noop',
            'reason' => $merged ? null : 'one or both endpoints do not exist in Neo4j yet',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{retracted: bool, mode: string, reason?: string}
     */
    private function retract(int $tenantId, array $row): array
    {
        if (! $this->writesEnabled()) {
            return ['retracted' => false, 'mode' => 'dry_run', 'reason' => 'graph.sync.writes_enabled is false'];
        }
        if ($this->cypher === null) {
            return ['retracted' => false, 'mode' => 'unavailable', 'reason' => 'Neo4j client unavailable'];
        }

        $sourceLabel = (string) $row['source_label'];
        $targetLabel = (string) $row['target_label'];
        $type = (string) $row['relationship_type'];

        try {
            GraphSchema::assertLabel($sourceLabel);
            GraphSchema::assertLabel($targetLabel);
            GraphSchema::assertRelationship($type);

            $rows = $this->cypher->query(
                "MATCH (a:G2gNode:{$sourceLabel} {uid: \$sourceUid, sub_institute_id: \$tenantId})"
                ."-[r:{$type} {source_table: \$sourceTable, source_pk: \$sourcePk}]->"
                ."(b:G2gNode:{$targetLabel} {uid: \$targetUid, sub_institute_id: \$tenantId}) "
                .'DELETE r RETURN count(r) AS c',
                [
                    'sourceUid' => (string) $row['source_uid'],
                    'targetUid' => (string) $row['target_uid'],
                    'tenantId' => $tenantId,
                    'sourceTable' => self::CANDIDATE_TABLE,
                    'sourcePk' => (int) $row['id'],
                ]
            );
        } catch (Throwable $e) {
            Log::warning('CompetencyRelationshipGovernanceService: Neo4j retraction failed', ['id' => $row['id'] ?? null, 'message' => $e->getMessage()]);

            return ['retracted' => false, 'mode' => 'error', 'reason' => $e->getMessage()];
        }

        $deleted = (int) ($rows[0]['c'] ?? 0) > 0;

        return ['retracted' => $deleted, 'mode' => $deleted ? 'neo4j' : 'noop'];
    }

    private function writesEnabled(): bool
    {
        return (bool) config('graph.sync.writes_enabled', false);
    }

    /** @return array<string, mixed> */
    private function requireRow(int $tenantId, int $id): array
    {
        $row = $this->writer->findForTenant($tenantId, $id);

        if ($row === null) {
            throw new RuntimeException("Competency relationship candidate {$id} not found for this tenant.");
        }

        return $row;
    }
}
