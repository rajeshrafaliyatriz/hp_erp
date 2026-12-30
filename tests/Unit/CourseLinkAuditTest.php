<?php

namespace Tests\Unit;

use App\Services\Competency\CourseLinkAudit as Audit;
use PHPUnit\Framework\TestCase;

/**
 * The decisions behind `competency:repair-course-links`, on plain arrays: no database, so every class and every proposal can be written down by hand.
 *
 * The world of each test is one organisation (6) whose live courses are 100 "Fire safety", 101 "Data privacy", 102 and 103 (both "Negotiation", the ambiguous title) and whose live
 * competencies are 200 "FS-01", 201 "DP-01", 202 and 203 (both coded "NEG-01" in the index, the ambiguous code).
 */
class CourseLinkAuditTest extends TestCase
{
    private const COURSES = ['fire safety' => [100], 'data privacy' => [101], 'negotiation' => [102, 103]];

    private const COMPETENCIES = ['fs-01' => [200], 'dp-01' => [201], 'neg-01' => [202, 203]];

    private function live(int $org = 6, string $title = 'Fire safety'): array
    {
        return ['org' => $org, 'deleted' => false, 'title' => $title];
    }

    private function course(?int $org, bool $deleted, ?string $title): array
    {
        return ['org' => $org, 'deleted' => $deleted, 'title' => $title];
    }

    private function competency(?int $org, bool $deleted, ?string $code): array
    {
        return ['org' => $org, 'deleted' => $deleted, 'code' => $code];
    }

    private function link(int $id, ?array $course, ?array $competency, int $courseId = 1, int $competencyId = 1, int $org = 6): array
    {
        return ['id' => $id, 'sub_institute_id' => $org, 'course_id' => $courseId, 'competency_id' => $competencyId, 'course' => $course, 'competency' => $competency];
    }

    /** A link with a healthy competency, so a test about the course side is about the course side only. */
    private function onCourse(int $id, ?array $course, int $courseId = 1, int $competencyId = 1): array
    {
        return $this->link($id, $course, $this->competency(6, false, 'FS-01'), $courseId, $competencyId);
    }

    private function one(array $link, array $taken = []): array
    {
        return Audit::plan([$link], self::COURSES, self::COMPETENCIES, $taken)[0];
    }

    // ------------------------------------------------------------------ the seven words

    public function test_a_clean_link_is_healthy(): void
    {
        $this->assertSame([Audit::HEALTHY], Audit::classify(6, ['org' => 6, 'deleted' => false], ['org' => 6, 'deleted' => false]));
    }

    public function test_each_course_problem_has_its_word_and_whose_it_is_beats_whether_it_was_deleted(): void
    {
        $ok = ['org' => 6, 'deleted' => false];

        $this->assertSame([Audit::COURSE_MISSING], Audit::classify(6, null, $ok));
        $this->assertSame([Audit::COURSE_DELETED], Audit::classify(6, ['org' => 6, 'deleted' => true], $ok));
        $this->assertSame([Audit::COURSE_OTHER_ORG], Audit::classify(6, ['org' => 7, 'deleted' => false], $ok));
        $this->assertSame([Audit::COURSE_OTHER_ORG], Audit::classify(6, ['org' => null, 'deleted' => false], $ok), 'a course that belongs to no organisation is not this organisation\'s');
        $this->assertSame([Audit::COURSE_OTHER_ORG], Audit::classify(6, ['org' => 7, 'deleted' => true], $ok), 'another organisation\'s and deleted: the organisation is the word');
    }

    public function test_each_competency_problem_has_its_word(): void
    {
        $ok = ['org' => 6, 'deleted' => false];

        $this->assertSame([Audit::COMPETENCY_MISSING], Audit::classify(6, $ok, null));
        $this->assertSame([Audit::COMPETENCY_DELETED], Audit::classify(6, $ok, ['org' => 6, 'deleted' => true]));
        $this->assertSame([Audit::COMPETENCY_OTHER_ORG], Audit::classify(6, $ok, ['org' => 3, 'deleted' => false]));
    }

    public function test_a_link_can_have_a_course_problem_and_a_competency_problem_and_the_course_is_named_first(): void
    {
        $this->assertSame([Audit::COURSE_MISSING, Audit::COMPETENCY_MISSING], Audit::classify(6, null, null));
        $this->assertSame([Audit::COURSE_DELETED, Audit::COMPETENCY_OTHER_ORG], Audit::classify(6, ['org' => 6, 'deleted' => true], ['org' => 3, 'deleted' => false]));
    }

    public function test_the_words_are_compared_without_caring_how_they_were_typed(): void
    {
        $this->assertSame('fire safety', Audit::normalise("  Fire \t SAFETY\u{00A0}"));
        $this->assertSame('', Audit::normalise(null));
        $this->assertSame('', Audit::normalise("  \t "));
        $this->assertSame('ĳ ü', Audit::normalise('Ĳ  Ü'), 'multi-byte letters are lower-cased too');
    }

    // ------------------------------------------------------------------ one proposal per broken link

    public function test_a_healthy_link_gets_no_proposal_and_is_never_changed(): void
    {
        $decision = $this->one($this->link(1, $this->live(), $this->competency(6, false, 'FS-01')));

        $this->assertSame([Audit::HEALTHY], $decision['classes']);
        $this->assertNull($decision['proposal']);
        $this->assertNull($decision['to_course_id']);
        $this->assertNull($decision['to_competency_id']);
        $this->assertSame('', $decision['problem']);
    }

    public function test_a_course_row_that_is_gone_has_no_title_so_the_link_is_retired(): void
    {
        $decision = $this->one($this->onCourse(59, null, 45, 397));

        $this->assertSame([Audit::COURSE_MISSING], $decision['classes']);
        $this->assertSame(Audit::RETIRE, $decision['proposal']);
        $this->assertSame('The course no longer exists.', $decision['problem']);
        $this->assertStringContainsString('there is no title to match', $decision['why']);
    }

    public function test_a_deleted_course_with_exactly_one_live_twin_is_relinked_to_it_whatever_the_case_and_the_spacing(): void
    {
        $decision = $this->one($this->onCourse(60, $this->course(6, true, "  FIRE   safety "), 45, 397));

        $this->assertSame([Audit::COURSE_DELETED], $decision['classes']);
        $this->assertSame(Audit::RELINK_COURSE, $decision['proposal']);
        $this->assertSame(100, $decision['to_course_id']);
        $this->assertNull($decision['to_competency_id'], 'the healthy side is left alone');
        $this->assertSame([100], $decision['candidates']['course']);
    }

    public function test_a_deleted_course_with_two_live_twins_goes_to_a_person_never_a_guess(): void
    {
        $decision = $this->one($this->onCourse(61, $this->course(6, true, 'Negotiation'), 45, 397));

        $this->assertSame(Audit::NEEDS_PERSON, $decision['proposal']);
        $this->assertNull($decision['to_course_id']);
        $this->assertSame([102, 103], $decision['candidates']['course']);
        $this->assertStringContainsString('More than one live course', $decision['why']);
        $this->assertStringContainsString('102, 103', $decision['why']);
    }

    public function test_a_deleted_course_with_no_live_twin_is_retired(): void
    {
        $decision = $this->one($this->onCourse(62, $this->course(6, true, 'Obsolete course'), 45, 397));

        $this->assertSame(Audit::RETIRE, $decision['proposal']);
        $this->assertStringContainsString('No live course of this organisation has the title "Obsolete course"', $decision['why']);
    }

    public function test_a_course_of_another_organisation_is_relinked_to_this_organisations_own_twin(): void
    {
        $decision = $this->one($this->onCourse(63, $this->course(7, false, 'Data privacy'), 900, 397));

        $this->assertSame([Audit::COURSE_OTHER_ORG], $decision['classes']);
        $this->assertSame(Audit::RELINK_COURSE, $decision['proposal']);
        $this->assertSame(101, $decision['to_course_id']);
    }

    public function test_a_course_of_another_organisation_with_no_twin_here_is_retired_because_the_link_crosses_organisations(): void
    {
        $decision = $this->one($this->onCourse(64, $this->course(7, false, 'Their private course'), 900, 397));

        $this->assertSame(Audit::RETIRE, $decision['proposal']);
    }

    public function test_a_course_with_no_title_cannot_be_matched(): void
    {
        $this->assertSame(Audit::RETIRE, $this->one($this->onCourse(65, $this->course(6, true, null), 45, 397))['proposal']);
        $this->assertSame(Audit::RETIRE, $this->one($this->onCourse(66, $this->course(6, true, '   '), 45, 397))['proposal'], 'two blank titles are not "the same title"');
    }

    public function test_a_deleted_competency_with_one_live_twin_of_the_same_code_is_relinked(): void
    {
        $decision = $this->one($this->link(70, $this->live(), $this->competency(6, true, ' fs-01 '), 100, 397));

        $this->assertSame([Audit::COMPETENCY_DELETED], $decision['classes']);
        $this->assertSame(Audit::RELINK_COMPETENCY, $decision['proposal']);
        $this->assertSame(200, $decision['to_competency_id']);
        $this->assertNull($decision['to_course_id']);
    }

    public function test_a_competency_row_that_is_gone_has_no_code_so_the_link_is_retired(): void
    {
        $decision = $this->one($this->link(71, $this->live(), null, 100, 397));

        $this->assertSame([Audit::COMPETENCY_MISSING], $decision['classes']);
        $this->assertSame(Audit::RETIRE, $decision['proposal']);
        $this->assertStringContainsString('there is no code to match', $decision['why']);
    }

    public function test_two_live_competencies_with_the_code_go_to_a_person(): void
    {
        $decision = $this->one($this->link(72, $this->live(), $this->competency(6, true, 'NEG-01'), 100, 397));

        $this->assertSame(Audit::NEEDS_PERSON, $decision['proposal']);
        $this->assertSame([202, 203], $decision['candidates']['competency']);
    }

    public function test_a_link_whose_both_sides_can_be_healed_gets_both(): void
    {
        $decision = $this->one($this->link(73, $this->course(6, true, 'Fire safety'), $this->competency(3, false, 'DP-01'), 45, 397));

        $this->assertSame([Audit::COURSE_DELETED, Audit::COMPETENCY_OTHER_ORG], $decision['classes']);
        $this->assertSame(Audit::RELINK_BOTH, $decision['proposal']);
        $this->assertSame([100, 201], [$decision['to_course_id'], $decision['to_competency_id']]);
        $this->assertSame('The course was deleted and the competency belongs to another organisation.', $decision['problem']);
    }

    public function test_a_side_that_can_be_healed_does_not_save_a_link_whose_other_side_cannot(): void
    {
        // the course has a live twin, but the competency row is gone: nothing a person could pick would make this link healthy
        $healable = $this->one($this->link(74, $this->course(6, true, 'Fire safety'), null, 45, 397));
        $this->assertSame(Audit::RETIRE, $healable['proposal']);
        $this->assertNull($healable['to_course_id'], 'a retired link carries no target');

        // an ambiguous course side does not save it either
        $this->assertSame(Audit::RETIRE, $this->one($this->link(75, $this->course(6, true, 'Negotiation'), null, 45, 397))['proposal']);

        // but an ambiguous side beside a side that can be healed is a person's call, and both facts are in the sentence
        $mixed = $this->one($this->link(76, $this->course(6, true, 'Negotiation'), $this->competency(6, true, 'DP-01'), 45, 397));
        $this->assertSame(Audit::NEEDS_PERSON, $mixed['proposal']);
        $this->assertStringContainsString('Relink to competency 201', $mixed['why']);
        $this->assertStringContainsString('102, 103', $mixed['why']);
    }

    // ------------------------------------------------------------------ the unique key

    public function test_a_relink_onto_a_pair_that_already_exists_is_retired_not_duplicated(): void
    {
        $taken = ['100:397' => true];
        $decision = $this->one($this->link(80, $this->course(6, true, 'Fire safety'), $this->competency(6, false, 'FS-01'), 45, 397), $taken);

        $this->assertSame(Audit::RETIRE, $decision['proposal']);
        $this->assertNull($decision['to_course_id']);
        $this->assertStringContainsString('already exists', $decision['why']);
    }

    public function test_two_broken_links_heading_for_the_same_new_pair_do_not_both_get_it(): void
    {
        // both point at a deleted "Fire safety" and at competency 397: the lower id takes the pair, the next one would duplicate it
        $first = $this->link(81, $this->course(6, true, 'Fire safety'), $this->competency(6, false, 'FS-01'), 45, 397);
        $second = $this->link(82, $this->course(6, true, 'FIRE SAFETY'), $this->competency(6, false, 'FS-01'), 46, 397);

        $out = Audit::plan([$second, $first], self::COURSES, self::COMPETENCIES);

        $this->assertSame([81, 82], array_column($out, 'id'), 'the plan is in id order whatever order the rows came in');
        $this->assertSame([Audit::RELINK_COURSE, Audit::RETIRE], array_column($out, 'proposal'));
        $this->assertSame(100, $out[0]['to_course_id']);
    }

    // ------------------------------------------------------------------ the report

    public function test_the_summary_counts_every_class_a_link_has_and_every_proposal(): void
    {
        $out = Audit::plan([
            $this->link(1, $this->live(), $this->competency(6, false, 'FS-01'), 100, 200),                    // healthy
            $this->link(2, null, null, 45, 397),                                                                // both gone -> retire
            $this->onCourse(3, $this->course(6, true, 'Fire safety'), 46, 398),                                 // relink course
            $this->onCourse(4, $this->course(6, true, 'Negotiation'), 47, 399),                                 // needs a person
        ], self::COURSES, self::COMPETENCIES);

        $summary = Audit::summarise($out);

        $this->assertSame(4, $summary['links']);
        $this->assertSame(1, $summary['healthy']);
        $this->assertSame(3, $summary['broken']);
        $this->assertSame(1, $summary['by_class'][Audit::HEALTHY]);
        $this->assertSame(1, $summary['by_class'][Audit::COURSE_MISSING]);
        $this->assertSame(1, $summary['by_class'][Audit::COMPETENCY_MISSING], 'the doubly broken link counts under both of its words');
        $this->assertSame(2, $summary['by_class'][Audit::COURSE_DELETED]);
        $this->assertSame(0, $summary['by_class'][Audit::COMPETENCY_DELETED]);
        $this->assertSame(1, $summary['by_proposal'][Audit::RETIRE]);
        $this->assertSame(1, $summary['by_proposal'][Audit::RELINK_COURSE]);
        $this->assertSame(1, $summary['by_proposal'][Audit::NEEDS_PERSON]);
        $this->assertSame(0, $summary['by_proposal'][Audit::RELINK_BOTH]);
    }
}
