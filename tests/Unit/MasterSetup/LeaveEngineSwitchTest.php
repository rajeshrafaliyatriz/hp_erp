<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Leave\LeaveAnalyticsService;
use App\Services\Leave\Policy\LeaveBalance;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use App\Services\Leave\Policy\LeaveLedger;
use App\Services\Leave\Policy\LeaveStamps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Turning the leave engine on and off for an organisation. The numbers are worked by hand against the world described in `BuildsLeaveEngineWorld` (today 2027-06-10).
 *
 * THE OPENING. Everyone starts with what the old screens show today (allocation less the approved and pending days of the leave year), floored at nothing, EXCEPT that leave already
 * booked for today or later is not taken off, because the engine counts a request on its own first day:
 *   Asha   Casual 12 - 2 = 10            Earned 20 - (3 + 1) = 16, but the 1 pending day is for 25 June, so 17
 *   Bala   Casual 12                     Earned 20 - 5 = 15
 *   Chitra Casual 10 - 2 = 8, but the 2 days are for 20 June, so 10           Earned 15
 */
class LeaveEngineSwitchTest extends TestCase
{
    use BuildsLeaveEngineWorld;

    private const ACTOR = 77;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeaveEngineWorld();
        $this->standardWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownLeaveEngineWorld();
        parent::tearDown();
    }

    private function turnOn(string $day = self::TODAY, int $org = self::T): void
    {
        LeaveEngineSwitch::turnOn($org, $day, self::ACTOR, $day);
    }

    /** @return array{0: string, 1: PolicyException} */
    private function refusal(callable $do): array
    {
        try {
            $do();
        } catch (PolicyException $e) {
            return [$e->reason, $e];
        }
        $this->fail('a PolicyException was expected');
    }

    /** @return array<string, array<string, float>> [person][leave type] => remaining, from the OLD code */
    private function oldRemaining(int $user): array
    {
        $out = [];
        foreach ((new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, $user)['leave_types'] as $row) {
            $out[$row['leave_type']] = $row;
        }

        return $out;
    }

    // ── the preview ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_shows_the_opening_balances_the_differences_and_the_notes_and_writes_nothing(): void
    {
        $this->standardPolicy();

        $p = LeaveEngineSwitch::previewTurnOn(self::T, self::TODAY);

        $this->assertTrue($p['ready']);
        $this->assertSame([], $p['blockers']);
        $this->assertSame(3, $p['people'], 'Dev Mehta is not active');
        $this->assertSame(2027, $p['year']);
        $this->assertSame(6, $p['total_rows']);
        // `remaining` is the opening when people start from the days they have left now; `by_policy` when they start from the new rules as if applied since 1 April: what the policy has
        // given by 10 June (Casual 12 once on 1 Apr; Earned 2 on 1 Apr, 1 May and 1 Jun = 6; Chitra, who joined on 20 May, gets Casual 12 and Earned 2 + 2 = 4) less the leave taken BEFORE today
        // (Asha Casual 2 and Earned 3, Bala Earned 5; the 25 June day and the 20 June days are not taken off, the engine counts them on the day).
        $this->assertSame([
            ['person' => 'Asha Rao', 'leave_type' => 'Casual Leave', 'remaining' => 10.0, 'by_policy' => 10.0],
            ['person' => 'Asha Rao', 'leave_type' => 'Earned Leave', 'remaining' => 17.0, 'by_policy' => 3.0],
            ['person' => 'Bala Iyer', 'leave_type' => 'Casual Leave', 'remaining' => 12.0, 'by_policy' => 12.0],
            ['person' => 'Bala Iyer', 'leave_type' => 'Earned Leave', 'remaining' => 15.0, 'by_policy' => 1.0],
            ['person' => 'Chitra Das', 'leave_type' => 'Casual Leave', 'remaining' => 10.0, 'by_policy' => 12.0],
            ['person' => 'Chitra Das', 'leave_type' => 'Earned Leave', 'remaining' => 15.0, 'by_policy' => 4.0],
        ], $p['opening']);
        $this->assertSame([['id' => 'legacy', 'label' => 'The days people have left now'], ['id' => 'policy', 'label' => 'The new rules, as if they had applied since the leave year began']], $p['modes']);
        $this->assertSame('legacy', $p['default_mode'], 'the old allocation of this organisation is real');
        $this->assertContains('Sick Leave has no rule in the policy, so it keeps working as before.', $p['notes']);
        $this->assertContains('Leave already booked for today or a later day is not taken off the opening balance: it is counted on the day it falls.', $p['notes']);

        // Where the engine, replaying the policy from 1 April with an opening of nothing, differs from the old allocation. Casual: 12 for everyone who was there on 1 April (the old
        // allocation says 12), and a full 12 for Chitra who joined on 20 May (the old allocation says 10). Earned: 2 on 1 Apr, 1 May and 1 Jun = 6 for Asha and Bala (old: 20), and
        // 2 on her joining day plus 2 on 1 Jun = 4 for Chitra (old: 15).
        $this->assertSame(4, $p['total_differences']);
        $this->assertSame(
            [['Asha Rao', 'Earned Leave', 20.0, 6.0], ['Bala Iyer', 'Earned Leave', 20.0, 6.0], ['Chitra Das', 'Casual Leave', 10.0, 12.0], ['Chitra Das', 'Earned Leave', 15.0, 4.0]],
            array_map(fn ($d) => [$d['person'], $d['leave_type'], $d['old'], $d['new']], $p['differences']),
        );
        $this->assertSame('The new policy adds days every month: 6 days so far this year. The old allocation shows 20 days for the whole year.', $p['differences'][0]['reason']);
        $this->assertSame('The new policy gives 12 days for the year. The old allocation shows 10 days.', $p['differences'][2]['reason']);
        foreach ($p['differences'] as $difference) {
            $this->assertMatchesRegularExpression('/^[A-Z].*\.$/', $difference['reason'], 'one plain sentence');
        }

        $this->assertSame(0, $this->ledgerCount(), 'a preview writes nothing');
        $this->assertSame(0, DB::table('tenant_setting')->count());
        $this->assertSame(0, DB::table('hrms_leave_allocation')->where('employee_id', '>', 0)->count());
    }

    public function test_the_preview_shows_at_most_fifty_rows_and_says_how_many_there_are(): void
    {
        $this->standardPolicy();
        for ($i = 0; $i < 60; $i++) {
            $this->person(self::T, 100 + $i, 'Person', sprintf('%02d', $i), 5, '2024-01-01');
        }

        $p = LeaveEngineSwitch::previewTurnOn(self::T, self::TODAY);

        $this->assertSame(63, $p['people']);
        $this->assertSame(126, $p['total_rows'], 'two leave types for each of 63 people');
        $this->assertCount(50, $p['opening']);
        // Every one of the 60 differs on Earned Leave (6 days so far on a monthly policy against a whole-year allocation of 20), plus the four of the standard world.
        $this->assertSame(64, $p['total_differences']);
        $this->assertCount(50, $p['differences']);
    }

    // ── the blockers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_with_no_policy_for_the_whole_organisation_it_cannot_be_turned_on(): void
    {
        // a department's policy is not the organisation's
        $this->savePolicy($this->standardRules(), '2027-04-01', Scope::DEPARTMENT, '5');

        $p = LeaveEngineSwitch::previewTurnOn(self::T, self::TODAY);
        $this->assertFalse($p['ready']);
        $this->assertSame(['There is no leave policy for the whole organisation in force today. Save one first.'], $p['blockers']);

        [$reason, $e] = $this->refusal(fn () => $this->turnOn());
        $this->assertSame('not_ready', $reason);
        $this->assertStringContainsString('There is no leave policy for the whole organisation', $e->getMessage());
        $this->assertSame(0, $this->ledgerCount());
        $this->assertSame(0, DB::table('tenant_setting')->count());
        $this->assertFalse(LeaveEngineSwitch::isOn(self::T, self::TODAY));
    }

    public function test_a_policy_that_starts_later_is_not_in_force_today(): void
    {
        $this->savePolicy($this->standardRules(), '2027-07-01');

        $this->assertFalse(LeaveEngineSwitch::previewTurnOn(self::T, self::TODAY)['ready']);
        $this->assertTrue(LeaveEngineSwitch::previewTurnOn(self::T, '2027-07-01')['ready'], 'on the day it starts it is');
    }

    public function test_a_policy_without_a_leave_type_cannot_be_turned_on(): void
    {
        $this->store->append(self::T, 'leave.policy', Scope::ORGANISATION, '', Version::SET, ['cycle_start_month' => 4, 'leave_types' => []], '2027-04-01', '2027-04-01', null, 99);

        $this->assertSame(['The leave policy has no leave type.'], LeaveEngineSwitch::previewTurnOn(self::T, self::TODAY)['blockers']);
        [$reason] = $this->refusal(fn () => $this->turnOn());
        $this->assertSame('not_ready', $reason);
        $this->assertSame(0, $this->ledgerCount());
    }

    public function test_a_leave_type_that_has_been_switched_off_deleted_or_removed_blocks_it_and_is_named(): void
    {
        $this->standardPolicy();

        DB::table('hrms_leave_types')->where('id', self::EARNED)->update(['status' => 0]);
        $this->assertSame(
            ['Earned Leave is switched off or deleted but the leave policy still has a rule for it. Switch it on again, or save the policy without it.'],
            LeaveEngineSwitch::previewTurnOn(self::T, self::TODAY)['blockers'],
        );

        DB::table('hrms_leave_types')->where('id', self::EARNED)->update(['status' => 1, 'deleted_at' => '2027-06-01 00:00:00']);
        $this->assertStringStartsWith('Earned Leave is switched off or deleted', LeaveEngineSwitch::previewTurnOn(self::T, self::TODAY)['blockers'][0]);

        DB::table('hrms_leave_types')->where('id', self::EARNED)->delete();
        $this->assertSame(
            ['Leave type 2 no longer exists but the leave policy still has a rule for it. Save the policy without it.'],
            LeaveEngineSwitch::previewTurnOn(self::T, self::TODAY)['blockers'],
        );

        [$reason, $e] = $this->refusal(fn () => $this->turnOn());
        $this->assertSame('not_ready', $reason);
        $this->assertStringContainsString('Leave type 2 no longer exists', $e->getMessage());
        $this->assertSame(0, $this->ledgerCount());
        $this->assertSame(0, DB::table('tenant_setting')->count());
    }

    public function test_a_leave_type_named_only_by_a_departments_policy_blocks_it_too(): void
    {
        $this->standardPolicy();
        $this->savePolicy([self::SICK => $this->rules(['amount' => 7])], '2027-04-01', Scope::DEPARTMENT, '6');
        DB::table('hrms_leave_types')->where('id', self::SICK)->update(['status' => 0]);

        $this->assertStringStartsWith('Sick Leave is switched off or deleted', LeaveEngineSwitch::previewTurnOn(self::T, self::TODAY)['blockers'][0]);
    }

    public function test_once_on_it_says_so_and_a_later_day_is_refused(): void
    {
        $this->standardPolicy();
        $this->turnOn();

        $p = LeaveEngineSwitch::previewTurnOn(self::T, '2027-06-11');
        $this->assertFalse($p['ready']);
        $this->assertSame(['It is already on.'], $p['blockers']);
        $this->assertSame([], $p['opening']);

        [$reason, $e] = $this->refusal(fn () => $this->turnOn('2027-06-11'));
        $this->assertSame('not_ready', $reason);
        $this->assertStringContainsString('It is already on.', $e->getMessage());
        $this->assertSame(6, $this->ledgerCount(), 'nothing new was written');
    }

    public function test_it_can_only_be_turned_on_today(): void
    {
        $this->standardPolicy();

        foreach (['2027-06-11' => 'a later day', '2027-06-09' => 'a day that has passed'] as $from => $why) {
            [$reason, $e] = $this->refusal(fn () => LeaveEngineSwitch::turnOn(self::T, $from, self::ACTOR, self::TODAY));
            $this->assertSame('invalid', $reason, $why);
            $this->assertStringStartsWith('Turn it on today.', $e->getMessage(), $why);
        }

        $this->assertSame(0, $this->ledgerCount());
        $this->assertSame(0, DB::table('tenant_setting')->count());
        $this->assertFalse(LeaveEngineSwitch::isOn(self::T, self::TODAY));
    }

    // ── turning on ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_turning_on_writes_everyones_opening_balance_and_the_two_settings(): void
    {
        $version = $this->standardPolicy();
        $allocationBefore = DB::table('hrms_leave_allocation')->count();

        $this->turnOn();

        $ledger = new LeaveLedger();
        // person => [Casual, Earned] in hundredths: the numbers worked out in the class comment
        foreach ([self::ASHA => [1000, 1700], self::BALA => [1200, 1500], self::CHITRA => [1000, 1500]] as $user => [$casual, $earned]) {
            $this->assertSame(['date' => self::TODAY, 'hundredths' => $casual], $ledger->openingFor(self::T, $user, self::CASUAL), "user $user casual");
            $this->assertSame(['date' => self::TODAY, 'hundredths' => $earned], $ledger->openingFor(self::T, $user, self::EARNED), "user $user earned");
        }
        $this->assertSame(6, $this->ledgerCount(), 'three people, two leave types: the people who are not active, and the leave type without a rule, have none');
        $this->assertNull($ledger->openingFor(self::T, self::DEV, self::CASUAL));
        $this->assertNull($ledger->openingFor(self::T, self::ASHA, self::SICK));
        $this->assertSame(0, $this->ledgerCount(self::T2));

        $row = DB::table('hrms_leave_ledger')->where('user_id', self::ASHA)->where('leave_type_id', self::EARNED)->first();
        $this->assertSame('opening', $row->kind);
        $this->assertSame('turn-on:2027-06-10', $row->ref_key);
        $this->assertSame(self::TODAY, substr((string) $row->effective_on, 0, 10));
        $this->assertSame($version->id, (int) $row->policy_version_id, 'the opening says which version of the policy it was made under');
        $this->assertSame(self::ACTOR, (int) $row->created_by);

        $this->assertSame('on', $this->setting(self::T, 'ms.leave.engine'));
        $this->assertSame(self::TODAY, $this->setting(self::T, 'ms.leave.engine_from'));
        $this->assertTrue(LeaveEngineSwitch::isOn(self::T, self::TODAY));
        $this->assertSame(['live' => true, 'from' => self::TODAY], LeaveEngineSwitch::state(self::T, self::TODAY));

        $this->assertSame($allocationBefore, DB::table('hrms_leave_allocation')->count(), 'nothing is written to the old allocation while the engine is on');
    }

    public function test_an_opening_is_what_the_old_screens_show_apart_from_leave_booked_ahead(): void
    {
        $this->standardPolicy();
        $this->turnOn();
        $ledger = new LeaveLedger();

        // Bala has nothing booked ahead: her openings are exactly what the old balance function shows today (the real function, not a copy of it).
        $bala = $this->oldRemaining(self::BALA);
        $this->assertSame(12.0, $bala['Casual Leave']['remaining']);
        $this->assertSame(15.0, $bala['Earned Leave']['remaining']);
        $this->assertSame(1200, $ledger->openingFor(self::T, self::BALA, self::CASUAL)['hundredths']);
        $this->assertSame(1500, $ledger->openingFor(self::T, self::BALA, self::EARNED)['hundredths']);

        // Asha's Casual and Chitra's Earned too.
        $this->assertSame(1000, $ledger->openingFor(self::T, self::ASHA, self::CASUAL)['hundredths']);
        $this->assertSame(10.0, $this->oldRemaining(self::ASHA)['Casual Leave']['remaining']);
        $this->assertSame(1500, $ledger->openingFor(self::T, self::CHITRA, self::EARNED)['hundredths']);
        $this->assertSame(15.0, $this->oldRemaining(self::CHITRA)['Earned Leave']['remaining']);

        // Asha's 1 pending Earned day is for 25 June and Chitra's 2 Casual days for 20 June: the old screens already take them off (16 and 8), the opening does not, the engine does on the day.
        $this->assertSame(16.0, $this->oldRemaining(self::ASHA)['Earned Leave']['remaining']);
        $this->assertSame(1700, $ledger->openingFor(self::T, self::ASHA, self::EARNED)['hundredths']);
        $this->assertSame(8.0, $this->oldRemaining(self::CHITRA)['Casual Leave']['remaining']);
        $this->assertSame(1000, $ledger->openingFor(self::T, self::CHITRA, self::CASUAL)['hundredths']);
    }

    public function test_a_person_over_their_old_allowance_opens_at_nothing_and_not_in_debt(): void
    {
        $this->standardPolicy();
        $this->leave(self::T, self::BALA, self::CASUAL, '2027-05-01', '2027-05-20', 15.0);   // Bala: 12 - 15 = -3 on the old screens

        $this->assertSame(-3.0, $this->oldRemaining(self::BALA)['Casual Leave']['remaining']);
        $this->turnOn();

        $this->assertSame(['date' => self::TODAY, 'hundredths' => 0], (new LeaveLedger())->openingFor(self::T, self::BALA, self::CASUAL));
    }

    public function test_a_person_with_no_old_allocation_opens_at_nothing(): void
    {
        $this->standardPolicy();
        $this->person(self::T, 20, 'Farah', 'Khan', 9, '2024-03-01');   // department 9 has no old allocation at all

        $this->turnOn();

        $this->assertSame(['date' => self::TODAY, 'hundredths' => 0], (new LeaveLedger())->openingFor(self::T, 20, self::CASUAL));
        $this->assertSame(['date' => self::TODAY, 'hundredths' => 0], (new LeaveLedger())->openingFor(self::T, 20, self::EARNED));
    }

    public function test_a_person_with_their_own_policy_opens_for_the_leave_types_of_that_policy(): void
    {
        $this->standardPolicy();
        // Chitra has her own policy that covers Earned Leave only
        $this->savePolicy([self::EARNED => $this->standardRules()[self::EARNED]], '2027-04-01', Scope::EMPLOYEE, (string) self::CHITRA);

        $this->turnOn();

        $ledger = new LeaveLedger();
        $this->assertNull($ledger->openingFor(self::T, self::CHITRA, self::CASUAL), 'her policy has no rule for Casual Leave: it keeps its old numbers');
        $this->assertSame(1500, $ledger->openingFor(self::T, self::CHITRA, self::EARNED)['hundredths']);
        $this->assertSame(5, $this->ledgerCount());
    }

    public function test_turning_on_twice_on_the_same_day_changes_nothing(): void
    {
        $this->standardPolicy();
        $this->turnOn();
        $rows = DB::table('hrms_leave_ledger')->orderBy('id')->get()->all();
        $settings = DB::table('tenant_setting')->orderBy('id')->get()->all();

        $this->turnOn();
        $this->turnOn();

        $this->assertEquals($rows, DB::table('hrms_leave_ledger')->orderBy('id')->get()->all());
        $this->assertEquals($settings, DB::table('tenant_setting')->orderBy('id')->get()->all(), 'not even the settings were written again');
        $this->assertTrue(LeaveEngineSwitch::isOn(self::T, self::TODAY));
    }

    public function test_the_engine_is_not_on_before_the_day_it_was_turned_on(): void
    {
        $this->standardPolicy();
        $this->turnOn();

        $this->assertFalse(LeaveEngineSwitch::isOn(self::T, '2027-06-09'));
        $this->assertTrue(LeaveEngineSwitch::isOn(self::T, '2027-06-10'));
        $this->assertTrue(LeaveEngineSwitch::isOn(self::T, '2027-12-31'));
        $this->assertSame(['live' => false, 'from' => self::TODAY], LeaveEngineSwitch::state(self::T, '2027-06-09'), 'turned on, but not yet live that day');
        $this->assertSame('2027-06-10', LeaveEngineSwitch::engineFrom(self::T));
    }

    public function test_the_answer_is_remembered_until_it_is_flushed_and_forgotten_when_the_engine_is_switched(): void
    {
        $this->standardPolicy();
        $this->assertFalse(LeaveEngineSwitch::isOn(self::T, self::TODAY));   // remembered: off

        $this->turnOn();
        $this->assertTrue(LeaveEngineSwitch::isOn(self::T, self::TODAY), 'turning on forgets the old answer');

        DB::table('tenant_setting')->where('sub_institute_id', self::T)->delete();   // behind its back
        $this->assertTrue(LeaveEngineSwitch::isOn(self::T, self::TODAY), 'still remembered');
        LeaveEngineSwitch::flush();
        $this->assertFalse(LeaveEngineSwitch::isOn(self::T, self::TODAY), 'forgotten once flushed');
    }

    public function test_asked_without_a_date_it_means_today_in_the_organisations_own_timezone(): void
    {
        foreach (['2020-01-01' => true, '2999-01-01' => false] as $from => $expected) {
            DB::table('tenant_setting')->where('sub_institute_id', self::T)->delete();
            DB::table('tenant_setting')->insert([
                ['sub_institute_id' => self::T, 'setting_key' => 'ms.leave.engine', 'setting_value' => 'on'],
                ['sub_institute_id' => self::T, 'setting_key' => 'ms.leave.engine_from', 'setting_value' => $from],
            ]);
            LeaveEngineSwitch::flush();

            $this->assertSame($expected, LeaveEngineSwitch::isOn(self::T), "engine on from $from");
            $this->assertSame($expected, LeaveEngineSwitch::state(self::T, \App\Domain\MasterSetup\TenantClock::today(self::T))['live']);
        }
    }

    public function test_a_database_without_the_settings_table_has_no_engine_to_be_on(): void
    {
        Schema::drop('tenant_setting');

        $this->assertFalse(LeaveEngineSwitch::isOn(self::T, self::TODAY));
        $this->assertSame(['live' => false, 'from' => null], LeaveEngineSwitch::state(self::T, self::TODAY));
        $this->assertNull(LeaveEngineSwitch::engineFrom(self::T));
    }

    public function test_one_organisations_turn_on_never_touches_anothers(): void
    {
        $this->standardPolicy();
        $this->savePolicy([4 => $this->rules(['amount' => 9]), 5 => $this->rules(['arrives' => 'monthly', 'amount' => 1])], '2027-04-01', Scope::ORGANISATION, '', self::T2);

        $this->turnOn();

        $this->assertTrue(LeaveEngineSwitch::isOn(self::T, self::TODAY));
        $this->assertFalse(LeaveEngineSwitch::isOn(self::T2, '2027-06-17'), 'organisation 11 is still on the old path');
        $this->assertSame(0, $this->ledgerCount(self::T2));
        $this->assertNull($this->setting(self::T2, 'ms.leave.engine'));
        $mine = DB::table('hrms_leave_ledger')->orderBy('id')->get()->all();

        // organisation 11 turns on a week later: its opening is its own, and organisation 10's rows and settings are untouched
        LeaveEngineSwitch::turnOn(self::T2, '2027-06-17', self::ACTOR, '2027-06-17');

        $this->assertTrue(LeaveEngineSwitch::isOn(self::T2, '2027-06-17'));
        $this->assertSame(2, $this->ledgerCount(self::T2), 'one person, two leave types');
        $this->assertSame(['date' => '2027-06-17', 'hundredths' => 900], (new LeaveLedger())->openingFor(self::T2, self::ESHA, 4));
        $this->assertSame(['date' => '2027-06-17', 'hundredths' => 1800], (new LeaveLedger())->openingFor(self::T2, self::ESHA, 5));
        $this->assertEquals($mine, DB::table('hrms_leave_ledger')->where('sub_institute_id', self::T)->orderBy('id')->get()->all());
        $this->assertSame(self::TODAY, $this->setting(self::T, 'ms.leave.engine_from'));
        $this->assertSame('2027-06-17', $this->setting(self::T2, 'ms.leave.engine_from'));
    }

    // ── turning off ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Turn on, let the engine run for five weeks, turn off, and ask the REAL old balance function what it shows.
     *
     * What the engine says on 15 July (opening, then 1 July's 2 Earned days, then the leave decided since):
     *   Asha   Casual 10      Earned 17 + 2 - 1 (pending, 25 June) = 18
     *   Bala   Casual 12      Earned 15 + 2 - 2 (approved 5-6 July) = 15
     *   Chitra Casual 10 - 2 (approved 20 June) = 8     Earned 15 + 2 = 17
     * The old code counts as used for the year: Asha Casual 2, Earned 4; Bala Earned 5 + 2 = 7; Chitra Casual 2. So the totals written are balance + used:
     *   Asha Casual 12, Earned 22 (the old reader adds an employee row to the department's 20, so 2 is written)    Bala Casual 12, Earned 22 (2 written)
     *   Chitra Casual 10 (on probation: her row replaces the department's), Earned 17 (the same).
     */
    public function test_turning_off_gives_the_old_screens_the_balance_the_engine_showed(): void
    {
        $this->standardPolicy();
        $this->turnOn();
        $this->leave(self::T, self::BALA, self::EARNED, '2027-07-05', '2027-07-06', 2.0);
        DB::table('hrms_leave_allocation')->insert(['employee_id' => self::ASHA, 'department_id' => 5, 'leave_type_id' => self::EARNED, 'year' => 2026, 'value' => 99, 'sub_institute_id' => self::T]);
        $esha = DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T2)->get()->all();

        $engine = (new LeaveBalance())->forMany(self::T, [self::ASHA, self::BALA, self::CHITRA], '2027-07-15');
        $balance = fn (int $user, int $type): float => collect($engine[$user]['leave_types'])->firstWhere('leave_type_id', $type)['balance'];
        $this->assertSame([10.0, 18.0, 12.0, 15.0, 8.0, 17.0], [
            $balance(self::ASHA, self::CASUAL), $balance(self::ASHA, self::EARNED), $balance(self::BALA, self::CASUAL), $balance(self::BALA, self::EARNED),
            $balance(self::CHITRA, self::CASUAL), $balance(self::CHITRA, self::EARNED),
        ]);

        $ledger = DB::table('hrms_leave_ledger')->orderBy('id')->get()->all();
        (new LeaveStamps())->stamp(self::T, 1, 1, 100, 0);
        $stamps = DB::table('g2g_ms_leave_stamp')->get()->all();

        LeaveEngineSwitch::turnOff(self::T, '2027-07-15', self::ACTOR, '2027-07-15');

        // the engine is off
        $this->assertSame('off', $this->setting(self::T, 'ms.leave.engine'));
        $this->assertFalse(LeaveEngineSwitch::isOn(self::T, self::TODAY));
        $this->assertSame(['live' => false, 'from' => null], LeaveEngineSwitch::state(self::T, '2027-07-15'));

        // what is written: one employee row per person and leave type of the policy, this year only
        $written = fn (int $user, int $type): float => (float) DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T)->where('year', 2027)->where('employee_id', $user)->where('leave_type_id', $type)->value('value');
        $this->assertSame([12.0, 2.0, 12.0, 2.0, 10.0, 17.0], [
            $written(self::ASHA, self::CASUAL), $written(self::ASHA, self::EARNED), $written(self::BALA, self::CASUAL), $written(self::BALA, self::EARNED),
            $written(self::CHITRA, self::CASUAL), $written(self::CHITRA, self::EARNED),
        ]);
        $this->assertSame(6, DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T)->where('year', 2027)->where('employee_id', '>', 0)->count(), 'Sick Leave has no rule: nothing for it');
        $this->assertSame(1, DB::table('hrms_leave_allocation')->where('year', 2026)->count(), 'another year is not touched');
        $this->assertSame(99.0, (float) DB::table('hrms_leave_allocation')->where('year', 2026)->value('value'));
        $this->assertEquals($esha, DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T2)->get()->all(), 'another organisation is not touched');
        $this->assertSame(6, DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T)->whereNull('employee_id')->count(), 'the department grants are as they were');
        $this->assertSame(20.0, (float) DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T)->whereNull('employee_id')->where('department_id', 5)->where('leave_type_id', self::EARNED)->value('value'));

        // the ledger and the stamps are as they were
        $this->assertEquals($ledger, DB::table('hrms_leave_ledger')->orderBy('id')->get()->all());
        $this->assertEquals($stamps, DB::table('g2g_ms_leave_stamp')->get()->all());

        // and the OLD code, the real one, shows what the engine showed
        $asha = $this->oldRemaining(self::ASHA);
        $bala = $this->oldRemaining(self::BALA);
        $chitra = $this->oldRemaining(self::CHITRA);
        $this->assertSame(18.0, $asha['Earned Leave']['remaining']);
        $this->assertSame(22.0, $asha['Earned Leave']['total']);
        $this->assertSame(15.0, $bala['Earned Leave']['remaining']);
        $this->assertSame(17.0, $chitra['Earned Leave']['remaining']);
        $this->assertSame(8.0, $chitra['Casual Leave']['remaining'], 'Chitra is on probation, so the old reader honours her own Casual row');
        $this->assertSame(10.0, $asha['Casual Leave']['remaining']);
        $this->assertSame(12.0, $bala['Casual Leave']['remaining']);
        $this->assertSame(7.0, $asha['Sick Leave']['remaining'], 'a leave type the policy has no rule for is as it always was');
    }

    public function test_leave_booked_for_after_the_day_of_turn_off_is_taken_off_at_once_as_the_old_screens_always_do(): void
    {
        $this->standardPolicy();
        $this->turnOn();
        // Bala books 2 Earned days for 25 July. On 15 July the engine has 15 + 2 (1 July) = 17: those days are not due yet. The old screens take booked days off the moment they are booked.
        $this->leave(self::T, self::BALA, self::EARNED, '2027-07-25', '2027-07-26', 2.0);
        $this->assertSame(17.0, $this->balanceAt(self::BALA, self::EARNED, '2027-07-15'));

        LeaveEngineSwitch::turnOff(self::T, '2027-07-15', self::ACTOR, '2027-07-15');

        // total written = 17 + 7 used on the old screens (5 + the 2 booked) - 2 booked = 22; the old screens then show 22 - 7 = 15, the days booked for 25 July already gone
        $this->assertSame(15.0, $this->oldRemaining(self::BALA)['Earned Leave']['remaining']);
        $this->assertSame(22.0, $this->oldRemaining(self::BALA)['Earned Leave']['total']);
    }

    private function balanceAt(int $user, int $type, string $asOf): float
    {
        return collect((new LeaveBalance())->forUser(self::T, $user, $asOf)['leave_types'])->firstWhere('leave_type_id', $type)['balance'];
    }

    public function test_the_old_reader_ignores_an_employee_row_of_a_leave_type_it_does_not_know_so_the_row_is_stored_but_not_shown_there(): void
    {
        // The old balance function reads an employee row only for the leave types with the codes LTY001 and LTY009. This test pins that the engine still STORES the number for any other type,
        // so the day the old function honours employee rows for every type, nothing here has to change.
        $this->leaveType(self::T, 6, 'Study Leave', 'LTY050', 6);
        $this->departmentGrant(self::T, 5, 6, 4);
        $this->savePolicy($this->standardRules() + [6 => $this->rules(['amount' => 5])]);
        $this->turnOn();

        LeaveEngineSwitch::turnOff(self::T, self::TODAY, self::ACTOR, self::TODAY);

        // Asha: the department grants her 4 Study days and she has used none, so she opens with 4 and is written as a total of 4
        $this->assertSame(4.0, (float) DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T)->where('year', 2027)->where('employee_id', self::ASHA)->where('leave_type_id', 6)->value('value'));
    }

    public function test_turning_off_updates_a_row_that_is_already_there_instead_of_adding_a_second(): void
    {
        $this->standardPolicy();
        $this->turnOn();
        DB::table('hrms_leave_allocation')->insert(['employee_id' => self::BALA, 'department_id' => 5, 'leave_type_id' => self::EARNED, 'year' => 2027, 'value' => 5, 'sub_institute_id' => self::T]);
        DB::table('hrms_leave_allocation')->insert(['employee_id' => self::BALA, 'department_id' => 5, 'leave_type_id' => self::EARNED, 'year' => 2027, 'value' => 6, 'sub_institute_id' => self::T, 'deleted_at' => '2027-01-01 00:00:00']);

        LeaveEngineSwitch::turnOff(self::T, self::TODAY, self::ACTOR, self::TODAY);

        $rows = DB::table('hrms_leave_allocation')->where('employee_id', self::BALA)->where('leave_type_id', self::EARNED)->orderBy('id')->get();
        $this->assertCount(2, $rows, 'the live row was updated; the deleted one stays deleted; none was added');
        $this->assertSame(0.0, (float) $rows[0]->value, 'Bala: total 15 (opening) + 5 used = 20; the department grants 20; so her own row is 0');
        $this->assertSame(6.0, (float) $rows[1]->value);
        $this->assertSame(self::ACTOR, (int) $rows[0]->updated_by);
    }

    public function test_turning_off_is_refused_when_it_is_not_on_or_the_day_is_not_today(): void
    {
        $this->standardPolicy();

        [$reason, $e] = $this->refusal(fn () => LeaveEngineSwitch::turnOff(self::T, self::TODAY, self::ACTOR, self::TODAY));
        $this->assertSame('invalid', $reason);
        $this->assertSame('It is not turned on.', $e->getMessage());

        $this->turnOn();
        [$reason, $e] = $this->refusal(fn () => LeaveEngineSwitch::turnOff(self::T, '2027-06-11', self::ACTOR, self::TODAY));
        $this->assertSame('invalid', $reason);
        $this->assertStringStartsWith('Turn it off today.', $e->getMessage());
        $this->assertTrue(LeaveEngineSwitch::isOn(self::T, self::TODAY), 'still on');
        $this->assertSame(0, DB::table('hrms_leave_allocation')->where('employee_id', '>', 0)->count());
    }

    public function test_off_and_on_again_carries_the_balances_across(): void
    {
        $this->standardPolicy();
        $this->turnOn();
        $this->leave(self::T, self::BALA, self::EARNED, '2027-07-05', '2027-07-06', 2.0);
        LeaveEngineSwitch::turnOff(self::T, '2027-07-15', self::ACTOR, '2027-07-15');

        LeaveEngineSwitch::turnOn(self::T, '2027-07-20', self::ACTOR, '2027-07-20');

        // the second turn-on reads what the OLD screens show now, which the turn-off set to the engine's balance: the same people, the same numbers
        $ledger = new LeaveLedger();
        $this->assertSame(['date' => '2027-07-20', 'hundredths' => 1800], $ledger->openingFor(self::T, self::ASHA, self::EARNED));
        $this->assertSame(['date' => '2027-07-20', 'hundredths' => 1500], $ledger->openingFor(self::T, self::BALA, self::EARNED));
        $this->assertSame(['date' => '2027-07-20', 'hundredths' => 1700], $ledger->openingFor(self::T, self::CHITRA, self::EARNED));
        $this->assertSame(['date' => '2027-07-20', 'hundredths' => 800], $ledger->openingFor(self::T, self::CHITRA, self::CASUAL));
        $this->assertSame(12, $this->ledgerCount(), 'the first openings stay in the ledger: it is append-only');
        $this->assertSame('2027-07-20', LeaveEngineSwitch::engineFrom(self::T));

        $after = (new LeaveBalance())->forMany(self::T, [self::ASHA, self::BALA, self::CHITRA], '2027-07-20');
        $this->assertSame(18.0, collect($after[self::ASHA]['leave_types'])->firstWhere('leave_type_id', self::EARNED)['balance']);
        $this->assertSame(15.0, collect($after[self::BALA]['leave_types'])->firstWhere('leave_type_id', self::EARNED)['balance']);
    }
}
