<?php

namespace App\Domain\Signals\Opportunities;

/**
 * The honest, separate facts behind a contact's verification tier. `verification_status` (ContactVerifier) stays the single stored tier; this class adds
 * the reasons, WITHOUT claiming more than was checked:
 *
 *   provenance          where the value was printed (page URL) and whether that page is the organisation's own domain
 *   domain_association  confirmed | weak | unknown : is the domain really THIS organisation's? `confirmed` only with strong identity evidence (the
 *                       organisation's own stored website, or a search hit whose text agrees on the name AND the place). A first search result is `weak`.
 *   email_syntax        valid | invalid | none
 *   mailbox_check       always `not_performed` here: nothing in this module contacts a mail server
 *   deliverability      always `not_assessed`: never claimed without a real check
 *
 * Pure functions: no database, no network.
 */
final class ContactTrust
{
    public const CONFIRMED = 'confirmed';
    public const WEAK = 'weak';
    public const UNKNOWN = 'unknown';

    /**
     * Strong identity evidence for a domain found by search: the text of the hit agrees on the (distinctive) name AND on the place.
     * With no known place there is no second signal, so the result stays weak.
     */
    public static function searchHitConfirms(string $location, string $hitText): bool
    {
        $tokens = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower($location)), fn ($w) => strlen($w) >= 4));
        if ($tokens === []) {
            return false;
        }
        $hay = ' ' . trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($hitText))) . ' ';
        foreach ($tokens as $t) {
            if (str_contains($hay, ' ' . $t . ' ')) {
                return true;
            }
        }

        return false;
    }

    /** The stored tier may be `verified` only on a confirmed domain association; a weak or unknown one caps it at unverified. */
    public static function cap(string $status, string $association): string
    {
        return $status === ContactVerifier::VERIFIED && $association !== self::CONFIRMED ? ContactVerifier::UNVERIFIED : $status;
    }

    /**
     * @param array<string, mixed> $c a contact with its final verification_status
     * @return array{provenance: string, domain_association: string, email_syntax: string, mailbox_check: string, deliverability: string, reasons: list<string>}
     */
    public static function detail(array $c, ?string $orgDomain, string $association): array
    {
        $email = trim((string) ($c['email'] ?? ''));
        $syntax = $email === '' ? 'none' : (filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? 'valid' : 'invalid');
        $status = (string) ($c['verification_status'] ?? ContactVerifier::UNVERIFIED);
        $src = ($c['email_source_url'] ?? null) ?: ($c['source_url'] ?? null);
        $ownPage = ContactResearcher::hostMatches(ContactResearcher::hostOf($src), $orgDomain);
        $emailDomain = $email !== '' && str_contains($email, '@') ? strtolower((string) substr(strrchr($email, '@'), 1)) : null;
        $atOrgDomain = ContactResearcher::hostMatches($emailDomain, $orgDomain);

        $reasons = [];
        if ($email !== '') {
            if ($status === ContactVerifier::VERIFIED) {
                $reasons[] = 'Email domain matches the organisation\'s own confirmed website.';
            } elseif ($status === ContactVerifier::PERSONAL) {
                $reasons[] = 'Free-mail address: it may belong to anyone.';
            } elseif ($status === ContactVerifier::GENERIC) {
                $reasons[] = 'Shared inbox (such as info@), not a named person.';
            } elseif ($atOrgDomain && $association !== self::CONFIRMED) {
                $reasons[] = 'Email domain matches a website that is only a probable match for this organisation, not confirmed.';
            } else {
                $reasons[] = 'Email domain is not shown to be the organisation\'s own domain.';
            }
            $reasons[] = $syntax === 'valid' ? 'Address format is valid.' : 'Address format is not valid.';
        }
        $reasons[] = 'Mailbox not checked; delivery is not guaranteed.';

        return ['provenance' => $src ? ($ownPage ? 'organisation_own_page' : 'third_party_page') : 'none', 'domain_association' => $association,
            'email_syntax' => $syntax, 'mailbox_check' => 'not_performed', 'deliverability' => 'not_assessed', 'reasons' => $reasons];
    }
}
