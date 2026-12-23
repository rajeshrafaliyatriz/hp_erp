<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Http\Controllers\Api\Mobility\MobilityJobController;
use App\Http\Controllers\Api\Mobility\MobilityOverviewController;
use App\Http\Controllers\Api\Mobility\MobilityPromotionController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsGradesWorld;
use Tests\TestCase;

/**
 * What Mobility does WITH and WITHOUT the organisation's ladder of grades (Master Setup > Designations and grades): the answer of the grade drop-down's endpoint
 * (`MobilityOverviewController::filters`), and that NOTHING IS ENFORCED (a grade typed on a job or a promotion still saves, whether or not it is on the ladder).
 *
 * The organisations: GT (6) and GT2 (7). The world is the real Mobility tables on in-memory sqlite, a real token for a real HR manager and a real Employee. Nothing here sends anything.
 */
class DesignationGradesMobilityTest extends TestCase
{
    use BuildsGradesWorld;

    /** The six keys the answer has always had, in the order it has always had them. */
    private const TODAYS_KEYS = ['departments', 'employees', 'jobroles', 'locations', 'grades', 'job_types'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGradesWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownGradesWorld();
        parent::tearDown();
    }

    /** @return list<array{grade: string, designation: ?string}> */
    private function ladder(): array
    {
        return [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => null]];
    }

    // ── WITHOUT a ladder: exactly as it was ─────────────────────────────────────────────────────────────────────────────────────

    public function test_with_nothing_saved_the_answer_is_exactly_as_it_was_the_grades_already_typed_and_no_new_key(): void
    {
        $this->gradesJob('G5');
        $this->gradesJob('G10');
        $this->gradesJob('G2');
        $this->gradesJob('G5');
        $this->gradesJob('');   // an empty grade is not an option

        $data = $this->gradesFilters($this->gradesHr);

        $this->assertSame(self::TODAYS_KEYS, array_keys($data), 'the same keys in the same order: nothing was added');
        $this->assertSame([['value' => 'G10', 'label' => 'G10'], ['value' => 'G2', 'label' => 'G2'], ['value' => 'G5', 'label' => 'G5']], $data['grades'], 'distinct, in text order, as {value, label}');
    }

    public function test_with_no_policy_table_at_all_the_answer_is_the_same(): void
    {
        $this->gradesJob('G5');
        Schema::drop(PolicyStore::TABLE);

        $data = $this->gradesFilters($this->gradesHr);

        $this->assertSame(self::TODAYS_KEYS, array_keys($data), 'a host that has not made the policy table yet: nothing fails and nothing changes');
        $this->assertSame([['value' => 'G5', 'label' => 'G5']], $data['grades']);
    }

    public function test_with_nothing_saved_and_no_job_the_grade_list_is_empty_as_it_was(): void
    {
        $this->assertSame([], $this->gradesFilters($this->gradesHr)['grades']);
    }

    public function test_the_other_lists_of_the_answer_are_the_same_with_and_without_a_ladder(): void
    {
        $this->gradesJob('G5', self::GT, ['location' => 'Surat', 'job_type' => 'Contract']);
        DB::table('s_user_jobrole')->insert(['sub_institute_id' => self::GT, 'jobrole' => 'Accountant']);

        $without = $this->gradesFilters($this->gradesHr);
        $this->saveGrades(['grades' => $this->ladder()]);
        $with = $this->gradesFilters($this->gradesHr);

        foreach (['departments', 'employees', 'jobroles', 'locations', 'job_types'] as $key) {
            $this->assertSame($without[$key], $with[$key], $key . ' does not know about the ladder');
        }
        $this->assertSame([['value' => 'Surat', 'label' => 'Surat']], $with['locations']);
        $this->assertSame([['value' => 'Contract', 'label' => 'Contract']], $with['job_types']);
        $this->assertSame([['value' => 1, 'label' => 'Accountant']], $with['jobroles']);
    }

    // ── WITH a ladder ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_saved_ladder_is_the_grade_list_in_its_own_order_and_the_designations_come_with_it(): void
    {
        $this->gradesJob('Z9');
        $this->saveGrades(['grades' => $this->ladder()]);

        $data = $this->gradesFilters($this->gradesHr);

        $this->assertSame(['departments', 'employees', 'jobroles', 'locations', 'grades', 'job_types', 'grade_ladder'], array_keys($data), 'one new key, last');
        $this->assertSame([['value' => 'G1', 'label' => 'G1'], ['value' => 'G2', 'label' => 'G2'], ['value' => 'G3', 'label' => 'G3']], $data['grades'], 'the same {value, label} shape, in the saved order');
        $this->assertSame([['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => null]], $data['grade_ladder']);
    }

    public function test_the_ladder_is_offered_in_its_order_not_in_the_alphabet_and_not_by_what_jobs_hold(): void
    {
        $this->gradesJob('A1');
        $this->saveGrades(['grades' => [['grade' => 'M3'], ['grade' => 'A1'], ['grade' => 'C2']]]);

        $this->assertSame(['M3', 'A1', 'C2'], array_column($this->gradesFilters($this->gradesHr)['grades'], 'value'));
    }

    public function test_a_grade_typed_on_a_job_that_is_not_on_the_ladder_is_not_offered_but_the_job_keeps_it(): void
    {
        $job = $this->gradesJob('Z9');
        $this->saveGrades(['grades' => $this->ladder()]);

        $this->assertNotContains('Z9', array_column($this->gradesFilters($this->gradesHr)['grades'], 'value'));

        [$status, $body] = $this->gradesCall(MobilityJobController::class, 'show', $this->gradesHr, [], 'GET', $job);
        $this->assertSame(200, $status);
        $this->assertSame('Z9', $body['data']['grade'], 'the grade on the job is data: it is still there, and the screen marks it "not on the list"');
    }

    public function test_a_ladder_grade_is_offered_even_when_no_job_holds_it(): void
    {
        $this->saveGrades(['grades' => $this->ladder()]);

        $this->assertSame(['G1', 'G2', 'G3'], array_column($this->gradesFilters($this->gradesHr)['grades'], 'value'), 'no job holds a grade, and the first one can still be chosen');
    }

    public function test_an_ordinary_employee_gets_the_ladder_too_and_still_no_directory_of_colleagues(): void
    {
        $this->saveGrades(['grades' => $this->ladder()]);

        $data = $this->gradesFilters($this->gradesEmployee);

        $this->assertSame([], $data['employees'], 'the rule of 22 Dec 2026 is untouched');
        $this->assertSame(['G1', 'G2', 'G3'], array_column($data['grades'], 'value'));
        $this->assertCount(3, $data['grade_ladder']);
    }

    public function test_a_saved_empty_list_takes_mobility_back_to_the_grades_already_typed(): void
    {
        $this->gradesJob('G5');
        $this->saveGrades(['grades' => $this->ladder()]);
        $this->assertSame(['G1', 'G2', 'G3'], array_column($this->gradesFilters($this->gradesHr)['grades'], 'value'));

        $this->saveGrades(['grades' => []]);

        $data = $this->gradesFilters($this->gradesHr);
        $this->assertSame(self::TODAYS_KEYS, array_keys($data));
        $this->assertSame(['G5'], array_column($data['grades'], 'value'));
    }

    public function test_one_organisations_ladder_is_never_offered_to_another(): void
    {
        $this->gradesJob('Q1', self::GT2);
        $this->saveGrades(['grades' => $this->ladder()]);

        $other = $this->gradesFilters($this->gradesOtherHr);
        $this->assertSame([['value' => 'Q1', 'label' => 'Q1']], $other['grades']);
        $this->assertArrayNotHasKey('grade_ladder', $other);

        $this->saveGrades(['grades' => [['grade' => 'X1', 'designation' => 'Theirs']]], self::GT2);
        $this->assertSame(['X1'], array_column($this->gradesFilters($this->gradesOtherHr)['grades'], 'value'));
        $this->assertSame(['G1', 'G2', 'G3'], array_column($this->gradesFilters($this->gradesHr)['grades'], 'value'), 'and the first organisation is not changed by it');
    }

    // ── NOTHING IS ENFORCED ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_grade_that_is_not_on_the_ladder_still_saves_on_a_new_job(): void
    {
        $this->saveGrades(['grades' => $this->ladder()]);

        [$status, $body] = $this->gradesCall(MobilityJobController::class, 'store', $this->gradesHr, ['title' => 'Typed grade job', 'grade' => 'ZZ-9', 'location' => 'Surat'], 'POST');

        $this->assertSame(201, $status, json_encode($body));
        $this->assertSame('ZZ-9', $body['data']['grade']);
        $this->assertSame('ZZ-9', DB::table('s_mobility_jobs')->where('title', 'Typed grade job')->value('grade'), 'stored as typed');
    }

    public function test_a_grade_that_is_not_on_the_ladder_still_saves_when_a_job_is_edited(): void
    {
        $job = $this->gradesJob('G1');
        $this->saveGrades(['grades' => $this->ladder()]);

        [$status, $body] = $this->gradesCall(MobilityJobController::class, 'update', $this->gradesHr, ['grade' => 'Q7'], 'PUT', $job);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('Q7', DB::table('s_mobility_jobs')->where('id', $job)->value('grade'));
    }

    public function test_a_grade_that_is_not_on_the_ladder_still_saves_on_a_promotion(): void
    {
        $this->saveGrades(['grades' => $this->ladder()]);

        [$status, $body] = $this->gradesCall(MobilityPromotionController::class, 'store', $this->gradesHr, [
            'user_id' => $this->gradesEmployee, 'current_grade' => 'OLD-1', 'proposed_grade' => 'NEW-9', 'current_designation' => 'Clerk', 'proposed_designation' => 'Officer', 'effective_date' => '2027-01-01',
        ], 'POST');

        $this->assertSame(201, $status, json_encode($body));
        $row = DB::table('s_mobility_promotions')->where('user_id', $this->gradesEmployee)->first();
        $this->assertSame(['OLD-1', 'NEW-9'], [$row->current_grade, $row->proposed_grade], 'neither grade is on the ladder, and both are kept as typed');
    }

    public function test_the_ladder_is_the_only_thing_the_filters_endpoint_reads_of_the_grades_it_never_changes_a_job(): void
    {
        $job = $this->gradesJob('Z9');
        $this->saveGrades(['grades' => $this->ladder()]);
        $this->gradesFilters($this->gradesHr);

        $this->assertSame('Z9', DB::table('s_mobility_jobs')->where('id', $job)->value('grade'), 'reading the ladder writes nothing');
        $this->assertSame(0, DB::table('s_mobility_promotions')->count());
    }

    public function test_the_controller_that_serves_the_drop_down_is_the_one_the_area_names_as_its_reader(): void
    {
        $readers = (new \App\Domain\MasterSetup\Areas\DesignationGradesArea())->settings()[0]->readers;

        $this->assertContains(MobilityOverviewController::class . '::filters', $readers);
    }
}
