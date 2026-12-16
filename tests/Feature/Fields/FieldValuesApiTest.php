<?php

namespace Tests\Feature\Fields;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Field settings, the ANSWERS side of the API: who may read and write what is typed into a custom field, through the real routes, tokens and rights matrix on the in-memory database.
 *
 * What these pin: an HR person fills in an employee's fields with no right to Field settings at all (FS-003); every kind of answer is checked against its field (FS-005); a refused answer
 * is never reported as saved (FS-020); a deleted record or another organisation's record is "no such record" (FS-021); organisations never read or write each other's answers; the
 * field's own role lists and sensitivity decide who sees and who may change a value; and a list is answered in one call.
 */
class FieldValuesApiTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    /** @param array<string, mixed> $values */
    private function save(array $as, int $employee, array $values): \Illuminate\Testing\TestResponse
    {
        return $this->fapi('POST', "/values/tbluser/{$employee}", $as, ['values' => $values]);
    }

    private function stored(int $employee, int $field, int $org = self::A): ?string
    {
        $value = DB::table('g2g_custom_field_values')->where(['record_table' => 'tbluser', 'record_id' => $employee, 'field_id' => $field, 'sub_institute_id' => $org])->value('value');

        return $value === null ? null : (string) $value;
    }

    // ── an HR person fills in a record ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_hr_person_with_no_field_settings_right_fills_in_an_employees_fields(): void   // FS-003
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);

        $this->fapi('GET', '/catalogue', $hr)->assertStatus(403);   // she may not open Field settings...

        $saved = $this->save($hr, $employee, [(string) $id => '+91 98200 12345'])->assertOk()->json('data');   // ...and does not need to
        $this->assertSame(1, $saved['saved']);

        $row = DB::table('g2g_custom_field_values')->first();
        $this->assertSame([self::A, 'tbluser', $employee, $id, '+91 98200 12345'], [(int) $row->sub_institute_id, $row->record_table, (int) $row->record_id, (int) $row->field_id, $row->value]);

        $field = $this->fapi('GET', "/resolve/tbluser/edit?record={$employee}", $hr)->assertOk()->json('data.fields.0');
        $this->assertSame([$id, 'phone', true, '+91 98200 12345'], [$field['id'], $field['type'], $field['editable'], $field['value']]);
        $this->assertSame('+91 98200 12345', $this->fapi('GET', "/values/tbluser/{$employee}", $hr)->assertOk()->json("data.values.{$id}"));
    }

    public function test_the_fields_of_a_screen_are_available_without_a_record_for_an_add_form(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, ['required' => true]);
        $hr = $this->person('hr_manager', [], self::A);

        $fields = $this->fapi('GET', '/resolve/tbluser/create', $hr)->assertOk()->json('data.fields');

        $this->assertSame([$id], array_column($fields, 'id'));
        $this->assertTrue($fields[0]['required']);
        $this->assertTrue($fields[0]['editable']);
        $this->assertArrayNotHasKey('value', $fields[0], 'no record, no answer');

        // The form learns whether to offer "Add or change custom fields" from the same reply: an HR person who holds no Field settings right is told no, an administrator yes.
        $this->assertFalse($this->fapi('GET', '/resolve/tbluser/create', $hr)->json('data.can_manage'));
        $this->assertTrue($this->fapi('GET', '/resolve/tbluser/create', $admin)->json('data.can_manage'));
        $this->fapi('GET', '/resolve/tbluser/nonsense', $hr)->assertStatus(404);
        $this->fapi('GET', '/resolve/tbluser/detail?record=999999', $hr)->assertStatus(404);
    }

    // ── an answer is checked against its field ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_kind_of_answer_is_checked_against_its_field_and_a_refusal_is_never_reported_as_saved(): void   // FS-005, FS-020
    {
        $admin = $this->fieldsAdmin(self::A);
        $phone = $this->makeField($admin, ['label' => 'Phone', 'type' => 'phone']);
        $size = $this->makeField($admin, ['label' => 'Size', 'type' => 'dropdown', 'options' => [['label' => 'Small'], ['label' => 'Large']]]);
        $joined = $this->makeField($admin, ['label' => 'Joined', 'type' => 'date']);
        $kids = $this->makeField($admin, ['label' => 'Kids', 'type' => 'number', 'number_min' => '0', 'number_max' => '9']);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);

        $refused = $this->save($hr, $employee, [(string) $phone => 'abc', (string) $size => 'huge', (string) $joined => '2026-13-45', (string) $kids => '12'])->assertStatus(422);

        $this->assertFalse($refused->json('success'));
        $this->assertSame(0, $refused->json('data.saved'));
        $this->assertEqualsCanonicalizing(["custom_fields.{$phone}", "custom_fields.{$size}", "custom_fields.{$joined}", "custom_fields.{$kids}"], array_keys($refused->json('errors')));
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count(), 'nothing was written');

        $this->save($hr, $employee, [(string) $phone => '+91 98200 12345', (string) $size => 'large', (string) $joined => '2026-04-01', (string) $kids => '3'])->assertOk()->assertJsonPath('data.saved', 4);
        $this->assertSame('large', $this->stored($employee, $size));
        $this->assertSame('2026-04-01', $this->stored($employee, $joined));
    }

    public function test_one_good_answer_among_bad_ones_is_saved_and_the_bad_ones_are_named(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $phone = $this->makeField($admin, ['label' => 'Phone', 'type' => 'phone']);
        $kids = $this->makeField($admin, ['label' => 'Kids', 'type' => 'number', 'number_max' => '9']);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);

        $reply = $this->save($hr, $employee, [(string) $phone => '+91 98200 12345', (string) $kids => '99'])->assertOk()->json('data');

        $this->assertSame(1, $reply['saved']);
        $this->assertSame([(string) $kids], array_map('strval', array_keys($reply['invalid'])));
        $this->assertSame('+91 98200 12345', $this->stored($employee, $phone));
        $this->assertNull($this->stored($employee, $kids));
    }

    public function test_a_required_field_may_not_be_blanked_but_a_field_left_out_is_left_alone(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $must = $this->makeField($admin, ['label' => 'Must have', 'type' => 'text', 'required' => true]);
        $may = $this->makeField($admin, ['label' => 'May have', 'type' => 'text']);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);
        $this->save($hr, $employee, [(string) $must => 'kept', (string) $may => 'also kept'])->assertOk();

        $refusal = $this->save($hr, $employee, [(string) $must => ''])->assertStatus(422);
        $this->assertSame(['This field is required.'], $refusal->json('errors')['custom_fields.' . $must], 'the key itself contains a dot, so it is read as a key and not as a path');
        $this->assertSame('kept', $this->stored($employee, $must));

        $this->save($hr, $employee, [(string) $may => ''])->assertOk()->assertJsonPath('data.saved', 1);
        $this->assertNull($this->stored($employee, $may), 'an optional answer can be cleared');
        $this->assertSame('kept', $this->stored($employee, $must), 'the field that was not sent is untouched');

        $this->save($hr, $employee, [])->assertOk()->assertJsonPath('data.saved', 0);
    }

    public function test_an_answer_that_has_not_changed_is_never_refused_even_when_its_choice_was_taken_away_since(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $size = $this->makeField($admin, ['label' => 'Size', 'type' => 'dropdown', 'options' => [['label' => 'Small'], ['label' => 'Large']]]);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);
        $other = $this->employee(self::A);
        $this->save($hr, $employee, [(string) $size => 'large'])->assertOk()->assertJsonPath('data.saved', 1);

        // The administrator takes "Large" away. Nothing saved is touched.
        $this->fapi('PUT', "/fields/{$size}", $admin, ['options' => [['value' => 'small', 'label' => 'Small']]])->assertOk();

        // An edit form re-sends what it was showing: the old answer, unchanged. That is not the editor's fault and is not refused.
        $this->save($hr, $employee, [(string) $size => 'large'])->assertOk()->assertJsonPath('data.saved', 0)->assertJsonPath('data.ignored', []);
        $this->assertSame('large', $this->stored($employee, $size));

        // A NEW answer with that choice is refused, a changed one that is on offer is saved.
        $this->save($hr, $other, [(string) $size => 'large'])->assertStatus(422);
        $this->save($hr, $employee, [(string) $size => 'small'])->assertOk()->assertJsonPath('data.saved', 1);
        $this->assertSame('small', $this->stored($employee, $size));
    }

    public function test_an_answer_for_a_field_that_does_not_exist_here_is_reported_and_never_stored(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $mine = $this->makeField($admin);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);

        $reply = $this->save($hr, $employee, ['999999' => 'x', 'abc' => 'y', '1.5' => 'z'])->assertStatus(422)->json('data');

        $this->assertSame([999999], $reply['ignored']);
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
        $this->save($hr, $employee, [(string) $mine => '+91 98200 12345', '999999' => 'x'])->assertOk()->assertJsonPath('data.ignored.0', 999999);
        $this->fapi('POST', "/values/tbluser/{$employee}", $hr, ['values' => 'not an object'])->assertStatus(422);
    }

    // ── records: real, this organisation's, and the person's to see or change ───────────────────────────────────────────────────────────

    public function test_another_organisations_record_and_a_deleted_one_are_no_such_record(): void   // FS-021
    {
        $adminA = $this->fieldsAdmin(self::A);
        $id = $this->makeField($adminA);
        $hrB = $this->person('hr_manager', [], self::B);
        $hrA = $this->person('hr_manager', [], self::A);
        $employeeA = $this->employee(self::A);
        $gone = $this->employee(self::A, ['deleted_at' => now()]);
        $this->save($hrA, $employeeA, [(string) $id => '+91 98200 12345'])->assertOk();

        $this->save($hrB, $employeeA, [(string) $id => 'takeover'])->assertStatus(404);
        $this->fapi('GET', "/values/tbluser/{$employeeA}", $hrB)->assertStatus(404);
        $this->fapi('GET', "/resolve/tbluser/detail?record={$employeeA}", $hrB)->assertStatus(404);
        $this->save($hrA, $gone, [(string) $id => 'x'])->assertStatus(404);
        $this->save($hrA, 424242, [(string) $id => 'x'])->assertStatus(404);
        $this->assertSame('+91 98200 12345', $this->stored($employeeA, $id), 'A\'s answer is untouched');
        $this->assertSame(1, DB::table('g2g_custom_field_values')->count());
    }

    public function test_an_organisations_field_is_not_reachable_from_another_organisations_record(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $id = $this->makeField($adminA);
        $hrB = $this->person('hr_manager', [], self::B);
        $employeeB = $this->employee(self::B);

        $this->save($hrB, $employeeB, [(string) $id => '+91 98200 12345'])->assertStatus(422)->assertJsonPath('data.ignored.0', $id);
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
        $this->assertSame([], $this->fapi('GET', "/resolve/tbluser/edit?record={$employeeB}", $hrB)->json('data.fields'));
    }

    public function test_a_group_delegates_login_is_not_an_employee_record(): void
    {
        Schema::table('tbluser', fn ($t) => $t->unsignedBigInteger('group_home_user_id')->nullable());
        $adminA = $this->fieldsAdmin(self::A1);
        $id = $this->makeField($adminA);
        $hr = $this->person('hr_manager', [], self::A1);
        $delegate = $this->employee(self::A1, ['group_home_user_id' => 12345]);
        $real = $this->employee(self::A1);

        $this->save($hr, $delegate, [(string) $id => '+91 98200 12345'])->assertStatus(404);
        $this->save($hr, $real, [(string) $id => '+91 98200 12345'])->assertOk();
    }

    public function test_a_person_may_see_their_own_record_but_not_change_it_or_see_colleagues(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin);
        $hr = $this->person('hr_manager', [], self::A);
        $me = $this->person('employee', [], self::A);
        $colleague = $this->employee(self::A);
        $this->save($hr, $me['id'], [(string) $id => '+91 98200 12345'])->assertOk();
        $this->save($hr, $colleague, [(string) $id => '+91 98765 43210'])->assertOk();

        $this->assertSame('+91 98200 12345', $this->fapi('GET', "/values/tbluser/{$me['id']}", $me)->assertOk()->json("data.values.{$id}"));
        $this->fapi('GET', "/values/tbluser/{$colleague}", $me)->assertStatus(403);
        $this->save($me, $me['id'], [(string) $id => '+91 11111 11111'])->assertStatus(403);
        $this->assertSame('+91 98200 12345', $this->stored($me['id'], $id));
    }

    // ── the field's own rules: who sees it, who changes it, what is hidden ──────────────────────────────────────────────────────────────

    public function test_a_field_limited_to_some_roles_is_invisible_to_the_others_and_read_only_to_viewers(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $secret = $this->makeField($admin, ['label' => 'Only for admins', 'type' => 'text', 'view_roles' => ['administrator']]);
        $locked = $this->makeField($admin, ['label' => 'Admins change it', 'type' => 'text', 'edit_roles' => ['administrator']]);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);

        $fields = collect($this->fapi('GET', "/resolve/tbluser/edit?record={$employee}", $hr)->assertOk()->json('data.fields'))->keyBy('id');

        $this->assertArrayNotHasKey($secret, $fields->all(), 'not in the HR person\'s form at all');
        $this->assertFalse($fields[$locked]['editable'], 'seen, but not theirs to change');
        $this->save($hr, $employee, [(string) $secret => 'x', (string) $locked => 'y'])->assertStatus(422)->assertJsonPath('data.saved', 0);
        $this->save($admin, $employee, [(string) $secret => 'x', (string) $locked => 'y'])->assertOk()->assertJsonPath('data.saved', 2);
    }

    public function test_a_sensitive_answer_is_masked_in_a_list_for_everybody_who_may_not_change_it(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, ['label' => 'Blood group', 'type' => 'text', 'sensitive' => true, 'edit_roles' => ['administrator']]);
        $hr = $this->person('hr_manager', [], self::A);
        $me = $this->person('employee', [], self::A);
        $employee = $this->employee(self::A);
        $this->save($admin, $employee, [(string) $id => 'O positive'])->assertOk();
        $this->save($admin, $me['id'], [(string) $id => 'A positive'])->assertOk();

        $asAdmin = $this->fapi('GET', "/values/tbluser?ids={$employee}", $admin)->assertOk()->json('data');
        $this->assertSame('O positive', $asAdmin['values'][(string) $employee][(string) $id], 'the person who may change it sees it');

        $asHr = $this->fapi('GET', "/values/tbluser?ids={$employee}", $hr)->assertOk()->json('data');
        $this->assertSame([$id], array_column($asHr['fields'], 'id'));
        $this->assertSame('••••', $asHr['values'][(string) $employee][(string) $id], 'a privileged role sees that there is an answer, not what it is');

        $asMe = $this->fapi('GET', "/values/tbluser?ids={$me['id']}", $me)->assertOk()->json('data');
        $this->assertSame([], $asMe['fields'], 'an ordinary employee is not even given the column');
        $this->assertStringNotContainsString('positive', json_encode($asMe));
    }

    public function test_a_person_without_a_sensitive_field_view_role_does_not_receive_its_detail_answer(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, [
            'label' => 'Medical note',
            'type' => 'text',
            'sensitive' => true,
            'view_roles' => ['administrator'],
        ]);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);

        $this->save($admin, $employee, [(string) $id => 'SECRET-MEDICAL-4471'])->assertOk();

        $asHr = $this->fapi('GET', "/resolve/tbluser/detail?record={$employee}", $hr)->assertOk()->json('data');
        $this->assertArrayNotHasKey($id, collect($asHr['fields'])->keyBy('id')->all());
        $this->assertStringNotContainsString('SECRET-MEDICAL-4471', json_encode($asHr));

        $asAdmin = $this->fapi('GET', "/resolve/tbluser/detail?record={$employee}", $admin)->assertOk()->json('data');
        $this->assertSame('SECRET-MEDICAL-4471', collect($asAdmin['fields'])->firstWhere('id', $id)['value']);
    }

    // ── a list in one call ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_list_is_answered_in_one_call_and_only_for_real_records_of_this_organisation(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $id = $this->makeField($adminA);
        $hr = $this->person('hr_manager', [], self::A);
        $one = $this->employee(self::A);
        $two = $this->employee(self::A);
        $other = $this->employee(self::B);
        $gone = $this->employee(self::A, ['deleted_at' => now()]);
        $this->save($hr, $one, [(string) $id => '+91 98200 11111'])->assertOk();
        $this->save($hr, $two, [(string) $id => '+91 98200 22222'])->assertOk();

        $data = $this->fapi('GET', "/values/tbluser?ids={$one},{$two},{$other},{$gone},0,abc,999999", $hr)->assertOk()->json('data');

        $this->assertSame([(string) $one, (string) $two], array_map('strval', array_keys($data['values'])));
        $this->assertSame('+91 98200 11111', $data['values'][(string) $one][(string) $id]);
        $this->assertSame('+91 98200 22222', $data['values'][(string) $two][(string) $id]);
        $this->assertSame([], $this->fapi('GET', '/values/tbluser', $hr)->assertOk()->json('data.values'), 'no ids, no answers');
    }

    public function test_an_answer_row_that_claims_another_organisation_is_never_read_as_this_ones(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $id = $this->makeField($admin);
        $employee = $this->employee(self::A);
        $row = ['field_id' => $id, 'record_table' => 'tbluser', 'record_id' => $employee, 'created_at' => now(), 'updated_at' => now()];
        // Whatever put it there (an old import, a hand edit): a row of this record and this field that says it is B's. It is not A's answer, and A's screens must not show it as one.
        DB::table('g2g_custom_field_values')->insert($row + ['sub_institute_id' => self::B, 'value' => 'the secret of B']);

        $this->assertNull($this->fapi('GET', "/values/tbluser/{$employee}", $hr)->assertOk()->json("data.values.{$id}"));
        $this->assertNull($this->fapi('GET', "/values/tbluser?ids={$employee}", $hr)->assertOk()->json("data.values.{$employee}.{$id}"));
        $this->assertNull($this->fapi('GET', "/resolve/tbluser/edit?record={$employee}", $hr)->assertOk()->json('data.fields.0.value'));
        $this->assertStringNotContainsString('secret', (string) $this->fapi('GET', "/values/tbluser?ids={$employee}", $hr)->getContent());
    }

    public function test_a_list_may_ask_for_only_some_of_the_fields_and_never_for_one_it_may_not_see(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $adminB = $this->fieldsAdmin(self::B);
        $hr = $this->person('hr_manager', [], self::A);
        $phone = $this->makeField($adminA);
        $badge = $this->makeField($adminA, ['label' => 'Employee Identification', 'type' => 'text']);
        $secret = $this->makeField($adminA, ['label' => 'Only for admins', 'type' => 'text', 'view_roles' => ['administrator']]);
        $theirs = $this->makeField($adminB, ['label' => 'Professional Registration Number', 'type' => 'text']);
        $one = $this->employee(self::A);
        $this->save($adminA, $one, [(string) $phone => '+91 98200 11111', (string) $badge => 'EMP-1', (string) $secret => 'classified'])->assertOk();

        $all = $this->fapi('GET', "/values/tbluser?ids={$one}", $hr)->assertOk()->json('data');
        $this->assertSame([$phone, $badge], array_column($all['fields'], 'id'), 'with no field named: every field this person may see in a list, and not the one limited to administrators');

        $some = $this->fapi('GET', "/values/tbluser?ids={$one}&fields={$badge}", $hr)->assertOk()->json('data');
        $this->assertSame([$badge], array_column($some['fields'], 'id'));
        $this->assertSame([(string) $badge => 'EMP-1'], $some['values'][(string) $one], 'only the named field travels');

        $named = $this->fapi('GET', "/values/tbluser?ids={$one}&fields={$secret},{$theirs}", $hr)->assertOk()->json('data');
        $this->assertSame([], $named['fields'], 'naming a field this person may not see, or a field of another organisation, adds nothing');
        $this->assertStringNotContainsString('classified', json_encode($named));

        $junk = $this->fapi('GET', "/values/tbluser?ids={$one}&fields=abc,0,-4", $hr)->assertOk()->json('data');
        $this->assertSame([$phone, $badge], array_column($junk['fields'], 'id'), 'a list with no usable id is no list');
    }
}
