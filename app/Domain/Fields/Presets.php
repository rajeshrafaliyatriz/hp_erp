<?php

namespace App\Domain\Fields;

/**
 * The ready-made formats a field can be told to follow. One place, so the server and the browser agree on what "a phone number" is.
 *
 * - `phone`: an optional leading `+`, then digits, spaces, `(`, `)` and `-`; 7 to 15 digits (formatting characters do not count).
 * - `email`: PHP's `filter_var(FILTER_VALIDATE_EMAIL)`. The server is the authority; the browser may only be stricter.
 * - `pincode`: exactly six digits 0-9.
 * - `pan`: five capital letters, four digits, one capital letter (`ABCDE1234F`). No case folding: a lower-case PAN is refused.
 *
 * `matches()` expects the value already trimmed and non-empty (an empty answer is the caller's business: "required" is a separate rule).
 */
final class Presets
{
    public const PHONE = 'phone';

    public const EMAIL = 'email';

    public const PINCODE = 'pincode';

    public const PAN = 'pan';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::PHONE, self::EMAIL, self::PINCODE, self::PAN];
    }

    /** The preset's name in canonical form (lower case, trimmed), or null when none is set. */
    public static function clean(?string $preset): ?string
    {
        if ($preset === null) {
            return null;
        }

        $preset = strtolower(trim($preset));

        return $preset === '' ? null : $preset;
    }

    public static function isKnown(?string $preset): bool
    {
        $preset = self::clean($preset);

        return $preset !== null && in_array($preset, self::all(), true);
    }

    /** Does this (trimmed) value follow the preset? An unknown preset matches nothing: it fails closed. */
    public static function matches(string $preset, string $value): bool
    {
        return match (self::clean($preset)) {
            self::PHONE => self::isPhone($value),
            self::EMAIL => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            self::PINCODE => preg_match('/^[0-9]{6}$/D', $value) === 1,
            self::PAN => preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/D', $value) === 1,
            default => false,
        };
    }

    /** The plain sentence to show when a value does not follow the preset. */
    public static function message(string $preset): string
    {
        return match (self::clean($preset)) {
            self::PHONE => 'Enter a phone number such as +91 98765 43210.',
            self::EMAIL => 'Enter an email address such as name@example.com.',
            self::PINCODE => 'Enter a 6-digit PIN code.',
            self::PAN => 'Enter a PAN such as ABCDE1234F.',
            default => 'Does not match the required format.',
        };
    }

    private static function isPhone(string $value): bool
    {
        $digits = preg_match_all('/[0-9]/', $value);

        return $digits !== false && $digits >= 7 && $digits <= 15 && preg_match('/^\+?[0-9 ()\-]+$/D', $value) === 1;
    }
}
