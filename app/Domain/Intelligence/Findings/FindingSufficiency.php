<?php

namespace App\Domain\Intelligence\Findings;

/**
 * G2G's own copy of the DECIDED/UNDETERMINED sufficiency gate — same
 * questions as K-12's, no root-cause-family taxonomy exists for G2G yet
 * either, so that question stays `not_applicable` here too.
 */
final class FindingSufficiency
{
    public const DECIDED = 'decided';

    public const UNDETERMINED = 'undetermined';

    public const NOT_APPLICABLE = 'not_applicable';

    /** @return array{status: string, unanswered: array<int, string>, questions: array<string, string>} */
    public function check(array $draft): array
    {
        $questions = [
            'what_changed' => $this->answered(($draft['statement'] ?? '') !== ''),
            'who_is_affected' => $this->answered(
                ($draft['entities'] ?? []) !== []
                || ($draft['source_ref']['id'] ?? null) !== null
            ),
            'when_did_it_start' => $this->answered(($draft['detected_at'] ?? null) !== null),
            'what_evidence_supports_it' => $this->answered(($draft['evidence'] ?? []) !== []),
            'what_would_falsify_it' => $this->falsifierQuestion($draft),
            'what_is_the_root_cause_family' => self::NOT_APPLICABLE,
        ];

        $unanswered = array_keys(array_filter(
            $questions,
            static fn (string $answer) => $answer === self::UNDETERMINED
        ));

        return [
            'status' => $unanswered === [] ? self::DECIDED : self::UNDETERMINED,
            'unanswered' => array_values($unanswered),
            'questions' => $questions,
        ];
    }

    private function falsifierQuestion(array $draft): string
    {
        $claimKind = $draft['claim_kind'] ?? null;

        if (! in_array($claimKind, [FindingVocabulary::EXPLANATORY_INFERENCE, FindingVocabulary::FORECAST], true)) {
            return self::NOT_APPLICABLE;
        }

        return $this->answered((($draft['falsifiable_by'] ?? '') ?: '') !== '');
    }

    private function answered(bool $hasAnswer): string
    {
        return $hasAnswer ? self::DECIDED : self::UNDETERMINED;
    }
}
