<?php

namespace Tests\Feature;

use App\Domain\AI\Orchestration\CommonAgentRun;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The common request shape { agent, product, module, context }. In-memory sqlite only; no agent that needs data is run. */
class G2gCommonAgentRunTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
    }

    private function scope(string $role): AiRequestScope
    {
        return new AiRequestScope(1, $role, 6, [6], null, null, $role === 'admin', false);
    }

    public function test_product_names_are_canonicalised(): void
    {
        $this->assertSame('people_competency', CommonAgentRun::canonicalProduct('G2G'));
        $this->assertSame('people_competency', CommonAgentRun::canonicalProduct(' g2g '));
        $this->assertSame('k12', CommonAgentRun::canonicalProduct('k12'));
        $this->assertNull(CommonAgentRun::canonicalProduct('all'));
        $this->assertNull(CommonAgentRun::canonicalProduct(null));
    }

    public function test_an_unknown_agent_and_a_missing_key_are_refused(): void
    {
        $run = app(CommonAgentRun::class);

        foreach ([['agent' => ''], ['agent' => 'no:such_agent'], ['agent' => 'lms.activities']] as $req) {
            try {
                $run->run($req, $this->scope('admin'));
                $this->fail('expected a refusal for ' . json_encode($req));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_another_product_or_module_than_the_agents_own_is_refused(): void
    {
        $run = app(CommonAgentRun::class);

        foreach ([['product' => 'k12'], ['module' => 'gtm']] as $extra) {
            try {
                $run->run(['agent' => 'g2g:content_generation'] + $extra, $this->scope('admin'));
                $this->fail('expected a refusal for ' . json_encode($extra));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('belongs to', $e->getMessage());
            }
        }
    }

    public function test_the_role_check_still_applies_and_g2g_is_accepted_as_the_product_name(): void
    {
        $out = app(CommonAgentRun::class)->run(
            ['agent' => 'g2g:content_generation', 'product' => 'g2g', 'module' => 'lms', 'context' => ['limit' => 1]],
            $this->scope('student')
        );

        $this->assertSame('rejected', $out['status']);
        $this->assertSame('people_competency', $out['product']);
        $this->assertSame('lms', $out['module']);
        $this->assertStringStartsWith('agent-', $out['run_reference']);
        $this->assertArrayHasKey('knowledge_sources', $out);
    }
}
