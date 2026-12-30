<?php

namespace App\Domain\AI\Improvement;

use InvalidArgumentException;

/**
 * Scores an answer against checks a person wrote. Deterministic on purpose: a model judging a model would move the score
 * for reasons nobody can trace, and the improver could learn to please the judge.
 *
 * Checks: contains / not_contains {value}; equals {path, value}; list_has {path, value: [..]} (share of the expected
 * items found); list_only {path, value: [..]} (share of the answered items that are allowed).
 */
final class Scorer
{
    public const TYPES = ['contains', 'not_contains', 'equals', 'list_has', 'list_only'];

    /** @param array<int, mixed> $checks */
    public static function validate(array $checks): array
    {
        $clean = [];
        foreach ($checks as $check) {
            $type = (string) ($check['type'] ?? '');
            $value = $check['value'] ?? null;
            $path = trim((string) ($check['path'] ?? ''));
            $isList = in_array($type, ['list_has', 'list_only'], true);
            $ok = in_array($type, self::TYPES, true)
                && ($isList ? is_array($value) && $value !== [] : is_scalar($value) && trim((string) $value) !== '')
                && (! ($isList || $type === 'equals') || $path !== '');
            if (! $ok) {
                throw new InvalidArgumentException('Each check needs a known type, a value, and a path for equals and list checks.');
            }
            $clean[] = ['type' => $type, 'path' => $path, 'value' => $isList ? array_values($value) : $value];
        }
        if ($clean === []) {
            throw new InvalidArgumentException('A case needs at least one check, or nothing can be measured.');
        }

        return $clean;
    }

    /**
     * @param  array<int, array<string, mixed>>  $checks
     * @return array{score: float, pass: bool, failed: list<string>}
     */
    public static function score(string $answer, array $checks): array
    {
        $json = self::json($answer);
        $total = 0.0;
        $failed = [];
        foreach ($checks as $check) {
            $type = $check['type'];
            $value = $check['value'];
            $found = $check['path'] !== '' ? self::at($json, $check['path']) : null;
            $score = match ($type) {
                'contains' => mb_stripos($answer, (string) $value) !== false ? 1.0 : 0.0,
                'not_contains' => mb_stripos($answer, (string) $value) === false ? 1.0 : 0.0,
                'equals' => is_scalar($found) && self::norm($found) === self::norm($value) ? 1.0 : 0.0,
                'list_has' => self::share($value, is_array($found) ? $found : []),
                'list_only' => is_array($found) && $found !== [] ? self::share($found, $value) : 0.0,
                default => 0.0,
            };
            $total += $score;
            if ($score < 1.0) {
                $failed[] = trim($type . ' ' . $check['path']) . ' ' . json_encode($value, JSON_UNESCAPED_UNICODE);
            }
        }
        $mean = $checks === [] ? 0.0 : $total / count($checks);

        return ['score' => round($mean, 4), 'pass' => $checks !== [] && $failed === [], 'failed' => $failed];
    }

    /** Share of $wanted that appears in $within. */
    private static function share(array $wanted, array $within): float
    {
        if ($wanted === []) {
            return 0.0;
        }
        $have = array_map(self::norm(...), array_filter($within, 'is_scalar'));
        $hit = count(array_filter($wanted, fn ($w) => is_scalar($w) && in_array(self::norm($w), $have, true)));

        return $hit / count($wanted);
    }

    private static function norm(mixed $value): string
    {
        return mb_strtolower(trim((string) (is_bool($value) ? ($value ? 'true' : 'false') : $value)));
    }

    private static function at(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $part) {
            if (! is_array($data) || ! array_key_exists($part, $data)) {
                return null;
            }
            $data = $data[$part];
        }

        return $data;
    }

    private static function json(string $answer): mixed
    {
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($answer)) ?? $answer;

        return json_decode($text, true);
    }
}
