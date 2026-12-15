<?php

namespace App\Domain\Communication\Template;

/**
 * The fill-in values of a WhatsApp template. WhatsApp does not take free text: a message is a template that was approved beforehand, with numbered blanks ({{1}}, {{2}}),
 * and each send supplies one value per blank, in order. We store which payload key fills which blank as a comma-separated list (`wa_params`: "name,date" means {{1}} is
 * the `name` and {{2}} is the `date`).
 *
 * map() is what the sender calls; check() is what the template screen calls when someone saves, so a template whose list does not fit its blanks is caught there and not
 * by WhatsApp refusing a message.
 *
 * map() always returns EXACTLY as many values as the body has blanks (the highest {{n}}), because WhatsApp refuses a send with more or fewer. A blank with no key listed, or
 * whose value is missing, gets an empty value and is named in `missing` (a blank with no key is named by its marker, e.g. {{3}}), so "nothing is missing" is the one test a
 * sender needs before it sends. Keys listed beyond the blanks are ignored here and reported by check().
 *
 * Each value is cut down to one line (runs of spaces, tabs and new lines become a single space): WhatsApp refuses a value that holds a new line, a tab or a long run of
 * spaces. That is WhatsApp's own rule for template values; it was not re-checked against their documentation, because nothing in this layer may reach the network.
 */
final class WhatsappParams
{
    private const BLANK = '/\{\{(\d+)\}\}/';

    /**
     * @param  array<string, mixed>  $payload
     * @return array{params: list<string>, missing: list<string>}
     */
    public static function map(string $body, string $paramKeysCsv, array $payload): array
    {
        $keys = self::keys($paramKeysCsv);
        $blanks = self::positionalCount($body);
        $params = [];
        $missing = [];

        for ($position = 1; $position <= $blanks; $position++) {
            $key = $keys[$position - 1] ?? null;

            if ($key === null) {
                $params[] = '';
                $missing[] = '{{' . $position . '}}';

                continue;
            }

            $value = self::text($payload[$key] ?? null);
            $params[] = $value;

            if ($value === '') {
                $missing[] = $key;
            }
        }

        return ['params' => $params, 'missing' => $missing];
    }

    /** The highest numbered blank in the body: `Hi {{1}}, your {{2}} is ready` is 2; a body with no blanks is 0. */
    public static function positionalCount(string $body): int
    {
        preg_match_all(self::BLANK, $body, $found);

        return $found[1] === [] ? 0 : max(array_map('intval', $found[1]));
    }

    /**
     * What is wrong with this body and this list of keys, in sentences a person can act on; an empty list means they fit.
     *
     * @return list<string>
     */
    public static function check(string $body, string $paramKeysCsv): array
    {
        $problems = [];
        $wanted = self::positionalCount($body);
        $keys = self::keys($paramKeysCsv);

        preg_match_all(self::BLANK, $body, $found);
        $used = array_values(array_unique(array_map('intval', $found[1])));
        sort($used);

        if ($used !== ($wanted >= 1 ? range(1, $wanted) : [])) {
            $problems[] = 'The numbered blanks in the WhatsApp text must run 1, 2, 3 and so on with none skipped; it has '
                . implode(', ', array_map(static fn (int $n): string => '{{' . $n . '}}', $used)) . '.';
        }

        if (count($keys) !== $wanted) {
            $problems[] = "The WhatsApp text has {$wanted} numbered " . ($wanted === 1 ? 'blank' : 'blanks')
                . ' but ' . count($keys) . ' variable ' . (count($keys) === 1 ? 'name is' : 'names are') . ' listed. List exactly one variable for each blank, in order.';
        }

        return $problems;
    }

    /** @return list<string> */
    private static function keys(string $csv): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $csv)), static fn (string $key): bool => $key !== ''));
    }

    private static function text(mixed $value): string
    {
        if (! is_scalar($value) && ! $value instanceof \Stringable) {
            return '';
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }
}
