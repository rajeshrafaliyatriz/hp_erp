<?php

namespace Tests\Unit\MasterSetup;

use App\Services\Leave\Policy\LeaveBalance;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use App\Services\Leave\Policy\LeaveLedger;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * HOW PEOPLE START when the leave policy is turned on: the days they have left on the old screens (`legacy`) or the new rules as if they had applied since the leave year began (`policy`).
 *
 * The world: organisation 10 never configured leave allocation (no `hrms_leave_allocation` row at all). Casual Leave arrives once a year, 21 days, joiners by the month, unused days expire.
 * The leave year runs April to March; it is 15 December 2026, so the year began on 1 April 2026.
 *
 *   Apr First     joined 1 Apr 2026: the whole year           21 days
 *   Long Serving  joined 1 Jan 2020: the whole year           21 days
 *   Oct Joiner    joined 15 Oct 2026, by the month: Oct, Nov, Dec, Jan, Feb, Mar = 6 of 12 months, 21 x 6 / 12 = 10.5 days
 *   Taker Leave   joined 1 Jun 2020: 21 days, less the 3 approved on 10-12 Nov = 18 days. NOT taken off: 5 days of March (last leave year), 1 unpaid day, 1 rejected day, and the leave booked
 *                 for today (15 Dec) and 20 Dec: the engine counts those on the day they fall.
 */
class LeaveOpeningChoiceTest extends TestCase
{
    use BuildsLeaveEngineWorld;

    private const DAY = '2026-12-15';

    private const ACTOR = 77;

    private const LONG = 1;

    private const APR = 2;

    private const OCT = 3;

    private const TAKER = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeaveEngineWorld();
        $this->leaveType(self::T, self::CASUAL, 'Casual Leave', 'LTY001');
        $this->person(self::T, self::LONG, 'Long', 'Serving', 5, '2020-01-01');
        $this->person(self::T, self::APR, 'Apr', 'First', 5, '2026-04-01');
        $this->person(self::T, self::OCT, 'Oct', 'Joiner', 5, '2026-10-15');
        $this->person(self::T, self::TAKER, 'Taker', 'Leave', 5, '2020-06-01');

        $this->leave(self::T, self::TAKER, self::CASUAL, '2026-11-10', '2026-11-12', 3.0);
        $this->leave(self::T, self::TAKER, self::CASUAL, '2026-03-20', '2026-03-24', 5.0);                  // the leave year before
        $this->leave(self::T, self::TAKER, self::CASUAL, '2026-10-01', '2026-10-01', 1.0, 'approved_lwp');
        $this->leave(self::T, self::TAKER, self::CASUAL, '2026-09-01', '2026-09-01', 1.0, 'rejected');
        $this->leave(self::T, self::TAKER, self::CASUAL, '2026-12-15', '2026-12-15', 1.0, 'approved');       // today
        $this->leave(self::T, self::TAKER, self::CASUAL, '2026-12-20', '2026-12-21', 2.0, 'pending');        // later
    }

    protected function tearDown(): void
    {
        $this->tearDownLeaveEngineWorld();
        parent::tearDown();
    }

    /** The one policy of the organisation, from the first day of the leave year. @param array<string, mixed> $over */
    private function policy(array $over = []): void
    {
        $this->savePolicy([self::CASUAL => $this->rules($over + ['amount' => 21, 'joiner_proration' => 'by_month'])], '2026-04-01');
    }

    /** @param array<string, mixed> $options */
    private function turnOn(array $options = []): void
    {
        LeaveEngineSwitch::turnOn(self::T, self::DAY, self::ACTOR, self::DAY, $options);
    }

    /** @return array<int, int> user id => the opening written, in hundredths */
    private function openings(): array
    {
        $out = [];
        foreach ([self::LONG, self::APR, self::OCT, self::TAKER] as $user) {
            $row = (new LeaveLedger())->openingFor(self::T, $user, self::CASUAL);
            $this->assertNotNull($row, "user $user has an opening");
            $this->assertSame(self::DAY, $row['date']);
            $out[$user] = $row['hundredths'];
        }

        return $out;
    }

    /** @return array<int, int> */
    private function byPolicy(): array
    {
        return [self::LONG => 2100, self::APR => 2100, self::OCT => 1050, self::TAKER => 1800];
    }

    /** @return array<int, int> */
    private function byLegacy(): array
    {
        return [self::LONG => 0, self::APR => 0, self::OCT => 0, self::TAKER => 0];
    }

    // ── the preview ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_organisation_that_never_configured_leave_defaults_to_the_new_rules_and_the_preview_shows_both_numbers_for_every_row(): void
    {
        $this->policy();

        $p = LeaveEngineSwitch::previewTurnOn(self::T, self::DAY);

        $this->assertTrue($p['ready']);
        $this->assertSame('policy', $p['default_mode']);
        $this->assertSame([
            ['id' => 'legacy', 'label' => 'The days people have left now'],
            ['id' => 'policy', 'label' => 'The new rules, as if they had applied since the leave year began'],
        ], $p['modes']);
        $this->assertSame(4, $p['total_rows']);
        $this->assertSame([
            ['person' => 'Apr First', 'leave_type' => 'Casual Leave', 'remaining' => 0.0, 'by_policy' => 21.0],
            ['person' => 'Long Serving', 'leave_type' => 'Casual Leave', 'remaining' => 0.0, 'by_policy' => 21.0],
            ['person' => 'Oct Joiner', 'leave_type' => 'Casual Leave', 'remaining' => 0.0, 'by_policy' => 10.5],
            ['person' => 'Taker Leave', 'leave_type' => 'Casual Leave', 'remaining' => 0.0, 'by_policy' => 18.0],
        ], $p['opening']);

        // the keys that were there stay where they were
        foreach (['ready', 'blockers', 'notes', 'people', 'year', 'opening', 'total_rows', 'differences', 'total_differences'] as $key) {
            $this->assertArrayHasKey($key, $p);
        }
        $this->assertSame(2026, $p['year']);

        $this->assertSame(0, $this->ledgerCount(), 'a preview writes nothing');
        $this->assertSame(0, DB::table('tenant_setting')->count());
    }

    public function test_an_organisation_with_an_old_allocation_defaults_to_the_days_people_have_left(): void
    {
        $this->policy();
        $this->departmentGrant(self::T, 5, self::CASUAL, 12, 2026);

        $p = LeaveEngineSwitch::previewTurnOn(self::T, self::DAY);

        $this->assertSame('legacy', $p['default_mode']);
        $this->assertSame(['legacy', 'policy'], array_column($p['modes'], 'id'), 'the choice is always offered');
        // Department 5 grants 12 to everyone. Taker: the old screens count 3 (Nov) + 1 (15 Dec) + 2 (20 Dec) = 6 days used, and the 3 booked for today or later are put back: 12 - 3 = 9.
        $this->assertSame([12.0, 12.0, 12.0, 9.0], array_column($p['opening'], 'remaining'));
        $this->assertSame([21.0, 21.0, 10.5, 18.0], array_column($p['opening'], 'by_policy'), 'the other number is there too');

        $this->turnOn();   // no mode asked: the default

        $this->assertSame([self::LONG => 1200, self::APR => 1200, self::OCT => 1200, self::TAKER => 900], $this->openings());
    }

    public function test_an_allocation_that_does_not_count_does_not_make_the_old_numbers_the_default(): void
    {
        $this->policy();
        $this->leaveType(self::T, 9, 'Study Leave', 'LTY050', 9);
        $this->departmentGrant(self::T, 5, self::CASUAL, 12, 2025);      // another leave year
        $this->departmentGrant(self::T, 5, 9, 5, 2026);                  // a leave type the policy does not name
        $this->departmentGrant(self::T2, 7, self::CASUAL, 12, 2026);     // another organisation
        DB::table('hrms_leave_allocation')->insert(['employee_id' => null, 'department_id' => 5, 'leave_type_id' => self::CASUAL, 'year' => 2026, 'value' => 12, 'sub_institute_id' => self::T, 'deleted_at' => '2026-05-01 00:00:00']);

        $this->assertSame('policy', LeaveEngineSwitch::previewTurnOn(self::T, self::DAY)['default_mode']);

        // a person's own row of this year and this leave type is an allocation
        DB::table('hrms_leave_allocation')->insert(['employee_id' => self::LONG, 'department_id' => 5, 'leave_type_id' => self::CASUAL, 'year' => 2026, 'value' => 3, 'sub_institute_id' => self::T]);
        $this->assertSame('legacy', LeaveEngineSwitch::previewTurnOn(self::T, self::DAY)['default_mode']);
    }

    public function test_when_it_cannot_be_turned_on_yet_the_preview_still_has_the_modes_and_the_safe_default(): void
    {
        // no policy at all
        $p = LeaveEngineSwitch::previewTurnOn(self::T, self::DAY);

        $this->assertFalse($p['ready']);
        $this->assertSame('legacy', $p['default_mode']);
        $this->assertSame(['legacy', 'policy'], array_column($p['modes'], 'id'));
        $this->assertSame([], $p['opening']);
    }

    // ── turning on ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_in_policy_mode_each_person_opens_at_what_the_rules_gave_since_the_year_began_less_the_leave_already_taken(): void
    {
        $this->policy();

        $this->turnOn(['mode' => 'policy']);

        $this->assertSame($this->byPolicy(), $this->openings());
        $this->assertSame(4, $this->ledgerCount());

        $row = DB::table('hrms_leave_ledger')->where('user_id', self::TAKER)->first();
        $this->assertSame('opening', $row->kind);
        $this->assertSame('turn-on:2026-12-15', $row->ref_key, 'the key of an opening does not depend on the mode');
        $this->assertSame(self::DAY, substr((string) $row->effective_on, 0, 10));
        $this->assertSame('on', $this->setting(self::T, 'ms.leave.engine'));
        $this->assertSame(self::DAY, $this->setting(self::T, 'ms.leave.engine_from'));
    }

    public function test_in_legacy_mode_the_same_organisation_opens_at_nothing(): void
    {
        $this->policy();

        $this->turnOn(['mode' => 'legacy']);

        $this->assertSame($this->byLegacy(), $this->openings());
    }

    public function test_leave_booked_for_today_or_later_and_leave_of_the_year_before_is_not_taken_off_in_policy_mode(): void
    {
        $this->policy();

        $this->turnOn(['mode' => 'policy']);

        // Taker: 21 - 3 = 18. Not 21 - 3 - 1 (today) - 2 (20 Dec) - 5 (March) - 1 (unpaid) - 1 (rejected).
        $this->assertSame(1800, (new LeaveLedger())->openingFor(self::T, self::TAKER, self::CASUAL)['hundredths']);

        // and the engine takes today's day and the later two off itself, on their days
        $balance = fn (string $asOf): float => collect((new LeaveBalance())->forUser(self::T, self::TAKER, $asOf)['leave_types'])->firstWhere('leave_type_id', self::CASUAL)['balance'];
        $this->assertSame(17.0, $balance('2026-12-15'), '18 less the day booked for today');
        $this->assertSame(15.0, $balance('2026-12-21'), 'less the 2 pending days');
    }

    public function test_leave_dated_before_someone_joined_is_counted_on_the_day_they_joined_so_the_engine_takes_it_off_not_the_opening(): void
    {
        $this->policy();
        $this->person(self::T, 5, 'Fresh', 'Hire', 5, self::DAY);
        $this->leave(self::T, 5, self::CASUAL, '2026-12-10', '2026-12-10', 1.0);   // dated before the joining day: the balance charges it on the joining day, which is today

        // joined today, by the month: Dec, Jan, Feb, Mar = 4 of 12 months, 21 x 4 / 12 = 7 days; the leave is for "today", so the engine counts it itself
        $row = collect(LeaveEngineSwitch::previewTurnOn(self::T, self::DAY)['opening'])->firstWhere('person', 'Fresh Hire');
        $this->assertSame(7.0, $row['by_policy']);

        $this->turnOn(['mode' => 'policy']);

        $this->assertSame(700, (new LeaveLedger())->openingFor(self::T, 5, self::CASUAL)['hundredths']);
        $this->assertSame(6.0, collect((new LeaveBalance())->forUser(self::T, 5, self::DAY)['leave_types'])->firstWhere('leave_type_id', self::CASUAL)['balance']);
    }

    public function test_someone_who_took_more_than_the_rules_gave_opens_at_nothing_and_not_in_debt(): void
    {
        $this->policy();
        $this->leave(self::T, self::LONG, self::CASUAL, '2026-06-01', '2026-06-30', 25.0);

        $preview = collect(LeaveEngineSwitch::previewTurnOn(self::T, self::DAY)['opening'])->firstWhere('person', 'Long Serving');
        $this->assertSame(0.0, $preview['by_policy'], '21 given, 25 taken: nothing to open with, not minus 4');

        $this->turnOn(['mode' => 'policy']);

        $this->assertSame(0, (new LeaveLedger())->openingFor(self::T, self::LONG, self::CASUAL)['hundredths']);
    }

    public function test_the_opening_is_fresh_days_of_this_leave_year_so_the_year_end_rule_treats_it_like_any_of_this_years_days(): void
    {
        $this->policy();   // unused days expire at the year end
        $this->turnOn(['mode' => 'policy']);

        $balance = fn (string $asOf): array => collect((new LeaveBalance())->forUser(self::T, self::LONG, $asOf)['leave_types'])->firstWhere('leave_type_id', self::CASUAL);

        $this->assertSame(21.0, $balance('2026-12-15')['balance']);
        $this->assertSame(21.0, $balance('2026-12-15')['opening']);
        $after = $balance('2027-04-01');
        $this->assertSame(0.0, $after['carried_in'], 'the 21 opening days expired at the year end, like any other day of that year');
        $this->assertSame(21.0, $after['balance'], 'only the new year\'s grant');
    }

    public function test_the_opening_that_carries_over_carries_only_what_the_rules_allow(): void
    {
        $this->policy(['unused' => 'carry_cap', 'carry_cap' => 5]);
        $this->turnOn(['mode' => 'policy']);

        $after = collect((new LeaveBalance())->forUser(self::T, self::LONG, '2027-04-01')['leave_types'])->firstWhere('leave_type_id', self::CASUAL);

        $this->assertSame(5.0, $after['carried_in']);
        $this->assertSame(26.0, $after['balance']);
    }

    // ── repeating it, and a mode that is not one ───────────────────────────────────────────────────────────────────────────────────

    public function test_turning_on_again_changes_nothing_in_either_mode_and_the_second_ask_does_not_change_the_first_mode(): void
    {
        foreach (['policy' => $this->byPolicy(), 'legacy' => $this->byLegacy()] as $mode => $expected) {
            DB::table('hrms_leave_ledger')->delete();
            DB::table('tenant_setting')->delete();
            LeaveEngineSwitch::flush();
            if ($mode === 'policy') {
                $this->policy();
            }

            $this->turnOn(['mode' => $mode]);
            $rows = DB::table('hrms_leave_ledger')->orderBy('id')->get()->all();
            $settings = DB::table('tenant_setting')->orderBy('id')->get()->all();

            $this->turnOn(['mode' => $mode]);
            $this->turnOn(['mode' => $mode === 'policy' ? 'legacy' : 'policy']);
            $this->turnOn();

            $this->assertEquals($rows, DB::table('hrms_leave_ledger')->orderBy('id')->get()->all(), $mode);
            $this->assertEquals($settings, DB::table('tenant_setting')->orderBy('id')->get()->all(), $mode);
            $this->assertSame($expected, $this->openings(), $mode);
            $this->assertSame(4, $this->ledgerCount(), $mode);
        }
    }

    public function test_a_mode_that_is_not_one_is_the_default_and_never_an_error(): void
    {
        $this->policy();
        foreach ([['mode' => 'banana'], ['mode' => ''], ['mode' => null], ['mode' => 7], ['mode' => ['policy']], ['mode' => 'POLICY'], ['other' => 'policy'], []] as $options) {
            DB::table('hrms_leave_ledger')->delete();
            DB::table('tenant_setting')->delete();
            LeaveEngineSwitch::flush();

            $this->turnOn($options);

            $this->assertSame($this->byPolicy(), $this->openings(), 'no allocation: the default is the new rules: ' . json_encode($options));
        }

        // with an old allocation the default is the other one
        DB::table('hrms_leave_ledger')->delete();
        DB::table('tenant_setting')->delete();
        LeaveEngineSwitch::flush();
        $this->departmentGrant(self::T, 5, self::CASUAL, 12, 2026);
        $this->turnOn(['mode' => 'banana']);
        $this->assertSame([self::LONG => 1200, self::APR => 1200, self::OCT => 1200, self::TAKER => 900], $this->openings());
    }
}
