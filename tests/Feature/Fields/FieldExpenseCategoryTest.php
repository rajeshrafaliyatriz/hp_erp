<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Expense categories (HRIT > Expense management) carry the organisation's own questions. The host routes are the real ones (`POST api/expenses/categories`,
 * `PUT api/expenses/categories/{id}`, behind `profile:admin,hr`). The real migration cannot run here (it asks MariaDB's information_schema whether the table exists), so the table
 * is built with the migration's own columns.
 */
final class FieldExpenseCategoryTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        // The columns of database/migrations/2026_11_19_100000_create_hrms_expense_tables.php for hrms_expense_categories (and the lines table the host counts before a delete).
        Schema::create('hrms_expense_categories', function ($table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('name', 100);
            $table->string('code', 20)->nullable();
            $table->text('description')->nullable();
            $table->decimal('max_amount', 12, 2)->nullable();
            $table->boolean('requires_receipt')->default(false);
            $table->tinyInteger('status')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_registry_names_the_real_expense_category_create_and_update_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('hrms_expense_categories');

        $this->assertNotNull($entity);
        $this->assertSame('hrms_expense_categories', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('hrms', $entity->module);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/expenses/categories', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/expenses/categories/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_category(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'hrms_expense_categories', 'label' => 'Category note', 'type' => 'text', 'required' => true]);

        $response = $this->postJson('/api/expenses/categories', ['name' => 'Travel'], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('hrms_expense_categories')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_category(): void
    {
        $hr = $this->person('hr_manager', [], self::A);
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'hrms_expense_categories', 'label' => 'Category note', 'type' => 'text', 'required' => true]);

        $id = (int) $this->postJson('/api/expenses/categories', [
            'name' => 'Travel', 'max_amount' => 5000,
            'custom_fields' => [(string) $field => 'Economy only'],
        ], $hr['h'])->assertCreated()->json('data.id');

        $this->assertSame(self::A, (int) DB::table('hrms_expense_categories')->where('id', $id)->value('sub_institute_id'));
        $this->assertSame('Economy only', $this->answer($id, $field));

        $this->putJson("/api/expenses/categories/{$id}", [
            'name' => 'Travel and stay',
            'custom_fields' => [(string) $field => 'Economy or business'],
        ], $hr['h'])->assertOk();

        $this->assertSame('Travel and stay', DB::table('hrms_expense_categories')->where('id', $id)->value('name'));
        $this->assertSame('Economy or business', $this->answer($id, $field));
    }

    public function test_a_person_of_another_organisation_can_neither_write_nor_read_the_answer(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $field = $this->makeField($adminA, ['entity' => 'hrms_expense_categories', 'label' => 'Category note', 'type' => 'text']);

        $id = (int) $this->postJson('/api/expenses/categories', [
            'name' => 'Meals', 'custom_fields' => [(string) $field => 'Per diem'],
        ], $adminA['h'])->assertCreated()->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $this->putJson("/api/expenses/categories/{$id}", [
            'name' => 'Tampered', 'custom_fields' => [(string) $field => 'CROSS-ORG'],
        ], $adminB['h'])->assertNotFound();

        $this->assertSame('Meals', DB::table('hrms_expense_categories')->where('id', $id)->value('name'));
        $this->assertSame('Per diem', $this->answer($id, $field));

        $this->fapi('POST', "/values/hrms_expense_categories/{$id}", $adminB, ['values' => [(string) $field => 'CROSS-ORG']])->assertNotFound();
        $this->assertSame('Per diem', $this->answer($id, $field));

        $this->fapi('GET', "/values/hrms_expense_categories/{$id}", $adminB)->assertNotFound();
        $seen = $this->fapi('GET', "/values/hrms_expense_categories?ids={$id}", $adminB)->assertOk()->json('data');
        $this->assertStringNotContainsString('Per diem', json_encode($seen));
    }

    public function test_a_person_outside_the_hr_and_admin_gate_is_refused_as_the_host_refuses_and_nothing_is_written(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'hrms_expense_categories', 'label' => 'Category note', 'type' => 'text']);
        $employee = $this->person('employee', [], self::A);

        // The host's own answer: the `profile:admin,hr` gate says 403 "You do not have permission to perform this action."
        $response = $this->postJson('/api/expenses/categories', [
            'name' => 'Lodging', 'custom_fields' => [(string) $field => 'Hotel'],
        ], $employee['h']);

        $response->assertForbidden();
        $this->assertSame('You do not have permission to perform this action.', $response->json('message'));
        $this->assertSame(0, DB::table('hrms_expense_categories')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());

        $id = (int) $this->postJson('/api/expenses/categories', [
            'name' => 'Lodging', 'custom_fields' => [(string) $field => 'Hotel'],
        ], $admin['h'])->assertCreated()->json('data.id');

        $this->putJson("/api/expenses/categories/{$id}", [
            'name' => 'Tampered', 'custom_fields' => [(string) $field => 'EMPLOYEE'],
        ], $employee['h'])->assertForbidden();

        $this->assertSame('Lodging', DB::table('hrms_expense_categories')->where('id', $id)->value('name'));
        $this->assertSame('Hotel', $this->answer($id, $field));
    }

    private function answer(int $record, int $field): ?string
    {
        return DB::table('g2g_custom_field_values')->where(['record_table' => 'hrms_expense_categories', 'record_id' => $record, 'field_id' => $field])->value('value');
    }
}
