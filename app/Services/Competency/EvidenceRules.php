<?php

namespace App\Services\Competency;

/**
 * THE ONE PLACE THAT DECIDES WHETHER AND HOW FAR A FACT MAY MOVE A LEVEL (Track EV-A, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md section 2.3 and the lead's
 * five decisions). PURE: it reads no table, writes nothing, throws nothing. The settings come in as an array (EvidenceSettings::for() or ::fixed()), the facts come in as an array, a
 * decision comes out - so every rule is a unit test with no database.
 *
 * THE FIXED RULES (they are what makes it safe; none is a setting)
 *   - An assessment or a task NEVER writes level 5. HARD_CAP is 4 (Advanced); level 5 stays a manager's or HR's rating (decision 2).
 *   - The level written is min(the source's own level, the cap). A source with NO level of its own (the course is mapped with no level, the task link has none) writes NO level; for an
 *     assessment the pending proposal for HR may still carry the score band, capped, so a person decides.
 *   - A fact that did not pass, is still awaiting marking, has no pass mark or whose competency is archived / unapproved moves nothing.
 *   - Never lowers a level and never replaces a manual rating - those two are RatingWriter's, not decided here (it owns the current rating); heldNote() turns its answer into a sentence.
 *
 * THE SETTINGS IT READS: evidence_mode (off | proposal | automatic), assessment_level_basis (course_level | score_capped), max_auto_level (1-4), task_moves_level, task_min_verified,
 * task_window_days. See EvidenceSettings. A course that has `auto_apply_rating` on is automatic for that course unless the organisation said `off`.
 *
 * A decision is: level (the automatic write, or null), proposal_level (what a pending proposal for HR carries, or null), mode (the mode that applied), rule_key (short, <= 40 characters)
 * and note (one sentence, <= 191 characters, stored on the evidence row so "why is my level 3" has an answer).
 */
final class EvidenceRules
{
    public const KEY_NOT_PASSED = 'not_passed';
    public const KEY_AWAITING_REVIEW = 'awaiting_review';
    public const KEY_NO_PASS_MARK = 'no_pass_mark';
    public const KEY_TOO_FEW_QUESTIONS = 'too_few_questions';
    public const KEY_NOT_USABLE = 'competency_not_usable';
    public const KEY_MODE_OFF = 'evidence_mode_off';
    public const KEY_COURSE_LEVEL = 'assessment_course_level';
    public const KEY_SCORE_CAPPED = 'assessment_score_capped';
    public const KEY_NO_COURSE_LEVEL = 'assessment_no_course_level';
    public const KEY_TASK_OFF = 'task_rule_off';
    public const KEY_TASK_FEW = 'task_not_enough_verified';
    public const KEY_TASK_NO_LEVEL = 'task_no_link_level';
    public const KEY_TASK_LEVEL = 'task_verified_level';

    /**
     * The fewest marked questions before an assessment may suggest a level at all (one question is a coin toss, as in QuizScoringService). The DEFAULT: an organisation's own number
     * comes in as `$fact['min_questions']` (see forAssessment).
     */
    public const MIN_QUESTIONS = CapabilityScale::DEFAULT_MIN_QUESTIONS;

    /**
     * Percent -> the 1-5 band the rest of the module uses. This class stays pure: the bands come in as an argument (an organisation's own, from CapabilityScale::for) and, with none,
     * are the module's default scale (90 / 75 / 60 / 40, CapabilityScale::DEFAULT_BANDS). The one function that turns a percent into a level is CapabilityScale::ratingFor, also pure.
     *
     * @param  array<int|string, int|float>|null  $bands  level (5 to 2) => the percent where it starts
     */
    public static function scoreBand(float $percent, ?array $bands = null): int
    {
        return CapabilityScale::ratingFor($percent, $bands ?? CapabilityScale::DEFAULT_BANDS);
    }

    /** min(level, the organisation's cap, 4). A missing, zero or negative level is no level. */
    public static function cap(?int $level, array $settings): ?int
    {
        if ($level === null || $level < 1) {
            return null;
        }

        $cap = max(1, min(EvidenceSettings::HARD_CAP, (int) ($settings[EvidenceSettings::MAX_AUTO_LEVEL] ?? EvidenceSettings::HARD_CAP)));

        return min($level, $cap);
    }

    /**
     * A passed assessment on a course, for ONE mapped competency.
     *
     * `min_questions` and `bands` are the organisation's scale (CapabilityScale::for); left out they are today's defaults (2 questions, 90 / 75 / 60 / 40), so a caller that does not
     * know about Master Setup behaves exactly as before.
     *
     * @param  array<string, mixed>  $settings  EvidenceSettings::for()
     * @param  array{passed:bool, awaiting_review?:int, pass_mark?:?int, percent?:?float, questions?:int, course_level?:?int, required_level?:?int, course_auto_apply?:bool, competency_usable?:bool, min_questions?:int, bands?:array<int, float>}  $fact
     * @return array{level:?int, proposal_level:?int, mode:string, rule_key:string, note:string}
     */
    public static function forAssessment(array $settings, array $fact): array
    {
        $mode = (string) ($settings[EvidenceSettings::MODE] ?? 'proposal');
        $minQuestions = isset($fact['min_questions']) ? max(1, (int) $fact['min_questions']) : self::MIN_QUESTIONS;
        $bands = is_array($fact['bands'] ?? null) ? $fact['bands'] : null;
        $none = fn (string $key, string $note, string $effective = 'off') => ['level' => null, 'proposal_level' => null, 'mode' => $effective, 'rule_key' => $key, 'note' => self::fit($note)];

        if (! ($fact['passed'] ?? false)) {
            return $none(self::KEY_NOT_PASSED, 'The attempt was not passed, so it records no level.');
        }
        if ((int) ($fact['awaiting_review'] ?? 0) > 0) {
            return $none(self::KEY_AWAITING_REVIEW, 'Some answers are still awaiting marking, so the result is not final and records no level.');
        }
        if (($fact['pass_mark'] ?? null) === null) {
            return $none(self::KEY_NO_PASS_MARK, 'The course has no pass mark, so the result records no level.');
        }
        if (! ($fact['competency_usable'] ?? true)) {
            return $none(self::KEY_NOT_USABLE, 'The competency is archived or not approved, so the result records no level.');
        }
        if ((int) ($fact['questions'] ?? $minQuestions) < $minQuestions || ($fact['percent'] ?? null) === null) {
            return $none(self::KEY_TOO_FEW_QUESTIONS, 'Fewer than ' . self::questionsMarked($minQuestions) . ' marked, which is too few to suggest a level.');
        }
        if ($mode === 'off') {
            return $none(self::KEY_MODE_OFF, 'Assessments are set to record evidence only, so no level is suggested or written.');
        }

        $effective = ($mode === 'automatic' || ! empty($fact['course_auto_apply'])) ? 'automatic' : 'proposal';
        $percent = (float) $fact['percent'];
        $courseLevel = isset($fact['course_level']) && (int) $fact['course_level'] > 0 ? (int) $fact['course_level'] : null;
        $band = self::scoreBand($percent, $bands);
        $requiredLevel = isset($fact['required_level']) && (int) $fact['required_level'] > 0
            ? (int) $fact['required_level']
            : null;
        $capLevel = $courseLevel ?? $requiredLevel;

        if ($capLevel === null) {
            // Without either a course target or the employee role's target the
            // evidence is valid but has no defensible ceiling. Keep it visible
            // for a person rather than inventing a level.
            $suggest = self::cap($band, $settings);

            return [
                'level' => null,
                'proposal_level' => $suggest,
                'mode' => $effective,
                'rule_key' => self::KEY_NO_COURSE_LEVEL,
                'note' => self::fit(sprintf('Passed with %s%%, but no course or role target level is defined; a level %d suggestion is left for review.', self::pct($percent), (int) $suggest)),
            ];
        }

        // The score band is the measured level. A course/role mapping is only a
        // ceiling; a 62% result on a level-4 course is level 3, not level 4.
        $basis = min($band, $capLevel);
        $level = self::cap($basis, $settings);
        $scoreCapped = $band < $capLevel;

        return [
            'level' => $effective === 'automatic' ? $level : null,
            'proposal_level' => $level,
            'mode' => $effective,
            'rule_key' => $scoreCapped ? self::KEY_SCORE_CAPPED : self::KEY_COURSE_LEVEL,
            'note' => self::fit(sprintf(
                'Passed with %s%%. The evidence band is level %d, the mapped target caps it at %d and the automatic cap is %d, so level %d %s.',
                self::pct($percent),
                $band,
                $capLevel,
                (int) self::cap(EvidenceSettings::HARD_CAP, $settings),
                $level,
                $effective === 'automatic' ? 'is written' : 'is suggested for HR to confirm'
            )),
        ];
    }

    /**
     * Verified tasks on a competency, for ONE person and competency. The caller counts: $fact['verified_count'] = verified, not withdrawn task rows inside the window; $fact['link_level'] =
     * the highest level among those tasks' links (null if none carries one).
     *
     * @param  array{verified_count:int, link_level?:?int, competency_usable?:bool}  $fact
     * @return array{level:?int, proposal_level:?int, mode:string, rule_key:string, note:string}
     */
    public static function forTask(array $settings, array $fact): array
    {
        $on = (bool) ($settings[EvidenceSettings::TASK_MOVES_LEVEL] ?? false);
        $min = (int) ($settings[EvidenceSettings::TASK_MIN_VERIFIED] ?? 3);
        $days = (int) ($settings[EvidenceSettings::TASK_WINDOW_DAYS] ?? 180);
        $count = (int) ($fact['verified_count'] ?? 0);
        $none = fn (string $key, string $note) => ['level' => null, 'proposal_level' => null, 'mode' => $on ? 'automatic' : 'off', 'rule_key' => $key, 'note' => self::fit($note)];

        if (! ($fact['competency_usable'] ?? true)) {
            return $none(self::KEY_NOT_USABLE, 'The competency is archived or not approved, so the task records no level.');
        }
        if (! $on) {
            return $none(self::KEY_TASK_OFF, 'Verified tasks are recorded as evidence; the rule that lets them move a level is off.');
        }
        if ($count < $min) {
            return $none(self::KEY_TASK_FEW, sprintf('%d of the %d verified tasks needed within %d days.', $count, $min, $days));
        }

        $level = self::cap(isset($fact['link_level']) ? (int) $fact['link_level'] : null, $settings);
        if ($level === null) {
            return $none(self::KEY_TASK_NO_LEVEL, 'The linked tasks carry no level, so they show strength but write no level.');
        }

        return [
            'level' => $level,
            'proposal_level' => null,
            'mode' => 'automatic',
            'rule_key' => self::KEY_TASK_LEVEL,
            'note' => self::fit(sprintf('%d verified tasks within %d days; level %d is written (never above %d).', $count, $days, $level, (int) self::cap(EvidenceSettings::HARD_CAP, $settings))),
        ];
    }

    /**
     * A sentence for what RatingWriter did with a decision, from its per-item outcomes (RatingWriter::WRITTEN etc.). Empty when it wrote everything it was asked to, so the rule's own
     * note stands alone.
     *
     * @param  array<int, string>  $outcomes  kasba_item_id => outcome
     */
    public static function heldNote(array $outcomes): string
    {
        $count = array_count_values(array_map('strval', $outcomes));
        $parts = [];

        if (($count['skipped_assessor_set'] ?? 0) > 0) {
            $parts[] = 'a rating a person set was kept';
        }
        if (($count['skipped_would_lower'] ?? 0) > 0) {
            $parts[] = 'an existing higher rating was kept (an assessment never lowers a level)';
        }
        if (($count['unchanged'] ?? 0) > 0 && ($count['written'] ?? 0) === 0) {
            $parts[] = 'the level was already there';
        }

        return $parts === [] ? '' : ucfirst(implode('; ', $parts)) . '.';
    }

    /** Keep a stored sentence inside the column (191). */
    public static function fit(string $text): string
    {
        return mb_strlen($text) > 191 ? mb_substr($text, 0, 188) . '...' : $text;
    }

    /** "two questions were" (today's minimum, worded exactly as before), "one question was", "ten questions were": the number is spelled out up to ten, the most an organisation can ask for. */
    private static function questionsMarked(int $n): string
    {
        $words = [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten'];

        return ($words[$n] ?? (string) $n) . ' ' . ($n === 1 ? 'question was' : 'questions were');
    }

    private static function pct(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 1, '.', ''), '0'), '.');
    }
}
