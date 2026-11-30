<?php

namespace App\Domain\Signals\Opportunities;

/**
 * Verification tiers for a found contact. Nothing is ever assumed verified: a value is `verified` only when the page that printed it belongs to the
 * organisation itself (or, for an email, when its domain is the organisation's own domain AND the page was about this organisation).
 *
 *   verified         the value was printed on the organisation's OWN website, or it is an address at the organisation's own domain found on a page about it
 *   generic          a clearly generic mailbox (info@, admin@, office@, contact@ ...) at any domain: a shared inbox, not a person. Role mailboxes such as principal@ are NOT generic
 *   personal_domain  a free-mail address (gmail, yahoo, outlook ...): may belong to anyone, never verified
 *   unverified       everything else
 *
 * Pure functions: no database, no network.
 */
final class ContactVerifier
{
    public const VERIFIED = 'verified';
    public const GENERIC = 'generic';
    public const PERSONAL = 'personal_domain';
    public const UNVERIFIED = 'unverified';

    /** Every value this class can return (verification_status is VARCHAR(20): all fit). */
    public const ALL = [self::VERIFIED, self::GENERIC, self::PERSONAL, self::UNVERIFIED];

    /** Shared-inbox local parts. principal@, hr@, admissions@, accounts@ ... are role mailboxes and deliberately absent. */
    private const GENERIC_LOCALS = ['info', 'admin', 'office', 'contact', 'contactus', 'support', 'hello', 'hi', 'mail', 'enquiry', 'enquiries', 'inquiry', 'inquiries',
        'general', 'reception', 'helpdesk', 'webmaster', 'sales', 'care', 'feedback'];

    /** Exact free-mail domains, plus the brands that have one per country (yahoo.co.in, outlook.in, hotmail.co.uk ...). */
    private const FREE_DOMAINS = '/^((gmail|googlemail|ymail|rocketmail|rediffmail|aol|icloud|protonmail|proton|zohomail|yandex|fastmail|msn)\.(com|me|in|ru|net)|mail\.com|gmx\.(com|net|de)|me\.com|(yahoo|outlook|hotmail|live)\.[a-z]{2,3}(\.[a-z]{2})?)$/i';

    public static function isGenericMailbox(string $email): bool
    {
        $local = strtolower((string) strstr($email, '@', true));

        return in_array($local, self::GENERIC_LOCALS, true);
    }

    public static function isFreeMail(string $email): bool
    {
        return preg_match(self::FREE_DOMAINS, strtolower((string) substr((string) strrchr($email, '@'), 1))) === 1;
    }

    /** @param bool $aboutOrg the page the email came from was judged to be about this organisation */
    public static function email(?string $email, ?string $sourceUrl, ?string $orgDomain, bool $aboutOrg = false): string
    {
        $email = trim((string) $email);
        if ($email === '' || ! str_contains($email, '@')) {
            return self::UNVERIFIED;
        }
        if (self::isFreeMail($email)) {
            return self::PERSONAL;
        }
        if (self::isGenericMailbox($email)) {
            return self::GENERIC;
        }
        $emailDomain = strtolower((string) substr(strrchr($email, '@'), 1));
        $ownEmail = ContactResearcher::hostMatches($emailDomain, $orgDomain);
        $ownPage = ContactResearcher::hostMatches(ContactResearcher::hostOf($sourceUrl), $orgDomain);

        return $ownEmail && ($ownPage || $aboutOrg) ? self::VERIFIED : self::UNVERIFIED;
    }

    /** A phone is verified only when it was printed on the organisation's own website. */
    public static function phone(?string $phone, ?string $sourceUrl, ?string $orgDomain): string
    {
        if (SignalContact::normalisePhone($phone) === null) {
            return self::UNVERIFIED;
        }

        return ContactResearcher::hostMatches(ContactResearcher::hostOf($sourceUrl), $orgDomain) ? self::VERIFIED : self::UNVERIFIED;
    }

    /**
     * The status stored for a whole contact. The email decides when there is one (a generic mailbox or a free-mail address keeps that label even if a phone
     * was verified); otherwise the phone; a LinkedIn-only or name-only contact stays unverified (a result naming the organisation is still only a search result).
     *
     * @param array<string, mixed> $c
     */
    public static function forContact(array $c, ?string $orgDomain, bool $aboutOrg = false): string
    {
        $email = trim((string) ($c['email'] ?? ''));
        $phoneStatus = self::phone($c['phone'] ?? null, ($c['phone_source_url'] ?? null) ?: ($c['source_url'] ?? null), $orgDomain);
        if ($email !== '') {
            $status = self::email($email, ($c['email_source_url'] ?? null) ?: ($c['source_url'] ?? null), $orgDomain, $aboutOrg);

            return $status === self::UNVERIFIED && $phoneStatus === self::VERIFIED ? self::VERIFIED : $status;
        }

        return $phoneStatus;
    }
}
