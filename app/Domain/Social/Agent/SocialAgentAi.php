<?php

namespace App\Domain\Social\Agent;

use App\Domain\AI\Support\AiModelClient;
use App\Domain\Signals\Support\StructuredAi;
use App\Exceptions\DeepSeekBudgetException;
use App\Exceptions\DeepSeekTruncatedException;
use App\Services\DeepSeekService;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * The social agent's one way to ask a model for a JSON answer.
 *
 * DeepSeek first (the metered client, with its balance floor); Gemini through the application's own model client when DeepSeek is out of money, cut the answer off, or has a
 * provider problem. It is a class of its own, not G2gAgentAi: that one chooses its first provider from G2G_AGENT_AI and its Gemini branch cannot work when the application's
 * default provider is DeepSeek. DeepSeek is never sent through AiModelClient (its catalogue still lists the retired deepseek-chat).
 *
 * Nothing here reads or prints a key.
 */
class SocialAgentAi
{
    /**
     * What a provider-level problem sounds like (quota, balance, key, outage, no connection). Such a problem is expected and is only logged by the provider's own code; any OTHER
     * failure of DeepSeek is reported as a fault, but it too goes to Gemini: the post must not depend on one provider. Only a bad answer (not JSON) does not.
     */
    private const PROVIDER_PROBLEM = '/\b(?:429|500|502|503|504|402|401|403)\b|quota|rate.?limit|timed? ?out|timeout|unavailable|overloaded|insufficient|balance|billing|credit|api.?key|permission denied|refused the request|not configured|cURL error|could not resolve|connection (?:refused|reset|failed)|empty completion|internal.?server.?error|server error|bad gateway|service unavailable|gateway time|internal_error/i';

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     * @return array{data: array<string, mixed>, provider: 'deepseek'|'gemini'}
     *
     * @throws AgentFailure llm_unavailable | llm_budget | llm_bad_json
     */
    public function json(array $messages, int $tenant, ?int $userId): array
    {
        $first = null;
        try {
            return ['data' => $this->viaDeepSeek($messages, $tenant, $userId), 'provider' => 'deepseek'];
        } catch (AgentFailure $e) {
            throw $e;
        } catch (DeepSeekBudgetException $e) {
            $first = new AgentFailure('llm_budget', 'The writing service has run out of credit, so the agent could not write the post.', $e);
        } catch (DeepSeekTruncatedException $e) {
            $first = new AgentFailure('llm_bad_json', 'The agent could not finish writing the post.', $e);
        } catch (Throwable $e) {
            if ($this->isBadJson($e)) {
                throw new AgentFailure('llm_bad_json', 'The agent wrote something it could not use.', $e);
            }
            if (preg_match(self::PROVIDER_PROBLEM, $e->getMessage()) !== 1 && ! $e instanceof ConnectionException) {
                report($e);   // not a provider problem: a fault worth looking at, but the post is still written by the other provider
            }
            $first = new AgentFailure('llm_unavailable', 'The writing service could not be reached. Please try again in a minute.', $e);
        }

        try {
            return ['data' => $this->viaGemini($messages, $tenant, $userId), 'provider' => 'gemini'];
        } catch (AgentFailure $e) {
            throw $e;
        } catch (Throwable $second) {
            if ($this->isBadJson($second)) {
                throw new AgentFailure('llm_bad_json', 'The agent wrote something it could not use.', $second);
            }
            // Both services failed: say the first reason when it was about money, otherwise the plain "not reachable".
            throw $first->errorCode === 'llm_budget'
                ? new AgentFailure('llm_budget', 'The writing service has run out of credit and the backup could not be reached either. Please try again later.', $second)
                : new AgentFailure('llm_unavailable', 'The writing service could not be reached. Please try again in a minute.', $second);
        }
    }

    /** @return array<string, mixed> */
    private function viaDeepSeek(array $messages, int $tenant, ?int $userId): array
    {
        $ai = app(DeepSeekService::class);
        if (! $ai->isConfigured()) {
            throw new \RuntimeException('DeepSeek is not configured.');
        }

        return $ai->chatJson($messages, [
            'json' => true,
            'max_tokens' => (int) config('social_agent.llm.max_tokens', 1500),
            'temperature' => (float) config('social_agent.llm.temperature', 0.7),
            // Without this deepseek-flash spends the whole budget thinking and the JSON is cut off (found by the dev smoke: finish_reason=length at 900 tokens).
            'disable_thinking' => (bool) config('ai.provider.deepseek.disable_thinking', true),
            'meter' => ['module' => 'social_agent', 'institute' => $tenant, 'user_id' => $userId],
        ]);
    }

    /** @return array<string, mixed> */
    private function viaGemini(array $messages, int $tenant, ?int $userId): array
    {
        // The module key 'social_agent' is not a registered AI module, so the call goes to the application's default provider; Gemini is forced for this one call only.
        $before = config('ai.provider.driver');
        config(['ai.provider.driver' => 'gemini']);
        try {
            $done = app(AiModelClient::class)->complete('social_agent', $messages, [
                'json' => true,
                'model_provider' => 'gemini',
                'thinking_budget' => 0,
                'max_tokens' => (int) config('social_agent.llm.max_tokens', 900),
                'temperature' => (float) config('social_agent.llm.temperature', 0.7),
                'user_id' => $userId,
            ], $tenant);
        } finally {
            config(['ai.provider.driver' => $before]);
        }
        if ($done->wasTruncated()) {
            throw new AgentFailure('llm_bad_json', 'The agent could not finish writing the post.');
        }
        $data = StructuredAi::repairJson((string) $done->text);
        if ($data === null) {
            throw new \RuntimeException('The answer could not be parsed as JSON.');
        }

        return $data;
    }

    private function isBadJson(Throwable $e): bool
    {
        return preg_match('/could not be parsed|not (?:valid|readable)|unparsable|invalid json/i', $e->getMessage()) === 1;
    }
}
