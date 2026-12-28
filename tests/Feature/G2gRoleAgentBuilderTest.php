<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gJobRoleGrounding;
use App\Domain\AI\ModuleAutomation\G2gRoleAgentBuilder;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/** An agent made from a job role: which roles are ready, and the draft agent built from the one picked. In-memory sqlite only. */
class G2gRoleAgentBuilderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        Schema::create('hrms_departments', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->string('department'); $t->softDeletes();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->string('jobrole'); $t->text('description')->nullable(); $t->integer('department_id')->nullable(); $t->string('job_level')->nullable(); $t->softDeletes();
        });
        Schema::create('s_user_jobrole_task', function ($t) {
            $t->increments('id'); $t->integer('jobrole_id'); $t->integer('sub_institute_id'); $t->string('critical_work_function')->nullable(); $t->text('task')->nullable(); $t->softDeletes();
        });
        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->increments('id'); $t->integer('jobrole_id'); $t->integer('sub_institute_id'); $t->string('skill')->nullable(); $t->string('proficiency_level')->nullable(); $t->text('proficiency_description')->nullable(); $t->softDeletes();
        });
        Schema::create('jobrole_task_execution', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->integer('user_jobrole_task_id'); $t->integer('ai_executability_score')->nullable();
        });
        Schema::create('agentic_agents', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id')->nullable(); $t->string('origin')->default('tenant'); $t->string('name'); $t->text('description')->nullable(); $t->string('module')->nullable();
            $t->string('sub_module')->nullable(); $t->string('role')->nullable(); $t->string('model')->default('gpt-4'); $t->decimal('temperature', 3, 2)->default(0.7); $t->integer('max_tokens')->default(2000);
            $t->text('system_prompt')->nullable(); $t->text('tools')->nullable(); $t->text('config_schema')->nullable(); $t->string('status')->default('draft'); $t->integer('created_by')->nullable(); $t->integer('updated_by')->nullable();
            $t->timestamp('created_at')->nullable(); $t->timestamp('updated_at')->nullable(); $t->softDeletes();
        });
        DB::table('hrms_departments')->insert([['sub_institute_id' => 1, 'department' => 'Customer Support'], ['sub_institute_id' => 1, 'department' => 'Finance']]);
        $long = str_repeat('Answers customers and resolves their tickets. ', 3);
        DB::table('s_user_jobrole')->insert([
            ['sub_institute_id' => 1, 'jobrole' => 'Support Agent', 'description' => $long, 'department_id' => 1, 'job_level' => null],     // 1 ready
            ['sub_institute_id' => 1, 'jobrole' => 'Thin Role', 'description' => 'short', 'department_id' => 1, 'job_level' => null],        // 2 lacks everything
            ['sub_institute_id' => 1, 'jobrole' => 'Accountant', 'description' => $long, 'department_id' => 2, 'job_level' => null],        // 3 other department
        ]);
        foreach (['Answer customer emails', 'Track ticket metrics in a report', 'Prepare a policy document', 'Escalate a hard case'] as $i => $task) {
            DB::table('s_user_jobrole_task')->insert(['jobrole_id' => 1, 'sub_institute_id' => 1, 'critical_work_function' => 'Service', 'task' => $task]);
            DB::table('jobrole_task_execution')->insert(['sub_institute_id' => 1, 'user_jobrole_task_id' => $i + 1, 'ai_executability_score' => $i < 3 ? 70 : 10]);
        }
        foreach (['Empathy', 'Product knowledge', 'Writing'] as $s) {
            DB::table('s_user_skill_jobrole')->insert(['jobrole_id' => 1, 'sub_institute_id' => 1, 'skill' => $s, 'proficiency_level' => '3', 'proficiency_description' => $s . ' at work']);
        }
    }

    private function scope(int $inst = 1): AiRequestScope
    {
        return new AiRequestScope(5, 'administrator', $inst, [$inst], 3, null, false, false);
    }

    public function test_only_roles_with_the_data_are_listed_and_the_rest_are_only_counted(): void
    {
        Schema::create('school_setup', function ($t) {
            $t->increments('id'); $t->string('SchoolName')->nullable();
        });
        DB::table('school_setup')->insert(['id' => 1, 'SchoolName' => 'Test Institute']);
        $r = (new G2gRoleAgentBuilder)->candidates($this->scope(), 'we have customer support department, make an agent from a job role');

        $this->assertSame('Customer Support', $r['department']);
        $this->assertSame('Test Institute', $r['institute']);
        $this->assertSame(2, $r['total'], 'Accountant is in another department');
        $this->assertSame(1, $r['ready']);
        $this->assertSame(1, $r['not_ready']);
        $this->assertSame(['Support Agent'], array_column($r['candidates'], 'name'), 'the thin role is not offered');
        $this->assertTrue($r['candidates'][0]['ready']);
    }

    public function test_the_agent_is_built_from_the_roles_own_data_as_a_draft_and_never_twice(): void
    {
        $b = new G2gRoleAgentBuilder;
        $a = $b->build($this->scope(), 1);

        $this->assertSame('Support Agent', $a['name']);
        $this->assertSame('draft', $a['status']);
        $this->assertFalse($a['already_existed']);
        $this->assertContains('knowledge_base', $a['tools']);
        $this->assertContains('email', $a['tools']);
        $row = DB::table('agentic_agents')->first();
        $this->assertStringContainsString('Answer customer emails', $row->system_prompt);
        $this->assertStringContainsString('Empathy', $row->system_prompt);
        $this->assertSame(1, (int) $row->sub_institute_id);

        $again = $b->build($this->scope(), 1);
        $this->assertTrue($again['already_existed']);
        $this->assertSame(1, DB::table('agentic_agents')->count());

        $mine = $b->agents($this->scope());
        $this->assertSame(['Support Agent'], array_column($mine, 'name'));
        $this->assertSame('draft', $mine[0]['status']);
        $this->assertSame(1, $mine[0]['job_role_id']);
        $found = $b->find($this->scope(), $mine[0]['id']);
        $this->assertSame(1, $found['job_role_id']);
        $this->assertStringContainsString('Support Agent', $found['brief']);
        $this->assertNull($b->find($this->scope(9), $mine[0]['id']), 'another organisation cannot use it');

        // an agent made before the role id was stored is matched again by its name
        DB::table('agentic_agents')->update(['config_schema' => null]);
        $this->assertSame(1, $b->agents($this->scope())[0]['job_role_id']);
        $this->assertSame(1, $b->find($this->scope(), $mine[0]['id'])['job_role_id']);

        $on = $b->setActive($this->scope(), $mine[0]['id'], true);
        $this->assertSame('deployed', $on['status']);
        $this->assertSame('deployed', DB::table('agentic_agents')->value('status'));
        $this->assertSame('paused', $b->setActive($this->scope(), $mine[0]['id'], false)['status']);
        try {
            $b->setActive($this->scope(9), $mine[0]['id'], true);
            $this->fail('another organisation must not switch it on');
        } catch (InvalidArgumentException) {
            $this->assertSame('paused', DB::table('agentic_agents')->value('status'));
        }
        $this->assertSame([], $b->agents($this->scope(9)), 'another organisation sees none of it');
    }

    public function test_a_role_with_too_few_tasks_or_from_another_organisation_is_refused(): void
    {
        $b = new G2gRoleAgentBuilder;
        try {
            $b->build($this->scope(), 2);
            $this->fail('too few tasks');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('too few', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $b->build($this->scope(9), 1);
    }

    public function test_the_wording_is_told_apart_from_courses_and_from_doing_tasks(): void
    {
        $this->assertTrue(G2gJobRoleGrounding::wantsRoleAgent('we need to make one agent from this job role, give me the list of roles that are ready'));
        $this->assertFalse(G2gJobRoleGrounding::wantsRoleAgent('Do the tasks of the job role ML Engineer'));
        $this->assertFalse(G2gJobRoleGrounding::wantsRoleAgent('show pending leave requests'));
    }
}
