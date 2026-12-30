<?php

namespace App\Domain\AI\Improvement;

use InvalidArgumentException;

/** The one set of actions every product's controller exposes, so all products behave the same. */
final class ImprovementApi
{
    public const ACTIONS = ['create', 'add-case', 'remove-case', 'add-version', 'evaluate', 'propose', 'approve', 'rollback', 'run', 'cycle', 'load-samples'];

    /** @param array<string, mixed> $in */
    public static function handle(ImprovementEngine $engine, string $action, array $in): array
    {
        $text = static fn (string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
        $key = $text('agent');
        if ($key === '') {
            throw new InvalidArgumentException('Name the agent.');
        }

        return match ($action) {
            'create' => $engine->createAgent($key, $text('label'), $text('instructions'), (bool) ($in['json'] ?? false)),
            'add-case' => $engine->addCase($key, $text('split'), $text('input'), (array) ($in['checks'] ?? []), $text('note')),
            'remove-case' => $engine->removeCase($key, $text('case_id')),
            'add-version' => $engine->addVersion($key, $text('rules'), $text('note')),
            'evaluate' => $engine->evaluate($key, $text('version')),
            'propose' => $engine->propose($key),
            'approve' => $engine->approve($key, $text('version')),
            'rollback' => $engine->rollback($key, $text('version')),
            'run' => $engine->run($key, $text('input')),
            'cycle' => $engine->cycle($key),
            'load-samples' => $engine->loadSamples($key),
            default => throw new InvalidArgumentException('Unknown action.'),
        };
    }
}
