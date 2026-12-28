<?php

namespace App\Domain\CustomerPortal\Auth;

/**
 * What a customer signs in with: an e-mail address or a mobile number, written ONE way (docs/customer-portal/CONTRACT.md section 3).
 *
 * The same functions read the contact when an account is made and read what is typed at sign-in, so "98765 43210" and "+91 98765-43210" are one login and a
 * changed contact is told apart from a re-typed one.
 */
final class LoginId
{
    public const EMAIL = 'login_email';

    public const MOBILE = 'login_mobile';

    /** Lower-cased e-mail, or null when it is not an address (or would not fit the column). */
    public static function email(?string $raw): ?string
    {
        $value = mb_strtolower(trim((string) $raw));

        if ($value === '' || mb_strlen($value) > 191 || filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            return null;
        }

        return $value;
    }

    /** Digits only: a leading "00" dropped, a 10-digit number (or an 11-digit one starting "0") given the default country code. Null when it is not a phone number. */
    public static function mobile(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        $code = preg_replace('/\D+/', '', (string) config('portal.default_country_code', '91')) ?? '';

        if (strlen($digits) === 10) {
            $digits = $code . $digits;
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = $code . substr($digits, 1);
        }

        // Fewer than 8 digits is an extension or a fragment, more than 15 is two numbers in one box (E.164 stops at 15): neither becomes a login.
        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * What was typed in the sign-in box.
     *
     * @return array{0: string, 1: string}|null [the column it is looked up in, the normalised value], or null when it is neither
     */
    public static function fromInput(?string $raw): ?array
    {
        $raw = trim((string) $raw);

        if (str_contains($raw, '@')) {
            $email = self::email($raw);

            return $email === null ? null : [self::EMAIL, $email];
        }

        $mobile = self::mobile($raw);

        return $mobile === null ? null : [self::MOBILE, $mobile];
    }

    /** A hint for the activation screen: enough to recognise the login, not enough to learn it. */
    public static function mask(?string $email, ?string $mobile): ?string
    {
        if ($email !== null && $email !== '') {
            [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

            return mb_substr($local, 0, 1) . '***@' . $domain;
        }

        if ($mobile !== null && $mobile !== '') {
            return str_repeat('*', max(0, strlen($mobile) - 4)) . substr($mobile, -4);
        }

        return null;
    }
}
