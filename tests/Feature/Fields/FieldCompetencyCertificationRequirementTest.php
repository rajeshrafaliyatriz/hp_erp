<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FieldCompetencyCertificationRequirementTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
        DB::table('tblmenumaster_g2g')->insert([
            'id' => 158,
            'menu_name' => 'Certifications',
            'access_link' => '/module/talent-management/certifications',
        ]);
        Schema::create('s_competency_certification_requirements', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('name');
            $table->string('certification_type')->nullable();
            $table->string('issuing_body')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('jobrole')->nullable();
            $table->unsignedBigInteger('jobrole_id')->nullable();
            $table->unsignedBigInteger('competency_id')->nullable();
            $table->boolean('is_mandatory')->default(true);
            $table->unsignedInteger('validity_months')->nullable();
            $table->unsignedInteger('renewal_reminder_days')->nullable();
            $table->unsignedInteger('grace_period_days')->nullable();
            $table->string('status')->default('active');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_activity_log', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('action');
            $table->text('description')->nullable();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_name')->nullable();
            $table->text('changes')->nullable();
            $table->timestamps();
        });
    }

    public function test_the_certification_requirement_registry_names_its_tenant_and_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('s_competency_certification_requirements');

        $this->assertSame('s_competency_certification_requirements', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/competency/certification-requirements', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/competency/certification-requirements/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_requirement(): void
    {
        $admin = $this->person('hr_manager', [], self::A);
        $this->grantCertificationRights($admin['profile']);
        $field = $this->requiredField();

        $response = $this->postJson('/api/competency/certification-requirements', [
            'name' => 'ISO 27001 Lead Auditor',
        ], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('s_competency_certification_requirements')->count());
    }

    public function test_the_real_create_route_saves_a_valid_answer_with_the_requirement(): void
    {
        $admin = $this->person('hr_manager', [], self::A);
        $this->grantCertificationRights($admin['profile']);
        $field = $this->requiredField();

        $response = $this->postJson('/api/competency/certification-requirements', [
            'name' => 'ISO 27001 Lead Auditor',
            'certification_type' => 'Industry Certification',
            'custom_fields' => [(string) $field => 'Annual audit owner'],
        ], $admin['h'])->assertCreated();
        $requirementId = (int) $response->json('data.id');

        $this->assertSame(1, DB::table('s_competency_certification_requirements')->where('id', $requirementId)->count());
        $this->assertSame('Annual audit owner', DB::table('g2g_custom_field_values')->where([
            'record_table' => 's_competency_certification_requirements',
            'record_id' => $requirementId,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_a_requirement_from_another_organisation_cannot_be_updated(): void
    {
        $admin = $this->person('hr_manager', [], self::A);
        $this->grantCertificationRights($admin['profile']);
        $id = DB::table('s_competency_certification_requirements')->insertGetId([
            'sub_institute_id' => self::B,
            'name' => 'Organisation B requirement',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson("/api/competency/certification-requirements/{$id}", [
            'name' => 'Tampered requirement',
        ], $admin['h'])->assertNotFound();

        $this->assertSame('Organisation B requirement', DB::table('s_competency_certification_requirements')->where('id', $id)->value('name'));
    }

    private function grantCertificationRights(int $profile): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert([
            'sub_institute_id' => self::A,
            'menu_id' => 158,
            'profile_id' => $profile,
            'can_view' => 1,
            'can_add' => 1,
            'can_edit' => 1,
            'can_delete' => 1,
        ]);
    }

    private function requiredField(): int
    {
        return DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 's_competency_certification_requirements',
            'field_name' => 'requirement_owner_note',
            'field_label' => 'Requirement owner note',
            'field_type' => 'text',
            'status' => 1,
            'is_deleted' => 'N',
            'common_to_all' => 0,
            'required' => 1,
            'sort_order' => 1,
            'sub_institute_id' => self::A,
            'scope' => 'org',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
