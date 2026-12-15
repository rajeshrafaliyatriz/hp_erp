<?php

namespace App\Domain\Audit;

/**
 * THE ONE SENTENCE.
 *
 * Renders a catalogue template such as
 *   "{actor} changed the role of {subject} from {old:role_id|none} to {new:role_id}"
 * from the labels that were just resolved. Tokens: actor, acting_for, subject, label, old:FIELD, new:FIELD, with:KEY. `|text` is what to say when the value is empty.
 * Whatever is empty and has no fallback disappears, and the spaces close up.
 */
final class SummaryRenderer
{
    /**
     * @param array{actor?:?string, acting_for?:?string, subject?:?string, label?:?string, changes?:list<array<string,mixed>>, with?:array<string,mixed>} $ctx
     */
    public static function render(string $template, array $ctx): string
    {
        $text = preg_replace_callback('/\{(\w+)(?::([\w.]+))?(?:\|([^}]*))?\}/', function (array $m) use ($ctx): string {
            $value = self::value($m[1], $m[2] ?? '', $ctx);

            return $value !== null && $value !== '' ? $value : ($m[3] ?? '');
        }, $template) ?? $template;

        $text = trim((string) preg_replace('/\s{2,}/', ' ', $text));

        return mb_substr($text, 0, 500);
    }

    private static function value(string $token, string $arg, array $ctx): ?string
    {
        switch ($token) {
            case 'actor':
                return $ctx['actor'] ?? null;
            case 'acting_for':
                return $ctx['acting_for'] ?? null;
            case 'subject':
                return $ctx['subject'] ?? null;
            case 'label':
                return $ctx['label'] ?? null;
            case 'old':
            case 'new':
                foreach ((array) ($ctx['changes'] ?? []) as $change) {
                    if (($change['field_key'] ?? null) === $arg) {
                        if (($change['classification'] ?? 'full') === 'changed_only' || ($change['classification'] ?? 'full') === 'never_store') {
                            return '(value hidden)';
                        }

                        $shown = $token === 'old' ? ($change['old_display'] ?? null) : ($change['new_display'] ?? null);

                        return $shown;
                    }
                }

                return null;
            case 'with':
                $value = ((array) ($ctx['with'] ?? []))[$arg] ?? null;

                return is_scalar($value) ? (string) $value : null;
        }

        return null;
    }
}
