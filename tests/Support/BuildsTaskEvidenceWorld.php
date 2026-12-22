<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory world of tasks as evidence (Track EV-C, 7 Dec 2026): the `task` table in the shape dev has it (only the columns the code reads or writes), the backlog table the status writer
 * closes, the duty tables the link copy reads, and a handful of identities with real profiles so the role rules run for real.
 *
 * Use it together with BuildsEvidenceWorld (the event store, the evidence table, the competencies, the rating tables, buildTaskLinkTable()). Sentinel organisations ET 7701 / EO 7702 as there.
 *
 *   28  administrator            (ET)      29  reporting manager (ET)      31  HR manager (ET)
 *   40  employee, the assignee   (ET)      41  employee, the assigner      42  employee, an outsider (ET)
 *   901 administrator of the OTHER organisation (EO)      902 employee of EO
 */
trait BuildsTaskEvidenceWorld
{
    protected function buildTaskWorld(): void
    {
        Schema::create('task', function ($t) {
            $t->bigIncrements('id');
            $t->string('task_title')->default('A task');
            $t->date('task_date')->nullable();
            $t->string('status', 50)->nullable();
            $t->string('status_label', 100)->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
            $t->string('SYEAR', 50)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->dateTime('approved_on')->nullable();
            $t->string('approve_status', 191)->nullable();
            $t->text('approve_remarks')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->string('delay_category', 50)->nullable();
            $t->text('delay_reason')->nullable();
        });
        Schema::create('task_management_backlog_items', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('status', 30)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('task_management_statuses', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('category');
            $t->integer('sort_order')->default(0);
            $t->boolean('active')->default(true);
            $t->string('color')->nullable();
        });
        Schema::create('s_user_jobrole_task', function ($t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->string('task')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('catalogue_task_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('jobrole_task_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
            $t->unsignedBigInteger('user_jobrole_task_id')->nullable();
            $t->unsignedBigInteger('competency_id');
            $t->timestamps();
        });
    }

    /** Identities with real profiles and real Sanctum tokens (needs the tbluser / profile / token tables of buildLmsIdentity()). */
    protected function buildTaskIdentities(): void
    {
        $profiles = [[711, self::ET, 'Admin', 'administrator'], [712, self::ET, 'Reporting manager', 'reporting_manager'], [713, self::ET, 'HR manager', 'hr_manager'], [714, self::EO, 'Admin', 'administrator'], [715, self::EO, 'Employee', 'employee']];
        foreach ($profiles as [$id, $tenant, $name, $key]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'role_key' => $key]);
        }
        $users = [[28, self::ET, 711], [29, self::ET, 712], [31, self::ET, 713], [40, self::ET, 701], [41, self::ET, 701], [42, self::ET, 701], [901, self::EO, 714], [902, self::EO, 715]];
        foreach ($users as [$id, $tenant, $profile]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => 'u' . $id, 'first_name' => 'User', 'last_name' => (string) $id, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
        }
    }

    /** One task. $over may replace any column. Returns the id. */
    protected function tkTask(int $id, int $assignee = 40, int $tenant = self::ET, string $status = 'PENDING', array $over = []): int
    {
        DB::table('task')->insert(array_merge([
            'id' => $id, 'task_title' => 'Task ' . $id, 'status' => $status, 'task_allocated' => 41, 'task_allocated_to' => $assignee, 'created_by' => 41,
            'sub_institute_id' => $tenant, 'SYEAR' => '2026', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
        ], $over));

        return $id;
    }

    /** A link of a task to a competency (the table of the EV-A draft migration). */
    protected function tkLink(int $task, int $competency, ?int $level = 3, int $tenant = self::ET, string $origin = 'manual', ?string $deletedAt = null): void
    {
        DB::table('task_competency_link')->insert([
            'sub_institute_id' => $tenant, 'task_id' => $task, 'competency_id' => $competency, 'level' => $level, 'origin' => $origin, 'created_by' => 41,
            'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00', 'deleted_at' => $deletedAt,
        ]);
    }

    /** Save evidence settings of an organisation straight into the store (what EvidenceSettings::save writes). */
    protected function tkSettings(array $values, int $tenant = self::ET): void
    {
        foreach ($values as $key => $value) {
            DB::table('s_competency_settings')->insert([
                'sub_institute_id' => $tenant, 'scope' => 'evidence', 'scope_id' => null, 'key' => $key, 'value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** The evidence rows of the task source for a person, newest id last. */
    protected function tkEvidence(int $userId, ?int $competency = null, int $tenant = self::ET)
    {
        return DB::table('competency_evidence')->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('source_type', 'task')
            ->when($competency !== null, fn ($q) => $q->where('competency_id', $competency))->orderBy('id')->get();
    }

    /** A recorded approval event, exactly as TaskAuditService::taskChanged() leaves it (the approver is the actor, the assignee is in `before`). */
    protected function tkApprovalEvent(int $task, int $assignee, int $approver, string $type = 'task.approved', string $at = '2026-12-05 10:00:00', int $tenant = self::ET): int
    {
        return (int) DB::table('g2g_event')->insertGetId([
            'event_uuid' => 'u' . uniqid(), 'type' => $type, 'sub_institute_id' => $tenant, 'entity_type' => 'task', 'entity_id' => $task, 'actor_id' => $approver,
            'payload' => json_encode(['event' => 'approved', 'before' => ['status' => 'COMPLETED', 'task_allocated_to' => $assignee], 'after' => ['status' => 'COMPLETED', 'approve_status' => 'approved']]),
            'occurred_at' => $at, 'recorded_at' => $at,
        ]);
    }

    /** The ids of competency_kasba_item rows of a competency. */
    protected function tkItems(int $competency, int $tenant = self::ET): array
    {
        return DB::table('competency_kasba_item')->where('sub_institute_id', $tenant)->where('competency_id', $competency)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }
}
