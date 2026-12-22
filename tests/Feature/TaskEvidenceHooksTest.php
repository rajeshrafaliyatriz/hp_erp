<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TaskManagement\WorkspaceController;
use App\Services\Competency\TaskEvidenceRecorder;
use App\Services\TaskManagement\TaskExecutionApprovalWorkflow;
use App\Services\TaskManagement\TaskStatusWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEvidenceWorld;
use Tests\Support\BuildsTaskEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-C (7 Dec 2026): the three places a task's life reaches the evidence - the status writer (completed, reopened), the approve route (approved, sent back) - through the REAL
 * TaskStatusWriter and the REAL WorkspaceController with REAL Sanctum tokens. Every save is read back from the table.
 *
 * What must hold: finishing a linked task records evidence; reopening or sending it back withdraws it; an approval by another person verifies it; an approval by the assignee does not;
 * the approval event carries an idempotency key so a double click cannot repeat the notice; and a failure in the evidence recorder NEVER blocks completing or approving a task.
 *
 * Which KIND of check: feature tests against the in-memory database, the controller called directly. The route middleware (`task.permission:task.approve`) is the lead's to test.
 */
class TaskEvidenceHooksTest extends TestCase
{
    use BuildsEvidenceWorld;
    use BuildsTaskEvidenceWorld;

    private const ASSIGNEE = 40;
    private const MANAGER = 29;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildTaskLinkTable();
        $this->buildLmsIdentity();
        $this->buildTaskWorld();
        $this->buildTaskIdentities();
        $this->evCompetency(5, 'Report writing', [1, 1]);
        foreach ([29, 40, 41] as $id) {
            $this->tokens[$id] = $this->lmsToken($id);
        }

        // no approval chain is configured for these organisations: the same answer the engine gives them today
        $this->mock(TaskExecutionApprovalWorkflow::class, function ($mock) {
            $mock->shouldReceive('openFor')->andReturn([]);
            $mock->shouldReceive('currentStep')->andReturn(null);
        });
    }

    private function writer(): TaskStatusWriter
    {
        return app(TaskStatusWriter::class);
    }

    private function review(int $by, int $task, string $decision = 'approve', array $extra = []): array
    {
        $request = Request::create('/task-management/workspace/' . $task . '/approval', 'PATCH', array_merge(['decision' => $decision, 'syear' => '2026'], $extra));
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$by]);
        $response = app(WorkspaceController::class)->approve($request, $task);

        return ['code' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }

    /** A pending task assigned to 40 and linked to competency 5 at level 3. */
    private function linkedTask(int $id = 101, string $status = 'IN-PROGRESS'): int
    {
        $this->tkTask($id, self::ASSIGNEE, self::ET, $status);
        $this->tkLink($id, 5, 3);

        return $id;
    }

    public function test_finishing_a_linked_task_records_evidence_for_the_assignee_and_nothing_else_moves(): void
    {
        $this->linkedTask(101);

        $result = $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);

        $this->assertTrue($result['ok']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', 101)->value('status'));
        $rows = $this->tkEvidence(self::ASSIGNEE);
        $this->assertCount(1, $rows);
        $this->assertSame('recorded', $rows[0]->verification);
        $this->assertSame(0, DB::table('competency_kasba_rating')->count());
    }

    public function test_finishing_an_unlinked_task_writes_no_evidence_and_still_completes_it(): void
    {
        $this->tkTask(102, self::ASSIGNEE, self::ET, 'IN-PROGRESS');

        $this->assertTrue($this->writer()->moveTo(102, 'COMPLETED', self::ET, self::ASSIGNEE)['ok']);

        $this->assertSame(0, DB::table('competency_evidence')->count());
    }

    public function test_reopening_a_completed_task_withdraws_its_evidence_and_finishing_it_again_records_it_again(): void
    {
        $this->linkedTask(101);
        $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);
        $this->review(self::MANAGER, 101);
        $this->assertSame('verified', $this->tkEvidence(self::ASSIGNEE)->first()->verification);

        $this->writer()->moveTo(101, 'IN-PROGRESS', self::ET, self::MANAGER, ['remarks' => 'Please redo the figures.']);
        $this->assertSame('withdrawn', $this->tkEvidence(self::ASSIGNEE)->first()->verification);

        $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);
        $again = $this->tkEvidence(self::ASSIGNEE);
        $this->assertCount(1, $again, 'the same row, never a second');
        $this->assertSame('recorded', $again[0]->verification, 'finished again: waiting to be checked again');
        $this->assertNull($again[0]->verified_by);
    }

    public function test_moving_a_task_to_the_status_it_already_has_changes_no_evidence(): void
    {
        $this->linkedTask(101, 'COMPLETED');
        $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);

        $this->assertSame(0, DB::table('competency_evidence')->count(), 'no transition, no fact');
    }

    public function test_a_manager_approving_a_task_verifies_it_and_the_approval_event_carries_a_key(): void
    {
        $this->linkedTask(101);
        $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);

        $answer = $this->review(self::MANAGER, 101);

        $this->assertSame(200, $answer['code']);
        $row = $this->tkEvidence(self::ASSIGNEE)->first();
        $this->assertSame('verified', $row->verification);
        $this->assertSame(self::MANAGER, (int) $row->verified_by, 'the approver, from the token');
        $this->assertSame(self::ASSIGNEE, (int) $row->user_id, 'the person is the assignee, not the approver');
        $this->assertSame('approved', DB::table('task')->where('id', 101)->value('approve_status'));

        $event = DB::table('g2g_event')->where('type', 'task.approved')->where('entity_id', 101)->first();
        $this->assertNotNull($event);
        $this->assertStringStartsWith('task:101:approved:', (string) $event->idempotency_key);
    }

    public function test_a_double_click_on_approve_leaves_one_event_and_one_row(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-07 10:00:00');
        $this->linkedTask(101);
        $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);

        $this->review(self::MANAGER, 101);
        $this->review(self::MANAGER, 101);

        $this->assertCount(1, $this->tkEvidence(self::ASSIGNEE));
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'task.approved')->where('entity_id', 101)->count(), 'two clicks inside the same second are one approval');
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_a_person_approving_their_own_task_is_recorded_but_not_verified(): void
    {
        $this->linkedTask(101);
        $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);

        $this->review(self::ASSIGNEE, 101);

        $row = $this->tkEvidence(self::ASSIGNEE)->first();
        $this->assertSame('recorded', $row->verification);
        $this->assertNull($row->verified_by);
        $this->assertSame('approved', DB::table('task')->where('id', 101)->value('approve_status'), 'the task itself is approved as it always was');
    }

    public function test_sending_a_task_back_withdraws_the_evidence(): void
    {
        $this->linkedTask(101);
        $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);
        $this->review(self::MANAGER, 101);

        $answer = $this->review(self::MANAGER, 101, 'reject', ['remarks' => 'Not what we asked for.']);

        $this->assertSame(200, $answer['code']);
        $this->assertSame('ON HOLD', DB::table('task')->where('id', 101)->value('status'));
        $this->assertSame('withdrawn', $this->tkEvidence(self::ASSIGNEE)->first()->verification);
    }

    public function test_a_step_of_an_approval_chain_that_is_not_final_changes_no_evidence(): void
    {
        $this->linkedTask(101);
        $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);

        $this->mock(TaskExecutionApprovalWorkflow::class, function ($mock) {
            $mock->shouldReceive('currentStep')->andReturn(['step' => 1]);
            $mock->shouldReceive('roleMayDecide')->andReturn(true);
            $mock->shouldReceive('recordDecision')->andReturn(['final' => false, 'step' => 1, 'of' => 2, 'next' => 'the director']);
        });

        $answer = $this->review(self::MANAGER, 101);

        $this->assertSame(200, $answer['code']);
        $this->assertSame('recorded', $this->tkEvidence(self::ASSIGNEE)->first()->verification, 'one step of two is not the final decision');
        $this->assertNull(DB::table('task')->where('id', 101)->value('approve_status'));
    }

    public function test_the_level_follows_the_rule_when_it_is_on_through_the_real_route(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 1]);
        $this->linkedTask(101);
        $this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE);

        $this->review(self::MANAGER, 101);

        $rating = DB::table('competency_kasba_rating')->where('user_id', self::ASSIGNEE)->first();
        $this->assertNotNull($rating);
        $this->assertSame(3, (int) $rating->rating);
        $this->assertSame('task_verified', $rating->source);
        $this->assertSame(self::MANAGER, (int) $rating->assessor_id);
    }

    public function test_a_failure_in_the_evidence_recorder_never_blocks_completing_or_approving_a_task(): void
    {
        $this->linkedTask(101);
        $this->mock(TaskEvidenceRecorder::class, function ($mock) {
            $mock->shouldReceive('afterCompleted')->andThrow(new \RuntimeException('evidence store down'));
            $mock->shouldReceive('afterApproved')->andThrow(new \RuntimeException('evidence store down'));
            $mock->shouldReceive('afterWithdrawn')->andThrow(new \RuntimeException('evidence store down'));
        });

        $this->assertTrue($this->writer()->moveTo(101, 'COMPLETED', self::ET, self::ASSIGNEE)['ok']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', 101)->value('status'));

        $answer = $this->review(self::MANAGER, 101);
        $this->assertSame(200, $answer['code']);
        $this->assertSame('approved', DB::table('task')->where('id', 101)->value('approve_status'));

        $this->assertTrue($this->writer()->moveTo(101, 'IN-PROGRESS', self::ET, self::MANAGER)['ok']);
        $this->assertSame('IN-PROGRESS', DB::table('task')->where('id', 101)->value('status'));
    }

    public function test_another_organisations_task_id_is_not_found_and_writes_nothing(): void
    {
        $this->tkTask(201, 902, self::EO, 'COMPLETED', ['SYEAR' => '2026']);
        $this->tkLink(201, 5, 3, self::EO);

        $answer = $this->review(self::MANAGER, 201);

        $this->assertSame(404, $answer['code']);
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertNull(DB::table('task')->where('id', 201)->value('approve_status'));
    }
}
