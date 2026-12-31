<?php

namespace App\Services\Ai\Improvement;

use App\Domain\AI\Improvement\ModelCaller;
use App\Domain\AI\ModuleAutomation\G2gAgentAi;
use App\Domain\AI\Support\AiModelClient;

/** Same resolution, metering and default model as the G2G agent builders. */
final class G2gModelCaller implements ModelCaller
{
    public function complete(array $messages, bool $json, int $institute, int $userId): string
    {
        $model = (string) config('ai.agent_builder_model', 'gemini-3.1-flash-lite');
        try {
            $done = app(AiModelClient::class)->complete('agent_builder', $messages, [
            'json' => $json,
            'max_tokens' => 8000,
            'temperature' => 0.0,
            'thinking_budget' => 0,
            'model' => $model,
            'model_provider' => 'gemini',
            'timeout' => 40,
            'related_type' => 'improvement',
            'user_id' => $userId,
        ], $institute);
        } catch (\Throwable $e) {
            // Gemini used up or down: the builders' own failover (the other Gemini models, then DeepSeek) answers instead.
            if (! $json || preg_match(G2gAgentAi::PROVIDER_PROBLEM, $e->getMessage()) !== 1) {
                throw $e;
            }

            return (string) json_encode(app(G2gAgentAi::class)->json($messages, $institute, $userId, ['module' => 'agent_builder', 'related_type' => 'improvement']));
        }
        if ($done->wasTruncated() || trim($done->text) === '') {
            throw new \RuntimeException('The AI answer was empty or cut off. Nothing was scored; try again.');
        }

        return $done->text;
    }
}
