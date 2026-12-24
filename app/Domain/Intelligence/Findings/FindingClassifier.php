<?php

namespace App\Domain\Intelligence\Findings;

/**
 * G2G's own copy of the classification rules — identical in substance to
 * K-12's: confidence never participates. See that product's
 * FindingClassifier for the full rationale of each rule; kept word-for-word
 * equivalent here deliberately, so the SAME claim (e.g. "this structural
 * inference was confirmed by an attributable human") is never classified
 * differently depending on which product computed it.
 */
final class FindingClassifier
{
    /** @return array{classification: string, basis: array{rule: string, explanation: string}, asserts_causation: bool} */
    public function classify(array $draft): array
    {
        $claimKind = $draft['claim_kind'] ?? FindingVocabulary::OBSERVATION;

        return match ($claimKind) {
            FindingVocabulary::FORECAST => [
                'classification' => FindingVocabulary::PREDICTION,
                'basis' => [
                    'rule' => 'forecast_never_fact',
                    'explanation' => 'This claim is about a future period, so it is reported as a prediction, never as a validated fact or a causal explanation.',
                ],
                'asserts_causation' => false,
            ],
            FindingVocabulary::EXPLANATORY_INFERENCE => [
                'classification' => FindingVocabulary::HYPOTHESIS,
                'basis' => [
                    'rule' => 'explanation_never_fact',
                    'explanation' => 'This claim explains WHY something happened, so it stays a hypothesis regardless of confidence or review state.',
                ],
                'asserts_causation' => false,
            ],
            FindingVocabulary::STRUCTURAL_INFERENCE => $this->classifyStructuralInference($draft),
            default => $this->classifyObservation($draft),
        };
    }

    private function classifyStructuralInference(array $draft): array
    {
        $review = $draft['review'] ?? [];
        $confirmed = ($review['status'] ?? null) === FindingVocabulary::REVIEW_CONFIRMED;
        $attributable = (bool) ($review['human_attributable'] ?? true);

        if ($confirmed && $attributable) {
            return [
                'classification' => FindingVocabulary::VALIDATED_FACT,
                'basis' => ['rule' => 'curator_approved', 'explanation' => 'A human reviewer confirmed this structural relationship, so it is reported as a validated fact.'],
                'asserts_causation' => false,
            ];
        }

        $reason = match (true) {
            ($review['status'] ?? null) === FindingVocabulary::REVIEW_REJECTED => 'rejected_by_curator',
            $confirmed && ! $attributable => 'reviewer_not_attributable',
            default => 'awaiting_curation',
        };

        return [
            'classification' => FindingVocabulary::HYPOTHESIS,
            'basis' => [
                'rule' => $reason,
                'explanation' => match ($reason) {
                    'rejected_by_curator' => 'A human reviewer rejected this structural relationship — kept visible as a hypothesis, not discarded.',
                    'reviewer_not_attributable' => 'This relationship was marked reviewed, but not by an identifiable human reviewer.',
                    default => 'This structural relationship has not yet been reviewed by a human.',
                },
            ],
            'asserts_causation' => false,
        ];
    }

    private function classifyObservation(array $draft): array
    {
        $evidence = $draft['evidence'] ?? [];
        $graphPaths = $draft['graph_paths'] ?? [];

        $hasGeneratedEvidence = false;
        $hasUnverifiedDeterministicEvidence = false;

        foreach ($evidence as $item) {
            if (! empty($item['is_generated'])) {
                $hasGeneratedEvidence = true;
            } elseif (empty($item['verified'])) {
                $hasUnverifiedDeterministicEvidence = true;
            }
        }

        $uncuratedHop = null;
        foreach ($graphPaths as $path) {
            foreach ((array) ($path['hops'] ?? []) as $hop) {
                $curation = $hop['curation'] ?? 'unknown';
                if (! in_array($curation, ['approved', 'sql'], true)) {
                    $uncuratedHop = $curation;
                    break 2;
                }
            }
        }

        if ($hasGeneratedEvidence) {
            return $this->demoted('observation_on_generated_evidence', 'This observation relies on at least one AI-generated evidence item.');
        }

        if ($hasUnverifiedDeterministicEvidence) {
            return $this->demoted('observation_on_unverified_evidence', 'This observation relies on evidence that has not yet been verified.');
        }

        if ($uncuratedHop !== null) {
            return $this->demoted('observation_over_uncurated_edges', "This observation walks a graph edge whose provenance is \"{$uncuratedHop}\".");
        }

        return [
            'classification' => FindingVocabulary::VALIDATED_FACT,
            'basis' => ['rule' => 'deterministic_observation', 'explanation' => 'A direct, deterministic measurement over verified evidence and approved/structural relationships.'],
            'asserts_causation' => false,
        ];
    }

    private function demoted(string $rule, string $explanation): array
    {
        return [
            'classification' => FindingVocabulary::HYPOTHESIS,
            'basis' => ['rule' => $rule, 'explanation' => $explanation],
            'asserts_causation' => false,
        ];
    }
}
