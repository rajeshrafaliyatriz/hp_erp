<?php

namespace App\Domain\Signals\Opportunities;

/**
 * Scores found contacts so ONE can be marked primary for the organisation. Pure: no database, no network.
 *
 * What counts: how well the title fits the roles the signal calls for, how complete the contact is (email, phone, LinkedIn, a name), how authoritative the page
 * it came from is (the organisation's own website over LinkedIn over anything else) and its verification tier. A contact that cannot be reached by any
 * channel or that has opted out is never chosen, and neither is a company profile page row (Facebook / Instagram / LinkedIn company page).
 */
final class ContactRanker
{
    /**
     * @param array<string, mixed> $c  a contact row (stored or freshly found)
     * @param list<string> $roles  the roles the signal calls for, most relevant first
     */
    public static function score(array $c, array $roles = [], ?string $orgDomain = null): int
    {
        $score = 0;
        $designation = strtolower((string) ($c['designation'] ?? ''));
        if ($designation !== '') {
            $best = 0;
            foreach (array_values($roles) as $i => $role) {
                $r = strtolower(trim($role));
                if ($r !== '' && (str_contains($designation, $r) || str_contains($r, $designation))) {
                    $best = max($best, 40 - 6 * $i);   // the first role asked for is worth the most
                }
            }
            $score += $best > 0 ? $best : (preg_match(ContactResearcher::DECISION_ROLE, $designation) === 1 ? 8 : 0);
        }
        $score += ! empty($c['email']) ? 12 : 0;
        $score += ! empty($c['phone']) ? 10 : 0;
        $score += ! empty($c['linkedin_url']) ? 4 : 0;
        $score += ! empty($c['full_name']) ? 6 : 0;

        $source = (string) (($c['source_url'] ?? '') ?: ($c['email_source_url'] ?? ''));
        $host = ContactResearcher::hostOf($source);
        if ($host !== null && ContactResearcher::hostMatches($host, $orgDomain)) {
            $score += 10;
        } elseif ($host !== null && preg_match('/(^|\.)linkedin\.com$/i', $host)) {
            $score += 5;
        } elseif ($source !== '') {
            $score += 2;
        }

        $score += match ((string) ($c['verification_status'] ?? '')) {
            ContactVerifier::VERIFIED => 10, ContactVerifier::PERSONAL => -2, default => 0,
        };

        return $score;
    }

    /** May this contact be the primary one at all? */
    public static function eligible(array $c): bool
    {
        if (str_starts_with((string) ($c['designation'] ?? ''), 'Company ')) {
            return false;
        }
        if (empty($c['email']) && empty($c['phone']) && empty($c['full_name']) && empty($c['linkedin_url'])) {
            return false;
        }
        if (in_array((string) ($c['consent_status'] ?? 'unknown'), ['opted_out', 'suppressed'], true) || ! empty($c['suppressed_at'])) {
            return false;
        }

        return true;
    }

    /**
     * The best contact of the list, or null when none is eligible. A named person beats the organisation's general line; ties keep the list order.
     *
     * @param list<array<string, mixed>> $contacts
     * @param list<string> $roles
     * @return array<string, mixed>|null
     */
    public static function best(array $contacts, array $roles = [], ?string $orgDomain = null): ?array
    {
        $best = null;
        $bestScore = PHP_INT_MIN;
        foreach ($contacts as $c) {
            if (! self::eligible($c)) {
                continue;
            }
            $s = self::score($c, $roles, $orgDomain);
            if ($s > $bestScore) {
                $best = $c;
                $bestScore = $s;
            }
        }

        return $best;
    }
}
