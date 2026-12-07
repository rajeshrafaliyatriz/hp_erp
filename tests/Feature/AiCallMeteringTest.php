<?php

namespace Tests\Feature;

use App\Domain\AI\Support\AiModelClient;
use App\Domain\AI\Support\AiProviderHttpException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * What the usage meter records for a call: a successful call keeps its reported tokens; a FAILED call keeps the tokens the provider itself reported
 * on the failure; a failure that reports none records zero (a number is never made up). Provider traffic is faked; no real quota is used.
 */
class AiCallMeteringTest extends TestCase
{
    private const KEY = 'AIzaSecretKeyMETERINGAAAAAAAAAAAAAAAA';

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
        config(['ai.provider.driver' => 'gemini', 'ai.provider.gemini.api_key' => null, 'ai.provider.gemini.extra_api_keys' => []]);
        DB::table('ai_api_keys')->insert(['api_type' => 'gemini', 'api_key' => self::KEY, 'status' => 1, 'sub_institute_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function callModel(): void
    {
        app(AiModelClient::class)->complete('analytics_ai', [['role' => 'user', 'content' => 'hi']], ['json' => true], 1);
    }

    private function lastEvent(): object
    {
        return DB::table('ai_usage_events')->orderByDesc('id')->firstOrFail();
    }

    public function test_a_successful_call_keeps_the_tokens_the_provider_reported(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"ok":true}']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 30]], 200)]);
        $this->callModel();
        $e = $this->lastEvent();
        $this->assertSame([120, 30], [(int) $e->input_tokens, (int) $e->output_tokens]);
        $this->assertSame('success', $e->outcome);
    }

    public function test_a_failed_call_keeps_the_tokens_the_provider_reported_on_the_failure(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Output blocked.'],
            'usageMetadata' => ['promptTokenCount' => 250, 'candidatesTokenCount' => 7]], 400)]);
        try {
            $this->callModel();
            $this->fail('expected a provider error');
        } catch (AiProviderHttpException $e) {
            $this->assertSame([250, 7], [$e->inputTokens, $e->outputTokens]);
        }
        $row = $this->lastEvent();
        $this->assertSame('failed', $row->outcome);
        $this->assertSame([250, 7], [(int) $row->input_tokens, (int) $row->output_tokens]);
    }

    public function test_a_failure_that_reports_no_usage_records_zero_and_invents_nothing(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Invalid JSON payload received.']], 400)]);
        try {
            $this->callModel();
            $this->fail('expected a provider error');
        } catch (AiProviderHttpException $e) {
            $this->assertNull($e->inputTokens);
            $this->assertNull($e->outputTokens);
        }
        $row = $this->lastEvent();
        $this->assertSame('failed', $row->outcome);
        $this->assertSame([0, 0], [(int) $row->input_tokens, (int) $row->output_tokens]);
    }

    public function test_a_non_numeric_usage_value_is_not_trusted(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'bad'], 'usageMetadata' => ['promptTokenCount' => 'many', 'candidatesTokenCount' => null]], 400)]);
        try {
            $this->callModel();
        } catch (AiProviderHttpException $e) {
            $this->assertNull($e->inputTokens);
            $this->assertNull($e->outputTokens);
        }
        $this->assertSame([0, 0], [(int) $this->lastEvent()->input_tokens, (int) $this->lastEvent()->output_tokens]);
    }
}
