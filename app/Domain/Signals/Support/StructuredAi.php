<?php

namespace App\Domain\Signals\Support;

use App\Domain\AI\Support\AiCompletion;
use App\Domain\AI\Support\AiCredentialsExhaustedException;
use App\Domain\AI\Support\AiModelClient;
use App\Domain\AI\Support\AiNotConfiguredException;
use App\Domain\AI\Support\AiQuotaExceededException;
use App\Domain\Signals\Run\RunBudget;
use App\Domain\Signals\Run\RunBudgetExceeded;
use App\Domain\Signals\Run\RunContext;
use App\Domain\AI\Configuration\AiConfigurationResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One place that asks the configured AI provider for a JSON object and returns it
 * decoded. Shared by the company-opportunity researcher and the ingestion analyser.
 *
 * It reuses AiModelClient, so provider, model, key and metering all come from the
 * existing AI Providers configuration under the module named in config('signals.ai_module').
 * Nothing here chooses or switches providers.
 */
class StructuredAi
{
    private static string $scopeTask = self::TASK_EXTRACT;

    private static string $scopeVersion = '';

    /**
     * Run $fn so that every json() call inside it is of $task and cached under $promptVersion (empty = not cached). Restores the previous
     * scope afterwards, also on an exception. A call outside any scope is an extraction call and is never cached.
     *
     * @template T
     * @param  callable(): T  $fn
     * @return T
     */
    public static function scoped(string $task, string $promptVersion, callable $fn): mixed
    {
        [$t, $v] = [self::$scopeTask, self::$scopeVersion];
        self::$scopeTask = $task;
        self::$scopeVersion = $promptVersion;
        try {
            return $fn();
        } finally {
            [self::$scopeTask, self::$scopeVersion] = [$t, $v];
        }
    }

    /** Extraction / qualification: always the tenant's configured model. */
    public const TASK_EXTRACT = 'extract';

    /** Cosmetic or low-stakes (card rewrite, query expansion): may use signals.ai_light_model when configured. */
    public const TASK_LIGHT = 'light';

    public function __construct(private readonly AiModelClient $client)
    {
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     * @return array{data: array<string, mixed>, completion: AiCompletion}
     */
<<<<<<< HEAD
    public function json(int $tenantId, array $messages, ?int $maxTokens = null): array
=======
    /**
     * @param  (callable(): void)|null  $beforeAttempt  called before every provider attempt, so a caller that tracks liveness (a connector
     *                                                  sync) records progress between the up-to-90 s attempts. It runs outside the retry
     *                                                  handling: if it throws (the caller's sync was closed), that propagates unchanged.
     */
    /**
     * The task and prompt version of the call come from the surrounding StructuredAi::scoped() (default: extraction, no cache), so the
     * signature stays the one every subclass and test double already has.
     */
    public function json(int $tenantId, array $messages, ?int $maxTokens = null, ?callable $beforeAttempt = null): array
>>>>>>> f3f66af33c1bdccb1e787eeda19eaefac86bfc78
    {
        $task = self::$scopeTask;
        $promptVersion = self::$scopeVersion;
        $attempts = max(1, (int) config('signals.ai_attempts', 2));
        $last = null;
        $moduleKey = app(SignalsAiModule::class)->key($tenantId);
        $light = $task === self::TASK_LIGHT ? trim((string) config('signals.ai_light_model', '')) : '';
        $maxTok = $maxTokens ?? (int) config('signals.max_output_tokens');

        $cacheKey = $this->cacheKey($tenantId, $moduleKey, $messages, $maxTok, $task, $promptVersion, $light);
        if ($cacheKey !== null) {
            $hit = $this->cacheGet($cacheKey);
            if ($hit !== null) {
                $this->count('hit', $tenantId, $task);

                return $hit;
            }
            $this->count('miss', $tenantId, $task);
        }

        for ($i = 1; $i <= $attempts; $i++) {
            try {
                // A verification run has a hard ceiling on AI requests (retries included). Off otherwise.
                if (! RunBudget::take(RunBudget::AI)) {
                    throw new RunBudgetExceeded(RunBudget::AI);
                }
                $completion = $this->client->complete(
                    $moduleKey,
                    $messages,
                    ['json' => true, 'temperature' => (float) config('signals.temperature'), 'max_tokens' => $maxTok, 'thinking_budget' => config('signals.thinking_budget'),
                        'timeout' => (int) config('signals.ai_timeout', 90)] + ($light !== '' ? ['model' => $light] : []) + $this->attribution($tenantId),
                    $tenantId,
                );

                $data = $this->decode($completion->text);
                $result = ['data' => $data, 'completion' => $completion];
                // Only a complete, valid, non-empty answer is stored: never a failure, a truncation, a refusal or invalid JSON (those threw above).
                if ($cacheKey !== null && $data !== [] && $this->cacheable($completion)) {
                    $this->cachePut($cacheKey, $completion, $data);
                }

                return $result;
            } catch (AiNotConfiguredException|AiQuotaExceededException|AiCredentialsExhaustedException|RunBudgetExceeded $e) {
                throw $e; // retrying cannot fix configuration, a quota, or a fully cooled-down pool
            } catch (\Throwable $e) {
                $last = $e;
                // A cheaper model that the provider rejects (wrong name, not enabled) must not cost the call: the next attempt uses the
                // tenant's own model. Only when the provider answered with an error; bad JSON from the light model also escalates.
                if ($light !== '') {
                    $light = '';
                    $cacheKey = $cacheKey === null ? null : $this->cacheKey($tenantId, $moduleKey, $messages, $maxTok, $task, $promptVersion, '');
                }
                // A request that timed out is not tried again: it would only double the wait for the same likely result. (An answer that was not
                // valid JSON, or a one-off provider error, still gets its second attempt.)
                if ($this->isTimeout($e)) {
                    throw $e;
                }
                if ($i < $attempts) {
                    usleep(1_500_000);
                }
            }
        }

        throw $last;
    }

    /**
     * Which research run this call is part of, in the keys AiModelClient forwards to ai_usage_events (`related_type`, `related_id`; the nested
     * `meter` option belongs to DeepSeekService and is not read there). Nothing when no run is active, or when the active run belongs to another
     * organisation: that call is not the run's, and its row would be filed under an organisation whose cost never includes it.
     *
     * @return array<string, mixed>
     */
    private function attribution(int $tenantId): array
    {
        $run = RunContext::current();
        if ($run === null || $run['tenant_id'] !== $tenantId) {
            return [];
        }

        return ['related_type' => RunContext::RELATED_TYPE, 'related_id' => $run['run_id']];
    }

    private function isTimeout(\Throwable $e): bool
    {
        return $e instanceof \Illuminate\Http\Client\ConnectionException
            || str_contains(strtolower($e->getMessage()), 'timed out')
            || str_contains(strtolower($e->getMessage()), 'curl error 28');
    }

    /**
     * Valid JSON from the answer text without a second paid call: the plain text, then the code-fenced text, then the first balanced
     * object/array found inside surrounding prose, each also with trailing commas removed. All deterministic. A truncated answer (cut off
     * mid-object) has no balanced object and is still an error, so the bounded retry handles it as before.
     *
     * @return array<string, mixed>
     */
    private function decode(string $text): array
    {
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text)) ?? $text;
        $decoded = json_decode($text, true);

        if (! is_array($decoded)) {
            $decoded = self::repairJson($text);
        }
        if (! is_array($decoded)) {
            throw new \RuntimeException('AI response was not valid JSON.');
        }

        return $decoded;
    }

    /** @return array<mixed>|null */
    public static function repairJson(string $text): ?array
    {
        $candidates = [$text];
        $start = strcspn($text, '{[');
        if ($start < strlen($text)) {
            $balanced = self::balancedFrom($text, $start);
            if ($balanced !== null) {
                $candidates[] = $balanced;
            }
        }
        foreach ($candidates as $c) {
            $noTrailing = preg_replace('/,(\s*[}\]])/', '$1', $c) ?? $c;   // a trailing comma is the commonest model slip
            foreach ([$c, $noTrailing] as $try) {
                $d = json_decode($try, true);
                if (is_array($d)) {
                    return $d;
                }
            }
        }

        return null;
    }

    private static function balancedFrom(string $text, int $start): ?string
    {
        $depth = 0;
        $inString = false;
        $len = strlen($text);
        for ($i = $start; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inString) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === '"') {
                    $inString = false;
                }
            } elseif ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{' || $ch === '[') {
                $depth++;
            } elseif ($ch === '}' || $ch === ']') {
                if (--$depth === 0) {
                    return substr($text, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }

    // ---- response cache ---------------------------------------------------------------------------------------------------------------------

    private function ttlSeconds(): int
    {
        return max(0, (int) config('signals.ai_cache.ttl_minutes', 60)) * 60;
    }

    /** A complete answer: finished normally, not cut off, not a safety/content refusal. */
    private function cacheable(AiCompletion $c): bool
    {
        if ($c->wasTruncated()) {
            return false;
        }
        $reason = strtolower((string) $c->finishReason);

        return $reason === '' || in_array($reason, ['stop', 'end_turn', 'stop_sequence', 'finish_reason_stop'], true);
    }

    /**
     * Null when caching is off for this call (ttl 0, no prompt version, or the configuration cannot be resolved). Every input that can change the
     * answer is in the hash: tenant, task, prompt version, provider, effective model, token ceiling, temperature, json/thinking options, and the
     * full message text (system prompt and payload, line endings normalised). The credential is deliberately not part of it.
     */
    private function cacheKey(int $tenantId, string $moduleKey, array $messages, int $maxTokens, string $task, string $promptVersion, string $lightModel): ?string
    {
        if ($promptVersion === '' || $this->ttlSeconds() === 0) {
            return null;
        }
        try {
            $cfg = app(AiConfigurationResolver::class)->resolve($moduleKey, $tenantId);
        } catch (\Throwable) {
            return null;
        }
        $norm = array_map(fn ($m) => ['r' => (string) ($m['role'] ?? ''), 'c' => str_replace("\r\n", "\n", trim((string) ($m['content'] ?? '')))], $messages);
        $material = json_encode([
            'tenant' => $tenantId, 'task' => $task, 'pv' => $promptVersion, 'module' => $moduleKey,
            'provider' => $cfg->provider, 'model' => $lightModel !== '' ? $lightModel : $cfg->model, 'ceiling' => $cfg->maxOutputTokens,
            'max_tokens' => $maxTokens, 'temperature' => (float) config('signals.temperature'), 'json' => true,
            'thinking' => config('signals.thinking_budget'), 'messages' => $norm,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return 'signals:ai_cache:' . $tenantId . ':' . hash('sha256', (string) $material);
    }

    /** @return array{data: array<string, mixed>, completion: AiCompletion}|null */
    private function cacheGet(string $key): ?array
    {
        try {
            $hit = Cache::get($key);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($hit) || ! is_array($hit['data'] ?? null)) {
            return null;
        }
        // A hit used no provider, so it carries no tokens, no latency and no cost: nothing is invented.
        $completion = new AiCompletion(
            text: (string) json_encode($hit['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            provider: (string) ($hit['provider'] ?? ''), model: $hit['model'] ?? null,
            inputTokens: 0, outputTokens: 0, latencyMs: 0, finishReason: $hit['finish_reason'] ?? null,
        );

        return ['data' => $hit['data'], 'completion' => $completion];
    }

    private function cachePut(string $key, AiCompletion $c, array $data): void
    {
        try {
            Cache::put($key, ['data' => $data, 'provider' => $c->provider, 'model' => $c->model, 'finish_reason' => $c->finishReason], $this->ttlSeconds());
        } catch (\Throwable) {
            // a cache outage must never fail a call that already succeeded
        }
    }

    /**
     * Hit/miss counters. ai_usage_events has no cache outcome and the meter must not be given invented rows, so these live in the cache store:
     * per organisation and day, and per research run when a run is active. Read them with cacheStats().
     */
    private function count(string $what, int $tenantId, string $task): void
    {
        $keys = ['signals:ai_cache_stats:' . $tenantId . ':' . now()->format('Ymd') . ':' . $what . ':' . $task];
        $run = RunContext::current();
        if ($run !== null && $run['tenant_id'] === $tenantId) {
            $keys[] = 'signals:ai_cache_stats:run:' . $run['run_id'] . ':' . $what;
        }
        try {
            foreach ($keys as $k) {
                Cache::add($k, 0, 172800);
                Cache::increment($k);
            }
        } catch (\Throwable) {
        }
        if ($what === 'hit') {
            Log::info('signals.ai_cache_hit', ['tenant' => $tenantId, 'task' => $task]);
        }
    }

    /** @return array{hit: int, miss: int} for a research run */
    public static function cacheStats(int $runId): array
    {
        return [
            'hit' => (int) Cache::get('signals:ai_cache_stats:run:' . $runId . ':hit', 0),
            'miss' => (int) Cache::get('signals:ai_cache_stats:run:' . $runId . ':miss', 0),
        ];
    }

    /**
     * Source rows with the same text as an earlier row, as the model would see it (after trimming to $chars), are dropped from a prompt: the model
     * would read the same words twice. Order is kept, the first row wins, rows with no text are never merged, and nothing else is touched. The
     * caller keeps its full list for validation, so a dropped row can never be cited yet remains known.
     *
     * @param  list<array<string, mixed>>  $sources
     * @return list<array<string, mixed>>
     */
    public static function dedupeSources(array $sources, int $defaultChars = 2500): array
    {
        $seen = [];
        $out = [];
        foreach ($sources as $s) {
            $text = self::normalise(mb_substr((string) ($s['text'] ?? ''), 0, (int) ($s['prompt_chars'] ?? $defaultChars)));
            if (mb_strlen($text) >= 40) {
                $h = hash('sha1', $text);
                if (isset($seen[$h])) {
                    continue;
                }
                $seen[$h] = true;
            }
            $out[] = $s;
        }

        return $out;
    }

    /** Lower-cased, whitespace-collapsed, quote/dash-normalised text for verbatim checks. */
    public static function normalise(string $text): string
    {
        $text = mb_strtolower($text);
        $text = strtr($text, ["\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2013}" => '-', "\u{2014}" => '-', "\u{00A0}" => ' ']);

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
