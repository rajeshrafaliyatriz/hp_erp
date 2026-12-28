<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gAgentAi;
use App\Services\DeepSeekService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class G2gAgentAiFailoverTest extends TestCase
{
    private function fakeDeepSeek(bool $ok, string $msg = ''): void
    {
        $this->app->instance(DeepSeekService::class, new class($ok, $msg) extends DeepSeekService {
            public function __construct(private bool $ok, private string $msg) {}
            public function isConfigured(): bool { return true; }
            public function chatJson(array $m, array $o = []): array
            {
                if (! $this->ok) { throw new \RuntimeException($this->msg); }
                return ['from' => 'deepseek'];
            }
        });
    }

    private const META = ['module' => 'x', 'related_type' => 'x'];

    public function test_deepseek_primary_out_of_balance_falls_to_gemini_error_is_reported_with_both(): void
    {
        config(['ai.agent_builder_provider' => 'deepseek']);
        Http::fake(['*' => Http::response(['error' => ['message' => 'quota exceeded']], 429)]);
        $this->fakeDeepSeek(false, 'DeepSeek refused the request (HTTP 402: Insufficient Balance)');
        try {
            (new G2gAgentAi)->json([['role' => 'user', 'content' => 'hi']], 1, 1, self::META);
            $this->fail('expected failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Both AI providers failed', $e->getMessage());
            $this->assertStringContainsString('402', $e->getMessage());
        }
    }

    public function test_a_non_provider_error_does_not_switch_provider(): void
    {
        config(['ai.agent_builder_provider' => 'deepseek']);
        $this->fakeDeepSeek(false, 'The AI did not return a readable answer.');
        $this->expectExceptionMessage('readable answer');
        (new G2gAgentAi)->json([['role' => 'user', 'content' => 'hi']], 1, 1, self::META);
    }

    public function test_failover_can_be_switched_off(): void
    {
        config(['ai.agent_builder_provider' => 'deepseek', 'ai.agent_builder_failover' => false]);
        $this->fakeDeepSeek(false, 'HTTP 402 Insufficient Balance');
        $this->expectExceptionMessage('402');
        (new G2gAgentAi)->json([['role' => 'user', 'content' => 'hi']], 1, 1, self::META);
    }

    public function test_a_used_up_gemini_model_falls_to_the_next_gemini_model_before_any_other_provider(): void
    {
        config(['ai.agent_builder_provider' => 'gemini', 'ai.agent_builder_model' => 'gem-a', 'ai.agent_builder_models' => 'gem-b']);
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake([
            '*gem-a*' => Http::response(['error' => ['message' => 'quota exceeded']], 429),
            '*gem-b*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"ok":true}']]]]]], 200),
        ]);
        $this->fakeDeepSeek(false, 'must not be reached');

        $out = (new G2gAgentAi)->json([['role' => 'user', 'content' => 'hi']], 1, 1, self::META);

        $this->assertSame(['ok' => true], $out);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has('g2g_ai_dead:gem-a'), 'the used-up model is skipped for a while');
    }
}
