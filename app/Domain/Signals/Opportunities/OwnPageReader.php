<?php

namespace App\Domain\Signals\Opportunities;

use App\Domain\Signals\Support\RobotsPolicy;
use App\Domain\Signals\Support\SafeUrlFetcher;

/**
 * Reads the organisation's OWN website for contact details: no search credits. It fetches the home page, picks the few pages that look like contact / about /
 * leadership pages (links on the home page first, then a short list of common paths) and extracts, from what those pages print:
 *   - people with a decision-maker title (a name next to a designation), with an email or phone only when it sits in that person's own block and is theirs;
 *   - the organisation's published emails (mailto: links and visible text) and phone numbers (tel: links and labelled numbers).
 * Every value carries the URL of the page that printed it. Nothing is guessed, built from a name, or taken from another site.
 *
 * Bounds: at most `own_pages_max` page fetches (home page included), same domain only (a redirect to another site is discarded), every request through
 * SafeUrlFetcher (public addresses only, pinned IP, redirects re-checked, size and time caps), robots.txt honoured, one overall time budget.
 * A failure of any kind only means fewer pages: it never throws.
 */
final class OwnPageReader
{
    /** Link text / path that suggests a page with contact details or people. Lower number = read first. */
    private const LINK_PRIORITY = [
        0 => '/contact|reach-?us|get-in-touch|enquir|inquir/i',
        1 => '/leadership|management|principal|director|trustee|board|governing|chairman|administration|people|team|staff|faculty/i',
        2 => '/about|who-we-are|our-?school|our-?story|profile/i',
    ];

    private const SKIP_LINK = '/(login|log-in|signin|sign-in|logout|register|wp-admin|wp-login|cart|checkout|password|privacy|terms|cookie|sitemap|feed|whatsapp|\.(pdf|jpe?g|png|gif|webp|svg|zip|docx?|xlsx?|pptx?|mp4|mp3)(\?|$))/i';

    private const COMMON_PATHS = ['/contact', '/contact-us', '/about', '/about-us', '/team', '/leadership'];

    /** Words that make a capitalised line a menu item or heading rather than a person's name. */
    private const NOT_A_NAME = '/\b(contact|about|us|our|team|read|more|home|page|school|college|university|institute|admission|admissions|news|events?|gallery|careers?|login|facebook|twitter|instagram|linkedin|youtube|message|desk|from|the|and|of|for|view|click|here|apply|now|online|campus|academy|trust|society|department|office|staff|faculty|board|members?|leadership|management|vision|mission|welcome|download|downloads|fee|fees|result|results|calendar|address|email|phone|mobile)\b/i';

    /** A line that marks the end of a card (list item, row, footer ...) in the page text. */
    private const BOUNDARY = '[[end]]';

    private const LABEL = '/\b(phone|mobile|mob|tel|telephone|call|contact|ph|cell|whatsapp|helpline|landline|reception|office)\b/i';

    /** @var list<string> the pages actually read, last call */
    public array $pages = [];

    /** @var list<string> short, secret-free notes on what was skipped or refused, last call */
    public array $notes = [];

    /** How many page fetches were attempted, last call (bounded by own_pages_max). */
    public int $attempts = 0;

    public function __construct(private readonly SafeUrlFetcher $fetcher)
    {
    }

    /** The reader the job uses, or null when reading own pages is switched off (and in automated tests unless a test turns it on and fakes the HTTP layer). */
    public static function make(): ?self
    {
        try {
            if (! (bool) config('signals_connectors.contact_research.own_pages_enabled', true)) {
                return null;
            }
            if (app()->runningUnitTests() && ! config('signals_connectors.contact_research.own_pages_allow_in_tests', false)) {
                return null;
            }

            return new self(app(SafeUrlFetcher::class));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>  contacts found on the organisation's own pages (people first, then its general lines)
     */
    public function read(string $website, string $domain): array
    {
        $this->pages = [];
        $this->notes = [];
        $this->attempts = 0;
        try {
            return $this->readPages($website, $domain);
        } catch (\Throwable) {
            $this->notes[] = 'The website could not be read.';

            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    private function readPages(string $website, string $domain): array
    {
        $max = max(1, (int) config('signals_connectors.contact_research.own_pages_max', 4));
        $bytes = max(20000, (int) config('signals_connectors.contact_research.own_pages_max_bytes', 600000));
        $timeout = max(1, (int) config('signals_connectors.contact_research.own_pages_timeout', 8));
        $fetcher = $this->fetcher->withinSeconds(max(2, (int) config('signals_connectors.contact_research.own_pages_total_seconds', 25)));
        $robots = new RobotsPolicy($fetcher);

        // A mistyped scheme in an imported list ("htpp://") is read as https.
        $website = preg_replace('~^(?!https?://)[a-z]+:/*~i', '', trim($website)) ?? $website;
        $home = str_contains($website, '://') ? $website : 'https://' . $website;
        $queue = [$home];
        $seen = [];
        $people = [];
        $emails = [];
        $phones = [];

        while ($queue !== [] && $this->attempts < $max) {
            $url = array_shift($queue);
            $key = self::canonical($url);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $isHome = $this->attempts === 0;

            try {
                if (! $robots->allows($url)) {
                    $this->notes[] = 'robots.txt does not allow ' . self::pathOf($url) . '.';
                    if ($isHome) {
                        break;
                    }

                    continue;
                }
                $this->attempts++;
                $page = $fetcher->fetch($url, $bytes, $timeout);
            } catch (\Throwable $e) {
                $category = $e instanceof \App\Domain\Signals\Support\UnsafeUrlException ? $e->category : 'error';
                $this->notes[] = 'Could not read ' . self::pathOf($url) . " ({$category}).";
                if ($isHome || in_array($category, ['blocked_address', 'blocked_url', 'invalid_url', 'dns', 'budget'], true)) {
                    break;   // the site itself is unreachable or refused: do not try its other pages
                }

                continue;
            }
            // Same organisation only: a redirect to another site (a parked-domain page, an agency) is read as nothing.
            if (! ContactResearcher::hostMatches(ContactResearcher::hostOf($page['url']), $domain)) {
                $this->notes[] = 'Skipped ' . self::pathOf($url) . ' (it redirected to another site).';
                if ($isHome) {
                    break;
                }

                continue;
            }
            $this->pages[] = $page['url'];
            $html = (string) $page['body'];

            $parsed = self::parse($html, $page['url'], $domain);
            foreach ($parsed['people'] as $p) {
                $k = strtolower($p['full_name']);
                if (! isset($people[$k])) {
                    $people[$k] = $p;
                } else {
                    foreach (['email', 'email_source_url', 'phone', 'phone_source_url'] as $f) {
                        if (empty($people[$k][$f]) && ! empty($p[$f])) {
                            $people[$k][$f] = $p[$f];
                        }
                    }
                }
            }
            foreach ($parsed['emails'] as $e => $u) {
                $emails[$e] ??= $u;
            }
            foreach ($parsed['phones'] as $ph => $u) {
                $phones[$ph] ??= $u;
            }

            if ($isHome) {
                // Pages the home page itself links to, then the usual paths: only what the cap still allows is ever fetched.
                $queue = array_merge(self::discoverLinks($html, $page['url'], $domain),
                    array_map(fn ($p) => rtrim((string) preg_replace('~^(https?://[^/]+).*$~i', '$1', $page['url']), '/') . $p, self::COMMON_PATHS));
            }
        }

        return self::contacts(array_values($people), $emails, $phones);
    }

    /**
     * People first, then the organisation's own general lines (up to 10 emails, the first phone with the first email, up to 10 more phones).
     * An email or phone already given to a person is not repeated as a general line.
     *
     * @param list<array<string, mixed>> $people
     * @param array<string, string> $emails email => page url
     * @param array<string, string> $phones phone => page url
     * @return list<array<string, mixed>>
     */
    private static function contacts(array $people, array $emails, array $phones): array
    {
        $out = [];
        foreach ($people as $p) {
            $out[] = $p + ['role_searched' => 'own_page'];
            unset($emails[strtolower((string) ($p['email'] ?? ''))], $phones[(string) ($p['phone'] ?? '')]);
        }
        $emailRows = array_slice($emails, 0, 10, true);
        $first = true;
        foreach ($emailRows as $e => $url) {
            $row = ['designation' => 'Organisation contact (published)', 'email' => $e, 'email_source_url' => $url, 'source_url' => $url, 'role_searched' => 'own_page'];
            if ($first && $phones !== []) {
                $ph = array_key_first($phones);
                $row += ['phone' => $ph, 'phone_source_url' => $phones[$ph]];
                unset($phones[$ph]);
            }
            $first = false;
            $out[] = $row;
        }
        foreach (array_slice($phones, 0, 10, true) as $ph => $url) {
            $out[] = ['designation' => 'Organisation contact (published)', 'phone' => $ph, 'phone_source_url' => $url, 'source_url' => $url, 'role_searched' => 'own_page'];
        }

        return $out;
    }

    // ── parsing (pure) ───────────────────────────────────────────────────────────

    /**
     * @return array{people: list<array<string, mixed>>, emails: array<string, string>, phones: array<string, string>}
     *         emails / phones are those NOT given to a person, keyed by value, each with the page URL
     */
    public static function parse(string $html, string $url, ?string $domain): array
    {
        $lines = self::lines($html);
        $isPerson = [];   // line index => ['name' =>, 'designation' =>, 'last' => last line of the person's own block]
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            if (isset($isPerson[$i])) {
                continue;
            }
            // 1. One line: "Asha Rao, Principal" / "Asha Rao - Director" / "Principal: Dr. Asha Rao".
            if (($one = self::personOnOneLine($lines[$i])) !== null) {
                $isPerson[$i] = $one + ['last' => $i];

                continue;
            }
            // 2. Two lines: a name then a title, or a title then a name.
            if ($i + 1 < $n && ! isset($isPerson[$i + 1])) {
                if (self::isNameLine($lines[$i]) && self::isDesignationLine($lines[$i + 1])) {
                    $isPerson[$i] = ['full_name' => self::cleanName($lines[$i]), 'designation' => self::cleanDesignation($lines[$i + 1]), 'last' => $i + 1];
                    $isPerson[$i + 1] = ['skip' => true];

                    continue;
                }
                if (self::isDesignationLine($lines[$i]) && self::isNameLine($lines[$i + 1])) {
                    $isPerson[$i] = ['full_name' => self::cleanName($lines[$i + 1]), 'designation' => self::cleanDesignation($lines[$i]), 'last' => $i + 1];
                    $isPerson[$i + 1] = ['skip' => true];
                }
            }
        }

        $people = [];
        $usedEmails = [];
        $usedPhones = [];
        foreach ($isPerson as $i => $p) {
            if (isset($p['skip'])) {
                continue;
            }
            $person = ['full_name' => $p['full_name'], 'designation' => $p['designation'], 'source_url' => $url];
            $tokens = array_values(array_filter(preg_split('/[^a-z]+/', strtolower($p['full_name'] . ' ' . $p['designation'])), fn ($t) => strlen($t) >= 3));
            // The person's own block: their lines and up to three after, stopping at the next person.
            for ($j = $i; $j <= min($n - 1, $p['last'] + 3); $j++) {
                if ($j > $p['last'] && ($lines[$j] === self::BOUNDARY || isset($isPerson[$j]) || self::isNameLine($lines[$j]))) {
                    break;
                }
                $own = $j <= $p['last'];
                foreach (SignalContact::extract($lines[$j])['emails'] as $e) {
                    $local = strtolower((string) strstr($e, '@', true));
                    $theirs = $own || array_filter($tokens, fn ($t) => str_contains($local, $t)) !== [];
                    if (empty($person['email']) && $theirs && ! ContactVerifier::isGenericMailbox($e) && self::emailAllowed($e, $domain)) {
                        $person['email'] = $e;
                        $person['email_source_url'] = $url;
                        $usedEmails[strtolower($e)] = true;
                    }
                }
                if (empty($person['phone']) && ! preg_match('/\bfax\b/i', $lines[$j]) && ($own || preg_match(self::LABEL, $lines[$j]))) {
                    foreach (self::phonesIn($lines[$j]) as $ph) {
                        $person['phone'] = $ph;
                        $person['phone_source_url'] = $url;
                        $usedPhones[$ph] = true;

                        break;
                    }
                }
            }
            $people[] = $person;
        }

        $emails = $phones = [];
        foreach ($lines as $line) {
            foreach (SignalContact::extract($line)['emails'] as $e) {
                if (! isset($usedEmails[strtolower($e)]) && self::emailAllowed($e, $domain)) {
                    $emails[strtolower($e)] ??= $url;
                }
            }
            if (! preg_match('/\bfax\b/i', $line)) {
                foreach (self::phonesIn($line) as $ph) {
                    if (! isset($usedPhones[$ph])) {
                        $phones[$ph] ??= $url;
                    }
                }
            }
        }
        // An org-domain address first, then free-mail ones.
        uksort($emails, fn ($a, $b) => (int) ContactResearcher::hostMatches(substr(strrchr($b, '@'), 1), $domain) <=> (int) ContactResearcher::hostMatches(substr(strrchr($a, '@'), 1), $domain));

        return ['people' => $people, 'emails' => $emails, 'phones' => $phones];
    }

    /** Emails at the organisation's own domain, or a free-mail address it chose to print; never an agency's or a third party's address. */
    private static function emailAllowed(string $email, ?string $domain): bool
    {
        $d = strtolower((string) substr(strrchr($email, '@'), 1));

        return ContactResearcher::hostMatches($d, $domain) || ContactVerifier::isFreeMail($email);
    }

    /** Phones in a line, only when it is labelled as a telephone line or the number carries its own +/0 prefix (a bare run of digits is also a registration number). */
    private static function phonesIn(string $line): array
    {
        $found = SignalContact::extract($line)['phones'];
        if ($found === []) {
            return [];
        }

        return preg_match(self::LABEL, $line) || preg_match('/\+\s?\d|(?<![\d])0\d{2,4}[\s\-]?\d/', $line) ? $found : [];
    }

    /** @return list<string> the page as trimmed text lines; mailto: and tel: links become their own labelled lines. */
    public static function lines(string $html): array
    {
        $h = preg_replace('~<(script|style|noscript|svg)\b.*?</\1>~is', ' ', $html) ?? $html;
        $h = preg_replace('~<!--.*?-->~s', ' ', $h) ?? $h;
        $h = preg_replace_callback('~<a\b[^>]*\bhref\s*=\s*(["\'])(mailto|tel):(.*?)\1[^>]*>(.*?)</a>~is', function ($m) {
            $value = trim(html_entity_decode(rawurldecode($m[3])));
            if (strtolower($m[2]) === 'mailto') {
                $out = [];
                foreach (preg_split('/[,;]/', (string) preg_replace('/\?.*$/', '', $value)) as $a) {
                    $out[] = trim($a);
                }

                return "\n" . implode("\n", array_filter($out)) . "\n";
            }

            return "\nTel: " . trim($value) . "\n";
        }, $h) ?? $h;
        // Containers that end a person's card (a list item, a table row, an article, a footer ...) leave a boundary line, so a footer is never read as part of the last card.
        $h = preg_replace('~</?(li|tr|section|article|ul|ol|table|header|footer|address|dl)\b[^>]*>~i', "\n" . self::BOUNDARY . "\n", $h) ?? $h;
        $h = preg_replace('~</?(p|div|td|th|h[1-6]|br|dd|dt|span|a)\b[^>]*>~i', "\n", $h) ?? $h;
        $text = html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            $line = trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $line));
            if ($line !== '' && mb_strlen($line) <= 300) {
                $lines[] = $line;
            }
            if (count($lines) >= 1500) {
                break;
            }
        }

        return $lines;
    }

    /** @return ?array{full_name: string, designation: string} */
    private static function personOnOneLine(string $line): ?array
    {
        if (mb_strlen($line) > 120 || str_contains($line, '@')) {
            return null;
        }
        // "Principal: Dr. Asha Rao"
        if (preg_match('/^((?:Vice[\s\-]?Principal|Principal|Managing Director|Chief Executive Officer|CEO|Director|Co-?Founder|Founder|Chairman|Chairperson|Trustee|Correspondent|Headmaster|Headmistress|HR Head|Owner|Secretary|Administrator|Registrar|Dean))\s*[:\-–|]\s*((?:Dr|Mr|Mrs|Ms|Prof|Shri|Smt)\.?\s+)?([A-Z][a-z]+(?:\s[A-Z][a-z]+){1,2})$/u', $line, $m)) {
            return ['full_name' => trim($m[3]), 'designation' => trim($m[1])];
        }
        $found = ContactResearcher::peopleFromOwnPage($line);
        if ($found !== [] && ! preg_match(self::NOT_A_NAME, $found[0]['full_name'])) {
            return $found[0];
        }

        return null;
    }

    private static function isNameLine(string $line): bool
    {
        if (mb_strlen($line) > 50 || preg_match('/[\d@:\/]/', $line) || preg_match(self::NOT_A_NAME, $line) || preg_match(ContactResearcher::DECISION_ROLE, $line)) {
            return false;
        }

        return preg_match('/^(?:(?:Dr|Mr|Mrs|Ms|Prof|Shri|Smt|Sri)\.?\s+)?[A-Z][a-z]+(?:\s[A-Z]\.?)?(?:\s[A-Z][a-z]+){1,2}$/u', $line) === 1;
    }

    private static function isDesignationLine(string $line): bool
    {
        return mb_strlen($line) <= 60 && ! preg_match('/[\d@.]/', $line) && preg_match(ContactResearcher::DECISION_ROLE, $line) === 1
            && count(preg_split('/\s+/', $line)) <= 6 && ! preg_match('/(message|desk|speaks|says|welcome|contact|apply|admission|admissions)/i', $line);
    }

    private static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/^(dr|mr|mrs|ms|prof|shri|smt|sri)\.?\s+/i', '', trim($name)));
    }

    private static function cleanDesignation(string $d): string
    {
        return mb_substr(trim($d, " \t,-–|:"), 0, 190);
    }

    // ── link discovery (pure) ────────────────────────────────────────────────────

    /** @return list<string> same-domain pages that look like contact / people / about pages, best first, never the page itself */
    public static function discoverLinks(string $html, string $baseUrl, string $domain): array
    {
        $found = [];
        if (preg_match_all('~<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>~is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $a) {
                $href = trim(html_entity_decode($a[2]));
                if ($href === '' || preg_match('~^(#|mailto:|tel:|javascript:|data:)~i', $href)) {
                    continue;
                }
                $url = self::resolve($baseUrl, $href);
                if ($url === null || ! ContactResearcher::hostMatches(ContactResearcher::hostOf($url), $domain)) {
                    continue;   // another site: never followed
                }
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($path === '' || $path === '/' || preg_match(self::SKIP_LINK, $url)) {
                    continue;
                }
                $label = $path . ' ' . trim(strip_tags($a[3]));
                foreach (self::LINK_PRIORITY as $rank => $pattern) {
                    if (preg_match($pattern, $label)) {
                        $key = self::canonical($url);
                        if ($key !== self::canonical($baseUrl) && (! isset($found[$key]) || $found[$key][0] > $rank)) {
                            $found[$key] = [$rank, $url];
                        }

                        break;
                    }
                }
            }
        }
        uasort($found, fn ($a, $b) => $a[0] <=> $b[0]);

        return array_slice(array_map(fn ($f) => $f[1], array_values($found)), 0, 8);
    }

    private static function resolve(string $base, string $href): ?string
    {
        if (preg_match('~^https?://~i', $href)) {
            return (string) preg_replace('/#.*$/', '', $href);
        }
        $b = parse_url($base);
        if (! isset($b['scheme'], $b['host'])) {
            return null;
        }
        $origin = $b['scheme'] . '://' . $b['host'];
        if (str_starts_with($href, '//')) {
            return (string) preg_replace('/#.*$/', '', $b['scheme'] . ':' . $href);
        }
        if (str_starts_with($href, '/')) {
            return (string) preg_replace('/#.*$/', '', $origin . $href);
        }
        $dir = rtrim(dirname($b['path'] ?? '/'), '/\\');

        return (string) preg_replace('/#.*$/', '', $origin . $dir . '/' . ltrim($href, './'));
    }

    private static function canonical(string $url): string
    {
        $p = parse_url($url);

        return strtolower((string) preg_replace('/^www\./i', '', (string) ($p['host'] ?? ''))) . rtrim((string) ($p['path'] ?? ''), '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    private static function pathOf(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return $path === '' ? '/' : mb_substr($path, 0, 80);
    }
}
