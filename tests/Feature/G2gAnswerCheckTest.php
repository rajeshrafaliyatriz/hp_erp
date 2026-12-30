<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gAnswerCheck;
use App\Domain\AI\ModuleAutomation\G2gInternalApi;
use App\Domain\AI\ModuleAutomation\G2gTaskAgent;
use App\Domain\AI\ModuleAutomation\G2gToolCatalogue;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** The checker, the person's verdict and the reported cost, with scripted models and a temp folder only. */
class G2gAnswerCheckTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $this->root = sys_get_temp_dir() . '/g2g_check_' . bin2hex(random_bytes(4));
        config(['ai.improvement.directory' => $this->root . '/improvement']);
    }

    private function scope(): AiRequestScope
    {
        return new AiRequestScope(5, 'admin', 1, [1], null, null, true, false);
    }

    private function agent(array $replies, array $verdicts, ?array &$seen = null): G2gTaskAgent
    {
        $seen = [];

        return new G2gTaskAgent(new G2gToolCatalogue(), new G2gInternalApi(), $this->root, function ($m) use (&$replies, &$seen) {
            $seen[] = json_encode($m);

            return array_shift($replies) ?? throw new RuntimeException('no more scripted replies');
        }, checker: new G2gAnswerCheck(function () use (&$verdicts) {
            return array_shift($verdicts) ?? throw new RuntimeException('no more scripted verdicts');
        }));
    }

    /** A run that already has its tools, so the script starts at the first turn. */
    private function started(G2gTaskAgent $agent, string $requirement): string
    {
        $id = $agent->start($requirement, $this->scope())['id'];
        $file = $this->root . "/1/{$id}.json";
        file_put_contents($file, json_encode(['chosen' => true] + json_decode((string) file_get_contents($file), true)));

        return $id;
    }

    public function test_a_faulty_answer_is_redone_once_and_cost_is_reported(): void
    {
        $agent = $this->agent(
            [['action' => 'finish', 'answer' => 'half'], ['action' => 'finish', 'answer' => 'whole']],
            [['ok' => false, 'problems' => ['The second part is missing.']], ['ok' => false, 'problems' => ['Still thin.']]],
            $seen,
        );
        $run = $agent->advance($this->started($agent, 'count and list'), $this->scope(), 't');

        $this->assertSame('done', $run['status']);
        $this->assertSame('whole', $run['answer']);
        $this->assertStringContainsString('The second part is missing.', $seen[1]);
        $this->assertSame(['Still thin.'], $run['check']['problems'], 'the remaining doubt is shown, not hidden');
        $this->assertSame(4, $run['usage']['ai_calls']);
        $this->assertGreaterThan(0, $run['usage']['about_tokens']);
    }

    public function test_wrong_sends_it_back_and_the_correction_reaches_the_next_task(): void
    {
        $ok = ['ok' => true, 'problems' => []];
        $agent = $this->agent(
            [['action' => 'finish', 'answer' => 'first'], ['action' => 'finish', 'answer' => 'fixed'], ['action' => 'finish', 'answer' => 'other']],
            [$ok, $ok, $ok],
            $seen,
        );
        $id = $this->started($agent, 'count items');
        $agent->advance($id, $this->scope(), 't');

        $this->assertSame('working', $agent->feedback($id, false, 'Count only active ones', $this->scope())['status']);
        $this->assertSame('fixed', $agent->advance($id, $this->scope(), 't')['answer']);
        $agent->advance($this->started($agent, 'count people'), $this->scope(), 't');
        $this->assertStringContainsString('Count only active ones', $seen[2]);
    }
}
