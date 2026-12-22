<?php

namespace App\Services\TaskManagement\CrmMirror;

/**
 * The tiny template language of config/task_link_sources.php (`title`, `description`), kept out of SQL so the same registry runs on MariaDB 10.1 and on SQLite, which share
 * no string-concatenation function.
 *
 *   {column}        the value of a column (or an `extra` / `lookups` alias) of the row; nothing when it is empty
 *   {a+b}           several values joined by one space (a first name and a last name)
 *   {a|b|c}         the first one that is not empty
 *   [ ... ]         a group that is dropped completely when ANY value inside it is empty (so a missing phone leaves no "Phone:" line and no "()" in a title)
 *
 * One pass over the template: a value is never read as template text again, so a lead whose name contains "{email}" stays exactly that. Groups do not nest.
 */
final class MirrorTemplate
{
    /** @param array<string,mixed> $values */
    public static function title(string $template, array $values): string
    {
        $text = self::render($template, $values);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return rtrim($text, " :-\t");
    }

    /** @param array<string,mixed> $values */
    public static function description(string $template, array $values): string
    {
        $text = str_replace("\r\n", "\n", self::render($template, $values));
        $lines = array_map(fn (string $line) => rtrim($line), explode("\n", $text));

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /** @param array<string,mixed> $values */
    public static function render(string $template, array $values): string
    {
        $tokens = preg_split('/(\[|\]|\{[^{}]*\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        $group = null;
        $groupFull = true;

        foreach ($tokens as $token) {
            if ($token === '[') {
                if ($group !== null) {
                    $out .= '[' . $group;
                }
                $group = '';
                $groupFull = true;

                continue;
            }
            if ($token === ']' && $group !== null) {
                if ($groupFull) {
                    $out .= $group;
                }
                $group = null;

                continue;
            }
            if (strlen($token) > 2 && $token[0] === '{' && substr($token, -1) === '}') {
                $value = self::value(substr($token, 1, -1), $values);
                if ($group !== null) {
                    $groupFull = $groupFull && $value !== '';
                    $group .= $value;
                } else {
                    $out .= $value;
                }

                continue;
            }
            if ($group !== null) {
                $group .= $token;
            } else {
                $out .= $token;
            }
        }

        // An unterminated "[" is just a character.
        return $group !== null ? $out . '[' . $group : $out;
    }

    /** @param array<string,mixed> $values */
    private static function value(string $expression, array $values): string
    {
        foreach (explode('|', $expression) as $alternative) {
            $parts = [];
            foreach (explode('+', $alternative) as $name) {
                $raw = $values[trim($name)] ?? null;
                $text = is_scalar($raw) ? trim((string) $raw) : '';
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
            if ($parts !== []) {
                return implode(' ', $parts);
            }
        }

        return '';
    }

    /** Every name a template reads, for the registry test (so a typo in a template cannot hide). @return list<string> */
    public static function names(string $template): array
    {
        preg_match_all('/\{([^{}]*)\}/', $template, $found);
        $names = [];
        foreach ($found[1] as $expression) {
            foreach (preg_split('/[|+]/', $expression) ?: [] as $name) {
                $names[trim($name)] = true;
            }
        }

        return array_keys($names);
    }
}
