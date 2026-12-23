<?php

namespace App\Domain\KnowledgeGraph\Analytics;

use App\Services\Graph\GraphSchema;

/**
 * Self-Evolving KG phase 2 (G2G) — gates a CompetencyRelationshipDiscoveryEngine
 * candidate before CompetencyRelationshipCandidateWriter::upsert() ever
 * persists it. Nothing checked any of this before this class existed.
 *
 * No contradiction/cycle check here, unlike K-12's sibling validator — this
 * graph has no equivalent structural-risk shape (REQUIRES_COMPETENCY is not
 * a prerequisite chain the way PAL's `requires` edge is; there is nothing
 * analogous to "would this create a cycle" to check). Not invented here —
 * an honest scope difference, not an oversight.
 */
final class CompetencyRelationshipCandidateValidator
{
    /**
     * @param  array<string, mixed>  $candidate  CompetencyRelationshipDiscoveryEngine's candidate shape
     * @return array{
     *     passed: bool,
     *     blocking_reason: ?string,
     *     checks: array{
     *         schema: array{passed: bool, errors: array<int, string>},
     *         confidence: array{passed: bool, required: float, actual: float},
     *         evidence: array{passed: bool, signal_count: int},
     *     },
     *     warnings: array<int, string>,
     * }
     */
    public function validate(array $candidate): array
    {
        $schema = $this->checkSchema($candidate);
        $confidence = $schema['passed'] ? $this->checkConfidence($candidate) : ['passed' => false, 'required' => 0.0, 'actual' => 0.0];
        $evidence = $schema['passed'] ? $this->checkEvidence($candidate) : ['passed' => false, 'signal_count' => 0];

        $passed = $schema['passed'] && $confidence['passed'] && $evidence['passed'];

        $blocking = match (true) {
            ! $schema['passed'] => 'schema',
            ! $confidence['passed'] => 'confidence',
            ! $evidence['passed'] => 'evidence',
            default => null,
        };

        $warnings = [];
        if ($schema['passed'] && ! GraphSchema::knowsRelationship((string) $candidate['relationship_type'])) {
            // Not a blocker: a SUGGESTED_SUCCESSION_LINK is real, reviewable
            // information even though it cannot be projected to Neo4j until
            // GraphSchema declares that type — see
            // CompetencyRelationshipGovernanceService::project(), which
            // reports an honest `noop` for exactly this case rather than
            // crashing on an unknown-type Cypher interpolation.
            $warnings[] = 'not_projectable_unknown_relationship_type';
        }

        return [
            'passed' => $passed,
            'blocking_reason' => $blocking,
            'checks' => ['schema' => $schema, 'confidence' => $confidence, 'evidence' => $evidence],
            'warnings' => $warnings,
        ];
    }

    /** @param array<string, mixed> $c @return array{passed: bool, errors: array<int, string>} */
    private function checkSchema(array $c): array
    {
        $errors = [];

        foreach (['source_label', 'source_uid', 'target_label', 'target_uid', 'relationship_type', 'confidence', 'discovery_method', 'evidence'] as $key) {
            if (! array_key_exists($key, $c)) {
                $errors[] = "missing:{$key}";
            }
        }

        if ($errors === []) {
            if ($c['source_label'] === $c['target_label'] && $c['source_uid'] === $c['target_uid']) {
                $errors[] = 'self_loop';
            }
            if (! is_numeric($c['confidence']) || (float) $c['confidence'] < 0.0 || (float) $c['confidence'] > 1.0) {
                $errors[] = 'confidence_out_of_range';
            }
            if (! is_array($c['evidence'])) {
                $errors[] = 'evidence_not_array';
            }
        }

        return ['passed' => $errors === [], 'errors' => $errors];
    }

    /** @param array<string, mixed> $c @return array{passed: bool, required: float, actual: float} */
    private function checkConfidence(array $c): array
    {
        $required = (float) config('graph.discovery.min_confidence', 0.55);
        $actual = (float) $c['confidence'];

        return ['passed' => $actual >= $required, 'required' => $required, 'actual' => $actual];
    }

    /** @param array<string, mixed> $c @return array{passed: bool, signal_count: int} */
    private function checkEvidence(array $c): array
    {
        $count = count((array) $c['evidence']);

        return ['passed' => $count >= 1, 'signal_count' => $count];
    }
}
