<?php

namespace App\Services\Talent;

/**
 * Fills the "details" of an HR-written candidate message: `{candidate_name}`, `{position}`, `{company_name}`.
 *
 * WHY THIS IS NOT A TEMPLATE ENGINE
 *
 * HR types a subject and a plain-text message once and the same text goes to up to 50 candidates. The only moving parts are the three details above, so this is a literal
 * search-and-replace and nothing more: no expressions, no HTML, no escaping rules to get wrong.
 *
 * SINGLE PASS, ON PURPOSE
 *
 * The text is scanned ONCE and each `{detail}` is replaced by its value; the replacement is never scanned again. A candidate whose name is literally "{company_name}"
 * (it is a free-text field they filled in themselves) therefore appears in the e-mail as that text, and cannot pull another detail into it. Doing it as a series of
 * str_replace() calls would let the output of one replacement be re-read by the next.
 *
 * A DETAIL IS DATA, NOT STRUCTURE
 *
 * Every value is flattened to one line (line breaks, tabs and other control characters become one space). The subject is a mail header, and a candidate's name must never be
 * able to add a line to it (header injection); for the body the same flattening keeps a name a name.
 *
 * UNKNOWN DETAILS ARE AN ERROR, NOT TEXT
 *
 * Anything in braces that is not one of the three details (`{candidate-name}`, `{Position}`, `{x}`) is almost certainly a typo for one, and sending it as it stands would put
 * a literal "{x}" into dozens of real candidates' inboxes. `unknownDetails()` lists them so the caller can refuse the whole message before anything is sent.
 */
final class CandidateMessageRenderer
{
    /** The details HR may use. */
    public const DETAILS = ['candidate_name', 'position', 'company_name'];

    /** Anything in braces on one line, up to 60 characters. The braces themselves never nest. */
    private const BRACED = '/\{([^{}\r\n]{1,60})\}/u';

    /**
     * The braced words in the given texts that are not a known detail, each once, in the order they first appear, as written (`{x}`).
     *
     * @return list<string>
     */
    public static function unknownDetails(string ...$texts): array
    {
        $unknown = [];

        foreach ($texts as $text) {
            if (preg_match_all(self::BRACED, $text, $found) === false) {
                continue;
            }

            foreach ($found[1] as $word) {
                if (! in_array($word, self::DETAILS, true) && ! in_array('{' . $word . '}', $unknown, true)) {
                    $unknown[] = '{' . $word . '}';
                }
            }
        }

        return $unknown;
    }

    /**
     * The known details the given texts use, in the order DETAILS lists them.
     *
     * @return list<string>
     */
    public static function usedDetails(string ...$texts): array
    {
        $used = [];

        foreach ($texts as $text) {
            if (preg_match_all(self::BRACED, $text, $found) === false) {
                continue;
            }

            foreach ($found[1] as $word) {
                if (in_array($word, self::DETAILS, true)) {
                    $used[$word] = true;
                }
            }
        }

        return array_values(array_filter(self::DETAILS, static fn (string $detail) => isset($used[$detail])));
    }

    /**
     * The text with every known detail replaced by this candidate's value, in a single pass. An unknown `{x}` is left as written (the caller refuses those first).
     *
     * @param  array<string, string|null>  $values  detail name => value
     */
    public static function render(string $text, array $values): string
    {
        $rendered = preg_replace_callback(
            self::BRACED,
            static function (array $match) use ($values): string {
                $word = $match[1];

                if (! in_array($word, self::DETAILS, true) || ! array_key_exists($word, $values)) {
                    return $match[0];
                }

                return self::oneLine((string) $values[$word]);
            },
            $text
        );

        // preg_replace_callback() answers null on text that is not valid UTF-8; the caller has validated the text as a string already, so this is only a belt for a bad byte.
        return $rendered ?? $text;
    }

    /** A value flattened to one line: every run of whitespace or control characters becomes a single space. */
    public static function oneLine(string $value): string
    {
        $flat = preg_replace('/[\x00-\x20\x7F\s]+/u', ' ', $value);

        return trim($flat ?? '');
    }
}
