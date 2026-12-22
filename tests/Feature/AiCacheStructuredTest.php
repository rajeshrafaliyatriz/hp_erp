<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\IngestionAnalyzer;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Support\StructuredAi;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The LLM response cache, input de-duplication, light-model routing and JSON repair around StructuredAi. Provider traffic is faked
 * (Http::fake + preventStrayRequests); nothing here reaches a real provider or database.
 */
class AiCacheStructuredTest extends TestCase
{
    private const PV = 'test-v1';

    /** @var list<array{url: string, body: array}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow();
        Http::preventStrayRequests();
        Schema::create('ai_api_keys', function ($t) {
            $t->bigIncrements('id');
            $t->string('account_email')->nullable();
            $t->string('api_type')->nullable();
            $t->string('ai_module')->nullable();
            $t->string('model')->nullable();
            $t->text('api_key');
            $t->string('api_limit')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_usage_events', function ($t) {
            $t->bigIncrements('id');
            foreach (['ai_module', 'provider', 'model', 'source', 'outcome', 'finish_reason', 'error', 'related_type'] as $c) {
                $t->string($c, 2000)->nullable();
            }
            foreach (['input_tokens', 'output_tokens', 'latency_ms', 'related_id', 'user_id'] as $c) {
                $t->integer($c)->nullable();
            }
            $t->decimal('estimated_cost_usd', 12, 6)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });
        $this->app->instance(\App\Domain\AI\Support\SchemaCache::class, new class extends \App\Domain\AI\Support\SchemaCache {
            public function hasTable(string $table): bool
            {
                return Schema::hasTable($table);
            }

            public function hasColumn(string $table, string $column): bool
            {
                return Schema::hasColumn($table, $column);
            }
        });
        config(['ai.provider.driver' => 'gemini', 'ai.provider.gemini.api_key' => null, 'ai.provider.gemini.extra_api_keys' => [],
            'signals.ai_attempts' => 2, 'signals.ai_cache.ttl_minutes' => 60, 'signals.ai_light_model' => '']);
        foreach ([1, 2] as $tenant) {
            DB::table('ai_api_keys')->insert(['api_type' => 'gemini', 'api_key' => 'AIzaKeyForTenant' . $tenant . 'AAAAAAAAAAAAAAAAAAAA', 'status' => 1, 'sub_institute_id' => $tenant, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function fake(string $text = '{"ok":true}', string $finish = 'STOP', int $in = 120, int $out = 30): void
    {
        $this->sent = [];
        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstance(Factory::class);
        Http::fake(function (Request $r) use ($text, $finish, $in, $out) {
            $this->sent[] = ['url' => $r->url(), 'body' => $r->data()];

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => $finish]],
                'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out]], 200);
        });
    }

    private function msgs(string $user = 'payload one', string $system = 'system prompt'): array
    {
        return [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]];
    }

    private function ask(int $tenant = 1, ?array $messages = null, string $pv = self::PV, string $task = StructuredAi::TASK_EXTRACT): array
    {
        return StructuredAi::scoped($task, $pv, fn () => app(StructuredAi::class)->json($tenant, $messages ?? $this->msgs(), 500));
    }

    public function test_identical_input_is_served_from_cache_with_no_second_request_and_no_invented_tokens(): void
    {
        $this->fake();
        $a = $this->ask();
        $b = $this->ask();
        $this->assertCount(1, $this->sent);
        $this->assertSame($a['data'], $b['data']);
        $this->assertSame([0, 0, 0], [$b['completion']->inputTokens, $b['completion']->outputTokens, $b['completion']->latencyMs]);
        $this->assertSame($a['completion']->model, $b['completion']->model);
        $this->assertSame(1, DB::table('ai_usage_events')->count(), 'a hit adds no usage row');
        $this->assertSame([120, 30], [(int) DB::table('ai_usage_events')->value('input_tokens'), (int) DB::table('ai_usage_events')->value('output_tokens')]);
    }

    public function test_hit_and_miss_counters_are_kept_per_run(): void
    {
        \App\Domain\Signals\Run\RunContext::set(77, 1);
        $this->fake();
        $this->ask();
        $this->ask();
        $this->ask();
        \App\Domain\Signals\Run\RunContext::clear();
        $this->assertSame(['hit' => 2, 'miss' => 1], StructuredAi::cacheStats(77));
    }

    public function test_changing_any_part_of_the_key_misses(): void
    {
        $this->fake();
        $this->ask();
        $this->ask(1, null, 'test-v2');                                   // prompt version
        $this->ask(1, $this->msgs('payload two'));                        // source content
        $this->ask(1, $this->msgs('payload one', 'other system prompt')); // system prompt / context
        $this->ask(2);                                                    // tenant
        $this->ask(1, null, 'test-v2');                                   // the earlier v2 answer is still reusable
        $this->assertCount(5, $this->sent);
        config(['signals.temperature' => 0.9]);
        $this->ask();                                                     // model option
        $this->assertCount(6, $this->sent);
    }

    public function test_a_different_model_misses(): void
    {
        $this->fake();
        $this->ask(1, null, self::PV, StructuredAi::TASK_LIGHT);
        config(['signals.ai_light_model' => 'gemini-lite-test']);
        $this->ask(1, null, self::PV, StructuredAi::TASK_LIGHT);
        $this->assertCount(2, $this->sent);
    }

    public function test_tenants_never_share_answers(): void
    {
        $this->fake();
        $this->ask(1);
        $this->ask(2);
        $this->assertCount(2, $this->sent);
        $this->assertSame(2, DB::table('ai_usage_events')->count());
    }

    public function test_a_provider_failure_is_not_cached(): void
    {
        config(['signals.ai_attempts' => 1]);
        $this->sent = [];
        Http::fake(function () {
            $this->sent[] = 'x';

            return Http::response(['error' => ['message' => 'boom']], 500);
        });
        try {
            $this->ask();
            $this->fail('expected a failure');
        } catch (\Throwable) {
        }
        $this->fake();
        $this->ask();
        $this->assertCount(1, $this->sent, 'the failed attempt left nothing behind');
        $this->ask();
        $this->assertCount(1, $this->sent);
    }

    public function test_truncated_or_invalid_or_empty_answers_are_not_cached(): void
    {
        config(['signals.ai_attempts' => 1]);
        $this->fake('{"ok":true}', 'MAX_TOKENS');
        $this->ask();
        $this->ask();
        $this->assertCount(2, $this->sent, 'a truncated answer is never reused');

        $this->fake('not json at all');
        foreach ([1, 2] as $_) {
            try {
                $this->ask();
            } catch (\Throwable) {
            }
        }
        $this->assertCount(2, $this->sent, 'invalid JSON is not cached (each call is a real attempt)');

        $this->fake('{}');
        $this->ask();
        $this->ask();
        $this->assertCount(2, $this->sent, 'an empty object is not cached');
    }

    public function test_cache_off_by_ttl_zero_and_by_missing_prompt_version(): void
    {
        $this->fake();
        config(['signals.ai_cache.ttl_minutes' => 0]);
        $this->ask();
        $this->ask();
        $this->assertCount(2, $this->sent);
        config(['signals.ai_cache.ttl_minutes' => 60]);
        $this->ask(1, null, '');
        $this->ask(1, null, '');
        $this->assertCount(4, $this->sent);
    }

    public function test_light_model_routing_is_off_by_default_and_never_touches_extraction(): void
    {
        $this->fake();
        $this->ask(1, $this->msgs('a'), self::PV, StructuredAi::TASK_LIGHT);
        $default = $this->sent[0]['url'];
        $this->assertStringNotContainsString('gemini-lite-test', $default);

        config(['signals.ai_light_model' => 'gemini-lite-test']);
        $this->ask(1, $this->msgs('b'), self::PV, StructuredAi::TASK_LIGHT);
        $this->ask(1, $this->msgs('c'), self::PV, StructuredAi::TASK_EXTRACT);
        $this->assertStringContainsString('gemini-lite-test', $this->sent[1]['url']);
        $this->assertStringNotContainsString('gemini-lite-test', $this->sent[2]['url']);
        $this->assertSame($default, $this->sent[2]['url'] === $default ? $default : $this->sent[2]['url'], 'extraction URL is the tenant model');
        $this->assertSame('gemini-lite-test', DB::table('ai_usage_events')->orderBy('id')->get()[1]->model, 'the model that really ran is metered');
    }

    public function test_a_rejected_light_model_falls_back_to_the_tenants_model(): void
    {
        config(['signals.ai_light_model' => 'gemini-lite-test']);
        $this->sent = [];
        Http::fake(function (Request $r) {
            $this->sent[] = $r->url();

            return str_contains($r->url(), 'gemini-lite-test')
                ? Http::response(['error' => ['message' => 'model not found']], 404)
                : Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"ok":1}']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]], 200);
        });
        $r = $this->ask(1, null, self::PV, StructuredAi::TASK_LIGHT);
        $this->assertSame(['ok' => 1], $r['data']);
        $this->assertCount(2, $this->sent);
        $this->assertStringNotContainsString('gemini-lite-test', $this->sent[1]);
    }

    public function test_malformed_but_recoverable_json_is_repaired_without_a_second_call(): void
    {
        $this->fake("Here is the result:\n```json\n{\"opportunities\": [{\"a\": 1,}, {\"b\": \"x}\"}],}\n```\nHope that helps.");
        $r = $this->ask();
        $this->assertCount(1, $this->sent);
        $this->assertSame(2, count($r['data']['opportunities']));
        $this->assertSame('x}', $r['data']['opportunities'][1]['b']);
    }

    public function test_a_truncated_answer_is_still_an_error_and_attempts_stay_bounded(): void
    {
        $this->fake('{"opportunities":[{"a":1},{"b":');
        try {
            $this->ask();
            $this->fail('expected invalid JSON');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not valid JSON', $e->getMessage());
        }
        $this->assertCount(2, $this->sent);
    }

    public function test_duplicate_source_texts_are_dropped_from_a_prompt_deterministically(): void
    {
        $text = 'The school board invited bids for a new school ERP and LMS across three campuses.';
        $s = [
            ['id' => 'S1', 'text' => $text, 'title' => 'A'],
            ['id' => 'S2', 'text' => "  " . strtoupper($text) . "\n", 'title' => 'B (syndicated copy)'],
            ['id' => 'S3', 'text' => 'A different long enough article about a principal appointment in Surat.', 'title' => 'C'],
            ['id' => 'S4', 'text' => 'short', 'title' => 'D'],
            ['id' => 'S5', 'text' => 'short', 'title' => 'E'],
        ];
        $out = StructuredAi::dedupeSources($s);
        $this->assertSame(['S1', 'S3', 'S4', 'S5'], array_column($out, 'id'));
        $this->assertSame($out, StructuredAi::dedupeSources($s));
    }

    public function test_repeated_ingestion_paragraphs_are_read_once_and_first_ref_is_kept(): void
    {
        $para = 'Footer: all rights reserved by the Example Education Trust, Surat, Gujarat, India.';
        $segments = [['ref' => 'p1', 'text' => 'Opening paragraph about the trust and its schools in Gujarat.'], ['ref' => 'p2', 'text' => $para],
            ['ref' => 'p3', 'text' => 'Second real paragraph about the new ERP tender.'], ['ref' => 'p4', 'text' => $para]];
        $source = new IngestionSource();
        $source->segments = json_encode($segments);
        $m = new \ReflectionMethod(IngestionAnalyzer::class, 'chunks');
        $m->setAccessible(true);
        [$chunks] = $m->invoke(new IngestionAnalyzer(app(StructuredAi::class)), $source);
        $refs = array_column($chunks[0], 'ref');
        $this->assertSame(['p1', 'p2', 'p3'], $refs);
    }

    public function test_measured_calls_made_versus_avoided_on_a_fixed_fixture(): void
    {
        $this->fake();
        // 12 requests: 4 distinct payloads x 3 repeats (e.g. a re-run, a retried chunk, a repeated follow-up), all one tenant.
        for ($rep = 0; $rep < 3; $rep++) {
            foreach (['a', 'b', 'c', 'd'] as $p) {
                $this->ask(1, $this->msgs($p));
            }
        }
        $made = count($this->sent);
        fwrite(STDERR, "\n[LlmEfficiency] fixture: 12 requests, provider calls made={$made}, avoided=" . (12 - $made) . "\n");
        $this->assertSame(4, $made);
        $this->assertSame(4, DB::table('ai_usage_events')->count());
    }
}
