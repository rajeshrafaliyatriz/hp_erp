<?php

namespace Tests\Feature\Fields;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * THE OLDER ADDRESS OF THE ANSWERS: `GET|POST /api/platform/fields/values/{record}/{id}` (`App\Http\Controllers\Platform\CustomFieldValueController`).
 *
 * It is kept, in the shape it always answered in, because the front end that is in production on the day this back end is deployed still calls it. It used to be a second implementation
 * with weaker rules (nothing of a field's own roles, of a sensitive field, of "required", of the record's own rule; the organisation from a header a platform owner could set). The
 * cold review of 16 Dec 2026 found a role given ONE Platform Services module row (to open Workflows, say) could read an HR-only answer through it and overwrite it. It is now an
 * adapter over the same `ValueStore` the new routes use.
 *
 * Two kinds of test live here:
 *   - the pins that used to live in `FieldSettingsCharacterisationTest` (what the older routes have always promised: the reply shape, 404 for a record that is not the caller's, the
 *     answers that are kept and the ones that are reported), ported to the world that has the new tables, because the answer now comes from the new engine;
 *   - what the adapter was made for: the same rules as the new routes, whoever calls.
 */
final class FieldOlderValueRoutesTest extends TestCase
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

    /** A call to the older address of the answers. @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body  @param  array<string, string>  $headers */
    private function older(string $method, string $path, array $as, array $body = [], array $headers = []): TestResponse
    {
        return $this->withHeaders($headers + $as['h'])->json($method, '/api/platform/fields/values' . $path, $body);
    }

    /** An administrator of organisation A who passes the older routes' own gate: view on the Platform Services row of one module. */
    private function administrator(): array
    {
        return $this->person('administrator', ['organization' => ['view']], self::A);
    }

    private function answer(int $fieldId, int $recordId, ?string $value, int $org = self::A): void
    {
        DB::table('g2g_custom_field_values')->insert(['sub_institute_id' => $org, 'field_id' => $fieldId, 'record_table' => 'tbluser', 'record_id' => $recordId, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function stored(int $fieldId, int $recordId): ?string
    {
        $value = DB::table('g2g_custom_field_values')->where('field_id', $fieldId)->where('record_id', $recordId)->value('value');

        return $value === null ? null : (string) $value;
    }

    // ── what the older routes have always promised ────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_no_platform_services_row_is_refused_on_both(): void
    {
        $nobody = $this->person('employee', [], self::A);
        $employee = $this->employee(self::A);

        $this->older('GET', "/tbluser/{$employee}", $nobody)->assertStatus(403);
        $this->older('POST', "/tbluser/{$employee}", $nobody, ['values' => []])->assertStatus(403);
    }

    public function test_the_read_keeps_its_older_shape(): void
    {
        $admin = $this->administrator();
        $employee = $this->employee(self::A);
        $size = $this->rawField(self::A, ['field_label' => 'Size', 'field_name' => 'size', 'field_type' => 'dropdown', 'field_message' => 'Pick one', 'sort_order' => 1]);
        DB::table('tblfields_data')->insert([['field_id' => $size, 'display_text' => 'Small', 'display_value' => 's'], ['field_id' => $size, 'display_text' => 'Large', 'display_value' => 'l']]);
        $grade = $this->rawField(self::A, ['field_label' => 'Grade', 'field_name' => 'grade', 'field_type' => 'number', 'sort_order' => 2, 'required' => 1, 'min_value' => '1', 'max_value' => '9']);
        $this->answer($grade, $employee, '4');

        $data = $this->older('GET', "/tbluser/{$employee}", $admin)->assertOk()->json('data');

        $this->assertSame('tbluser', $data['record_table']);
        $this->assertSame($employee, $data['record_id']);
        $this->assertSame(['Size', 'Grade'], array_column($data['fields'], 'field_label'), 'in the order the organisation set');

        $first = $data['fields'][0];
        $this->assertEqualsCanonicalizing(
            ['id', 'field_name', 'field_label', 'field_type', 'field_message', 'required', 'sort_order', 'min_value', 'max_value', 'validation_pattern', 'options', 'value'],
            array_keys($first),
            'the keys the older screens read',
        );
        $this->assertSame(['size', 'dropdown', 'Pick one', false, null], [$first['field_name'], $first['field_type'], $first['field_message'], $first['required'], $first['value']]);
        $this->assertSame([['display_text' => 'Small', 'display_value' => 's'], ['display_text' => 'Large', 'display_value' => 'l']], $first['options']);

        $second = $data['fields'][1];
        $this->assertSame(['number', true, '1', '9', '4'], [$second['field_type'], $second['required'], $second['min_value'], $second['max_value'], $second['value']]);
    }

    public function test_a_record_of_another_organisation_reads_as_not_found(): void
    {
        $admin = $this->administrator();
        $foreign = $this->employee(self::B);

        $this->older('GET', "/tbluser/{$foreign}", $admin)->assertStatus(404);
        $this->older('POST', "/tbluser/{$foreign}", $admin, ['values' => []])->assertStatus(404);
    }

    public function test_record_zero_gives_the_fields_of_a_record_that_is_not_saved_yet_with_no_values(): void
    {
        $admin = $this->administrator();
        $this->rawField(self::A, ['field_label' => 'Grade', 'field_name' => 'grade']);

        $fields = $this->older('GET', '/tbluser/0', $admin)->assertOk()->json('data.fields');

        $this->assertSame(['Grade', null], [$fields[0]['field_label'], $fields[0]['value']]);
    }

    public function test_saving_keeps_the_valid_answers_and_reports_the_ignored_and_the_invalid(): void
    {
        $admin = $this->administrator();
        $employee = $this->employee(self::A);
        $number = $this->rawField(self::A, ['field_type' => 'number', 'min_value' => '5', 'max_value' => '10', 'field_name' => 'n']);
        $code = $this->rawField(self::A, ['field_type' => 'text', 'validation_pattern' => '^[A-Z]{2}\d{4}$', 'field_name' => 'c']);
        $foreign = $this->rawField(self::B, ['field_name' => 'f']);

        $result = $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [$number => '3', $code => 'AB1234', $foreign => 'x']])->assertOk()->json('data');

        $this->assertSame(1, $result['saved']);
        $this->assertSame([$foreign], $result['ignored']);
        $this->assertSame([$number => 'Below the minimum of 5.'], $result['invalid']);
        $this->assertSame('AB1234', $this->stored($code, $employee));
        $this->assertNull($this->stored($number, $employee), 'a refused answer is not stored');
        $this->assertNull($this->stored($foreign, $employee), 'and an answer to another organisation\'s field is not either');
    }

    public function test_a_field_left_out_of_a_save_is_left_alone(): void
    {
        $admin = $this->administrator();
        $employee = $this->employee(self::A);
        $kept = $this->rawField(self::A, ['field_name' => 'kept']);
        $sent = $this->rawField(self::A, ['field_name' => 'sent']);
        $this->answer($kept, $employee, 'stays');

        $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [$sent => 'x']])->assertOk();

        $this->assertSame('stays', $this->stored($kept, $employee));
        $this->assertSame('x', $this->stored($sent, $employee));
    }

    public function test_a_dropdown_answer_that_is_not_one_of_its_choices_is_refused(): void
    {
        $admin = $this->administrator();
        $employee = $this->employee(self::A);
        $dropdown = $this->rawField(self::A, ['field_type' => 'dropdown', 'field_name' => 'd']);
        DB::table('tblfields_data')->insert(['field_id' => $dropdown, 'display_text' => 'A', 'display_value' => 'a']);

        $response = $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [$dropdown => 'zzz']])->assertStatus(422);

        $this->assertSame('Pick one of the choices.', $response->json('data.invalid.' . $dropdown));
        $this->assertNull($this->stored($dropdown, $employee));

        $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [$dropdown => 'a']])->assertOk()->assertJsonPath('data.saved', 1);
    }

    public function test_a_date_that_is_not_a_date_is_refused(): void
    {
        $admin = $this->administrator();
        $employee = $this->employee(self::A);
        $date = $this->rawField(self::A, ['field_type' => 'date', 'field_name' => 'dt']);

        $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [$date => '31/02/2026']])->assertStatus(422);
        $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [$date => '2026-02-28']])->assertOk()->assertJsonPath('data.saved', 1);
    }

    public function test_a_save_where_every_answer_was_refused_is_a_422_and_never_says_saved(): void
    {
        $admin = $this->administrator();
        $employee = $this->employee(self::A);
        $number = $this->rawField(self::A, ['field_type' => 'number', 'min_value' => '5', 'field_name' => 'n']);

        $response = $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [$number => '1']]);

        $response->assertStatus(422);
        $this->assertFalse($response->json('success'));
        $this->assertNotSame('Saved.', $response->json('message'));
        $this->assertSame(0, $response->json('data.saved'));
        $this->assertArrayHasKey('custom_fields.' . $number, $response->json('errors'));
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_answers_cannot_be_written_to_a_record_that_was_deleted(): void
    {
        $admin = $this->administrator();
        $field = $this->rawField(self::A, ['field_name' => 'x']);
        $gone = $this->employee(self::A, ['deleted_at' => now()]);

        $this->older('POST', "/tbluser/{$gone}", $admin, ['values' => [$field => 'x']])->assertStatus(404);
        $this->older('GET', "/tbluser/{$gone}", $admin)->assertStatus(404);

        $this->assertSame(0, DB::table('g2g_custom_field_values')->where('record_id', $gone)->count());
    }

    public function test_a_kind_of_record_that_cannot_carry_a_field_is_not_found(): void
    {
        $admin = $this->administrator();

        $this->older('GET', '/tblpayroll/1', $admin)->assertStatus(404);
        $this->older('POST', '/tblpayroll/1', $admin, ['values' => ['1' => 'x']])->assertStatus(404);
    }

    // ── what the adapter is for: the same rules as the new routes, whoever calls ──────────────────────────────────────────────────────

    public function test_a_role_given_one_platform_services_row_for_something_else_cannot_read_or_overwrite_an_employees_answers(): void
    {
        $employee = $this->employee(self::A);
        $field = $this->rawField(self::A, ['field_name' => 'pan', 'field_label' => 'PAN']);
        $this->answer($field, $employee, 'ABCDE1234F');
        // A department head given "view" on a module row to open Workflows: the older routes' own gate lets them through. The employee record's own rule does not.
        $head = $this->person('department_head', ['organization' => ['view']], self::A);

        $read = $this->older('GET', "/tbluser/{$employee}", $head);
        $write = $this->older('POST', "/tbluser/{$employee}", $head, ['values' => [$field => 'ZZZZZ9999Z']]);

        $this->assertContains($read->getStatusCode(), [403, 404], 'the record is not theirs to open');
        $this->assertStringNotContainsString('ABCDE1234F', (string) $read->getContent());
        $this->assertContains($write->getStatusCode(), [403, 404]);
        $this->assertSame('ABCDE1234F', $this->stored($field, $employee), 'and nothing was overwritten');
    }

    public function test_a_field_limited_to_certain_roles_is_not_shown_to_or_taken_from_another_role(): void
    {
        $owner = $this->fieldsAdmin(self::A);
        $employee = $this->employee(self::A);
        $secret = $this->makeField($owner, ['label' => 'Union number', 'type' => 'text', 'view_roles' => ['hr_manager'], 'edit_roles' => ['hr_manager']]);
        $this->fapi('POST', "/values/tbluser/{$employee}", $this->person('hr_manager', [], self::A), ['values' => [(string) $secret => 'U-77']])->assertOk();
        $this->assertSame('U-77', $this->stored($secret, $employee));

        // An HR executive may edit employees and holds a module row, so the older routes let them in; the FIELD is not theirs.
        $executive = $this->person('hr_executive', ['organization' => ['view']], self::A);
        $read = $this->older('GET', "/tbluser/{$employee}", $executive)->assertOk()->json('data.fields');
        $this->assertSame([], array_column($read, 'field_label'), 'the field is not in what they are shown');

        $write = $this->older('POST', "/tbluser/{$employee}", $executive, ['values' => [(string) $secret => 'changed']]);
        $this->assertSame(0, (int) ($write->json('data.saved') ?? 0), 'nothing was saved');
        $this->assertSame('U-77', $this->stored($secret, $employee), 'and the answer is as it was');

        $manager = $this->person('hr_manager', ['organization' => ['view']], self::A);
        $this->assertSame(['Union number'], array_column($this->older('GET', "/tbluser/{$employee}", $manager)->assertOk()->json('data.fields'), 'field_label'), 'the role it is for still sees it');
    }

    public function test_a_sensitive_answer_saved_through_the_older_route_keeps_its_value_out_of_the_audit_rows(): void
    {
        $admin = $this->administrator();
        $field = $this->makeField($this->fieldsAdmin(self::A), ['label' => 'Union number', 'type' => 'text', 'sensitive' => true]);
        $employee = $this->employee(self::A);

        $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [(string) $field => 'SECRET-OLDER-4471']])->assertOk();

        $event = DB::table('g2g_event')->where('type', 'fields.sensitive_answer_changed')->first();
        $this->assertNotNull($event, 'the older route uses the sensitive-answer audit event');
        $change = DB::table('g2g_audit_change')->where('event_id', $event->id)->first();
        $this->assertSame('changed_only', $change->classification);
        $this->assertNull($change->old_raw);
        $this->assertNull($change->new_raw);

        $everything = json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);
        $this->assertStringNotContainsString('SECRET-OLDER-4471', (string) $everything, 'the sensitive answer is not stored in either audit table');
    }

    public function test_a_required_answer_cannot_be_blanked_through_the_older_route_either(): void
    {
        $admin = $this->administrator();
        $employee = $this->employee(self::A);
        $required = $this->rawField(self::A, ['field_name' => 'must', 'field_label' => 'Must', 'required' => 1]);
        $this->answer($required, $employee, 'filled');

        $response = $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [$required => '']]);

        $response->assertStatus(422);
        $this->assertSame('filled', $this->stored($required, $employee), 'the answer stays');
    }

    public function test_the_organisation_is_the_token_owners_and_a_header_naming_another_is_ignored(): void
    {
        $owner = $this->administrator();
        $this->makePlatformOwner($owner);
        $foreign = $this->employee(self::B);
        $field = $this->rawField(self::B, ['field_name' => 'b_only']);
        $this->answer($field, $foreign, 'B secret', self::B);

        // A platform owner may name any organisation on the platform's other routes (X-AI-Institute-Id). Here the header is not read: the organisation is the one the token belongs to.
        $headers = ['X-AI-Institute-Id' => (string) self::B];
        $read = $this->older('GET', "/tbluser/{$foreign}", $owner, [], $headers);
        $write = $this->older('POST', "/tbluser/{$foreign}", $owner, ['values' => [$field => 'overwritten']], $headers);

        $read->assertStatus(404);
        $write->assertStatus(404);
        $this->assertStringNotContainsString('B secret', (string) $read->getContent());
        $this->assertSame('B secret', $this->stored($field, $foreign));
    }

    public function test_an_answer_to_a_field_the_platform_offers_is_taken_here_too(): void
    {
        $admin = $this->administrator();
        $platformOwner = $this->fieldsAdmin(self::B);
        $this->makePlatformOwner($platformOwner);
        $offered = $this->makeField($platformOwner, ['label' => 'Blood group', 'type' => 'text']);
        $this->fapi('POST', "/fields/{$offered}/offer", $platformOwner)->assertOk();
        $this->fapi('POST', "/fields/{$offered}/org-state", $this->fieldsAdmin(self::A), ['enabled' => true])->assertOk();
        $employee = $this->employee(self::A);

        $fields = $this->older('GET', "/tbluser/{$employee}", $admin)->assertOk()->json('data.fields');
        $this->assertSame(['Blood group'], array_column($fields, 'field_label'), 'the older route used to know only the organisation\'s own fields');

        $this->older('POST', "/tbluser/{$employee}", $admin, ['values' => [(string) $offered => 'O+']])->assertOk()->assertJsonPath('data.saved', 1);
        $this->assertSame('O+', $this->stored($offered, $employee));
    }
}
