<?php

namespace Tests\Feature\ShiftSchedule;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Schedules tab's endpoints (contract sections 3.2, 3.3 and 3.6) through the real route stack: overview with its filters and counts, history, the drift choice,
 * department defaults and the organisation switches. Tenant isolation and the HR/admin gate are checked on every one.
 */
final class ScheduleApiTest extends TestCase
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
        DB::table('hrms_departments')->insert([
            ['id' => 5, 'sub_institute_id' => self::A, 'department' => 'Sales'], ['id' => 6, 'sub_institute_id' => self::A, 'department' => 'Support'],
            ['id' => 7, 'sub_institute_id' => self::B, 'department' => 'Theirs'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownShiftWorld();
        parent::tearDown();
    }

    private const OVERVIEW = '/api/attendance/admin/schedule-overview';

    /**
     * Four people in A: one unset, one on a shift, one with custom hours, one whose shift_id disagrees with the columns (drift). Plus one person of B.
     *
     * @return array{general:int,unset:int,onShift:int,custom:int,drift:int,other:int}
     */
    private function population(): array
    {
        $general = $this->shift(self::A, 'General', $this->monToFri(), ['color' => '#2563eb']);
        $unset = $this->staff(self::A, null, 5);
        $onShift = $this->staff(self::A, $this->monToFri(), 5, ['shift_id' => $general]);
        $custom = $this->staff(self::A, $this->monToFri('08:30', '17:30'), 6);
        $drift = $this->staff(self::A, $this->monToFri('09:35', '18:00'), 6, ['shift_id' => $general]);
        $other = $this->staff(self::B, $this->monToFri(), 7);

        return ['general' => $general, 'unset' => $unset, 'onShift' => $onShift, 'custom' => $custom, 'drift' => $drift, 'other' => $other];
    }

    // ── overview ────────────────────────────────────────────────────────────────────────────────────

    public function test_the_overview_classifies_every_person_and_counts_each_state(): void
    {
        $p = $this->population();

        $r = $this->getJson(self::OVERVIEW, $this->admin['h'])->assertOk();

        $this->assertSame(1, $r->json('status'));
        $byId = array_column($r->json('data.employees'), null, 'user_id');
        $this->assertEqualsCanonicalizing([$this->admin['id'], $p['unset'], $p['onShift'], $p['custom'], $p['drift']], array_keys($byId), 'only my organisation\'s people (the active ones, the signed-in admin included), never the other one');
        $this->assertSame('unset', $byId[$p['unset']]['kind']);
        $this->assertSame('shift', $byId[$p['onShift']]['kind']);
        $this->assertSame('General', $byId[$p['onShift']]['shift_name']);
        $this->assertSame('#2563eb', $byId[$p['onShift']]['shift_color']);
        $this->assertSame('custom', $byId[$p['custom']]['kind']);
        $this->assertTrue($byId[$p['drift']]['drift']);
        $this->assertFalse($byId[$p['onShift']]['drift']);
        $this->assertArrayHasKey('shift_week', $byId[$p['drift']]['drift_detail']);
        $this->assertArrayHasKey('own_week', $byId[$p['drift']]['drift_detail']);
        foreach (['user_id', 'name', 'employee_code', 'department_id', 'department_name', 'kind', 'shift_id', 'shift_name', 'shift_color', 'category', 'week', 'drift', 'drift_detail', 'source', 'since', 'pending_request'] as $key) {
            $this->assertArrayHasKey($key, $byId[$p['onShift']], $key);
        }
        $this->assertCount(7, $byId[$p['onShift']]['week']);
        $this->assertSame('Sales', $byId[$p['onShift']]['department_name']);
        $counts = $r->json('data.meta.counts');
        $this->assertSame(['all' => 5, 'unset' => 2, 'drift' => 1, 'custom' => 1, 'pending' => 0], array_intersect_key($counts, array_flip(['all', 'unset', 'drift', 'custom', 'pending'])));
        foreach (['page', 'per_page', 'total', 'total_pages'] as $key) $this->assertArrayHasKey($key, $r->json('data.meta'));
    }

    public function test_the_overview_filters_by_state_shift_department_and_search(): void
    {
        $p = $this->population();
        $ids = fn (string $query) => array_column($this->getJson(self::OVERVIEW.$query, $this->admin['h'])->assertOk()->json('data.employees'), 'user_id');

        $this->assertEqualsCanonicalizing([$this->admin['id'], $p['unset']], $ids('?state=unset'), 'the signed-in admin has no roster either');
        $this->assertSame([$p['drift']], $ids('?state=drift'));
        $this->assertSame([$p['custom']], $ids('?state=custom'));
        $this->assertEqualsCanonicalizing([$p['onShift'], $p['drift']], $ids('?shift_id='.$p['general']));
        $this->assertEqualsCanonicalizing([$p['unset'], $p['onShift']], $ids('?department_id=5'));
        $this->assertCount(5, $ids('?state=all'));
    }

    public function test_the_overview_pages(): void
    {
        $this->population();

        $r = $this->getJson(self::OVERVIEW.'?per_page=2&page=2', $this->admin['h'])->assertOk();

        $this->assertCount(2, $r->json('data.employees'));
        $this->assertSame(2, $r->json('data.meta.page'));
        $this->assertSame(2, $r->json('data.meta.per_page'));
        $this->assertSame(5, $r->json('data.meta.total'));
        $this->assertSame(3, $r->json('data.meta.total_pages'));
    }

    public function test_the_overview_leaves_out_people_who_are_gone(): void
    {
        $this->population();
        $this->staff(self::A, $this->monToFri(), 5, ['deleted_at' => now()]);   // soft-deleted: status stays 1
        $this->staff(self::A, $this->monToFri(), 5, ['status' => 0]);           // disabled

        $this->assertSame(5, $this->getJson(self::OVERVIEW, $this->admin['h'])->assertOk()->json('data.meta.total'), 'the four people and the admin: not the soft-deleted one, not the disabled one');
    }

    public function test_the_overview_is_for_hr_and_admin_and_never_crosses_organisations(): void
    {
        $p = $this->population();
        $employee = $this->person('employee', [], self::A);
        $hr = $this->person('hr_manager', [], self::A);

        $this->getJson(self::OVERVIEW, $employee['h'])->assertForbidden();
        $this->getJson(self::OVERVIEW, $hr['h'])->assertOk();
        $this->getJson(self::OVERVIEW, [])->assertStatus(401);
        $theirs = array_column($this->getJson(self::OVERVIEW, $this->adminB['h'])->assertOk()->json('data.employees'), 'user_id');
        $this->assertEqualsCanonicalizing([$this->adminB['id'], $p['other']], $theirs);
    }

    // ── history ─────────────────────────────────────────────────────────────────────────────────────

    public function test_history_lists_the_rows_newest_information_first_and_hides_other_organisations(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $person = $this->staff(self::A, $this->monToFri('10:00', '19:00'));
        $this->postJson('/api/shifts/assign', ['shift_id' => $general, 'employee_ids' => [$person]], $this->admin['h'])->assertOk();

        $r = $this->getJson('/api/attendance/admin/schedule-history?user_id='.$person, $this->admin['h'])->assertOk();

        $rows = $r->json('data');
        $this->assertCount(2, $rows, 'baseline and the shift');
        foreach (['id', 'kind', 'shift_id', 'shift_name', 'week', 'valid_from', 'valid_to', 'source', 'set_by_name', 'note'] as $key) {
            $this->assertArrayHasKey($key, $rows[0], $key);
        }
        $this->assertContains('baseline', array_column($rows, 'kind'));
        $this->assertContains('shift', array_column($rows, 'kind'));

        $foreign = $this->getJson('/api/attendance/admin/schedule-history?user_id='.$person, $this->adminB['h']);
        $this->assertContains($foreign->status(), [200, 404]);
        if ($foreign->status() === 200) $this->assertSame([], $foreign->json('data'), 'nothing of A\'s history leaks to B');
    }

    // ── drift ───────────────────────────────────────────────────────────────────────────────────────

    public function test_the_drift_choice_use_shift_applies_the_shifts_week(): void
    {
        $p = $this->population();

        $this->postJson('/api/attendance/admin/schedule-drift/resolve', ['user_id' => $p['drift'], 'choice' => 'use_shift'], $this->admin['h'])->assertOk();

        $this->assertSame($this->monToFri(), $this->planOf($p['drift']));
        $this->assertSame($p['general'], (int) DB::table('tbluser')->where('id', $p['drift'])->value('shift_id'));
        $this->assertNotEmpty($this->events('attendance.schedule_drift_resolved'));
    }

    public function test_the_drift_choice_keep_hours_keeps_the_columns_and_clears_shift_id(): void
    {
        $p = $this->population();
        $columnsBefore = $this->rosterOf($p['drift']);

        $this->postJson('/api/attendance/admin/schedule-drift/resolve', ['user_id' => $p['drift'], 'choice' => 'keep_hours'], $this->admin['h'])->assertOk();

        $this->assertSame($columnsBefore, $this->rosterOf($p['drift']), 'their own hours stay exactly as they were');
        $this->assertNull(DB::table('tbluser')->where('id', $p['drift'])->value('shift_id'));
        $open = array_values(array_filter($this->assignmentsOf($p['drift']), fn ($r) => $r['valid_to'] === null));
        $this->assertSame('custom', $open[0]['kind']);
        $this->assertNotEmpty($this->events('attendance.schedule_drift_resolved'));
    }

    public function test_the_drift_choice_is_validated_and_stays_inside_the_organisation(): void
    {
        $p = $this->population();
        $before = $this->snapshotUsers([$p['drift']]);

        $this->postJson('/api/attendance/admin/schedule-drift/resolve', ['user_id' => $p['drift'], 'choice' => 'shrug'], $this->admin['h'])->assertStatus(422);
        $foreign = $this->postJson('/api/attendance/admin/schedule-drift/resolve', ['user_id' => $p['drift'], 'choice' => 'use_shift'], $this->adminB['h']);
        $this->assertContains($foreign->status(), [403, 404, 422]);
        $this->assertSame($before, $this->snapshotUsers([$p['drift']]));
    }

    // ── department defaults ─────────────────────────────────────────────────────────────────────────

    public function test_saving_a_department_default_rewrites_nobody(): void
    {
        $p = $this->population();
        $early = $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));
        $before = $this->snapshotUsers([$p['unset'], $p['onShift'], $p['custom'], $p['drift']]);

        $this->putJson('/api/attendance/admin/department-defaults', ['department_id' => 5, 'shift_id' => $early], $this->admin['h'])->assertOk();

        $this->assertSame($before, $this->snapshotUsers([$p['unset'], $p['onShift'], $p['custom'], $p['drift']]), 'a default is for FUTURE hires only');
        $row = DB::table('hrms_department_shift_defaults')->where('sub_institute_id', self::A)->where('department_id', 5)->first();
        $this->assertSame($early, (int) $row->shift_id);
        $this->assertNotEmpty($this->events('attendance.shift_defaults_saved'));

        $list = $this->getJson('/api/attendance/admin/department-defaults', $this->admin['h'])->assertOk()->json('data');
        $sales = array_values(array_filter($list, fn ($d) => (int) $d['department_id'] === 5))[0];
        foreach (['department_id', 'department_name', 'employee_count', 'shift_id', 'shift_name'] as $key) $this->assertArrayHasKey($key, $sales, $key);
        $this->assertSame($early, (int) $sales['shift_id']);
        $this->assertSame('Early', $sales['shift_name']);
        $support = array_values(array_filter($list, fn ($d) => (int) $d['department_id'] === 6))[0];
        $this->assertNull($support['shift_id']);
        $this->assertNotContains(7, array_map('intval', array_column($list, 'department_id')), 'another organisation\'s department is not listed');
    }

    public function test_a_department_default_can_be_cleared_and_changed_in_place(): void
    {
        $early = $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));
        $late = $this->shift(self::A, 'Late', $this->monToFri('11:00', '20:00'));

        $this->putJson('/api/attendance/admin/department-defaults', ['department_id' => 5, 'shift_id' => $early], $this->admin['h'])->assertOk();
        $this->putJson('/api/attendance/admin/department-defaults', ['department_id' => 5, 'shift_id' => $late], $this->admin['h'])->assertOk();
        $this->assertSame(1, DB::table('hrms_department_shift_defaults')->where('department_id', 5)->count(), 'one default per department');
        $this->assertSame($late, (int) DB::table('hrms_department_shift_defaults')->where('department_id', 5)->value('shift_id'));

        $this->putJson('/api/attendance/admin/department-defaults', ['department_id' => 5, 'shift_id' => null], $this->admin['h'])->assertOk();
        $this->assertSame(0, DB::table('hrms_department_shift_defaults')->where('department_id', 5)->count());
    }

    public function test_a_department_default_cannot_name_another_organisations_department_or_shift(): void
    {
        $early = $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));
        $theirs = $this->shift(self::B, 'Theirs', $this->monToFri('06:00', '14:00'));

        $foreignDepartment = $this->putJson('/api/attendance/admin/department-defaults', ['department_id' => 7, 'shift_id' => $early], $this->admin['h']);
        $foreignShift = $this->putJson('/api/attendance/admin/department-defaults', ['department_id' => 5, 'shift_id' => $theirs], $this->admin['h']);

        $this->assertContains($foreignDepartment->status(), [404, 422]);
        $this->assertContains($foreignShift->status(), [404, 422]);
        $this->assertSame(0, DB::table('hrms_department_shift_defaults')->count());
    }

    public function test_department_defaults_are_for_hr_and_admin_only(): void
    {
        $early = $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));
        $employee = $this->person('employee', [], self::A);

        $this->getJson('/api/attendance/admin/department-defaults', $employee['h'])->assertForbidden();
        $this->putJson('/api/attendance/admin/department-defaults', ['department_id' => 5, 'shift_id' => $early], $employee['h'])->assertForbidden();
        $this->assertSame(0, DB::table('hrms_department_shift_defaults')->count());
    }

    // ── switches ────────────────────────────────────────────────────────────────────────────────────

    private const SETTINGS = '/api/attendance/admin/schedule-settings';

    public function test_the_switches_start_at_their_defaults(): void
    {
        $r = $this->getJson(self::SETTINGS, $this->admin['h'])->assertOk();

        $this->assertSame('gujarat_shops', $r->json('data.compliance_pack'));
        $this->assertFalse($r->json('data.grace_enabled'));
        $this->assertNull($r->json('data.grace_from'));
    }

    public function test_the_switches_are_stored_per_organisation_under_the_contract_keys(): void
    {
        $this->putJson(self::SETTINGS, ['compliance_pack' => 'osh_code', 'grace_enabled' => true, 'grace_from' => '2027-01'], $this->admin['h'])->assertOk();

        $stored = DB::table('tenant_setting')->where('sub_institute_id', self::A)->pluck('setting_value', 'setting_key')->all();
        $this->assertSame('osh_code', $stored['attendance.compliance_pack']);
        $this->assertContains((string) $stored['attendance.grace_enabled'], ['1', 'true']);
        $this->assertSame('2027-01', $stored['attendance.grace_from']);
        $this->assertNotEmpty($this->events('attendance.schedule_settings_saved'));
        $this->assertSame('osh_code', $this->getJson(self::SETTINGS, $this->admin['h'])->json('data.compliance_pack'));
        // B is untouched.
        $this->assertSame('gujarat_shops', $this->getJson(self::SETTINGS, $this->adminB['h'])->json('data.compliance_pack'));
        $this->assertFalse($this->getJson(self::SETTINGS, $this->adminB['h'])->json('data.grace_enabled'));
    }

    public function test_grace_cannot_start_before_next_month(): void
    {
        // Today is 2026-12-22: the first day of NEXT month is 2027-01-01. December itself, and any earlier month, would change a month payroll may already be reading.
        $this->putJson(self::SETTINGS, ['compliance_pack' => 'gujarat_shops', 'grace_enabled' => true, 'grace_from' => '2026-12'], $this->admin['h'])->assertStatus(422);
        $this->putJson(self::SETTINGS, ['compliance_pack' => 'gujarat_shops', 'grace_enabled' => true, 'grace_from' => '2026-06'], $this->admin['h'])->assertStatus(422);
        $this->assertSame(0, DB::table('tenant_setting')->where('setting_key', 'attendance.grace_from')->count(), 'a refused save stores nothing');

        $this->putJson(self::SETTINGS, ['compliance_pack' => 'gujarat_shops', 'grace_enabled' => true, 'grace_from' => '2027-01'], $this->admin['h'])->assertOk();
        $this->assertSame('2027-01', $this->getJson(self::SETTINGS, $this->admin['h'])->json('data.grace_from'));
    }

    public function test_an_unknown_pack_is_refused_and_the_switches_are_for_hr_and_admin(): void
    {
        $this->putJson(self::SETTINGS, ['compliance_pack' => 'made_up', 'grace_enabled' => false, 'grace_from' => null], $this->admin['h'])->assertStatus(422);
        $employee = $this->person('employee', [], self::A);

        $this->getJson(self::SETTINGS, $employee['h'])->assertForbidden();
        $this->putJson(self::SETTINGS, ['compliance_pack' => 'off', 'grace_enabled' => false, 'grace_from' => null], $employee['h'])->assertForbidden();
        $this->assertSame(0, DB::table('tenant_setting')->where('setting_key', 'like', 'attendance.%')->count());
    }
}
