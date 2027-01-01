<?php

namespace App\Domain\Intelligence\Findings;

/**
 * The Finding contract's vocabulary for G2G — mirrors K-12's own
 * App\Domain\Intelligence\Findings\FindingVocabulary (next_lms_erp)
 * capability-for-capability, but reuses THIS product's existing
 * App\Domain\Intelligence\Taxonomy for confidence kinds and states rather
 * than duplicating a second vocabulary for the same concept. No code is
 * shared between the two products (independent conventions, same as the
 * rest of the Universal Graph Intelligence API program) — only the
 * CLASSIFICATION RULES are kept identical by design.
 */
final class FindingVocabulary
{
    public const VALIDATED_FACT = 'VALIDATED_FACT';

    public const HYPOTHESIS = 'HYPOTHESIS';

    public const PREDICTION = 'PREDICTION';

    public const CLASSIFICATIONS = [self::VALIDATED_FACT, self::HYPOTHESIS, self::PREDICTION];

    public const OBSERVATION = 'observation';

    public const STRUCTURAL_INFERENCE = 'structural_inference';

    public const EXPLANATORY_INFERENCE = 'explanatory_inference';

    public const FORECAST = 'forecast';

    public const CLAIM_KINDS = [
        self::OBSERVATION,
        self::STRUCTURAL_INFERENCE,
        self::EXPLANATORY_INFERENCE,
        self::FORECAST,
    ];

    public const TYPE_RELATIONSHIP_CANDIDATE = 'relationship_candidate';

    public const TYPE_GRAPH_STRUCTURE_ISSUE = 'graph_structure_issue';

    public const TYPE_STRUCTURAL_BOTTLENECK = 'structural_bottleneck';

    public const TYPE_COMPETENCY_GAP = 'competency_gap';

    /** An InsightService/DetectorRegistry draft (HR/Commercial/Platform/Cross) -- not every one is a "risk" in the severity sense, so this is deliberately broader than that word. */
    public const TYPE_OPERATIONAL_SIGNAL = 'operational_signal';

    public const FINDING_TYPES = [
        self::TYPE_RELATIONSHIP_CANDIDATE,
        self::TYPE_GRAPH_STRUCTURE_ISSUE,
        self::TYPE_STRUCTURAL_BOTTLENECK,
        self::TYPE_COMPETENCY_GAP,
        self::TYPE_OPERATIONAL_SIGNAL,
    ];

    /** G2G's own Taxonomy::CONFIDENCES, reused verbatim: measured|rule_based|ai_estimate. */
    public const CONFIDENCE_MEASURED = \App\Domain\Intelligence\Taxonomy::CONFIDENCE_MEASURED;

    public const CONFIDENCE_RULE_BASED = \App\Domain\Intelligence\Taxonomy::CONFIDENCE_RULE_BASED;

    public const CONFIDENCE_AI_ESTIMATE = \App\Domain\Intelligence\Taxonomy::CONFIDENCE_AI_ESTIMATE;

    /** Two values this contract adds, since Taxonomy::CONFIDENCES has no concept of either. */
    public const CONFIDENCE_UNRECORDED = 'unrecorded';

    public const CONFIDENCE_NONE = 'none';

    public const CONFIDENCE_KINDS = [
        self::CONFIDENCE_MEASURED,
        self::CONFIDENCE_RULE_BASED,
        self::CONFIDENCE_AI_ESTIMATE,
        self::CONFIDENCE_UNRECORDED,
        self::CONFIDENCE_NONE,
    ];

    public const REVIEW_UNREVIEWED = 'unreviewed';

    public const REVIEW_PENDING = 'pending';

    public const REVIEW_CONFIRMED = 'confirmed';

    public const REVIEW_REJECTED = 'rejected';

    public const REVIEW_SUPERSEDED = 'superseded';

    public const REVIEW_NOT_REVIEWABLE = 'not_reviewable';

    public const REVIEW_STATUSES = [
        self::REVIEW_UNREVIEWED,
        self::REVIEW_PENDING,
        self::REVIEW_CONFIRMED,
        self::REVIEW_REJECTED,
        self::REVIEW_SUPERSEDED,
        self::REVIEW_NOT_REVIEWABLE,
    ];

    public const EVIDENCE_NONE = 'none';

    public const EVIDENCE_SUPPORTED = 'supported';

    public const EVIDENCE_MIXED = 'mixed';

    public const EVIDENCE_REFUTED = 'refuted';

    public static function confidenceIsNotCausationNotice(): string
    {
        return 'Confidence describes the strength of evidence for this claim under the stated '
            .'method; it is not evidence that one thing causes another.';
    }
}
