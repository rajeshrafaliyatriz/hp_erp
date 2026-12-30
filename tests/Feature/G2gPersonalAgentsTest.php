<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gPersonalAgents;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/** A person's own agent: asked for once, theirs alone. In-memory sqlite only. */
class G2gPersonalAgentsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $this->root = sys_get_temp_dir() . '/g2g_personal_' . bin2hex(random_bytes(6));
        Schema::create('agentic_agents', function ($t) {
            $t->increments('id'); foreach (['sub_institute_id', 'created_by', 'updated_by', 'max_tokens'] as $c) { $t->integer($c)->nullable(); }
            foreach (['origin', 'name', 'module', 'sub_module', 'role', 'model', 'status'] as $c) { $t->string($c)->nullable(); }
            $t->float('temperature')->nullable(); foreach (['description', 'system_prompt', 'tools', 'config_schema'] as $c) { $t->text($c)->nullable(); }
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) { $t->increments('id'); $t->integer('sub_institute_id'); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->integer('allocated_standards')->nullable(); });
        Schema::create('s_user_jobrole', function ($t) { $t->increments('id'); $t->integer('sub_institute_id'); $t->string('jobrole'); $t->softDeletes(); });
        Schema::create('s_user_jobrole_task', function ($t) { $t->increments('id'); $t->integer('sub_institute_id'); $t->integer('jobrole_id'); $t->string('task'); $t->softDeletes(); });
        DB::table('tbluser')->insert(['id' => 5, 'sub_institute_id' => 6, 'first_name' => 'Asha', 'last_name' => 'Patel', 'allocated_standards' => 10]);
        DB::table('s_user_jobrole')->insert(['id' => 10, 'sub_institute_id' => 6, 'jobrole' => 'Sales Executive']);
        DB::table('s_user_jobrole_task')->insert(['sub_institute_id' => 6, 'jobrole_id' => 10, 'task' => 'Follow up sales leads']);
    }

    private function scope(int $user = 5): AiRequestScope
    {
        return new AiRequestScope($user, 'employee', 6, [6], 3, null, false, false);
    }

    public function test_the_first_visit_asks_and_the_agent_belongs_to_its_maker(): void
    {
        $agents = new G2gPersonalAgents($this->root, static fn () => ['names' => ['Puffin'], 'title' => 'Sales helper']);
        $home = $agents->home($this->scope());
        $this->assertTrue($home['needs_onboarding']);
        $this->assertSame(['Asha Patel', 'Sales Executive', 'Follow up sales leads'], [$home['name'], $home['job'], $home['options']['helps'][0]]);
        $this->assertSame(['Puffin'], $agents->design([], $this->scope())['names']);

        $made = $agents->create(['name' => 'Puffin', 'title' => 'Sales helper', 'helps' => ['Follow up sales leads'], 'style' => 'Short and direct'], $this->scope());

        $this->assertFalse($agents->home($this->scope())['needs_onboarding']);
        $this->assertSame([], $agents->home($this->scope(7))['agents']);
        $this->assertStringContainsString('Follow up sales leads', (string) DB::table('agentic_agents')->where('id', $made['id'])->value('system_prompt'));
        $this->expectException(InvalidArgumentException::class);
        $agents->ask($made['id'], 'show my leads', $this->scope(7));
    }

    public function test_skipping_is_remembered_and_the_name_ideas_survive_a_failed_model(): void
    {
        $agents = new G2gPersonalAgents($this->root, static fn () => throw new \RuntimeException('quota'));
        $agents->skip($this->scope());

        $this->assertFalse($agents->home($this->scope())['needs_onboarding']);
        $this->assertCount(3, $agents->design([], $this->scope())['names']);
    }
}
