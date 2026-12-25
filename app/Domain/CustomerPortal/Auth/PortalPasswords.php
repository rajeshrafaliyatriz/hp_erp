<?php

namespace App\Domain\CustomerPortal\Auth;

use Illuminate\Support\Facades\Hash;

/**
 * The portal's password rules and hashing (docs/customer-portal/CONTRACT.md section 3): 8 to 128 characters, no composition rules, refused when it is a common
 * password or a word about the person. NIST SP 800-63B-4 asks for the WHOLE password to be compared with a blocklist, so a word is refused only on its own or
 * with digits round it, never because it appears somewhere inside a long pass phrase.
 */
final class PortalPasswords
{
    /** The demo password. Refused for everybody except a demo account of a listed organisation. */
    public const DEMO = 'customer';

    /** Passwords people choose most, of 8 characters or more (shorter ones are refused for their length). Compared lower-cased. */
    private const COMMON = [
        '12345678', '123456789', '1234567890', '0123456789', '87654321', '987654321', '11111111', '00000000', '88888888', '12341234', '11223344', '123123123',
        'password', 'password1', 'password12', 'password123', 'password1234', 'passw0rd', 'p@ssword', 'p@ssw0rd', 'p@ssword1', 'pass@123', 'pass@1234', 'password@1',
        'password@123', 'qwertyui', 'qwertyuiop', 'qwerty123', 'qwerty1234', 'qwerty@123', '1qaz2wsx', '1qazxsw2', 'zaq12wsx', '1q2w3e4r', '1q2w3e4r5t',
        'q1w2e3r4', 'asdfghjk', 'asdfghjkl', 'zxcvbnm1', 'abcd1234', 'abc12345', 'abc@1234', 'abc@12345', 'a1b2c3d4', 'abcdefgh', 'abcdefg1', 'iloveyou',
        'iloveyou1', 'sunshine', 'princess', 'football', 'baseball', 'superman', 'starwars', 'trustno1', 'whatever', 'computer', 'internet', 'passport',
        'michelle', 'jennifer', 'liverpool', 'chocolate', 'butterfly', 'welcome1', 'welcome12', 'welcome123', 'welcome@1', 'welcome@123', 'admin123',
        'admin1234', 'admin@123', 'admin12345', 'administrator', 'letmein1', 'letmein123', 'changeme', 'changeme123', 'default123', 'test1234', 'test@123',
        'testing123', 'demo1234', 'demo@123', 'user1234', 'guest1234', 'login123', 'secret123', 'master123', 'monkey123', 'dragon123', 'shadow123',
        'india123', 'india@123', 'bharat123', 'krishna1', 'krishna123', 'ganesha1', 'ganesh123', 'shreeram', 'shivshiv', 'jaishreeram', 'sairam123',
        'customer', 'customer1', 'customer123', 'customer@123',
    ];

    /** A word here is refused alone and with digits or symbols round it ("Welcome2026!"). */
    private const WORDS = ['password', 'passw0rd', 'customer', 'welcome', 'qwerty', 'letmein', 'iloveyou', 'changeme', 'admin', 'portal', 'login', 'secret'];

    /**
     * Why this password is not accepted, or null when it is.
     *
     * @param  array<int, ?string>  $context  what is known about the person: name, e-mail, e-mail local part, mobile, supplier name
     */
    public static function problem(string $password, array $context = []): ?string
    {
        $min = (int) config('portal.password.min', 8);
        $max = (int) config('portal.password.max', 128);
        $length = mb_strlen($password);

        if (! mb_check_encoding($password, 'UTF-8')) {
            return 'Use ordinary letters, numbers and symbols.';
        }

        if ($length < $min) {
            return "Use at least {$min} characters.";
        }

        if ($length > $max) {
            return "Use no more than {$max} characters.";
        }

        $lower = mb_strtolower($password);
        $core = self::core($password);

        if (in_array($lower, self::COMMON, true) || preg_match('/^(.)\1*$/u', $password) === 1) {
            return 'That password is too common. Choose another one.';
        }

        foreach (self::WORDS as $word) {
            if (self::isWordWithDigits($core, $word)) {
                return 'That password is too common. Choose another one.';
            }
        }

        foreach ($context as $value) {
            $word = self::core((string) $value);

            if (mb_strlen($word) >= 3 && self::isWordWithDigits($core, $word)) {
                return 'Do not use your name, e-mail, phone number or your supplier\'s name as the password.';
            }
        }

        return null;
    }

    /**
     * The same rules for one account: a demo account of an organisation listed for demos may use the demo password (section 3).
     *
     * @param  array<int, ?string>  $context  see problem()
     */
    public static function problemFor(object $account, string $password, array $context): ?string
    {
        if ($password === self::DEMO && (int) $account->is_demo === 1 && PortalAccounts::demoTenant((int) $account->sub_institute_id)) {
            return null;
        }

        return self::problem($password, $context);
    }

    public static function hash(string $password): string
    {
        return Hash::make(self::prepared($password));
    }

    /**
     * Whether the password is right. With no stored hash (an unknown login, or an account that has not set a password) it still does one hashing of the same
     * cost and answers false, so the time taken does not tell an attacker which it was.
     */
    public static function check(string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            Hash::make(self::prepared($password));

            return false;
        }

        return Hash::check(self::prepared($password), $hash);
    }

    /**
     * bcrypt reads only the first 72 bytes of what it is given, and the contract allows 128 characters. The password is first turned into 64 characters that
     * depend on every one of them, so none is silently ignored.
     */
    private static function prepared(string $password): string
    {
        return base64_encode(hash_hmac('sha384', $password, 'g2g-portal-password', true));
    }

    /** Lower-case letters and digits only: "P@tel 2025!" and "ptel2025" are compared as the same thing. */
    private static function core(string $value): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($value)) ?? '';
    }

    private static function isWordWithDigits(string $core, string $word): bool
    {
        return $core === $word || preg_match('/^\d{0,8}' . preg_quote($word, '/') . '\d{0,8}$/u', $core) === 1;
    }
}
