<?php

namespace App\Services\Competency;

/**
 * Keeps assessment questions readable and scorable across the two stored
 * shapes used by this product:
 *
 *   current: ["choice one", "choice two"] with the full text as the key
 *   legacy:  {"A":"choice one", "B":"choice two"} with A/B as the key
 *
 * Normalisation is deliberately read-safe. It does not write to the database;
 * the repair command is the explicit, reviewable write path.
 */
final class AssessmentOptionNormalizer
{
    /** @return array<int, string>|null */
    public static function options(mixed $raw): ?array
    {
        $decoded = self::decode($raw);
        if (!is_array($decoded) || $decoded === []) {
            return null;
        }

        $values = [];
        foreach ($decoded as $value) {
            if (is_scalar($value)) {
                $values[] = (string) $value;
            }
        }

        return $values !== [] ? array_values($values) : null;
    }

    /**
     * Resolve either a legacy option key or a current full-text answer to the
     * full option text. Unknown values are returned trimmed so invalid data is
     * still visible and scores as wrong rather than being silently invented.
     */
    public static function answerText(mixed $answer, mixed $rawOptions): ?string
    {
        if ($answer === null || $answer === '') {
            return null;
        }

        $answer = trim((string) $answer);
        $decoded = self::decode($rawOptions);
        if (is_array($decoded) && !array_is_list($decoded) && array_key_exists($answer, $decoded)) {
            $value = $decoded[$answer];
            return is_scalar($value) ? (string) $value : $answer;
        }

        return $answer;
    }

    /** @return array{options: array<int, string>|null, correct: string|null} */
    public static function question(mixed $rawOptions, mixed $rawCorrect): array
    {
        return [
            'options' => self::options($rawOptions),
            'correct' => self::answerText($rawCorrect, $rawOptions),
        ];
    }

    /** @return array<mixed>|null */
    private static function decode(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            return json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? $decoded : null;
        }

        return is_array($raw) ? $raw : null;
    }
}
