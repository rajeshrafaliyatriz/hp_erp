<?php

namespace App\Domain\Signals\Opportunities;

/**
 * Finds publicly listed contacts for the organisation behind a signal, using the web-search provider G2G already has (Tavily).
 *
 * Ported from the free enrichment steps of the Company Sales Intelligence Platform (find a person by role and company, find a published phone,
 * find a published email at the company's domain), with two deliberate differences:
 *   - it NEVER generates "pattern guess" emails (first.last@domain). A value is returned only if a search result printed it, together with that
 *     result's URL;
 *   - a result is used only if it is about THIS organisation (its domain, or its name in the result), and a person only if their title is a
 *     decision-maker role, so unrelated employees of other companies are not returned.
 *
 * Nothing is assumed verified: every contact carries the page it came from and a `verification_status` tier from ContactVerifier (verified only when printed on the
 * organisation's own site; generic mailboxes and free-mail addresses are labelled as such). It first reuses what is already known and reads the organisation's own
 * pages (no search credits), and searches only for what is still missing.
 * It does not read or change a signal, its qualification or its score, and a search failure only means fewer (or no) contacts.
 */
final class ContactResearcher
{
    /**
     * Titles that make someone a person worth contacting about a purchase. A bare "Manager", "Officer" or "Head" is NOT enough (a "Sales Manager", an "HR Officer" or a
     * "Head of Marketing" does not decide on a school system); a head counts only as the head of the school or organisation or of a function that buys (administration,
     * operations, IT, procurement), and a system or network administrator is not the school's administrator.
     */
    public const DECISION_ROLE = '/\b(principal|vice[\s\-]?principal|director|founder|co[\s\-]?founder|owner|ceo|chief|managing director|md|chairman|chairperson|chair|trustee|correspondent|president|vice[\s\-]?president|vp|head[\s\-]?master|head[\s\-]?mistress|head[\s\-]?teacher|head of (?:the )?(?:school|institution|institute|organi[sz]ation|company|college|campus|administration|operations|it|technology|procurement|purchasing|admissions|academics)|(?:establishment|institution|institute|school|college|campus|organi[sz]ation|company|office|unit|branch|centre|center) head|(?<!system\s)(?<!network\s)(?<!database\s)(?<!server\s)administrator|secretary|commissioner|registrar|dean|cto|coo|cfo|general manager|managing partner|executive officer|executive director)\b/i';

    /** Hosts that list many organisations or only carry a profile: never taken as the organisation's own website. */
    private const NOT_A_WEBSITE = '/(^|\.)(linkedin|facebook|instagram|youtube|twitter|x|wikipedia|justdial|indiamart|sulekha|glassdoor|naukri|ambitionbox|zaubacorp|tofler|crunchbase|yellowpages|schoolmykids|eduvidya|shiksha|careers360|collegedunia|google|bing|pinterest|quora|medium)\.[a-z.]+$/i';

    private const COMPANY_NOISE = ['school', 'schools', 'public', 'pvt', 'ltd', 'private', 'limited', 'the', 'of', 'and', 'group', 'international', 'education', 'educational', 'institute', 'institutions', 'academy', 'senior', 'secondary', 'college', 'university', 'trust', 'society'];

    public const AUTO_NOTE = "Automatic lookups read the organisation's own pages only; press Find contacts to search the web.";

    private int $searches = 0;

    /** @var int how many searches failed (provider error), so the caller can tell "found nothing" from "could not search". */
    public int $failures = 0;

    /** What the last research() call did, for the attempt summary: reuse, own pages read, searches skipped and why. No secrets. @var array<string, mixed> */
    public array $report = [];

    public function __construct(private ?WebSearchProvider $search = null, private int $maxSearches = 6, private ?OwnPageReader $pages = null)
    {
    }

    private function canSearch(): bool
    {
        return $this->search !== null && $this->search->isConfigured();
    }

    /**
     * The titles to look for, most relevant first: the signal's own "likely stakeholder", then titles that fit the kind of organisation (a school is
     * approached through its principal; a government body or a company through its head and its administration), then the configured extras.
     *
     * @param  list<string>  $extra
     * @return list<string>
     */
    public static function rolesFor(?string $organisationType, ?string $companyName, ?string $stakeholder, array $extra = []): array
    {
        $hay = strtolower(trim((string) $organisationType . ' ' . (string) $companyName));
        $byType = match (true) {
            preg_match('/school|college|universit|institut|educat|academy|vidyal|shiksha/', $hay) === 1 => ['Principal', 'Director', 'Founder'],
            // A company or a government body is approached through its head AND through whoever runs HR, so the second title searched is always the HR head.
            preg_match('/gov|psu|public sector|municipal|corporation|department|authority|board|ministry|commission|nigam|parishad|limited|\bltd\b/', $hay) === 1 => ['Managing Director', 'HR Head', 'Chairman', 'General Manager'],
            default => ['CEO', 'HR Head', 'Managing Director', 'Director'],
        };
        $stake = $stakeholder !== null ? trim(preg_replace('/\s+/', ' ', $stakeholder)) : '';

        return array_values(array_unique(array_filter(array_merge($stake !== '' && mb_strlen($stake) <= 60 ? [$stake] : [], $byType, $extra))));
    }

    public function searchesUsed(): int
    {
        return $this->searches;
    }

    /**
     * Order of work, cheapest first: (1) what we already know, (2) the organisation's own pages (no credits), (3) paid searches for only what is still missing.
     * After (1) and again after (2), if what we have is enough (see KnownContacts::assess) the searches are skipped altogether.
     *
     * @param  array{company_name: string, website?: ?string, location?: ?string, roles?: list<string>, known?: list<array<string, mixed>>, enough_contacts?: int, min_decision_makers?: int}  $ctx
     *         `known` = contacts already known for this organisation (KnownContacts::gather); they decide what is missing and are NOT returned
     * @return list<array<string, mixed>>  NEW contacts, each with only the fields that were actually found, and its verification_status
     */
    public function research(array $ctx): array
    {
        $this->report = ['reused' => ['saved' => 0, 'crm' => 0, 'signal' => 0], 'pages_read' => 0, 'pages_attempted' => 0, 'page_notes' => [], 'searches_skipped' => null];
        $company = trim((string) ($ctx['company_name'] ?? ''));
        if ($company === '' || (! $this->canSearch() && $this->pages === null)) {
            return [];
        }
        $location = trim((string) ($ctx['location'] ?? ''));
        $domain = self::domainOf($ctx['website'] ?? null);
        $website = $domain !== null ? ($ctx['website'] ?: 'https://' . $domain) : null;
        // The organisation's own stored website is strong identity evidence; a domain found by search is only as strong as findWebsite says.
        $association = $domain !== null ? ContactTrust::CONFIRMED : ContactTrust::UNKNOWN;
        $known = array_values(array_filter((array) ($ctx['known'] ?? []), 'is_array'));
        $threshold = (int) ($ctx['enough_contacts'] ?? 3);
        $minDm = max(1, (int) ($ctx['min_decision_makers'] ?? 2));
        foreach ($known as $k) {
            $o = (string) ($k['origin'] ?? 'saved');
            $this->report['reused'][$o] = ($this->report['reused'][$o] ?? 0) + 1;
        }

        $contacts = [];
        $assess = function () use (&$contacts, $known, $threshold): array {   // by reference: it must see contacts found after it was defined
            return KnownContacts::assess(array_merge($known, $contacts), $threshold);
        };

        // 0. Reuse before anything else: what is already saved, printed in the signal, or in the CRM for this same organisation.
        if ($known !== [] && $assess()['enough']) {
            $this->report['searches_skipped'] = 'Enough contacts were already known (a reachable decision-maker and the organisation\'s own contact line), so no search was made.';

            return [];
        }

        // Free-only run (automatic lookup): no paid search at all, so a missing website is not searched for either.
        $freeOnly = ! empty($ctx['free_only']);

        // 1. The organisation's own website, when the signal did not carry one (source: get_company_website_info).
        if ($domain === null && ! $freeOnly) {
            [$domain, $website, $association] = $this->findWebsite($company, $location);
        }

        // 1b. The organisation's own pages, read directly: no search credits.
        if ($domain !== null && $this->pages !== null) {
            foreach ($this->pages->read((string) $website, $domain) as $c) {
                $contacts[] = $c + ['website' => $website, 'location' => $location ?: null];
            }
            $this->report['pages_read'] = count($this->pages->pages);
            $this->report['pages_attempted'] = $this->pages->attempts;
            $this->report['page_notes'] = array_slice($this->pages->notes, 0, 6);
            $this->report['pages'] = array_slice($this->pages->pages, 0, 6);
            if ($assess()['enough']) {
                $this->report['searches_skipped'] = 'The organisation\'s own pages gave enough contacts (a reachable decision-maker and its contact line), so no further search was made.';

                return $this->finish($contacts, $domain, $association);
            }
        }

        if ($freeOnly) {
            $this->report['searches_skipped'] = self::AUTO_NOTE;

            return $this->finish($contacts, $domain, $association);
        }

        // 2. The organisation's published contact line: phone and email printed on its own pages (source: find_phone_free / find_email_free). Only when it is still missing.
        if (! $assess()['org_line'] && ($org = $this->organisationContact($company, $domain, $location)) !== null) {
            $contacts[] = $org + ['website' => $website, 'location' => $location ?: null, '_about' => true];
        }

        // 2b. The organisation's own public profile pages (LinkedIn company page, Facebook, Instagram): only addresses a search result returned, and only for a result about THIS organisation.
        $hasLinkedIn = false;
        foreach ($known as $k) {
            $hasLinkedIn = $hasLinkedIn || (! empty($k['linkedin_url']) && str_starts_with((string) ($k['designation'] ?? ''), 'Company LinkedIn'));
        }
        if (! $hasLinkedIn) {
            foreach ($this->socialProfiles($company, $domain, $location) as $profile) {
                $contacts[] = $profile + ['website' => $profile['website'] ?? $website, 'location' => $location ?: null];
            }
        }

        // 3. Decision-makers by role (source: find_contact_person_free), only while fewer than $minDm are known; then a published email for each at the company domain.
        $have = [];
        foreach (array_merge($known, $contacts) as $c) {
            if (! empty($c['full_name'])) {
                $have[strtolower((string) $c['full_name'])] = true;
            }
        }
        $namedDm = $assess()['named_decision_makers'];
        $found = [];
        if ($namedDm < $minDm) {
            foreach (array_slice(array_values(array_unique(array_filter(array_map('trim', $ctx['roles'] ?? [])))), 0, 3) as $role) {
                foreach ($this->peopleForRole($company, $domain, $location, $role) as $p) {
                    $k = strtolower($p['full_name']);
                    if (! isset($have[$k])) {
                        $found[$k] ??= $p;
                    }
                }
                if (count($found) + $namedDm >= 3) {
                    break;
                }
            }
        } else {
            $this->report['role_search_skipped'] = 'Decision-makers were already known.';
        }
        // Who still needs an email: people read from the own pages, people just found, then known saved people with no email. At most two lookups.
        $needEmail = [];
        foreach ($contacts as $i => $c) {
            if (! empty($c['full_name']) && empty($c['email'])) {
                $needEmail[] = ['at' => $i, 'name' => $c['full_name']];
            }
        }
        foreach ($found as $k => $p) {
            $needEmail[] = ['found' => $k, 'name' => $p['full_name']];
        }
        foreach ($known as $k) {
            if (($k['origin'] ?? '') === 'saved' && ! empty($k['full_name']) && empty($k['email'])) {
                $needEmail[] = ['known' => $k, 'name' => $k['full_name']];
            }
        }
        $emailLookups = 0;
        foreach ($needEmail as $n) {
            if ($domain === null || $emailLookups >= 2) {
                break;
            }
            $emailLookups++;
            if (($hit = $this->emailFor((string) $n['name'], $domain)) === null) {
                continue;
            }
            if (isset($n['at'])) {
                $contacts[$n['at']] += ['email' => $hit['email'], 'email_source_url' => $hit['url'], '_about' => true];
            } elseif (isset($n['found'])) {
                $found[$n['found']] += ['email' => $hit['email'], 'email_source_url' => $hit['url'], '_about' => true];
            } else {
                $k = $n['known'];   // the same person already saved: sent back with what identifies them so the store completes that row, not a second one
                $contacts[] = array_filter(['full_name' => $k['full_name'], 'designation' => $k['designation'] ?? null, 'linkedin_url' => $k['linkedin_url'] ?? null,
                    'source_url' => $k['source_url'] ?? null, 'email' => $hit['email'], 'email_source_url' => $hit['url'], 'website' => $website, 'location' => $location ?: null, '_about' => true],
                    fn ($v) => $v !== null && $v !== '');
            }
        }
        foreach ($found as $p) {
            $contacts[] = $p + ['website' => $website, 'location' => $location ?: null];
        }

        return $this->finish($contacts, $domain, $association);
    }

    /**
     * Keeps only contacts with something to show, and stamps each with its verification tier (never assumed verified).
     *
     * @param  list<array<string, mixed>>  $contacts
     * @return list<array<string, mixed>>
     */
    private function finish(array $contacts, ?string $domain, string $association = ContactTrust::UNKNOWN): array
    {
        $out = [];
        foreach ($contacts as $c) {
            $about = ! empty($c['_about']);
            unset($c['_about']);
            if (! (! empty($c['email']) || ! empty($c['phone']) || ! empty($c['full_name']) || ! empty($c['linkedin_url'])
                || (! empty($c['source_url']) && ! empty($c['website']) && str_starts_with((string) ($c['designation'] ?? ''), 'Company ')))) {
                continue;
            }
            $c['verification_status'] = ContactTrust::cap(ContactVerifier::forContact($c, $domain, $about), $association);
            // Additive honest detail (provenance / domain association / syntax / mailbox / deliverability). Not a stored column: see ContactTrust.
            $c['verification_detail'] = ContactTrust::detail($c, $domain, $association);
            $out[] = $c;
        }

        return $out;
    }

    /** @return array{0: ?string, 1: ?string, 2: string} domain, website URL and the association strength (confirmed only when the hit also agrees on the place; else weak) */
    private function findWebsite(string $company, string $location): array
    {
        foreach ($this->query(trim("{$company} official website {$location}"), []) as $r) {
            $host = self::hostOf($r['url']);
            if ($host === null || preg_match(self::NOT_A_WEBSITE, $host) === 1) {
                continue;
            }
            if ($this->mentionsCompany($company, $r['title'] . ' ' . $host)) {
                $assoc = ContactTrust::searchHitConfirms($location, $r['title'] . ' ' . $r['excerpt']) ? ContactTrust::CONFIRMED : ContactTrust::WEAK;

                return [self::domainOf($r['url']), (string) preg_replace('~^(https?://[^/]+).*$~i', '$1', $r['url']), $assoc];
            }
        }

        return [null, null, ContactTrust::UNKNOWN];
    }

    /** @return ?array<string, mixed> */
    private function organisationContact(string $company, ?string $domain, string $location): ?array
    {
        $results = $this->query(trim("{$company} contact us phone number email {$domain} {$location}"), $domain !== null ? ['include_domains' => [$domain]] : []);
        $emails = $phones = [];
        foreach ($results as $r) {
            $own = $domain !== null && self::hostMatches(self::hostOf($r['url']), $domain);
            $about = $own || $this->mentionsCompany($company, $r['title'] . ' ' . $r['excerpt']);
            if (! $about) {
                continue;
            }
            $found = SignalContact::extract($r['title'] . "\n" . $r['excerpt']);
            foreach ($found['emails'] as $e) {
                $ed = strtolower(substr(strrchr($e, '@'), 1));
                if ($own || ($domain !== null && self::hostMatches($ed, $domain))) {
                    $emails[strtolower($e)] ??= ['email' => $e, 'url' => $r['url'], 'on_domain' => $domain !== null && self::hostMatches($ed, $domain)];
                }
            }
            foreach ($found['phones'] as $p) {
                $phones[$p] ??= ['phone' => $p, 'url' => $r['url']];
            }
        }
        if ($emails === [] && $phones === []) {
            return null;
        }
        usort($emails, fn ($a, $b) => (int) $b['on_domain'] <=> (int) $a['on_domain']);
        $email = $emails[0] ?? null;
        $phone = array_values($phones)[0] ?? null;

        return array_filter([
            'full_name' => null, 'designation' => 'Organisation contact (published)',
            'email' => $email['email'] ?? null, 'email_source_url' => $email['url'] ?? null,
            'phone' => $phone['phone'] ?? null, 'phone_source_url' => $phone['url'] ?? null,
            'source_url' => ($email['url'] ?? null) ?: ($phone['url'] ?? null), 'role_searched' => 'organisation',
        ], fn ($v) => $v !== null);
    }

    /**
     * The organisation's own LinkedIn company page, Facebook page and Instagram account, from one search. A result counts only if it is a PROFILE address
     * (not a post, a share link or a login page) and its title, text or address names this organisation. Nothing is guessed or built from the name.
     *
     * @return list<array<string, mixed>>
     */
    private function socialProfiles(string $company, ?string $domain, string $location): array
    {
        $out = [];
        $seen = [];
        foreach ($this->query(trim("\"{$company}\" official LinkedIn Facebook Instagram page {$location}"), []) as $r) {
            $host = self::hostOf($r['url']);
            if ($host === null || ! $this->mentionsCompany($company, $r['title'] . ' ' . $r['excerpt'] . ' ' . str_replace(['-', '_', '.', '/'], ' ', (string) $r['url']))) {
                continue;
            }
            $clean = (string) preg_replace('~^(https?://[^?#]+?)/?([?#].*)?$~', '$1', $r['url']);
            if (preg_match('/(^|\.)linkedin\.com$/i', $host) && preg_match('~^https?://[^/]+/company/[A-Za-z0-9_%\-\.]+$~i', $clean) && ! isset($seen['linkedin'])) {
                $seen['linkedin'] = true;
                $out[] = ['designation' => 'Company LinkedIn page', 'linkedin_url' => $clean, 'source_url' => $clean];
            } elseif (preg_match('/(^|\.)facebook\.com$/i', $host) && preg_match('~^https?://[^/]+/(?!sharer|share|login|groups|events|watch|public|policies|help|marketplace|hashtag|photo|story|permalink)[A-Za-z0-9.\-_]{3,}$~i', $clean) && ! isset($seen['facebook'])) {
                $seen['facebook'] = true;
                $out[] = ['designation' => 'Company Facebook page', 'website' => $clean, 'source_url' => $clean];
            } elseif (preg_match('/(^|\.)instagram\.com$/i', $host) && preg_match('~^https?://[^/]+/(?!p/|reel|reels|explore|accounts|stories|tv/|about|directory)[A-Za-z0-9._]{3,}$~i', $clean) && ! isset($seen['instagram'])) {
                $seen['instagram'] = true;
                $out[] = ['designation' => 'Company Instagram account', 'website' => $clean, 'source_url' => $clean];
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function peopleForRole(string $company, ?string $domain, string $location, string $role): array
    {
        $out = [];
        foreach ($this->query(trim("\"{$role}\" \"{$company}\" linkedin OR profile OR name {$location}"), []) as $r) {
            $text = $r['title'] . "\n" . $r['excerpt'];
            $host = self::hostOf($r['url']);
            if ($host !== null && preg_match('/(^|\.)linkedin\.com$/i', $host) && preg_match('~/in/[A-Za-z0-9_%\-]+~', $r['url'])) {
                if (! $this->mentionsCompany($company, $text) || ($p = self::personFromLinkedInTitle($r['title'])) === null) {
                    continue;
                }
                $out[] = $p + ['linkedin_url' => (string) preg_replace('~^(https?://[^?#]+).*$~', '$1', $r['url']), 'source_url' => $r['url'], 'role_searched' => $role];

                continue;
            }
            // A person named with a title on the organisation's own pages (team / about / leadership).
            if ($domain !== null && self::hostMatches($host, $domain)) {
                foreach (self::peopleFromOwnPage($text) as $p) {
                    $out[] = $p + ['source_url' => $r['url'], 'role_searched' => $role];
                }
            }
        }

        return $out;
    }

    /** "Asha Rao - Principal - Sunrise Public School | LinkedIn" => name and title, only when the title is a decision-maker role. */
    public static function personFromLinkedInTitle(string $title): ?array
    {
        $t = trim(preg_replace('/\s*[|\-–—]\s*LinkedIn\s*$/iu', '', $title));
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s+[-–—|]\s+/u', $t))));
        if (count($parts) < 2) {
            return null;
        }
        $name = preg_replace('/^(dr|mr|mrs|ms|prof|shri|smt)\.?\s+/i', '', $parts[0]);
        if (! preg_match('/^[\p{L}][\p{L}\.\' ]{2,58}$/u', $name) || count(preg_split('/\s+/', trim($name))) < 2 || count(preg_split('/\s+/', trim($name))) > 4) {
            return null;
        }
        $designation = $parts[1];
        if (preg_match(self::DECISION_ROLE, $designation) !== 1) {
            return null;
        }

        return ['full_name' => $name, 'designation' => mb_substr($designation, 0, 190)];
    }

    /** @return list<array{full_name: string, designation: string}> */
    public static function peopleFromOwnPage(string $text): array
    {
        $out = [];
        if (preg_match_all('/(?:(?:Dr|Mr|Mrs|Ms|Prof|Shri|Smt)\.?\s+)?([A-Z][a-z]+(?:\s[A-Z][a-z]+){1,2})\s*[,\-–|(:]\s*((?:Vice[\s\-]?Principal|Principal|Managing Director|Chief Executive Officer|Chief People Officer|Chief Human Resources Officer|CHRO|HR Head|Director|Co-?Founder|Founder|Chairman|Chairperson|CEO|Owner|Trustee|Correspondent|Headmaster|Headmistress|Head of [A-Za-z ]{2,25}))/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $out[strtolower($x[1])] ??= ['full_name' => trim($x[1]), 'designation' => trim($x[2])];
            }
        }

        return array_values($out);
    }

    /** @return ?array{email: string, url: string} an email printed in a result that also names the person, at the company's own domain. */
    private function emailFor(string $fullName, string $domain): ?array
    {
        $parts = preg_split('/\s+/', strtolower(trim($fullName)));
        $last = end($parts);
        foreach ($this->query("\"{$fullName}\" email {$domain}", []) as $r) {
            $text = $r['title'] . "\n" . $r['excerpt'];
            if ($last === false || ! str_contains(strtolower($text), $last)) {
                continue;
            }
            foreach (SignalContact::extract($text)['emails'] as $e) {
                if (self::hostMatches(strtolower(substr(strrchr($e, '@'), 1)), $domain)) {
                    return ['email' => $e, 'url' => $r['url']];
                }
            }
        }

        return null;
    }

    /** @return list<array{url: string, title: string, excerpt: string}> empty when the budget is used up or the search fails */
    private function query(string $query, array $extra): array
    {
        if (! $this->canSearch() || $this->searches >= $this->maxSearches) {
            return [];
        }
        $this->searches++;
        try {
            return array_map(fn ($r) => ['url' => (string) $r['url'], 'title' => (string) $r['title'], 'excerpt' => (string) ($r['excerpt'] ?? '')],
                $this->search->search($query, 365, 8, ['topic' => 'general'] + $extra));
        } catch (\Throwable) {
            $this->failures++;

            return [];
        }
    }

    /**
     * True when the result text names THIS organisation. Every distinctive word of the name (up to three) must appear as a whole word, so "Sun" is not
     * "Sunrise" and "Sunrise" inside "Sunrisen" is not a match. A name with ONE distinctive word ("Sunrise Public School") is ambiguous on its own, because
     * a bakery or a hotel can share it, so the text must also carry another word of the name (public / school ...) or the whole name as a phrase.
     */
    private function mentionsCompany(string $company, string $text): bool
    {
        $all = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower($company)), fn ($w) => $w !== ''));
        $words = array_values(array_filter($all, fn ($w) => strlen($w) >= 3 && ! in_array($w, self::COMPANY_NOISE, true)));
        if ($words === []) {
            return false;
        }
        $hay = ' ' . trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($text))) . ' ';
        $has = fn (string $w): bool => str_contains($hay, ' ' . $w . ' ');
        foreach (array_slice($words, 0, 3) as $w) {
            if (! $has($w)) {
                return false;
            }
        }
        if (count($words) === 1) {
            $others = array_values(array_filter(array_unique($all), fn ($w) => $w !== $words[0] && strlen($w) >= 3));
            if ($others !== []) {
                $phrase = ' ' . implode(' ', $all) . ' ';
                if (! str_contains($hay, $phrase) && array_filter($others, $has) === []) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function hostOf(?string $url): ?string
    {
        $host = parse_url((string) $url, PHP_URL_HOST);

        return $host ? strtolower((string) preg_replace('/^www\./i', '', $host)) : null;
    }

    public static function domainOf(?string $url): ?string
    {
        $v = trim((string) $url);
        if ($v === '') {
            return null;
        }
        $host = self::hostOf(str_contains($v, '://') ? $v : 'https://' . $v);

        return $host !== null && str_contains($host, '.') ? $host : null;
    }

    /** The host is the domain or a sub-domain of it. */
    public static function hostMatches(?string $host, ?string $domain): bool
    {
        return $host !== null && $domain !== null && ($host === $domain || str_ends_with($host, '.' . $domain));
    }
}
