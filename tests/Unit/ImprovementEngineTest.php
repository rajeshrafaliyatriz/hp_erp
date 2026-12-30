<?php

namespace Tests\Unit;

use App\Domain\AI\Improvement\ActiveRules;
use App\Domain\AI\Improvement\ImprovementEngine;
use App\Domain\AI\Improvement\ImprovementStore;
use App\Domain\AI\Improvement\ModelCaller;
use App\Domain\AI\Improvement\RunLog;
use App\Domain\AI\Improvement\Scorer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The shared improvement loop with a scripted model: no framework, database or provider. */
class ImprovementEngineTest extends TestCase
{
    private string $dir;
    private object $model;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/improve_' . bin2hex(random_bytes(6));
        // Answers "yes" only when the rules tell it to, so a better version is visible in the score.
        $this->model = new class implements ModelCaller {
            public array $seen = [];
            public string $proposal = 'ALWAYS-YES: answer yes.';
            public bool $down = false;

            public function complete(array $messages, bool $json, int $institute, int $userId): string
            {
                if ($this->down) {
                    throw new RuntimeException('quota');
                }
                $this->seen[] = $messages;
                if (str_starts_with($messages[0]['content'], 'You improve another AI agent')) {
                    return json_encode(['rules' => $this->proposal, 'reason' => 'r']);
                }

                return str_contains($messages[0]['content'], 'ALWAYS-YES') ? 'yes' : 'no';
            }
        };
    }

    protected function tearDown(): void
    {
        foreach (array_reverse(glob($this->dir . '/{,*/,*/*/,*/*/*/}*', GLOB_BRACE) ?: []) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        @rmdir($this->dir);
    }

    private function engine(int $institute = 1, string $product = 'k12'): ImprovementEngine
    {
        return new ImprovementEngine(new ImprovementStore($this->dir), $this->model, [], $product, $institute, 7);
    }

    private function agent(): ImprovementEngine
    {
        $e = $this->engine();
        $e->createAgent('helper', 'Helper', 'You answer.', false);
        foreach (['learn' => 2, 'select' => 4, 'final' => 3] as $split => $n) {
            for ($i = 0; $i < $n; $i++) {
                $e->addCase('helper', $split, "secret {$split} question number {$i}", [['type' => 'contains', 'value' => 'yes']]);
            }
        }

        return $e;
    }

    public function test_the_whole_loop_and_the_meta_agent_sees_only_learn_cases(): void
    {
        $e = $this->agent();
        $this->assertSame(0, $e->evaluate('helper', 'v1')['pending']);
        $this->model->seen = [];
        $e->propose('helper');
        $sent = json_encode($this->model->seen);
        $this->assertStringContainsString('secret learn', $sent);
        $this->assertStringNotContainsString('secret select', $sent);
        $this->assertStringNotContainsString('secret final', $sent);

        $this->assertSame('v1', $e->view('helper')['active'], 'proposing must not change what runs');
        $e->evaluate('helper', 'v2');
        $this->assertTrue($e->approve('helper', 'v2')['approved']);
        $this->assertSame(['version' => 'v2', 'output' => 'yes'], $e->run('helper', 'hi'));
        $this->assertStringContainsString('ALWAYS-YES', ActiveRules::apply($this->dir, 'k12', 1, 'helper', 'BASE'));

        $e->rollback('helper', 'v1');
        $this->assertSame('BASE', ActiveRules::apply($this->dir, 'k12', 1, 'helper', 'BASE'));
        $this->assertCount(2, $e->view('helper')['history']);
    }

    public function test_a_version_that_is_not_better_cannot_be_approved(): void
    {
        $e = $this->agent();
        $e->evaluate('helper', 'v1');
        $e->addVersion('helper', 'be polite');
        $e->evaluate('helper', 'v2');
        $this->expectException(RuntimeException::class);
        $e->approve('helper', 'v2');
    }

    public function test_an_outage_is_not_scored_and_one_tenant_cannot_see_another(): void
    {
        $e = $this->agent();
        $this->model->down = true;
        try {
            $e->evaluate('helper', 'v1');
            $this->fail('an outage must surface');
        } catch (RuntimeException) {
        }
        $this->assertNull($e->view('helper')['versions'][0]['scores']['select']);

        foreach ([[2, 'k12'], [1, 'enterprise_brain']] as [$institute, $product]) {
            $this->assertSame([], $this->engine($institute, $product)->agents());
        }
    }

    public function test_time_budget_leaves_work_pending(): void
    {
        $this->assertGreaterThan(0, $this->agent()->evaluate('helper', 'v1', 0)['pending']);
    }

    public function test_cases_cannot_be_repeated_across_splits(): void
    {
        $e = $this->agent();
        $this->expectException(InvalidArgumentException::class);
        $e->addCase('helper', 'final', 'secret learn question number 0', [['type' => 'contains', 'value' => 'yes']]);
    }

    public function test_the_cycle_stops_at_approval_and_reports_cost(): void
    {
        $e = $this->agent();
        $out = $e->cycle('helper');
        $this->assertSame('waiting_for_approval', $out['stage']);
        $this->assertSame('v1', $out['agent']['active']);
        $this->assertGreaterThan(0, $out['agent']['versions'][1]['scores']['select']['tokens']);
        $this->assertSame('waiting_for_approval', $e->cycle('helper')['stage']);
        $this->assertCount(2, $e->view('helper')['versions'], 'a waiting candidate is not proposed again');
    }

    public function test_real_requests_are_kept_per_organisation_and_capped(): void
    {
        $e = $this->agent();
        for ($i = 0; $i < RunLog::KEEP + 5; $i++) {
            RunLog::record($this->dir, 'k12', 1, 'helper', "request {$i}", ['a' => $i]);
        }
        $runs = $e->view('helper')['runs'];
        $this->assertCount(RunLog::KEEP, $runs);
        $this->assertSame('request 54', $runs[0]['input']);
        $this->assertSame([], RunLog::recent($this->dir, 'k12', 2, 'helper'));
    }

    public function test_list_checks_score_partly(): void
    {
        $checks = Scorer::validate([
            ['type' => 'list_has', 'path' => 'gaps', 'value' => ['SQL', 'Testing']],
            ['type' => 'list_only', 'path' => 'gaps', 'value' => ['SQL', 'Testing']],
        ]);
        $result = Scorer::score('{"gaps":["sql","Cooking"]}', $checks);
        $this->assertSame(0.5, $result['score']);
        $this->assertFalse($result['pass']);
    }
}
