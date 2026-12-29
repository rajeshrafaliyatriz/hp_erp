<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Configuration\ModuleDeepSeekModel;
use App\Domain\AI\Support\AiModelClient;
use App\Services\DeepSeekService;
use RuntimeException;

/**
 * The one place the G2G agent builders ask a model for a JSON answer.
 *
 * Provider is chosen by config('ai.agent_builder_provider') (env G2G_AGENT_AI):
 * "gemini" (default) goes through the provider-agnostic AiModelClient with the
 * installation's own Gemini key; "deepseek" keeps the older metered DeepSeek client.
 * Nothing here reads or prints a key.
 */
class G2gAgentAi
{
    /** @var array<int,array{provider:string,model:?string,ms?:int}> every model call made since resetTrace(), so a run can say which model worked */
    public static array $trace = [];

    public static function resetTrace(): void
    {
        self::$trace = [];
    }

    /**
     * @param  array<int,array{role:string,content:string}>  $messages
     * @param  array{module:string,related_type:string,deepseek_tables?:list<string>}  $meta
     * @return array<string,mixed>
     */
    public function json(array $messages, int $inst, int $userId, array $meta): array
    {
        $primary = strtolower((string) config('ai.agent_builder_provider', 'gemini'));
        $primary = $primary === 'deepseek' ? 'deepseek' : 'gemini';
        $other = $primary === 'gemini' ? 'deepseek' : 'gemini';

        try {
            return $this->viaProvider($primary, $messages, $inst, $userId, $meta);
        } catch (\Throwable $e) {
            // Only a provider-level problem (quota, balance, key, outage) switches provider;
            // a bad answer or a truncated course is not fixed by asking someone else.
            $providerProblem = preg_match(self::PROVIDER_PROBLEM, $e->getMessage()) === 1;
            if (! $providerProblem || ! (bool) config('ai.agent_builder_failover', true) || ! $this->configured($other)) {
                throw $e;
            }

            self::$trace[] = ['provider' => $primary, 'model' => null, 'failed' => mb_substr($e->getMessage(), 0, 160)];

            try {
                return $this->viaProvider($other, $messages, $inst, $userId, $meta);
            } catch (\Throwable $second) {
                throw new RuntimeException(
                    'Both AI providers failed. '.ucfirst($primary).': '.mb_substr($e->getMessage(), 0, 160)
                    .' | '.ucfirst($other).': '.mb_substr($second->getMessage(), 0, 160),
                    0,
                    $second
                );
            }
        }
    }

    private const PROVIDER_PROBLEM = '/\b(?:429|503|402|401|403)\b|quota|rate.?limit|timed? ?out|timeout|unavailable|overloaded|insufficient|balance|billing|credit|api.?key|permission denied|refused the request|not configured/i';

    /** @return list<string> the configured model first, then the others to fall back to */
    private function geminiModels(): array
    {
        $first = (string) config('ai.agent_builder_model', 'gemini-3.1-flash-lite');
        $more = array_map('trim', explode(',', (string) config('ai.agent_builder_models', 'gemini-3.5-flash-lite,gemini-flash-lite-latest,gemini-flash-latest')));

        return array_values(array_unique(array_filter(array_merge([$first], $more))));
    }

    private function configured(string $provider): bool
    {
        try {
            if ($provider === 'deepseek') {
                return app(DeepSeekService::class)->isConfigured();
            }

            // Gemini keys may live in the env or in ai_api_keys; a missing one fails with its own clear reason.
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<int,array{role:string,content:string}>  $messages
     * @param  array{module:string,related_type:string,deepseek_tables?:list<string>}  $meta
     * @return array<string,mixed>
     */
    private function viaProvider(string $provider, array $messages, int $inst, int $userId, array $meta): array
    {
        // Gemini's free allowance is counted per model: when one model is used up, another one still works. Try them in turn, and
        // remember a used-up model for a while so the next request does not wait for it again.
        if ($provider === 'gemini' && ! isset($meta['gemini_model'])) {
            $last = null;
            foreach ($this->geminiModels() as $model) {
                if (\Illuminate\Support\Facades\Cache::has('g2g_ai_dead:' . $model)) {
                    continue;
                }
                try {
                    return $this->viaProvider('gemini', $messages, $inst, $userId, $meta + ['gemini_model' => $model]);
                } catch (\Throwable $e) {
                    if (preg_match(self::PROVIDER_PROBLEM, $e->getMessage()) !== 1) {
                        throw $e;
                    }
                    $last = $e;
                    self::$trace[] = ['provider' => 'gemini', 'model' => $model, 'failed' => mb_substr($e->getMessage(), 0, 160)];
                    if (preg_match('/429|quota|rate.?limit|exhausted|no longer available|HTTP 404/i', $e->getMessage()) === 1) {
                        \Illuminate\Support\Facades\Cache::put('g2g_ai_dead:' . $model, true, now()->addMinutes(30));
                    }
                }
            }

            throw $last ?? new RuntimeException('Every Gemini model is used up for now (quota). Try again later.');
        }

        if ($provider === 'deepseek') {
            $ai = app(DeepSeekService::class);
            if (! $ai->isConfigured()) {
                throw new RuntimeException('The AI is not configured (DEEPSEEK_API_KEY is not set).');
            }

            self::$trace[] = ['provider' => 'deepseek', 'model' => null];

            return $ai->chatJson($messages, [
                'meter' => ['module' => $meta['module'], 'institute' => $inst, 'related_type' => $meta['related_type'], 'user_id' => $userId],
                'model' => app(ModuleDeepSeekModel::class)->modelFor($meta['module'], $inst, $meta['deepseek_tables'] ?? []),
                // The service default (4000) cuts a module of lessons off half way.
                'max_tokens' => 8000,
            ]);
        }

        // 'agent_builder' is not a registered module, so the call resolves to the configured default driver.
        $call = fn () => app(AiModelClient::class)->complete('agent_builder', $messages, [
            'json' => true,
            'max_tokens' => 8000,
            'temperature' => 0.2,
            'thinking_budget' => 0,
            // gemini-3.6-flash hung past the 60s request limit in testing; the lite model answers in seconds.
            'model' => (string) ($meta['gemini_model'] ?? config('ai.agent_builder_model', 'gemini-3.1-flash-lite')),
            'model_provider' => 'gemini',
            // Stay under the 60s PHP request limit of the local dev server.
            'timeout' => 40,
            'related_type' => $meta['related_type'],
            'user_id' => $userId,
        ], $inst);

        // One slow answer must not lose the whole course: a timed-out or briefly unavailable call is tried once more.
        try {
            $done = $call();
        } catch (\Throwable $e) {
            if (! preg_match('/timed out|cURL error 28|503|overloaded|unavailable/i', $e->getMessage())) {
                throw $e;
            }
            $done = $call();
        }

        self::$trace[] = ['provider' => $done->provider, 'model' => $done->model, 'ms' => $done->latencyMs];

        if ($done->wasTruncated()) {
            throw new RuntimeException('The AI answer was cut off; ask for a smaller course (fewer modules or lessons) and try again.');
        }

        return self::decode($done->text);
    }

    /** @return array<string,mixed> */
    public static function decode(string $text): array
    {
        $t = trim($text);
        $t = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $t) ?? $t;
        $data = json_decode($t, true);
        if (! is_array($data)) {
            $a = strpos($t, '{');
            $b = strrpos($t, '}');
            $data = ($a !== false && $b !== false && $b > $a) ? json_decode(substr($t, $a, $b - $a + 1), true) : null;
        }
        if (! is_array($data)) {
            throw new RuntimeException('The AI did not return a readable answer. Please try again.');
        }

        return $data;
    }
}
