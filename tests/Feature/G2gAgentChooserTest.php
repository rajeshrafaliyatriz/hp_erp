<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gAgentChooser;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The agents that already fit a requirement are shown before any work starts. In-memory sqlite; no model is called. */
class G2gAgentChooserTest extends TestCase
{
    private function scope(): AiRequestScope
    {
        return new AiRequestScope(5, 'administrator', 1, [1], 3, null, false, false);
    }

    public function test_a_requirement_gets_the_agents_that_fit_it_and_an_unrelated_one_gets_none(): void
    {
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $c = app(G2gAgentChooser::class);

        $keys = array_column($c->candidates('Test the application and report bugs to the development team', $this->scope()), 'key');
        $this->assertContains('g2g:qa_tester', $keys);

        $one = $c->candidates('Create a course builder lesson outline for a module', $this->scope());
        $this->assertNotSame([], $one);
        foreach ($one as $a) {
            $this->assertArrayHasKey('active', $a);
            $this->assertArrayHasKey('last_run', $a);
            $this->assertNotSame('ai_master_orchestrator', $a['key']);
            $this->assertStringStartsNotWith('gtm-', $a['key']);
        }

        $this->assertSame([], $c->candidates('Write a poem about the moon', $this->scope()));
    }
}
