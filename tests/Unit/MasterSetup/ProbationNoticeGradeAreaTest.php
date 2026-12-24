<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\CapabilityScaleArea;
use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\Areas\ProbationNoticeArea;
use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\ScopeLabels;
use App\Domain\MasterSetup\Version;
use App\Services\People\DesignationGrades;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The area "Probation and notice" with its new level, the grade: the levels it offers, the grades its screen can pick from (the organisation's own list, in the order it wrote it), the words a
 * grade rule is told in, and the refusal of a grade that is not on the list. Leave policy and Task priorities keep the levels they had.
 *
 * Organisation 10 has the list G1 Trainee, G2 Executive, G3 Manager; organisation 11 has none.
 */
class ProbationNoticeGradeAreaTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    private ProbationNoticeArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        Schema::create('hrms_departments', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('department');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        $this->area = new ProbationNoticeArea();
    }

    /** @param list<array<string, mixed>> $grades */
    private function saveList(array $grades, int $tenant = self::T): void
    {
        $clean = (new DesignationGradesArea())->normalise($tenant, ['grades' => $grades]);
        (new PolicyStore())->append($tenant, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2020-01-01', '2020-01-01', null, 1);
    }

    private function standardList(int $tenant = self::T): void
    {
        $this->saveList([['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']], $tenant);
    }

    // ── the levels ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_probation_and_notice_offers_the_grade_level_and_it_is_the_only_area_that_does(): void
    {
        $this->assertSame(['organisation', 'department', 'grade', 'category', 'employee'], $this->area->scopes(), 'before 24 Dec 2026: organisation, department, category, employee');
        $this->assertSame(['organisation', 'department', 'grade', 'category', 'employee'], $this->area->describe()['scopes'], 'and the screen is told the same');

        // the owner: only probation and notice differ by grade; every other area has exactly the levels it had
        $this->assertSame(['organisation', 'department', 'category', 'employee'], (new LeavePolicyArea())->scopes(), 'leave policy');
        $this->assertSame(['organisation', 'department', 'category', 'employee'], (new TaskPrioritySlaArea())->scopes(), 'task priorities and deadlines');
        $this->assertSame(['organisation'], (new DesignationGradesArea())->scopes(), 'the list of grades itself is one list for the organisation');
        $this->assertSame(['organisation'], (new CapabilityScaleArea())->scopes());

        foreach (app(AreaRegistry::class)->all() as $key => $area) {
            if ($key !== ProbationNoticeArea::KEY) {
                $this->assertNotContains(Scope::GRADE, $area->scopes(), "{$key} does not have the grade level");
            }
        }
    }

    public function test_the_area_is_still_whole_and_its_two_settings_are_unchanged(): void
    {
        $this->assertSame(['probation_months', 'notice_days'], array_map(fn ($s) => $s->key, $this->area->settings()));
        $this->assertSame([], $this->area->missingReaders());
        $this->assertSame([], $this->area->presets());
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'));
    }

    // ── what the screen can pick ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_with_no_saved_list_there_is_nothing_to_pick_and_the_other_lists_are_what_they_were(): void
    {
        DB::table('hrms_departments')->insert([['id' => 1, 'department' => 'Sales', 'status' => 1, 'sub_institute_id' => self::T]]);

        $pickers = $this->area->pickers(self::T);

        $this->assertSame([], $pickers['grades']);
        $this->assertFalse($pickers['grade_list']);
        $this->assertSame([['id' => 1, 'name' => 'Sales']], $pickers['departments']);
        $this->assertSame([], $pickers['categories']);
        $this->assertFalse($pickers['category_field']);
        $this->assertSame([], $pickers['months']);
        $this->assertSame([], $pickers['leave_types']);
        $this->assertSame(['months', 'leave_types', 'departments', 'categories', 'category_field', 'grades', 'grade_list'], array_keys($pickers), 'the shape every area has, and two new keys at the end');
    }

    public function test_the_grades_are_the_organisations_list_in_the_order_it_wrote_it_each_as_code_and_label(): void
    {
        $this->standardList();

        $pickers = $this->area->pickers(self::T);

        $this->assertSame([['code' => 'g1', 'label' => 'G1'], ['code' => 'g2', 'label' => 'G2'], ['code' => 'g3', 'label' => 'G3']], $pickers['grades']);
        $this->assertTrue($pickers['grade_list']);
    }

    public function test_the_order_is_the_lists_order_not_alphabetical_and_it_follows_a_reorder(): void
    {
        $this->saveList([['grade' => 'Manager'], ['grade' => 'Analyst'], ['grade' => 'Director']]);
        $this->assertSame(['Manager', 'Analyst', 'Director'], array_column($this->area->pickers(self::T)['grades'], 'label'));

        $this->saveList([['code' => 'director', 'grade' => 'Director'], ['code' => 'manager', 'grade' => 'Manager'], ['code' => 'analyst', 'grade' => 'Analyst']]);
        $this->assertSame(['director', 'manager', 'analyst'], array_column($this->area->pickers(self::T)['grades'], 'code'), 'the same steps in the new order');
    }

    public function test_a_reworded_grade_keeps_its_code_in_the_picker(): void
    {
        $this->standardList();
        $this->saveList([['code' => 'g2', 'grade' => 'Grade 2'], ['code' => 'g1', 'grade' => 'G1']]);

        $this->assertSame([['code' => 'g2', 'label' => 'Grade 2'], ['code' => 'g1', 'label' => 'G1']], $this->area->pickers(self::T)['grades']);
    }

    public function test_another_organisations_list_is_never_offered(): void
    {
        $this->standardList(self::T);

        $this->assertSame([], $this->area->pickers(self::T2)['grades']);
        $this->assertFalse($this->area->pickers(self::T2)['grade_list']);
    }

    public function test_a_list_that_was_emptied_offers_nothing_again(): void
    {
        $this->standardList();
        $this->saveList([]);

        $this->assertSame([], $this->area->pickers(self::T)['grades']);
        $this->assertFalse($this->area->pickers(self::T)['grade_list']);
    }

    public function test_the_other_areas_pickers_are_untouched(): void
    {
        $this->standardList();

        $always = ['months', 'leave_types', 'departments', 'categories', 'category_field'];
        $this->assertSame($always, array_keys((new TaskPrioritySlaArea())->pickers(self::T)), 'task priorities: the five lists it always had, and no grades');
        $this->assertSame($always, array_keys((new DesignationGradesArea())->pickers(self::T)));
        $this->assertSame($always, array_keys((new CapabilityScaleArea())->pickers(self::T)));
    }

    // ── the words and the refusal ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_grade_exists_only_when_its_code_is_a_step_of_the_organisations_list(): void
    {
        $labels = new ScopeLabels(new DbSubjectFacts());

        $this->assertFalse($labels->exists(self::T, Scope::GRADE, 'g2'), 'no list: no grade');

        $this->standardList();
        $this->assertTrue($labels->exists(self::T, Scope::GRADE, 'g2'));
        $this->assertTrue($labels->exists(self::T, Scope::GRADE, 'g1'));
        $this->assertFalse($labels->exists(self::T, Scope::GRADE, 'g9'), 'a code that is not on the list');
        $this->assertFalse($labels->exists(self::T, Scope::GRADE, 'G2'), 'the code is exact: the words are not the code');
        $this->assertFalse($labels->exists(self::T, Scope::GRADE, ''), 'no code');
        $this->assertFalse($labels->exists(self::T2, Scope::GRADE, 'g2'), 'organisation 11 has no list: organisation 10\'s grade is not found for it');
    }

    public function test_a_grade_that_left_the_list_is_no_longer_found(): void
    {
        $labels = new ScopeLabels(new DbSubjectFacts());
        $this->standardList();
        $this->assertTrue($labels->exists(self::T, Scope::GRADE, 'g3'));

        $this->saveList([['code' => 'g1', 'grade' => 'G1'], ['code' => 'g2', 'grade' => 'G2']]);

        $this->assertFalse($labels->exists(self::T, Scope::GRADE, 'g3'));
        $this->assertTrue($labels->exists(self::T, Scope::GRADE, 'g2'));
    }

    public function test_a_grade_is_told_in_the_words_grade_and_the_grade_as_people_read_it(): void
    {
        $labels = new ScopeLabels(new DbSubjectFacts());
        $this->standardList();

        $this->assertSame('grade G2', $labels->label(self::T, Scope::GRADE, 'g2'));
        $this->assertSame('grade G1', $labels->label(self::T, Scope::GRADE, 'g1'));

        $this->saveList([['code' => 'g2', 'grade' => 'Grade 2'], ['code' => 'g1', 'grade' => 'G1']]);
        $this->assertSame('grade Grade 2', $labels->label(self::T, Scope::GRADE, 'g2'), 'a reworded grade is told in its new words');

        $this->assertSame('grade g3', $labels->label(self::T, Scope::GRADE, 'g3'), 'a grade that has left the list is still told: by its code, never by a blank');
        $this->assertSame('grade g2', $labels->label(self::T2, Scope::GRADE, 'g2'), 'organisation 11 has no list: the code is all there is');
    }

    public function test_the_other_levels_are_told_in_the_words_they_always_were(): void
    {
        $labels = new ScopeLabels(new DbSubjectFacts());

        $this->assertSame('everyone', $labels->label(self::T, Scope::ORGANISATION, ''));
        $this->assertSame('them', $labels->label(self::T, 'galaxy', 'x'));
        $this->assertTrue($labels->exists(self::T, Scope::ORGANISATION, ''));
        $this->assertFalse($labels->exists(self::T, 'galaxy', 'x'));
    }
}
