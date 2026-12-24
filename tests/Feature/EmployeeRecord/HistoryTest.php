<?php

namespace Tests\Feature\EmployeeRecord;

use App\Domain\Audit\Adopt\EmployeeChanges;
use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditSchema;
use App\Domain\EmployeeRecord\HistoryGroups;
use App\Domain\EmployeeRecord\HistoryReader;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What changed on a person's record (CONTRACT 4.6): the newest-first list, the nine groups, one item for one change however many places recorded it, names instead of ids, no value of a personal
 * field, the transfer reason for HR only, 30 to a page with a marker, and `recorded_since` for each group.
 *
 * The entries are real: they are written by the same classes the application writes them with (the Employee Directory's EmployeeChanges, Audit::event, the event recorder, the Employee record's
 * own services); only the rows the application does not write yet (an address change, which needs the shared patch of the audit catalogue) are inserted as the store would hold them.
 */
class HistoryTest extends TestCase
{
    use BuildsEmployeeRecordWorld;

    private int $sales;

    private int $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRecordWorld();
        $this->buildAuditStore();

        Schema::create('s_mobility_transfers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('from_department_id')->nullable();
            $t->unsignedBigInteger('to_department_id')->nullable();
            $t->string('from_department')->nullable();
            $t->string('to_department')->nullable();
            $t->unsignedBigInteger('from_location_id')->nullable();
            $t->unsignedBigInteger('to_location_id')->nullable();
            $t->string('from_location')->nullable();
            $t->string('to_location')->nullable();
            $t->date('effective_date')->nullable();
            $t->string('status')->default('Pending');
            $t->text('remarks')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('org_designation', function ($t) {
            $t->id();
            $t->string('branch')->nullable();
            $t->string('level')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('designation')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('org_locations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name');
        });
        Schema::create('hrms_shifts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole');
        });

        $this->sales = $this->makeDepartment(self::T1, 'Sales');
        $this->finance = $this->makeDepartment(self::T1, 'Finance');
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------------------------------------------------------------

    private function url(int $person = self::ASHA, string $query = ''): string
    {
        return "/api/employee-record/{$person}/history{$query}";
    }

    /** @return array<string, mixed> the `data` of one read */
    private function history(int $person = self::ASHA, int $as = self::HIRA, string $query = ''): array
    {
        return $this->api('GET', $this->url($person, $query), $as)->assertOk()->json('data');
    }

    /** @return list<array<string, mixed>> */
    private function items(int $person = self::ASHA, int $as = self::HIRA, string $query = ''): array
    {
        return $this->history($person, $as, $query)['items'];
    }

    private static function z(string $moment): string
    {
        return str_replace(' ', 'T', $moment) . '+00:00';
    }

    /** One Employee Directory save at a moment: the row is written and the audit entry is made the way the Directory makes it. */
    private function directorySave(int $person, string $at, array $written, int $actor = self::HIRA): void
    {
        $this->at($at);
        $before = EmployeeChanges::snapshot($person, self::T1);
        DB::table('tbluser')->where('id', $person)->update($written);
        EmployeeChanges::record(self::T1, $actor, $person, $before, $written);
    }

    /** An audit entry with its changes, as the audit store holds it. `$changes`: [field_key, label, old, new] with the optional fifth value a classification. */
    private function stored(string $type, string $at, array $changes = [], array $event = []): int
    {
        $tenant = $event['sub_institute_id'] ?? self::T1;
        $id = (int) DB::table('g2g_event')->insertGetId(array_merge([
            'event_uuid' => (string) Str::uuid(), 'type' => $type, 'sub_institute_id' => $tenant, 'entity_type' => 'employee', 'entity_id' => self::ASHA,
            'actor_id' => self::HIRA, 'payload' => json_encode(['v' => 1]), 'occurred_at' => $at . '.000', 'recorded_at' => $at . '.000',
            'module' => 'hrms', 'tier' => 'business', 'outcome' => 'success', 'actor_kind' => 'user', 'actor_label' => 'Hira Mehta',
            'subject_label' => 'Asha Patel', 'subject_user_id' => self::ASHA, 'summary' => 'A change.', 'data_quality' => 'full',
        ], $event));

        foreach (array_values($changes) as $position => $change) {
            $class = $change[4] ?? 'full';
            DB::table('g2g_audit_change')->insert([
                'sub_institute_id' => $tenant, 'event_id' => $id, 'position' => $position, 'field_key' => $change[0], 'field_label' => $change[1], 'value_type' => 'text',
                'change_kind' => 'changed', 'classification' => $class,
                'old_raw' => $class === 'full' ? $change[2] : null, 'new_raw' => $class === 'full' ? $change[3] : null,
                'old_display' => $class === 'full' ? $change[2] : null, 'new_display' => $class === 'full' ? $change[3] : null,
            ]);
        }

        return $id;
    }

    private function transfer(int $person, string $at, array $over = []): int
    {
        return (int) DB::table('s_mobility_transfers')->insertGetId($over + [
            'sub_institute_id' => self::T1, 'user_id' => $person, 'from_department_id' => $this->sales, 'to_department_id' => $this->finance,
            'from_department' => 'Sales', 'to_department' => 'Finance', 'effective_date' => substr($at, 0, 10), 'status' => 'Completed',
            'remarks' => 'Moved to cover the month-end close', 'created_by' => self::HIRA, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function designation(int $person, string $at, array $over = []): int
    {
        return (int) DB::table('org_designation')->insertGetId($over + [
            'sub_institute_id' => self::T1, 'user_id' => $person, 'designation' => 'Senior Analyst', 'level' => 'L4', 'branch' => 'Main', 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    /** The manager of a person is changed through the org chart: the event recorder is the only writer. */
    private function reportingLine(int $person, ?int $manager, string $at, int $actor = self::HIRA): int
    {
        $this->at($at);

        return app(EventRecorder::class)->record('employee_reporting_line.changed', self::T1, 'employee', $person, $actor, ['manager_id' => $manager]);
    }

    private function promotion(int $person, string $at, array $payload = []): int
    {
        $this->at($at);

        return app(EventRecorder::class)->record('employee.role_assigned', self::T1, 'employee', $person, self::HIRA, $payload + [
            'source' => 'mobility.promotion', 'promotion_id' => 7, 'current_designation' => 'Analyst', 'proposed_designation' => 'Senior Analyst', 'proposed_grade' => 'L4', 'jobrole_id' => null,
        ]);
    }

    private function audit(string $type, string $at, array $before, array $after, int $person = self::ASHA, int $actor = self::HIRA): int
    {
        $this->at($at);

        return Audit::event($type)->tenant(self::T1)->actor($actor)->subject('employee', $person)->subjectUser($person)->change($before, $after)->write();
    }

    // ---- nothing, and the whole shape ------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_person_with_no_entries_reads_an_empty_list_and_every_group_without_a_start(): void
    {
        $this->api('GET', $this->url(), self::HIRA)->assertOk()->assertExactJson([
            'status' => 1,
            'message' => 'History loaded.',
            'data' => ['items' => [], 'next_cursor' => null, 'recorded_since' => array_fill_keys(HistoryGroups::ALL, null)],
        ]);

        $this->assertSame(
            ['profile', 'address', 'job', 'reporting', 'status', 'schedule', 'transfer', 'emergency', 'responsibility'],
            array_keys($this->history()['recorded_since'])
        );
    }

    public function test_an_item_has_exactly_the_keys_of_the_contract_and_no_internal_ones(): void
    {
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['first_name' => 'Ashaa']);

        $item = $this->items()[0];

        $this->assertSame(['id', 'group', 'occurred_at', 'title', 'changes', 'note', 'actor'], array_keys($item));
        $this->assertSame(['label', 'from', 'to', 'hidden'], array_keys($item['changes'][0]));
        $this->assertSame(['id', 'name'], array_keys($item['actor']));
    }

    public function test_a_profile_save_is_one_item_with_the_time_the_actor_and_the_words(): void
    {
        $id = $this->audit('employee.updated', '2026-12-20 09:30:00', ['first_name' => 'Asha'], ['first_name' => 'Ashaa']);

        $this->assertSame([[
            'id' => "audit:{$id}",
            'group' => 'profile',
            'occurred_at' => '2026-12-20T09:30:00+00:00',
            'title' => 'First name changed',
            'changes' => [['label' => 'First name', 'from' => 'Asha', 'to' => 'Ashaa', 'hidden' => false]],
            'note' => null,
            'actor' => ['id' => self::HIRA, 'name' => 'Hira Mehta'],
        ]], $this->items());
    }

    public function test_a_save_that_changed_several_profile_fields_is_one_item_with_the_group_title_and_the_fields_in_order(): void
    {
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['first_name' => 'Ashaa', 'last_name' => 'Patil', 'gender' => 'F']);

        $item = $this->items()[0];

        $this->assertSame('Profile updated', $item['title']);
        $this->assertSame(['First name', 'Last name', 'Gender'], array_column($item['changes'], 'label'));
        $this->assertSame([null, 'F'], [$item['changes'][2]['from'], $item['changes'][2]['to']]);
    }

    public function test_a_save_that_changed_nothing_is_not_an_item(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00');
        $this->directorySave(self::ASHA, '2026-12-20 09:40:00', ['first_name' => 'Asha']);

        $this->assertSame([], $this->items());
    }

    public function test_a_save_that_changed_two_groups_is_two_items_with_their_own_ids(): void
    {
        $id = $this->stored('employee.updated', '2026-12-20 09:30:00', [
            ['first_name', 'First name', 'Asha', 'Ashaa'],
            ['address', 'Address', null, null, 'changed_only'],
            ['city', 'City', 'Pune', 'Nashik'],
        ]);

        $items = $this->items();

        $this->assertSame(["audit:{$id}:profile", "audit:{$id}:address"], array_column($items, 'id'), 'in the order of the groups');
        $this->assertSame(['profile', 'address'], array_column($items, 'group'));
        $this->assertSame(['First name changed', 'Address updated'], array_column($items, 'title'));
        $this->assertSame(['Address', 'City'], array_column($items[1]['changes'], 'label'));
        $this->assertSame($items[0]['occurred_at'], $items[1]['occurred_at']);
    }

    // ---- personal data ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_address_the_pin_and_the_bank_are_hidden_without_a_value(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [
            ['address', 'Address', null, null, 'changed_only'],
            ['pincode', 'PIN code', null, null, 'changed_only'],
            ['bank_name', 'Bank', null, null, 'changed_only'],
        ]);

        $byGroup = array_column($this->items(), null, 'group');

        $this->assertSame(['profile', 'address'], array_keys($byGroup), 'the address and the PIN are the address group, the bank is the profile');
        $this->assertSame('Address updated', $byGroup['address']['title']);
        $this->assertSame([['Address', null, null, true], ['PIN code', null, null, true]], array_map(fn ($c) => array_values($c), $byGroup['address']['changes']));
        $this->assertSame(['Bank changed', [['Bank', null, null, true]]], [$byGroup['profile']['title'], array_map(fn ($c) => array_values($c), $byGroup['profile']['changes'])]);
    }

    public function test_a_personal_field_the_store_kept_a_value_for_is_still_hidden_and_the_value_is_nowhere_in_the_answer(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [
            ['birthdate', 'Date of birth', '1991-03-14', '1992-04-15'],
            ['address', 'Address', '14 Rose Lane', '99 Lake Road'],
            ['mobile', 'Mobile', '98*****210', '98*****211', 'masked'],
        ]);

        $response = $this->api('GET', $this->url(), self::HIRA)->assertOk();
        $changes = array_merge(...array_column($response->json('data.items'), 'changes'));

        $this->assertCount(3, $changes);
        $this->assertSame([true, true, true], array_column($changes, 'hidden'));
        $this->assertSame([null, null, null], array_column($changes, 'from'));
        $this->assertSame([null, null, null], array_column($changes, 'to'));

        foreach (['1991', '1992', 'Rose Lane', 'Lake Road', '98*****'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent(), $secret);
        }
    }

    public function test_an_email_and_a_mobile_written_by_the_directory_are_hidden(): void
    {
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['email' => 'asha.patel.new@example.test', 'mobile' => '9812345678']);

        $response = $this->api('GET', $this->url(), self::HIRA)->assertOk();

        $this->assertSame([['Email', true], ['Mobile', true]], array_map(fn ($c) => [$c['label'], $c['hidden']], $response->json('data.items.0.changes')));
        $this->assertStringNotContainsString('example.test', $response->getContent());
        $this->assertStringNotContainsString('98123', $response->getContent());
        $this->assertStringNotContainsString('***', $response->getContent(), 'not even the part the audit store kept');
    }

    public function test_a_field_that_is_not_personal_keeps_its_values_and_is_not_hidden(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['qualification', 'Qualification', 'BCom', 'MCom']]);

        $this->assertSame(['from' => 'BCom', 'to' => 'MCom', 'hidden' => false], array_intersect_key($this->items()[0]['changes'][0], array_flip(['hidden', 'from', 'to'])));
    }

    // ---- words, never ids ------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_department_change_names_the_departments(): void
    {
        DB::table('tbluser')->where('id', self::ASHA)->update(['department_id' => $this->sales]);
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['department_id' => $this->finance]);

        $item = $this->items()[0];

        $this->assertSame(['job', 'Department changed'], [$item['group'], $item['title']]);
        $this->assertSame([['label' => 'Department', 'from' => 'Sales', 'to' => 'Finance', 'hidden' => false]], $item['changes']);
    }

    public function test_the_label_centre_is_center_but_the_name_of_a_center_is_left_alone(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['location_id', 'Centre', 'Centre Point', 'Harbour Center']]);

        $item = $this->items()[0];

        $this->assertSame('Center changed', $item['title']);
        $this->assertSame([['label' => 'Center', 'from' => 'Centre Point', 'to' => 'Harbour Center', 'hidden' => false]], $item['changes']);
    }

    public function test_the_level_of_responsibility_stored_as_a_row_id_is_named(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['subject_ids', 'Level of responsibility', '17', '33']]);

        $item = $this->items()[0];

        $this->assertSame(['responsibility', 'Level of responsibility changed'], [$item['group'], $item['title']]);
        $this->assertSame([['label' => 'Level of responsibility', 'from' => 'Assist', 'to' => 'Apply', 'hidden' => false]], $item['changes']);
    }

    public function test_a_level_row_that_does_not_exist_has_no_name_and_is_not_shown_as_a_number(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['subject_ids', 'Level of responsibility', '9999', '33']]);

        $change = $this->items()[0]['changes'][0];

        $this->assertSame([null, 'Apply'], [$change['from'], $change['to']]);
    }

    public function test_a_shift_stored_as_an_id_is_named_and_a_shift_of_another_organisation_is_not(): void
    {
        $day = (int) DB::table('hrms_shifts')->insertGetId(['sub_institute_id' => self::T1, 'name' => 'Day shift']);
        $foreign = (int) DB::table('hrms_shifts')->insertGetId(['sub_institute_id' => self::T2, 'name' => 'Secret night shift']);
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['shift_id', 'Shift', (string) $day, (string) $foreign]]);

        $response = $this->api('GET', $this->url(), self::HIRA)->assertOk();
        $change = $response->json('data.items.0.changes.0');

        $this->assertSame(['schedule', 'Day shift', null], [$response->json('data.items.0.group'), $change['from'], $change['to']]);
        $this->assertStringNotContainsString('Secret', $response->getContent());
    }

    public function test_a_role_change_names_the_roles(): void
    {
        $manager = (int) DB::table('tbluserprofilemaster')->where('sub_institute_id', self::T1)->where('role_key', 'hr_manager')->value('id');
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['user_profile_id' => $manager]);

        $item = $this->items()[0];

        $this->assertSame(['job', 'Role changed'], [$item['group'], $item['title']]);
        $this->assertSame([['label' => 'Role', 'from' => 'Employee', 'to' => 'Hr Manager', 'hidden' => false]], $item['changes']);
    }

    // ---- the other kinds of entry ----------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_change_of_account_status_says_active_and_suspended(): void
    {
        $this->audit('hrms.employee_status_changed', '2026-12-20 09:30:00', ['status' => 1], ['status' => 0]);

        $item = $this->items()[0];

        $this->assertSame(['status', 'Account status changed'], [$item['group'], $item['title']]);
        $this->assertSame([['label' => 'Account status', 'from' => 'Active', 'to' => 'Suspended', 'hidden' => false]], $item['changes']);
    }

    public function test_a_change_of_shift_is_a_schedule_item(): void
    {
        $this->audit('attendance.shift_assigned', '2026-12-20 09:30:00', ['shift' => 'Day shift'], ['shift' => 'Night shift']);

        $item = $this->items()[0];

        $this->assertSame(['schedule', 'Shift changed'], [$item['group'], $item['title']]);
        $this->assertSame([['label' => 'Shift', 'from' => 'Day shift', 'to' => 'Night shift', 'hidden' => false]], $item['changes']);
    }

    public function test_a_reporting_line_entry_names_the_new_manager_and_does_not_guess_the_old_one(): void
    {
        $id = $this->reportingLine(self::ASHA, self::MANAV, '2026-12-20 09:30:00');

        $this->assertSame([[
            'id' => "audit:{$id}", 'group' => 'reporting', 'occurred_at' => '2026-12-20T09:30:00+00:00', 'title' => 'Reporting manager changed',
            'changes' => [['label' => 'Reporting manager', 'from' => null, 'to' => 'Manav Joshi', 'hidden' => false]],
            'note' => null, 'actor' => ['id' => self::HIRA, 'name' => 'Hira Mehta'],
        ]], $this->items());
    }

    public function test_taking_the_manager_away_is_said_in_the_title_and_a_manager_of_another_organisation_is_never_named(): void
    {
        $this->reportingLine(self::ASHA, null, '2026-12-20 09:30:00');
        $this->reportingLine(self::ASHA, self::CHIRAG, '2026-12-20 12:30:00');

        $items = $this->items();

        $this->assertSame(['Reporting manager changed', 'Reporting manager removed'], array_column($items, 'title'));
        $this->assertSame([[], []], array_column($items, 'changes'));
    }

    public function test_a_manager_who_reports_to_somebody_else_in_the_same_save_is_one_item_with_both_names(): void
    {
        DB::table('tbluser')->where('id', self::ASHA)->update(['reporting_manager_id' => self::MANAV]);
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['reporting_manager_id' => self::HIRA]);

        $change = $this->items()[0]['changes'][0];

        $this->assertSame(['Reporting manager', 'Manav Joshi', 'Hira Mehta'], [$change['label'], $change['from'], $change['to']]);
    }

    public function test_a_promotion_is_listed_with_the_designations_and_a_move_of_department_is_not_listed_twice(): void
    {
        $id = $this->promotion(self::ASHA, '2026-12-20 09:30:00');
        $this->at('2026-12-20 12:00:00');
        app(EventRecorder::class)->record('employee.role_assigned', self::T1, 'employee', self::ASHA, self::HIRA, ['from_department_id' => 1, 'to_department_id' => 2, 'from_location_id' => null, 'to_location_id' => null, 'jobrole_id' => null]);

        $items = $this->items();

        $this->assertSame(["audit:{$id}"], array_column($items, 'id'), 'only the promotion');
        $this->assertSame(['job', 'Promotion completed'], [$items[0]['group'], $items[0]['title']]);
        $this->assertSame(
            [['label' => 'Designation', 'from' => 'Analyst', 'to' => 'Senior Analyst', 'hidden' => false], ['label' => 'Grade', 'from' => null, 'to' => 'L4', 'hidden' => false]],
            $items[0]['changes']
        );
    }

    public function test_an_entry_that_failed_or_was_refused_is_not_history(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['first_name', 'First name', 'Asha', 'Ashaa']], ['outcome' => 'denied']);
        $this->stored('employee.updated', '2026-12-20 09:40:00', [['first_name', 'First name', 'Asha', 'Ashaa']], ['outcome' => 'failure']);
        $kept = $this->stored('employee.updated', '2026-12-20 09:50:00', [['first_name', 'First name', 'Asha', 'Ashaa']], ['outcome' => null]);

        $this->assertSame(["audit:{$kept}"], array_column($this->items(), 'id'));
    }

    public function test_an_entry_about_somebody_else_or_of_another_organisation_is_not_in_this_persons_history(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['first_name', 'First name', 'Bharat', 'Bharatt']], ['entity_id' => self::BHARAT, 'subject_user_id' => self::BHARAT]);
        $this->stored('employee.updated', '2026-12-20 09:40:00', [['first_name', 'First name', 'Asha', 'Elsewhere']], ['sub_institute_id' => self::T2]);
        $ok = $this->stored('employee.updated', '2026-12-20 09:50:00', [['first_name', 'First name', 'Asha', 'Ashaa']]);

        $this->assertSame(["audit:{$ok}"], array_column($this->items(), 'id'));
    }

    public function test_an_entry_whose_person_is_only_named_by_the_subject_column_is_found_too(): void
    {
        $id = $this->stored('employee.updated', '2026-12-20 09:30:00', [['first_name', 'First name', 'Asha', 'Ashaa']], ['entity_type' => 'tbluser', 'entity_id' => 4242, 'subject_user_id' => self::ASHA]);

        $this->assertSame(["audit:{$id}"], array_column($this->items(), 'id'));
    }

    public function test_the_actor_of_an_old_entry_with_no_stored_name_is_looked_up_and_an_unknown_actor_is_none(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['first_name', 'First name', 'Asha', 'A1']], ['actor_label' => null, 'actor_id' => self::MANAV]);
        $this->stored('employee.updated', '2026-12-20 09:40:00', [['first_name', 'First name', 'A1', 'A2']], ['actor_label' => null, 'actor_id' => 98765]);
        $this->stored('employee.updated', '2026-12-20 09:50:00', [['first_name', 'First name', 'A2', 'A3']], ['actor_label' => 'System (nightly import)', 'actor_id' => null, 'actor_kind' => 'system']);
        $this->stored('employee.updated', '2026-12-20 10:00:00', [['first_name', 'First name', 'A3', 'A4']], ['actor_label' => null, 'actor_id' => self::CHIRAG]);

        $this->assertSame([null, null, null, ['id' => self::MANAV, 'name' => 'Manav Joshi']], array_column($this->items(), 'actor'), 'newest first: another organisation, the system, a person who is gone, a manager');
    }

    // ---- the Employee record's own entries -------------------------------------------------------------------------------------------------------------------------------

    public function test_emergency_contacts_are_listed_by_relationship_and_never_by_name_number_or_email(): void
    {
        $this->at('2026-12-20 09:30:00');
        $id = (int) $this->api('POST', '/api/employee-record/' . self::ASHA . '/emergency-contacts', self::HIRA, [
            'full_name' => 'Kamal Trivedi', 'relationship' => 'father', 'phone_country_code' => '+91', 'phone_number' => '9876500011', 'email' => 'kamal.trivedi@example.test',
        ])->assertStatus(201)->json('data.item.id');
        $this->at('2026-12-20 10:30:00');
        $this->api('PUT', '/api/employee-record/' . self::ASHA . "/emergency-contacts/{$id}", self::HIRA, [
            'full_name' => 'Kamal Trivedi Senior', 'relationship' => 'father', 'phone_country_code' => '+91', 'phone_number' => '9876500022', 'email' => 'kamal.senior@example.test',
        ])->assertOk();
        $this->at('2026-12-20 11:30:00');
        $this->api('DELETE', '/api/employee-record/' . self::ASHA . "/emergency-contacts/{$id}", self::HIRA)->assertOk();

        $response = $this->api('GET', $this->url(), self::HIRA)->assertOk();
        $items = $response->json('data.items');

        $this->assertSame(['Emergency contact removed (Father)', 'Emergency contact changed (Father)', 'Emergency contact added (Father)'], array_column($items, 'title'));
        $this->assertSame(['emergency', 'emergency', 'emergency'], array_column($items, 'group'));
        $this->assertSame(['Name', 'Phone number', 'Email'], array_column($items[1]['changes'], 'label'));
        $this->assertSame([true, true, true], array_column($items[1]['changes'], 'hidden'));
        $this->assertSame([null, null, null], array_column($items[1]['changes'], 'to'));

        foreach (['Kamal', 'Trivedi', '9876', 'kamal.', 'example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent(), $secret);
        }
    }

    public function test_the_level_and_the_responsibilities_are_listed_with_their_names_and_titles(): void
    {
        $this->at('2026-12-20 09:30:00');
        $this->api('PUT', '/api/employee-record/' . self::ASHA . '/level', self::HIRA, ['level' => 3])->assertOk();
        $this->at('2026-12-20 10:30:00');
        $id = (int) $this->api('POST', '/api/employee-record/' . self::ASHA . '/responsibilities', self::HIRA, ['level' => 4, 'title' => 'Lead the month-end close', 'details' => 'Owns the close calendar.'])->assertStatus(201)->json('data.item.id');
        $this->at('2026-12-20 11:30:00');
        $this->api('PUT', '/api/employee-record/' . self::ASHA . "/responsibilities/{$id}", self::HIRA, ['level' => 5, 'title' => 'Lead the month-end close', 'details' => 'Owns the close calendar and the audit pack.'])->assertOk();
        $this->at('2026-12-20 12:30:00');
        $this->api('DELETE', '/api/employee-record/' . self::ASHA . "/responsibilities/{$id}", self::HIRA)->assertOk();

        $items = $this->items();

        $this->assertSame(
            ['Responsibility removed: Lead the month-end close (level 5)', 'Responsibility changed: Lead the month-end close', 'Responsibility added: Lead the month-end close (level 4)', 'Level of responsibility changed'],
            array_column($items, 'title')
        );
        $this->assertSame(['responsibility', 'responsibility', 'responsibility', 'responsibility'], array_column($items, 'group'));
        $this->assertSame([['label' => 'Level of responsibility', 'from' => null, 'to' => 'Apply', 'hidden' => false]], $items[3]['changes']);
        $this->assertSame([['Level', '4', '5', false], ['Details', null, null, true]], array_map(fn ($c) => array_values($c), $items[1]['changes']));
        $this->assertSame(['id' => self::HIRA, 'name' => 'Hira Mehta'], $items[3]['actor']);
    }

    // ---- transfers -------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_completed_transfer_is_an_item_with_the_departments_the_time_and_who_recorded_it(): void
    {
        $id = $this->transfer(self::ASHA, '2026-12-20 09:30:00');

        $this->assertSame([[
            'id' => "transfer:{$id}", 'group' => 'transfer', 'occurred_at' => '2026-12-20T09:30:00+00:00', 'title' => 'Department changed',
            'changes' => [['label' => 'Department', 'from' => 'Sales', 'to' => 'Finance', 'hidden' => false]],
            'note' => 'Moved to cover the month-end close', 'actor' => ['id' => self::HIRA, 'name' => 'Hira Mehta'],
        ]], $this->items(self::ASHA, self::HIRA));
    }

    public function test_the_reason_of_a_transfer_is_for_hr_and_the_organisation_s_readers_and_not_for_a_manager_or_the_person(): void
    {
        $this->transfer(self::ASHA, '2026-12-20 09:30:00');

        $notes = [];
        foreach ([self::HIRA, self::ADITI, self::ARUN, self::MANAV, self::ASHA] as $reader) {
            $notes[$reader] = $this->items(self::ASHA, $reader)[0]['note'];
        }

        $this->assertSame('Moved to cover the month-end close', $notes[self::HIRA]);
        $this->assertSame('Moved to cover the month-end close', $notes[self::ADITI], 'an administrator');
        $this->assertSame('Moved to cover the month-end close', $notes[self::ARUN], 'an auditor reads the organisation');
        $this->assertNull($notes[self::MANAV], 'a reporting manager');
        $this->assertNull($notes[self::ASHA], 'the person');
    }

    public function test_the_reason_never_leaves_the_server_for_a_reader_who_may_not_have_it(): void
    {
        $this->transfer(self::ASHA, '2026-12-20 09:30:00', ['remarks' => 'Performance concern: see the confidential file']);

        $response = $this->api('GET', $this->url(), self::MANAV)->assertOk();

        $this->assertStringNotContainsString('confidential', $response->getContent());
    }

    public function test_the_words_the_directory_writes_into_a_transfer_by_itself_are_not_offered_as_a_reason(): void
    {
        foreach (HistoryGroups::AUTOMATIC_REMARKS as $i => $text) {
            $this->transfer(self::ASHA, '2026-12-20 09:3' . $i . ':00', ['remarks' => $text]);
        }

        $this->assertSame(array_fill(0, count(HistoryGroups::AUTOMATIC_REMARKS), null), array_column($this->items(), 'note'));
    }

    public function test_a_transfer_that_moved_the_center_too_says_so_and_a_center_stored_without_a_name_is_named(): void
    {
        $north = (int) DB::table('org_locations')->insertGetId(['sub_institute_id' => self::T1, 'name' => 'North Center']);
        $south = (int) DB::table('org_locations')->insertGetId(['sub_institute_id' => self::T1, 'name' => 'South Center']);
        $this->transfer(self::ASHA, '2026-12-20 09:30:00', ['from_location_id' => $north, 'to_location_id' => $south, 'from_location' => null, 'to_location' => 'South Center']);
        $this->transfer(self::ASHA, '2026-12-21 09:30:00', ['from_department_id' => null, 'to_department_id' => null, 'from_department' => null, 'to_department' => null, 'from_location_id' => $south, 'to_location_id' => $north, 'from_location' => 'South Center', 'to_location' => 'North Center']);

        $items = $this->items();

        $this->assertSame(['Center changed', 'Department and center changed'], array_column($items, 'title'));
        $this->assertSame([['label' => 'Center', 'from' => 'South Center', 'to' => 'North Center', 'hidden' => false]], $items[0]['changes']);
        $this->assertSame([['Department', 'Sales', 'Finance'], ['Center', 'North Center', 'South Center']], array_map(fn ($c) => [$c['label'], $c['from'], $c['to']], $items[1]['changes']));
    }

    public function test_a_transfer_row_from_before_names_were_stored_falls_back_to_the_current_department_names(): void
    {
        $this->transfer(self::ASHA, '2026-12-20 09:30:00', ['from_department' => null, 'to_department' => null]);

        $this->assertSame([['Department', 'Sales', 'Finance']], array_map(fn ($c) => [$c['label'], $c['from'], $c['to']], $this->items()[0]['changes']));
    }

    public function test_a_transfer_that_is_not_completed_or_was_deleted_or_moves_nothing_is_not_history(): void
    {
        foreach (['Pending', 'Approved', 'Cancelled'] as $i => $status) {
            $this->transfer(self::ASHA, '2026-12-20 09:3' . $i . ':00', ['status' => $status]);
        }
        $this->transfer(self::ASHA, '2026-12-20 10:00:00', ['deleted_at' => '2026-12-21 10:00:00']);
        $this->transfer(self::ASHA, '2026-12-20 10:10:00', ['from_department' => 'Sales', 'to_department' => 'Sales', 'from_department_id' => $this->sales, 'to_department_id' => $this->sales]);
        $this->transfer(self::BHARAT, '2026-12-20 10:20:00');
        $this->transfer(self::ASHA, '2026-12-20 10:30:00', ['sub_institute_id' => self::T2]);

        $this->assertSame([], $this->items());
    }

    public function test_a_transfer_stands_where_its_actor_is_unknown(): void
    {
        $this->transfer(self::ASHA, '2026-12-20 09:30:00', ['created_by' => null]);
        $this->transfer(self::ASHA, '2026-12-20 09:40:00', ['created_by' => self::CHIRAG]);

        $this->assertSame([null, null], array_column($this->items(), 'actor'));
    }

    // ---- designations ----------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_designation_of_a_person_is_an_item_with_nothing_guessed_about_before(): void
    {
        $id = $this->designation(self::ASHA, '2026-12-20 09:30:00');

        $this->assertSame([[
            'id' => "designation:{$id}", 'group' => 'job', 'occurred_at' => '2026-12-20T09:30:00+00:00', 'title' => 'Designation recorded',
            'changes' => [['label' => 'Designation', 'from' => null, 'to' => 'Senior Analyst', 'hidden' => false], ['label' => 'Grade', 'from' => null, 'to' => 'L4', 'hidden' => false]],
            'note' => null, 'actor' => null,
        ]], $this->items());
    }

    public function test_a_designation_with_nothing_in_it_or_deleted_or_somebody_elses_is_not_listed(): void
    {
        $this->designation(self::ASHA, '2026-12-20 09:30:00', ['designation' => null, 'level' => ' ']);
        $this->designation(self::ASHA, '2026-12-20 09:40:00', ['deleted_at' => '2026-12-21 00:00:00']);
        $this->designation(self::BHARAT, '2026-12-20 09:50:00');
        $this->designation(self::ASHA, '2026-12-20 10:00:00', ['sub_institute_id' => self::T2]);

        $this->assertSame([], $this->items());
    }

    public function test_a_designation_only_with_a_grade_is_listed_and_one_with_no_time_is_not(): void
    {
        $this->designation(self::ASHA, '2026-12-20 09:30:00', ['designation' => null, 'level' => 'L2']);
        DB::table('org_designation')->insert(['sub_institute_id' => self::T1, 'user_id' => self::ASHA, 'designation' => 'Clerk', 'level' => null, 'created_at' => null, 'updated_at' => null]);

        $items = $this->items();

        $this->assertCount(1, $items);
        $this->assertSame([['label' => 'Grade', 'from' => null, 'to' => 'L2', 'hidden' => false]], $items[0]['changes']);
    }

    // ---- one change is one item ------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_department_move_made_in_the_directory_is_one_item_and_the_transfer_wins(): void
    {
        DB::table('tbluser')->where('id', self::ASHA)->update(['department_id' => $this->sales]);
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['department_id' => $this->finance]);
        $transfer = $this->transfer(self::ASHA, '2026-12-20 09:30:01', ['remarks' => 'Department changed from Employee Directory']);

        $items = $this->items();

        $this->assertSame(["transfer:{$transfer}"], array_column($items, 'id'));
    }

    public function test_the_merge_is_within_two_minutes_and_no_wider(): void
    {
        foreach ([self::ASHA, self::BHARAT] as $person) {
            DB::table('tbluser')->where('id', $person)->update(['department_id' => $this->sales]);
            $this->directorySave($person, '2026-12-20 09:30:00', ['department_id' => $this->finance]);
        }

        $this->transfer(self::ASHA, '2026-12-20 09:32:00');
        $this->transfer(self::BHARAT, '2026-12-20 09:32:01');
        $this->transfer(self::BHARAT, '2026-12-20 09:27:59', ['from_department' => 'Operations', 'to_department' => 'Sales']);

        $this->assertCount(1, $this->items(self::ASHA), 'exactly two minutes after the save: one item, the transfer');
        $this->assertSame(['transfer', 'job', 'transfer'], array_column($this->items(self::BHARAT), 'group'), 'two minutes and a second either side: the save is its own item between the two transfers');
    }

    public function test_only_the_department_and_center_of_a_save_are_taken_by_the_transfer_and_the_rest_of_the_save_stays(): void
    {
        DB::table('tbluser')->where('id', self::ASHA)->update(['department_id' => $this->sales]);
        $north = (int) DB::table('org_locations')->insertGetId(['sub_institute_id' => self::T1, 'name' => 'North Center']);
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['department_id' => $this->finance, 'location_id' => $north, 'first_name' => 'Ashaa', 'middle_name' => 'Kumar']);
        $this->transfer(self::ASHA, '2026-12-20 09:30:02');

        $items = $this->items();

        $this->assertSame(['transfer', 'profile'], array_column($items, 'group'));
        $this->assertSame(['First name', 'Middle name'], array_column($items[1]['changes'], 'label'));
        $this->assertSame('Profile updated', $items[1]['title']);
    }

    public function test_the_job_changes_of_a_save_that_are_not_a_move_stay_in_the_job_group(): void
    {
        $analyst = (int) DB::table('s_user_jobrole')->insertGetId(['sub_institute_id' => self::T1, 'jobrole' => 'Analyst']);
        $lead = (int) DB::table('s_user_jobrole')->insertGetId(['sub_institute_id' => self::T1, 'jobrole' => 'Team Lead']);
        DB::table('tbluser')->where('id', self::ASHA)->update(['department_id' => $this->sales, 'jobtitle_id' => $analyst]);
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['department_id' => $this->finance, 'jobtitle_id' => $lead, 'first_name' => 'Ashaa']);
        $this->transfer(self::ASHA, '2026-12-20 09:30:02');

        $jobs = array_values(array_filter($this->items(), fn ($i) => $i['group'] === 'job'));

        $this->assertCount(1, $jobs);
        $this->assertSame('Job role changed', $jobs[0]['title'], 'the department went to the transfer, the job role stays');
        $this->assertSame([['label' => 'Job role', 'from' => 'Analyst', 'to' => 'Team Lead', 'hidden' => false]], $jobs[0]['changes']);
    }

    public function test_the_department_entry_and_a_save_and_a_transfer_of_the_same_move_are_one_item(): void
    {
        DB::table('tbluser')->where('id', self::ASHA)->update(['department_id' => $this->sales]);
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['department_id' => $this->finance]);
        $this->audit('employee.department_assigned', '2026-12-20 09:30:01', ['department_id' => $this->sales], ['department_id' => $this->finance]);
        $transfer = $this->transfer(self::ASHA, '2026-12-20 09:30:02');

        $this->assertSame(["transfer:{$transfer}"], array_column($this->items(), 'id'));
    }

    public function test_a_department_entry_with_no_transfer_beside_it_is_listed(): void
    {
        $this->audit('employee.department_assigned', '2026-12-20 09:30:01', ['department_id' => $this->sales], ['department_id' => $this->finance]);

        $item = $this->items()[0];

        $this->assertSame(['job', 'Moved into a department'], [$item['group'], $item['title']]);
        $this->assertSame([['label' => 'Department', 'from' => 'Sales', 'to' => 'Finance', 'hidden' => false]], $item['changes']);
    }

    public function test_a_department_save_with_no_transfer_beside_it_is_listed_as_the_save(): void
    {
        DB::table('tbluser')->where('id', self::ASHA)->update(['department_id' => $this->sales]);
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['department_id' => $this->finance]);
        $this->transfer(self::ASHA, '2026-12-20 12:30:00');

        $this->assertSame(['transfer', 'job'], array_column($this->items(), 'group'));
    }

    public function test_the_reporting_line_entry_beside_a_save_of_the_manager_is_dropped_and_alone_it_stays(): void
    {
        DB::table('tbluser')->where('id', self::ASHA)->update(['reporting_manager_id' => self::MANAV]);
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['reporting_manager_id' => self::HIRA]);
        $this->reportingLine(self::ASHA, self::HIRA, '2026-12-20 09:30:01');
        $alone = $this->reportingLine(self::ASHA, self::MANAV, '2026-12-20 15:30:00');

        $items = $this->items();

        $this->assertCount(2, $items);
        $this->assertSame("audit:{$alone}", $items[0]['id']);
        $this->assertSame([['label' => 'Reporting manager', 'from' => null, 'to' => 'Manav Joshi', 'hidden' => false]], $items[0]['changes']);
        $this->assertSame('Reporting manager changed', $items[1]['title']);
        $this->assertSame([['label' => 'Reporting manager', 'from' => 'Manav Joshi', 'to' => 'Hira Mehta', 'hidden' => false]], $items[1]['changes'], 'the save has both names');
    }

    public function test_the_status_in_a_save_beside_the_status_entry_is_dropped_and_alone_it_stays(): void
    {
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['status' => 0]);
        $entry = $this->audit('hrms.employee_status_changed', '2026-12-20 09:30:01', ['status' => 1], ['status' => 0]);
        $this->directorySave(self::ASHA, '2026-12-20 15:30:00', ['status' => 1]);

        $items = $this->items();

        $this->assertSame([(int) DB::table('g2g_event')->where('type', 'employee.updated')->max('id'), $entry], array_map(fn ($i) => (int) substr($i['id'], 6), $items));
        $this->assertSame([['Account status', 'Suspended', 'Active'], ['Account status', 'Active', 'Suspended']], array_map(fn ($i) => [$i['changes'][0]['label'], $i['changes'][0]['from'], $i['changes'][0]['to']], $items));
    }

    public function test_the_shift_in_a_save_beside_the_schedule_entry_is_dropped(): void
    {
        $day = (int) DB::table('hrms_shifts')->insertGetId(['sub_institute_id' => self::T1, 'name' => 'Day shift']);
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['shift_id' => $day]);
        $entry = $this->audit('attendance.shift_assigned', '2026-12-20 09:30:01', ['shift' => null], ['shift' => 'Day shift']);

        $this->assertSame(["audit:{$entry}"], array_column($this->items(), 'id'));
    }

    public function test_a_designation_beside_a_promotion_is_dropped_and_a_designation_apart_from_it_stays(): void
    {
        $promotion = $this->promotion(self::ASHA, '2026-12-20 09:30:00');
        $this->designation(self::ASHA, '2026-12-20 09:30:01');

        $this->assertSame(["audit:{$promotion}"], array_column($this->items(), 'id'));

        DB::table('org_designation')->update(['updated_at' => '2026-12-20 09:40:00']);

        $this->assertCount(2, $this->items());
    }

    // ---- paging ----------------------------------------------------------------------------------------------------------------------------------------------------------

    /** Forty profile saves a minute apart, the newest at 2026-12-20 10:39. @return list<int> the entry ids, newest first */
    private function manySaves(int $count, int $minutesApart = 1): array
    {
        $rows = [];
        $base = strtotime('2026-12-20 10:00:00 UTC');
        for ($i = 0; $i < $count; $i++) {
            $at = gmdate('Y-m-d H:i:s', $base + $i * 60 * $minutesApart);
            $rows[] = $this->stored('employee.updated', $at, [['qualification', 'Qualification', "Q{$i}", 'Q' . ($i + 1)]]);
        }

        return array_reverse($rows);
    }

    public function test_the_first_page_is_thirty_newest_first_with_a_marker_and_the_second_has_the_rest_and_no_marker(): void
    {
        $ids = $this->manySaves(40);

        $first = $this->history();
        $second = $this->history(self::ASHA, self::HIRA, '?cursor=' . $first['next_cursor']);

        $this->assertCount(30, $first['items']);
        $this->assertIsString($first['next_cursor']);
        $this->assertSame(array_map(fn ($id) => "audit:{$id}", array_slice($ids, 0, 30)), array_column($first['items'], 'id'));
        $this->assertSame(array_map(fn ($id) => "audit:{$id}", array_slice($ids, 30)), array_column($second['items'], 'id'));
        $this->assertNull($second['next_cursor']);
    }

    public function test_exactly_thirty_items_are_one_page_with_no_marker(): void
    {
        $this->manySaves(30);

        $page = $this->history();

        $this->assertCount(30, $page['items']);
        $this->assertNull($page['next_cursor']);
    }

    public function test_thirty_one_items_are_two_pages(): void
    {
        $this->manySaves(31);

        $first = $this->history();
        $second = $this->history(self::ASHA, self::HIRA, '?cursor=' . $first['next_cursor']);

        $this->assertSame([30, 1], [count($first['items']), count($second['items'])]);
        $this->assertNull($second['next_cursor']);
    }

    public function test_items_recorded_at_the_same_moment_are_never_lost_or_repeated_across_pages(): void
    {
        $ids = [];
        for ($i = 0; $i < 70; $i++) {
            $ids[] = $this->stored('employee.updated', '2026-12-20 10:00:00', [['qualification', 'Qualification', "Q{$i}", 'Q' . ($i + 1)]]);
        }

        $seen = [];
        $cursor = '';
        for ($pages = 0; $pages < 6; $pages++) {
            $page = $this->history(self::ASHA, self::HIRA, $cursor === '' ? '' : '?cursor=' . $cursor);
            $seen = array_merge($seen, array_column($page['items'], 'id'));
            $cursor = (string) $page['next_cursor'];

            if ($cursor === '') {
                break;
            }
        }

        $this->assertSame(70, count($seen));
        $this->assertSame(70, count(array_unique($seen)));
        $this->assertSame(array_map(fn ($id) => "audit:{$id}", array_reverse($ids)), $seen, 'the newest entry of a moment first');
    }

    public function test_the_three_kinds_of_item_page_together_in_time_order(): void
    {
        $audit = $this->stored('employee.updated', '2026-12-20 10:00:00', [['qualification', 'Qualification', 'A', 'B']]);
        $transfer = $this->transfer(self::ASHA, '2026-12-21 10:00:00');
        $designation = $this->designation(self::ASHA, '2026-12-22 10:00:00');

        $this->assertSame(["designation:{$designation}", "transfer:{$transfer}", "audit:{$audit}"], array_column($this->items(), 'id'));
    }

    public function test_a_marker_that_is_not_one_of_ours_is_refused_with_one_plain_sentence(): void
    {
        $encode = fn (string $text) => rtrim(strtr(base64_encode($text), '+/', '-_'), '=');

        foreach (['x', 'not-base64!!', $encode('[1,2,3]'), $encode('[1,2,3,"x"]'), $encode('{"a":1,"b":2,"c":3,"d":4}'), $encode('[-1,2,3,4]'), $encode('[1,9,3,4]'), $encode('"text"'), $encode('[1,2,3,4,5]')] as $cursor) {
            $this->api('GET', $this->url(self::ASHA, '?cursor=' . $cursor), self::HIRA)->assertStatus(422)
                ->assertExactJson(['status' => 0, 'message' => 'The page marker is not valid.', 'errors' => ['cursor' => ['The page marker is not valid.']]]);
        }
    }

    public function test_a_marker_given_as_a_list_is_refused_too(): void
    {
        $this->api('GET', $this->url(self::ASHA, '?cursor[]=1'), self::HIRA)->assertStatus(422)->assertJsonPath('message', 'The page marker is not valid.');
    }

    public function test_an_empty_marker_is_the_first_page(): void
    {
        $this->manySaves(3);

        $this->assertCount(3, $this->items(self::ASHA, self::HIRA, '?cursor='));
    }

    public function test_a_marker_past_the_end_is_an_empty_last_page(): void
    {
        $this->manySaves(3);
        $past = rtrim(strtr(base64_encode((string) json_encode([1000, 3, 1, 0])), '+/', '-_'), '=');

        $this->assertSame([], $this->items(self::ASHA, self::HIRA, '?cursor=' . $past));
        $this->assertNull($this->history(self::ASHA, self::HIRA, '?cursor=' . $past)['next_cursor']);
    }

    public function test_a_long_history_is_read_whole_through_the_markers_even_beyond_one_window_of_the_store(): void
    {
        $count = HistoryReader::WINDOW + 150;
        $ids = $this->bulkSaves($count);

        $seen = [];
        $cursor = '';
        for ($pages = 0; $pages < 80; $pages++) {
            $page = $this->history(self::ASHA, self::HIRA, $cursor === '' ? '' : '?cursor=' . $cursor);
            $seen = array_merge($seen, array_column($page['items'], 'id'));
            $cursor = (string) $page['next_cursor'];

            if ($cursor === '') {
                break;
            }
        }

        $this->assertSame($count, count($seen), 'every entry once');
        $this->assertSame($count, count(array_unique($seen)));
        $this->assertSame(array_map(fn ($id) => "audit:{$id}", $ids), $seen, 'newest first, no gaps, no repeats');
        $this->assertLessThan(80, $pages, 'the markers reached the end');
    }

    /**
     * Many saves five minutes apart (from 2026-12-01), inserted in bulk. Only the OLDEST `$withChanges` of them (all by default) changed a field: the others are saves that changed nothing the history lists.
     *
     * @return list<int> the entry ids newest first
     */
    private function bulkSaves(int $count, ?int $withChanges = null): array
    {
        $withChanges ??= $count;
        $base = strtotime('2026-12-01 00:00:00 UTC');
        $events = [];
        for ($i = 0; $i < $count; $i++) {
            $at = gmdate('Y-m-d H:i:s', $base + $i * 300) . '.000';
            $events[] = [
                'event_uuid' => (string) Str::uuid(), 'type' => 'employee.updated', 'sub_institute_id' => self::T1, 'entity_type' => 'employee', 'entity_id' => self::ASHA,
                'actor_id' => self::HIRA, 'payload' => '{"v":1}', 'occurred_at' => $at, 'recorded_at' => $at, 'module' => 'hrms', 'outcome' => 'success', 'actor_label' => 'Hira Mehta',
                'subject_user_id' => self::ASHA,
            ];
        }
        foreach (array_chunk($events, 200) as $chunk) {
            DB::table('g2g_event')->insert($chunk);
        }

        $ids = DB::table('g2g_event')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $changes = array_map(fn (int $id) => [
            'sub_institute_id' => self::T1, 'event_id' => $id, 'position' => 0, 'field_key' => 'qualification', 'field_label' => 'Qualification', 'value_type' => 'text',
            'change_kind' => 'changed', 'classification' => 'full', 'old_raw' => 'a', 'new_raw' => 'b', 'old_display' => 'a', 'new_display' => 'b',
        ], array_slice($ids, 0, $withChanges));
        foreach (array_chunk($changes, 200) as $chunk) {
            DB::table('g2g_audit_change')->insert($chunk);
        }

        return array_reverse($ids);
    }

    public function test_a_stretch_of_the_store_with_nothing_to_list_does_not_end_the_history_early(): void
    {
        $ids = $this->bulkSaves(HistoryReader::WINDOW + 60, 40);

        $seen = [];
        $cursor = '';
        for ($pages = 0; $pages < 10; $pages++) {
            $page = $this->history(self::ASHA, self::HIRA, $cursor === '' ? '' : '?cursor=' . $cursor);
            $seen = array_merge($seen, array_column($page['items'], 'id'));
            $cursor = (string) $page['next_cursor'];

            if ($cursor === '') {
                break;
            }
        }

        $this->assertSame(array_map(fn ($id) => "audit:{$id}", array_slice($ids, -40)), $seen, 'the forty entries that hold a change, found behind a thousand that do not');
        $this->assertSame('', $cursor, 'and the last page has no marker');
    }

    // ---- the group filter ------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_group_limits_the_list_to_that_group(): void
    {
        $this->directorySave(self::ASHA, '2026-12-20 09:00:00', ['first_name' => 'Ashaa']);
        $this->reportingLine(self::ASHA, self::MANAV, '2026-12-20 10:00:00');
        $this->transfer(self::ASHA, '2026-12-20 11:00:00');
        $this->designation(self::ASHA, '2026-12-20 12:00:00');
        $this->audit('hrms.employee_status_changed', '2026-12-20 13:00:00', ['status' => 1], ['status' => 0]);

        foreach (['profile' => 1, 'reporting' => 1, 'transfer' => 1, 'job' => 1, 'status' => 1, 'address' => 0, 'schedule' => 0, 'emergency' => 0, 'responsibility' => 0] as $group => $expected) {
            $items = $this->items(self::ASHA, self::HIRA, "?group={$group}");

            $this->assertCount($expected, $items, $group);
            $this->assertSame(array_fill(0, $expected, $group), array_column($items, 'group'), $group);
        }
    }

    public function test_a_group_that_is_not_one_of_the_nine_is_refused_and_an_empty_group_is_every_group(): void
    {
        $this->directorySave(self::ASHA, '2026-12-20 09:00:00', ['first_name' => 'Ashaa']);
        $this->transfer(self::ASHA, '2026-12-20 11:00:00');

        foreach (['teapot', 'Profile', 'job,transfer'] as $group) {
            $this->api('GET', $this->url(self::ASHA, "?group={$group}"), self::HIRA)->assertStatus(422)
                ->assertExactJson(['status' => 0, 'message' => 'Choose one of the listed groups.', 'errors' => ['group' => ['Choose one of the listed groups.']]]);
        }

        $this->api('GET', $this->url(self::ASHA, '?group[]=job'), self::HIRA)->assertStatus(422)->assertJsonPath('message', 'Choose one of the listed groups.');
        $this->assertCount(2, $this->items(self::ASHA, self::HIRA, '?group='));
        $this->assertCount(2, $this->items(self::ASHA, self::HIRA, '?group=&cursor='));
    }

    public function test_paging_inside_a_group_is_complete_when_other_groups_are_far_more_numerous(): void
    {
        $this->bulkSaves(120);
        $this->at('2026-12-22 10:00:00');
        $this->api('PUT', '/api/employee-record/' . self::ASHA . '/level', self::HIRA, ['level' => 2])->assertOk();

        $items = $this->items(self::ASHA, self::HIRA, '?group=responsibility');

        $this->assertSame(['Level of responsibility changed'], array_column($items, 'title'));
    }

    // ---- recorded since --------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_recorded_since_is_the_earliest_entry_of_each_group_in_the_whole_organisation(): void
    {
        $this->stored('employee.updated', '2026-12-10 09:00:00', [['qualification', 'Qualification', 'A', 'B']], ['entity_id' => self::BHARAT, 'subject_user_id' => self::BHARAT]);
        $this->stored('employee.updated', '2026-12-12 09:00:00', [['qualification', 'Qualification', 'A', 'B']]);
        $this->stored('employee.updated', '2026-12-14 09:00:00', [['city', 'City', 'Pune', 'Nashik']]);
        $this->stored('employee.updated', '2026-12-13 09:00:00', [['jobtitle_id', 'Job role', 'A', 'B']]);
        $this->stored('employee_reporting_line.changed', '2026-12-15 09:00:00');
        $this->stored('hrms.employee_status_changed', '2026-12-16 09:00:00', [['status', 'Account status', 'Active', 'Suspended']]);
        $this->stored('attendance.shift_assigned', '2026-12-17 09:00:00', [['shift', 'Shift', 'A', 'B']]);
        $this->stored('employee.emergency_contact_added', '2026-12-18 09:00:00');
        $this->stored('employee.level_changed', '2026-12-19 09:00:00', [['level', 'Level of responsibility', null, 'Apply']]);
        $this->transfer(self::BHARAT, '2026-12-11 09:00:00');
        $this->designation(self::MANAV, '2026-12-09 09:00:00');

        $this->assertSame([
            'profile' => '2026-12-10T09:00:00+00:00',
            'address' => '2026-12-14T09:00:00+00:00',
            'job' => '2026-12-09T09:00:00+00:00',
            'reporting' => '2026-12-15T09:00:00+00:00',
            'status' => '2026-12-16T09:00:00+00:00',
            'schedule' => '2026-12-17T09:00:00+00:00',
            'transfer' => '2026-12-11T09:00:00+00:00',
            'emergency' => '2026-12-18T09:00:00+00:00',
            'responsibility' => '2026-12-19T09:00:00+00:00',
        ], $this->history()['recorded_since']);
    }

    public function test_a_field_the_audit_started_recording_later_starts_later_than_the_rest(): void
    {
        $this->stored('employee.updated', '2026-12-01 09:00:00', [['first_name', 'First name', 'A', 'B']]);
        $this->stored('employee.updated', '2026-12-18 09:00:00', [['address', 'Address', null, null, 'changed_only']]);

        $since = $this->history()['recorded_since'];

        $this->assertSame(['2026-12-01T09:00:00+00:00', '2026-12-18T09:00:00+00:00'], [$since['profile'], $since['address']]);
    }

    public function test_recorded_since_does_not_count_other_organisations_or_refused_entries_or_other_events_with_the_same_field_name(): void
    {
        $this->stored('employee.updated', '2026-12-01 09:00:00', [['first_name', 'First name', 'A', 'B']], ['sub_institute_id' => self::T2]);
        $this->stored('employee.updated', '2026-12-02 09:00:00', [['first_name', 'First name', 'A', 'B']], ['outcome' => 'denied']);
        // a leave decision also has a field called "status": it is not a change of an account status
        $this->stored('leave.request_decided', '2026-12-03 09:00:00', [['status', 'Request status', 'pending', 'approved']]);
        $this->stored('employee.updated', '2026-12-20 09:00:00', [['first_name', 'First name', 'A', 'B']]);

        $since = $this->history()['recorded_since'];

        $this->assertSame('2026-12-20T09:00:00+00:00', $since['profile']);
        $this->assertNull($since['status']);
    }

    public function test_recorded_since_is_remembered_for_ten_minutes(): void
    {
        $this->at('2026-12-23 10:00:00');
        $this->stored('employee.updated', '2026-12-20 09:00:00', [['first_name', 'First name', 'A', 'B']]);
        $this->assertSame('2026-12-20T09:00:00+00:00', $this->history()['recorded_since']['profile']);

        $this->stored('employee.updated', '2026-12-05 09:00:00', [['first_name', 'First name', 'A', 'B']]);
        $this->at('2026-12-23 10:09:00');
        $this->assertSame('2026-12-20T09:00:00+00:00', $this->history()['recorded_since']['profile'], 'nine minutes on: the remembered answer');

        $this->at('2026-12-23 10:11:00');
        $this->assertSame('2026-12-05T09:00:00+00:00', $this->history()['recorded_since']['profile'], 'eleven minutes on: asked again');
    }

    public function test_recorded_since_is_remembered_per_organisation(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:00:00', [['first_name', 'First name', 'A', 'B']]);
        $this->stored('employee.updated', '2026-12-04 09:00:00', [['first_name', 'First name', 'A', 'B']], ['sub_institute_id' => self::T2, 'entity_id' => self::CHIRAG, 'subject_user_id' => self::CHIRAG]);

        $this->assertSame('2026-12-20T09:00:00+00:00', $this->history(self::ASHA, self::HIRA)['recorded_since']['profile']);
        $this->assertSame('2026-12-04T09:00:00+00:00', $this->history(self::CHIRAG, self::DEEPA)['recorded_since']['profile']);
    }

    // ---- a host that has not got everything yet --------------------------------------------------------------------------------------------------------------------------

    public function test_without_the_audit_store_the_transfers_and_designations_are_still_read_and_nothing_fails(): void
    {
        $transfer = $this->transfer(self::ASHA, '2026-12-20 09:30:00');
        $designation = $this->designation(self::ASHA, '2026-12-21 09:30:00');
        Schema::drop('g2g_audit_change');
        Schema::drop('g2g_event');
        AuditSchema::flush();
        Cache::flush();

        $data = $this->history();

        $this->assertSame(["designation:{$designation}", "transfer:{$transfer}"], array_column($data['items'], 'id'));
        $this->assertSame('2026-12-20T09:30:00+00:00', $data['recorded_since']['transfer']);
        $this->assertNull($data['recorded_since']['profile']);
    }

    public function test_without_the_table_of_changes_there_is_no_audit_history_and_no_error(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['first_name', 'First name', 'A', 'B']]);
        Schema::drop('g2g_audit_change');
        AuditSchema::flush();
        Cache::flush();

        $data = $this->history();

        $this->assertSame([], $data['items']);
        $this->assertNull($data['recorded_since']['profile']);
    }

    public function test_without_the_tables_of_transfers_and_designations_nothing_fails(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['first_name', 'First name', 'A', 'B']]);
        Schema::drop('s_mobility_transfers');
        Schema::drop('org_designation');
        Cache::flush();

        $data = $this->history();

        $this->assertCount(1, $data['items']);
        $this->assertNull($data['recorded_since']['transfer']);
    }

    public function test_a_transfer_table_without_the_center_columns_is_read_for_departments_only(): void
    {
        $this->transfer(self::ASHA, '2026-12-20 09:30:00');
        Schema::table('s_mobility_transfers', function ($t) {
            $t->dropColumn(['from_location_id', 'to_location_id', 'from_location', 'to_location']);
        });

        $this->assertSame([['Department', 'Sales', 'Finance']], array_map(fn ($c) => [$c['label'], $c['from'], $c['to']], $this->items()[0]['changes']));
    }

    public function test_an_entry_with_a_payload_that_is_not_json_does_not_stop_the_list(): void
    {
        $this->stored('employee_reporting_line.changed', '2026-12-20 09:30:00', [], ['payload' => 'not json']);
        $this->stored('employee.updated', '2026-12-20 09:40:00', [['first_name', 'First name', 'A', 'B']], ['payload' => '']);

        $items = $this->items();

        $this->assertSame(['First name changed', 'Reporting manager changed'], array_column($items, 'title'), 'an entry that does not say who the manager became is not "removed"');
        $this->assertSame([], $items[1]['changes']);
    }

    // ---- who may read ----------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_person_their_manager_hr_an_administrator_and_an_auditor_read_it_and_a_colleague_does_not(): void
    {
        $this->directorySave(self::ASHA, '2026-12-20 09:30:00', ['first_name' => 'Ashaa']);

        foreach ([self::ASHA, self::MANAV, self::HIRA, self::ADITI, self::ARUN] as $reader) {
            $this->assertCount(1, $this->items(self::ASHA, $reader), "reader {$reader}");
        }

        $this->api('GET', $this->url(), self::BHARAT)->assertStatus(403)
            ->assertExactJson(['status' => 0, 'message' => "You do not have access to this person's record."]);
    }

    public function test_the_history_of_a_person_of_another_organisation_is_not_found_for_everybody_and_needs_a_token(): void
    {
        $this->stored('employee.updated', '2026-12-20 09:30:00', [['first_name', 'First name', 'A', 'B']], ['sub_institute_id' => self::T2, 'entity_id' => self::CHIRAG, 'subject_user_id' => self::CHIRAG]);

        foreach ([self::HIRA, self::ADITI] as $reader) {
            $this->api('GET', $this->url(self::CHIRAG), $reader)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'The person was not found.']);
        }

        $this->api('GET', $this->url(), null)->assertStatus(401);
    }

    public function test_the_word_centre_is_not_in_any_title_label_or_group_the_reader_makes(): void
    {
        foreach (array_merge(HistoryGroups::TITLE, HistoryGroups::GROUP_TITLE) as $title) {
            $this->assertStringNotContainsStringIgnoringCase('centre', $title);
        }

        $this->assertSame('Center', HistoryGroups::label('Centre'));
        $this->assertSame('the center', HistoryGroups::label('the centre'));
    }
}
