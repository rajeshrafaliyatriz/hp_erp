<?php

namespace App\Domain\KnowledgeGraph\Analytics;

use Illuminate\Support\Facades\DB;

/**
 * Self-Evolving KG phase 2 (G2G) — the write half Epic 5's
 * CompetencyRelationshipDiscoveryEngine never had. That engine's own
 * docblock says plainly: "this class does not write to that table itself;
 * it is a pure reader." Confirmed before this class existed: zero INSERTs
 * into `g2g_competency_relationship_candidates` anywhere in the codebase.
 */
final class CompetencyRelationshipCandidateWriter
{
    private const UNREVIEWED_STATUSES = ['DISCOVERED', 'QUARANTINED', 'PENDING_APPROVAL'];

    /**
     * Persist a discovered candidate. The SAME (source, target) pair can
     * legitimately surface from two different bridges in one discovery run
     * (jobrole_task_bridge AND course_development_bridge can both propose
     * JobRole->Competency) — this is an upsert on
     * (tenant, source_uid, target_uid, relationship_type), not a plain
     * insert. While the row is still unreviewed, a repeat discovery
     * refreshes its evidence/confidence/discovery_method with the latest
     * run. Once APPROVED/REJECTED, a repeat discovery never reopens it —
     * the same "a reviewed decision stays reviewed" rule this session's
     * K-12 and EB work both already follow.
     *
     * @param  array{source_label:string, source_uid:string, target_label:string, target_uid:string, relationship_type:string, confidence:float, evidence:array<string,mixed>, discovery_method:string}  $candidate
     * @return array{id: int, created: bool, skipped_reason: ?string}
     */
    public function upsert(int $tenantId, array $candidate, string $status = 'PENDING_APPROVAL'): array
    {
        $match = [
            'sub_institute_id' => $tenantId,
            'source_uid' => $candidate['source_uid'],
            'target_uid' => $candidate['target_uid'],
            'relationship_type' => $candidate['relationship_type'],
        ];

        $existing = DB::table('g2g_competency_relationship_candidates')->where($match)->first();

        if ($existing !== null) {
            if (! in_array($existing->status, self::UNREVIEWED_STATUSES, true)) {
                return ['id' => (int) $existing->id, 'created' => false, 'skipped_reason' => 'already_reviewed'];
            }

            DB::table('g2g_competency_relationship_candidates')->where('id', $existing->id)->update([
                'source_label' => $candidate['source_label'],
                'target_label' => $candidate['target_label'],
                'confidence' => $candidate['confidence'],
                'evidence' => json_encode($candidate['evidence']),
                'discovery_method' => $candidate['discovery_method'],
                'updated_at' => now(),
            ]);

            $this->recordEvent((int) $existing->id, $tenantId, 'requeued', $existing->status, $existing->status, null, [
                'discovery_method' => $candidate['discovery_method'],
            ]);

            return ['id' => (int) $existing->id, 'created' => false, 'skipped_reason' => null];
        }

        $id = DB::table('g2g_competency_relationship_candidates')->insertGetId([
            'sub_institute_id' => $tenantId,
            'source_label' => $candidate['source_label'],
            'source_uid' => $candidate['source_uid'],
            'target_label' => $candidate['target_label'],
            'target_uid' => $candidate['target_uid'],
            'relationship_type' => $candidate['relationship_type'],
            'status' => $status,
            'confidence' => $candidate['confidence'],
            'evidence' => json_encode($candidate['evidence']),
            'discovery_method' => $candidate['discovery_method'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->recordEvent($id, $tenantId, 'discovered', null, $status, null, [
            'discovery_method' => $candidate['discovery_method'],
        ]);

        return ['id' => $id, 'created' => true, 'skipped_reason' => null];
    }

    /**
     * Compare-and-swap status transition + audit event in one call — same
     * shape as EB's `EloquentRelationshipRecommendationRepository::transitionStatus()`.
     */
    public function transitionStatus(int $tenantId, int $candidateId, string $expectedStatus, string $newStatus, int $actorId, string $reason = ''): bool
    {
        $affected = DB::table('g2g_competency_relationship_candidates')
            ->where('id', $candidateId)
            ->where('sub_institute_id', $tenantId)
            ->where('status', $expectedStatus)
            ->update([
                'status' => $newStatus,
                'reviewed_by' => $actorId,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

        if ($affected !== 1) {
            return false;
        }

        $this->recordEvent($candidateId, $tenantId, 'status_changed', $expectedStatus, $newStatus, $actorId, ['reason' => $reason]);

        return true;
    }

    /** @param  array<string, mixed>  $metadata */
    public function recordEvent(int $candidateId, int $tenantId, string $eventType, ?string $fromStatus, ?string $toStatus, ?int $actorId, array $metadata = []): void
    {
        DB::table('g2g_competency_relationship_candidate_events')->insert([
            'candidate_id' => $candidateId,
            'sub_institute_id' => $tenantId,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_id' => $actorId,
            'metadata' => json_encode($metadata),
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed>|null */
    public function findForTenant(int $tenantId, int $candidateId): ?array
    {
        $row = DB::table('g2g_competency_relationship_candidates')
            ->where('id', $candidateId)
            ->where('sub_institute_id', $tenantId)
            ->first();

        return $row === null ? null : (array) $row;
    }
}
