<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gJobRoleGrounding;
use App\Domain\AI\ModuleAutomation\G2gTaskRoleMapper;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Daily tasks linked to job role tasks: matched within the assignee's own role, linked only when allowed. In-memory sqlite only. */
class G2gTaskRoleMapperTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $this->root = sys_get_temp_dir() . '/g2g_map_' . bin2hex(random_bytes(6));
        Schema::create('agentic_agents', function ($t) {
            $t->increments('id'); foreach (['sub_institute_id', 'created_by', 'updated_by', 'max_tokens'] as $c) { $t->integer($c)->nullable(); }
            foreach (['origin', 'name', 'module', 'sub_module', 'role', 'model', 'status'] as $c) { $t->string($c)->nullable(); }
            $t->float('temperature')->nullable(); foreach (['description', 'system_prompt', 'tools', 'config_schema'] as $c) { $t->text($c)->nullable(); }
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('task', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->integer('task_allocated_to'); $t->string('task_title'); $t->text('task_description')->nullable();
            $t->integer('jobrole_task_id')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) { $t->increments('id'); $t->integer('sub_institute_id'); $t->string('allocated_standards')->nullable(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); });
        Schema::create('s_user_jobrole_task', function ($t) { $t->increments('id'); $t->integer('sub_institute_id'); $t->integer('jobrole_id'); $t->string('task'); $t->softDeletes(); });
        DB::table('tbluser')->insert([['id' => 1, 'sub_institute_id' => 6, 'allocated_standards' => '10'], ['id' => 2, 'sub_institute_id' => 6, 'allocated_standards' => null]]);
        DB::table('s_user_jobrole_task')->insert([
            ['id' => 100, 'sub_institute_id' => 6, 'jobrole_id' => 10, 'task' => 'Write technical specifications'],
            ['id' => 200, 'sub_institute_id' => 6, 'jobrole_id' => 20, 'task' => 'Run payroll'],
        ]);
    }

    private function task(int $id, int $user, string $title, ?int $link = null, ?string $at = null): void
    {
        DB::table('task')->insert(['id' => $id, 'sub_institute_id' => 6, 'task_allocated_to' => $user, 'task_title' => $title, 'jobrole_task_id' => $link, 'created_at' => $at ?? now()->subYear()]);
    }

    private function scope(): AiRequestScope
    {
        return new AiRequestScope(5, 'administrator', 6, [6], 3, null, false, false);
    }

    private function mapper(array $matches): G2gTaskRoleMapper
    {
        return new G2gTaskRoleMapper($this->root, static fn () => ['matches' => $matches]);
    }

    public function test_suggesting_writes_nothing_and_a_role_task_of_another_role_is_refused(): void
    {
        $this->task(1, 1, 'spec doc bana diya');
        $this->task(2, 1, 'salary kiya');
        $this->task(3, 2, 'no role person');
        $m = $this->mapper([['id' => 1, 'role_task_id' => 100, 'confidence' => 'high'], ['id' => 2, 'role_task_id' => 200, 'confidence' => 'high']]);
        $s = $m->suggest($this->scope());

        $this->assertSame([1], array_column($s['suggestions'], 'task_id'));
        $this->assertSame(1, $s['no_match']);
        $this->assertSame(1, $s['without_role']);
        $this->assertSame(0, DB::table('task')->whereNotNull('jobrole_task_id')->count());
    }

    public function test_only_ticked_links_are_saved_never_over_an_existing_one_and_can_be_undone(): void
    {
        $this->task(1, 1, 'a');
        $this->task(2, 1, 'b');
        $m = $this->mapper([['id' => 1, 'role_task_id' => 100, 'confidence' => 'medium'], ['id' => 2, 'role_task_id' => 100, 'confidence' => 'medium']]);
        $m->suggest($this->scope());
        DB::table('task')->where('id', 2)->update(['jobrole_task_id' => 77]);   // somebody linked it in between

        $this->assertSame(1, $m->apply([1, 2, 999], $this->scope())['saved']);
        $this->assertSame(100, (int) DB::table('task')->where('id', 1)->value('jobrole_task_id'));
        $this->assertSame(77, (int) DB::table('task')->where('id', 2)->value('jobrole_task_id'));
        $this->assertSame(1, $m->undo($this->scope())['removed']);
        $this->assertNull(DB::table('task')->where('id', 1)->value('jobrole_task_id'));
    }

    public function test_switched_on_it_links_only_new_tasks_it_is_sure_of(): void
    {
        $this->task(1, 1, 'old work');
        $m = $this->mapper([['id' => 1, 'role_task_id' => 100, 'confidence' => 'high'], ['id' => 2, 'role_task_id' => 100, 'confidence' => 'high'], ['id' => 3, 'role_task_id' => 100, 'confidence' => 'low']]);
        $this->assertSame('draft', $m->ensureAgent($this->scope(), 'map daily tasks to job role')['status']);
        $this->assertSame(0, $m->runAuto(6)['checked']);   // not switched on: does nothing
        $m->setAuto(true, $this->scope());
        $this->assertSame([6], $m->enabledInstitutes());
        $this->task(2, 1, 'new sure', null, now()->addMinute()->toDateTimeString());
        $this->task(3, 1, 'new unsure', null, now()->addMinute()->toDateTimeString());

        $r = $m->runAuto(6);
        $this->assertSame([2, 1, 1], [$r['checked'], $r['linked'], $r['waiting']]);
        $this->assertNull(DB::table('task')->where('id', 1)->value('jobrole_task_id'));
        $this->assertSame(100, (int) DB::table('task')->where('id', 2)->value('jobrole_task_id'));
        $m->setAuto(false, $this->scope());
        $this->assertSame([], $m->enabledInstitutes());
    }

    public function test_older_tasks_are_linked_only_when_asked_and_only_the_sure_ones(): void
    {
        $this->task(1, 1, 'old sure');
        $this->task(2, 1, 'old unsure');
        $m = $this->mapper([['id' => 1, 'role_task_id' => 100, 'confidence' => 'high'], ['id' => 2, 'role_task_id' => 100, 'confidence' => 'medium']]);
        $m->ensureAgent($this->scope(), 'map daily tasks to job role');
        $r = $m->linkOld($this->scope());

        $this->assertSame([1, 0, 1], [$r['saved'], $r['not_checked'], count($r['suggestions'])]);
        $this->assertNull(DB::table('task')->where('id', 2)->value('jobrole_task_id'));
        DB::table('task')->where('id', 1)->update(['jobrole_task_id' => null]);
        $this->task(3, 1, 'another old');
        $m->setAuto(true, $this->scope(), true);
        $this->assertSame(0, $this->mapper([['id' => 3, 'role_task_id' => 100, 'confidence' => 'low']])->runAuto(6)['linked']);
    }

    public function test_a_match_a_person_saw_and_did_not_save_is_never_saved_by_itself(): void
    {
        $this->task(1, 1, 'seen and left unticked');
        $m = $this->mapper([['id' => 1, 'role_task_id' => 100, 'confidence' => 'high']]);
        $m->ensureAgent($this->scope(), 'map daily tasks to job role');
        $m->suggest($this->scope());
        $m->activate($this->scope());
        $this->assertFalse($m->status($this->scope())['auto']);
        $this->assertSame(0, $m->runAuto(6)['checked']);   // active is not automation
        $m->apply([], $this->scope());
        $this->assertSame(0, $m->linkOld($this->scope())['saved']);
        $m->setAuto(true, $this->scope(), true);
        $this->assertSame(0, $m->runAuto(6)['linked']);
        $this->assertNull(DB::table('task')->where('id', 1)->value('jobrole_task_id'));
    }

    public function test_while_a_batch_is_being_checked_the_screen_still_works_and_no_second_batch_starts(): void
    {
        $this->task(1, 1, "old work");
        $this->mapper([])->ensureAgent($this->scope(), "map daily tasks to job role");
        $seen = [];
        $busy = new G2gTaskRoleMapper($this->root, function () use (&$seen) {
            $other = $this->mapper([["id" => 1, "role_task_id" => 100, "confidence" => "high"]]);
            $seen["on"] = $other->setAuto(true, $this->scope(), true);
            $other->apply([], $this->scope());
            try {
                $other->suggest($this->scope());
            } catch (\RuntimeException $e) {
                $seen["second"] = $e->getMessage();
            }

            return ["matches" => [["id" => 1, "role_task_id" => 100, "confidence" => "medium"]]];
        });
        $busy->suggest($this->scope());

        $this->assertTrue($seen["on"]["auto"]);
        $this->assertTrue($seen["on"]["working"]);
        $this->assertStringContainsString("checking tasks right now", $seen["second"]);
        $after = $busy->status($this->scope());
        $this->assertSame([true, false, 1], [$after["include_old"], $after["working"], count($after["suggestions"])]);
    }

    public function test_the_requirement_is_told_apart_from_an_agent_made_from_a_job_role(): void
    {
        $asked = 'I want to build an AI agent that automatically maps employees\' daily CRM tasks (entered via the calendar\'s "Add Task" feature) to their predefined job role responsibilities.';
        $this->assertTrue(G2gTaskRoleMapper::wantsMapping($asked));
        $this->assertFalse(G2gJobRoleGrounding::wantsRoleAgent($asked));
        $this->assertFalse(G2gTaskRoleMapper::wantsMapping('Do the tasks of the job role ML Engineer'));
        $this->assertTrue(G2gJobRoleGrounding::wantsRoleAgent('we need to make one agent from this Job role'));
        $this->assertTrue(G2gJobRoleGrounding::wantsRoleAgent('which job roles are ready for an agent'));
    }
}
