<?php

namespace App\Domain\Signals\Opportunities;

/**
 * Chooses WHICH titles to look for, from the signal itself. Pure: no database, no network.
 *
 * Order of relevance: the stakeholder the signal names, then the titles that fit what the signal is about (fees and finance, attendance and academics,
 * IT and infrastructure, HR and payroll, tenders and purchasing), then the by-organisation-type defaults (ContactResearcher::rolesFor), then the configured extras.
 * The researcher searches only the first few, so the order is what matters.
 */
final class ContactRoles
{
    private const SCHOOLISH = '/school|college|universit|institut|educat|academy|vidyal|shiksha/';

    /**
     * Keyword group => titles. "{head}" stands for the head of the organisation: the Principal of a school or college, the Managing Director elsewhere.
     * Keywords are matched as whole words (or word starts) in the signal's text.
     */
    private const GROUPS = [
        'finance' => [
            '/\b(fees?|finance|financial|accounts?|accounting|billing|invoic\w*|erp|payments?|collections?|treasury|audit\w*|budget\w*)\b/',
            ['{head}', 'Trustee', 'Chairman', 'Administrator', 'Accounts Officer', 'Finance Head'],
        ],
        'academic' => [
            '/\b(attendance|academics?|academic|lms|learning|curriculum|exams?|examinations?|assessments?|timetable|gradebook|report cards?)\b/',
            ['{head}', 'Academic Head', 'Dean'],
        ],
        'it' => [
            '/\b(it (?:head|department|dept|infra\w*|team|systems?|manager)|information technology|infrastructure|network\w*|wi-?fi|servers?|cyber\w*|cloud|hardware|firewall|cctv|data cent\w+)\b/',
            ['IT Head', 'System Administrator', '{head}'],
        ],
        'hr' => [
            '/\b(hr|human resources?|recruit\w*|payroll|hiring|talent|workforce|staffing|onboarding|attrition|appraisals?)\b/',
            ['HR Head', 'Administrator', '{head}'],
        ],
        'procurement' => [
            '/\b(tenders?|procurement|rfp|rfq|eoi|purchas\w*|bids?|bidding|empanel\w*|vendors?|supply)\b/',
            ['Procurement Head', 'Purchase Manager', '{head}'],
        ],
    ];

    /**
     * @param  array{trigger_type?: ?string, category?: ?string, text?: ?string}  $signal  what the signal is about (text = title, what we could sell, product fit ...)
     * @param  list<string>  $extra  configured extra titles, tried last
     * @return list<string>  titles, most relevant first, at most $max
     */
    public static function forSignal(?string $organisationType, ?string $companyName, ?string $stakeholder, array $signal = [], array $extra = [], int $max = 6): array
    {
        $hay = strtolower(trim((string) $organisationType . ' ' . (string) $companyName));
        $head = preg_match(self::SCHOOLISH, $hay) === 1 ? 'Principal' : 'Managing Director';

        // The kind of signal and its category weigh double: they say what the signal IS, the free text only what it mentions.
        $strong = strtolower(trim((string) ($signal['trigger_type'] ?? '') . ' ' . (string) ($signal['category'] ?? '')));
        $text = strtolower(trim((string) ($signal['text'] ?? '')));
        $hits = [];
        foreach (self::GROUPS as $key => [$pattern, $titles]) {
            $n = (preg_match_all($pattern, $text) ?: 0) + 2 * (preg_match_all($pattern, $strong) ?: 0);
            if ($n > 0) {
                $hits[$key] = $n;
            }
        }
        arsort($hits);   // most-mentioned theme first; arsort keeps the declared order on a tie

        $fromSignal = [];
        foreach (array_keys($hits) as $key) {
            foreach (self::GROUPS[$key][1] as $t) {
                $fromSignal[] = str_replace('{head}', $head, $t);
            }
        }

        // The by-organisation-type defaults, with the signal's own stakeholder and the configured extras as ContactResearcher::rolesFor already orders them.
        $ordered = ContactResearcher::rolesFor($organisationType, $companyName, $stakeholder, []);
        $stake = $ordered !== [] && $stakeholder !== null && trim($stakeholder) !== '' && self::same($ordered[0], (string) preg_replace('/\s+/', ' ', trim($stakeholder))) ? [$ordered[0]] : [];
        $defaults = $stake === [] ? $ordered : array_slice($ordered, 1);

        $out = [];
        foreach (array_merge($stake, $fromSignal, $defaults, array_map('trim', $extra)) as $role) {
            $role = trim((string) $role);
            if ($role === '' || isset($out[self::key($role)])) {
                continue;
            }
            $out[self::key($role)] = $role;
        }

        return array_slice(array_values($out), 0, max(1, $max));
    }

    private static function key(string $role): string
    {
        return strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $role));
    }

    private static function same(string $a, string $b): bool
    {
        return self::key($a) === self::key($b);
    }
}
