<?php

namespace Tests\Feature;

use App\Services\Events\CapabilityEvidenceProjector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-A step S0 (7 Dec 2026): the evidence projector tells the truth BEFORE the scheduler ever runs it.
 *
 * What the audit measured on live (SELECT, 7 Dec): 131 `task.approved` events (129 tasks, two of them approved twice), every one with the APPROVER (user 28) as the actor and the person who
 * did the work only in `before.task_allocated_to` (29, 32 ...). The old projector stored the approver as the person, wrote no competency and keyed the row on the event id, so the first
 * `events:project` after the clock starts would have written 131 wrong rows. Rule fixed here: the person is the assignee, the row is keyed by the TASK, a task with no competency link
 * writes nothing.
 */
class EvidenceProjectorTest extends TestCase
{
    use BuildsEvidenceWorld;

    private const APPROVER = 28;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildTaskLinkTable();
        Schema::create('task', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    private function approvedEvent(int $taskId, int $assignee, int $actor = self::APPROVER, int $tenant = self::ET, string $type = 'task.approved'): int
    {
        return (int) DB::table('g2g_event')->insertGetId([
            'event_uuid' => 'u' . uniqid(), 'type' => $type, 'sub_institute_id' => $tenant, 'entity_type' => 'task', 'entity_id' => $taskId, 'actor_id' => $actor,
            'payload' => json_encode(['event' => 'approved', 'before' => ['status' => 'COMPLETED', 'task_allocated_to' => $assignee, 'task_date' => '2026-05-27', 'approve_status' => null, 'detail' => null],
                'after' => ['status' => 'COMPLETED', 'approve_status' => 'approved', 'task_date' => null], 'task_title' => 'Task ' . $taskId]),
            'occurred_at' => '2026-09-02 03:45:33.627', 'recorded_at' => '2026-09-02 03:45:33.627',
        ]);
    }

    private function link(int $taskId, int $competencyId, ?int $level = 3, int $tenant = self::ET): void
    {
        DB::table('task_competency_link')->insert(['sub_institute_id' => $tenant, 'task_id' => $taskId, 'competency_id' => $competencyId, 'level' => $level, 'origin' => 'manual']);
    }

    private function projector(): CapabilityEvidenceProjector
    {
        return new CapabilityEvidenceProjector();
    }

    public function test_the_person_is_the_assignee_never_the_approver_and_the_row_is_keyed_by_the_task(): void
    {
        $this->link(3393, 5);
        $this->approvedEvent(3393, 29);

        $this->assertSame(1, $this->projector()->catchUp());

        $rows = DB::table('competency_evidence')->get();
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame(29, (int) $row->user_id, 'the person is the assignee, not the approver 28');
        $this->assertSame('task', $row->source_type);
        $this->assertSame(3393, (int) $row->source_id, 'keyed by the task, not by the event id');
        $this->assertSame(3393, (int) $row->task_id);
        $this->assertSame(5, (int) $row->competency_id);
        $this->assertSame('verified', $row->verification);
        $this->assertSame(self::APPROVER, (int) $row->verified_by);
        $this->assertSame('positive', $row->direction);
        $this->assertSame(self::ET, (int) $row->sub_institute_id);
    }

    public function test_the_live_shape_131_approvals_of_unlinked_tasks_write_no_row_and_are_marked_delivered(): void
    {
        // 129 tasks, two of them approved twice, one approver, assignees 29 and 32 - the measured shape of live.
        for ($task = 1; $task <= 129; $task++) {
            $this->approvedEvent(3000 + $task, $task % 2 === 0 ? 29 : 32);
        }
        $this->approvedEvent(3001, 32);
        $this->approvedEvent(3002, 29);
        $this->assertSame(131, DB::table('g2g_event')->where('type', 'task.approved')->count());

        $this->assertSame(131, $this->projector()->catchUp(500));

        $this->assertSame(0, DB::table('competency_evidence')->count(), 'no task is linked to a competency, so no evidence row');
        $this->assertSame(131, DB::table('g2g_event_delivery')->where('consumer', CapabilityEvidenceProjector::CONSUMER)->where('status', 'done')->count());
        $this->assertSame(0, $this->projector()->catchUp(500), 'a second run has nothing left');
    }

    public function test_a_re_approval_and_a_replay_leave_one_row(): void
    {
        $this->link(3001, 7);
        $this->approvedEvent(3001, 32);
        $this->approvedEvent(3001, 32);
        $this->projector()->catchUp();

        $this->assertSame(1, DB::table('competency_evidence')->count());

        // replay: clear the ledger and project again
        DB::table('g2g_event_delivery')->truncate();
        $this->projector()->catchUp();
        $this->assertSame(1, DB::table('competency_evidence')->count());
    }

    public function test_a_task_approved_by_its_own_assignee_is_recorded_but_not_verified(): void
    {
        $this->link(3500, 5);
        $this->approvedEvent(3500, 29, 29);
        $this->projector()->catchUp();

        $row = DB::table('competency_evidence')->first();
        $this->assertSame(29, (int) $row->user_id);
        $this->assertSame('recorded', $row->verification);
        $this->assertNull($row->verified_by);
        $this->assertStringContainsString('the person themselves', (string) $row->applied_note);
    }

    public function test_another_organisations_link_does_not_make_this_organisations_task_evidence(): void
    {
        $this->link(3600, 5, 3, self::EO);
        $this->approvedEvent(3600, 29, self::APPROVER, self::ET);
        $this->projector()->catchUp();

        $this->assertSame(0, DB::table('competency_evidence')->count());
    }

    public function test_a_rejection_is_a_negative_row_against_the_assignee_and_a_reopen_withdraws_the_positive_row(): void
    {
        $this->link(3700, 5);
        $this->approvedEvent(3700, 29);
        $this->projector()->catchUp();
        $this->assertSame('verified', DB::table('competency_evidence')->where('source_type', 'task')->value('verification'));

        $reject = $this->approvedEvent(3700, 29, self::APPROVER, self::ET, 'task.rejected');
        $this->approvedEvent(3700, 29, 29, self::ET, 'task.reopened');
        $this->projector()->catchUp();

        $negative = DB::table('competency_evidence')->where('source_type', 'task.rejected')->first();
        $this->assertNotNull($negative);
        $this->assertSame(29, (int) $negative->user_id, 'the person marked down is the assignee, not the manager who rejected');
        $this->assertSame($reject, (int) $negative->source_id);
        $this->assertSame('negative', $negative->direction);
        $this->assertSame(1, DB::table('competency_evidence')->where('source_type', 'task.reopened')->count());
        $this->assertSame('withdrawn', DB::table('competency_evidence')->where('source_type', 'task')->value('verification'));
    }

    public function test_it_still_runs_before_the_migration_the_link_table_is_missing(): void
    {
        Schema::drop('task_competency_link');
        Schema::drop('competency_evidence');
        $this->buildEvidenceTable(false);
        $this->approvedEvent(3800, 29);

        $this->assertSame(1, $this->projector()->catchUp());
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertSame(1, DB::table('g2g_event_delivery')->where('status', 'done')->count());
    }
}
