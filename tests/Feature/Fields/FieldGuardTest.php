<?php

namespace Tests\Feature\Fields;

use App\Http\Middleware\AiAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The guard (`CustomFieldsGuard`): "required" and every other rule of a custom field made real on a screen that already saves a record, WITHOUT editing that screen's save.
 *
 * The host is a stand-in route that behaves like a careless real one: it echoes everything it receives (so a test can see what the guard let through), creates an employee row, and answers
 * 201 with the new id in `data.id`, exactly the shape the real employee create answers. The registry entry that names it is set in config for the test.
 */
class FieldGuardTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        config(['fields.entities.tbluser.guard' => [
            ['method' => 'POST', 'uri' => 'api/test-host/employees', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/test-host/employees/{id}', 'surface' => 'edit'],
        ]]);

        Route::middleware(['api', AiAuth::class])->group(function () {
            Route::post('api/test-host/employees', function (Request $request) {
                $id = DB::table('tbluser')->insertGetId([
                    'user_name' => 'n' . uniqid(),
                    'first_name' => (string) $request->input('first_name'),
                    'sub_institute_id' => (int) $request->input('org'),
                    'status' => 1,
                ]);

                return response()->json(['status' => 1, 'message' => 'Employee created.', 'data' => ['id' => $id, 'seen' => array_keys($request->all())]], 201);
            });
            Route::put('api/test-host/employees/{id}', fn (Request $request, $id) => response()->json(['status' => 1, 'message' => 'Updated.', 'data' => ['id' => (int) $id, 'seen' => array_keys($request->all())]]));
            Route::post('api/test-host/refuses', fn (Request $request) => response()->json(['status' => 0, 'message' => 'The host said no.'], 422));
            Route::post('api/test-host/not-in-the-registry', fn (Request $request) => response()->json(['seen' => array_keys($request->all())]));
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    /** @param array<string, mixed> $body */
    private function host(string $method, string $path, array $as, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, $path, $body);
    }

    private function employees(): int
    {
        return (int) DB::table('tbluser')->count();
    }

    public function test_a_host_that_reads_everything_never_sees_the_custom_fields_and_the_answers_are_saved_for_the_new_record(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin);
        $hr = $this->person('hr_manager', [], self::A);

        $response = $this->host('POST', '/api/test-host/employees', $hr, ['first_name' => 'Meera', 'org' => self::A, 'custom_fields' => [(string) $id => '+91 98200 12345']])->assertStatus(201);

        $this->assertSame(['first_name', 'org'], $response->json('data.seen'), 'the host never meets custom_fields');
        $this->assertSame(['saved' => 1, 'ignored' => [], 'invalid' => []], $response->json('custom_fields'));
        $newId = (int) $response->json('data.id');
        $row = DB::table('g2g_custom_field_values')->first();
        $this->assertSame([self::A, 'tbluser', $newId, $id, '+91 98200 12345'], [(int) $row->sub_institute_id, $row->record_table, (int) $row->record_id, (int) $row->field_id, $row->value]);
        $this->assertSame(1, $response->json('status'), 'the host\'s own reply is otherwise untouched');
    }

    public function test_a_bad_answer_stops_the_save_before_the_host_runs(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin);
        $hr = $this->person('hr_manager', [], self::A);
        $before = $this->employees();

        $response = $this->host('POST', '/api/test-host/employees', $hr, ['first_name' => 'Meera', 'org' => self::A, 'custom_fields' => [(string) $id => 'not a phone']])->assertStatus(422);

        $this->assertSame($before, $this->employees(), 'the host never ran: no employee was created');
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
        $this->assertSame(0, $response->json('status'));
        $this->assertFalse($response->json('success'));
        $this->assertSame(['custom_fields.' . $id], array_keys($response->json('errors')));
        $this->assertSame('Enter a phone number such as +91 98765 43210.', $response->json('errors')['custom_fields.' . $id][0]);
    }

    public function test_a_required_field_is_enforced_even_when_the_request_does_not_mention_it(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, ['required' => true]);
        $hr = $this->person('hr_manager', [], self::A);
        $before = $this->employees();

        // An older client that has never heard of custom fields cannot slip round a rule an administrator made.
        $missing = $this->host('POST', '/api/test-host/employees', $hr, ['first_name' => 'Meera', 'org' => self::A])->assertStatus(422);
        $this->assertSame('This field is required.', $missing->json('errors')['custom_fields.' . $id][0]);
        $this->host('POST', '/api/test-host/employees', $hr, ['first_name' => 'Meera', 'org' => self::A, 'custom_fields' => [(string) $id => '']])->assertStatus(422);
        $this->assertSame($before, $this->employees());

        $this->host('POST', '/api/test-host/employees', $hr, ['first_name' => 'Meera', 'org' => self::A, 'custom_fields' => [(string) $id => '+91 98200 12345']])->assertStatus(201);
        $this->assertSame($before + 1, $this->employees());
    }

    public function test_an_edit_checks_what_it_mentions_and_leaves_the_rest_alone(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $must = $this->makeField($admin, ['label' => 'Must have', 'type' => 'text', 'required' => true]);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);

        // An edit that does not mention the field does not touch it (the employee may have been made before the rule).
        $this->host('PUT', "/api/test-host/employees/{$employee}", $hr, ['first_name' => 'Meera'])->assertOk()->assertJsonMissingPath('custom_fields');

        // An edit form re-sends every field it shows, empty ones included. A blank for a field this record never had is not a CHANGE: it does not stop the unrelated edit (decision D6, a
        // required field is for new records and for changes, not retroactive) and it does not write an empty row.
        $this->host('PUT', "/api/test-host/employees/{$employee}", $hr, ['first_name' => 'Meera', 'custom_fields' => [(string) $must => '  ']])->assertOk()->assertJsonPath('custom_fields.saved', 0);
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count(), 'no empty row for a field nobody touched');

        $this->host('PUT', "/api/test-host/employees/{$employee}", $hr, ['custom_fields' => [(string) $must => 'filled in']])->assertOk()->assertJsonPath('custom_fields.saved', 1);
        $this->assertSame('filled in', DB::table('g2g_custom_field_values')->where('record_id', $employee)->value('value'));

        // Once there is a value, CLEARING it is a change, and a required field refuses it.
        $refused = $this->host('PUT', "/api/test-host/employees/{$employee}", $hr, ['custom_fields' => [(string) $must => '']])->assertStatus(422);
        $this->assertSame('This field is required.', $refused->json('errors')['custom_fields.' . $must][0]);
        $this->assertSame('filled in', DB::table('g2g_custom_field_values')->where('record_id', $employee)->value('value'));
    }

    public function test_an_edit_that_re_sends_an_old_answer_unchanged_is_not_stopped_by_a_choice_taken_away_since(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $size = $this->makeField($admin, ['label' => 'Size', 'type' => 'dropdown', 'options' => [['label' => 'Small'], ['label' => 'Large']]]);
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);
        $this->host('PUT', "/api/test-host/employees/{$employee}", $hr, ['custom_fields' => [(string) $size => 'large']])->assertOk()->assertJsonPath('custom_fields.saved', 1);
        $this->fapi('PUT', "/fields/{$size}", $admin, ['options' => [['value' => 'small', 'label' => 'Small']]])->assertOk();

        // The employee form is saved again for another reason and re-sends every field it shows.
        $this->host('PUT', "/api/test-host/employees/{$employee}", $hr, ['first_name' => 'Meera', 'custom_fields' => [(string) $size => 'large']])
            ->assertOk()->assertJsonPath('custom_fields.saved', 0)->assertJsonPath('data.id', $employee);

        // Someone really changing it to the choice that is gone is told no.
        $other = $this->employee(self::A);
        $this->host('PUT', "/api/test-host/employees/{$other}", $hr, ['custom_fields' => [(string) $size => 'large']])->assertStatus(422);
    }

    public function test_a_host_that_refuses_saves_no_answers(): void
    {
        config(['fields.entities.tbluser.guard' => [['method' => 'POST', 'uri' => 'api/test-host/refuses', 'surface' => 'create', 'id_from' => 'data.id']]]);
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin);
        $hr = $this->person('hr_manager', [], self::A);

        $this->host('POST', '/api/test-host/refuses', $hr, ['custom_fields' => [(string) $id => '+91 98200 12345']])->assertStatus(422)->assertJsonPath('message', 'The host said no.');

        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_a_route_that_is_not_in_the_registry_is_left_completely_alone(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $this->makeField($admin, ['required' => true]);
        $hr = $this->person('hr_manager', [], self::A);

        $reply = $this->host('POST', '/api/test-host/not-in-the-registry', $hr, ['custom_fields' => ['1' => 'x']])->assertOk();

        $this->assertSame(['custom_fields'], $reply->json('seen'), 'a route nobody registered keeps what it was sent, and a required field does not block it');
    }

    public function test_answers_for_fields_this_person_does_not_have_are_reported_as_ignored(): void
    {
        $adminB = $this->fieldsAdmin(self::B);
        $theirs = $this->makeField($adminB);
        $hr = $this->person('hr_manager', [], self::A);

        $response = $this->host('POST', '/api/test-host/employees', $hr, ['first_name' => 'Meera', 'org' => self::A, 'custom_fields' => [(string) $theirs => '+91 98200 12345']])->assertStatus(201);

        $this->assertSame(0, $response->json('custom_fields.saved'));
        $this->assertSame([$theirs], $response->json('custom_fields.ignored'));
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count(), 'another organisation\'s field is never written to');
    }

    public function test_a_save_that_worked_but_whose_answers_could_not_be_stored_says_so_and_loses_nothing_silently(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin);
        $hr = $this->person('hr_manager', [], self::A);

        // The host creates the employee in ANOTHER organisation, so the record is not this person's to attach answers to.
        $response = $this->host('POST', '/api/test-host/employees', $hr, ['first_name' => 'Meera', 'org' => self::B, 'custom_fields' => [(string) $id => '+91 98200 12345']])->assertStatus(201);

        $this->assertArrayHasKey('error', $response->json('custom_fields'));
        $this->assertStringContainsString('again', $response->json('custom_fields.error'));
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_a_reply_is_byte_for_byte_the_hosts_when_no_custom_field_is_involved(): void
    {
        $hr = $this->person('hr_manager', [], self::A);
        $employee = $this->employee(self::A);

        $guarded = $this->host('PUT', "/api/test-host/employees/{$employee}", $hr, ['first_name' => 'Meera'])->assertOk()->getContent();

        $this->assertSame(json_encode(['status' => 1, 'message' => 'Updated.', 'data' => ['id' => $employee, 'seen' => ['first_name']]]), $guarded);
    }

    public function test_a_caller_the_host_would_refuse_is_left_to_the_hosts_own_authentication(): void
    {
        $this->json('POST', '/api/test-host/employees', ['first_name' => 'Meera', 'org' => self::A, 'custom_fields' => ['1' => 'x']])->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer not-a-real-token'])->json('POST', '/api/test-host/employees', ['custom_fields' => ['1' => 'x']])->assertStatus(401);
        $this->assertSame(0, $this->employees());
    }

    public function test_custom_fields_that_are_not_an_object_are_refused_in_words(): void
    {
        $hr = $this->person('hr_manager', [], self::A);
        $before = $this->employees();

        $this->host('POST', '/api/test-host/employees', $hr, ['org' => self::A, 'custom_fields' => 'nonsense'])->assertStatus(422)->assertJsonPath('success', false);
        $this->assertSame($before, $this->employees());
    }
}
