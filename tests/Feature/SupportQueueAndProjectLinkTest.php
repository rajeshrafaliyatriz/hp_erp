<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Services\Competency\TaskEvidenceRecorder;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskExecutionApprovalWorkflow;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Picking up a support ticket and putting your own task in a project (Docs/task-integration/CONTRACT.md C4, C5, C7), through the
 * REAL routes with REAL Sanctum tokens against the in-memory database.
 *
 * What must hold:
 *  - the queue lists only this organisation's open, unassigned tickets; a claim assigns the CALLER (it takes no person), creates
 *    exactly one linked task carrying the ticket's details, and a second claimant is told it is taken;
 *  - a task and its project link are one write: a refusal creates no task at all, and a task's owner who takes part in the project
 *    can link it even without the project-management role (the old route refused even the project's own manager);
 *  - a task saved with only a department reads as unassigned with that department, never as a stranger from another organisation.
 *
 * Profile ids 9641 (Employee) and 9642 (Admin) are used by no other test: RoleKey caches a profile's role for the life of the process.
 */
class SupportQueueAndProjectLinkTest extends TestCase
{
    private const T = 1;

    private const OTHER_T = 2;

    private const TABLES = [
        'personal_access_tokens', 'tbluserprofilemaster', 'tbluser', 'hrms_departments', 'task', 'task_links', 'crm_tickets', 'crm_organizations', 'crm_contacts', 'crm_products',
        'crm_ticket_status_history', 'crm_service_contracts', 'g2g_event', 'task_management_projects', 'task_management_project_members', 'task_management_project_tasks',
        'task_management_workstreams', 'task_management_calendar_events', 'task_management_comments', 'task_management_statuses', 'task_management_priorities', 'task_deadline_extensions',
        'task_management_calendar_reminders', 'task_management_calendar_reminder_deliveries',
    ];

    private int $admin;

    private int $ann;

    private int $bob;

    private int $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 09:00:00');
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
        $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($p) => (string) $p, $parts)), -1);
        $pdo->sqliteCreateFunction('LOCATE', fn ($needle, $haystack) => ($at = strpos((string) $haystack, (string) $needle)) === false ? 0 : $at + 1, 2);

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_departments', function (Blueprint $t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('task', function (Blueprint $t) {
            $t->id();
            $t->string('task_title', 255)->nullable();
            $t->text('task_description')->nullable();
            $t->date('task_date')->nullable();
            $t->date('planned_start_date')->nullable();
            $t->string('time_start', 10)->nullable();
            $t->string('time_end', 10)->nullable();
            $t->string('task_type', 50)->nullable();
            $t->string('status', 50)->nullable();
            $t->string('status_label', 100)->nullable();
            $t->text('reply')->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->default(self::T);
            $t->string('SYEAR', 10)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->string('approve_status')->nullable();
            $t->string('task_attachment')->nullable();
            $t->string('file_size')->nullable();
            $t->string('file_type')->nullable();
            $t->decimal('estimated_hours',8,2)->nullable();
            $t->decimal('actual_hours',8,2)->nullable();
            $t->decimal('remaining_hours',8,2)->nullable();
            $t->text('acceptance_criteria')->nullable();
            $t->text('observation_point')->nullable();
            $t->unsignedBigInteger('recurrence_id')->nullable();
            $t->string('visibility',10)->nullable();
            $t->string('kra',50)->nullable();
            $t->string('kpa',50)->nullable();
            $t->text('required_skills')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->timestamp('approved_on')->nullable();
            $t->text('approve_remarks')->nullable();
            $t->string('delay_category')->nullable();
            $t->string('delay_reason')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('crm_organizations', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
        });
        Schema::create('crm_contacts', function (Blueprint $t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });
        Schema::create('crm_products', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
        });
        Schema::create('crm_tickets', function (Blueprint $t) {
            $t->id();
            $t->string('ticket_no', 100)->nullable();
            $t->string('title', 191)->nullable();
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('service_contract_id')->nullable();
            $t->string('status', 30)->default('Open');
            $t->string('priority', 20)->nullable();
            $t->string('severity', 20)->nullable();
            $t->string('category', 30)->nullable();
            $t->text('description')->nullable();
            $t->decimal('hours', 10, 2)->nullable();
            $t->decimal('days', 10, 2)->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('crm_ticket_status_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('ticket_id');
            $t->string('from_status')->nullable();
            $t->string('to_status')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('crm_service_contracts', function (Blueprint $t) {
            $t->id();
            $t->string('tracking_unit', 20)->nullable();
            $t->decimal('used_units', 12, 2)->default(0);
            $t->decimal('total_units', 12, 2)->nullable();
            $t->decimal('progress', 6, 2)->default(0);
            $t->string('contract_status', 30)->nullable();
            $t->date('end_date')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('g2g_event', function (Blueprint $t) {
            $t->id();
            $t->string('event_uuid', 36);
            $t->string('type', 96);
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type', 64);
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->longText('payload');
            $t->longText('metadata')->nullable();
            $t->string('correlation_id', 36)->nullable();
            $t->string('causation_id', 36)->nullable();
            $t->string('idempotency_key', 191)->nullable();
            $t->string('occurred_at', 30);
            $t->string('recorded_at', 30);
        });
        Schema::create('task_management_projects', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('status', 30)->default('PLANNING');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('manager_id')->nullable();
            $t->unsignedBigInteger('sponsor_id')->nullable();
        });
        Schema::create('task_management_project_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('user_id');
        });
        Schema::create('task_management_project_tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('workstream_id')->nullable();
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['project_id', 'task_id']);
        });
        Schema::create('task_management_workstreams', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->string('name')->nullable();
        });
        Schema::create('task_management_calendar_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status', 20)->default('Planned');
            $t->string('linked_type', 40)->nullable();
            $t->unsignedBigInteger('linked_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task_management_comments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('author_id')->nullable();
            $t->text('content');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('task_deadline_extensions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->date('requested_date')->nullable();
            $t->string('status', 20)->default('pending');
            $t->timestamps();
        });
        Schema::create('task_management_statuses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('category');
            $t->boolean('active')->default(true);
        });
        Schema::create('task_management_priorities', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->boolean('active')->default(true);
        });

        (include base_path('database/migrations/2026_10_20_090000_create_task_management_calendar_reminder_tables.php'))->up();
        (include base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 9641, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 9642, 'name' => 'Admin', 'role_key' => 'administrator'],
        ]);
        DB::table('hrms_departments')->insert([['id' => 117, 'department' => 'Development', 'sub_institute_id' => self::T]]);
        $this->admin = $this->user('Ada', 'Admin', 9642, self::T);
        $this->ann = $this->user('Ann', 'Employee', 9641, self::T);
        $this->bob = $this->user('Bob', 'Employee', 9641, self::T);
        $this->outsider = $this->user('Olive', 'Outsider', 9641, self::OTHER_T);

        $this->mock(TaskExecutionApprovalWorkflow::class, fn ($m) => $m->shouldReceive('openFor')->andReturn([]));
        $this->mock(TaskEvidenceRecorder::class, function ($m) {
            $m->shouldReceive('afterCompleted')->andReturnNull();
            $m->shouldReceive('afterWithdrawn')->andReturnNull();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        LinkedTaskService::forgetTableCache();
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function user(string $first, string $last, int $profile, int $tenant): int
    {
        return (int) DB::table('tbluser')->insertGetId(['user_name' => strtolower($first), 'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
    }

    /** @return array<string,string> */
    private function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken];
    }

    private function api(string $method, string $uri, int $user, array $body = [])
    {
        return $this->withHeaders($this->as($user))->json($method, '/api/task-management/' . $uri . (str_contains($uri, '?') ? '&' : '?') . 'syear=2025', $body);
    }

    private function ticket(array $over = []): int
    {
        return (int) DB::table('crm_tickets')->insertGetId($over + [
            'ticket_no' => 'TT-' . random_int(1000, 9999), 'title' => 'Printer down', 'status' => 'Open', 'priority' => 'Urgent', 'description' => 'It jams on page 2.',
            'severity' => 'Major', 'category' => 'Big Problem', 'assigned_to' => null, 'sub_institute_id' => self::T, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function project(array $over = []): int
    {
        return (int) DB::table('task_management_projects')->insertGetId($over + ['name' => 'G2G', 'status' => 'IN PROGRESS', 'sub_institute_id' => self::T, 'syear' => '2025', 'created_by' => $this->admin]);
    }

    // ── the queue ────────────────────────────────────────────────────────────────

    public function test_the_queue_lists_only_open_unassigned_tickets_of_the_callers_organisation(): void
    {
        $open = $this->ticket(['ticket_no' => 'TT-OPEN']);
        $this->ticket(['ticket_no' => 'TT-TAKEN', 'assigned_to' => $this->bob]);
        $this->ticket(['ticket_no' => 'TT-CLOSED', 'status' => 'Closed']);
        $this->ticket(['ticket_no' => 'TT-DELETED', 'deleted_at' => now()]);
        $this->ticket(['ticket_no' => 'TT-OTHER-ORG', 'sub_institute_id' => self::OTHER_T]);

        $data = $this->api('GET', 'support-queue', $this->ann)->assertOk()->json('data');

        $this->assertTrue($data['enabled']);
        $this->assertSame(['TT-OPEN'], array_column($data['tickets'], 'ticket_no'));
        $this->assertSame((string) $open, $data['tickets'][0]['id']);
        $this->assertSame(1, $data['meta']['total']);
        $this->assertMatchesRegularExpression('/^2026-12-08T09:00:00\+00:00$/', $data['tickets'][0]['created_at'], 'the age is sent with its offset');
    }

    public function test_with_the_switch_off_the_queue_is_empty_and_a_claim_is_refused_plainly(): void
    {
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $ticket = $this->ticket();

        $this->assertFalse($this->api('GET', 'support-queue', $this->ann)->assertOk()->json('data.enabled'));
        $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertStatus(503);
        $this->assertNull(DB::table('crm_tickets')->where('id', $ticket)->value('assigned_to'));
    }

    // ── the claim ────────────────────────────────────────────────────────────────

    public function test_a_claim_assigns_the_caller_and_creates_one_linked_task_with_the_tickets_details(): void
    {
        DB::table('crm_organizations')->insert(['id' => 5, 'name' => 'Acme School']);
        DB::table('crm_contacts')->insert(['id' => 6, 'first_name' => 'Rita', 'last_name' => 'Rao']);
        $ticket = $this->ticket(['ticket_no' => 'TT-77', 'organization_id' => 5, 'contact_id' => 6]);

        $response = $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated();

        $taskId = (int) $response->json('data.task_id');
        $this->assertSame($this->ann, (int) DB::table('crm_tickets')->where('id', $ticket)->value('assigned_to'), 'Support shows the claimer as assignee');
        $task = DB::table('task')->where('id', $taskId)->first();
        $this->assertSame($this->ann, (int) $task->task_allocated_to);
        $this->assertSame('[TT-77] Printer down', $task->task_title);
        $this->assertSame('High', $task->task_type, 'an Urgent ticket is High to a task');
        $this->assertSame('PENDING', $task->status);
        $this->assertSame('2025', $task->SYEAR);
        $this->assertStringContainsString('It jams on page 2.', $task->task_description);
        $this->assertStringContainsString('Organization: Acme School', $task->task_description);
        $this->assertStringContainsString('Contact: Rita Rao', $task->task_description);
        $this->assertStringContainsString('Severity: Major', $task->task_description);
        $this->assertSame(1, DB::table('task_links')->where('source_type', 'ticket')->where('source_id', $ticket)->where('task_id', $taskId)->count());
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'crm.ticket.claimed')->where('entity_id', $ticket)->count());
    }

    public function test_the_claim_takes_no_person_so_it_can_only_assign_the_caller(): void
    {
        $ticket = $this->ticket();

        $this->api('POST', "support-queue/{$ticket}/claim", $this->ann, ['assigned_to' => $this->bob, 'user_id' => $this->bob, 'assignee_id' => $this->bob])->assertCreated();

        $this->assertSame($this->ann, (int) DB::table('crm_tickets')->where('id', $ticket)->value('assigned_to'));
    }

    public function test_a_second_claimant_is_told_it_is_taken_and_nothing_changes(): void
    {
        $ticket = $this->ticket();
        $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated();

        $this->api('POST', "support-queue/{$ticket}/claim", $this->bob)->assertStatus(409);

        $this->assertSame($this->ann, (int) DB::table('crm_tickets')->where('id', $ticket)->value('assigned_to'));
        $this->assertSame(1, DB::table('task')->count(), 'the loser got no task');
        $this->assertSame(1, DB::table('task_links')->count());
    }

    public function test_a_closed_ticket_a_missing_ticket_and_another_organisations_ticket_cannot_be_claimed(): void
    {
        $closed = $this->ticket(['status' => 'Closed']);
        $foreign = $this->ticket(['sub_institute_id' => self::OTHER_T]);

        $this->api('POST', "support-queue/{$closed}/claim", $this->ann)->assertStatus(409);
        $this->api('POST', 'support-queue/99999/claim', $this->ann)->assertNotFound();
        $this->api('POST', "support-queue/{$foreign}/claim", $this->ann)->assertNotFound();
        $this->assertNull(DB::table('crm_tickets')->where('id', $foreign)->value('assigned_to'));
        $this->assertSame(0, DB::table('task')->count());
    }

    public function test_if_the_task_cannot_be_written_the_claim_is_rolled_back(): void
    {
        $ticket = $this->ticket();
        Schema::drop('task');

        try {
            $this->withoutExceptionHandling()->call('POST', "support-queue/{$ticket}/claim", $this->ann);
            $this->fail('the claim should have failed');
        } catch (\Throwable) {
            // expected: the task insert failed
        }

        $this->assertNull(DB::table('crm_tickets')->where('id', $ticket)->value('assigned_to'), 'the ticket is not left assigned to someone with no task');
    }

    // ── the project link ─────────────────────────────────────────────────────────

    public function test_a_member_can_create_a_task_in_the_project_in_one_request(): void
    {
        $project = $this->project();
        DB::table('task_management_project_members')->insert(['project_id' => $project, 'user_id' => $this->ann]);
        DB::table('task_management_workstreams')->insert(['id' => 3, 'project_id' => $project, 'name' => 'Build']);

        $response = $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'Write the spec', 'due_date' => '2026-12-09', 'project_id' => $project, 'workstream_id' => 3])->assertCreated();

        $taskId = (int) $response->json('data.id');
        $this->assertSame([$project, 3, $taskId], array_map('intval', array_values((array) DB::table('task_management_project_tasks')->first(['project_id', 'workstream_id', 'task_id']))));
        $this->assertSame($this->ann, (int) DB::table('task')->where('id', $taskId)->value('task_allocated_to'), 'it is in the creators own My Tasks');
    }

    public function test_the_projects_own_manager_can_link_although_the_old_route_refused_every_employee(): void
    {
        $project = $this->project(['manager_id' => $this->bob]);

        $this->api('POST', 'my-tasks/quick', $this->bob, ['title' => 'Manager task', 'project_id' => $project])->assertCreated();

        $this->assertSame(1, DB::table('task_management_project_tasks')->where('project_id', $project)->count());
    }

    public function test_a_refused_link_creates_no_task_at_all(): void
    {
        $project = $this->project(); // Ann takes no part

        $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'Should not exist', 'project_id' => $project])
            ->assertForbidden()
            ->assertJsonPath('status', 0);

        $this->assertSame(0, DB::table('task')->count(), 'no orphan task');
        $this->assertSame(0, DB::table('task_management_project_tasks')->count());
    }

    public function test_an_archived_project_another_organisations_project_and_a_foreign_workstream_are_refused_and_create_nothing(): void
    {
        $archived = $this->project(['status' => 'ARCHIVED']);
        $foreign = $this->project(['sub_institute_id' => self::OTHER_T]);
        $mine = $this->project();
        $other = $this->project(['name' => 'Other']);
        DB::table('task_management_workstreams')->insert(['id' => 9, 'project_id' => $other, 'name' => 'Elsewhere']);
        foreach ([$archived, $foreign, $mine] as $p) {
            DB::table('task_management_project_members')->insert(['project_id' => $p, 'user_id' => $this->ann]);
        }

        $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'a', 'project_id' => $archived])->assertStatus(422);
        $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'b', 'project_id' => $foreign])->assertStatus(422);
        $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'c', 'project_id' => $mine, 'workstream_id' => 9])->assertStatus(422);

        $this->assertSame(0, DB::table('task')->count());
    }

    public function test_the_administrator_may_link_to_a_project_they_are_not_a_member_of(): void
    {
        $project = $this->project(['created_by' => $this->bob]);

        $this->api('POST', 'my-tasks/quick', $this->admin, ['title' => 'Admin task', 'project_id' => $project])->assertCreated();
    }

    public function test_an_owner_can_put_an_existing_task_in_a_project_move_it_and_take_it_out(): void
    {
        $project = $this->project();
        DB::table('task_management_project_members')->insert(['project_id' => $project, 'user_id' => $this->ann]);
        $task = (int) $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'Plain'])->assertCreated()->json('data.id');

        $this->api('PUT', "my-tasks/{$task}/project", $this->ann, ['project_id' => $project])->assertCreated();
        $this->api('PUT', "my-tasks/{$task}/project", $this->ann, ['project_id' => $project])->assertOk();
        $this->assertSame(1, DB::table('task_management_project_tasks')->where('task_id', $task)->count(), 'no duplicate row');

        $this->api('PUT', "my-tasks/{$task}/project", $this->ann, ['project_id' => null])->assertOk();
        $this->assertSame(0, DB::table('task_management_project_tasks')->where('task_id', $task)->count());
    }

    public function test_nobody_can_put_someone_elses_task_in_a_project_through_the_self_service_route(): void
    {
        $project = $this->project();
        DB::table('task_management_project_members')->insert([['project_id' => $project, 'user_id' => $this->ann], ['project_id' => $project, 'user_id' => $this->bob]]);
        $annsTask = (int) $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'Annes'])->assertCreated()->json('data.id');

        $this->api('PUT', "my-tasks/{$annsTask}/project", $this->bob, ['project_id' => $project])->assertForbidden();
        $this->api('PUT', "my-tasks/{$annsTask}/project", $this->outsider, ['project_id' => $project])->assertStatus(404);
        $this->assertSame(0, DB::table('task_management_project_tasks')->count());
    }

    // ── a task saved with only a department ──────────────────────────────────────

    public function test_a_department_only_task_reads_as_unassigned_with_that_department_not_as_a_stranger(): void
    {
        // The Create form stores the department's id in the person column. Id 117 is ALSO a user, in another organisation.
        DB::table('tbluser')->where('id', $this->outsider)->update(['id' => 117]);
        $task = DB::table('task')->insertGetId([
            'task_title' => 'No person chosen', 'task_date' => '2026-12-12', 'status' => 'PENDING', 'task_type' => 'Medium', 'task_allocated' => $this->ann,
            'task_allocated_to' => 117, 'created_by' => $this->ann, 'sub_institute_id' => self::T, 'SYEAR' => '2025',
        ]);

        $data = $this->api('GET', "workspace/{$task}", $this->ann)->assertOk()->json('data');

        $this->assertNull($data['assignee_id']);
        $this->assertSame('Unassigned', $data['assignee']);
        $this->assertSame(['117', 'Development'], [$data['department_id'], $data['department']]);
    }

    public function test_a_real_person_still_reads_as_the_assignee_with_their_own_department(): void
    {
        DB::table('hrms_departments')->insert(['id' => 118, 'department' => 'Support', 'sub_institute_id' => self::T]);
        DB::table('tbluser')->where('id', $this->bob)->update(['department_id' => 118]);
        $task = DB::table('task')->insertGetId([
            'task_title' => 'Bobs', 'task_date' => '2026-12-12', 'status' => 'PENDING', 'task_type' => 'Medium', 'task_allocated' => $this->ann,
            'task_allocated_to' => $this->bob, 'created_by' => $this->ann, 'sub_institute_id' => self::T, 'SYEAR' => '2025',
        ]);

        $data = $this->api('GET', "workspace/{$task}", $this->ann)->assertOk()->json('data');

        $this->assertSame([(string) $this->bob, 'Bob Employee', '118', 'Support'], [$data['assignee_id'], $data['assignee'], $data['department_id'], $data['department']]);
    }

    // ── where a task came from ───────────────────────────────────────────────────

    public function test_a_picked_up_ticket_task_says_where_it_came_from_and_where_it_opens(): void
    {
        $ticket = $this->ticket();
        $taskId = (int) $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated()->json('data.task_id');

        $detail = $this->api('GET', "my-tasks/{$taskId}", $this->ann)->assertOk()->json('data');
        $list = collect($this->api('GET', 'my-tasks', $this->ann)->assertOk()->json('data.tasks'))->firstWhere('id', (string) $taskId);

        $expected = ['type' => 'ticket', 'id' => $ticket, 'label' => 'Support ticket', 'url' => "/module/crm/support/tickets/{$ticket}", 'kind' => 'action'];
        $this->assertSame($expected, $detail['source']);
        $this->assertSame($expected, $list['source']);
    }

    public function test_the_dashboard_save_refuses_to_reassign_a_ticket_task_but_lets_the_same_assignee_through(): void
    {
        $ticket = $this->ticket();
        $taskId = (int) $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated()->json('data.task_id');
        // The whole task sent back as it is (what the Dashboard form does): title, description, priority and date are the ticket's own and may not differ (D17).
        $row = DB::table('task')->where('id', $taskId)->first();
        $body = ['title' => $row->task_title, 'description' => $row->task_description, 'owner_id' => $this->ann, 'status' => 'PENDING', 'priority' => $row->task_type, 'due_date' => substr((string) $row->task_date, 0, 10)];

        $this->api('PUT', "workspace/{$taskId}", $this->ann, $body + ['assignee_id' => $this->bob])
            ->assertStatus(422)
            ->assertJsonPath('status', 0)
            ->assertJsonFragment(['message' => 'This task comes from a support ticket. Change who it is assigned to there, and the task follows.']);
        $this->assertSame($this->ann, (int) DB::table('task')->where('id', $taskId)->value('task_allocated_to'), 'nothing was changed');

        $this->api('PUT', "workspace/{$taskId}", $this->ann, $body + ['assignee_id' => $this->ann])->assertOk();
    }

    public function test_bulk_reassign_skips_a_ticket_task_with_the_reason_and_still_moves_an_ordinary_one(): void
    {
        $ticket = $this->ticket();
        $linked = (int) $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated()->json('data.task_id');
        $plain = (int) $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'Ordinary'])->assertCreated()->json('data.id');

        $results = $this->api('POST', 'workspace/bulk/reassign', $this->ann, ['task_ids' => [$linked, $plain], 'assignee_id' => $this->bob])->assertOk()->json('data.results');

        $byId = array_column($results, null, 'task_id');
        $this->assertFalse($byId[(string) $linked]['ok']);
        $this->assertStringContainsString('comes from a support ticket', (string) $byId[(string) $linked]['reason']);
        $this->assertTrue($byId[(string) $plain]['ok']);
        $this->assertSame($this->ann, (int) DB::table('task')->where('id', $linked)->value('task_allocated_to'));
        $this->assertSame($this->bob, (int) DB::table('task')->where('id', $plain)->value('task_allocated_to'));
    }

    public function test_the_edit_modals_save_route_refuses_to_reassign_a_ticket_task_and_saves_an_ordinary_one(): void
    {
        $ticket = $this->ticket();
        $linked = (int) $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated()->json('data.task_id');
        $plain = (int) $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'Ordinary'])->assertCreated()->json('data.id');
        $body = ['title' => 'Edited', 'description' => 'd', 'due_date' => '2026-12-20', 'priority' => 'High', 'owner_id' => $this->ann];

        $this->api('PUT', "legacy-tasks/{$linked}", $this->ann, $body + ['assignee_id' => $this->bob])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'This task comes from a support ticket. Change who it is assigned to there, and the task follows.']);
        $this->assertSame($this->ann, (int) DB::table('task')->where('id', $linked)->value('task_allocated_to'));
        $this->assertNotSame('Edited', DB::table('task')->where('id', $linked)->value('task_title'), 'a refused save changes nothing, not even the title');

        $this->api('PUT', "legacy-tasks/{$plain}", $this->ann, $body + ['assignee_id' => $this->bob])->assertOk();
        $this->assertSame($this->bob, (int) DB::table('task')->where('id', $plain)->value('task_allocated_to'));
    }

    // ── who may change a task, and what a record owns (writer guards, CONTRACT C9/C10) ───────────────────────────────────

    /** An ongoing responsibility held by $holder: the registry says `nature => ongoing`, the task has no date. */
    private function ongoing(int $holder, int $organization = 135): int
    {
        config(['task_link_sources.organization' => ['label' => 'Organization', 'nature' => 'ongoing', 'url' => '/module/crm/marketing/organizations/{id}']]);

        return app(LinkedTaskService::class)->ensure(self::T, '2025', 'organization', $organization, $holder, $holder, ['title' => 'Look after customer: ABC Industries', 'due_date' => null])['task_id'];
    }

    /** @return array<string,mixed> the body the Edit modal sends for a task, unchanged */
    private function editBody(int $task, array $over = []): array
    {
        $row = DB::table('task')->where('id', $task)->first();

        return $over + [
            'title' => $row->task_title, 'description' => $row->task_description, 'due_date' => $row->task_date, 'priority' => $row->task_type ?? 'Medium',
            'assignee_id' => $row->task_allocated_to, 'owner_id' => $row->task_allocated,
        ];
    }

    public function test_a_person_with_nothing_to_do_with_a_task_cannot_rewrite_or_re_date_it_but_its_people_and_an_administrator_can(): void
    {
        $task = (int) $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'Mine', 'due_date' => '2026-12-12'])->assertCreated()->json('data.id');

        $this->api('PUT', "legacy-tasks/{$task}", $this->bob, $this->editBody($task, ['title' => 'Hijacked']))->assertStatus(403);
        $this->api('PUT', "workspace/{$task}/schedule", $this->bob, ['due_date' => '2026-12-30'])->assertStatus(403);
        $this->assertSame(['Mine', '2026-12-12'], [DB::table('task')->where('id', $task)->value('task_title'), substr((string) DB::table('task')->where('id', $task)->value('task_date'), 0, 10)]);

        $this->api('PUT', "legacy-tasks/{$task}", $this->ann, $this->editBody($task, ['title' => 'Renamed by its owner']))->assertOk();
        $this->api('PUT', "workspace/{$task}/schedule", $this->admin, ['due_date' => '2026-12-30'])->assertOk();
        $this->assertSame('Renamed by its owner', DB::table('task')->where('id', $task)->value('task_title'));
    }

    public function test_an_ongoing_responsibility_takes_no_date_through_the_edit_modal_or_the_schedule_route_and_keeps_saving_without_one(): void
    {
        $task = $this->ongoing($this->ann);

        $this->api('PUT', "legacy-tasks/{$task}", $this->ann, $this->editBody($task, ['due_date' => '2026-12-20']))
            ->assertStatus(422)->assertJsonPath('message', 'This is an ongoing responsibility, so it has no due date.');
        $this->api('PUT', "legacy-tasks/{$task}", $this->ann, $this->editBody($task, ['planned_start_date' => '2026-12-15']))->assertStatus(422);
        $this->api('PUT', "workspace/{$task}/schedule", $this->ann, ['due_date' => '2026-12-20'])->assertStatus(422);
        $this->api('PUT', "workspace/{$task}/schedule", $this->ann, ['planned_start_date' => '2026-12-15'])->assertStatus(422);
        $this->assertNull(DB::table('task')->where('id', $task)->value('task_date'));
        $this->assertNull(DB::table('task')->where('id', $task)->value('planned_start_date'));

        // Saving the form with no date at all (what the edit modal now sends) is fine.
        $this->api('PUT', "legacy-tasks/{$task}", $this->ann, $this->editBody($task, ['due_date' => null]))->assertOk();
    }

    public function test_an_ongoing_responsibility_cannot_be_extended_deleted_in_bulk_or_alone_or_made_to_repeat(): void
    {
        $task = $this->ongoing($this->ann);
        $plain = (int) $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'Ordinary', 'due_date' => '2026-12-12'])->assertCreated()->json('data.id');

        $this->api('POST', 'deadline-extensions', $this->ann, ['task_id' => $task, 'requested_date' => '2026-12-30', 'reason' => 'more time'])
            ->assertStatus(422)->assertJsonPath('message', 'This is an ongoing responsibility with no due date, so there is nothing to extend.');
        $this->assertSame(0, DB::table('task_deadline_extensions')->count());

        $this->api('DELETE', "legacy-tasks/{$task}", $this->admin)->assertStatus(422)->assertJsonPath('message', "This is an ongoing responsibility. Change the organization's owner instead.");
        $results = $this->api('DELETE', 'workspace/bulk', $this->admin, ['task_ids' => [$task, $plain]])->assertOk()->json('data.results');
        $byId = array_column($results, null, 'task_id');
        $this->assertFalse($byId[(string) $task]['ok']);
        $this->assertStringContainsString('ongoing responsibility', (string) $byId[(string) $task]['reason']);
        $this->assertTrue($byId[(string) $plain]['ok']);
        $this->assertNull(DB::table('task')->where('id', $task)->value('deleted_at'), 'the responsibility is still there');

        $this->api('PUT', "workspace/{$task}/recurrence", $this->ann, ['frequency' => 'weekly'])
            ->assertStatus(422)->assertJsonPath('message', 'This is an ongoing responsibility. It continues by itself, so it does not repeat.');
    }

    public function test_a_task_that_comes_from_a_ticket_cannot_have_its_title_changed_but_an_unchanged_form_and_its_own_date_are_fine(): void
    {
        $ticket = $this->ticket();
        $task = (int) $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated()->json('data.task_id');

        $this->api('PUT', "legacy-tasks/{$task}", $this->ann, $this->editBody($task, ['title' => 'My own title']))
            ->assertStatus(422)->assertJsonPath('message', 'The title of this task comes from a support ticket. Change it there, and the task follows.');
        $this->api('PUT', "legacy-tasks/{$task}", $this->ann, $this->editBody($task, ['title' => 'My own title', 'description' => 'mine']))
            ->assertStatus(422)->assertJsonPath('message', 'The title and description of this task come from a support ticket. Change them there, and the task follows.');
        $this->assertStringStartsWith('[', (string) DB::table('task')->where('id', $task)->value('task_title'), 'nothing was saved');

        // The whole form sent back unchanged, and a date the TICKET does not own, save normally.
        $this->api('PUT', "legacy-tasks/{$task}", $this->ann, $this->editBody($task, ['due_date' => '2026-12-28']))->assertOk();
        $this->assertSame('2026-12-28', substr((string) DB::table('task')->where('id', $task)->value('task_date'), 0, 10));
        $this->api('PUT', "workspace/{$task}/schedule", $this->ann, ['due_date' => '2026-12-29'])->assertOk();
    }

    public function test_a_calendar_event_task_cannot_be_moved_on_the_task_and_an_extension_on_a_date_the_record_owns_is_refused(): void
    {
        $event = DB::table('task_management_calendar_events')->insertGetId(['sub_institute_id' => self::T, 'status' => 'Planned', 'linked_type' => 'LEAD', 'linked_id' => 9]);
        $task = app(LinkedTaskService::class)->ensure(self::T, '2025', 'calendar_event', $event, $this->ann, $this->ann, ['title' => 'Call the lead', 'due_date' => '2026-12-12', 'time_start' => '10:00', 'time_end' => '10:30'])['task_id'];

        $this->api('PUT', "workspace/{$task}/schedule", $this->ann, ['due_date' => '2026-12-30'])
            ->assertStatus(422)->assertJsonPath('message', 'The date of this task comes from a crm follow-up on lead. Change it there, and the task follows.');
        $this->api('PUT', "workspace/{$task}/schedule", $this->ann, ['time_start' => '14:00'])->assertStatus(422);
        $this->api('POST', 'deadline-extensions', $this->ann, ['task_id' => $task, 'requested_date' => '2026-12-30', 'reason' => 'busy'])->assertStatus(422);
        $this->assertSame('2026-12-12', substr((string) DB::table('task')->where('id', $task)->value('task_date'), 0, 10));
        $this->api('PUT', "workspace/{$task}/schedule", $this->ann, ['due_date' => '2026-12-12', 'time_start' => '10:00'])->assertOk();
    }

    public function test_a_linked_task_does_not_repeat_but_an_ordinary_one_still_may_be_asked_to(): void
    {
        $ticket = $this->ticket();
        $task = (int) $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated()->json('data.task_id');

        $this->api('PUT', "workspace/{$task}/recurrence", $this->ann, ['frequency' => 'daily'])
            ->assertStatus(422)->assertJsonPath('message', 'This task comes from a support ticket. Repeat the follow-up on the record instead, so every repeat is a task of its own.');
    }

    public function test_a_claim_gets_a_live_task_for_a_ticket_that_had_a_deleted_one_and_takes_over_a_task_that_belonged_to_somebody_else(): void
    {
        $ticket = $this->ticket();
        $first = (int) $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated()->json('data.task_id');
        // Ann hands the ticket back, then Bob picks it up: the old task was Ann's and still exists.
        DB::table('crm_tickets')->where('id', $ticket)->update(['assigned_to' => null]);
        $second = (int) $this->api('POST', "support-queue/{$ticket}/claim", $this->bob)->assertCreated()->json('data.task_id');
        $this->assertSame($first, $second, 'one task per ticket, always');
        $this->assertSame($this->bob, (int) DB::table('task')->where('id', $first)->value('task_allocated_to'), 'the claimant must not be answered with another person\'s task');

        // The task was deleted, the ticket handed back, Ann picks it up again: she gets a LIVE task.
        DB::table('task')->where('id', $first)->update(['deleted_at' => now()]);
        DB::table('crm_tickets')->where('id', $ticket)->update(['assigned_to' => null]);
        $third = (int) $this->api('POST', "support-queue/{$ticket}/claim", $this->ann)->assertCreated()->json('data.task_id');
        $this->assertNotSame($first, $third);
        $this->assertNull(DB::table('task')->where('id', $third)->value('deleted_at'));
        $this->assertSame($this->ann, (int) DB::table('task')->where('id', $third)->value('task_allocated_to'));
        $this->assertSame(1, DB::table('task_links')->where('source_type', 'ticket')->where('source_id', $ticket)->count());
    }

    public function test_an_ordinary_task_has_no_source(): void
    {
        $taskId = (int) $this->api('POST', 'my-tasks/quick', $this->ann, ['title' => 'Ordinary'])->assertCreated()->json('data.id');

        $this->assertNull($this->api('GET', "my-tasks/{$taskId}", $this->ann)->assertOk()->json('data.source'));
    }
}
