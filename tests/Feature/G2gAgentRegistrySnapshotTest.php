<?php

namespace Tests\Feature;

use App\Domain\AI\Orchestration\AgentProvider;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\ExistingAgentExecutor;
use App\Domain\AI\Orchestration\G2gAgentRunner;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pins which agents G2G lists after the agents moved into G2gAgentProvider, and that every listed source has a runner.
 * In-memory sqlite only (phpunit.xml); refuses to run on anything else. No AI call, no write.
 */
class G2gAgentRegistrySnapshotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
    }

    public function test_registry_lists_exactly_the_g2g_agents(): void
    {
        $rows = array_map(
            fn ($d) => $d->key . '|' . $d->product . '|' . $d->source,
            app(CentralAgentRegistry::class)->all(1)
        );

        $this->assertSame([
            'gtm-prospecting|people_competency|gtm_agent',
            'gtm-outreach|people_competency|gtm_agent',
            'gtm-deal-coach|people_competency|gtm_agent',
            'gtm-revops|people_competency|gtm_agent',
            'gtm-customer-success|people_competency|gtm_agent',
            'gateway:organisation|people_competency|agent_gateway',
            'crm:prospecting|people_competency|crm_agent',
            'crm:outreach|people_competency|crm_agent',
            'crm:deal_coach|people_competency|crm_agent',
            'g2g:content_generation|people_competency|content_engine',
            'g2g:assessment_generation|people_competency|assessment_engine',
            'g2g:course_builder|people_competency|course_builder',
            'g2g:course_outline|people_competency|course_team',
            'g2g:course_lesson_writer|people_competency|course_team',
            'g2g:course_quiz_writer|people_competency|course_team',
            'g2g:qa_tester|people_competency|qa_tester',
            'g2g:course_autopilot:competency|people_competency|course_autopilot',
            'g2g:course_autopilot:skill|people_competency|course_autopilot',
            'g2g:course_autopilot:jobrole|people_competency|course_autopilot',
            'ai_master_orchestrator|shared|coordinator',
        ], $rows);
    }

    public function test_content_agent_declares_g2g_own_knowledge_only(): void
    {
        $d = app(CentralAgentRegistry::class)->find('g2g:content_generation', 1);
        $this->assertContains('competency_kasba_item', $d->knowledgeSources['tables']);
        $this->assertSame([], array_intersect($d->knowledgeSources['tables'], ['chapter_master', 'lms_concept', 'topic_master']));
        $this->assertArrayHasKey('knowledge_sources', $d->toArray());
    }

    public function test_g2g_role_matching_is_unchanged_by_the_shared_descriptor(): void
    {
        $d = app(CentralAgentRegistry::class)->find('g2g:content_generation', 1);
        $this->assertTrue($d->permitsRole('Admin'), 'case is ignored, as before');
        $this->assertTrue($d->permitsRole('hr'));
        $this->assertFalse($d->permitsRole('student'));
        $this->assertFalse($d->permitsRole('staff'));
    }

    public function test_every_source_has_a_runner_and_a_provider_failure_does_not_break_listing(): void
    {
        $runners = config('ai.orchestration.agent_runners');
        foreach (['gtm_agent', 'agent_gateway', 'crm_agent', 'content_engine', 'assessment_engine', 'course_autopilot', 'agentic_tool', 'agentic_catalogue'] as $source) {
            $this->assertSame(G2gAgentRunner::class, $runners[$source] ?? null, $source);
        }

        config(['ai.orchestration.agent_providers' => ['No\\Such\\Provider']]);
        $this->assertCount(20, app(CentralAgentRegistry::class)->all(1));
        $this->assertTrue(is_subclass_of(\App\Domain\AI\Orchestration\G2gAgentProvider::class, AgentProvider::class));
        $this->assertInstanceOf(ExistingAgentExecutor::class, app(ExistingAgentExecutor::class));
    }

    public function test_isolation_is_on_by_default_and_hides_nothing_of_g2gs_own(): void
    {
        $this->assertTrue((bool) config('ai.orchestration.isolate_products'));
        $this->assertSame('people_competency', config('ai.orchestration.product'));

        // Every G2G agent is people_competency or shared, so isolation on lists the same 19.
        $this->assertCount(20, app(CentralAgentRegistry::class)->all(1));
        $this->assertCount(20, app(CentralAgentRegistry::class)->all(1, 'all'));
        // Asking for another product's agents still returns only this product's.
        foreach (app(CentralAgentRegistry::class)->all(1, 'k12') as $d) {
            $this->assertContains($d->product, ['people_competency', 'shared']);
        }
    }

    public function test_graph_candidates_only_ask_for_the_active_product(): void
    {
        $captured = [];
        $fake = new class($captured) {
            public function __construct(private array &$captured)
            {
            }

            public function run($query, $params = [])
            {
                $this->captured = $params;

                return [];
            }
        };
        $graph = new \App\Domain\AI\Orchestration\OrchestrationGraphService();
        $ref = new \ReflectionClass($graph);
        $ref->getProperty('client')->setValue($graph, $fake);
        $ref->getProperty('booted')->setValue($graph, true);

        foreach ([null, 'all', 'k12'] as $asked) {
            $graph->discoverCandidates($asked, ['x'], [], 5);
            $this->assertSame('people_competency', $captured['product'], 'asked for ' . var_export($asked, true));
        }
    }
}
