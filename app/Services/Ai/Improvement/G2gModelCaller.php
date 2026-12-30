<?php

namespace App\Services\Ai\Improvement;

use App\Domain\AI\Improvement\ModelCaller;
use App\Domain\AI\Support\AiModelClient;

/** Same resolution, metering and default model as the G2G agent builders. */
final class G2gModelCaller implements ModelCaller
{
    public function complete(array $messages, bool $json, int $institute, int $userId): string
    {
        $model = (string) config('ai.agent_builder_model', 'gemini-3.1-flash-lite');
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
        if ($done->wasTruncated() || trim($done->text) === '') {
            throw new \RuntimeException('The AI answer was empty or cut off. Nothing was scored; try again.');
        }

        return $done->text;
    }
}
