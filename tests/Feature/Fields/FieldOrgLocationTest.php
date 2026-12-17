<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldPresenter;
use App\Support\OrgLocations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldOrgLocationTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::create('org_locations', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('pincode')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->unsignedBigInteger('head_user_id')->nullable();
            $table->unsignedInteger('status')->default(1);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });

        if (! Schema::hasColumn('tbluser', 'location_id')) {
            Schema::table('tbluser', fn ($table) => $table->unsignedBigInteger('location_id')->nullable());
        }
        if (! Schema::hasTable('hrms_departments')) {
            Schema::create('hrms_departments', function ($table): void {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('location_id')->nullable();
                $table->timestamp('deleted_at')->nullable();
            });
        } elseif (! Schema::hasColumn('hrms_departments', 'location_id')) {
            Schema::table('hrms_departments', fn ($table) => $table->unsignedBigInteger('location_id')->nullable());
        }
        if (! Schema::hasTable('s_mobility_transfers')) {
            Schema::create('s_mobility_transfers', function ($table): void {
                $table->id();
                $table->unsignedBigInteger('to_location_id')->nullable();
            });
        } elseif (! Schema::hasColumn('s_mobility_transfers', 'to_location_id')) {
            Schema::table('s_mobility_transfers', fn ($table) => $table->unsignedBigInteger('to_location_id')->nullable());
        }

        OrgLocations::forget();
    }

    public function test_the_registry_names_the_center_tenant_and_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('org_locations');

        $this->assertNotNull($entity);
        $this->assertSame('org_locations', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/org-locations', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/org-locations/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_center(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->centerField($admin, ['required' => 1]);

        $response = $this->postJson('/api/org-locations', ['name' => 'Adajan'], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('org_locations')->count());
    }

    public function test_the_real_create_route_saves_a_valid_answer_with_the_center(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->centerField($admin, ['required' => 1]);

        $response = $this->postJson('/api/org-locations', [
            'name' => 'Adajan',
            'city' => 'Surat',
            'custom_fields' => [(string) $field => 'Primary office'],
        ], $admin['h'])->assertCreated();
        $centerId = (int) $response->json('data.id');

        $this->assertSame(1, DB::table('org_locations')->where('id', $centerId)->where('sub_institute_id', self::A)->count());
        $this->assertSame('Primary office', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'org_locations',
            'record_id' => $centerId,
            'field_id' => $field,
        ])->value('value'));

        $this->putJson("/api/org-locations/{$centerId}", [
            'name' => 'Adajan Main',
            'custom_fields' => [(string) $field => 'Main office'],
        ], $admin['h'])->assertOk();
        $this->assertSame('Main office', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'org_locations',
            'record_id' => $centerId,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_a_center_from_another_organisation_cannot_be_updated(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = DB::table('org_locations')->insertGetId([
            'sub_institute_id' => self::B,
            'name' => 'Org B Center',
            'status' => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson("/api/org-locations/{$id}", ['name' => 'Tampered center'], $admin['h'])->assertNotFound();
        $this->assertSame('Org B Center', DB::table('org_locations')->where('id', $id)->value('name'));
    }

    public function test_role_limited_and_sensitive_center_fields_keep_their_rules(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $roleLimited = $this->fapi('POST', '/fields', $admin, [
            'entity' => 'org_locations',
            'label' => 'HR-only center note',
            'type' => 'text',
            'view_roles' => ['hr_manager'],
        ])->assertCreated()->json('data.id');
        $sensitive = $this->fapi('POST', '/fields', $admin, [
            'entity' => 'org_locations',
            'label' => 'Confidential center note',
            'type' => 'text',
            'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $created = $this->postJson('/api/org-locations', [
            'name' => 'Pal',
            'custom_fields' => [(string) $sensitive => 'SECRET-CENTER-4471'],
        ], $admin['h'])->assertCreated();
        $id = (int) $created->json('data.id');

        $hr = $this->person('hr_manager', [], self::A);
        $executive = $this->person('hr_executive', [], self::A);
        $hrFields = $this->fapi('GET', "/resolve/org_locations/edit?record={$id}", $hr)->assertOk()->json('data.fields');
        $executiveFields = $this->fapi('GET', "/resolve/org_locations/edit?record={$id}", $executive)->assertOk()->json('data.fields');

        $this->assertContains($roleLimited, array_column($hrFields, 'id'));
        $this->assertNotContains($roleLimited, array_column($executiveFields, 'id'));

        $list = $this->fapi('GET', "/values/org_locations?ids={$id}", $hr)->assertOk()->json('data');
        $this->assertSame(FieldPresenter::MASK, $list['values'][(string) $id][(string) $sensitive]);
        $this->assertStringNotContainsString('SECRET-CENTER-4471', json_encode($list));
    }

    /** @param array{id: int, h: array<string, string>} $admin */
    private function centerField(array $admin, array $over = []): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId($over + [
            'table_name' => 'org_locations',
            'field_name' => 'center_note_' . uniqid(),
            'field_label' => 'Center note',
            'field_type' => 'text',
            'status' => 1,
            'is_deleted' => 'N',
            'common_to_all' => 0,
            'required' => 0,
            'sort_order' => 1,
            'sub_institute_id' => self::A,
            'scope' => 'org',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
