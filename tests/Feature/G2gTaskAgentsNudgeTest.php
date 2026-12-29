<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gRequirementAgent;
use App\Domain\AI\ModuleAutomation\G2gTaskAgentsNudge;
use App\Domain\AI\ModuleAutomation\G2gTaskReviewer;
use App\Domain\AI\ModuleAutomation\G2gTaskRoleMapper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** A switched-on task agent gets its background run without a scheduler, and never twice within the waiting time. */
class G2gTaskAgentsNudgeTest extends TestCase
{
    public function test_each_switched_on_organisation_is_started_once_per_waiting_time(): void
    {
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        config(['cache.default' => 'array']);
        Cache::flush();
        Schema::create('agentic_agents', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('role');
            $t->string('status');
            $t->text('config_schema');
            $t->softDeletes();
        });
        // 6 has the mapping and the check on, 9 the check only, 7 has one that is not switched on.
        foreach ([[6, 'deployed', G2gTaskRoleMapper::KIND], [6, 'deployed', G2gTaskReviewer::KIND], [9, 'deployed', G2gTaskReviewer::KIND], [7, 'draft', G2gTaskRoleMapper::KIND]] as [$inst, $status, $kind]) {
            DB::table('agentic_agents')->insert(['sub_institute_id' => $inst, 'role' => G2gRequirementAgent::ROLE, 'status' => $status, 'config_schema' => json_encode(['kind' => $kind])]);
        }
        $spawned = [];
        $nudge = new G2gTaskAgentsNudge(function (int $inst) use (&$spawned) {
            $spawned[] = $inst;
        });

        $this->assertSame([6, 9], $nudge->run());
        $this->assertSame([], $nudge->run(), 'asked again at once');
        Cache::forget('task_agents_nudge');
        $this->assertSame([], $nudge->run(), 'the organisations are not due yet');
        $this->assertSame([6, 9], $spawned);

        $this->travel(6)->minutes();
        $this->assertSame([6, 9], $nudge->run(), 'due again: it keeps going');
    }
}
