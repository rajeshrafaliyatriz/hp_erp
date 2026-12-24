<?php

namespace App\Domain\EmployeeRecord;

/**
 * THE RULES OF A RESPONSIBILITY AND OF A LEVEL, as CONTRACT 4.3 writes them, in the words a person is shown.
 *
 *   level      a whole number from 1 to 7
 *   title      3 to 150 characters (one line: spaces are collapsed)
 *   details    optional, at most 500 characters
 *
 * The first problem found, in the order above, is the message; every problem is in `errors`, keyed by field. A refusal is thrown (Refusal 422) before anything is written.
 */
final class ResponsibilityRules
{
    public const FIELDS = ['level', 'title', 'details'];

    public const LEVEL_MESSAGE = 'Choose a level from 1 to 7.';

    /**
     * @param array<string, mixed>      $input   the body of the request
     * @param array<string, mixed>|null $current the stored responsibility on an update: a key the request leaves out keeps its stored value, and the whole is then checked
     * @return array{level: int, title: string, details: ?string}
     */
    public static function check(array $input, ?array $current = null): array
    {
        $value = [];
        foreach (self::FIELDS as $field) {
            $value[$field] = array_key_exists($field, $input) ? $input[$field] : ($current[$field] ?? null);
        }

        $errors = [];

        $level = self::level($value['level']);
        if ($level === null) {
            $errors['level'][] = self::LEVEL_MESSAGE;
        }

        $title = is_string($value['title']) ? trim((string) preg_replace('/\s+/u', ' ', $value['title'])) : '';
        if ($title === '') {
            $errors['title'][] = 'Enter what the person is responsible for.';
        } elseif (mb_strlen($title) < 3) {
            $errors['title'][] = 'The title needs at least 3 characters.';
        } elseif (mb_strlen($title) > 150) {
            $errors['title'][] = 'The title can have up to 150 characters.';
        }

        $details = null;
        if ($value['details'] !== null && $value['details'] !== '') {
            $details = is_string($value['details']) ? trim(str_replace("\r\n", "\n", $value['details'])) : null;

            if ($details === null) {
                $errors['details'][] = 'The details must be text.';
            } elseif (mb_strlen($details) > 500) {
                $errors['details'][] = 'The details can have up to 500 characters.';
            } elseif ($details === '') {
                $details = null;
            }
        }

        if ($errors !== []) {
            throw Refusal::invalid($errors);
        }

        return ['level' => (int) $level, 'title' => $title, 'details' => $details];
    }

    /** A level from 1 to 7 given as a number or as the text of one ("3"); anything else is null. */
    public static function level(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit(trim($value)) && trim($value) !== '') {
            $value = (int) trim($value);
        }

        return is_int($value) && $value >= Levels::LOWEST && $value <= Levels::HIGHEST ? $value : null;
    }
}
