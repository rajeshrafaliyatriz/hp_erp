<?php

namespace Tests\Unit\Domain\Intelligence\Findings;

use App\Domain\Intelligence\Findings\FindingClassifier;
use App\Domain\Intelligence\Findings\FindingVocabulary;
use Tests\TestCase;

/**
 * Pure unit coverage, no database — identical rule table to K-12's own
 * FindingClassifierTest (next_lms_erp), proved independently here since no
 * code is shared between the two products.
 */
class FindingClassifierTest extends TestCase
{
    private FindingClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new FindingClassifier();
    }

    private function baseDraft(array $overrides = []): array
    {
        return array_merge([
            'claim_kind' => FindingVocabulary::OBSERVATION,
            'evidence' => [['is_generated' => false, 'verified' => true]],
            'graph_paths' => [],
            'review' => ['status' => FindingVocabulary::REVIEW_UNREVIEWED, 'human_attributable' => true],
        ], $overrides);
    }

    public function test_forecast_is_always_prediction_never_asserts_causation(): void
    {
        $result = $this->classifier->classify($this->baseDraft(['claim_kind' => FindingVocabulary::FORECAST]));

        $this->assertSame(FindingVocabulary::PREDICTION, $result['classification']);
        $this->assertFalse($result['asserts_causation']);
    }

    public function test_explanatory_inference_is_always_hypothesis(): void
    {
        $result = $this->classifier->classify($this->baseDraft(['claim_kind' => FindingVocabulary::EXPLANATORY_INFERENCE, 'confidence' => 0.99]));

        $this->assertSame(FindingVocabulary::HYPOTHESIS, $result['classification']);
    }

    public function test_deterministic_observation_over_clean_evidence_is_validated_fact(): void
    {
        $draft = $this->baseDraft(['graph_paths' => [['hops' => [['curation' => 'approved']]]]]);

        $result = $this->classifier->classify($draft);

        $this->assertSame(FindingVocabulary::VALIDATED_FACT, $result['classification']);
    }

    public function test_observation_over_a_draft_graph_edge_is_demoted_to_hypothesis(): void
    {
        $draft = $this->baseDraft(['graph_paths' => [['hops' => [['curation' => 'draft']]]]]);

        $result = $this->classifier->classify($draft);

        $this->assertSame(FindingVocabulary::HYPOTHESIS, $result['classification']);
        $this->assertSame('observation_over_uncurated_edges', $result['basis']['rule']);
    }

    public function test_structural_inference_confirmed_by_an_attributable_human_is_validated_fact(): void
    {
        $draft = $this->baseDraft([
            'claim_kind' => FindingVocabulary::STRUCTURAL_INFERENCE,
            'review' => ['status' => FindingVocabulary::REVIEW_CONFIRMED, 'human_attributable' => true],
        ]);

        $this->assertSame(FindingVocabulary::VALIDATED_FACT, $this->classifier->classify($draft)['classification']);
    }

    public function test_structural_inference_awaiting_review_is_hypothesis(): void
    {
        $draft = $this->baseDraft(['claim_kind' => FindingVocabulary::STRUCTURAL_INFERENCE]);

        $this->assertSame(FindingVocabulary::HYPOTHESIS, $this->classifier->classify($draft)['classification']);
    }

    public function test_high_confidence_alone_never_produces_validated_fact(): void
    {
        $draft = $this->baseDraft(['claim_kind' => FindingVocabulary::EXPLANATORY_INFERENCE, 'confidence' => 0.99]);

        $this->assertSame(FindingVocabulary::HYPOTHESIS, $this->classifier->classify($draft)['classification']);
    }
}
