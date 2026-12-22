<?php

namespace Tests\Feature\ShiftSchedule;

use App\Services\Attendance\RosterWriter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * RosterWriter (Track A's class, contract section 2): the ONE code path that writes the 21 tbluser roster columns and tbluser.shift_id.
 * Written from the contract, run on in-memory sqlite. Frozen clock: Tuesday 2026-12-22 10:00 (see BuildsShiftWorld).
 *
 * Each test states, in words, what it protects. The side effect is always read back from the table, never from the method's return value alone.
 */
final class RosterWriterTest extends TestCase
{
    use BuildsShiftWorld;

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(RosterWriter::class)) {
            $this->markTestSkipped('pending Track A: App\\Services\\Attendance\\RosterWriter is not on disk yet');
        }
        $this->buildShiftWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownShiftWorld();
        parent::tearDown();
    }

    private function writer(): RosterWriter
    {
        return app(RosterWriter::class);
    }

    /** @param  array<string,mixed>  $extra */
    private function applyShift(int $org, array $ids, int $shiftId, array $extra = [], string $source = 'shift_assign'): array
    {
        return $this->writer()->apply($org, $ids, ['shift_id' => $shiftId] + $extra, $source, null);
    }

    // ── apply: the shift's week reaches the columns, shift_id moves with it ─────────────────────────

    public function test_applying_a_shift_writes_its_week_and_shift_id_together(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf());
        $person = $this->staff(self::A);

        $result = $this->applyShift(self::A, [$person], $general);

        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['unchanged']);
        $this->assertSame(0, $result['left_alone']);
        $this->assertIsString($result['message']);
        $this->assertSame($this->monToSatHalf(), $this->planOf($person), 'Monday to Friday 09:00-18:00 and Saturday 09:00-14:00');
        $this->assertSame($general, (int) DB::table('tbluser')->where('id', $person)->value('shift_id'), 'shift_id and the columns are written in the same step (D6)');
        $roster = $this->rosterOf($person);
        $this->assertSame(0, (int) $roster['sunday']);
        $this->assertNull($roster['sunday_in_date'], 'a day off is flag 0 and NULL times, never 00:00:00');
        $this->assertNull($roster['sunday_out_date']);
    }

    public function test_the_current_assignment_row_is_the_one_with_no_end_date(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $person = $this->staff(self::A);

        $this->applyShift(self::A, [$person], $general);

        $open = array_values(array_filter($this->assignmentsOf($person), fn ($r) => $r['valid_to'] === null));
        $this->assertCount(1, $open, 'exactly one current row');
        $this->assertSame('shift', $open[0]['kind']);
        $this->assertSame($general, (int) $open[0]['shift_id']);
        $this->assertSame('shift_assign', $open[0]['source']);
        $this->assertSame(self::TODAY, substr((string) $open[0]['valid_from'], 0, 10), 'v1 takes effect immediately (D5)');
        $week = json_decode((string) $open[0]['week'], true);
        $this->assertCount(7, $week, 'the 7-day snapshot is a JSON string of seven objects');
        $this->assertSame(['weekday', 'is_working', 'in_time', 'out_time'], array_keys($week[0]));
        $this->assertSame('monday', $week[0]['weekday']);
        $this->assertSame('09:00', $week[0]['in_time']);
    }

    public function test_the_tenant_boundary_holds_for_people_and_for_shifts(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $foreignShift = $this->shift(self::B, 'Foreign', $this->monToFri('06:00', '14:00'));
        $mine = $this->staff(self::A);
        $theirs = $this->staff(self::B, ['monday' => ['10:00', '19:00']]);
        $before = $this->snapshotUsers([$theirs]);

        // Another organisation's person: not touched.
        $r = $this->applyShift(self::A, [$theirs], $general);
        $this->assertSame(0, $r['updated']);
        $this->assertSame($before, $this->snapshotUsers([$theirs]));

        // Another organisation's shift: refused (an exception or a zero), and never written to my person.
        try {
            $this->applyShift(self::A, [$mine], $foreignShift);
        } catch (\Throwable) {
            // a refusal by exception is as good as a refusal by count
        }
        $this->assertNull(DB::table('tbluser')->where('id', $mine)->value('shift_id'));
        $this->assertSame([], $this->planOf($mine));
    }

    // ── idempotence ─────────────────────────────────────────────────────────────────────────────────

    public function test_the_same_change_twice_is_a_no_op_the_second_time(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf());
        $person = $this->staff(self::A);

        $first = $this->applyShift(self::A, [$person], $general);
        $rowsAfterFirst = $this->assignmentsOf($person);
        $usersAfterFirst = $this->snapshotUsers([$person]);
        $second = $this->applyShift(self::A, [$person], $general);

        $this->assertSame(1, $first['updated']);
        $this->assertSame(0, $second['updated']);
        $this->assertSame(1, $second['unchanged'], 'identical week + shift is counted as unchanged');
        $this->assertSame($rowsAfterFirst, $this->assignmentsOf($person), 'no new history row, no touched row');
        $this->assertSame($usersAfterFirst, $this->snapshotUsers([$person]));
    }

    // ── history: the baseline row on the first change ───────────────────────────────────────────────

    public function test_the_first_change_keeps_the_old_hours_as_a_baseline_row(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $person = $this->staff(self::A, $this->monToFri('10:00', '19:00'), null, ['joined_date' => '2025-03-10']);

        $this->applyShift(self::A, [$person], $general);

        $rows = $this->assignmentsOf($person);
        $baseline = array_values(array_filter($rows, fn ($r) => $r['kind'] === 'baseline'));
        $this->assertCount(1, $baseline, 'one baseline row');
        $this->assertSame('baseline', $baseline[0]['source']);
        $this->assertNull($baseline[0]['shift_id']);
        $this->assertSame('2025-03-10', substr((string) $baseline[0]['valid_from'], 0, 10), 'valid_from = the joining date');
        $this->assertSame(self::YESTERDAY, substr((string) $baseline[0]['valid_to'], 0, 10), 'valid_to = yesterday');
        $old = array_column(json_decode((string) $baseline[0]['week'], true), null, 'weekday');
        $this->assertSame(['10:00', '19:00'], [$old['monday']['in_time'], $old['monday']['out_time']], 'the baseline holds the hours the person had BEFORE the change');
        $this->assertCount(2, $rows, 'baseline + the new current row');
        $this->assertSame('shift', array_values(array_filter($rows, fn ($r) => $r['valid_to'] === null))[0]['kind']);
    }

    public function test_a_person_without_a_joining_date_gets_the_year_2000_baseline_start(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $person = $this->staff(self::A, $this->monToFri('10:00', '19:00'));

        $this->applyShift(self::A, [$person], $general);

        $baseline = array_values(array_filter($this->assignmentsOf($person), fn ($r) => $r['kind'] === 'baseline'));
        $this->assertSame('2000-01-01', substr((string) $baseline[0]['valid_from'], 0, 10));
    }

    public function test_a_second_change_closes_the_previous_row_and_does_not_write_a_second_baseline(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $early = $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));
        $person = $this->staff(self::A, $this->monToFri('10:00', '19:00'));

        $this->applyShift(self::A, [$person], $general);
        Carbon::setTestNow('2026-12-23 10:00:00');
        $this->applyShift(self::A, [$person], $early);

        $rows = $this->assignmentsOf($person);
        $this->assertCount(3, $rows, 'baseline, General, Early');
        $this->assertCount(1, array_filter($rows, fn ($r) => $r['kind'] === 'baseline'));
        $open = array_values(array_filter($rows, fn ($r) => $r['valid_to'] === null));
        $this->assertCount(1, $open, 'exactly one current row');
        $this->assertSame($early, (int) $open[0]['shift_id']);
        $closedGeneral = array_values(array_filter($rows, fn ($r) => (int) $r['shift_id'] === $general))[0];
        $this->assertNotNull($closedGeneral['valid_to'], 'the General row was closed');
        $this->assertLessThanOrEqual('2026-12-23', substr((string) $closedGeneral['valid_to'], 0, 10));
    }

    // ── employee-set days ───────────────────────────────────────────────────────────────────────────

    private function employeeChoseSaturday(int $org, int $userId): void
    {
        DB::table('hrms_employee_roster_provenance')->insert([
            'sub_institute_id' => $org, 'user_id' => $userId, 'weekday' => 'saturday', 'source' => 'employee_request', 'source_ref_id' => 1, 'set_by' => $userId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_an_employee_chosen_weekday_is_left_alone_and_counted(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf());
        $person = $this->staff(self::A, $this->monToFri('10:00', '19:00') + ['saturday' => ['10:00', '15:00']]);
        $this->employeeChoseSaturday(self::A, $person);

        $result = $this->applyShift(self::A, [$person], $general);

        $roster = $this->rosterOf($person);
        $this->assertSame('10:00:00', $roster['saturday_in_date'], 'Saturday is the employee\'s own choice: not overwritten');
        $this->assertSame('15:00:00', $roster['saturday_out_date']);
        $this->assertSame('09:00:00', $roster['monday_in_date'], 'the other days did take the shift');
        $this->assertSame(1, $result['updated']);
        $this->assertGreaterThanOrEqual(1, $result['left_alone'], 'the skip is reported, not silent');
    }

    public function test_preview_reports_who_would_be_left_alone_and_writes_nothing(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf());
        $chosen = $this->staff(self::A, $this->monToFri('10:00', '19:00') + ['saturday' => ['10:00', '15:00']]);
        $this->employeeChoseSaturday(self::A, $chosen);
        $plain = $this->staff(self::A);
        $before = $this->snapshotUsers([$chosen, $plain]);
        $provBefore = DB::table('hrms_employee_roster_provenance')->get()->all();
        $assignBefore = DB::table('hrms_shift_assignments')->count();

        $p = $this->writer()->preview(self::A, [$chosen, $plain], ['shift_id' => $general]);

        foreach (['employees', 'employees_touched', 'total_would_change', 'employees_left_alone', 'employees_left_alone_list', 'per_weekday', 'warnings'] as $key) {
            $this->assertArrayHasKey($key, $p, "preview has '$key'");
        }
        $this->assertSame(2, $p['employees']);
        $this->assertSame(2, $p['employees_touched']);
        $this->assertSame(1, $p['employees_left_alone']);
        $this->assertSame([['user_id' => $chosen, 'weekdays' => ['saturday']]], $p['employees_left_alone_list']);
        $this->assertSame($before, $this->snapshotUsers([$chosen, $plain]), 'preview writes nothing to tbluser');
        $this->assertEquals($provBefore, DB::table('hrms_employee_roster_provenance')->get()->all(), 'nor to the provenance');
        $this->assertSame($assignBefore, DB::table('hrms_shift_assignments')->count(), 'nor to the history');
        $this->assertSame([], $this->events('attendance.schedule_assigned'), 'and nothing is audited as done');
    }

    public function test_override_takes_the_employee_chosen_day_and_restamps_it(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf());
        $person = $this->staff(self::A, $this->monToFri('10:00', '19:00') + ['saturday' => ['10:00', '15:00']]);
        $this->employeeChoseSaturday(self::A, $person);

        $result = $this->applyShift(self::A, [$person], $general, ['override_employee_hours' => true]);

        $this->assertSame('09:00:00', $this->rosterOf($person)['saturday_in_date']);
        $this->assertSame('14:00:00', $this->rosterOf($person)['saturday_out_date']);
        $this->assertSame(0, $result['left_alone']);
        $this->assertNotContains('employee_request', DB::table('hrms_employee_roster_provenance')->where('user_id', $person)->where('weekday', 'saturday')->pluck('source')->all(), 'a stale "employee chose this" must not survive the override');
    }

    public function test_only_the_named_weekdays_are_written(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf());
        $person = $this->staff(self::A, $this->monToFri('10:00', '19:00'));

        $this->applyShift(self::A, [$person], $general, ['weekdays' => ['saturday']]);

        $roster = $this->rosterOf($person);
        $this->assertSame('10:00:00', $roster['monday_in_date'], 'Monday was not named: untouched');
        $this->assertSame(1, (int) $roster['saturday']);
        $this->assertSame('09:00:00', $roster['saturday_in_date']);
        $this->assertSame('14:00:00', $roster['saturday_out_date']);
    }

    public function test_a_custom_week_is_written_and_clears_shift_id(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $person = $this->staff(self::A);
        $this->applyShift(self::A, [$person], $general);
        $custom = [
            ['weekday' => 'monday', 'is_working' => true, 'in_time' => '08:30', 'out_time' => '17:30'],
            ['weekday' => 'wednesday', 'is_working' => true, 'in_time' => '08:30', 'out_time' => '17:30'],
        ];

        $this->writer()->apply(self::A, [$person], ['week' => $custom], 'hr_directory', null);

        $this->assertSame(['monday' => ['08:30', '17:30'], 'wednesday' => ['08:30', '17:30']], $this->planOf($person));
        $this->assertNull(DB::table('tbluser')->where('id', $person)->value('shift_id'), 'custom hours belong to no shift');
        $open = array_values(array_filter($this->assignmentsOf($person), fn ($r) => $r['valid_to'] === null));
        $this->assertSame('custom', $open[0]['kind']);
        $this->assertNull($open[0]['shift_id']);
    }

    public function test_each_person_is_written_in_their_own_transaction(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $ok = $this->staff(self::A);
        $missing = 987654;

        $result = $this->applyShift(self::A, [$ok, $missing], $general);

        $this->assertSame(1, $result['updated'], 'the person who exists is written even though another id does not exist');
        $this->assertSame($general, (int) DB::table('tbluser')->where('id', $ok)->value('shift_id'));
    }

    // ── audit ───────────────────────────────────────────────────────────────────────────────────────

    public function test_applying_is_audited_with_the_before_and_after_week(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $person = $this->staff(self::A, $this->monToFri('10:00', '19:00'));

        $this->applyShift(self::A, [$person], $general);

        $events = $this->events('attendance.schedule_assigned');
        $this->assertNotEmpty($events, 'attendance.schedule_assigned is recorded');
        $dump = json_encode([$events, DB::table('g2g_audit_change')->get()]);
        $this->assertStringContainsString('10:00', $dump, 'the before-image (the hours the person had) is in the audit');
        $this->assertStringContainsString('09:00', $dump, 'and the after-image');
    }

    // ── current(): what a person is ─────────────────────────────────────────────────────────────────

    public function test_current_says_unset_for_a_person_with_no_roster(): void
    {
        $person = $this->staff(self::A);

        $c = $this->writer()->current(self::A, $person);

        $this->assertSame('unset', $c['kind']);
        $this->assertNull($c['shift_id']);
        $this->assertFalse($c['drift']);
        $this->assertCount(7, $c['week']);
        foreach (['kind', 'shift_id', 'shift_name', 'color', 'category', 'week', 'drift', 'drift_detail', 'source', 'since'] as $key) {
            $this->assertArrayHasKey($key, $c);
        }
    }

    public function test_current_says_shift_when_the_columns_match_the_shift(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri(), ['color' => '#2563eb', 'category' => 'general']);
        $person = $this->staff(self::A);
        $this->applyShift(self::A, [$person], $general);

        $c = $this->writer()->current(self::A, $person);

        $this->assertSame('shift', $c['kind']);
        $this->assertSame($general, $c['shift_id']);
        $this->assertSame('General', $c['shift_name']);
        $this->assertSame('#2563eb', $c['color']);
        $this->assertSame('general', $c['category']);
        $this->assertFalse($c['drift']);
    }

    public function test_current_says_custom_for_hours_that_match_no_shift_and_no_shift_id(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        $person = $this->staff(self::A, $this->monToFri('09:35', '18:00'));

        $c = $this->writer()->current(self::A, $person);

        $this->assertSame('custom', $c['kind']);
        $this->assertNull($c['shift_id']);
        $this->assertFalse($c['drift']);
    }

    public function test_a_shift_id_that_disagrees_with_the_columns_is_shown_as_drift_and_never_fixed(): void
    {
        // 6 of the 11 people with a shift today (tenant 6): General says 09:00, their own Monday says 09:35.
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $person = $this->staff(self::A, $this->monToFri('09:35', '18:00'), null, ['shift_id' => $general]);
        $before = $this->snapshotUsers([$person]);

        $c = $this->writer()->current(self::A, $person);

        $this->assertTrue($c['drift']);
        $this->assertSame($general, $c['shift_id']);
        $this->assertIsArray($c['drift_detail']);
        $this->assertArrayHasKey('shift_week', $c['drift_detail']);
        $this->assertArrayHasKey('own_week', $c['drift_detail']);
        $mon = array_column($c['week'], null, 'weekday')['monday'];
        $this->assertSame('09:35', $mon['in_time'], 'the roster drives behaviour: the week shown is the person\'s own');
        $this->assertSame($before, $this->snapshotUsers([$person]), 'reading never repairs it (D6)');
    }

    // ── reconcileFromColumns: after a legacy writer ─────────────────────────────────────────────────

    public function test_reconcile_records_history_and_provenance_but_writes_no_tbluser_column(): void
    {
        $person = $this->staff(self::A, $this->monToFri('09:00', '18:00'), null, ['joined_date' => '2025-06-01']);
        // A legacy writer (Blade form, CSV import) changed the columns on its own.
        DB::table('tbluser')->where('id', $person)->update($this->columns($this->monToFri('08:00', '16:00')));
        $before = $this->snapshotUsers([$person]);

        $this->writer()->reconcileFromColumns(self::A, $person, 'import', null);

        $this->assertSame($before, $this->snapshotUsers([$person]), 'reconcile writes NO tbluser column');
        $open = array_values(array_filter($this->assignmentsOf($person), fn ($r) => $r['valid_to'] === null));
        $this->assertCount(1, $open, 'a current history row now exists');
        $week = array_column(json_decode((string) $open[0]['week'], true), null, 'weekday');
        $this->assertSame(['08:00', '16:00'], [$week['monday']['in_time'], $week['monday']['out_time']], 'it holds the CURRENT columns');
        $this->assertSame('import', $open[0]['source']);
        $sources = DB::table('hrms_employee_roster_provenance')->where('user_id', $person)->pluck('source')->unique()->values()->all();
        $this->assertSame(['import'], $sources, 'provenance says "import" (the constant finally has a caller)');
    }

    public function test_reconcile_twice_changes_nothing_the_second_time(): void
    {
        $person = $this->staff(self::A, $this->monToFri('08:00', '16:00'));
        $this->writer()->reconcileFromColumns(self::A, $person, 'import', null);
        $rows = $this->assignmentsOf($person);
        $prov = DB::table('hrms_employee_roster_provenance')->get()->all();

        $this->writer()->reconcileFromColumns(self::A, $person, 'import', null);

        $this->assertSame($rows, $this->assignmentsOf($person));
        $this->assertEquals($prov, DB::table('hrms_employee_roster_provenance')->get()->all());
    }

    // ── weekFor: effective-dated ────────────────────────────────────────────────────────────────────

    private function historyRow(int $person, string $kind, array $days, string $from, ?string $to, string $source = 'shift_assign'): void
    {
        $week = [];
        foreach (self::$weekdays as $d) {
            $t = $days[$d] ?? null;
            $week[] = ['weekday' => $d, 'is_working' => $t !== null, 'in_time' => $t[0] ?? null, 'out_time' => $t[1] ?? null];
        }
        DB::table('hrms_shift_assignments')->insert([
            'sub_institute_id' => self::A, 'user_id' => $person, 'shift_id' => null, 'kind' => $kind, 'week' => json_encode($week), 'valid_from' => $from, 'valid_to' => $to,
            'source' => $source, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_week_for_reads_the_row_that_was_in_force_on_that_date(): void
    {
        $person = $this->staff(self::A, $this->monToFri('08:00', '16:00'));
        $this->historyRow($person, 'baseline', $this->monToFri('10:00', '19:00'), '2025-01-01', '2026-12-21', 'baseline');
        $this->historyRow($person, 'custom', $this->monToFri('08:00', '16:00'), '2026-12-22', null);

        $mondayOf = fn (string $date) => array_column($this->writer()->weekFor(self::A, $person, Carbon::parse($date)), null, 'weekday')['monday']['in_time'];

        $this->assertSame('10:00', $mondayOf('2026-12-10'), 'before the change: the baseline');
        $this->assertSame('10:00', $mondayOf('2026-12-21'), 'the last day of the baseline');
        $this->assertSame('08:00', $mondayOf('2026-12-22'), 'the first day of the new row');
        $this->assertSame('08:00', $mondayOf('2027-01-15'), 'an open row covers the future');
    }

    public function test_week_for_falls_back_to_the_columns_when_there_is_no_history(): void
    {
        $person = $this->staff(self::A, $this->monToSatHalf());

        $week = $this->writer()->weekFor(self::A, $person, Carbon::parse('2026-12-10'));

        $this->assertCount(7, $week);
        $byDay = array_column($week, null, 'weekday');
        $this->assertSame('14:00', $byDay['saturday']['out_time']);
        $this->assertFalse($byDay['sunday']['is_working']);
    }

    // ── forHire: offer hours, then the department default, then nothing ─────────────────────────────

    /** An organisation whose usual week is Monday to Saturday (so a "custom week on the usual working days" has a visible answer). */
    private function usualMonToSat(int $org): void
    {
        foreach (range(1, 3) as $i) $this->staff($org, array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], ['09:00', '18:00']));
    }

    public function test_hire_with_offer_hours_that_match_a_shift_gets_that_shift(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));
        $person = $this->staff(self::A);

        $r = $this->writer()->forHire(self::A, $person, '09:00', '18:00', null, null);

        $this->assertNotNull($r);
        $this->assertSame($general, (int) DB::table('tbluser')->where('id', $person)->value('shift_id'));
        $this->assertSame($this->monToFri(), $this->planOf($person));
        $this->assertSame('shift', $this->writer()->current(self::A, $person)['kind']);
    }

    public function test_hire_with_offer_hours_that_match_no_shift_gets_a_custom_week_on_the_usual_days(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        $this->usualMonToSat(self::A);
        $person = $this->staff(self::A);

        $r = $this->writer()->forHire(self::A, $person, '08:30', '17:30', null, null);

        $this->assertNotNull($r);
        $this->assertNull(DB::table('tbluser')->where('id', $person)->value('shift_id'));
        $this->assertSame(array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], ['08:30', '17:30']), $this->planOf($person), 'the offer hours on the organisation\'s usual Monday-Saturday');
        $this->assertSame('custom', $this->writer()->current(self::A, $person)['kind']);
    }

    public function test_offer_hours_do_not_match_a_shift_that_has_a_different_saturday(): void
    {
        // General works Saturday 09:00-14:00; the offer says 09:00-18:00 every day. Not "all working weekdays have exactly these times".
        $this->shift(self::A, 'General', $this->monToSatHalf());
        $this->usualMonToSat(self::A);
        $person = $this->staff(self::A);

        $this->writer()->forHire(self::A, $person, '09:00', '18:00', null, null);

        $this->assertNull(DB::table('tbluser')->where('id', $person)->value('shift_id'));
        $this->assertSame('18:00', $this->planOf($person)['saturday'][1], 'Saturday follows the OFFER, not the shift');
    }

    public function test_hire_without_offer_hours_gets_the_department_default_shift(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $early = $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));
        DB::table('hrms_department_shift_defaults')->insert(['sub_institute_id' => self::A, 'department_id' => 5, 'shift_id' => $early, 'created_at' => now(), 'updated_at' => now()]);
        $person = $this->staff(self::A, null, 5);

        $r = $this->writer()->forHire(self::A, $person, null, null, 5, null);

        $this->assertNotNull($r);
        $this->assertSame($early, (int) DB::table('tbluser')->where('id', $person)->value('shift_id'));
        $this->assertNotSame($general, (int) DB::table('tbluser')->where('id', $person)->value('shift_id'));
        $this->assertSame($this->monToFri('07:00', '15:00'), $this->planOf($person));
    }

    public function test_offer_hours_win_over_the_department_default(): void
    {
        $early = $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));
        DB::table('hrms_department_shift_defaults')->insert(['sub_institute_id' => self::A, 'department_id' => 5, 'shift_id' => $early, 'created_at' => now(), 'updated_at' => now()]);
        $this->usualMonToSat(self::A);
        $person = $this->staff(self::A, null, 5);

        $this->writer()->forHire(self::A, $person, '10:00', '19:00', 5, null);

        $this->assertNull(DB::table('tbluser')->where('id', $person)->value('shift_id'));
        $this->assertSame('10:00', $this->planOf($person)['monday'][0], 'order is: offer hours, then the department default (contract section 2)');
    }

    public function test_a_hire_with_nothing_to_go_on_stays_unset_and_no_hours_are_invented(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        $person = $this->staff(self::A, null, 5);
        $before = $this->snapshotUsers([$person]);

        $r = $this->writer()->forHire(self::A, $person, null, null, 5, null);

        $this->assertNull($r, 'null: nothing was written');
        $this->assertSame($before, $this->snapshotUsers([$person]));
        $this->assertSame([], $this->assignmentsOf($person));
        $this->assertSame('unset', $this->writer()->current(self::A, $person)['kind']);
    }

    public function test_one_offer_time_alone_is_not_enough_to_invent_the_other(): void
    {
        $this->usualMonToSat(self::A);
        $person = $this->staff(self::A);

        $r = $this->writer()->forHire(self::A, $person, '09:00', null, null, null);

        $this->assertNull($r);
        $this->assertSame([], $this->planOf($person));
    }

    public function test_a_department_default_of_another_organisation_is_ignored(): void
    {
        $foreign = $this->shift(self::B, 'Foreign', $this->monToFri('06:00', '14:00'));
        DB::table('hrms_department_shift_defaults')->insert(['sub_institute_id' => self::B, 'department_id' => 5, 'shift_id' => $foreign, 'created_at' => now(), 'updated_at' => now()]);
        $person = $this->staff(self::A, null, 5);

        $r = $this->writer()->forHire(self::A, $person, null, null, 5, null);

        $this->assertNull($r);
        $this->assertNull(DB::table('tbluser')->where('id', $person)->value('shift_id'));
    }
}
