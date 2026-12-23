<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gModuleCatalogue;
use App\Domain\AI\ModuleAutomation\ModuleAnalyzer;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase A: reading how a module works. In-memory sqlite only (no module tables exist there); nothing is written. */
class G2gModuleAutomationPhaseATest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
    }

    public function test_modules_come_from_the_applications_own_routes_and_exclude_the_platform(): void
    {
        $modules = array_column(app(G2gModuleCatalogue::class)->modules(1), 'module');

        foreach (['competency', 'lms', 'crm', 'hrms'] as $expected) {
            $this->assertContains($expected, $modules);
        }
        foreach (['ai', 'platform', 'settings', 'agentic'] as $platform) {
            $this->assertNotContains($platform, $modules);
        }
    }

    public function test_a_module_that_already_has_agents_says_so_and_one_without_does_not(): void
    {
        $by = [];
        foreach (app(G2gModuleCatalogue::class)->modules(1) as $m) {
            $by[$m['module']] = $m;
        }

        $this->assertTrue($by['lms']['has_agents'], 'the content and assessment agents belong to lms');
        $this->assertContains('g2g:assessment_generation', array_column($by['lms']['agents'], 'agent_key'));
        $this->assertTrue($by['crm']['has_agents']);
        $this->assertFalse($by['competency']['has_agents']);
    }

    public function test_business_modules_are_offered_before_small_helpers(): void
    {
        $modules = app(G2gModuleCatalogue::class)->modules(1);

        $this->assertTrue($modules[0]['featured']);
        $firstOther = null;
        foreach ($modules as $i => $m) {
            if (! $m['featured']) {
                $firstOther = $i;
                break;
            }
        }
        $this->assertNotNull($firstOther);
        foreach (array_slice($modules, $firstOther) as $m) {
            $this->assertFalse($m['featured'], 'no featured module after the first ordinary one');
        }
    }

    public function test_only_a_real_module_can_be_analysed(): void
    {
        $c = app(G2gModuleCatalogue::class);

        $this->assertTrue($c->exists('competency', 1));
        $this->assertFalse($c->exists('no-such-module', 1));
        $this->assertFalse($c->exists('ai', 1));
    }

    public function test_analysis_reports_controllers_and_never_a_table_that_does_not_exist(): void
    {
        $a = app(G2gModuleCatalogue::class)->analyzer(1)->analyze('competency');

        $this->assertGreaterThan(0, $a['routes_found']);
        $this->assertNotEmpty($a['controllers']);
        $this->assertGreaterThan(0, $a['manual_workflow']['views']);
        // Nothing exists in the empty test database, so every table the code mentions is "unresolved", none is offered.
        $this->assertSame([], $a['tables']);
        $this->assertNotEmpty($a['unresolved_tables']);
        $this->assertFalse($a['tenant_isolated']);
    }

    public function test_the_analyser_classifies_reads_and_writes_from_the_source(): void
    {
        $src = "DB::table('competency')->where('id', 1)->get();\nDB::table('competency_kasba_item')->insert(['a' => 1]);\n\$x = 'UPDATE jobrole_competency_map SET a = 1';";
        $t = ModuleAnalyzer::tablesIn($src);

        $this->assertSame('read', $t['competency']);
        $this->assertSame('write', $t['competency_kasba_item']);
        $this->assertSame('write', $t['jobrole_competency_map']);
    }
}
