<?php

namespace Tests\Unit\Domain\KnowledgeGraph\Analytics;

use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipCandidateValidator;
use Tests\TestCase;

/**
 * Self-Evolving KG phase 2 (G2G) — the gate nothing applied to a
 * CompetencyRelationshipDiscoveryEngine candidate before this class
 * existed. Pure unit, no DB, no Neo4j.
 */
class CompetencyRelationshipCandidateValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['graph.discovery.min_confidence' => 0.55]);
    }

    /** @return array<string, mixed> a schema/confidence/evidence-valid baseline */
    private function baseCandidate(array $overrides = []): array
    {
        return array_merge([
            'source_label' => 'JobRole',
            'source_uid' => 'g2g:JobRole:1:10',
            'target_label' => 'Competency',
            'target_uid' => 'g2g:Competency:1:20',
            'relationship_type' => 'REQUIRES_COMPETENCY',
            'confidence' => 0.7,
            'discovery_method' => 'jobrole_task_bridge',
            'evidence' => ['exercising_task_count' => 2],
        ], $overrides);
    }

    public function test_a_well_formed_high_confidence_known_type_candidate_passes_with_no_warnings(): void
    {
        $result = (new CompetencyRelationshipCandidateValidator())->validate($this->baseCandidate());

        $this->assertTrue($result['passed']);
        $this->assertNull($result['blocking_reason']);
        $this->assertSame([], $result['warnings']);
    }

    public function test_a_missing_key_fails_schema_and_blocks(): void
    {
        $candidate = $this->baseCandidate();
        unset($candidate['confidence']);

        $result = (new CompetencyRelationshipCandidateValidator())->validate($candidate);

        $this->assertFalse($result['passed']);
        $this->assertSame('schema', $result['blocking_reason']);
        $this->assertContains('missing:confidence', $result['checks']['schema']['errors']);
    }

    public function test_a_self_loop_fails_schema_and_blocks(): void
    {
        $candidate = $this->baseCandidate(['target_label' => 'JobRole', 'target_uid' => 'g2g:JobRole:1:10']);

        $result = (new CompetencyRelationshipCandidateValidator())->validate($candidate);

        $this->assertFalse($result['passed']);
        $this->assertContains('self_loop', $result['checks']['schema']['errors']);
    }

    public function test_confidence_below_the_configured_floor_blocks(): void
    {
        $candidate = $this->baseCandidate(['confidence' => 0.3]);

        $result = (new CompetencyRelationshipCandidateValidator())->validate($candidate);

        $this->assertFalse($result['passed']);
        $this->assertSame('confidence', $result['blocking_reason']);
        $this->assertSame(0.55, $result['checks']['confidence']['required']);
    }

    public function test_empty_evidence_is_insufficient_and_blocks(): void
    {
        $candidate = $this->baseCandidate(['evidence' => []]);

        $result = (new CompetencyRelationshipCandidateValidator())->validate($candidate);

        $this->assertFalse($result['passed']);
        $this->assertSame('evidence', $result['blocking_reason']);
    }

    public function test_a_schema_unknown_relationship_type_warns_but_still_passes(): void
    {
        // SUGGESTED_SUCCESSION_LINK is real discovery output
        // (discoverMissingSuccessionLinks) but is NOT in GraphSchema::RELATIONSHIPS —
        // real, reviewable information, just never projectable until the schema
        // declares it.
        $candidate = $this->baseCandidate([
            'source_label' => 'JobRole',
            'target_label' => 'JobRole',
            'target_uid' => 'g2g:JobRole:1:11',
            'relationship_type' => 'SUGGESTED_SUCCESSION_LINK',
            'discovery_method' => 'competency_overlap_no_pool',
            'evidence' => ['shared_competency_count' => 4],
        ]);

        $result = (new CompetencyRelationshipCandidateValidator())->validate($candidate);

        $this->assertTrue($result['passed'], 'an unknown relationship type is a warning, not a block');
        $this->assertContains('not_projectable_unknown_relationship_type', $result['warnings']);
    }
}
