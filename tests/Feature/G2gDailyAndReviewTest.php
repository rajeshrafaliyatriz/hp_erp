<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gDailyAgents;
use App\Domain\AI\ModuleAutomation\G2gInternalApi;
use App\Domain\AI\ModuleAutomation\G2gTaskAgent;
use App\Domain\AI\ModuleAutomation\G2gTaskReviewer;
use App\Domain\AI\ModuleAutomation\G2gToolCatalogue;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Completed tasks checked and daily requirements run. The app's approval method is replaced; in-memory sqlite only. */
class G2gDailyAndReviewTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $this->root = sys_get_temp_dir() . '/g2g_daily_' . bin2hex(random_bytes(6));
        Schema::create('agentic_agents', function ($t) {
            $t->increments('id'); foreach (['sub_institute_id', 'created_by', 'updated_by', 'max_tokens'] as $c) { $t->integer($c)->nullable(); }
            foreach (['origin', 'name', 'module', 'sub_module', 'role', 'model', 'status'] as $c) { $t->string($c)->nullable(); }
            $t->float('temperature')->nullable(); foreach (['description', 'system_prompt', 'tools', 'config_schema'] as $c) { $t->text($c)->nullable(); }
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('task', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->integer('task_allocated_to'); $t->string('task_title'); $t->text('task_description')->nullable();
            $t->string('status'); $t->string('approve_status')->nullable(); $t->text('reply')->nullable(); $t->text('completion_remark')->nullable(); foreach (['acceptance_criteria', 'taskcompletation_remarks', 'task_attachment'] as $c) { $t->text($c)->nullable(); } $t->timestamps(); $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) { $t->increments('id'); $t->integer('sub_institute_id'); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); });
    }

    private function scope(): AiRequestScope
    {
        return new AiRequestScope(5, 'administrator', 6, [6], 3, null, false, false);
    }

    private function task(int $id, string $reply, string $status = 'COMPLETED'): void
    {
        DB::table('task')->insert(['id' => $id, 'sub_institute_id' => 6, 'task_allocated_to' => 1, 'task_title' => "task {$id}", 'status' => $status, 'reply' => $reply, 'updated_at' => now()]);
    }

    private function reviewer(): G2gTaskReviewer
    {
        $approveAll = static fn () => ['results' => array_map(static fn ($i) => ['id' => $i, 'decision' => 'approve', 'remark' => 'ok'], range(1, 9))];

        return new class($this->root, $approveAll) extends G2gTaskReviewer {
            public static array $decided = [];

            protected function decide(int $inst, int $approver, int $taskId, string $decision, string $remark): array
            {
                self::$decided[$taskId] = [$decision, $approver];

                return [200, ['message' => 'ok']];
            }
        };
    }

    public function test_only_work_completed_after_switching_on_is_decided_and_empty_work_is_never_approved(): void
    {
        $this->task(1, 'old report sent to client');
        $r = $this->reviewer();
        $r::$decided = [];
        $r->ensureAgent($this->scope(), 'approve completed tasks');
        $this->assertSame(1, count($r->preview($this->scope())['preview']));
        $this->assertSame([], $r::$decided);
        $this->assertSame(0, $r->runAuto(6)['checked']);   // not switched on

        $r->setAuto(true, true, $this->scope());
        $this->task(2, 'sent the report to the client');
        $this->task(3, '');
        $this->task(4, 'half', 'IN PROGRESS');
        $out = $r->runAuto(6);

        $this->assertSame([2, 1, 1], [$out['checked'], $out['approved'], $out['sent_back']]);
        $this->assertSame(['approve', 5], $r::$decided[2]);
        $this->assertSame('reject', $r::$decided[3][0]);   // the model said approve; nothing was written, so code says no
        $this->assertSame(0, $r->runAuto(6)['checked']);   // never twice
    }

    public function test_unclear_work_waits_for_a_person_unless_sending_back_was_approved(): void
    {
        $r = $this->reviewer();
        $r::$decided = [];
        $r->ensureAgent($this->scope(), 'approve completed tasks');
        $r->setAuto(true, false, $this->scope());
        $this->task(1, '');
        $this->assertSame(1, $r->runAuto(6)['left']);
        $this->assertSame([], $r::$decided);
    }

    public function test_one_yes_approves_only_what_the_check_found_clear_and_unchanged(): void
    {
        $this->task(1, "sent the report to client");
        $this->task(2, "");
        $this->task(3, "updated the fee receipt layout");
        DB::table("task")->where("id", 2)->update(["task_attachment" => "proof.png"]);
        $r = $this->reviewer();
        $r::$decided = [];
        $r->ensureAgent($this->scope(), "approve completed tasks");
        $preview = $r->preview($this->scope())["preview"];
        $this->assertStringContainsString("open the file", collect($preview)->firstWhere("task_id", 2)["remark"]);
        DB::table("task")->where("id", 3)->update(["updated_at" => now()->addMinute()]);
        try {
            $r->approveChecked([1], $this->scope());
            $this->fail('an agent that is not active approved a task');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame([], $r::$decided);
        }
        $this->assertFalse($r->activate($this->scope())['auto']);
        $this->assertSame(0, $r->runAuto(6)['checked']);

        $out = $r->approveChecked([1, 2, 3], $this->scope());

        $this->assertSame(1, $out["approved_now"]);
        $this->assertSame([1], array_keys($r::$decided));
        $this->assertCount(1, $out["refused"]);
        $this->assertSame([2], array_column($out["preview"], "task_id"));
    }

    public function test_work_shown_as_unclear_is_judged_again_when_it_is_completed_again(): void
    {
        $this->task(1, "");
        $r = $this->reviewer();
        $r::$decided = [];
        $r->ensureAgent($this->scope(), "approve completed tasks");
        $r->preview($this->scope());
        $r->setAuto(true, false, $this->scope());
        $this->assertSame(0, $r->runAuto(6)["checked"]);
        DB::table("task")->where("id", 1)->update(["reply" => "fixed the login screen error", "updated_at" => now()->addMinute()]);

        $this->assertSame(1, $r->runAuto(6)["approved"]);
    }

    public function test_waiting_tasks_are_approved_only_when_asked_and_old_ones_are_never_sent_back(): void
    {
        $this->task(1, 'sent the report to client');
        $this->task(2, '');
        $r = $this->reviewer();
        $r::$decided = [];
        $r->ensureAgent($this->scope(), 'approve completed tasks');
        $r->setAuto(true, true, $this->scope(), true);
        $out = $r->runAuto(6);

        $this->assertSame([2, 1, 0, 1], [$out['checked'], $out['approved'], $out['sent_back'], $out['left']]);
        $this->assertSame([1], array_keys($r::$decided));
    }

    public function test_a_bare_done_is_never_approved_even_when_the_model_says_yes(): void
    {
        foreach ([1 => 'completed', 2 => 'Done.', 3 => '.', 4 => 'in progress', 5 => 'setup done', 6 => 'Added the export button on fees report'] as $id => $note) {
            $this->task($id, $note);
        }
        $r = $this->reviewer();
        $r->ensureAgent($this->scope(), 'approve completed tasks');
        $clear = array_column(array_filter($r->preview($this->scope())['preview'], static fn ($p) => $p['decision'] === 'approve'), 'task_id');

        $this->assertSame([6], array_values($clear));
    }

    public function test_an_approved_requirement_runs_once_a_day_and_can_be_switched_off(): void
    {
        $asked = 0;
        $agent = new G2gTaskAgent(new G2gToolCatalogue(), new G2gInternalApi(), $this->root . '/t', function () use (&$asked) {
            $asked++;

            return ['action' => 'finish', 'answer' => 'Three are pending.'];
        });
        $daily = new G2gDailyAgents($agent, $this->root);
        $list = $daily->add($this->scope(), 'Every day tell me the pending tasks');
        $daily->add($this->scope(), 'every day tell me the pending tasks');
        $this->assertCount(1, $daily->list($this->scope())['agents']);

        $this->assertSame(1, $daily->runDue(6));
        $this->assertSame(0, $daily->runDue(6));
        $this->assertSame('Three are pending.', $daily->list($this->scope())['agents'][0]['answer']);
        $this->assertSame(1, $asked);
        $daily->setOn($list['agents'][0]['id'], false, $this->scope());
        $this->assertSame([], $daily->enabledInstitutes());
    }
}
