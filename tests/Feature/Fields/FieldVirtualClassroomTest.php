<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Training sessions (LMS > Sessions & Calendar, the table `lms_virtual_classroom`) carry the organisation's own questions. The host routes are the real ones
 * (`POST api/lms/sessions`, `PUT api/lms/sessions/{id}`, the controller's own `admin`/`hr` profile gate). The table is built by its real migrations; only the `course_id` column, whose
 * migration asks MariaDB's information_schema, is added by hand with the migration's own definition.
 */
final class FieldVirtualClassroomTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        // The real migration points foreign keys at four legacy tables; SQLite refuses an insert while their tables are missing, so they exist, empty.
        foreach (['standard', 'subject', 'chapter_master', 'topic_master'] as $legacy) {
            Schema::create($legacy, fn ($table) => $table->id());
        }

        foreach ([
            '2025_06_03_091245_create_lms_virtual_classroom_table',
            '2026_07_28_150000_add_session_fields_to_lms_virtual_classroom_table',
            '2026_07_28_150001_create_lms_session_registrations_table',
            '2026_07_29_110001_add_trainer_id_to_lms_virtual_classroom',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        Schema::table('lms_virtual_classroom', fn ($table) => $table->unsignedBigInteger('course_id')->nullable());
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_registry_names_the_real_session_create_and_update_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('lms_virtual_classroom');

        $this->assertNotNull($entity);
        $this->assertSame('lms_virtual_classroom', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('lms', $entity->module);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/lms/sessions', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/lms/sessions/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_session(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'lms_virtual_classroom', 'label' => 'Session note', 'type' => 'text', 'required' => true]);

        $response = $this->send('POST', '/api/lms/sessions', $this->body(), $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('lms_virtual_classroom')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_session(): void
    {
        $hr = $this->person('hr_executive', [], self::A);
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'lms_virtual_classroom', 'label' => 'Session note', 'type' => 'text', 'required' => true]);

        $id = (int) $this->send('POST', '/api/lms/sessions', $this->body([
            'custom_fields' => [(string) $field => 'Bring a laptop'],
        ]), $hr['h'])->assertCreated()->json('data.id');

        $this->assertSame(self::A, (int) DB::table('lms_virtual_classroom')->where('id', $id)->value('sub_institute_id'));
        $this->assertSame('Bring a laptop', $this->answer($id, $field));

        $this->send('PUT', "/api/lms/sessions/{$id}", $this->body([
            'room_name' => 'Effective Communication (repeat)',
            'custom_fields' => [(string) $field => 'Laptop and charger'],
        ]), $hr['h'])->assertOk();

        $this->assertSame('Effective Communication (repeat)', DB::table('lms_virtual_classroom')->where('id', $id)->value('room_name'));
        $this->assertSame('Laptop and charger', $this->answer($id, $field));
    }

    public function test_a_person_of_another_organisation_can_neither_write_nor_read_the_answer(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $field = $this->makeField($adminA, ['entity' => 'lms_virtual_classroom', 'label' => 'Session note', 'type' => 'text']);

        $id = (int) $this->send('POST', '/api/lms/sessions', $this->body(['custom_fields' => [(string) $field => 'Room 4']]), $adminA['h'])->assertCreated()->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $this->send('PUT', "/api/lms/sessions/{$id}", $this->body([
            'room_name' => 'Tampered', 'custom_fields' => [(string) $field => 'CROSS-ORG'],
        ]), $adminB['h'])->assertNotFound();

        $this->assertSame('Effective Communication', DB::table('lms_virtual_classroom')->where('id', $id)->value('room_name'));
        $this->assertSame('Room 4', $this->answer($id, $field));

        $this->fapi('POST', "/values/lms_virtual_classroom/{$id}", $adminB, ['values' => [(string) $field => 'CROSS-ORG']])->assertNotFound();
        $this->assertSame('Room 4', $this->answer($id, $field));

        $this->fapi('GET', "/values/lms_virtual_classroom/{$id}", $adminB)->assertNotFound();
        $seen = $this->fapi('GET', "/values/lms_virtual_classroom?ids={$id}", $adminB)->assertOk()->json('data');
        $this->assertStringNotContainsString('Room 4', json_encode($seen));
    }

    public function test_a_person_outside_the_session_managers_is_refused_as_the_host_refuses_and_nothing_is_written(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'lms_virtual_classroom', 'label' => 'Session note', 'type' => 'text']);
        $employee = $this->person('employee', [], self::A);

        // The host's own answer: the controller's `admin`/`hr` profile gate says 403 "Your profile is not permitted to manage sessions."
        $response = $this->send('POST', '/api/lms/sessions', $this->body(['custom_fields' => [(string) $field => 'Sneaky']]), $employee['h']);

        $response->assertForbidden();
        $this->assertSame('Your profile is not permitted to manage sessions.', $response->json('message'));
        $this->assertSame(0, DB::table('lms_virtual_classroom')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());

        $id = (int) $this->send('POST', '/api/lms/sessions', $this->body(['custom_fields' => [(string) $field => 'Room 4']]), $admin['h'])->assertCreated()->json('data.id');

        $this->send('PUT', "/api/lms/sessions/{$id}", $this->body([
            'room_name' => 'Tampered', 'custom_fields' => [(string) $field => 'EMPLOYEE'],
        ]), $employee['h'])->assertForbidden();

        $this->assertSame('Effective Communication', DB::table('lms_virtual_classroom')->where('id', $id)->value('room_name'));
        $this->assertSame('Room 4', $this->answer($id, $field));
    }

    /**
     * The session controller remembers who is calling on its own instance, and the router keeps one instance per route for the life of the test application (a production request is a
     * fresh process), so a test that calls as two people flushes the cached controllers before each call.
     *
     * @param array<string, mixed> $body @param array<string, string> $headers
     */
    private function send(string $method, string $uri, array $body, array $headers): \Illuminate\Testing\TestResponse
    {
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->json($method, $uri, $body, $headers);
    }

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private function body(array $over = []): array
    {
        return $over + [
            'room_name' => 'Effective Communication', 'session_type' => 'virtual', 'event_date' => '2027-02-10',
            'from_time' => '10:00', 'to_time' => '11:00', 'seats_total' => 20,
        ];
    }

    private function answer(int $record, int $field): ?string
    {
        return DB::table('g2g_custom_field_values')->where(['record_table' => 'lms_virtual_classroom', 'record_id' => $record, 'field_id' => $field])->value('value');
    }
}
