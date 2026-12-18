<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FieldCompetencyCareerPathTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
        DB::table('tblmenumaster_g2g')->insert([
            'id' => 157,
            'menu_name' => 'Development & Career Paths',
            'access_link' => '/module/talent-management/development-and-career-paths',
        ]);
        Schema::create('s_competency_career_paths', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('department')->nullable();
            $table->string('job_family')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_career_path_steps', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('career_path_id');
            $table->unsignedBigInteger('jobrole_id')->nullable();
            $table->string('jobrole');
            $table->string('job_level')->nullable();
            $table->unsignedInteger('step_order')->default(0);
            $table->string('step_type')->default('future');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('jobrole');
            $table->string('job_level')->nullable();
            $table->dateTime('deleted_at')->nullable();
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

    public function test_the_career_path_registry_names_its_tenant_and_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('s_competency_career_paths');

        $this->assertSame('s_competency_career_paths', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/competency/career-paths', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/competency/career-paths/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_path(): void
    {
        $admin = $this->person('hr_manager', [], self::A);
        DB::table('tblgroupwise_rights_g2g')->insert([
            'sub_institute_id' => self::A,
            'menu_id' => 157,
            'profile_id' => $admin['profile'],
            'can_view' => 1,
            'can_add' => 1,
            'can_edit' => 1,
            'can_delete' => 1,
        ]);
        $field = DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 's_competency_career_paths',
            'field_name' => 'path_owner_note',
            'field_label' => 'Path owner note',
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

        $response = $this->postJson('/api/competency/career-paths', [
            'name' => 'Engineering path',
            'steps' => [
                ['jobrole' => 'Engineer I', 'step_type' => 'current'],
                ['jobrole' => 'Engineer II', 'step_type' => 'next'],
            ],
        ], $admin['h']);
        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);

        $this->assertSame(0, DB::table('s_competency_career_paths')->count());
    }

    public function test_the_real_create_route_saves_a_valid_answer_with_the_new_path(): void
    {
        $admin = $this->person('hr_manager', [], self::A);
        DB::table('tblgroupwise_rights_g2g')->insert([
            'sub_institute_id' => self::A,
            'menu_id' => 157,
            'profile_id' => $admin['profile'],
            'can_view' => 1,
            'can_add' => 1,
            'can_edit' => 1,
            'can_delete' => 1,
        ]);
        DB::table('s_user_jobrole')->insert([
            ['sub_institute_id' => self::A, 'jobrole' => 'Engineer I', 'job_level' => 'L1'],
            ['sub_institute_id' => self::A, 'jobrole' => 'Engineer II', 'job_level' => 'L2'],
        ]);
        $field = DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 's_competency_career_paths',
            'field_name' => 'path_owner_note',
            'field_label' => 'Path owner note',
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

        $response = $this->postJson('/api/competency/career-paths', [
            'name' => 'Engineering path',
            'steps' => [
                ['jobrole' => 'Engineer I', 'step_type' => 'current'],
                ['jobrole' => 'Engineer II', 'step_type' => 'next'],
            ],
            'custom_fields' => [(string) $field => 'Owner note'],
        ], $admin['h'])->assertCreated();
        $pathId = (int) $response->json('data.id');

        $this->assertSame(1, DB::table('s_competency_career_paths')->where('id', $pathId)->count());
        $this->assertSame('Owner note', DB::table('g2g_custom_field_values')->where([
            'record_table' => 's_competency_career_paths',
            'record_id' => $pathId,
            'field_id' => $field,
        ])->value('value'));
        $this->assertSame(2, DB::table('s_competency_career_path_steps')->where('career_path_id', $pathId)->count());
    }
}
