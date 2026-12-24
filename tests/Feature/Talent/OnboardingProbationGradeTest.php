<?php

namespace Tests\Feature\Talent;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\People\DesignationGrades;
use App\Services\People\ProbationNoticePolicy;
use App\Services\Talent\OnboardingJourneyFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsOnboardingWorld;
use Tests\TestCase;

/**
 * Master Setup > Probation and notice, the GRADE level, as the onboarding journey obeys it (the twin of `OnboardingProbationDefaultTest`, which proves the other levels).
 *
 * A journey that names an employee is given the probation length of that person's grade, when the organisation has a rule for it: the grade is the `level` of the person's
 * `org_designation` row read as a step of the organisation's saved grade list. The owner's order (24 Dec 2026): a personal exception, then the department, then the grade, then the
 * category, then the whole organisation. An organisation with no list, or with a list and no rule for a grade, gets exactly what it got before.
 *
 * The world is the onboarding launcher's (organisation 3, the clock frozen at Monday 14 Dec 2026 10:00 UTC). Joining day 5 Jan 2027; every date is worked out by hand where it is used.
 */
class OnboardingProbationGradeTest extends TestCase
{
    use BuildsOnboardingWorld;

    private const JOINING = '2027-01-05';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnboardingWorld();

        Schema::table('tbluser', function (Blueprint $t) {
            $t->unsignedBigInteger('department_id')->nullable();
        });
        Schema::create('org_designation', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('level')->default('');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        DB::table('tbluser')->insert([
            ['id' => 700, 'first_name' => 'Meera', 'last_name' => 'Joshi', 'user_name' => 'meera', 'sub_institute_id' => self::ORG, 'department_id' => 12],   // grade G2
            ['id' => 701, 'first_name' => 'Ravi', 'last_name' => 'Shah', 'user_name' => 'ravi', 'sub_institute_id' => self::ORG, 'department_id' => 13],       // grade G2
            ['id' => 702, 'first_name' => 'Asha', 'last_name' => 'Patel', 'user_name' => 'asha', 'sub_institute_id' => self::ORG, 'department_id' => 12],      // grade G3
            ['id' => 703, 'first_name' => 'Kiran', 'last_name' => 'Rao', 'user_name' => 'kiran', 'sub_institute_id' => self::ORG, 'department_id' => 13],      // no grade
            ['id' => 800, 'first_name' => 'Other', 'last_name' => 'Org', 'user_name' => 'other', 'sub_institute_id' => self::OTHER_ORG, 'department_id' => 12], // grade G2 in organisation 4
        ]);
        DB::table('org_designation')->insert([
            ['user_id' => 700, 'level' => 'G2', 'sub_institute_id' => self::ORG],
            ['user_id' => 701, 'level' => ' g2 ', 'sub_institute_id' => self::ORG],
            ['user_id' => 702, 'level' => 'G3', 'sub_institute_id' => self::ORG],
            ['user_id' => 800, 'level' => 'G2', 'sub_institute_id' => self::OTHER_ORG],
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownOnboardingWorld();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Saves a version the way the Master Setup API does, effective from `$from` (default: the frozen day, 14 Dec 2026). */
    private function policy(string $scope, string $id, ?int $months, int $days = 30, int $tenant = self::ORG, string $from = '2026-12-14'): void
    {
        (new PolicyStore())->append($tenant, ProbationNoticePolicy::AREA, $scope, $id, Version::SET, ['probation_months' => $months, 'notice_days' => $days], $from, $from, null, 1);
    }

    /** "Use the wider one" at one level. */
    private function inherit(string $scope, string $id, int $tenant = self::ORG): void
    {
        (new PolicyStore())->append($tenant, ProbationNoticePolicy::AREA, $scope, $id, Version::INHERIT, null, '2026-12-14', '2026-12-14', null, 1);
    }

    /** The organisation's list of grades G1, G2, G3, saved as the screen saves it. */
    private function gradeList(int $tenant = self::ORG): void
    {
        $clean = (new DesignationGradesArea())->normalise($tenant, ['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']]]);
        (new PolicyStore())->append($tenant, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2020-01-01', '2020-01-01', null, 1);
    }

    /** @param array<string, mixed> $attributes @return array<string, mixed> the journey as stored, dates cut to the day */
    private function journey(array $attributes = [], int $tenant = self::ORG): array
    {
        $made = app(OnboardingJourneyFactory::class)->create($tenant, 1, $attributes + ['candidate_name' => 'Somebody', 'joining_date' => self::JOINING]);
        $row = (array) DB::table('talent_onboarding_journeys')->where('id', $made->id)->first();
        foreach (['joining_date', 'probation_start', 'probation_end'] as $column) {
            $row[$column] = $row[$column] === null ? null : substr((string) $row[$column], 0, 10);
        }

        return $row;
    }

    private function fieldSettingsCategory(): void
    {
        Schema::create('tblcustom_fields', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('table_name');
            $t->string('field_name');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('g2g_custom_field_values', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('field_id');
            $t->string('record_table');
            $t->unsignedBigInteger('record_id');
            $t->text('value')->nullable();
        });
        DB::table('tblcustom_fields')->insert(['id' => 7, 'table_name' => 'tbluser', 'field_name' => 'employee_category', 'status' => 1, 'sub_institute_id' => self::ORG]);
    }

    private function category(int $userId, string $value): void
    {
        DB::table('g2g_custom_field_values')->insert(['sub_institute_id' => self::ORG, 'field_id' => 7, 'record_table' => 'tbluser', 'record_id' => $userId, 'value' => $value]);
    }

    // ── nothing saved: the journey as it always was ──────────────────────────────────────────────────────────────────────────────

    public function test_with_no_grade_list_a_rule_for_a_grade_reaches_nobody_and_the_journey_is_the_organisations(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::GRADE, 'g2', 3);   // a rule that stayed in the table after the list was emptied (or was never made): there is no list

        $this->assertSame('2027-07-04', $this->journey(['employee_id' => 700])['probation_end'], '5 Jan + 6 months is 5 Jul; less a day: 4 Jul. The organisation\'s own length');
    }

    public function test_with_a_list_but_no_rule_for_any_grade_every_journey_is_the_organisations(): void
    {
        $this->gradeList();
        $this->policy(Scope::ORGANISATION, '', 6);

        foreach ([700, 701, 702, 703] as $person) {
            $this->assertSame('2027-07-04', $this->journey(['employee_id' => $person])['probation_end'], "person {$person}");
        }
    }

    public function test_with_a_list_and_no_policy_at_all_the_journey_has_no_probation_dates_exactly_as_before(): void
    {
        $this->gradeList();

        $journey = $this->journey(['employee_id' => 700]);

        $this->assertNull($journey['probation_start']);
        $this->assertNull($journey['probation_end']);
    }

    // ── a rule for a grade ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_of_the_grade_gets_the_grades_length_and_everybody_else_the_organisations(): void
    {
        $this->gradeList();
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::GRADE, 'g2', 3);

        $this->assertSame('2027-04-04', $this->journey(['employee_id' => 700])['probation_end'], 'G2: 5 Jan + 3 months is 5 Apr; less a day: 4 Apr');
        $this->assertSame('2027-04-04', $this->journey(['employee_id' => 701])['probation_end'], 'G2 typed as " g2 ": the same grade');
        $this->assertSame('2027-07-04', $this->journey(['employee_id' => 702])['probation_end'], 'G3 has no rule of its own');
        $this->assertSame('2027-07-04', $this->journey(['employee_id' => 703])['probation_end'], 'a person with no designation row has no grade');
        $this->assertSame('2027-07-04', $this->journey()['probation_end'], 'a candidate with no employee record yet is read at the organisation level');
    }

    public function test_the_start_of_the_probation_is_the_joining_day_whatever_the_level(): void
    {
        $this->gradeList();
        $this->policy(Scope::GRADE, 'g2', 3);

        $journey = $this->journey(['employee_id' => 700]);

        $this->assertSame('2027-01-05', $journey['probation_start']);
        $this->assertSame('2027-04-04', $journey['probation_end']);
    }

    public function test_a_rule_for_a_grade_with_no_length_leaves_the_dates_empty_for_hr_to_type(): void
    {
        $this->gradeList();
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::GRADE, 'g2', null, 45);

        $journey = $this->journey(['employee_id' => 700]);

        $this->assertNull($journey['probation_end'], 'the grade says "no length": HR types the dates, as the owner wrote the rule');
        $this->assertSame('2027-07-04', $this->journey(['employee_id' => 702])['probation_end']);
    }

    public function test_typed_dates_still_win_over_a_rule_for_a_grade(): void
    {
        $this->gradeList();
        $this->policy(Scope::GRADE, 'g2', 3);

        $journey = $this->journey(['employee_id' => 700, 'probation_end' => '2027-03-31']);

        $this->assertSame('2027-03-31', $journey['probation_end']);
        $this->assertNull($journey['probation_start']);
    }

    public function test_flipping_the_grades_length_changes_the_journey(): void
    {
        $this->gradeList();
        $this->policy(Scope::GRADE, 'g2', 3);
        $three = $this->journey(['employee_id' => 700]);
        $this->policy(Scope::GRADE, 'g2', 6);
        $six = $this->journey(['employee_id' => 700]);

        $this->assertSame('2027-04-04', $three['probation_end']);
        $this->assertSame('2027-07-04', $six['probation_end']);
    }

    // ── the order of the levels ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_grade_beats_the_category_and_the_category_still_beats_the_organisation(): void
    {
        $this->gradeList();
        $this->fieldSettingsCategory();
        $this->category(700, 'contract');   // a G2 person on a contract
        $this->category(702, 'contract');   // a G3 person on a contract
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::CATEGORY, 'contract', 2);
        $this->policy(Scope::GRADE, 'g2', 3);

        $this->assertSame('2027-04-04', $this->journey(['employee_id' => 700])['probation_end'], 'G2 and contract: the grade rule (3 months) beats the category rule (2)');
        $this->assertSame('2027-03-04', $this->journey(['employee_id' => 702])['probation_end'], 'G3 and contract: no rule for G3, so the category rule: 5 Jan + 2 months is 5 Mar; less a day: 4 Mar');
        $this->assertSame('2027-07-04', $this->journey(['employee_id' => 703])['probation_end'], 'neither: the organisation');
    }

    public function test_the_department_beats_the_grade_and_a_personal_exception_beats_both(): void
    {
        $this->gradeList();
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::GRADE, 'g2', 3);
        $this->policy(Scope::DEPARTMENT, '12', 4);
        $this->policy(Scope::EMPLOYEE, '701', 1);

        $this->assertSame('2027-05-04', $this->journey(['employee_id' => 700])['probation_end'], 'G2 in department 12: the department (4 months: 5 May, less a day)');
        $this->assertSame('2027-02-04', $this->journey(['employee_id' => 701])['probation_end'], 'G2 with a personal exception of 1 month: 5 Feb, less a day');
        $this->assertSame('2027-05-04', $this->journey(['employee_id' => 702])['probation_end'], 'G3 in department 12: the department');
        $this->assertSame('2027-07-04', $this->journey(['employee_id' => 703])['probation_end'], 'no grade, department 13 has nothing');
    }

    public function test_a_rule_that_says_use_the_wider_one_hands_the_person_on_in_the_same_order(): void
    {
        $this->gradeList();
        $this->fieldSettingsCategory();
        $this->category(700, 'contract');
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::CATEGORY, 'contract', 2);
        $this->policy(Scope::GRADE, 'g2', 3);
        $this->policy(Scope::DEPARTMENT, '12', 4);
        $this->policy(Scope::EMPLOYEE, '700', 1);

        $this->inherit(Scope::EMPLOYEE, '700');
        $this->assertSame('2027-05-04', $this->journey(['employee_id' => 700])['probation_end'], 'the exception steps aside: the department');
        $this->inherit(Scope::DEPARTMENT, '12');
        $this->assertSame('2027-04-04', $this->journey(['employee_id' => 700])['probation_end'], 'the department steps aside: the grade');
        $this->inherit(Scope::GRADE, 'g2');
        $this->assertSame('2027-03-04', $this->journey(['employee_id' => 700])['probation_end'], 'the grade steps aside: the category');
        $this->inherit(Scope::CATEGORY, 'contract');
        $this->assertSame('2027-07-04', $this->journey(['employee_id' => 700])['probation_end'], 'the category steps aside: the organisation');
    }

    // ── a hire from an accepted offer ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_hire_from_an_accepted_offer_uses_the_grade_of_the_person_who_accepted(): void
    {
        $this->gradeList();
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::GRADE, 'g2', 3);
        $offer = $this->onbOffer(['start_date' => '2027-02-01', 'status' => 'sent']);
        $this->onbAcceptance($offer);   // accepted by employee 700, whose grade is G2

        $result = app(OnboardingJourneyFactory::class)->fromHire(self::ORG, $offer, 12);

        $this->assertSame('created', $result['outcome']);
        $row = $this->onbJourneyRows()[0];
        $this->assertSame(700, (int) $row['employee_id']);
        $this->assertSame('2027-02-01', $row['probation_start']);
        $this->assertSame('2027-04-30', $row['probation_end'], '1 Feb 2027 + 3 months is 1 May; less a day: 30 Apr');
    }

    public function test_a_hire_whose_person_has_no_grade_yet_gets_the_organisations_length(): void
    {
        $this->gradeList();
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::GRADE, 'g2', 3);
        $offer = $this->onbOffer(['start_date' => '2027-02-01', 'status' => 'sent']);
        $this->onbAcceptance($offer, ['accepted_employee_id' => 703]);   // a new person nobody has put on a grade yet

        app(OnboardingJourneyFactory::class)->fromHire(self::ORG, $offer, 13);

        $this->assertSame('2027-07-31', $this->onbJourneyRows()[0]['probation_end'], '1 Feb 2027 + 6 months is 1 Aug; less a day: 31 Jul');
    }

    // ── another organisation ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_list_rule_and_person_are_never_used(): void
    {
        $this->gradeList(self::OTHER_ORG);
        $this->policy(Scope::GRADE, 'g2', 24, 30, self::OTHER_ORG);
        $this->policy(Scope::ORGANISATION, '', 6);
        // organisation 3 has no list of its own and no rule for a grade

        $own = $this->journey(['employee_id' => 700]);
        $foreign = $this->journey(['employee_id' => 800]);   // a person of organisation 4 named on organisation 3's journey: nobody here

        $this->assertSame('2027-07-04', $own['probation_end'], 'organisation 3 has no list: person 700 has no grade here, and organisation 4\'s rule is not read');
        $this->assertSame('2027-07-04', $foreign['probation_end']);
    }

    public function test_each_organisation_uses_its_own_list_and_its_own_rule(): void
    {
        $this->gradeList(self::ORG);
        $this->policy(Scope::GRADE, 'g2', 3);
        $this->gradeList(self::OTHER_ORG);
        $this->policy(Scope::GRADE, 'g2', 24, 30, self::OTHER_ORG);

        $this->assertSame('2027-04-04', $this->journey(['employee_id' => 700])['probation_end']);
        $this->assertSame('2029-01-04', $this->journey(['employee_id' => 800, 'candidate_name' => 'Other Org'], self::OTHER_ORG)['probation_end'], '5 Jan 2027 + 24 months is 5 Jan 2029; less a day');
    }

    // ── the reader the registry names ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_reader_is_the_one_that_obeys_the_grade_level_and_the_policy_says_where_it_came_from(): void
    {
        $this->gradeList();
        $this->policy(Scope::GRADE, 'g2', 3);

        $answer = app(ProbationNoticePolicy::class)->forPerson(self::ORG, 700, '2026-12-14');

        $this->assertSame(['probation_months' => 3, 'notice_days' => 30, 'source' => 'grade'], $answer);
        $this->assertSame(ProbationNoticePolicy::defaults(), app(ProbationNoticePolicy::class)->forPerson(self::ORG, 702, '2026-12-14'));
    }
}
