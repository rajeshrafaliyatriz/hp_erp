<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldOrgDetailsTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::create('org_details', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('legal_name');
            $table->string('organization_type')->nullable();
            $table->string('udyam_registration_no')->nullable();
            $table->string('cin')->nullable();
            $table->string('gstin')->nullable();
            $table->string('pan')->nullable();
            $table->text('registered_address')->nullable();
            $table->string('industry')->nullable();
            $table->string('employee_count')->nullable();
            $table->string('work_week')->nullable();
            $table->string('mobile_no')->nullable();
            $table->string('country_code')->nullable();
            $table->string('email')->nullable();
            $table->string('website')->nullable();
            $table->string('logo')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function test_the_registry_names_the_organisation_profile_and_its_upsert_route(): void
    {
        $entity = app(EntityRegistry::class)->find('org_details');

        $this->assertNotNull($entity);
        $this->assertSame('org_details', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/organization/profile', 'surface' => 'create', 'id_from' => 'data.id', 'record_lookup' => 'organisation'],
        ], $entity->guard);
    }

    public function test_missing_required_answer_is_refused_before_the_profile_row_is_created(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->rawField(self::A, [
            'table_name' => 'org_details',
            'field_name' => 'registered_statutory_note_' . uniqid(),
            'field_label' => 'Statutory note',
            'required' => 1,
        ]);

        $response = $this->postJson('/api/organization/profile', ['legal_name' => 'Org A'], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('org_details')->count());
    }

    public function test_the_profile_upsert_saves_a_valid_answer_and_returns_its_record_id(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->rawField(self::A, [
            'table_name' => 'org_details',
            'field_name' => 'organisation_note_' . uniqid(),
            'field_label' => 'Organisation note',
            'required' => 1,
        ]);

        $response = $this->postJson('/api/organization/profile', [
            'legal_name' => 'Org A',
            'custom_fields' => [(string) $field => 'Main statutory record'],
        ], $admin['h'])->assertOk();

        $id = (int) $response->json('data.id');
        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, DB::table('org_details')->where('id', $id)->where('sub_institute_id', self::A)->count());
        $this->assertSame('Main statutory record', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'org_details',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));

        $this->postJson('/api/organization/profile', [
            'legal_name' => 'Org A updated',
            'custom_fields' => [(string) $field => 'Updated statutory record'],
        ], $admin['h'])->assertOk();

        $this->assertSame(1, DB::table('org_details')->where('sub_institute_id', self::A)->count());
        $this->assertSame('Updated statutory record', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'org_details',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_another_organisation_cannot_read_the_profile_answers_or_update_its_row(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $field = $this->rawField(self::A, [
            'table_name' => 'org_details',
            'field_name' => 'private_organisation_note_' . uniqid(),
            'field_label' => 'Private organisation note',
        ]);
        $id = (int) $this->postJson('/api/organization/profile', [
            'legal_name' => 'Org A',
            'custom_fields' => [(string) $field => 'A only'],
        ], $adminA['h'])->assertOk()->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $this->fapi('GET', "/resolve/org_details/edit?record={$id}", $adminB)->assertNotFound();
        $this->fapi('GET', "/values/org_details?ids={$id}", $adminB)->assertOk()->assertJsonPath('data.values', []);

        $this->postJson('/api/organization/profile', [
            'legal_name' => 'Org B',
            'custom_fields' => [(string) $field => 'B attempt'],
        ], $adminB['h'])->assertOk();

        $this->assertSame('Org A', DB::table('org_details')->where('id', $id)->value('legal_name'));
        $this->assertSame('A only', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'org_details',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_role_limited_and_sensitive_profile_fields_keep_their_rules(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $roleLimited = $this->fapi('POST', '/fields', $admin, [
            'entity' => 'org_details',
            'label' => 'HR-only organisation note',
            'type' => 'text',
            'view_roles' => ['hr_manager'],
        ])->assertCreated()->json('data.id');
        $sensitive = $this->fapi('POST', '/fields', $admin, [
            'entity' => 'org_details',
            'label' => 'Confidential organisation note',
            'type' => 'text',
            'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $id = (int) $this->postJson('/api/organization/profile', [
            'legal_name' => 'Org A',
            'custom_fields' => [(string) $sensitive => 'ORG-SECRET-4471'],
        ], $admin['h'])->assertOk()->json('data.id');

        $hr = $this->person('hr_manager', [], self::A);
        $executive = $this->person('hr_executive', [], self::A);
        $hrFields = $this->fapi('GET', "/resolve/org_details/edit?record={$id}", $hr)->assertOk()->json('data.fields');
        $executiveFields = $this->fapi('GET', "/resolve/org_details/edit?record={$id}", $executive)->assertOk()->json('data.fields');

        $this->assertContains($roleLimited, array_column($hrFields, 'id'));
        $this->assertNotContains($roleLimited, array_column($executiveFields, 'id'));

        $list = $this->fapi('GET', "/values/org_details?ids={$id}", $hr)->assertOk()->json('data');
        $this->assertSame(FieldPresenter::MASK, $list['values'][(string) $id][(string) $sensitive]);
        $this->assertStringNotContainsString('ORG-SECRET-4471', json_encode($list));
    }
}
