<?php

namespace App\Domain\Communication\Core;

/**
 * Who a message may reach while the safety floor or a sandbox organisation is holding everything else back (CONTRACT.md section 6).
 *
 * Pure: the entries arrive as arguments (the lead reads them from config, which reads the two local .env keys), so a test needs no application.
 *
 * An e-mail entry is a full address (`asha@example.com`) or a domain (`@example.com` or `example.com`); case does not matter; a domain entry matches THAT exact
 * domain only (`example.com` does not match `evil-example.com` or `example.com.evil.net`). This is the same rule as `App\Support\MailGate::addressOnAllowlist`,
 * restated here so the domain layer depends on nothing; a test pins the two together.
 *
 * Fail closed: an unknown channel is never allowed, an unreadable address or number is never allowed, and an empty list allows nobody.
 */
final class Allowlist
{
    /** @param  array<int, string>  $entries */
    public static function emailAllowed(string $address, array $entries): bool
    {
        $address = strtolower(trim($address));
        $at = strrpos($address, '@');

        if ($at === false || $at === 0 || $at === strlen($address) - 1) {
            return false;
        }

        $domain = substr($address, $at + 1);

        foreach ($entries as $entry) {
            $entry = strtolower(trim((string) $entry));

            if ($entry === '') {
                continue;
            }

            if (str_contains($entry, '@') && ! str_starts_with($entry, '@')) {
                if ($entry === $address) {
                    return true;
                }

                continue;
            }

            if (ltrim($entry, '@') === $domain) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<int, string>  $entries  numbers in any common writing; both sides are normalised before they are compared */
    public static function phoneAllowed(string $raw, array $entries): bool
    {
        $number = Phone::normalise($raw);

        if ($number === null) {
            return false;
        }

        foreach ($entries as $entry) {
            $entry = Phone::normalise((string) $entry);

            if ($entry !== null && $entry === $number) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  string  $channel  email | sms | whatsapp | inapp | push
     * @param  array<int, string>  $emails
     * @param  array<int, string>  $phones
     */
    public static function allows(string $channel, string $address, array $emails, array $phones): bool
    {
        return match ($channel) {
            'email' => self::emailAllowed($address, $emails),
            'sms', 'whatsapp' => self::phoneAllowed($address, $phones),
            // An in-app notice never leaves the product: it is the product talking to its own user.
            'inapp' => true,
            // Push has no address an allowlist can recognise yet, so it is held wherever the allowlist matters.
            default => false,
        };
    }
}
