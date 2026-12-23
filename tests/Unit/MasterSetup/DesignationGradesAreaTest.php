<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Api\Mobility\MobilityOverviewController;
use App\Services\People\DesignationGrades;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Designations and grades": what it is, how a payload is cleaned and checked (`{grades: [{code?, grade, designation?}]}`, the server makes the codes, nothing else is accepted),
 * how it is said in plain sentences, the one example it offers, and the preview. The organisations: 10 (the one under test) and 11 (another one, whose codes are never 10's).
 */
class DesignationGradesAreaTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    private const LONG_AGO = '2020-01-01';

    private DesignationGradesArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new DesignationGradesArea();
    }

    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** Put a version in the history exactly as the area stores it (so its codes become the organisation's). @param array<string, mixed> $payload */
    private function history(array $payload, int $tenant = self::T, string $from = self::LONG_AGO): void
    {
        (new PolicyStore())->append($tenant, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, self::LONG_AGO, null, 1);
    }

    /** @return array<string, mixed> a list a person could save: three steps typed in, the server makes the codes */
    private function ok(array $over = []): array
    {
        return array_replace(['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3']]], $over);
    }

    /** @return list<array{code: string, grade: string, designation: ?string}> */
    private function stepsOf(array $payload, int $tenant = self::T): array
    {
        return $this->area->normalise($tenant, $payload)['grades'];
    }

    /** @return array<string, string> the messages by field, for a payload that must be refused */
    private function refused(array $payload, int $tenant = self::T): array
    {
        try {
            $this->area->normalise($tenant, $payload);
        } catch (PolicyException $e) {
            $this->assertSame('invalid', $e->reason);
            $this->assertSame(422, $e->status);
            $this->assertSame('Some of these settings need attention.', $e->getMessage());

            return $e->fields;
        }
        $this->fail('the payload was accepted: ' . json_encode($payload));
    }

    // ── what the area is ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_the_talent_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('org.grades', $this->area->key());
        $this->assertSame(DesignationGrades::AREA, DesignationGradesArea::KEY);
        $this->assertSame('talent', $this->area->module(), 'next to probation and notice: no new module chip');
        $this->assertSame('Designations and grades', $this->area->title());
        $this->assertSame('The grades of the organisation and the designation of each, in order.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'the ladder is not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_one_setting_with_readers_that_exist_so_the_area_is_whole(): void
    {
        $settings = $this->area->settings();

        $this->assertCount(1, $settings);
        $this->assertSame('grades', $settings[0]->key);
        $this->assertSame('Grades, in order', $settings[0]->label);
        $this->assertSame('grade_list', $settings[0]->type);
        $this->assertSame(['characters', 1, 20], [$settings[0]->unit, $settings[0]->min, $settings[0]->max], 'a grade is 1 to 20 characters');
        $this->assertSame([], $settings[0]->default, 'nothing saved means no list: that is the starting value');
        $this->assertSame('Up to 30 grades, in order. A grade can have up to 20 characters and a designation of up to 60 characters. Leave the list empty to offer grades as they were typed.', $settings[0]->help);

        $this->assertSame([], $this->area->missingReaders(), 'every reader the setting names exists');
        $this->assertArrayHasKey('org.grades', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('talent', app(AreaRegistry::class)->find('org.grades')?->module());
    }

    public function test_the_setting_names_every_place_that_obeys_it(): void
    {
        $this->assertSame(
            [DesignationGrades::class . '::steps', MobilityOverviewController::class . '::filters'],
            $this->area->settings()[0]->readers,
            'the reader and the first place that uses it: the grade drop-down of Mobility',
        );
    }

    // ── the one example ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_offers_one_example_g1_to_g5_with_a_designation_each_and_it_is_not_a_default(): void
    {
        $presets = $this->area->presets();

        $this->assertCount(1, $presets);
        $this->assertSame(['key', 'label', 'hint', 'rules'], array_keys($presets[0]));
        $this->assertSame('g1_to_g5', $presets[0]['key']);
        $this->assertSame('G1 to G5', $presets[0]['label']);
        $this->assertSame('Example: G1 to G5. G1 Trainee, G2 Executive, G3 Senior Executive, G4 Manager and G5 Senior Manager.', $presets[0]['hint']);
        $this->assertSame(
            [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Senior Executive'], ['grade' => 'G4', 'designation' => 'Manager'], ['grade' => 'G5', 'designation' => 'Senior Manager']],
            $presets[0]['rules']['grades'],
        );
        $this->assertSame(['grades'], array_keys($presets[0]['rules']));
    }

    public function test_the_example_has_no_codes_and_can_be_saved_as_it_is_offered_with_codes_the_server_makes(): void
    {
        $rules = $this->area->presets()[0]['rules'];

        $this->assertSame([['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive'], ['code' => 'g3', 'grade' => 'G3', 'designation' => 'Senior Executive'], ['code' => 'g4', 'grade' => 'G4', 'designation' => 'Manager'], ['code' => 'g5', 'grade' => 'G5', 'designation' => 'Senior Manager']], $this->area->normalise(self::T, $rules)['grades']);
    }

    // ── normalise: the list ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_new_rows_are_stored_in_order_with_the_codes_the_server_makes_and_every_key(): void
    {
        $this->assertSame(
            ['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive'], ['code' => 'g3', 'grade' => 'G3', 'designation' => null]]],
            $this->area->normalise(self::T, $this->ok()),
        );
    }

    public function test_the_order_of_the_rows_is_the_order_stored_not_the_alphabet(): void
    {
        $this->assertSame(['M2', 'A1', 'Z9'], array_column($this->stepsOf(['grades' => [['grade' => 'M2'], ['grade' => 'A1'], ['grade' => 'Z9']]]), 'grade'));
    }

    public function test_a_row_that_comes_with_a_code_keeps_it_whatever_its_words_are_now(): void
    {
        $this->table();
        $this->history(['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive']]]);

        $payload = ['grades' => [['code' => 'g1', 'grade' => 'Grade 1', 'designation' => 'Graduate trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => null], ['grade' => 'G3']]];

        $this->assertSame(
            ['grades' => [['code' => 'g1', 'grade' => 'Grade 1', 'designation' => 'Graduate trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => null], ['code' => 'g3', 'grade' => 'G3', 'designation' => null]]],
            $this->area->normalise(self::T, $payload),
            'a reworded grade is still the same step',
        );
    }

    public function test_the_grade_and_the_designation_are_tidied(): void
    {
        $this->assertSame(
            [['code' => 'senior_executive', 'grade' => 'Senior Executive', 'designation' => 'Team lead']],
            $this->stepsOf(['grades' => [['grade' => "   Senior \t Executive\n ", 'designation' => "  Team   lead  "]]]),
        );
        $this->assertSame([['code' => 'grade', 'grade' => 'કાર્યકારી', 'designation' => 'કાર્યકારી અધિકારી']], $this->stepsOf(['grades' => [['grade' => 'કાર્યકારી', 'designation' => 'કાર્યકારી  અધિકારી']]]), 'any script is fine as words; the code falls back to "grade"');
    }

    public function test_a_designation_is_optional_and_empty_means_none(): void
    {
        $designations = array_column($this->stepsOf(['grades' => [['grade' => 'A'], ['grade' => 'B', 'designation' => null], ['grade' => 'C', 'designation' => ''], ['grade' => 'D', 'designation' => '    '], ['grade' => 'E', 'designation' => 'Set']]]), 'designation');

        $this->assertSame([null, null, null, null, 'Set'], $designations, 'stored as null, never as an empty string');
    }

    public function test_one_step_and_thirty_are_fine_and_so_are_twenty_characters_and_sixty(): void
    {
        $this->assertCount(1, $this->stepsOf(['grades' => [['grade' => 'Only one']]]));

        $thirty = array_map(fn (int $n) => ['grade' => 'Grade ' . $n], range(1, 30));
        $codes = array_column($this->stepsOf(['grades' => $thirty]), 'code');
        $this->assertCount(30, $codes);
        $this->assertCount(30, array_unique($codes));

        $twenty = str_repeat('a', 19) . 'b';
        $sixty = str_repeat('d', 59) . 'e';
        $step = $this->stepsOf(['grades' => [['grade' => $twenty, 'designation' => $sixty]]])[0];
        $this->assertSame([$twenty, $sixty], [$step['grade'], $step['designation']]);
        $this->assertSame($twenty, $step['code'], 'the code of a 20 character grade is the grade');
    }

    public function test_an_empty_or_missing_list_is_stored_as_an_empty_list_which_is_no_list(): void
    {
        $this->assertSame(['grades' => []], $this->area->normalise(self::T, []), 'every key is stored even when none was sent');
        $this->assertSame(['grades' => []], $this->area->normalise(self::T, ['grades' => []]));
        $this->assertSame(['grades' => []], $this->area->normalise(self::T, ['grades' => null]));
        $this->assertSame(['grades' => []], $this->area->normalise(self::T, ['grades' => '']));
    }

    public function test_a_clash_gets_a_numeric_suffix_whichever_row_has_the_slug_first(): void
    {
        $this->assertSame(['g_2', 'g_2_2', 'g_2_3'], array_column($this->stepsOf(['grades' => [['grade' => 'G 2'], ['grade' => 'G-2'], ['grade' => 'G.2']]]), 'code'), 'three different grades that all spell g_2');
        $this->assertSame(['g_2', 'g2'], array_column($this->stepsOf(['grades' => [['grade' => 'G-2'], ['grade' => 'G2']]]), 'code'), 'a different spelling is a different code');
    }

    public function test_a_row_that_already_has_a_code_is_never_given_another_codes_name(): void
    {
        $this->table();
        $this->history(['grades' => [['code' => 'g2', 'grade' => 'Second', 'designation' => null]]]);

        $this->assertSame(['g2_2', 'g2'], array_column($this->stepsOf(['grades' => [['grade' => 'G2'], ['code' => 'g2', 'grade' => 'Second']]]), 'code'), 'a code a later row already has is taken: the new row gives way');
    }

    public function test_accents_are_folded_in_a_code_and_kept_in_the_words(): void
    {
        $this->assertSame([['code' => 'cadre_ecole', 'grade' => 'Cadre École', 'designation' => 'Cadre supérieur']], $this->stepsOf(['grades' => [['grade' => 'Cadre École', 'designation' => 'Cadre supérieur']]]));
    }

    public function test_words_that_only_differ_by_an_accent_are_different_grades_with_different_codes(): void
    {
        $this->assertSame(['cafe', 'cafe_2'], array_column($this->stepsOf(['grades' => [['grade' => 'Cafe'], ['grade' => 'Café']]]), 'code'));
    }

    public function test_a_grade_written_only_in_gujarati_gets_the_plain_code_grade_and_then_grade_2(): void
    {
        $steps = $this->stepsOf(['grades' => [['grade' => 'કાર્યકારી'], ['grade' => 'વ્યવસ્થાપક'], ['grade' => 'G1']]]);

        $this->assertSame(['grade', 'grade_2', 'g1'], array_column($steps, 'code'));
        $this->assertSame(['કાર્યકારી', 'વ્યવસ્થાપક', 'G1'], array_column($steps, 'grade'), 'the words are kept as written');
    }

    public function test_a_grade_that_is_only_digits_gets_a_code_that_is_not_a_bare_number(): void
    {
        $this->assertSame([['code' => 'grade_5', 'grade' => '5', 'designation' => null]], $this->stepsOf(['grades' => [['grade' => '5']]]));
        $this->assertSame([['code' => 'grade_5', 'grade' => '5', 'designation' => null]], $this->stepsOf(['grades' => [['grade' => 5]]]), 'a number is read as its digits');
    }

    public function test_a_code_never_goes_over_thirty_characters_and_a_twenty_character_grade_cannot_reach_it(): void
    {
        $steps = $this->stepsOf(['grades' => [['grade' => str_repeat('a', 20)], ['grade' => str_repeat('A', 19) . ' ']]]);
        $this->assertSame(['aaaaaaaaaaaaaaaaaaaa', 'aaaaaaaaaaaaaaaaaaa'], array_column($steps, 'code'));

        $clash = $this->stepsOf(['grades' => [['grade' => 'a-b'], ['grade' => 'a.b'], ['grade' => 'a/b']]]);
        $this->assertSame(['a_b', 'a_b_2', 'a_b_3'], array_column($clash, 'code'));
        $this->assertLessThanOrEqual(30, max(array_map('strlen', array_column($clash, 'code'))));
    }

    public function test_a_grade_with_no_letter_and_no_digit_is_refused_because_nothing_can_name_it(): void
    {
        $this->assertSame(['grades.1.grade' => 'Use at least one letter or number in this grade.'], $this->refused(['grades' => [['grade' => 'G1'], ['grade' => '???']]]));
        $this->assertSame(['grades.0.grade' => 'Use at least one letter or number in this grade.'], $this->refused(['grades' => [['grade' => '-- ... --']]]));
    }

    // ── normalise: what is refused ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_empty_grade_is_refused_next_to_its_own_row(): void
    {
        $this->assertSame(['grades.1.grade' => 'Write the grade, or remove this row.'], $this->refused(['grades' => [['grade' => 'G1'], ['grade' => '']]]));
        $this->assertSame(['grades.0.grade' => 'Write the grade, or remove this row.'], $this->refused(['grades' => [['grade' => '    ']]]));
        $this->assertSame(['grades.0.grade' => 'Write the grade, or remove this row.'], $this->refused(['grades' => [['designation' => 'Alone']]]), 'a row with no grade at all');
        $this->assertSame(['grades.0.grade' => 'Write the grade, or remove this row.'], $this->refused(['grades' => [[]]]));
    }

    public function test_a_grade_that_is_not_text_is_refused(): void
    {
        foreach ([['x'], true, new \stdClass()] as $bad) {
            $this->assertSame(['grades.0.grade' => 'Write the grade as text, 1 to 20 characters.'], $this->refused(['grades' => [['grade' => $bad]]]));
        }
        $this->assertSame(['grades.0.grade' => 'Write the grade as text, 1 to 20 characters.'], $this->refused(['grades' => ['G1']]), 'a row that is only text is not a row');
        $this->assertSame(['grades.1.grade' => 'Write the grade as text, 1 to 20 characters.'], $this->refused(['grades' => [['grade' => 'G1'], 7]]));
    }

    public function test_twenty_one_characters_of_grade_are_refused_counted_after_tidying_and_in_characters(): void
    {
        $this->assertSame(['grades.0.grade' => 'A grade can have at most 20 characters.'], $this->refused(['grades' => [['grade' => str_repeat('a', 21)]]]));
        $this->assertSame(['grades.0.grade' => 'A grade can have at most 20 characters.'], $this->refused(['grades' => [['grade' => str_repeat('ક', 21)]]]), 'characters, not bytes');
        $this->assertSame(['grades.0.grade' => 'A grade can have at most 20 characters.'], $this->refused(['grades' => [['grade' => '  ' . str_repeat('a', 21) . '  ']]]));
        $this->assertCount(1, $this->stepsOf(['grades' => [['grade' => '  ' . str_repeat('a', 20) . '  ']]]));
    }

    public function test_sixty_one_characters_of_designation_are_refused(): void
    {
        $this->assertSame(['grades.0.designation' => 'A designation can have at most 60 characters.'], $this->refused(['grades' => [['grade' => 'G1', 'designation' => str_repeat('d', 61)]]]));
        $this->assertSame(['grades.0.designation' => 'A designation can have at most 60 characters.'], $this->refused(['grades' => [['grade' => 'G1', 'designation' => str_repeat('ક', 61)]]]));
    }

    public function test_a_bracket_or_a_control_character_is_refused_in_both(): void
    {
        foreach (['G <b>', 'G > 3', '<script>', "G\x073"] as $bad) {
            $this->assertSame(['grades.0.grade' => 'Do not use < or > in a grade.'], $this->refused(['grades' => [['grade' => $bad]]]), $bad);
        }
        foreach (['Head <b>', 'Lead > 3', '<script>', "Lead\x07er"] as $bad) {
            $this->assertSame(['grades.0.designation' => 'Do not use < or > in a designation.'], $this->refused(['grades' => [['grade' => 'G1', 'designation' => $bad]]]), $bad);
        }
    }

    public function test_a_designation_that_is_not_text_is_refused(): void
    {
        foreach ([['x'], true, new \stdClass()] as $bad) {
            $this->assertSame(['grades.0.designation' => 'Write the designation as text, up to 60 characters.'], $this->refused(['grades' => [['grade' => 'G1', 'designation' => $bad]]]));
        }
    }

    public function test_the_same_grade_twice_is_refused_on_the_later_row_and_capitals_do_not_count(): void
    {
        $this->assertSame(['grades.2.grade' => 'Two grades cannot be the same.'], $this->refused(['grades' => [['grade' => 'G1'], ['grade' => 'G2'], ['grade' => 'g1']]]));
        $this->assertSame(['grades.1.grade' => 'Two grades cannot be the same.'], $this->refused(['grades' => [['grade' => 'Senior Executive'], ['grade' => '  senior   EXECUTIVE ']]]), 'tidied first, then compared');
        $this->assertSame(['grades.1.grade' => 'Two grades cannot be the same.', 'grades.2.grade' => 'Two grades cannot be the same.'], $this->refused(['grades' => [['grade' => 'A'], ['grade' => 'a'], ['grade' => 'A ']]]));
    }

    public function test_two_steps_may_have_the_same_designation(): void
    {
        $this->assertSame(['Executive', 'Executive'], array_column($this->stepsOf(['grades' => [['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Executive']]]), 'designation'));
    }

    public function test_more_than_thirty_rows_are_refused_at_the_list_and_the_first_thirty_are_still_checked(): void
    {
        $rows = array_map(fn (int $n) => ['grade' => 'Grade ' . $n], range(1, 31));
        $rows[3] = ['grade' => ''];

        $this->assertSame(['grades' => 'The ladder can have at most 30 grades.', 'grades.3.grade' => 'Write the grade, or remove this row.'], $this->refused(['grades' => $rows]));
    }

    public function test_grades_that_are_not_a_list_are_refused(): void
    {
        $this->assertSame(['grades' => 'Send the grades as a list, one entry for each grade.'], $this->refused(['grades' => ['a' => ['grade' => 'G1']]]));
        $this->assertSame(['grades' => 'Send the grades as a list, one entry for each grade.'], $this->refused(['grades' => 'G1']));
        $this->assertSame(['grades' => 'Send the grades as a list, one entry for each grade.'], $this->refused(['grades' => 5]));
    }

    public function test_a_setting_that_does_not_exist_and_a_part_of_a_row_that_does_not_exist_are_refused(): void
    {
        $fields = $this->refused($this->ok() + ['levels' => 7, 'probation' => true]);
        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['levels', 'probation'], $named);
        $this->assertSame('This is not a setting of designations and grades.', $fields['levels']);

        $this->assertSame(['grades.0.colour' => 'This is not part of a grade.'], $this->refused(['grades' => [['grade' => 'G1', 'colour' => 'red']]]));
        $this->assertSame(['grades.0.level' => 'This is not part of a grade.'], $this->refused(['grades' => [['grade' => 'G1', 'level' => 3]]]), 'a grade is not given a rank by the client: the order is the rank');
    }

    public function test_every_mistake_is_named_at_once_and_none_hides_another(): void
    {
        $fields = $this->refused([
            'grades' => [['grade' => ''], ['grade' => 'Fine'], ['grade' => 'fine'], ['grade' => 'a<b'], ['grade' => str_repeat('z', 21)], ['code' => 'invented', 'grade' => 'Invented'], ['grade' => '???'], ['grade' => 'G9', 'designation' => str_repeat('d', 61)]],
            'bonus' => 1,
        ]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bonus', 'grades.0.grade', 'grades.2.grade', 'grades.3.grade', 'grades.4.grade', 'grades.5.grade', 'grades.6.grade', 'grades.7.designation'], $named);
        $this->assertSame('Two grades cannot be the same.', $fields['grades.2.grade']);
        $this->assertSame('This grade is no longer available. Remove it and add it again.', $fields['grades.5.grade']);
    }

    public function test_one_box_has_one_message_and_the_first_problem_wins(): void
    {
        $this->assertSame(['grades.0.grade' => 'Do not use < or > in a grade.'], $this->refused(['grades' => [['code' => 'invented', 'grade' => 'a<b']]]), 'the words are wrong before the code is');
        $this->assertSame(
            ['grades.0.grade' => 'Do not use < or > in a grade.', 'grades.0.designation' => 'A designation can have at most 60 characters.'],
            $this->refused(['grades' => [['grade' => 'a<b', 'designation' => str_repeat('d', 61)]]]),
            'the grade and the designation of one row each have their own',
        );
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = array_merge(
            array_values($this->refused(['grades' => [['grade' => ''], ['grade' => 'Fine'], ['grade' => 'Fine'], ['grade' => 'a<b'], ['grade' => str_repeat('z', 21)], ['code' => 'invented', 'grade' => 'Invented'], ['grade' => '???'], 7, ['grade' => 'G9', 'designation' => str_repeat('d', 61)], ['grade' => 'G8', 'designation' => 'a>b'], ['grade' => 'G7', 'designation' => ['x']], ['grade' => 'G6', 'colour' => 'red']], 'bonus' => 1])),
            array_values($this->refused(['grades' => ['a' => 1]])),
            array_values($this->refused(['grades' => array_map(fn (int $n) => ['grade' => 'Grade ' . $n], range(1, 31))])),
        );
        $this->assertGreaterThan(10, count($all), 'there were messages to read');
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|\bnull\b|json|\bid\b|tenant|migration|\bcode\b/i', $message);
        }
    }

    // ── normalise: the codes an organisation may keep ────────────────────────────────────────────────────────────────────────────

    public function test_a_code_the_server_never_gave_is_refused_and_so_is_one_that_is_not_text(): void
    {
        $unavailable = 'This grade is no longer available. Remove it and add it again.';

        $this->assertSame(['grades.0.grade' => $unavailable], $this->refused(['grades' => [['code' => 'invented', 'grade' => 'Invented']]]));
        $this->assertSame(['grades.0.grade' => $unavailable], $this->refused(['grades' => [['code' => 7, 'grade' => 'Seven']]]));
        $this->assertSame(['grades.0.grade' => $unavailable], $this->refused(['grades' => [['code' => ['g1'], 'grade' => 'G1']]]));
        $this->assertSame(['grades.0.grade' => $unavailable], $this->refused(['grades' => [['code' => 'g1', 'grade' => 'G1']]]), 'there is no standard list: a code nobody saved is never accepted');
    }

    public function test_a_code_this_organisation_saved_is_accepted_and_a_code_is_exact(): void
    {
        $this->table();
        $this->history(['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => null]]]);

        $this->assertSame([['code' => 'g1', 'grade' => 'Reworded', 'designation' => null]], $this->stepsOf(['grades' => [['code' => 'g1', 'grade' => 'Reworded']]]));
        $this->assertSame(['grades.0.grade' => 'This grade is no longer available. Remove it and add it again.'], $this->refused(['grades' => [['code' => 'G1', 'grade' => 'Reworded']]]), 'a code is exact');
        $this->assertSame(['grades.0.grade' => 'This grade is no longer available. Remove it and add it again.'], $this->refused(['grades' => [['code' => ' g1 ', 'grade' => 'Reworded']]]));
    }

    public function test_a_code_an_empty_string_or_null_is_no_code_and_the_server_makes_one(): void
    {
        $this->assertSame([['code' => 'g1', 'grade' => 'G1', 'designation' => null], ['code' => 'g2', 'grade' => 'G2', 'designation' => null]], $this->stepsOf(['grades' => [['code' => '', 'grade' => 'G1'], ['code' => null, 'grade' => 'G2']]]));
    }

    public function test_a_code_this_organisation_saved_before_is_accepted_again_even_when_it_is_no_longer_in_force(): void
    {
        $this->table();
        $this->history(['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => null], ['code' => 'g2', 'grade' => 'G2', 'designation' => null]]]);
        $this->history(['grades' => [['code' => 'g2', 'grade' => 'G2', 'designation' => null]]]);

        $this->assertSame(
            [['code' => 'g1', 'grade' => 'G1 again', 'designation' => null], ['code' => 'g2', 'grade' => 'G2', 'designation' => null]],
            $this->stepsOf(['grades' => [['code' => 'g1', 'grade' => 'G1 again'], ['code' => 'g2', 'grade' => 'G2']]]),
            '"Use this again" brings back a version that held it',
        );
    }

    public function test_a_code_in_a_version_that_is_scheduled_for_later_is_accepted_too(): void
    {
        $this->table();
        $this->history(['grades' => [['code' => 'next_year', 'grade' => 'Next', 'designation' => null]]], self::T, '2099-01-01');

        $this->assertSame([['code' => 'next_year', 'grade' => 'Next', 'designation' => null]], $this->stepsOf(['grades' => [['code' => 'next_year', 'grade' => 'Next']]]));
    }

    public function test_another_organisations_codes_are_not_this_ones(): void
    {
        $this->table();
        $this->history(['grades' => [['code' => 'theirs', 'grade' => 'Theirs', 'designation' => null]]], self::T2);

        $this->assertSame(['grades.0.grade' => 'This grade is no longer available. Remove it and add it again.'], $this->refused(['grades' => [['code' => 'theirs', 'grade' => 'Theirs']]], self::T));
        $this->assertSame([['code' => 'theirs', 'grade' => 'Theirs', 'designation' => null]], $this->stepsOf(['grades' => [['code' => 'theirs', 'grade' => 'Theirs']]], self::T2));
    }

    public function test_the_same_code_on_two_rows_is_refused_on_the_later_one(): void
    {
        $this->table();
        $this->history(['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => null]]]);

        $this->assertSame(['grades.1.grade' => 'This grade is in the list twice.'], $this->refused(['grades' => [['code' => 'g1', 'grade' => 'G1'], ['code' => 'g1', 'grade' => 'Other']]]));
    }

    public function test_a_save_that_is_saved_again_is_the_same_save(): void
    {
        $this->table();
        $once = $this->area->normalise(self::T, $this->ok());
        $this->assertSame(
            ['grades.0.grade' => 'This grade is no longer available. Remove it and add it again.', 'grades.1.grade' => 'This grade is no longer available. Remove it and add it again.', 'grades.2.grade' => 'This grade is no longer available. Remove it and add it again.'],
            $this->refused($once),
            'the codes were only made, nobody has them yet: a client cannot bring a code the server has not given',
        );

        $this->history($once);   // saved: now the organisation has them
        $this->assertSame($once, $this->area->normalise(self::T, $once), 'what was stored can be saved again as it is, with its own codes');

        $stored = json_decode(json_encode($once, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);
        $this->assertSame($once, $stored);
        $this->assertSame($once, $this->area->normalise(self::T, $stored));
    }

    public function test_codes_stay_when_words_are_changed_and_a_removed_grade_is_simply_gone_from_the_list(): void
    {
        $this->table();
        $first = $this->area->normalise(self::T, $this->ok());
        $this->history($first);

        $reworded = $first['grades'];
        $reworded[0]['grade'] = 'Grade One';
        $reworded[1]['designation'] = 'Officer';
        unset($reworded[2]);
        $second = $this->area->normalise(self::T, ['grades' => array_values($reworded)]);

        $this->assertSame(['g1', 'g2'], array_column($second['grades'], 'code'), 'the code of a reworded grade did not move');
        $this->assertSame(['Grade One', 'G2'], array_column($second['grades'], 'grade'));
        $this->assertSame(['Trainee', 'Officer'], array_column($second['grades'], 'designation'));
        $this->history($second);

        // "G3" was removed; typing it again later is a new row with a slug of its own, which happens to be the old code
        $third = $this->area->normalise(self::T, ['grades' => array_merge($second['grades'], [['grade' => 'G3']])]);
        $this->assertSame(['g1', 'g2', 'g3'], array_column($third['grades'], 'code'));
    }

    public function test_a_step_can_move_in_the_list_and_keep_its_code(): void
    {
        $this->table();
        $first = $this->area->normalise(self::T, $this->ok());
        $this->history($first);

        $moved = $this->area->normalise(self::T, ['grades' => [$first['grades'][2], $first['grades'][0], $first['grades'][1]]]);

        $this->assertSame(['g3', 'g1', 'g2'], array_column($moved['grades'], 'code'));
        $this->assertSame(['G3', 'G1', 'G2'], array_column($moved['grades'], 'grade'));
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_ladder_is_said_in_two_plain_sentences(): void
    {
        $sentences = $this->area->sentences(self::T, $this->area->normalise(self::T, $this->ok()));

        $this->assertSame(['grades', 'designations'], array_column($sentences, 'key'));
        $this->assertSame(['Grades', 'Designations'], array_column($sentences, 'label'));
        $this->assertSame('The grades are G1, G2 and G3, in this order.', $sentences[0]['sentence']);
        $this->assertSame('G1 is Trainee and G2 is Executive.', $sentences[1]['sentence'], 'only the grades that have a designation');
        foreach ($sentences as $sentence) {
            $this->assertSame($sentence['sentence'], $sentence['short']);
        }
    }

    public function test_two_grades_are_said_with_and_and_one_grade_in_the_singular(): void
    {
        $this->assertSame('The grades are G1 and G2, in this order.', $this->area->sentences(self::T, ['grades' => [['code' => 'a', 'grade' => 'G1', 'designation' => null], ['code' => 'b', 'grade' => 'G2', 'designation' => null]]])[0]['sentence']);
        $this->assertSame('The only grade is G1.', $this->area->sentences(self::T, ['grades' => [['code' => 'a', 'grade' => 'G1', 'designation' => 'Trainee']]])[0]['sentence']);
        $this->assertSame('G1 is Trainee.', $this->area->sentences(self::T, ['grades' => [['code' => 'a', 'grade' => 'G1', 'designation' => 'Trainee']]])[1]['sentence']);
    }

    public function test_a_ladder_with_no_designation_says_so_and_all_of_them_are_said_in_the_sentence(): void
    {
        $none = $this->area->sentences(self::T, ['grades' => [['code' => 'a', 'grade' => 'G1', 'designation' => null], ['code' => 'b', 'grade' => 'G2', 'designation' => null]]]);
        $this->assertSame('No grade has a designation.', $none[1]['sentence']);

        $all = $this->area->sentences(self::T, $this->area->normalise(self::T, ['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']]]));
        $this->assertSame('G1 is Trainee, G2 is Executive and G3 is Manager.', $all[1]['sentence']);
    }

    public function test_a_changed_designation_is_a_changed_sentence_so_the_history_and_the_audit_log_show_it(): void
    {
        $before = $this->area->sentences(self::T, ['grades' => [['code' => 'a', 'grade' => 'G2', 'designation' => 'Executive']]]);
        $after = $this->area->sentences(self::T, ['grades' => [['code' => 'a', 'grade' => 'G2', 'designation' => 'Officer']]]);

        $this->assertSame($before[0]['sentence'], $after[0]['sentence'], 'the grades did not change');
        $this->assertNotSame($before[1]['sentence'], $after[1]['sentence'], 'the designation did');
    }

    public function test_no_list_is_said_as_grades_offered_as_they_were_typed(): void
    {
        foreach ([[], ['grades' => []]] as $payload) {
            $sentences = $this->area->sentences(self::T, $payload);

            $this->assertCount(1, $sentences);
            $this->assertSame('grades', $sentences[0]['key']);
            $this->assertSame('Nothing is saved: grades are offered as they were typed.', $sentences[0]['sentence']);
            $this->assertSame($sentences[0]['sentence'], $sentences[0]['short']);
        }
    }

    public function test_a_payload_that_is_not_a_policy_is_said_as_no_list_so_a_screen_can_always_be_drawn(): void
    {
        $this->assertSame('Nothing is saved: grades are offered as they were typed.', $this->area->sentences(self::T, ['grades' => [['grade' => 'No code']], 'bonus' => 1])[0]['sentence']);
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_is_what_the_reader_would_give_with_the_codes_the_server_makes(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok());
        $preview = $this->area->preview(self::T, $clean, ['user_id' => null, 'as_of' => '2026-12-23']);

        $this->assertSame([
            'as_of' => '2026-12-23',
            'typical' => true,
            'person' => null,
            'steps' => [['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive'], ['code' => 'g3', 'grade' => 'G3', 'designation' => null]],
        ], $preview);
        $this->assertSame(DesignationGrades::resolved($clean), $preview['steps'], 'the very answer Mobility is given');
    }

    public function test_an_empty_list_is_previewed_as_no_steps(): void
    {
        $this->assertSame([], $this->area->preview(self::T, ['grades' => []], ['as_of' => '2026-12-23'])['steps']);
    }

    public function test_a_named_person_changes_nothing_because_the_ladder_is_the_organisations(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok());
        $named = $this->area->preview(self::T, $clean, ['user_id' => 1, 'as_of' => '2026-12-23']);

        $this->assertTrue($named['typical']);
        $this->assertNull($named['person']);
        $this->assertSame($this->area->preview(self::T, $clean, ['as_of' => '2026-12-23']), $named);
    }

    public function test_a_preview_with_no_day_uses_the_organisations_today(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $this->area->preview(self::T, [], [])['as_of']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $this->area->preview(self::T, [], ['as_of' => '23/12/2026'])['as_of'], 'a day that is not a day is today');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function payloadsWithNothingUsable(): array
    {
        return ['empty' => [[]], 'an extra key' => [['bonus' => 1]], 'a step without a code' => [['grades' => [['grade' => 'X', 'designation' => null]]]]];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('payloadsWithNothingUsable')]
    public function test_a_payload_with_nothing_usable_is_previewed_as_no_steps(array $payload): void
    {
        $this->assertSame([], $this->area->preview(self::T, $payload, ['as_of' => '2026-12-23'])['steps']);
    }
}
