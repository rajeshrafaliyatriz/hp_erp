<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Leave\LeaveAnalyticsService;
use App\Services\Leave\Policy\AccrualPolicy;
use App\Services\Leave\Policy\LeaveAccrual;
use App\Services\Leave\Policy\LeaveBalance;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use App\Services\Leave\Policy\LeaveLedger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The balance facade: what a person's leave balance is, recomputed on read from the policy versions, the opening balance and their leave. The world is `BuildsLeaveEngineWorld`'s standard
 * one with the engine turned on today (2027-06-10), so everyone starts with the opening balance worked out in `LeaveEngineSwitchTest`:
 *
 *   Asha   Casual 10, Earned 17      Bala   Casual 12, Earned 15      Chitra   Casual 10, Earned 15
 *
 * Casual Leave arrives once a year (12 days, expires at the year end); Earned Leave arrives on the 1st of every month (2 days, keeps adding up to 30). No grant is made on or before the day
 * the engine was turned on (the opening already has it), so the first Earned grant is 1 July.
 */
class LeaveBalanceTest extends TestCase
{
    use BuildsLeaveEngineWorld;

    private LeaveBalance $balance;

    private Version $v1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeaveEngineWorld();
        $this->standardWorld();
        $this->v1 = $this->standardPolicy();
        LeaveEngineSwitch::turnOn(self::T, self::TODAY, 77, self::TODAY);
        $this->balance = new LeaveBalance();
    }

    protected function tearDown(): void
    {
        $this->tearDownLeaveEngineWorld();
        parent::tearDown();
    }

    /** One leave type's row of one person's answer. @param array<string, mixed> $answer @return array<string, mixed> */
    private function row(array $answer, int $type): array
    {
        foreach ($answer['leave_types'] as $row) {
            if ($row['leave_type_id'] === $type) {
                return $row;
            }
        }
        $this->fail("no row for leave type $type");
    }

    /** @return array<string, float> the figures of a row, to compare in one assertion */
    private function figures(array $row): array
    {
        return array_intersect_key($row, array_flip(['entitlement_to_date', 'carried_in', 'expired_so_far', 'opening', 'used', 'pending', 'balance']));
    }

    private function balanceOf(int $user, int $type, string $asOf): float
    {
        return $this->row($this->balance->forUser(self::T, $user, $asOf), $type)['balance'];
    }

    // ── the day it is turned on, and after ────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_balance_on_the_day_the_engine_is_turned_on_is_the_opening(): void
    {
        $a = $this->balance->forUser(self::T, self::ASHA, self::TODAY);

        $this->assertSame(self::TODAY, $a['as_of']);
        $this->assertSame(['start' => '2027-04-01', 'end' => '2028-03-31'], $a['leave_year']);
        $this->assertSame(['source' => 'organisation', 'version' => 1, 'version_id' => $this->v1->id], $a['policy']);
        $this->assertSame([self::CASUAL, self::EARNED], array_column($a['leave_types'], 'leave_type_id'), 'in leave type order; Sick Leave has no rule so it is not here');
        $this->assertSame(['Casual Leave', 'Earned Leave'], array_column($a['leave_types'], 'leave_type'));

        $this->assertSame([
            'entitlement_to_date' => 0.0, 'carried_in' => 0.0, 'expired_so_far' => 0.0, 'opening' => 10.0, 'used' => 0.0, 'pending' => 0.0, 'balance' => 10.0,
        ], $this->figures($this->row($a, self::CASUAL)));
        $this->assertSame([
            'entitlement_to_date' => 0.0, 'carried_in' => 0.0, 'expired_so_far' => 0.0, 'opening' => 17.0, 'used' => 0.0, 'pending' => 0.0, 'balance' => 17.0,
        ], $this->figures($this->row($a, self::EARNED)));

        $all = $this->balance->forMany(self::T, [self::ASHA, self::BALA, self::CHITRA], self::TODAY);
        foreach ([self::ASHA => [10.0, 17.0], self::BALA => [12.0, 15.0], self::CHITRA => [10.0, 15.0]] as $user => [$casual, $earned]) {
            $this->assertSame($casual, $this->row($all[$user], self::CASUAL)['balance'], "user $user casual");
            $this->assertSame($earned, $this->row($all[$user], self::EARNED)['balance'], "user $user earned");
        }
    }

    public function test_a_month_later_a_monthly_policy_has_added_its_grant_to_the_opening(): void
    {
        $this->assertSame(15.0, $this->balanceOf(self::BALA, self::EARNED, '2027-06-30'), 'nothing arrives before the 1st');

        $july = $this->row($this->balance->forUser(self::T, self::BALA, '2027-07-01'), self::EARNED);
        $this->assertSame(['entitlement_to_date' => 2.0, 'carried_in' => 0.0, 'expired_so_far' => 0.0, 'opening' => 15.0, 'used' => 0.0, 'pending' => 0.0, 'balance' => 17.0], $this->figures($july), 'a grant dated the day is in that day\'s balance');

        $this->assertSame(19.0, $this->balanceOf(self::BALA, self::EARNED, '2027-08-01'));
        $this->assertSame(12.0, $this->balanceOf(self::BALA, self::CASUAL, '2027-08-01'), 'a yearly policy adds nothing in between');
    }

    public function test_the_next_leave_year_carries_what_the_policy_carries_and_forgets_the_opening(): void
    {
        $b = $this->balance->forUser(self::T, self::BALA, '2028-04-01');

        $this->assertSame(['start' => '2028-04-01', 'end' => '2029-03-31'], $b['leave_year']);
        // Earned: 15 + 2 a month from July is 29 on 1 January, 30 on 1 February (the ceiling clips the second day), none on 1 March; keeps adding, so 30 carries in, and the ceiling stops a new grant.
        $this->assertSame(['entitlement_to_date' => 0.0, 'carried_in' => 30.0, 'expired_so_far' => 0.0, 'opening' => 0.0, 'used' => 0.0, 'pending' => 0.0, 'balance' => 30.0], $this->figures($this->row($b, self::EARNED)));
        // Casual: 12 expires on 31 March, 12 more arrive on 1 April.
        $this->assertSame(['entitlement_to_date' => 12.0, 'carried_in' => 0.0, 'expired_so_far' => 0.0, 'opening' => 0.0, 'used' => 0.0, 'pending' => 0.0, 'balance' => 12.0], $this->figures($this->row($b, self::CASUAL)));
        $this->assertSame(30.0, $this->balanceOf(self::BALA, self::EARNED, '2028-03-31'));
    }

    public function test_the_facade_is_the_accrual_function_applied_to_the_persons_own_facts(): void
    {
        $rules = $this->v1->payload['leave_types'][self::EARNED];
        $direct = LeaveAccrual::compute(AccrualPolicy::fromRules($rules), '2025-06-01', null, [['date' => '2027-07-06', 'hundredths' => 150]], '2027-07-20', 4, ['date' => self::TODAY, 'opening_hundredths' => 1500]);
        $this->leave(self::T, self::BALA, self::EARNED, '2027-07-06', '2027-07-06', 1.5);

        $row = $this->row($this->balance->forUser(self::T, self::BALA, '2027-07-20'), self::EARNED);

        $this->assertSame(1500 + 200 - 150, $direct['balance']);
        $this->assertEquals($direct['balance'] / 100, $row['balance']);
        $this->assertEquals($direct['entitlement_to_date'] / 100, $row['entitlement_to_date']);
        $this->assertEquals($direct['used'] / 100, $row['used']);
    }

    // ── what reduces a balance ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_pending_leave_reserves_days_and_approved_leave_uses_them_each_from_its_own_day(): void
    {
        // Asha's 1 pending Earned day is for 25 June.
        $this->assertSame(17.0, $this->balanceOf(self::ASHA, self::EARNED, '2027-06-24'));
        $on = $this->row($this->balance->forUser(self::T, self::ASHA, '2027-06-25'), self::EARNED);
        $this->assertSame(['entitlement_to_date' => 0.0, 'carried_in' => 0.0, 'expired_so_far' => 0.0, 'opening' => 17.0, 'used' => 0.0, 'pending' => 1.0, 'balance' => 16.0], $this->figures($on));

        // When it is approved it is used, not pending, and the balance does not move.
        DB::table('hrms_emp_leaves')->where('user_id', self::ASHA)->where('status', 'pending')->update(['status' => 'approved']);
        $approved = $this->row($this->balance->forUser(self::T, self::ASHA, '2027-06-25'), self::EARNED);
        $this->assertSame([1.0, 0.0, 16.0], [$approved['used'], $approved['pending'], $approved['balance']]);

        // Chitra's 2 approved Casual days are for 20 June; Bala takes a day and a half.
        $this->assertSame(10.0, $this->balanceOf(self::CHITRA, self::CASUAL, '2027-06-19'));
        $this->assertSame(8.0, $this->balanceOf(self::CHITRA, self::CASUAL, '2027-06-20'));
        $this->leave(self::T, self::BALA, self::EARNED, '2027-06-27', '2027-06-27', 1.5);
        $this->assertSame(13.5, $this->balanceOf(self::BALA, self::EARNED, '2027-06-30'));
    }

    public function test_leave_without_pay_rejected_cancelled_sent_back_and_deleted_leave_reduce_nothing(): void
    {
        // Asha's approved_lwp Casual day (16 June), Bala's rejected Earned days (15-16 June), Chitra's deleted Earned days (18 June), and two more kinds of leave that never took a day.
        $this->leave(self::T, self::BALA, self::CASUAL, '2027-06-12', '2027-06-12', 1.0, 'cancelled');
        $this->leave(self::T, self::BALA, self::CASUAL, '2027-06-13', '2027-06-13', 1.0, 'sent_back');

        $all = $this->balance->forMany(self::T, [self::ASHA, self::BALA, self::CHITRA], '2027-06-30');

        $this->assertSame(10.0, $this->row($all[self::ASHA], self::CASUAL)['balance']);
        $this->assertSame(12.0, $this->row($all[self::BALA], self::CASUAL)['balance']);
        $this->assertSame(15.0, $this->row($all[self::BALA], self::EARNED)['balance']);
        $this->assertSame(15.0, $this->row($all[self::CHITRA], self::EARNED)['balance']);
        foreach ([[self::ASHA, self::CASUAL], [self::BALA, self::CASUAL], [self::BALA, self::EARNED], [self::CHITRA, self::EARNED]] as [$user, $type]) {
            $row = $this->row($all[$user], $type);
            $this->assertSame([0.0, 0.0], [$row['used'], $row['pending']], "user $user type $type");
        }
    }

    public function test_leave_booked_before_the_engine_was_turned_on_is_counted_once_not_twice(): void
    {
        // On the old screens Chitra has 8 Casual days left (2 are booked for 20 June) and Asha 16 Earned (1 is pending for 25 June). By the end of June the engine says the same.
        $old = $this->oldBalances(self::CHITRA);
        $this->assertSame(8.0, $old['Casual Leave']);
        $this->assertSame(8.0, $this->balanceOf(self::CHITRA, self::CASUAL, '2027-06-30'));
        $this->assertSame(16.0, $this->oldBalances(self::ASHA)['Earned Leave']);
        $this->assertSame(16.0, $this->balanceOf(self::ASHA, self::EARNED, '2027-06-30'));
    }

    /** @return array<string, float> leave type name => remaining on the old screens */
    private function oldBalances(int $user): array
    {
        $out = [];
        foreach ((new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, $user)['leave_types'] as $row) {
            $out[$row['leave_type']] = $row['remaining'];
        }

        return $out;
    }

    public function test_a_request_without_chargeable_days_is_counted_by_the_old_calendar_rule(): void
    {
        $this->leave(self::T, self::BALA, self::EARNED, '2027-06-22', '2027-06-24', null);

        $this->assertSame(3.0, (new LeaveAnalyticsService())->requestDays('2027-06-22', '2027-06-24', '1', null));
        $row = $this->row($this->balance->forUser(self::T, self::BALA, '2027-06-30'), self::EARNED);
        $this->assertSame([3.0, 12.0], [$row['used'], $row['balance']]);
    }

    // ── a policy that changes ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_policy_changed_for_a_future_date_leaves_everything_already_granted_untouched(): void
    {
        $ids = [self::ASHA, self::BALA, self::CHITRA];
        $before = $this->balance->forMany(self::T, $ids, '2027-07-31');

        $rules = $this->standardRules();
        $rules[self::EARNED]['amount'] = 3;
        $v2 = $this->savePolicy($rules, '2027-08-01');

        $after = $this->balance->forMany(self::T, $ids, '2027-07-31');
        $this->assertSame($before, $after, 'the same day asked before and after the change saved for 1 August: not one number differs');
        $this->assertSame(1, $after[self::BALA]['policy']['version']);
        $this->assertSame(2.0, $this->row($after[self::BALA], self::EARNED)['entitlement_to_date'], '1 July\'s grant is still 2 days');
        $this->assertSame(17.0, $this->row($after[self::BALA], self::EARNED)['balance']);

        // From the day it starts the new amount is what arrives: 15 + 2 (July) + 3 (August) and 3 more in September.
        $aug = $this->balance->forUser(self::T, self::BALA, '2027-08-01');
        $this->assertSame(['source' => 'organisation', 'version' => 2, 'version_id' => $v2->id], $aug['policy']);
        $this->assertSame([5.0, 20.0], [$this->row($aug, self::EARNED)['entitlement_to_date'], $this->row($aug, self::EARNED)['balance']]);
        $this->assertSame(23.0, $this->balanceOf(self::BALA, self::EARNED, '2027-09-01'));
        $this->assertSame(12.0, $this->balanceOf(self::BALA, self::CASUAL, '2027-09-01'), 'a leave type the change did not touch is as it was');
    }

    public function test_a_departments_own_policy_changes_only_that_departments_balances_and_a_leave_type_it_leaves_out_is_not_in_the_answer(): void
    {
        // Department 5 (Asha, Bala) gets its own policy from 1 September: Earned Leave 5 a month and nothing about Casual Leave.
        $dept = $this->savePolicy([self::EARNED => $this->rules(['arrives' => 'monthly', 'amount' => 5, 'unused' => 'keep_adding', 'max_balance' => 30, 'runs_out' => 'unpaid_extra'])], '2027-09-01', Scope::DEPARTMENT, '5');
        $ids = [self::ASHA, self::BALA, self::CHITRA];

        $aug = $this->balance->forMany(self::T, $ids, '2027-08-31');
        $this->assertSame('organisation', $aug[self::ASHA]['policy']['source']);
        $this->assertSame([self::CASUAL, self::EARNED], array_column($aug[self::ASHA]['leave_types'], 'leave_type_id'));
        $this->assertSame([20.0, 19.0, 19.0], [$this->balanceOf(self::ASHA, self::EARNED, '2027-08-31'), $this->balanceOf(self::BALA, self::EARNED, '2027-08-31'), $this->balanceOf(self::CHITRA, self::EARNED, '2027-08-31')], '17 + 2 + 2 - 1 pending; 15 + 4; 15 + 4');

        $sep = $this->balance->forMany(self::T, $ids, '2027-09-01');
        $this->assertSame(['source' => 'department', 'version' => 1, 'version_id' => $dept->id], $sep[self::ASHA]['policy']);
        $this->assertSame('department', $sep[self::BALA]['policy']['source']);
        $this->assertSame('organisation', $sep[self::CHITRA]['policy']['source'], 'department 6 is not affected');
        $this->assertSame([self::EARNED], array_column($sep[self::ASHA]['leave_types'], 'leave_type_id'), 'the department\'s policy has no rule for Casual Leave: it is not in the answer, the old numbers stay');
        $this->assertSame([self::CASUAL, self::EARNED], array_column($sep[self::CHITRA]['leave_types'], 'leave_type_id'));
        // 2 in July and August as before, 5 in September for people of department 5; the pending day is still taken.
        $this->assertSame([25.0, 24.0, 21.0], [$this->row($sep[self::ASHA], self::EARNED)['balance'], $this->row($sep[self::BALA], self::EARNED)['balance'], $this->row($sep[self::CHITRA], self::EARNED)['balance']]);
    }

    public function test_the_timeline_built_for_everyone_at_once_is_the_resolvers_own_for_each_person(): void
    {
        $rules = $this->standardRules();
        $rules[self::EARNED]['amount'] = 3;
        $this->savePolicy($rules, '2027-08-01');
        $this->savePolicy([self::EARNED => $this->rules(['arrives' => 'monthly', 'amount' => 5])], '2027-09-01', Scope::DEPARTMENT, '5');
        $this->savePolicy([self::EARNED => $this->rules(['arrives' => 'monthly', 'amount' => 1])], '2027-07-15', Scope::EMPLOYEE, (string) self::CHITRA);

        $method = new \ReflectionMethod(LeaveBalance::class, 'timelines');
        $mine = $method->invoke($this->balance, self::T, [self::ASHA, self::BALA, self::CHITRA], '2027-09-30');
        $resolver = new Resolver($this->store, new DbSubjectFacts());

        $flat = static fn (array $timeline): array => array_map(static fn (array $e): array => [$e['from'], $e['version']?->id, $e['source']], $timeline);
        foreach ([self::ASHA, self::BALA, self::CHITRA] as $user) {
            $this->assertSame($flat($resolver->timeline(self::T, 'leave.policy', $user, self::TODAY, '2027-09-30')), $flat($mine[$user]), "user $user");
        }
        // The point of "only where the person's own policy changes": Chitra's timeline has no entry for 1 August or 1 September (the department's version is not hers).
        $this->assertSame([self::TODAY, '2027-07-15'], array_column($mine[self::CHITRA], 'from'));
        $this->assertSame([self::TODAY, '2027-08-01', '2027-09-01'], array_column($mine[self::ASHA], 'from'));
    }

    public function test_a_leave_type_added_to_the_policy_later_starts_when_it_was_added_and_one_removed_leaves_the_answer(): void
    {
        $with = $this->standardRules() + [self::SICK => $this->rules(['arrives' => 'monthly', 'amount' => 1])];
        $this->savePolicy($with, '2027-08-01');
        $this->savePolicy($this->standardRules(), '2027-10-01');   // Sick Leave dropped again

        $this->assertSame([self::CASUAL, self::EARNED], array_column($this->balance->forUser(self::T, self::ASHA, '2027-07-31')['leave_types'], 'leave_type_id'));

        $sept = $this->balance->forUser(self::T, self::ASHA, '2027-09-05');
        $this->assertSame([self::CASUAL, self::EARNED, self::SICK], array_column($sept['leave_types'], 'leave_type_id'));
        $sick = $this->row($sept, self::SICK);
        $this->assertSame(['entitlement_to_date' => 2.0, 'carried_in' => 0.0, 'expired_so_far' => 0.0, 'opening' => 0.0, 'used' => 0.0, 'pending' => 0.0, 'balance' => 2.0], $this->figures($sick), '1 August and 1 September: nothing for the months before the type had a rule');

        $this->assertSame([self::CASUAL, self::EARNED], array_column($this->balance->forUser(self::T, self::ASHA, '2027-10-05')['leave_types'], 'leave_type_id'));
    }

    // ── joining, exit, and people without an opening ─────────────────────────────────────────────────────────────────────────────

    public function test_the_exit_date_stops_grants_for_someone_who_has_left_and_not_for_someone_still_here(): void
    {
        $ledger = new LeaveLedger();
        // H has left (relieving date 20 July), I is still active although a relieving date is on file, J has no usable joining date, L's relieving date is before he joined (garbage).
        $this->person(self::T, 30, 'Hari', 'Left', 5, '2024-01-01', ['status' => 0, 'relieving_date' => '2027-07-20']);
        $this->person(self::T, 31, 'Indu', 'Staying', 5, '2024-01-01', ['relieving_date' => '2027-07-20']);
        $this->person(self::T, 32, 'Jay', 'Nodate', 5, '0000-00-00');
        $this->person(self::T, 33, 'Lal', 'Garbage', 5, '2024-01-01', ['status' => 0, 'relieving_date' => '2020-01-01']);
        foreach ([30, 31, 32, 33] as $user) {
            $ledger->append(self::T, $user, self::EARNED, 'opening', self::TODAY, 1500, 'turn-on:' . self::TODAY);
        }

        $all = $this->balance->forMany(self::T, [30, 31, 32, 33], '2027-09-01');

        $this->assertSame(17.0, $this->row($all[30], self::EARNED)['balance'], 'only the 1 July grant: the August and September ones are dated after he left');
        $this->assertSame(21.0, $this->row($all[31], self::EARNED)['balance'], '15 + 2 + 2 + 2: the relieving date of someone who is still active does nothing');
        $this->assertSame(21.0, $this->row($all[32], self::EARNED)['balance'], 'no joining date: the typical person, the opening still stands');
        $this->assertSame(21.0, $this->row($all[33], self::EARNED)['balance'], 'an exit date before the joining date is not believed');
    }

    public function test_someone_without_an_opening_starts_from_joining_or_from_the_day_the_policy_began(): void
    {
        $this->person(self::T, 40, 'Farah', 'Joiner', 5, '2027-07-10');   // joined after the engine was turned on
        $this->person(self::T, 41, 'Gita', 'Returner', 5, '2024-01-01');   // was not active on the day, so has no opening

        $all = $this->balance->forMany(self::T, [40, 41], '2027-08-01');

        // Farah joined on 10 July: the whole of the yearly grant, 2 on her joining day (the policy gives joiners the full amount) and 2 on 1 August.
        $this->assertSame(12.0, $this->row($all[40], self::CASUAL)['balance']);
        $this->assertSame(4.0, $this->row($all[40], self::EARNED)['balance']);
        // Gita: nothing is granted for a time before the engine existed. Casual arrives once a year, on 1 April, so nothing yet; Earned has arrived on 1 July and 1 August.
        $this->assertSame(0.0, $this->row($all[41], self::CASUAL)['balance']);
        $this->assertSame(4.0, $this->row($all[41], self::EARNED)['balance']);
    }

    public function test_an_opening_dated_before_the_person_joined_is_not_used(): void
    {
        // Someone with a joining date after the day the engine was turned on (hired, not yet started): no ledger before they begin.
        $this->person(self::T, 50, 'Kabir', 'Future', 5, '2027-07-20');
        (new LeaveLedger())->append(self::T, 50, self::EARNED, 'opening', self::TODAY, 1500, 'turn-on:' . self::TODAY);

        $this->assertSame(0.0, $this->balanceOf(50, self::EARNED, '2027-07-19'), 'not joined yet');
        $this->assertSame(2.0, $this->balanceOf(50, self::EARNED, '2027-07-20'), 'joined: the ordinary start, not the opening');
    }

    public function test_leave_dated_before_the_joining_date_is_charged_on_the_joining_date_and_does_not_break_the_answer(): void
    {
        // Mina joined on 20 June but a request of hers is dated 12 June (a data slip). The accrual function refuses usage before the joining date; the facade must not pass it on.
        $this->person(self::T, 60, 'Mina', 'Early', 5, '2027-06-20');
        $this->leave(self::T, 60, self::EARNED, '2027-06-12', '2027-06-12', 1.0);

        $row = $this->row($this->balance->forUser(self::T, 60, '2027-07-01'), self::EARNED);

        $this->assertSame([4.0, 1.0, 3.0], [$row['entitlement_to_date'], $row['used'], $row['balance']], '2 on her joining day, 2 on 1 July, 1 taken (charged on 20 June)');
    }

    // ── people who are not here, and bad input ──────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_who_is_not_in_the_organisation_has_no_balance_and_no_policy(): void
    {
        $none = ['source' => 'none', 'version' => null, 'version_id' => null];

        $this->assertSame([], $this->balance->forUser(self::T, 9999, self::TODAY)['leave_types']);
        $this->assertSame($none, $this->balance->forUser(self::T, 9999, self::TODAY)['policy']);
        $esha = $this->balance->forUser(self::T, self::ESHA, self::TODAY);   // a person of organisation 11, asked under organisation 10
        $this->assertSame([], $esha['leave_types']);
        $this->assertSame($none, $esha['policy']);
        $this->assertSame([], $this->balance->forMany(self::T, [], self::TODAY));
        $this->assertSame([], $this->balance->forMany(0, [self::ASHA], self::TODAY));
        $this->assertSame([self::ASHA, 9999], array_keys($this->balance->forMany(self::T, [self::ASHA, 9999, 0, self::ASHA], self::TODAY)), 'every valid id asked for comes back, once');
    }

    public function test_a_person_with_no_policy_in_force_has_no_rows_so_the_module_keeps_its_old_numbers(): void
    {
        // organisation 11 never saved a policy
        $this->assertSame([], $this->balance->forUser(self::T2, self::ESHA, self::TODAY)['leave_types']);
    }

    public function test_a_date_that_is_not_a_date_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->balance->forUser(self::T, self::ASHA, '10/06/2027');
    }

    // ── the three shapes the old balance code returns ────────────────────────────────────────────────────────────────────────────

    public function test_entitlement_in_the_shape_of_the_old_function(): void
    {
        $analytics = new LeaveAnalyticsService();
        $legacy = $analytics->entitlementByType(self::T, 2027, null, self::BALA);
        $this->assertSame(['Casual Leave' => [self::BALA => 12.0], 'Earned Leave' => [self::BALA => 20.0], 'Sick Leave' => [self::BALA => 7.0]], $legacy);

        // The engine's total is what the person can use to date: opening + grants - expired. Bala on 1 July: Casual 12, Earned 15 + 2. Sick Leave has no rule: the old number stays.
        $shape = $this->balance->entitlementShape(self::T, 2027, null, self::BALA, $legacy, '2027-07-01');
        $this->assertSame(['Casual Leave' => [self::BALA => 12.0], 'Earned Leave' => [self::BALA => 17.0], 'Sick Leave' => [self::BALA => 7.0]], $shape);
        $this->assertSame(array_keys($legacy), array_keys($shape));

        $this->assertSame(['Casual Leave' => [self::BALA => 12.0], 'Earned Leave' => [self::BALA => 17.0]], $this->balance->entitlementShape(self::T, 2027, null, self::BALA, [], '2027-07-01'), 'without the old numbers, only the engine\'s leave types');

        // a department filter and a person filter pick the same people as the old function does
        $deptSix = $this->balance->entitlementShape(self::T, 2027, 6, null, [], '2027-07-01');
        $this->assertSame([self::CHITRA], array_keys($deptSix['Earned Leave']));
        $this->assertSame(17.0, $deptSix['Earned Leave'][self::CHITRA]);
        $everyone = $this->balance->entitlementShape(self::T, 2027, null, null, [], '2027-07-01');
        $this->assertSame([self::ASHA, self::BALA, self::CHITRA], array_keys($everyone['Casual Leave']), 'the active people only: Dev Mehta is not');
    }

    public function test_consumed_in_the_shape_of_the_old_function(): void
    {
        $legacy = (new LeaveAnalyticsService())->consumedByType(self::T, 2027, null, self::ASHA);
        $this->assertEquals(['Casual Leave' => [self::ASHA => 2.0], 'Earned Leave' => [self::ASHA => 4.0], 'Leave Without Pay' => [self::ASHA => 1.0]], $legacy);

        // Asha on 30 June, in the engine: no Casual taken since the opening, 1 pending Earned day. The unpaid bucket is not the engine's: it stays.
        $shape = $this->balance->consumedShape(self::T, 2027, null, self::ASHA, $legacy, '2027-06-30');

        $this->assertEquals(['Casual Leave' => [self::ASHA => 0.0], 'Earned Leave' => [self::ASHA => 1.0], 'Leave Without Pay' => [self::ASHA => 1.0]], $shape);
        $this->assertSame(1.0, $shape['Earned Leave'][self::ASHA]);
    }

    public function test_balances_in_the_shape_of_the_old_function(): void
    {
        $legacy = (new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, self::BALA);

        $shape = $this->balance->balancesShape(self::T, 2027, self::BALA, $legacy, '2027-07-01');

        $this->assertSame(array_keys($legacy), array_keys($shape));
        $this->assertSame(array_keys($legacy['leave_types'][0]), array_keys($shape['leave_types'][0]), 'the same columns in a row');
        $this->assertSame(array_keys($legacy['overall']), array_keys($shape['overall']));
        $this->assertSame([
            ['leave_type' => 'Casual Leave', 'total' => 12.0, 'used' => 0.0, 'remaining' => 12.0],
            ['leave_type' => 'Earned Leave', 'total' => 17.0, 'used' => 0.0, 'remaining' => 17.0],
            ['leave_type' => 'Sick Leave', 'total' => 7.0, 'used' => 0.0, 'remaining' => 7.0],
        ], $shape['leave_types']);
        $this->assertSame(['total' => 36.0, 'used' => 0.0, 'remaining' => 36.0], $shape['overall']);

        // a person with leave in the engine: Asha on 30 June has 1 pending Earned day, and her old unpaid-leave row is kept as the old function made it
        $asha = $this->balance->balancesShape(self::T, 2027, self::ASHA, (new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, self::ASHA), '2027-06-30');
        $earned = collect($asha['leave_types'])->firstWhere('leave_type', 'Earned Leave');
        $this->assertSame(['leave_type' => 'Earned Leave', 'total' => 17.0, 'used' => 1.0, 'remaining' => 16.0], $earned);
        $this->assertContains('Leave Without Pay', array_column($asha['leave_types'], 'leave_type'));
        $this->assertSame(['Casual Leave', 'Earned Leave', 'Leave Without Pay', 'Sick Leave'], array_column($asha['leave_types'], 'leave_type'), 'sorted by name, as the old function sorts');
    }

    public function test_leave_booked_for_a_later_day_of_the_year_already_counts_as_taken_in_what_the_screens_show(): void
    {
        // As of 30 June. Asha books: 2 Casual days in September (approved), 1 Earned day in December (pending), and things that must NOT count: unpaid leave in October, a rejected
        // request in November, a withdrawn one in January, and leave in the NEXT leave year (April 2028).
        $this->leave(self::T, self::ASHA, self::CASUAL, '2027-09-14', '2027-09-15', 2.0);
        $this->leave(self::T, self::ASHA, self::EARNED, '2027-12-01', '2027-12-01', 1.0, 'pending');
        $this->leave(self::T, self::ASHA, self::CASUAL, '2027-10-05', '2027-10-05', 1.0, 'approved_lwp');
        $this->leave(self::T, self::ASHA, self::CASUAL, '2027-11-10', '2027-11-10', 1.0, 'rejected');
        $this->leave(self::T, self::ASHA, self::CASUAL, '2028-01-12', '2028-01-12', 1.0, 'approved', '2027-12-30 00:00:00');
        $this->leave(self::T, self::ASHA, self::CASUAL, '2028-04-05', '2028-04-06', 2.0);

        $legacy = (new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, self::ASHA);
        $consumed = $this->balance->consumedShape(self::T, 2027, null, self::ASHA, (new LeaveAnalyticsService())->consumedByType(self::T, 2027, null, self::ASHA), '2027-06-30');
        $shape = $this->balance->balancesShape(self::T, 2027, self::ASHA, $legacy, '2027-06-30');

        $this->assertSame(2.0, $consumed['Casual Leave'][self::ASHA], 'two booked September days are already taken off');
        $this->assertSame(2.0, $consumed['Earned Leave'][self::ASHA], 'the pending June day and the pending December day');
        $this->assertSame(2.0, $consumed['Leave Without Pay'][self::ASHA], 'the unpaid bucket stays exactly as the old code counts it: the June day and the October day');

        $casual = collect($shape['leave_types'])->firstWhere('leave_type', 'Casual Leave');
        $earned = collect($shape['leave_types'])->firstWhere('leave_type', 'Earned Leave');
        $this->assertSame(['leave_type' => 'Casual Leave', 'total' => 10.0, 'used' => 2.0, 'remaining' => 8.0], $casual);   // total 10: the opening already took off the 2 days of May
        $this->assertSame(['leave_type' => 'Earned Leave', 'total' => 17.0, 'used' => 2.0, 'remaining' => 15.0], $earned);

        // The engine's OWN balance (what an application is judged against) is still "as of the day": nothing booked for later has happened yet.
        $own = collect($this->balance->forUser(self::T, self::ASHA, '2027-06-30')['leave_types'])->firstWhere('leave_type', 'Casual Leave');
        $this->assertSame(0.0, (float) $own['used'], 'the as-of balance does not count leave that has not started');
    }

    public function test_without_a_date_the_shapes_ask_about_today_kept_inside_the_leave_year_asked_about(): void
    {
        // A leave year that was over before any policy existed has no engine numbers: the old ones stand. (The real clock is long past 2021.)
        $this->assertSame([], $this->balance->entitlementShape(self::T, 2020, null, self::BALA));
        // a year that cannot be a year is not an error
        $this->assertSame([], $this->balance->entitlementShape(self::T, 0, null, self::BALA));
        $this->assertSame(['x' => [1 => 1.0]], $this->balance->entitlementShape(self::T, 99999, null, self::BALA, ['x' => [1 => 1.0]]), 'the old numbers come back untouched');

        // The leave year 2027 asked about without a date: the answer has the engine's leave types and numbers, whatever the real clock says (the figures depend on it, so they are not pinned here).
        $shape = $this->balance->entitlementShape(self::T, 2027, null, self::BALA);
        $this->assertSame(['Casual Leave', 'Earned Leave'], array_keys($shape));
        $this->assertSame([self::BALA], array_keys($shape['Earned Leave']));
        $this->assertIsFloat($shape['Earned Leave'][self::BALA]);
    }

    // ── fast ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_three_hundred_people_cost_no_more_queries_than_thirty(): void
    {
        $rules = $this->standardRules();
        $rules[self::EARNED]['amount'] = 3;
        $v2 = $this->savePolicy($rules, '2027-08-01');   // two dates on which a policy starts: the timeline has two stops

        $people = [];
        $leaves = [];
        $openings = [];
        for ($i = 0; $i < 297; $i++) {
            $id = 1000 + $i;
            $people[] = ['id' => $id, 'sub_institute_id' => self::T, 'first_name' => 'P' . $i, 'last_name' => 'Q', 'status' => 1, 'department_id' => 5 + ($i % 2), 'joined_date' => '2024-01-01'];
            $openings[] = ['user_id' => $id, 'leave_type_id' => self::EARNED, 'effective_on' => self::TODAY, 'hundredths' => 1500, 'policy_version_id' => $this->v1->id, 'note' => null];
            if ($i % 3 === 0) {
                $leaves[] = ['sub_institute_id' => self::T, 'user_id' => $id, 'leave_type_id' => self::EARNED, 'day_type' => '1', 'from_date' => '2027-06-20', 'to_date' => '2027-06-20', 'chargeable_days' => 1.0, 'status' => 'approved'];
            }
        }
        foreach (array_chunk($people, 50) as $chunk) {
            DB::table('tbluser')->insert($chunk);
        }
        foreach (array_chunk($leaves, 50) as $chunk) {
            DB::table('hrms_emp_leaves')->insert($chunk);
        }
        (new LeaveLedger())->appendMany(self::T, 'opening', 'turn-on:' . self::TODAY, $openings);
        $ids = array_column($people, 'id');

        $count = function (array $who) {
            LeaveEngineSwitch::flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $answer = (new LeaveBalance())->forMany(self::T, $who, '2027-09-01');
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$queries, $answer];
        };

        [$small] = $count(array_slice($ids, 0, 30));
        [$large, $answer] = $count($ids);

        $this->assertSame($small, $large, "30 people took $small queries, 300 people took $large: the count must not depend on the number of people");
        $this->assertLessThanOrEqual(30, $large, "$large queries for the whole organisation");
        $this->assertCount(297, $answer);

        // and the numbers are right: Earned 15 + 2 (July) + 3 (August) + 3 (September) = 23, less the day taken on 20 June by every third person (before 1 July: it is after the opening day)
        $this->assertSame(23.0, $this->row($answer[1001], self::EARNED)['balance']);
        $this->assertSame(22.0, $this->row($answer[1000], self::EARNED)['balance']);
        $this->assertSame(['source' => 'organisation', 'version' => 2, 'version_id' => $v2->id], $answer[1000]['policy']);
    }
}
