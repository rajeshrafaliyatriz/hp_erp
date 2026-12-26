<?php

namespace App\Services\Competency;

use App\Services\Talent\RecruitmentAssessmentGenerator;

/**
 * THE RULES A QUESTION A PERSON WROTE MUST PASS, in one place (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3).
 *
 * They were the body of `AiAssessmentController::author` (a competency test written by hand); a hiring test written by hand (Recruitment > Candidate assessments > a test's paper) needs the very
 * same rules, so they were EXTRACTED here and both callers use them. Nothing is copied: a rule changed here changes for both.
 *
 * A PERSON WHO WROTE A QUESTION IS TOLD WHICH ONE IS WRONG. Unlike the AI generator (which drops a bad question and counts it), the first problem is returned with the question's number and nothing is
 * saved. The checks, in the order they are made, and the reason word each one answers with:
 *   - the question's text, answers and numbers are plain values, not lists or objects      malformed_question
 *   - multiple choice only (it is marked by the key; a written answer would need the AI)   format_not_supported
 *   - the caller's own rule, if it has one (the competency test: the item must belong to the role)   whatever it says
 *   - the question has text, at most 2000 characters                                       empty_question, question_too_long
 *   - 2 to 6 answer options, none empty, none the same as another (case and spaces ignored), none longer than the column the answer is compared in
 *                                                                                           option_count, duplicate_option, option_too_long
 *   - the correct answer is one of the options                                             correct_not_an_option
 *   - marks per question, when the caller asks for them to be checked                       bad_marks
 */
final class HandAuthoredQuestions
{
    /** Most options a hand-written multiple-choice question may offer. */
    public const MAX_OPTIONS = 6;

    /** Longest question text. */
    public const MAX_TEXT = 2000;

    /**
     * @param  list<mixed>  $questions  the questions as sent
     * @param  \Closure|null  $beforeText  the caller's own rule, run after the format check of each question: `fn (array $question, string $label, int $number): ?array{message: string, reason: string}`; a non-null answer refuses
     * @param  array{min: int, max: int}|null  $marks  check marks per question to lie between these (a hiring test); null = take whatever whole number was sent, 1 when none (the competency test, as it always did)
     * @return array{clean: list<array<string, mixed>>, per_item: array<int, int>, refusal: array{message: string, reason: string, question: ?int}|null}
     */
    public static function check(array $questions, ?\Closure $beforeText = null, ?array $marks = null): array
    {
        $clean = [];
        $perItem = [];

        foreach (array_values($questions) as $n => $q) {
            $number = $n + 1;
            $label = 'Question ' . $number;
            $q = is_array($q) ? $q : [];

            // A list or an object where text or a number belongs would raise "Array to string conversion" below; it is a refusal, not a crash.
            $rawOptions = $q['options'] ?? [];
            $plain = [$q['kasba_item_id'] ?? null, $q['question_text'] ?? null, $q['format'] ?? null, $q['correct_option'] ?? null, $q['max_score'] ?? null];
            if (! is_array($rawOptions) || array_filter(array_merge($plain, $rawOptions), fn ($v) => $v !== null && ! is_scalar($v)) !== []) {
                return self::refused($label . ' is not in the expected shape: its text, answers and numbers must be plain values.', 'malformed_question', $number);
            }

            $itemId = (int) ($q['kasba_item_id'] ?? 0);
            $text = trim((string) ($q['question_text'] ?? ''));
            $format = (string) ($q['format'] ?? 'mcq');

            if ($format !== 'mcq') {
                return self::refused($label . ': only multiple-choice questions can be written by hand, because they are marked automatically. Short answers and coding tasks need the AI marker.', 'format_not_supported', $number);
            }

            if ($beforeText !== null && ($own = $beforeText($q, $label, $number)) !== null) {
                return self::refused((string) $own['message'], (string) $own['reason'], $number);
            }

            if ($text === '') {
                return self::refused($label . ' has no question text.', 'empty_question', $number);
            }

            if (mb_strlen($text) > self::MAX_TEXT) {
                return self::refused($label . ' is longer than ' . self::MAX_TEXT . ' characters.', 'question_too_long', $number);
            }

            $options = array_values(array_filter(
                array_map(fn ($o) => trim((string) $o), is_array($q['options'] ?? null) ? $q['options'] : []),
                fn ($o) => $o !== ''
            ));

            if (count($options) < 2 || count($options) > self::MAX_OPTIONS) {
                return self::refused($label . ' needs between 2 and ' . self::MAX_OPTIONS . ' answer options.', 'option_count', $number);
            }

            if (count(array_unique(array_map(fn ($o) => mb_strtolower($o), $options))) !== count($options)) {
                return self::refused($label . ' has two answer options that are the same.', 'duplicate_option', $number);
            }

            // The learner's answer is stored as the option's full text and compared exactly with the correct one, in a column of this length.
            if (max(array_map('mb_strlen', $options)) > RecruitmentAssessmentGenerator::MAX_OPTION_CHARS) {
                return self::refused($label . ' has an answer option longer than ' . RecruitmentAssessmentGenerator::MAX_OPTION_CHARS . ' characters, which could not be marked reliably. Shorten it.', 'option_too_long', $number);
            }

            $correct = trim((string) ($q['correct_option'] ?? ''));

            if (! in_array($correct, $options, true)) {
                return self::refused($label . ': the correct answer must be one of its answer options.', 'correct_not_an_option', $number);
            }

            $score = (int) ($q['max_score'] ?? 1);

            if ($marks !== null) {
                $given = $q['max_score'] ?? 1;

                if (! is_numeric($given) || (float) $given !== (float) (int) $given || $score < $marks['min'] || $score > $marks['max']) {
                    return self::refused($label . ' must be worth a whole number of marks from ' . $marks['min'] . ' to ' . $marks['max'] . '.', 'bad_marks', $number);
                }
            }

            $perItem[$itemId] = ($perItem[$itemId] ?? 0) + 1;
            $clean[] = [
                'kasba_item_id'  => $itemId > 0 ? $itemId : null,
                'format'         => 'mcq',
                'question_text'  => $text,
                'options'        => $options,
                'correct_option' => $correct,
                'max_score'      => $score,
            ];
        }

        return ['clean' => $clean, 'per_item' => $perItem, 'refusal' => null];
    }

    /** @return array{clean: list<array<string, mixed>>, per_item: array<int, int>, refusal: array{message: string, reason: string, question: ?int}} */
    private static function refused(string $message, string $reason, ?int $question): array
    {
        return ['clean' => [], 'per_item' => [], 'refusal' => ['message' => $message, 'reason' => $reason, 'question' => $question]];
    }
}
