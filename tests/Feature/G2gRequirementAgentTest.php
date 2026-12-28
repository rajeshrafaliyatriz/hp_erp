<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gRequirementAgent;
use App\Domain\AI\ModuleAutomation\G2gRoleAgentBuilder;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/** An agent made from any requirement: stored as a draft for the institute, switched on only by the person. In-memory sqlite only. */
class G2gRequirementAgentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        Schema::create('agentic_agents', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id')->nullable(); $t->string('origin')->default('tenant'); $t->string('name'); $t->text('description')->nullable(); $t->string('module')->nullable();
            $t->string('sub_module')->nullable(); $t->string('role')->nullable(); $t->string('model')->default('gpt-4'); $t->decimal('temperature', 3, 2)->default(0.7); $t->integer('max_tokens')->default(2000);
            $t->text('system_prompt')->nullable(); $t->text('tools')->nullable(); $t->text('config_schema')->nullable(); $t->string('status')->default('draft'); $t->integer('created_by')->nullable(); $t->integer('updated_by')->nullable();
            $t->timestamp('created_at')->nullable(); $t->timestamp('updated_at')->nullable(); $t->softDeletes();
        });
    }

    private function scope(int $inst = 1): AiRequestScope
    {
        return new AiRequestScope(5, 'administrator', $inst, [$inst], 3, null, false, false);
    }

    public function test_a_draft_agent_is_stored_for_the_institute_only_and_not_duplicated(): void
    {
        $a = (new G2gRequirementAgent())->create($this->scope(1), 'Send a fee reminder to parents whose fees are overdue');
        $this->assertSame('draft', $a['status']);
        $this->assertFalse($a['already_existed']);
        $this->assertStringEndsWith('Agent', $a['name']);
        $row = DB::table('agentic_agents')->where('id', $a['id'])->first();
        $this->assertSame(1, (int) $row->sub_institute_id);
        $this->assertSame('requirement', $row->role);
        $this->assertSame('draft', $row->status);

        $again = (new G2gRequirementAgent())->create($this->scope(1), 'Send a fee reminder to parents whose fees are overdue');
        $this->assertTrue($again['already_existed']);
        $this->assertSame($a['id'], $again['id']);
        $this->assertSame(1, DB::table('agentic_agents')->count());
        // another institute gets its own agent
        $other = (new G2gRequirementAgent())->create($this->scope(2), 'Send a fee reminder to parents whose fees are overdue');
        $this->assertNotSame($a['id'], $other['id']);
    }

    public function test_too_short_a_requirement_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new G2gRequirementAgent())->create($this->scope(), 'fees');
    }

    public function test_it_works_only_after_the_person_switches_it_on(): void
    {
        $a = (new G2gRequirementAgent())->create($this->scope(1), 'Prepare a weekly attendance summary for every class teacher');
        $builder = new G2gRoleAgentBuilder();
        $this->assertFalse($builder->find($this->scope(1), $a['id'])['active']);
        $this->assertNull($builder->find($this->scope(2), $a['id']));          // not visible to another institute

        $builder->setActive($this->scope(1), $a['id'], true);
        $f = $builder->find($this->scope(1), $a['id']);
        $this->assertTrue($f['active']);
        $this->assertSame(0, $f['job_role_id']);
        $this->assertSame('deployed', DB::table('agentic_agents')->where('id', $a['id'])->value('status'));

        $builder->setActive($this->scope(1), $a['id'], false);
        $this->assertFalse($builder->find($this->scope(1), $a['id'])['active']);
        $this->assertCount(1, $builder->agents($this->scope(1)));
        $this->assertSame('requirement', $builder->agents($this->scope(1))[0]['kind']);
    }
}
