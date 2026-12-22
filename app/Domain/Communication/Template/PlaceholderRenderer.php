<?php

namespace App\Domain\Communication\Template;

/**
 * The words of a message with the blanks filled in. A pure copy of what `NotificationComposer` and `TerminologyService` do, so a template renders the same words whether
 * the old notification code or the new sender fills it.
 *
 * TWO PASSES, IN THIS ORDER AND NOT THE OTHER (the reason is in NotificationComposer's own header and is repeated here because it is a security rule):
 *   1. {term:key} and {term:key|plural}  - the organisation's word for a thing, read against the TEMPLATE only;
 *   2. {payload.key}                      - the facts of this message.
 * Data goes in LAST and nothing reads it afterwards. A payload value that happens to say "{term:competency}" or "{payload.secret}" therefore reaches the reader as those
 * literal characters; filling the data first would hand tenant data to the template engine. The price is accepted knowingly: a payload value cannot hold a placeholder.
 *
 * A key with no value (missing, null, empty text, a list) renders as an em dash, never as the placeholder: "Reason given: —" is better than "Reason given: {payload.x}".
 * Everything else is cast to text exactly as the composer casts it (so a number keeps its digits, true is "1", and false is empty text, the composer's own habit).
 *
 * A term with no word for it renders as its own key, and so does a plural form that was not supplied: wrong in a way a person notices beats blank in a way nobody does.
 *
 * Terms arrive as `key => text`, or `key => ['one' => ..., 'other' => ...]`, or `key => ['singular' => ..., 'plural' => ...]` (the shape TerminologyService::map() returns,
 * so its output can be passed in as it is). A plain text has no plural form.
 */
final class PlaceholderRenderer
{
    /** What a blank renders as when the data has nothing for it. */
    public const EMPTY_VALUE = "\u{2014}";

    private const TERM = '/\{term:([a-z0-9_]+)(\|plural)?\}/i';

    private const PAYLOAD = '/\{payload\.([a-z0-9_]+)\}/i';

    /** @param  array<string, string|array<string, string>>  $terms */
    public function __construct(private array $terms = [])
    {
    }

    /** @param  array<string, mixed>  $payload */
    public function render(string $text, array $payload): string
    {
        // PASS 1: terminology, against the template and nothing else.
        $text = (string) preg_replace_callback(
            self::TERM,
            fn (array $m): string => $this->term(strtolower($m[1]), isset($m[2]) && $m[2] !== ''),
            $text
        );

        // PASS 2: payload. The data lands after every pass that could read it.
        return (string) preg_replace_callback(
            self::PAYLOAD,
            static fn (array $m): string => self::value($payload[$m[1]] ?? null),
            $text
        );
    }

    /**
     * The payload keys a text uses, each once, in the order they first appear.
     *
     * @return list<string>
     */
    public function variablesIn(string $text): array
    {
        preg_match_all(self::PAYLOAD, $text, $found);

        return array_values(array_unique($found[1]));
    }

    /**
     * What is wrong with a stored template, in sentences a person can act on; an empty list means it is fine.
     *
     * A text is checked for: code we would never run (`<?php`, `{{`, `{%`: stored text is data, not a program); a `{payload.x}` for a variable this message does not have;
     * any other `{...}` that is neither a payload variable nor a `{term:word}`; and a lone `{` or `}` (almost always a placeholder someone forgot to close).
     * A WhatsApp body written with numbered blanks (`{{1}}`) is NOT checked here: that form is exactly what `{{` refuses, and WhatsappParams checks it instead.
     *
     * @param  list<string>  $declaredKeys  the variables this message type declares
     * @return list<string>
     */
    public function validate(string $text, array $declaredKeys): array
    {
        $problems = [];

        foreach (['<?php' => '/<\?php/i', '<?=' => '/<\?=/', '{{' => '/\{\{/', '{%' => '/\{%/'] as $needle => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $problems[] = "The text contains '{$needle}', which is not allowed: a message is only words and {payload.name} blanks, and is never run as code.";
            }
        }

        // The doubled forms were reported once above; take them out so their inner braces are not reported a second time as unknown placeholders.
        $scan = str_replace(['{{', '}}', '{%', '%}'], '', $text);

        $seen = [];
        preg_match_all('/\{[^{}]*\}/', $scan, $groups);
        foreach ($groups[0] as $group) {
            if (isset($seen[$group])) {
                continue;
            }
            $seen[$group] = true;

            if (preg_match('/^\{payload\.([a-z0-9_]+)\}$/i', $group, $m) === 1) {
                if (! in_array($m[1], $declaredKeys, true)) {
                    $problems[] = $declaredKeys === []
                        ? "'{$group}' is not available: this message has no variables."
                        : "'{$group}' is not available for this message. The variables it has are: " . implode(', ', $declaredKeys) . '.';
                }

                continue;
            }

            if (preg_match('/^\{term:[a-z0-9_]+(\|plural)?\}$/i', $group) === 1) {
                continue;
            }

            $problems[] = "'{$group}' is not something this system fills in. Use {payload.name} for a variable or {term:word} for the organisation's own word.";
        }

        // Whatever is left over once every complete {...} is gone: a brace that was opened and never closed, or the reverse.
        if (preg_match('/[{}]/', (string) preg_replace('/\{[^{}]*\}/', '', $scan)) === 1) {
            $problems[] = "The text has a '{' or '}' on its own. A blank is written {payload.name}, with both braces.";
        }

        return $problems;
    }

    private function term(string $key, bool $plural): string
    {
        $entry = $this->terms[$key] ?? null;

        if (is_string($entry)) {
            return $plural ? $key : $entry;
        }

        if (is_array($entry)) {
            $form = $plural ? ($entry['other'] ?? $entry['plural'] ?? null) : ($entry['one'] ?? $entry['singular'] ?? null);

            if (is_string($form)) {
                return $form;
            }
        }

        return $key;
    }

    private static function value(mixed $value): string
    {
        if ($value === null || $value === '' || is_array($value) || (is_object($value) && ! $value instanceof \Stringable)) {
            return self::EMPTY_VALUE;
        }

        return (string) $value;
    }
}
