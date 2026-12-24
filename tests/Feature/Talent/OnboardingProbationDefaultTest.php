<?php

namespace Tests\Feature\Talent;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\People\ProbationNoticePolicy;
use App\Services\Talent\OnboardingJourneyFactory;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsOnboardingWorld;
use Tests\TestCase;

/**
 * Master Setup > Probation and notice, as the onboarding journey obeys it: a journey with a joining date and no typed probation end is given the probation start and end of the
 * organisation's policy for that person; typed dates always win; no length means nothing is filled in (the journey as it always was).
 *
 * The world is the onboarding launcher's (`BuildsOnboardingWorld`, organisation 3, the clock frozen at Monday 14 Dec 2026 10:00 UTC), with the real policy table, a department on the
 * employee record and, for the category tests, the Field settings tables the real `DbSubjectFacts` reads. Every date is worked out by hand in the test that uses it.
 */
class OnboardingProbationDefaultTest extends TestCase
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
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        DB::table('tbluser')->insert([
            ['id' => 700, 'first_name' => 'Meera', 'last_name' => 'Joshi', 'user_name' => 'meera', 'sub_institute_id' => self::ORG, 'department_id' => 12],
            ['id' => 701, 'first_name' => 'Ravi', 'last_name' => 'Shah', 'user_name' => 'ravi', 'sub_institute_id' => self::ORG, 'department_id' => 13],
            ['id' => 800, 'first_name' => 'Other', 'last_name' => 'Org', 'user_name' => 'other', 'sub_institute_id' => self::OTHER_ORG, 'department_id' => 12],
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownOnboardingWorld();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Saves a version the way the Master Setup API does, effective from `$from` (default: the frozen day, 14 Dec 2026). */
    private function policy(string $scope, string $id, ?int $months, int $days = 30, string $from = '2026-12-14', int $tenant = self::ORG): void
    {
        (new PolicyStore())->append($tenant, ProbationNoticePolicy::AREA, $scope, $id, Version::SET, ['probation_months' => $months, 'notice_days' => $days], $from, $from, null, 1);
    }

    /** @param array<string, mixed> $attributes @return array<string, mixed> the journey as stored, dates cut to the day */
    private function journey(array $attributes = [], int $tenant = self::ORG): array
    {
        $made = app(OnboardingJourneyFactory::class)->create($tenant, 1, $attributes + ['candidate_name' => 'Meera Joshi', 'joining_date' => self::JOINING]);
        $row = (array) DB::table('talent_onboarding_journeys')->where('id', $made->id)->first();
        foreach (['joining_date', 'probation_start', 'probation_end'] as $column) {
            $row[$column] = $row[$column] === null ? null : substr((string) $row[$column], 0, 10);
        }

        return $row;
    }

    /** The dates of the journey's "Probation Period" step: start, end. @return array{0: ?string, 1: ?string} */
    private function probationStep(int $journeyId): array
    {
        $row = DB::table('talent_onboarding_journey_stages')->where('journey_id', $journeyId)->where('stage_key', 'probation')->first();

        return [$row->start_date === null ? null : substr((string) $row->start_date, 0, 10), $row->end_date === null ? null : substr((string) $row->end_date, 0, 10)];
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

    // ── nothing set: the journey as it always was ────────────────────────────────────────────────────────────────────────────────

    public function test_with_no_policy_saved_the_journey_has_no_probation_dates_exactly_as_before(): void
    {
        $journey = $this->journey();

        $this->assertNull($journey['probation_start']);
        $this->assertNull($journey['probation_end']);
        $this->assertSame([null, null], $this->probationStep((int) $journey['id']));
    }

    public function test_a_policy_with_no_probation_length_fills_nothing(): void
    {
        $this->policy(Scope::ORGANISATION, '', null, 45);

        $journey = $this->journey();

        $this->assertNull($journey['probation_start']);
        $this->assertNull($journey['probation_end']);
    }

    public function test_a_host_without_the_policy_table_makes_the_journey_as_it_always_did(): void
    {
        Schema::drop(PolicyStore::TABLE);

        $journey = $this->journey();

        $this->assertSame(self::JOINING, $journey['joining_date']);
        $this->assertNull($journey['probation_end']);
    }

    public function test_a_policy_table_that_cannot_be_read_does_not_stop_the_hire(): void
    {
        Schema::drop(PolicyStore::TABLE);
        Schema::create(PolicyStore::TABLE, function (Blueprint $t) {
            $t->bigIncrements('id');   // not the real table: its columns are missing, so the read fails
        });

        $journey = $this->journey();

        $this->assertNull($journey['probation_end'], 'the journey is made, with no probation dates');
        $this->assertSame(1, DB::table('talent_onboarding_journeys')->count());
    }

    // ── a length is set ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_organisations_length_fills_the_start_with_the_joining_day_and_the_end_by_hand_worked_dates(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);

        $journey = $this->journey();

        // 5 Jan 2027 + 6 months is 5 Jul 2027; less a day: 4 Jul 2027
        $this->assertSame('2027-01-05', $journey['probation_start']);
        $this->assertSame('2027-07-04', $journey['probation_end']);
    }

    public function test_the_steps_of_the_journey_show_the_filled_probation_and_the_confirmation_starts_when_it_ends(): void
    {
        $this->policy(Scope::ORGANISATION, '', 3);

        $journey = $this->journey();

        // 5 Jan + 3 months is 5 Apr; less a day: 4 Apr
        $this->assertSame(['2027-01-05', '2027-04-04'], $this->probationStep((int) $journey['id']));
        $confirmation = DB::table('talent_onboarding_journey_stages')->where('journey_id', $journey['id'])->where('stage_key', 'confirmation')->first();
        $this->assertSame('2027-04-04', substr((string) $confirmation->start_date, 0, 10));
    }

    public function test_flipping_the_length_changes_the_journey(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6, 30, '2026-12-14');
        $six = $this->journey();
        $this->policy(Scope::ORGANISATION, '', 3, 30, '2026-12-14');
        $three = $this->journey();

        $this->assertSame('2027-07-04', $six['probation_end']);
        $this->assertSame('2027-04-04', $three['probation_end']);
    }

    public function test_a_joining_day_at_the_end_of_a_month_is_clamped_before_the_day_is_taken_off(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);

        // 31 Aug 2026 + 6 months: there is no 31 Feb, so the probation ends on the last day of February 2027
        $this->assertSame('2027-02-28', $this->journey(['joining_date' => '2026-08-31'])['probation_end']);
        // 1 Mar 2027 + 12 months is 1 Mar 2028; less a day, in a leap year: 29 Feb
        $this->policy(Scope::ORGANISATION, '', 12);
        $this->assertSame('2028-02-29', $this->journey(['joining_date' => '2027-03-01'])['probation_end']);
    }

    // ── typed dates always win ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_typed_probation_end_is_never_overwritten_and_nor_is_the_typed_start(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);

        $journey = $this->journey(['probation_start' => '2027-01-10', 'probation_end' => '2027-03-31']);

        $this->assertSame('2027-01-10', $journey['probation_start']);
        $this->assertSame('2027-03-31', $journey['probation_end']);
    }

    public function test_a_typed_end_with_no_typed_start_leaves_the_start_alone_too(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);

        $journey = $this->journey(['probation_end' => '2027-03-31']);

        $this->assertNull($journey['probation_start'], 'HR typed an end only: nothing else is filled in');
        $this->assertSame('2027-03-31', $journey['probation_end']);
    }

    public function test_a_typed_start_is_kept_and_the_end_counts_from_it(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);

        // typed start 1 Feb 2027 + 6 months is 1 Aug; less a day: 31 Jul
        $journey = $this->journey(['probation_start' => '2027-02-01']);

        $this->assertSame('2027-02-01', $journey['probation_start']);
        $this->assertSame('2027-07-31', $journey['probation_end']);
    }

    public function test_with_no_joining_date_nothing_is_filled_even_when_a_length_is_set(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);

        $journey = $this->journey(['joining_date' => null]);

        $this->assertNull($journey['probation_start']);
        $this->assertNull($journey['probation_end']);
    }

    public function test_a_joining_date_that_is_not_a_date_fills_nothing_and_does_not_fail(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);

        $made = app(OnboardingJourneyFactory::class)->withProbationDefault(self::ORG, ['joining_date' => 'not a date']);

        $this->assertSame(['joining_date' => 'not a date'], $made);
    }

    // ── the person the journey is for ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_journey_with_an_employee_uses_that_persons_department_and_one_without_uses_the_organisation(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::DEPARTMENT, '12', 3);

        $inDepartment = $this->journey(['employee_id' => 700]);          // department 12
        $elsewhere = $this->journey(['employee_id' => 701]);              // department 13: nothing of its own
        $nobody = $this->journey();                                       // a candidate with no employee record yet

        $this->assertSame('2027-04-04', $inDepartment['probation_end'], '3 months from 5 Jan, less a day');
        $this->assertSame('2027-07-04', $elsewhere['probation_end'], '6 months');
        $this->assertSame('2027-07-04', $nobody['probation_end'], 'the organisation\'s own length');
    }

    public function test_a_category_gets_its_own_length_from_the_field_settings_answer(): void
    {
        $this->fieldSettingsCategory();
        $this->category(700, 'contract');
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::CATEGORY, 'contract', 2);

        $contract = $this->journey(['employee_id' => 700]);
        $others = $this->journey(['employee_id' => 701]);

        $this->assertSame('2027-03-04', $contract['probation_end'], '5 Jan + 2 months is 5 Mar; less a day: 4 Mar');
        $this->assertSame('2027-07-04', $others['probation_end']);
    }

    public function test_a_person_exception_beats_the_category_and_the_department(): void
    {
        $this->fieldSettingsCategory();
        $this->category(700, 'contract');
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::CATEGORY, 'contract', 2);
        $this->policy(Scope::DEPARTMENT, '12', 3);
        $this->policy(Scope::EMPLOYEE, '700', 1);

        // 5 Jan + 1 month is 5 Feb; less a day: 4 Feb
        $this->assertSame('2027-02-04', $this->journey(['employee_id' => 700])['probation_end']);
    }

    public function test_another_organisations_policy_and_person_are_never_used(): void
    {
        $this->policy(Scope::ORGANISATION, '', 24, 30, '2026-12-14', self::OTHER_ORG);
        $this->policy(Scope::DEPARTMENT, '12', 24, 30, '2026-12-14', self::OTHER_ORG);
        $this->policy(Scope::ORGANISATION, '', 6);

        $ownPerson = $this->journey(['employee_id' => 700]);
        $foreignPerson = $this->journey(['employee_id' => 800]);   // a person of organisation 4 named on organisation 3's journey: nobody here
        $otherOrg = $this->journey(['candidate_name' => 'Somebody Else'], self::OTHER_ORG);

        $this->assertSame('2027-07-04', $ownPerson['probation_end']);
        $this->assertSame('2027-07-04', $foreignPerson['probation_end'], 'the organisation\'s own length, never organisation 4\'s');
        $this->assertSame('2029-01-04', $otherOrg['probation_end'], 'organisation 4 has its own: 24 months from 5 Jan 2027 is 5 Jan 2029; less a day');
    }

    // ── effective dating: the policy of the day the journey is made ───────────────────────────────────────────────────────────────

    public function test_a_change_from_1_april_does_not_alter_a_journey_made_in_march(): void
    {
        $this->policy(Scope::ORGANISATION, '', 3, 30, '2027-03-01');
        $this->policy(Scope::ORGANISATION, '', 6, 30, '2027-04-01');

        // Both journeys join on 3 May 2027. The one made on 15 Mar follows the March policy (3 months: 3 Aug, less a day: 2 Aug); the one made on 2 Apr the April one (6 months: 3 Nov, less a day: 2 Nov).
        Carbon::setTestNow(Carbon::parse('2027-03-15 10:00:00', 'UTC'));
        $madeInMarch = $this->journey(['joining_date' => '2027-05-03']);
        Carbon::setTestNow(Carbon::parse('2027-04-02 10:00:00', 'UTC'));
        $madeInApril = $this->journey(['joining_date' => '2027-05-03']);

        $this->assertSame('2027-08-02', $madeInMarch['probation_end']);
        $this->assertSame('2027-11-02', $madeInApril['probation_end']);
    }

    public function test_before_the_first_version_starts_the_journey_gets_no_probation_dates(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6, 30, '2027-02-01');   // starts in February; today is 14 Dec 2026

        $this->assertNull($this->journey()['probation_end']);
    }

    // ── through the hire path ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_hire_from_an_accepted_offer_gets_its_probation_from_the_policy_of_the_person_hired(): void
    {
        $this->policy(Scope::ORGANISATION, '', 6);
        $this->policy(Scope::DEPARTMENT, '12', 4);
        $offer = $this->onbOffer(['start_date' => '2027-02-01', 'status' => 'sent']);
        $this->onbAcceptance($offer);   // accepted by employee 700, department 12

        $result = app(OnboardingJourneyFactory::class)->fromHire(self::ORG, $offer, 12);

        $this->assertSame('created', $result['outcome']);
        $row = $this->onbJourneyRows()[0];
        $this->assertSame(700, (int) $row['employee_id']);
        // 1 Feb 2027 + 4 months is 1 Jun; less a day: 31 May
        $this->assertSame('2027-02-01', $row['probation_start']);
        $this->assertSame('2027-05-31', $row['probation_end']);
    }

    public function test_the_reader_the_registry_names_is_the_one_the_factory_runs(): void
    {
        $this->assertTrue(method_exists(OnboardingJourneyFactory::class, 'withProbationDefault'));
        $this->policy(Scope::ORGANISATION, '', 6);

        $filled = app(OnboardingJourneyFactory::class)->withProbationDefault(self::ORG, ['joining_date' => self::JOINING, 'employee_id' => 700]);

        $this->assertSame(['joining_date' => self::JOINING, 'employee_id' => 700, 'probation_start' => '2027-01-05', 'probation_end' => '2027-07-04'], $filled);
    }
}
