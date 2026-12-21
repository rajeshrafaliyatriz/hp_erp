<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Holiday calendar (Leave management > Leave configuration) carries the organisation's own questions. The host routes are the real ones
 * (`POST api/leave/holidays`, `PUT api/leave/holidays/{id}`); the table is built by its real migrations; nothing is faked but the database.
 */
final class FieldHolidayTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        foreach ([
            '2025_09_11_053242_hrms_holidays',
            '2026_07_25_100500_add_description_to_hrms_holidays_table',
            '2026_07_25_100200_create_hrms_leave_role_permissions_table',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_registry_names_the_real_holiday_create_and_update_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('hrms_holidays');

        $this->assertNotNull($entity);
        $this->assertSame('hrms_holidays', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('hrms', $entity->module);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/leave/holidays', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/leave/holidays/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_holiday(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'hrms_holidays', 'label' => 'Holiday note', 'type' => 'text', 'required' => true]);

        $response = $this->postJson('/api/leave/holidays', ['holiday_name' => 'Diwali', 'from_date' => '2026-11-08'], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('hrms_holidays')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_holiday(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'hrms_holidays', 'label' => 'Holiday note', 'type' => 'text', 'required' => true]);

        $id = (int) $this->postJson('/api/leave/holidays', [
            'holiday_name' => 'Diwali', 'from_date' => '2026-11-08',
            'custom_fields' => [(string) $field => 'Office closed for the festival'],
        ], $admin['h'])->assertCreated()->json('data.id');

        $this->assertSame(self::A, (int) DB::table('hrms_holidays')->where('id', $id)->value('sub_institute_id'));
        $this->assertSame('Office closed for the festival', $this->answer($id, $field));

        $this->putJson("/api/leave/holidays/{$id}", [
            'holiday_name' => 'Diwali (extended)', 'from_date' => '2026-11-08',
            'custom_fields' => [(string) $field => 'Closed for two days'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Diwali (extended)', DB::table('hrms_holidays')->where('id', $id)->value('holiday_name'));
        $this->assertSame('Closed for two days', $this->answer($id, $field));
    }

    public function test_a_person_of_another_organisation_can_neither_write_nor_read_the_answer(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $field = $this->makeField($adminA, ['entity' => 'hrms_holidays', 'label' => 'Holiday note', 'type' => 'text']);

        $id = (int) $this->postJson('/api/leave/holidays', [
            'holiday_name' => 'Republic Day', 'from_date' => '2027-01-26',
            'custom_fields' => [(string) $field => 'Parade'],
        ], $adminA['h'])->assertCreated()->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $this->putJson("/api/leave/holidays/{$id}", [
            'holiday_name' => 'Tampered', 'from_date' => '2027-01-26',
            'custom_fields' => [(string) $field => 'CROSS-ORG'],
        ], $adminB['h'])->assertNotFound();

        $this->assertSame('Republic Day', DB::table('hrms_holidays')->where('id', $id)->value('holiday_name'));
        $this->assertSame('Parade', $this->answer($id, $field));

        $this->fapi('POST', "/values/hrms_holidays/{$id}", $adminB, ['values' => [(string) $field => 'CROSS-ORG']])->assertNotFound();
        $this->assertSame('Parade', $this->answer($id, $field));

        $this->fapi('GET', "/values/hrms_holidays/{$id}", $adminB)->assertNotFound();
        $seen = $this->fapi('GET', "/values/hrms_holidays?ids={$id}", $adminB)->assertOk()->json('data');
        $this->assertStringNotContainsString('Parade', json_encode($seen));
    }

    public function test_a_person_without_the_leave_configuration_right_is_refused_as_the_host_refuses_and_nothing_is_written(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'hrms_holidays', 'label' => 'Holiday note', 'type' => 'text']);
        $employee = $this->person('employee', [], self::A);

        // The leave matrix has no row for this role: the host's own answer is 403 "You do not have permission to change the holiday calendar."
        $response = $this->postJson('/api/leave/holidays', [
            'holiday_name' => 'Holi', 'from_date' => '2027-03-14',
            'custom_fields' => [(string) $field => 'Colours'],
        ], $employee['h']);

        $response->assertForbidden();
        $this->assertSame('You do not have permission to change the holiday calendar.', $response->json('message'));
        $this->assertSame(0, DB::table('hrms_holidays')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());

        // An existing holiday cannot be changed by that person either, and its answer stays.
        $id = (int) $this->postJson('/api/leave/holidays', [
            'holiday_name' => 'Holi', 'from_date' => '2027-03-14',
            'custom_fields' => [(string) $field => 'Colours'],
        ], $admin['h'])->assertCreated()->json('data.id');

        $this->putJson("/api/leave/holidays/{$id}", [
            'holiday_name' => 'Tampered', 'from_date' => '2027-03-14',
            'custom_fields' => [(string) $field => 'EMPLOYEE'],
        ], $employee['h'])->assertForbidden();

        $this->assertSame('Holi', DB::table('hrms_holidays')->where('id', $id)->value('holiday_name'));
        $this->assertSame('Colours', $this->answer($id, $field));
    }

    private function answer(int $record, int $field): ?string
    {
        return DB::table('g2g_custom_field_values')->where(['record_table' => 'hrms_holidays', 'record_id' => $record, 'field_id' => $field])->value('value');
    }
}
