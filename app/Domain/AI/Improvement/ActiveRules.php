<?php

namespace App\Domain\AI\Improvement;

use Throwable;

/**
 * The approved rules of an agent, added to its own instructions. Evaluation and the live agent both use compose(), so
 * what was measured is what runs. Any problem reading them leaves the agent exactly as it was.
 */
final class ActiveRules
{
    public static function apply(string $directory, string $product, int $institute, string $key, string $system): string
    {
        try {
            $state = (new ImprovementStore($directory))->read($product, $institute, $key);
            foreach ($state['versions'] ?? [] as $version) {
                if ($version['id'] === ($state['active'] ?? null)) {
                    return self::compose($system, (string) $version['rules']);
                }
            }
        } catch (Throwable) {
        }

        return $system;
    }

    public static function compose(string $system, string $rules): string
    {
        return trim($rules) === ''
            ? $system
            : $system . "\n\nApproved working rules. Follow them unless they conflict with the instructions above:\n" . trim($rules);
    }
}
