<?php

namespace App\Domain\AI\Improvement;

use Throwable;

/**
 * The last real requests an agent answered, per organisation, so a wrong answer can be turned into a test case.
 * Only a short, capped list is kept. Failing to write it never affects the agent.
 */
final class RunLog
{
    public const KEEP = 50;
    private const MAX_INPUT = 4000;

    public static function record(string $directory, string $product, int $institute, string $key, string $input, mixed $output): void
    {
        try {
            if ($institute < 1 || trim($input) === '' || mb_strlen($input) > self::MAX_INPUT) {
                return;
            }
            $text = is_string($output) ? $output : (string) json_encode($output, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            self::store($directory)->update($product, $institute, $key, function (?array $data) use ($input, $text) {
                $runs = $data['runs'] ?? [];
                array_unshift($runs, ['input' => $input, 'output' => mb_substr($text, 0, 1000), 'at' => date('c')]);

                return ['runs' => array_slice($runs, 0, self::KEEP)];
            });
        } catch (Throwable) {
        }
    }

    /** @return list<array{input:string, output:string, at:string}> */
    public static function recent(string $directory, string $product, int $institute, string $key): array
    {
        try {
            return self::store($directory)->read($product, $institute, $key)['runs'] ?? [];
        } catch (Throwable) {
            return [];
        }
    }

    private static function store(string $directory): ImprovementStore
    {
        return new ImprovementStore($directory . '/_runs');
    }
}
