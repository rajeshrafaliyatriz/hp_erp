<?php

namespace Tests\Feature\ShiftSchedule;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * /api/shifts (contract section 3.1), through the real route stack on in-memory sqlite: additive shapes, create / update with a weekly pattern, the compliance check, the
 * delete refusal, assign with preview, tenant isolation and the role gate. `FieldShiftTest` keeps covering the custom-field guard.
 */
final class ShiftApiTest extends TestCase
{
    use BuildsShiftWorld;

    /** @var array{id:int,profile:int,h:array<string,string>} */
    private array $admin;

    /** @var array{id:int,profile:int,h:array<string,string>} */
    private array $adminB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildShiftWorld();
        $this->admin = $this->fieldsAdmin(self::A);
        $this->adminB = $this->fieldsAdmin(self::B);
    }

    protected function tearDown(): void
    {
        $this->tearDownShiftWorld();
        parent::tearDown();
    }

    /** The seven {weekday,is_working,in_time,out_time} objects of a plain map. @param array<string,array{0:string,1:string}> $plan */
    private function days(array $plan): array
    {
        $out = [];
        foreach (self::$weekdays as $d) {
            $t = $plan[$d] ?? null;
            $out[] = ['weekday' => $d, 'is_working' => $t !== null, 'in_time' => $t[0] ?? null, 'out_time' => $t[1] ?? null];
        }

        return $out;
    }

    /** The usual week of the organisation: three active people on Monday to Friday (so "the usual working days" is unambiguous). */
    private function usualMonToFri(int $org): void
    {
        foreach (range(1, 3) as $i) $this->staff($org, $this->monToFri());
    }

    // ── index: only ever ADDS keys ──────────────────────────────────────────────────────────────────

    public function test_the_list_keeps_every_old_key_and_adds_category_days_warnings_and_people_count(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf(), ['color' => '#2563eb', 'code' => 'GEN']);
        $this->staff(self::A, $this->monToSatHalf(), null, ['shift_id' => $general]);
        $employee = $this->person('employee', [], self::A);

        $response = $this->getJson('/api/shifts', $employee['h'])->assertOk();

        $row = $response->json('data.0');
        foreach (['id', 'name', 'code', 'start_time', 'end_time', 'is_overnight', 'break_minutes', 'grace_minutes', 'color', 'description', 'status', 'created_at', 'updated_at', 'employee_count'] as $key) {
            $this->assertArrayHasKey($key, $row, "old key '$key' must still be there");
        }
        $this->assertSame('09:00', $row['start_time'], 'headline times keep their HH:MM shape');
        $this->assertSame('18:00', $row['end_time']);
        $this->assertSame(1, $row['employee_count']);
        $this->assertSame(1, $row['people_count'], 'people_count is an alias of employee_count');
        $this->assertSame('general', $row['category']);
        $this->assertCount(7, $row['days']);
        $this->assertSame(self::$weekdays, array_column($row['days'], 'weekday'));
        $sat = $row['days'][5];
        $this->assertTrue($sat['is_working']);
        $this->assertSame(['09:00', '14:00'], [$this->hm($sat['in_time']), $this->hm($sat['out_time'])], 'the Saturday half day is in the week');
        $this->assertFalse($row['days'][6]['is_working']);
        $this->assertIsArray($row['warnings']);
    }

    public function test_the_list_shows_compliance_warnings_with_their_citation(): void
    {
        $this->shift(self::A, 'Long day', ['monday' => ['08:00', '18:30']], ['break_minutes' => 0]);

        $warnings = $this->getJson('/api/shifts', $this->admin['h'])->assertOk()->json('data.0.warnings');

        $this->assertNotEmpty($warnings);
        foreach (['rule_id', 'weekday', 'message', 'citation'] as $key) $this->assertArrayHasKey($key, $warnings[0]);
        $this->assertSame('GJ-SEA-DAILY-10', $warnings[0]['rule_id']);
        $this->assertStringContainsString('s.12', $warnings[0]['citation']);
    }

    public function test_another_organisation_never_sees_my_shifts(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        $this->shift(self::B, 'Theirs', $this->monToFri('06:00', '14:00'));

        $names = array_column($this->getJson('/api/shifts', $this->adminB['h'])->assertOk()->json('data'), 'name');

        $this->assertSame(['Theirs'], $names);
    }

    // ── create / update ─────────────────────────────────────────────────────────────────────────────

    public function test_create_with_a_weekly_pattern_stores_seven_days_and_derives_the_headline(): void
    {
        $response = $this->postJson('/api/shifts', [
            'name' => 'Office', 'start_time' => '08:00', 'end_time' => '17:00', 'category' => 'general', 'break_minutes' => 60, 'grace_minutes' => 10,
            'days' => $this->days($this->monToSatHalf()),
        ], $this->admin['h'])->assertCreated();

        $id = (int) $response->json('data.id');
        $this->assertSame(7, DB::table('hrms_shift_days')->where('shift_id', $id)->count());
        $sat = DB::table('hrms_shift_days')->where('shift_id', $id)->where('weekday', 'saturday')->first();
        $this->assertSame([1, '09:00', '14:00'], [(int) $sat->is_working, $this->hm($sat->start_time), $this->hm($sat->end_time)]);
        $sun = DB::table('hrms_shift_days')->where('shift_id', $id)->where('weekday', 'sunday')->first();
        $this->assertSame(0, (int) $sun->is_working);
        $stored = DB::table('hrms_shifts')->where('id', $id)->first();
        $this->assertSame(['09:00', '18:00'], [$this->hm($stored->start_time), $this->hm($stored->end_time)], 'the headline comes from the first working weekday of days[], not from the posted start/end');
        $this->assertSame('general', $stored->category);
        $this->assertSame(self::A, (int) $stored->sub_institute_id);
        $this->assertIsArray($response->json('data.warnings'));
        $this->assertCount(7, $response->json('data.days'));
    }

    public function test_create_without_days_builds_the_week_on_the_organisations_usual_working_days(): void
    {
        foreach (range(1, 3) as $i) $this->staff(self::A, array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], ['09:00', '18:00']));
        $this->staff(self::A, $this->monToFri());

        $id = (int) $this->postJson('/api/shifts', ['name' => 'Plain', 'start_time' => '09:00', 'end_time' => '18:00'], $this->admin['h'])->assertCreated()->json('data.id');

        $working = DB::table('hrms_shift_days')->where('shift_id', $id)->where('is_working', 1)->orderBy('id')->pluck('weekday')->all();
        $this->assertSame(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], $working, 'three of four active people work Monday to Saturday: that is the usual pattern');
        $this->assertSame(7, DB::table('hrms_shift_days')->where('shift_id', $id)->count());
    }

    public function test_create_without_days_and_without_any_roster_uses_monday_to_friday(): void
    {
        $id = (int) $this->postJson('/api/shifts', ['name' => 'Plain', 'start_time' => '09:00', 'end_time' => '18:00'], $this->admin['h'])->assertCreated()->json('data.id');

        $this->assertSame(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], DB::table('hrms_shift_days')->where('shift_id', $id)->where('is_working', 1)->orderBy('id')->pluck('weekday')->all());
    }

    public function test_soft_deleted_people_do_not_decide_the_usual_week(): void
    {
        // 102 soft-deleted tenant-7 people keep status 1; the usual week must be read from people who are really there.
        foreach (range(1, 5) as $i) $this->staff(self::A, array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], ['09:00', '18:00']), null, ['deleted_at' => now()]);
        $this->staff(self::A, $this->monToFri());

        $id = (int) $this->postJson('/api/shifts', ['name' => 'Plain', 'start_time' => '09:00', 'end_time' => '18:00'], $this->admin['h'])->assertCreated()->json('data.id');

        $this->assertSame(5, DB::table('hrms_shift_days')->where('shift_id', $id)->where('is_working', 1)->count());
    }

    public function test_update_with_days_replaces_the_pattern_and_the_headline(): void
    {
        $id = $this->shift(self::A, 'General', $this->monToFri());

        $this->putJson("/api/shifts/{$id}", [
            'name' => 'General', 'start_time' => '09:00', 'end_time' => '18:00', 'days' => $this->days($this->monToSatHalf()),
        ], $this->admin['h'])->assertOk();

        $this->assertSame(7, DB::table('hrms_shift_days')->where('shift_id', $id)->count(), 'still seven rows, never eight');
        $sat = DB::table('hrms_shift_days')->where('shift_id', $id)->where('weekday', 'saturday')->first();
        $this->assertSame([1, '14:00'], [(int) $sat->is_working, $this->hm($sat->end_time)]);
    }

    public function test_a_response_after_a_write_carries_warnings_and_never_blocks_a_long_day(): void
    {
        // Warn only: a 12 hour day is saved, with warnings.
        $response = $this->postJson('/api/shifts', [
            'name' => 'Marathon', 'start_time' => '06:00', 'end_time' => '18:00', 'break_minutes' => 0, 'days' => $this->days(['monday' => ['06:00', '18:00']]),
        ], $this->admin['h'])->assertCreated();

        $this->assertNotEmpty($response->json('data.warnings'));
        $this->assertSame(1, DB::table('hrms_shifts')->where('name', 'Marathon')->count());
    }

    public function test_the_same_name_in_another_organisation_is_allowed_and_in_mine_is_refused(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        $this->postJson('/api/shifts', ['name' => 'General', 'start_time' => '09:00', 'end_time' => '18:00'], $this->admin['h'])->assertStatus(422);
        $this->assertSame(1, DB::table('hrms_shifts')->where('sub_institute_id', self::A)->count(), 'the refused duplicate was not stored');
        $this->postJson('/api/shifts', ['name' => 'General', 'start_time' => '09:00', 'end_time' => '18:00'], $this->adminB['h'])->assertCreated();
    }

    // ── check: compliance hints, no write ───────────────────────────────────────────────────────────

    public function test_check_returns_warnings_and_writes_nothing(): void
    {
        $before = [DB::table('hrms_shifts')->count(), DB::table('hrms_shift_days')->count()];

        $r = $this->postJson('/api/shifts/check', ['days' => $this->days(['monday' => ['08:00', '18:30']]), 'break_minutes' => 0], $this->admin['h'])->assertOk();

        $this->assertSame(1, $r->json('status'));
        $ids = array_column($r->json('data.warnings'), 'rule_id');
        $this->assertSame(['GJ-SEA-DAILY-10', 'GJ-SEA-REST-6H'], $ids, 'the same hand-computed answer as the unit test of the class');
        $this->assertSame($before, [DB::table('hrms_shifts')->count(), DB::table('hrms_shift_days')->count()]);
    }

    public function test_check_honours_the_pack_without_ever_claiming_which_one_governs(): void
    {
        $days = $this->days(['monday' => ['08:00', '17:30']]);

        $shops = array_column($this->postJson('/api/shifts/check', ['days' => $days, 'break_minutes' => 60, 'pack' => 'gujarat_shops'], $this->admin['h'])->assertOk()->json('data.warnings'), 'rule_id');
        $osh = $this->postJson('/api/shifts/check', ['days' => $days, 'break_minutes' => 60, 'pack' => 'osh_code'], $this->admin['h'])->assertOk();
        $off = $this->postJson('/api/shifts/check', ['days' => $days, 'break_minutes' => 60, 'pack' => 'off'], $this->admin['h'])->assertOk()->json('data.warnings');

        $this->assertSame([], $shops);
        $this->assertSame(['OSH-DAILY-8'], array_column($osh->json('data.warnings'), 'rule_id'));
        $this->assertSame([], $off);
        $this->assertDoesNotMatchRegularExpression('/prevail|precedence|supersed|governs/i', json_encode($osh->json()));
    }

    public function test_check_refuses_a_pack_that_does_not_exist_with_a_422_not_a_500(): void
    {
        $this->postJson('/api/shifts/check', ['days' => $this->days(['monday' => ['08:00', '18:00']]), 'pack' => 'made_up'], $this->admin['h'])->assertStatus(422);
    }

    // ── delete ──────────────────────────────────────────────────────────────────────────────────────

    public function test_a_shift_with_people_cannot_be_deleted_and_an_empty_one_can(): void
    {
        $busy = $this->shift(self::A, 'Busy', $this->monToFri());
        $this->staff(self::A, $this->monToFri(), null, ['shift_id' => $busy]);
        $empty = $this->shift(self::A, 'Empty', $this->monToFri('07:00', '15:00'));

        $refused = $this->deleteJson("/api/shifts/{$busy}", [], $this->admin['h'])->assertStatus(409);
        $this->assertSame(0, $refused->json('status'));
        $this->assertSame(1, $refused->json('employee_count'));
        $this->assertNull(DB::table('hrms_shifts')->where('id', $busy)->value('deleted_at'));

        $this->deleteJson("/api/shifts/{$empty}", [], $this->admin['h'])->assertOk();
        $this->assertNotNull(DB::table('hrms_shifts')->where('id', $empty)->value('deleted_at'));
    }

    // ── assign ──────────────────────────────────────────────────────────────────────────────────────

    public function test_assign_with_preview_returns_the_counts_and_writes_nothing(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf());
        $a = $this->staff(self::A);
        $b = $this->staff(self::A, $this->monToFri('10:00', '19:00'));
        $before = $this->snapshotUsers([$a, $b]);

        $r = $this->postJson('/api/shifts/assign', ['shift_id' => $general, 'employee_ids' => [$a, $b], 'preview' => true], $this->admin['h'])->assertOk();

        $this->assertSame(1, $r->json('status'));
        foreach (['employees', 'employees_touched', 'total_would_change', 'employees_left_alone', 'employees_left_alone_list', 'per_weekday', 'warnings'] as $key) {
            $this->assertArrayHasKey($key, $r->json('data'), $key);
        }
        $this->assertSame(2, $r->json('data.employees'));
        $this->assertSame(2, $r->json('data.employees_touched'));
        $this->assertSame($before, $this->snapshotUsers([$a, $b]));
        $this->assertSame(0, DB::table('hrms_shift_assignments')->count());
        $this->assertSame([], $this->events('attendance.shift_assigned'));
    }

    public function test_assign_writes_through_the_writer_and_keeps_the_old_response_keys(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf());
        $a = $this->staff(self::A);
        $b = $this->staff(self::A);

        $r = $this->postJson('/api/shifts/assign', ['shift_id' => $general, 'employee_ids' => [$a, $b]], $this->admin['h'])->assertOk();

        $this->assertSame(1, $r->json('status'));
        $this->assertIsString($r->json('message'));
        $this->assertSame(2, $r->json('updated'), 'the existing key the bulk bar reads');
        $this->assertSame(0, $r->json('unchanged'));
        $this->assertSame(0, $r->json('left_alone'));
        foreach ([$a, $b] as $id) {
            $this->assertSame($this->monToSatHalf(), $this->planOf($id));
            $this->assertSame($general, (int) DB::table('tbluser')->where('id', $id)->value('shift_id'));
        }
        $this->assertSame('shift_assign', array_values(array_filter($this->assignmentsOf($a), fn ($row) => $row['valid_to'] === null))[0]['source']);
        $this->assertNotEmpty($this->events('attendance.shift_assigned'), 'the old event still fires (contract section 4)');
        $this->assertNotEmpty($this->events('attendance.schedule_assigned'), 'and the new one');

        $again = $this->postJson('/api/shifts/assign', ['shift_id' => $general, 'employee_ids' => [$a, $b]], $this->admin['h'])->assertOk();
        $this->assertSame(0, $again->json('updated'));
        $this->assertSame(2, $again->json('unchanged'));
    }

    public function test_assign_can_be_limited_to_weekdays_and_respects_a_days_the_employee_chose(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToSatHalf());
        $p = $this->staff(self::A, $this->monToFri('10:00', '19:00') + ['saturday' => ['10:00', '15:00']]);
        DB::table('hrms_employee_roster_provenance')->insert(['sub_institute_id' => self::A, 'user_id' => $p, 'weekday' => 'saturday', 'source' => 'employee_request', 'source_ref_id' => 1, 'set_by' => $p, 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->postJson('/api/shifts/assign', ['shift_id' => $general, 'employee_ids' => [$p]], $this->admin['h'])->assertOk();
        $this->assertSame('10:00', $this->planOf($p)['saturday'][0], 'the employee\'s Saturday stands');
        $this->assertGreaterThanOrEqual(1, $r->json('left_alone'));

        $this->postJson('/api/shifts/assign', ['shift_id' => $general, 'employee_ids' => [$p], 'override_employee_hours' => true], $this->admin['h'])->assertOk();
        $this->assertSame('09:00', $this->planOf($p)['saturday'][0], 'with the override it is replaced');
    }

    // ── tenant isolation and gates ──────────────────────────────────────────────────────────────────

    public function test_another_organisation_cannot_touch_my_shift_or_my_people(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $mine = $this->staff(self::A, $this->monToFri('10:00', '19:00'));
        $before = $this->snapshotUsers([$mine]);

        $this->putJson("/api/shifts/{$general}", ['name' => 'Tampered', 'start_time' => '09:00', 'end_time' => '18:00'], $this->adminB['h'])->assertNotFound();
        $this->deleteJson("/api/shifts/{$general}", [], $this->adminB['h'])->assertNotFound();
        // B posts A's shift id: "not found" (existing behaviour), and nothing happens to A's person.
        $this->postJson('/api/shifts/assign', ['shift_id' => $general, 'employee_ids' => [$mine]], $this->adminB['h'])->assertNotFound();
        // B posts its OWN shift for A's person: the person is not B's, so nobody is updated.
        $theirs = $this->shift(self::B, 'Theirs', $this->monToFri('06:00', '14:00'));
        $r = $this->postJson('/api/shifts/assign', ['shift_id' => $theirs, 'employee_ids' => [$mine]], $this->adminB['h']);
        $this->assertSame(0, (int) $r->json('updated'));
        $this->assertSame($before, $this->snapshotUsers([$mine]));
        $this->assertSame('General', DB::table('hrms_shifts')->where('id', $general)->value('name'));
        $this->assertSame(0, DB::table('hrms_shift_assignments')->where('user_id', $mine)->count());
    }

    public function test_an_employee_may_read_shifts_but_not_write_check_or_assign(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $someone = $this->staff(self::A);
        $employee = $this->person('employee', [], self::A);

        $this->getJson('/api/shifts', $employee['h'])->assertOk();
        $this->postJson('/api/shifts', ['name' => 'X', 'start_time' => '09:00', 'end_time' => '18:00'], $employee['h'])->assertForbidden();
        $this->putJson("/api/shifts/{$general}", ['name' => 'X', 'start_time' => '09:00', 'end_time' => '18:00'], $employee['h'])->assertForbidden();
        $this->deleteJson("/api/shifts/{$general}", [], $employee['h'])->assertForbidden();
        $this->postJson('/api/shifts/assign', ['shift_id' => $general, 'employee_ids' => [$someone]], $employee['h'])->assertForbidden();
        $this->postJson('/api/shifts/check', ['days' => $this->days(['monday' => ['09:00', '18:00']])], $employee['h'])->assertForbidden();
        $this->assertSame([], $this->planOf($someone));
        $this->assertSame(1, DB::table('hrms_shifts')->count());
    }

    public function test_an_hr_manager_may_write(): void
    {
        $hr = $this->person('hr_manager', [], self::A);

        $this->postJson('/api/shifts', ['name' => 'HR made', 'start_time' => '09:00', 'end_time' => '18:00'], $hr['h'])->assertCreated();
    }

    public function test_a_request_without_a_token_is_refused(): void
    {
        $this->getJson('/api/shifts')->assertStatus(401);
        $this->postJson('/api/shifts/assign', ['shift_id' => 1, 'employee_ids' => [1]])->assertStatus(401);
    }
}
