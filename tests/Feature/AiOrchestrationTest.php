<?php

namespace Tests\Feature;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Models\auth\tbluserModel;
use App\Services\Ai\AiRequestScope;
use App\Support\RoleKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class AiOrchestrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('agentic_agents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('origin')->default('tenant');
            $table->string('slug')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('module')->nullable();
            $table->string('sub_module')->nullable();
            $table->string('role')->nullable();
            $table->string('model')->nullable();
            $table->text('function_text')->nullable();
            $table->string('execution_mode')->default('none');
            $table->string('endpoint_url')->nullable();
            $table->string('endpoint_method')->nullable();
            $table->integer('endpoint_timeout')->nullable();
            $table->json('tools')->nullable();
            $table->string('status')->default('deployed');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('agentic_agent_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('agent_id');
            $table->string('status');
            $table->string('trigger')->default('manual');
            $table->longText('input')->nullable();
            $table->longText('output')->nullable();
            $table->text('error_message')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('agentic_workflows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('mode')->default('sequential');
            $table->string('status')->default('active');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('agentic_workflow_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('workflow_id');
            $table->string('status');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('agentic_workflow_step_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('workflow_run_id');
            $table->unsignedBigInteger('workflow_step_id')->nullable();
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('run_id')->nullable();
            $table->integer('sequence');
            $table->string('status');
            $table->longText('output')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('agentic_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('workflow_run_id')->nullable();
            $table->unsignedBigInteger('from_agent_id')->nullable();
            $table->unsignedBigInteger('to_agent_id')->nullable();
            $table->text('message');
            $table->timestamps();
        });

        Schema::create('ai_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('request_id')->nullable();
            $table->string('event_type');
            $table->string('actor_type');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_label')->nullable();
            $table->string('subject_entity_key')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('related_type')->nullable();
            $table->unsignedBigInteger('related_id')->nullable();
            $table->string('outcome')->nullable();
            $table->text('message')->nullable();
            $table->longText('payload')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('tbluserprofilemaster', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role_key')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('tbluser', function (Blueprint $table) {
            $table->id();
            $table->string('user_name')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('user_profile_id')->nullable();
            $table->integer('status')->default(1);
        });
        Schema::create('tblmenumaster_g2g', function (Blueprint $table) {
            $table->id();
            $table->string('menu_name');
            $table->unsignedBigInteger('parent_id')->default(0);
            $table->integer('level')->default(1);
            $table->string('access_link')->nullable();
            $table->integer('status')->default(1);
        });
        Schema::create('tblgroupwise_rights_g2g', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('menu_id');
            $table->unsignedBigInteger('profile_id');
            $table->tinyInteger('can_view')->default(0);
            $table->tinyInteger('can_add')->default(0);
            $table->tinyInteger('can_edit')->default(0);
            $table->tinyInteger('can_delete')->default(0);
            $table->string('right_view')->nullable();
            $table->string('right_add')->nullable();
            $table->string('right_edit')->nullable();
            $table->string('right_delete')->nullable();
        });
        Schema::create('tenant_setting', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('setting_key');
            $table->text('setting_value')->nullable();
        });

        DB::table('tblmenumaster_g2g')->insert([
            'id' => 901,
            'menu_name' => 'Agentic Library',
            'access_link' => '/module/agentic-ai/agentic-library',
            'status' => 1,
        ]);

        DB::table('agentic_agents')->insert([
            [
                'id' => 14,
                'sub_institute_id' => null,
                'origin' => 'platform',
                'slug' => 'task-management',
                'name' => 'Task Management Agent',
                'description' => 'Task allocation and prioritization',
                'module' => 'Organization Management',
                'sub_module' => 'Task Assignment',
                'role' => 'catalogue',
                'tools' => json_encode(['knowledge_base', 'sql_query']),
                'status' => 'deployed',
            ],
            [
                'id' => 15,
                'sub_institute_id' => null,
                'origin' => 'platform',
                'slug' => 'skill-generator',
                'name' => 'Skill Generator Agent',
                'description' => 'Standardized skill definitions',
                'module' => 'Competency Management',
                'sub_module' => 'Competency Library',
                'role' => 'catalogue',
                'tools' => json_encode(['knowledge_base']),
                'status' => 'deployed',
            ],
        ]);
    }

    private function scope(int $inst = 3): AiRequestScope
    {
        return new AiRequestScope(
            userId: 6,
            role: 'admin',
            selectedInstituteId: $inst,
            allowedInstituteIds: [$inst],
            userProfileId: 1,
            clientId: 1,
            isAdmin: true,
            isPlatformOwner: false,
        );
    }

    public function test_central_registry_and_dag_orchestration_in_hp_erp(): void
    {
        $registry = app(CentralAgentRegistry::class);
        $orchestrator = app(WorkflowOrchestrator::class);
        $scope = $this->scope(3);

        $keys = array_map(static fn ($d) => $d->key, $registry->all(3));
        $this->assertContains('gtm-prospecting', $keys);
        $this->assertContains('gateway:organisation', $keys);
        $this->assertContains('crm:prospecting', $keys);
        $this->assertContains('agentic:14', $keys);
        $this->assertContains('agentic:15', $keys);

        $run = $orchestrator->orchestrate(
            'Coordinate skill taxonomy and task allocation',
            $scope,
            [
                'tasks' => [
                    ['task_id' => 't1', 'agent_key' => 'agentic:15', 'execution_mode' => 'parallel', 'input' => ['job_role' => 'QA Lead']],
                    ['task_id' => 't2', 'agent_key' => 'agentic:14', 'execution_mode' => 'sequential', 'depends_on' => ['t1'], 'input_mapping' => ['upstream' => 'tasks.t1.summary']],
                    ['task_id' => 't3_skip', 'agent_key' => 'agentic:14', 'execution_mode' => 'conditional', 'depends_on' => ['t2'], 'condition' => [['field' => 'tasks.t2.status', 'operator' => 'eq', 'value' => 'never']]],
                ],
            ]
        );

        $this->assertSame('completed', $run['status']);
        $this->assertSame('completed', $run['tasks']['t1']['status']);
        $this->assertSame('completed', $run['tasks']['t2']['status']);
        $this->assertSame('skipped', $run['tasks']['t3_skip']['status']);
        $this->assertCount(1, $run['handoffs']);
        $this->assertSame(1, DB::table('agentic_messages')->where('sub_institute_id', 3)->count());
        $this->assertSame(2, DB::table('agentic_agent_runs')->where('sub_institute_id', 3)->count());
    }

    public function test_cycle_detection_blocks_invalid_dag(): void
    {
        $orchestrator = app(WorkflowOrchestrator::class);
        $this->expectException(InvalidArgumentException::class);
        $orchestrator->plan('cycle', $this->scope(3), [
            'tasks' => [
                ['task_id' => 'x', 'agent_key' => 'agentic:14', 'depends_on' => ['y']],
                ['task_id' => 'y', 'agent_key' => 'agentic:15', 'depends_on' => ['x']],
            ],
        ]);
    }

    private function issueTokenHeader(int $tenantId, bool $canView, bool $canEdit, string $roleKey = 'administrator'): array
    {
        $profileId = (int) DB::table('tbluserprofilemaster')->insertGetId([
            'name' => 'Role-' . uniqid(),
            'role_key' => $roleKey,
            'sub_institute_id' => $tenantId,
        ]);

        if ($canView || $canEdit) {
            DB::table('tblgroupwise_rights_g2g')->insert([
                'sub_institute_id' => $tenantId,
                'menu_id' => 901,
                'profile_id' => $profileId,
                'can_view' => $canView ? 1 : 0,
                'can_edit' => $canEdit ? 1 : 0,
            ]);
        }

        $userId = (int) DB::table('tbluser')->insertGetId([
            'user_name' => 'u' . uniqid(),
            'first_name' => 'Test',
            'last_name' => 'User',
            'sub_institute_id' => $tenantId,
            'user_profile_id' => $profileId,
            'status' => 1,
        ]);

        RoleKey::flushCache();

        return [
            'Authorization' => 'Bearer ' . tbluserModel::findOrFail($userId)->createToken('orch-test')->plainTextToken,
        ];
    }

    public function test_http_endpoints_rights_gating_tenant_isolation_and_blocked_dependency_in_hp_erp(): void
    {
        // Unauthenticated requests must be rejected with 401
        $this->getJson('/api/ai/orchestration/agents')->assertStatus(401);
        $this->postJson('/api/ai/orchestration/execute', ['request' => 'test'])->assertStatus(401);

        $noRights = $this->issueTokenHeader(3, false, false, 'employee');
        $viewOnly = $this->issueTokenHeader(3, true, false, 'employee');
        $editor = $this->issueTokenHeader(3, true, true, 'administrator');
        $otherTenant = $this->issueTokenHeader(9, true, true, 'administrator');

        // User without view right gets 403
        $this->withHeaders($noRights)->getJson('/api/ai/orchestration/agents')->assertStatus(403);

        // View-only user can list/plan, but cannot execute (needs edit right)
        $this->withHeaders($viewOnly)
            ->getJson('/api/ai/orchestration/agents')
            ->assertStatus(200)
            ->assertJsonPath('data.product', 'hp_erp');

        $this->withHeaders($viewOnly)
            ->postJson('/api/ai/orchestration/execute', [
                'tasks' => [['task_id' => 't1', 'agent_key' => 'agentic:14']],
            ])
            ->assertStatus(403);

        // Editor executes workflow via HTTP, reads history, and cross-tenant caller gets 404
        $execRes = $this->withHeaders($editor)
            ->postJson('/api/ai/orchestration/execute', [
                'request' => 'Execute real task management agent',
                'tasks' => [
                    ['task_id' => 't1', 'agent_key' => 'agentic:14', 'execution_mode' => 'parallel'],
                    ['task_id' => 't2', 'agent_key' => 'agentic:15', 'execution_mode' => 'sequential', 'depends_on' => ['t1']],
                ],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.run.status', 'completed');

        $runRef = (string) $execRes->json('data.run.run_reference');
        $this->assertNotEmpty($runRef);

        $this->withHeaders($editor)
            ->getJson('/api/ai/orchestration/runs/' . $runRef)
            ->assertStatus(200)
            ->assertJsonPath('data.run.run_reference', $runRef);

        $this->withHeaders($otherTenant)
            ->getJson('/api/ai/orchestration/runs/' . $runRef)
            ->assertStatus(404);

        // Upstream runtime failure (agentic_crm missing entity IDs) marks dependent blocked_by_dependency
        $failRes = $this->withHeaders($editor)
            ->postJson('/api/ai/orchestration/execute', [
                'request' => 'Upstream failure blocks downstream',
                'tasks' => [
                    ['task_id' => 't_crm_fail', 'agent_key' => 'crm:prospecting', 'input' => []],
                    ['task_id' => 't_after', 'agent_key' => 'agentic:14', 'depends_on' => ['t_crm_fail']],
                ],
            ])
            ->assertStatus(200);

        $this->assertSame('failed', $failRes->json('data.run.status'));
        $this->assertSame('failed', $failRes->json('data.run.tasks.t_crm_fail.status'));
        $this->assertSame('blocked_by_dependency', $failRes->json('data.run.tasks.t_after.status'));
    }
}
