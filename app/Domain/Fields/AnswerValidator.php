<?php

namespace App\Domain\Fields;

/**
 * Is this answer acceptable for this field, and what exactly is stored if it is. Pure: no database, no request.
 *
 * `validate()` returns a short plain sentence or null; `normalise()` returns the canonical text to store (null when the answer is empty). Both read the same parse, so they can
 * never disagree. `normalise()` is only meaningful after `validate()` returned null; on a refused answer it returns the trimmed text unchanged (a pickmany keeps only the
 * choices that are declared and active).
 *
 * An EMPTY answer is valid here (`null`, an empty or blank string, an empty list): whether the field is required is a separate question, answered by `GuardValidation`.
 *
 * The rules, per type (the shared vectors in `validation-vectors.json` pin every one of them, and the TypeScript validator runs the same file):
 * - `text` up to 191 characters, `textarea` and legacy `file` up to 4000; characters are counted as Unicode code points, not bytes.
 * - `number`: optional sign, digits, optional fraction ("12", "-7.50"); no exponent, no thousands separators. `numberMin` / `numberMax` are compared as exact decimals.
 * - `date`: a real calendar date written 2026-04-01; stored the same way.
 * - `yesno`: yes / no (also true / false / 1 / 0, in any case); stored as "yes" or "no".
 * - `dropdown`, legacy `checkbox`: one of the declared ACTIVE choices. `pickmany`: any number of them, stored `|a|b|` in the declared order, each once.
 * - `phone`, `email` and a `text` field's `preset` use `Presets`.
 * - The legacy `pattern` (text and textarea only) runs with a low backtrack limit and FAILS CLOSED: a pattern that does not compile, a run that gives up and a text that is
 *   not valid UTF-8 all count as "does not match". (Today's service lets such an answer through.)
 */
final class AnswerValidator
{
    public const TEXT_MAX = 191;

    public const TEXTAREA_MAX = 4000;

    /** `pcre.backtrack_limit` while a legacy pattern runs (the PHP default is 1,000,000). */
    private const PATTERN_BACKTRACK_LIMIT = '10000';

    private const DECIMAL = '/^[+-]?[0-9]+(\.[0-9]+)?$/D';

    private const MSG_TEXT = 'Enter text.';

    private const MSG_NUMBER = 'Enter a number such as 12 or 12.5.';

    private const MSG_DATE = 'Enter a date such as 2026-04-01.';

    private const MSG_YESNO = 'Choose yes or no.';

    private const MSG_CHOICE = 'Pick one of the choices.';

    private const MSG_CHOICES = 'Pick only from the choices.';

    private const MSG_FORMAT = 'Does not match the required format.';

    private const MSG_ENCODING = 'This contains characters that cannot be saved.';

    private const MSG_UNSUPPORTED = 'This kind of field is not supported.';

    /** White space that PHP's trim() leaves alone: the no-break space, the line and paragraph separators, the ideographic space, the byte order mark and friends. */
    private const WIDE_SPACES = [
        "\u{00A0}", "\u{0085}", "\u{1680}", "\u{2000}", "\u{2001}", "\u{2002}", "\u{2003}", "\u{2004}", "\u{2005}", "\u{2006}",
        "\u{2007}", "\u{2008}", "\u{2009}", "\u{200A}", "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}", "\u{FEFF}",
    ];

    /** The reason this answer cannot be saved, or null when it can. */
    public static function validate(FieldDefinition $d, mixed $raw): ?string
    {
        return self::parse($d, $raw)[1];
    }

    /** The canonical text to store for this answer, or null when it is empty. Call `validate()` first. */
    public static function normalise(FieldDefinition $d, mixed $raw): ?string
    {
        return self::parse($d, $raw)[0];
    }

    /**
     * Trim ordinary and wide white space from both ends without a regular expression (a run of a million spaces must cost a million steps, not a million squared).
     */
    public static function trimText(string $text): string
    {
        $start = 0;
        $end = strlen($text);

        while ($start < $end) {
            $step = self::spaceStartingAt($text, $start, $end);

            if ($step === 0) {
                break;
            }

            $start += $step;
        }

        while ($end > $start) {
            $step = self::spaceEndingAt($text, $start, $end);

            if ($step === 0) {
                break;
            }

            $end -= $step;
        }

        return substr($text, $start, $end - $start);
    }

    /**
     * @return array{0: ?string, 1: ?string} the canonical text (null when the answer is empty) and the problem (null when there is none)
     */
    private static function parse(FieldDefinition $d, mixed $raw): array
    {
        if ($d->type === FieldType::PICKMANY) {
            return self::parsePickMany($d, $raw);
        }

        if ($d->type === FieldType::YESNO) {
            return self::parseYesNo($raw);
        }

        $text = self::asText($raw);

        if ($text === null) {
            return [null, self::shapeMessage($d)];
        }

        if ($text === '') {
            return [null, null];
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            return [null, self::MSG_ENCODING];
        }

        return match ($d->type) {
            FieldType::TEXT => self::parseText($d, $text),
            FieldType::TEXTAREA => self::parseLongText($d, $text, true),
            FieldType::FILE => self::parseLongText($d, $text, false),
            FieldType::NUMBER => self::parseNumber($d, $text),
            FieldType::DATE => self::parseDate($text),
            FieldType::PHONE => self::parsePreset(Presets::PHONE, $text),
            FieldType::EMAIL => self::parsePreset(Presets::EMAIL, $text),
            FieldType::DROPDOWN, FieldType::CHECKBOX => self::parseChoice($d, $text),
            default => [$text, self::MSG_UNSUPPORTED],
        };
    }

    /** The answer as trimmed text: '' when it is empty, null when it is not text at all (a list, an object, a true/false). */
    private static function asText(mixed $raw): ?string
    {
        if ($raw === null) {
            return '';
        }

        if (is_string($raw)) {
            return self::trimText($raw);
        }

        if (is_int($raw) || (is_float($raw) && is_finite($raw))) {
            return (string) $raw;
        }

        return null;
    }

    /** What to say when the answer has the wrong shape altogether (a list for a text field, true for a date). */
    private static function shapeMessage(FieldDefinition $d): string
    {
        return match ($d->type) {
            FieldType::TEXT, FieldType::TEXTAREA, FieldType::FILE => self::MSG_TEXT,
            FieldType::NUMBER => self::MSG_NUMBER,
            FieldType::DATE => self::MSG_DATE,
            FieldType::DROPDOWN, FieldType::CHECKBOX => self::MSG_CHOICE,
            FieldType::PHONE => Presets::message(Presets::PHONE),
            FieldType::EMAIL => Presets::message(Presets::EMAIL),
            default => self::MSG_UNSUPPORTED,
        };
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function parseText(FieldDefinition $d, string $text): array
    {
        if (self::length($text) > self::TEXT_MAX) {
            return [$text, 'Use ' . self::TEXT_MAX . ' characters or fewer.'];
        }

        $preset = Presets::clean($d->preset);

        if ($preset !== null) {
            if (! Presets::isKnown($preset)) {
                return [$text, self::MSG_FORMAT];
            }

            if (! Presets::matches($preset, $text)) {
                return [$text, Presets::message($preset)];
            }
        }

        return self::parsePattern($d, $text);
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function parseLongText(FieldDefinition $d, string $text, bool $withPattern): array
    {
        if (self::length($text) > self::TEXTAREA_MAX) {
            return [$text, 'Use ' . self::TEXTAREA_MAX . ' characters or fewer.'];
        }

        return $withPattern ? self::parsePattern($d, $text) : [$text, null];
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function parsePattern(FieldDefinition $d, string $text): array
    {
        return [$text, self::patternRejects($d->pattern, $text) ? self::MSG_FORMAT : null];
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function parsePreset(string $preset, string $text): array
    {
        return [$text, Presets::matches($preset, $text) ? null : Presets::message($preset)];
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function parseNumber(FieldDefinition $d, string $text): array
    {
        if (preg_match(self::DECIMAL, $text) !== 1) {
            return [$text, self::MSG_NUMBER];
        }

        $min = self::bound($d->numberMin);

        if ($min !== null && self::compareDecimal($text, $min) < 0) {
            return [$text, 'Below the minimum of ' . $min . '.'];
        }

        $max = self::bound($d->numberMax);

        if ($max !== null && self::compareDecimal($text, $max) > 0) {
            return [$text, 'Above the maximum of ' . $max . '.'];
        }

        return [$text, null];
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function parseDate(string $text): array
    {
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $text, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return [$text, self::MSG_DATE];
        }

        return [$text, null];
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function parseChoice(FieldDefinition $d, string $text): array
    {
        return [$text, in_array($text, self::activeValues($d), true) ? null : self::MSG_CHOICE];
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function parseYesNo(mixed $raw): array
    {
        if ($raw === null) {
            return [null, null];
        }

        if (is_bool($raw)) {
            return [$raw ? 'yes' : 'no', null];
        }

        if (is_int($raw)) {
            return match ($raw) {
                1 => ['yes', null],
                0 => ['no', null],
                default => [null, self::MSG_YESNO],
            };
        }

        if (! is_string($raw)) {
            return [null, self::MSG_YESNO];
        }

        return match (strtolower(self::trimText($raw))) {
            '' => [null, null],
            'yes', 'true', '1' => ['yes', null],
            'no', 'false', '0' => ['no', null],
            default => [null, self::MSG_YESNO],
        };
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function parsePickMany(FieldDefinition $d, mixed $raw): array
    {
        $picks = self::picks($raw);

        if ($picks === null) {
            return [null, self::MSG_CHOICES];
        }

        if ($picks === []) {
            return [null, null];
        }

        $active = self::activeValues($d);
        $problem = null;

        foreach ($picks as $pick) {
            if (! in_array($pick, $active, true)) {
                $problem = self::MSG_CHOICES;
                break;
            }
        }

        // Stored in the declared order and once each, so the same set of picks is always the same text.
        $chosen = array_values(array_filter($active, static fn (string $value): bool => in_array($value, $picks, true)));

        return [$chosen === [] ? null : '|' . implode('|', $chosen) . '|', $problem];
    }

    /**
     * The picks of a pickmany answer as trimmed non-empty strings, or null when the answer is not a list of simple values. A string is read in the stored form: "|a|b|", "a|b" or "a".
     *
     * @return list<string>|null
     */
    private static function picks(mixed $raw): ?array
    {
        if ($raw === null) {
            return [];
        }

        if (is_string($raw)) {
            $items = explode('|', $raw);
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return null;
        }

        $picks = [];

        foreach ($items as $item) {
            if ($item === null) {
                continue;
            }

            if (is_int($item)) {
                $item = (string) $item;
            }

            if (! is_string($item)) {
                return null;
            }

            $item = self::trimText($item);

            if ($item !== '') {
                $picks[] = $item;
            }
        }

        return $picks;
    }

    /**
     * The values a person may still pick, trimmed, each once, in declared order. A value with a `|` in it can never be stored in a pickmany, so it is not offered.
     *
     * @return list<string>
     */
    private static function activeValues(FieldDefinition $d): array
    {
        $values = [];

        foreach ($d->options as $option) {
            if (! is_array($option) || ! self::isActive($option)) {
                continue;
            }

            $value = self::trimText((string) ($option['value'] ?? ''));

            if ($value === '' || ($d->type === FieldType::PICKMANY && str_contains($value, '|'))) {
                continue;
            }

            $values[] = $value;
        }

        return array_values(array_unique($values));
    }

    /** A choice is active unless it says otherwise (a missing flag is the database default, 1). @param array<string, mixed> $option */
    private static function isActive(array $option): bool
    {
        $flag = $option['active'] ?? true;

        return $flag === true || $flag === 1 || $flag === '1';
    }

    private static function length(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    /**
     * Whether a text is a plain number: an optional sign, digits, and optionally a point and digits (5, -5, +5, 0.5, 12.75). The ONE grammar of a number in this feature: an answer, and a limit
     * on an answer. A limit written in any other way (.5, 5., 1e2) would be saved by a looser check and then ignored by `bound()` below, which reads only this form.
     */
    public static function isDecimal(string $text): bool
    {
        return preg_match(self::DECIMAL, $text) === 1;
    }

    private static function bound(?string $bound): ?string
    {
        if ($bound === null) {
            return null;
        }

        $bound = self::trimText($bound);

        return self::isDecimal($bound) ? $bound : null;
    }

    /** Compare two decimal strings exactly (-1, 0, 1). Both must already match `DECIMAL`. */
    private static function compareDecimal(string $a, string $b): int
    {
        [$signA, $intA, $fracA] = self::splitDecimal($a);
        [$signB, $intB, $fracB] = self::splitDecimal($b);

        if ($signA !== $signB) {
            return $signA <=> $signB;
        }

        if ($signA === 0) {
            return 0;
        }

        // Same sign, neither zero: more integer digits is bigger, then the digits, then the fraction; both negative flips it.
        $size = strlen($intA) <=> strlen($intB);

        if ($size === 0) {
            $size = strcmp($intA, $intB) <=> 0;
        }

        if ($size === 0) {
            $width = max(strlen($fracA), strlen($fracB));
            $size = strcmp(str_pad($fracA, $width, '0'), str_pad($fracB, $width, '0')) <=> 0;
        }

        return $signA * $size;
    }

    /** @return array{0: int, 1: string, 2: string} the sign (-1, 0, 1), the integer digits without leading zeros, the fraction digits without trailing zeros */
    private static function splitDecimal(string $number): array
    {
        $negative = $number[0] === '-';
        [$int, $fraction] = array_pad(explode('.', ltrim($number, '+-'), 2), 2, '');
        $int = ltrim($int, '0');
        $fraction = rtrim($fraction, '0');

        if ($int === '' && $fraction === '') {
            return [0, '', ''];
        }

        return [$negative ? -1 : 1, $int, $fraction];
    }

    /** True when there is a legacy pattern and the text does not satisfy it. */
    private static function patternRejects(?string $pattern, string $text): bool
    {
        if ($pattern === null || $pattern === '') {
            return false;
        }

        return ! self::matchesWithinLimits('#' . self::escapeHashes($pattern) . '#u', $text);
    }

    /**
     * Wrap-safe: a `#` in the pattern would end the delimiter early, so each one is escaped, but an already escaped `\#` is left alone (turning it into `\\#` would end the
     * escape and let the `#` close the pattern).
     */
    private static function escapeHashes(string $pattern): string
    {
        $out = '';
        $length = strlen($pattern);

        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];

            if ($char === '\\') {
                $out .= $char;

                if ($i + 1 < $length) {
                    $out .= $pattern[++$i];
                }
            } elseif ($char === '#') {
                $out .= '\\#';
            } else {
                $out .= $char;
            }
        }

        return $out;
    }

    /**
     * Run a legacy pattern only after checking that it compiles, with a low backtrack limit that is put back afterwards. Anything but a clean match is "does not match":
     * a pattern that does not compile, a run that hits the limit, a text that is not UTF-8. If the limit cannot be set the pattern is not run at all.
     */
    private static function matchesWithinLimits(string $regex, string $text): bool
    {
        $previous = ini_set('pcre.backtrack_limit', self::PATTERN_BACKTRACK_LIMIT);

        if ($previous === false) {
            return false;
        }

        // A pattern that does not compile makes preg_match() raise a warning; it is swallowed here, because the answer is just "no".
        set_error_handler(static fn (): bool => true);

        try {
            if (preg_match($regex, '') === false) {
                return false;
            }

            return preg_match($regex, $text) === 1 && preg_last_error() === PREG_NO_ERROR;
        } finally {
            restore_error_handler();
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    /** Length in bytes of the white space that starts at `$at`, 0 when the character there is not white space. */
    private static function spaceStartingAt(string $text, int $at, int $end): int
    {
        if (strpos(" \t\n\r\0\x0B\f", $text[$at]) !== false) {
            return 1;
        }

        foreach (self::WIDE_SPACES as $space) {
            $length = strlen($space);

            if ($at + $length <= $end && substr_compare($text, $space, $at, $length) === 0) {
                return $length;
            }
        }

        return 0;
    }

    /** Length in bytes of the white space that ends just before `$end`, 0 when the character there is not white space. */
    private static function spaceEndingAt(string $text, int $start, int $end): int
    {
        if (strpos(" \t\n\r\0\x0B\f", $text[$end - 1]) !== false) {
            return 1;
        }

        foreach (self::WIDE_SPACES as $space) {
            $length = strlen($space);

            if ($end - $length >= $start && substr_compare($text, $space, $end - $length, $length) === 0) {
                return $length;
            }
        }

        return 0;
    }
}
