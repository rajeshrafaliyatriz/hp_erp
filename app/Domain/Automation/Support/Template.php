<?php

namespace App\Domain\Automation\Support;

/**
 * The few `{{words}}` a notice or a task may use, so one workflow can say "Welcome {{subject_name}}" to anyone it runs for.
 *
 * Deliberately tiny: a key is letters, digits and underscores, the value is a plain scalar fact, an unknown key is left as it is (so a typo is visible, never
 * a blank). Nothing is evaluated and nothing is escaped here: the output is plain text, and the screens that show it escape it as they show everything.
 */
final class Template
{
    /** @return list<string> the keys a text uses */
    public static function keys(string $text): array
    {
        preg_match_all('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/i', $text, $m);

        return array_values(array_unique(array_map('strtolower', $m[1])));
    }

    /** @param  array<string, mixed>  $facts */
    public static function render(string $text, array $facts): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/i', static function (array $m) use ($facts) {
            $key = strtolower($m[1]);
            $value = $facts[$key] ?? null;

            return is_scalar($value) && (string) $value !== '' ? (string) $value : $m[0];
        }, $text);
    }
}
