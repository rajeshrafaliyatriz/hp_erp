<?php

namespace Tests\Unit;

use App\Services\Competency\EvidenceRules;
use App\Services\Competency\EvidenceSettings;
use PHPUnit\Framework\TestCase;

/**
 * Track EV-A step S2 (7 Dec 2026): the rule that decides whether and how far a fact may move a level - PURE, so every case is an array in and an array out.
 *
 * The audit's regression test 4 lives here as numbers: 100 percent on a level-3 course allows 3, never 5; the two live pending proposals (90 and 100 percent on level-3 courses, both
 * proposing 5 under the old score band) are the fixtures of that case.
 */
class EvidenceRulesTest extends TestCase
{
    private function settings(array $over = []): array
    {
        return EvidenceSettings::fixed($over)->for(1);
    }

    private function pass(array $over = []): array
    {
        return array_merge(['passed' => true, 'awaiting_review' => 0, 'pass_mark' => 60, 'percent' => 82.0, 'questions' => 5, 'course_level' => 3, 'course_auto_apply' => false, 'competency_usable' => true], $over);
    }

    public function test_the_defaults_are_automatic_and_tasks_are_eligible_by_default(): void
    {
        $s = $this->settings();
        $this->assertSame('automatic', $s['evidence_mode']);
        $this->assertSame('course_level', $s['assessment_level_basis']);
        $this->assertSame(4, $s['max_auto_level']);
        $this->assertTrue($s['task_moves_level']);

        $d = EvidenceRules::forAssessment($s, $this->pass());
        $this->assertSame(3, $d['level'], 'eligible evidence is applied automatically by default');
        $this->assertSame(3, $d['proposal_level']);
        $this->assertSame('automatic', $d['mode']);
    }

    public function test_one_hundred_percent_on_a_level_three_course_allows_three_never_five(): void
    {
        $auto = $this->settings(['evidence_mode' => 'automatic']);

        foreach ([90.0, 100.0] as $percent) {
            $d = EvidenceRules::forAssessment($auto, $this->pass(['percent' => $percent, 'course_level' => 3]));
            $this->assertSame(3, $d['level'], $percent . ' percent');
            $this->assertSame(EvidenceRules::KEY_COURSE_LEVEL, $d['rule_key']);
        }
    }

    public function test_the_cap_is_four_even_when_the_course_says_five_or_the_setting_says_five(): void
    {
        $auto = $this->settings(['evidence_mode' => 'automatic', 'max_auto_level' => 5]);
        $this->assertSame(4, $auto['max_auto_level'], 'a stored 5 is clamped to 4');

        $d = EvidenceRules::forAssessment($auto, $this->pass(['course_level' => 5, 'percent' => 100.0]));
        $this->assertSame(4, $d['level']);
        $this->assertSame(4, $d['proposal_level']);

        $lower = $this->settings(['evidence_mode' => 'automatic', 'max_auto_level' => 2]);
        $this->assertSame(2, EvidenceRules::forAssessment($lower, $this->pass(['course_level' => 4]))['level']);
    }

    public function test_a_course_with_no_level_writes_no_level_and_offers_hr_the_capped_score_band(): void
    {
        $auto = $this->settings(['evidence_mode' => 'automatic']);
        $d = EvidenceRules::forAssessment($auto, $this->pass(['course_level' => null, 'percent' => 95.0]));

        $this->assertNull($d['level']);
        $this->assertSame(4, $d['proposal_level'], 'the band says 5 and the cap says 4');
        $this->assertSame(EvidenceRules::KEY_NO_COURSE_LEVEL, $d['rule_key']);
    }

    public function test_the_score_capped_basis_never_exceeds_the_course_level(): void
    {
        $s = $this->settings(['evidence_mode' => 'automatic', 'assessment_level_basis' => 'score_capped']);
        $this->assertSame(3, EvidenceRules::forAssessment($s, $this->pass(['percent' => 95.0, 'course_level' => 3]))['level']);
        $this->assertSame(3, EvidenceRules::forAssessment($s, $this->pass(['percent' => 62.0, 'course_level' => 4]))['level'], '62 percent is the Intermediate band, below the course level');
    }

    public function test_a_course_set_to_auto_apply_is_automatic_for_that_course_unless_the_organisation_says_off(): void
    {
        $this->assertSame(3, EvidenceRules::forAssessment($this->settings(), $this->pass(['course_auto_apply' => true]))['level']);
        $this->assertNull(EvidenceRules::forAssessment($this->settings(['evidence_mode' => 'off']), $this->pass(['course_auto_apply' => true]))['level']);
    }

    public function test_off_records_no_level_and_no_proposal(): void
    {
        $d = EvidenceRules::forAssessment($this->settings(['evidence_mode' => 'off']), $this->pass());
        $this->assertNull($d['level']);
        $this->assertNull($d['proposal_level']);
        $this->assertSame(EvidenceRules::KEY_MODE_OFF, $d['rule_key']);
    }

    public function test_a_result_that_is_not_final_or_not_a_pass_or_has_no_pass_mark_moves_nothing(): void
    {
        $auto = $this->settings(['evidence_mode' => 'automatic']);

        $cases = [
            [['passed' => false], EvidenceRules::KEY_NOT_PASSED],
            [['awaiting_review' => 2], EvidenceRules::KEY_AWAITING_REVIEW],
            [['pass_mark' => null], EvidenceRules::KEY_NO_PASS_MARK],
            [['competency_usable' => false], EvidenceRules::KEY_NOT_USABLE],
            [['questions' => 1], EvidenceRules::KEY_TOO_FEW_QUESTIONS],
        ];
        foreach ($cases as [$over, $key]) {
            $d = EvidenceRules::forAssessment($auto, $this->pass($over));
            $this->assertNull($d['level'], $key);
            $this->assertNull($d['proposal_level'], $key);
            $this->assertSame($key, $d['rule_key']);
            $this->assertLessThanOrEqual(191, mb_strlen($d['note']));
        }
    }

    public function test_verified_tasks_move_a_level_only_when_the_rule_is_on_with_enough_of_them_and_a_link_level_capped_at_four(): void
    {
        $fact = ['verified_count' => 3, 'link_level' => 5];

        $off = EvidenceRules::forTask($this->settings(['task_moves_level' => false]), $fact);
        $this->assertNull($off['level']);
        $this->assertSame(EvidenceRules::KEY_TASK_OFF, $off['rule_key']);

        $on = $this->settings(['task_moves_level' => true]);
        $this->assertSame(EvidenceRules::KEY_TASK_FEW, EvidenceRules::forTask($on, ['verified_count' => 2, 'link_level' => 3])['rule_key']);
        $this->assertSame(EvidenceRules::KEY_TASK_NO_LEVEL, EvidenceRules::forTask($on, ['verified_count' => 3, 'link_level' => null])['rule_key']);
        $this->assertSame(3, EvidenceRules::forTask($on, ['verified_count' => 3, 'link_level' => 3])['level']);
        $this->assertSame(4, EvidenceRules::forTask($on, $fact)['level'], 'a link that says 5 writes 4');
        $this->assertNull(EvidenceRules::forTask($on, $fact + ['competency_usable' => false])['level']);
    }

    public function test_a_held_write_is_explained_in_a_sentence(): void
    {
        $this->assertSame('', EvidenceRules::heldNote([1 => 'written', 2 => 'written']));
        $this->assertStringContainsString('never lowers', EvidenceRules::heldNote([1 => 'skipped_would_lower']));
        $this->assertStringContainsString('a person set was kept', EvidenceRules::heldNote([1 => 'skipped_assessor_set', 2 => 'written']));
        $this->assertStringContainsString('already there', EvidenceRules::heldNote([1 => 'unchanged']));
    }

    public function test_settings_that_are_nonsense_fall_back_to_the_defaults(): void
    {
        $s = EvidenceSettings::fixed(['evidence_mode' => 'sometimes', 'assessment_level_basis' => 'vibes', 'task_min_verified' => 0, 'task_window_days' => 99999])->for(1);
        $this->assertSame('automatic', $s['evidence_mode']);
        $this->assertSame('course_level', $s['assessment_level_basis']);
        $this->assertSame(1, $s['task_min_verified']);
        $this->assertSame(3650, $s['task_window_days']);
    }
}
