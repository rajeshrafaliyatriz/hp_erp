<?php

namespace App\Domain\Communication\Core;

/**
 * One way to write a mobile number, so "9XXXXXXXXX", "+91 9XXXX XXXXX", "09XXXXXXXXX" and WhatsApp's "919XXXXXXXXX" are the same person when an allowlist,
 * a suppression list or a consent record is compared.
 *
 * E.164: a plus sign, the country code and the number, 8 to 15 digits, never starting with 0. A number written WITHOUT a plus sign is read as Indian only when it
 * can only be an Indian mobile (ten digits starting 6 to 9, optionally behind a 0 or 91): the product's organisations are in India, and guessing a country for any
 * other bare number would put a message in the wrong country. Anything else returns null, and a null is a refusal ("bad address"), never a guess.
 */
final class Phone
{
    public static function normalise(string $raw): ?string
    {
        $raw = trim($raw);
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($raw, '+') || str_starts_with($raw, '00')) {
            $digits = str_starts_with($raw, '00') ? substr($digits, 2) : $digits;

            return self::valid($digits) ? '+' . $digits : null;
        }

        $length = strlen($digits);

        if ($length === 10 && preg_match('/^[6-9]/', $digits)) {
            return '+91' . $digits;
        }

        if ($length === 11 && preg_match('/^0[6-9]/', $digits)) {
            return '+91' . substr($digits, 1);
        }

        if ($length === 12 && preg_match('/^91[6-9]/', $digits)) {
            return '+' . $digits;
        }

        return null;
    }

    private static function valid(string $digits): bool
    {
        $length = strlen($digits);

        return $length >= 8 && $length <= 15 && $digits[0] !== '0';
    }
}
