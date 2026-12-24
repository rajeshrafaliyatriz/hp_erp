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
        $provider = strtolower((string) config('ai.agent_builder_provider', 'gemini'));

        if ($provider === 'deepseek') {
            $ai = app(DeepSeekService::class);
            if (! $ai->isConfigured()) {
                throw new RuntimeException('The AI is not configured (DEEPSEEK_API_KEY is not set).');
            }

            self::$trace[] = ['provider' => 'deepseek', 'model' => null];

            return $ai->chatJson($messages, [
                'meter' => ['module' => $meta['module'], 'institute' => $inst, 'related_type' => $meta['related_type'], 'user_id' => $userId],
                'model' => app(ModuleDeepSeekModel::class)->modelFor($meta['module'], $inst, $meta['deepseek_tables'] ?? []),
            ]);
        }

        // 'agent_builder' is not a registered module, so the call resolves to the configured default driver.
        $call = fn () => app(AiModelClient::class)->complete('agent_builder', $messages, [
            'json' => true,
            'max_tokens' => 8000,
            'temperature' => 0.2,
            'thinking_budget' => 0,
            // gemini-3.6-flash hung past the 60s request limit in testing; the lite model answers in seconds.
            'model' => (string) config('ai.agent_builder_model', 'gemini-3.1-flash-lite'),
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
