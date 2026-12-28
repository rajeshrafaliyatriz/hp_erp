<?php

namespace Tests\Feature\Talent;

use App\Models\Onboarding\OnboardingJourney;
use App\Services\Talent\OnboardingJourneyFactory;
use App\Services\Talent\OnboardingTaskLinker;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * D1 (finish run of 24 Dec 2026, track BE-7): WHO OWNS EACH ONBOARDING TASK.
 *
 * Until now every task was seeded with `owner_id = NULL` ("HR completes every task"). Now the journey factory asks OnboardingTaskLinker, right after the journey is committed:
 *
 *   an IT task                           -> the head of the organisation's IT department (the WORD "IT" or the words "Information Technology" in the department's name)
 *   a task for the new person's manager  -> the employee's reporting manager, else the journey's own manager
 *   every other task                     -> the HR person who started the journey
 *   nobody can be found                  -> it stays NULL, as it was
 *
 * and a person counts only when they are an ACTIVE member of THIS organisation. Hand-built world (Finish7World): the real journey, task and event-store migrations, a full `tbluser`, and the real
 * migration of this feature.
 *
 * The template's order: payroll 0-3 (Finance), IT 4-7, compliance 8-10 (HR), benefits 11-12 (HR), learning 13-14 (Manager).
 */
class Finish7OnboardingTaskOwnersTest extends TestCase
{
    use Finish7World;

    private const IT = [4, 5, 6, 7];

    private const MANAGER = [13, 14];

    private const HR_KIND = [0, 1, 2, 3, 8, 9, 10, 11, 12];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFinish7World();
    }

    protected function tearDown(): void
    {
        $this->tearDownFinish7World();
        parent::tearDown();
    }

    /** A journey of ORG made through the real factory, as a person (HR by default) or the system (null) starts it. @param array<string, mixed> $over */
    private function journey(array $over = [], ?int $actor = self::HR): OnboardingJourney
    {
        return app(OnboardingJourneyFactory::class)->create(self::ORG, $actor, $over + [
            'candidate_name' => 'Meera Joshi', 'employee_id' => self::EMPLOYEE, 'manager_id' => self::OFFER_MANAGER, 'position' => 'Senior Accountant', 'joining_date' => '2027-01-05',
        ]);
    }

    /** @return list<?int> the owner of each task, in template order */
    private function owners(OnboardingJourney $journey): array
    {
        return array_map(fn ($task) => $task->owner_id === null ? null : (int) $task->owner_id, $this->finish7Tasks((int) $journey->id));
    }

    /** @param list<int> $indexes @return list<?int> */
    private function ownersAt(OnboardingJourney $journey, array $indexes): array
    {
        $all = $this->owners($journey);

        return array_values(array_unique(array_map(fn ($i) => $all[$i], $indexes), SORT_REGULAR));
    }

    // ── the kind of a task ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_label_decides_the_kind_and_the_category_only_when_there_is_no_label(): void
    {
        $this->assertSame('it', OnboardingTaskLinker::kindOf('IT', 'it'));
        $this->assertSame('it', OnboardingTaskLinker::kindOf('IT Helpdesk', 'documents'));
        $this->assertSame('it', OnboardingTaskLinker::kindOf('Information Technology', null));
        $this->assertSame('manager', OnboardingTaskLinker::kindOf('Manager', 'learning'));
        $this->assertSame('manager', OnboardingTaskLinker::kindOf('Reporting manager', null));
        $this->assertSame('hr', OnboardingTaskLinker::kindOf('Finance', 'payroll'));
        $this->assertSame('hr', OnboardingTaskLinker::kindOf('HR', 'compliance'));
        // a label that names another team is that team's, whatever the category says
        $this->assertSame('hr', OnboardingTaskLinker::kindOf('Finance', 'it'));
        // no label: the category speaks, and only the IT workstream is not HR's
        $this->assertSame('it', OnboardingTaskLinker::kindOf(null, 'it'));
        $this->assertSame('it', OnboardingTaskLinker::kindOf('  ', 'IT'));
        $this->assertSame('hr', OnboardingTaskLinker::kindOf(null, 'learning'));
        $this->assertSame('hr', OnboardingTaskLinker::kindOf(null, null));
    }

    public function test_the_fifteen_template_tasks_are_four_for_it_two_for_the_manager_and_nine_for_hr(): void
    {
        $kinds = array_map(fn ($task) => OnboardingTaskLinker::kindOf($task['owner_label'], $task['category']), OnboardingTaskLinker::ONBOARDING_TASK_TEMPLATE);

        $this->assertSame(array_merge(array_fill(0, 4, 'hr'), array_fill(0, 4, 'it'), array_fill(0, 5, 'hr'), array_fill(0, 2, 'manager')), $kinds);
    }

    public function test_the_word_it_is_found_in_a_department_name_and_the_letters_are_not(): void
    {
        foreach (['IT', 'it', 'IT Department', 'IT & Systems', 'Information Technology', 'information  technology', 'I.T. Support', 'Corporate IT'] as $name) {
            $this->assertTrue(OnboardingTaskLinker::isItName($name), $name);
        }
        foreach (['Facilities', 'Quality', 'Visit Desk', 'Digital Marketing', 'Audit', 'Human Resources', 'Finance', '', null] as $name) {
            $this->assertFalse(OnboardingTaskLinker::isItName($name), (string) $name);
        }
    }

    // ── IT ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_it_task_goes_to_the_head_of_the_it_department_and_not_to_the_head_of_facilities(): void
    {
        $this->finish7Department('Facilities', self::OTHER_HEAD);
        $this->finish7Department('IT', self::IT_HEAD);

        $journey = $this->journey();

        $this->assertSame([self::IT_HEAD], $this->ownersAt($journey, self::IT));
        $owners = $this->owners($journey);
        $this->assertNotContains(self::OTHER_HEAD, $owners, 'the head of Facilities is not the head of IT');
    }

    public function test_the_it_department_is_found_by_its_long_name_in_any_case(): void
    {
        $this->finish7Department('information technology', self::IT_HEAD);

        $this->assertSame([self::IT_HEAD], $this->ownersAt($this->journey(), self::IT));
    }

    public function test_the_plain_it_name_wins_over_a_longer_one_and_a_department_passed_over_hands_on_to_the_next(): void
    {
        $inactive = $this->finish7User(912, 'Idris', ['status' => 0]);
        $this->finish7Department('IT Support', self::OTHER_HEAD);   // matches, but a longer name than "IT"
        $this->finish7Department('IT', $inactive);                  // the plain name, but its head is switched off: passed over
        $this->finish7Department('Information Technology', self::IT_HEAD, ['deleted_at' => self::NOW]);   // deleted: does not count
        $this->finish7Department('IT Operations', self::REPORTING, ['status' => 0]);                       // switched off: does not count

        $this->assertSame([self::OTHER_HEAD], $this->ownersAt($this->journey(), self::IT), 'the only IT department with an active head');

        $this->finish7Department('IT Department', self::IT_HEAD);   // a plain name with an active head: now it is the first choice
        $second = $this->journey(['employee_id' => null, 'candidate_name' => 'Second Person']);
        $this->assertSame([self::IT_HEAD], $this->ownersAt($second, self::IT));
    }

    public function test_an_organisation_without_an_it_department_leaves_the_it_tasks_unowned(): void
    {
        $this->finish7Department('Facilities', self::OTHER_HEAD);
        $this->finish7Department('Finance', self::HR);

        $this->assertSame([null], $this->ownersAt($this->journey(), self::IT));
    }

    public function test_the_it_department_of_another_organisation_is_not_this_ones(): void
    {
        $theirHead = $this->finish7User(950, 'Other', ['sub_institute_id' => self::OTHER_ORG]);
        $this->finish7Department('IT', $theirHead, ['sub_institute_id' => self::OTHER_ORG]);
        $this->finish7Department('IT', self::IT_HEAD);   // this organisation's own

        $this->assertSame([self::IT_HEAD], $this->ownersAt($this->journey(), self::IT));
    }

    public function test_a_head_who_belongs_to_another_organisation_is_never_given_the_task(): void
    {
        $stranger = $this->finish7User(951, 'Stranger', ['sub_institute_id' => self::OTHER_ORG]);
        $this->finish7Department('IT', $stranger);   // a department of ORG whose head row is another organisation's person

        $this->assertSame([null], $this->ownersAt($this->journey(), self::IT));
    }

    // ── the new person's manager ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_manager_tasks_go_to_the_employees_reporting_manager_before_the_journeys_own_manager(): void
    {
        $journey = $this->journey();   // employee 700 reports to REPORTING; the journey's manager is OFFER_MANAGER

        $this->assertSame([self::REPORTING], $this->ownersAt($journey, self::MANAGER));
    }

    public function test_without_an_employee_record_the_manager_tasks_go_to_the_journeys_own_manager(): void
    {
        $journey = $this->journey(['employee_id' => null]);

        $this->assertSame([self::OFFER_MANAGER], $this->ownersAt($journey, self::MANAGER));
    }

    public function test_a_reporting_manager_who_left_hands_the_task_on_to_the_journeys_manager_and_nobody_active_leaves_it_unowned(): void
    {
        DB::table('tbluser')->where('id', self::REPORTING)->update(['status' => 0]);
        $this->assertSame([self::OFFER_MANAGER], $this->ownersAt($this->journey(), self::MANAGER), 'switched off: the next candidate');

        DB::table('tbluser')->where('id', self::OFFER_MANAGER)->update(['deleted_at' => self::NOW]);
        $second = $this->journey(['employee_id' => null, 'candidate_name' => 'Second Person']);
        $this->assertSame([null], $this->ownersAt($second, self::MANAGER), 'deleted: nobody');
    }

    public function test_a_manager_of_another_organisation_is_never_given_the_task(): void
    {
        $stranger = $this->finish7User(952, 'Stranger', ['sub_institute_id' => self::OTHER_ORG]);
        DB::table('tbluser')->where('id', self::EMPLOYEE)->update(['reporting_manager_id' => $stranger]);

        $this->assertSame([self::OFFER_MANAGER], $this->ownersAt($this->journey(), self::MANAGER));
    }

    // ── every other task: HR ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_other_task_goes_to_the_hr_person_who_started_the_journey(): void
    {
        $journey = $this->journey();

        $this->assertSame([self::HR], $this->ownersAt($journey, self::HR_KIND));
        $this->assertSame(self::HR, (int) $journey->created_by);
    }

    public function test_a_journey_started_by_the_system_with_no_offer_behind_it_leaves_its_hr_tasks_unowned(): void
    {
        $this->finish7Department('IT', self::IT_HEAD);
        $journey = $this->journey([], null);   // the reactor passes no actor

        $this->assertSame([null], $this->ownersAt($journey, self::HR_KIND));
        // the other two kinds do not depend on the starter
        $this->assertSame([self::IT_HEAD], $this->ownersAt($journey, self::IT));
        $this->assertSame([self::REPORTING], $this->ownersAt($journey, self::MANAGER));
    }

    public function test_a_journey_started_by_the_system_gives_its_hr_tasks_to_the_hr_person_who_made_the_offer(): void
    {
        $offer = $this->onbOffer(['created_by' => self::HR]);
        $journey = $this->journey(['offer_id' => $offer], null);   // the reactor passes no actor

        $this->assertNull($journey->created_by);   // the journey still says that nobody pressed a button
        $this->assertSame([self::HR], $this->ownersAt($journey, self::HR_KIND));
    }

    public function test_the_person_who_started_the_journey_comes_before_the_one_who_made_the_offer(): void
    {
        $offer = $this->onbOffer(['created_by' => self::REPORTING]);   // another active person of the organisation

        $this->assertSame([self::HR], $this->ownersAt($this->journey(['offer_id' => $offer]), self::HR_KIND));
    }

    public function test_an_offer_maker_who_left_or_belongs_elsewhere_is_not_given_the_hr_tasks(): void
    {
        // the maker is no longer active: the next candidate would be nobody, so the tasks stay unowned
        $left = $this->onbOffer(['created_by' => self::HR]);
        DB::table('tbluser')->where('id', self::HR)->update(['status' => 0]);
        $this->assertSame([null], $this->ownersAt($this->journey(['offer_id' => $left], null), self::HR_KIND));

        // an offer row of ANOTHER organisation is not this organisation's offer, whoever made it
        DB::table('tbluser')->where('id', self::HR)->update(['status' => 1]);
        $foreign = $this->onbOffer(['created_by' => self::HR], self::OTHER_ORG);
        $this->assertSame([null], $this->ownersAt($this->journey(['offer_id' => $foreign], null), self::HR_KIND));
    }

    public function test_an_hr_starter_who_is_not_an_active_member_is_not_given_the_tasks(): void
    {
        DB::table('tbluser')->where('id', self::HR)->update(['status' => 0]);

        $this->assertSame([null], $this->ownersAt($this->journey(), self::HR_KIND));
    }

    // ── the whole checklist ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_journey_gets_all_three_kinds_of_owner_and_keeps_its_labels_and_dates(): void
    {
        $this->finish7Department('IT', self::IT_HEAD);

        $journey = $this->journey();
        $tasks = $this->finish7Tasks((int) $journey->id);

        $this->assertCount(15, $tasks);
        $expected = [];
        foreach (range(0, 14) as $i) {
            $expected[$i] = in_array($i, self::IT, true) ? self::IT_HEAD : (in_array($i, self::MANAGER, true) ? self::REPORTING : self::HR);
        }
        $this->assertSame($expected, $this->owners($journey));
        // what the template says is untouched: the label of every task (the owner_label still says which team is accountable) and the due dates
        $this->assertSame(['Finance', 'Finance', 'Finance', 'Finance', 'IT', 'IT', 'IT', 'IT', 'HR', 'HR', 'HR', 'HR', 'HR', 'Manager', 'Manager'], array_map(fn ($t) => $t->owner_label, $tasks));
        $this->assertSame('2026-12-31', substr((string) $tasks[0]->due_date, 0, 10));
        $this->assertSame('2027-01-05', substr((string) $tasks[7]->due_date, 0, 10));
    }

    public function test_a_journey_with_no_stages_has_no_tasks_and_nothing_is_linked(): void
    {
        $journey = $this->journey(['seed_stages' => false]);

        $this->assertSame([], $this->finish7Tasks((int) $journey->id));
        $this->assertSame(0, DB::table('task')->count());
    }
}
