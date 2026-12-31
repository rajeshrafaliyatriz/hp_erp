<?php

namespace App\Support\Agents;

/**
 * Full how-to answers for the screens of the ERP. A small model cannot know what to press on a page, so these are returned
 * as they are written. They live in resources/agent_guides/*.json, one entry for a task:
 * {link, name, menu?, match, en: {intro, steps}, gu: {intro, steps}}. Keep them in step with the screens; the longer guides
 * for people are in Docs/platform-services/help-guide.
 *
 * `match` is a list of groups. A group matches when every term in it is in the question; a term is a list of alternatives
 * separated by "|" (English alternatives match the start of a word, others anywhere). `menu` is the name of the menu page
 * when the entry is a task on it.
 */
final class Guides
{
    /** A question about a report or list is only answered by a guide that asks for one of these too. */
    private const REPORT = '/\b(report|list|yadi)|રિપોર્ટ|રીપોર્ટ|યાદી|रिपोर्ट|सूची/u';

    /** What a page is about: the words of the ERP's menus => what people say. */
    private const TOPICS = [
        'attendance' => 'attendance|hajri|haajri|હાજરી', 'leave(?!s)' => 'leaves?(?![a-z])|raja(?![a-z])|રજા(?!ઓ)', 'leave configuration' => 'holiday|rajao|chhutti|weekly off|રજાઓ|છુટ્ટી', 'encash' => 'encash|cash in',
        'office hours|manage employee attendance' => 'shift|roster|office hours|schedule|શિફ્ટ', 'payroll|salary|payment advice|ledger' => 'payroll|salary|pagar|pay ?slip|પગાર', 'form 16' => 'form ?16', 'deduction' => 'deduction|kapat|કપાત',
        'expense|claim' => 'expense|kharch|reimburse|claim|ખર્ચ', 'advance' => 'advance|upad|ઉપાડ', 'travel' => 'travel|tour(?![a-z])|pravas|પ્રવાસ', 'my hr' => 'my hr|my document',
        'task|priority|status management' => 'tasks?(?![a-z])|kaam(?![a-z])|કામ(?!ના કલાક)', 'project|workstream' => 'project|workstream|પ્રોજેક્ટ', 'dependenc' => 'dependenc', 'calendar' => 'calendar|event|meeting|કેલેન્ડર',
        'employee directory|user management' => 'employee|staff|users?(?![a-z])|karmachari|કર્મચારી|સ્ટાફ', 'department' => 'department|vibhag|વિભાગ|ડિપાર્ટમેન્ટ', 'center' => 'cent(?:er|re)s?(?![a-z])|branch|shakha|શાખા', 'organization profile|organization setup' => 'organi[sz]ation|company|logo|સંસ્થા|કંપની',
        'role|permission|permision' => 'rights?(?![a-z])|permission|roles?(?![a-z])|રાઇટ્સ|પરવાનગી', 'compliance' => 'complian', 'disciplin' => 'disciplin', 'document|library' => 'document|દસ્તાવેજ', 'knowledge graph' => 'knowledge',
        'leads' => 'leads?(?![a-z])', 'campaign' => 'campaign', 'social' => 'social', 'outreach' => 'outreach', 'opportunit|deal' => 'opportunit|deals?(?![a-z])', 'quote' => 'quot(?:e|ation)|ભાવપત્રક', 'invoice' => 'invoice|bill(?![a-z])|બિલ', 'sales order' => 'orders?(?![a-z])|ઓર્ડર',
        'contact' => 'contact|સંપર્ક', 'product' => 'product|પ્રોડક્ટ', 'service' => 'services?(?![a-z])', 'market|gtm|command center' => 'market', 'sales' => 'sales|vechan|વેચાણ', 'sms' => 'sms|એસએમએસ', 'email' => 'e-?mail|ઈમેલ|ઇમેલ',
        'competenc|capabilit|skill' => 'competenc|capabilit|skill|કૌશલ્ય', 'certif' => 'certif|પ્રમાણપત્ર|સર્ટિફિકેટ', 'gap|career' => 'gaps?(?![a-z])|career|development plan',
        'recruit|talent' => 'recruit|hiring|vacanc|candidate|job (?:post|opening)|post (?:a |an |the )?(?:new )?(?:job|opening)|bharti|ભરતી', 'interview' => 'interview|ઇન્ટરવ્યુ|ઈન્ટરવ્યૂ', 'onboarding' => 'onboard', 'offboarding' => 'offboard|resign|rajinam|exit(?![a-z])|રાજીનામ', 'mobility|succession' => 'succession|mobility|promotion|બઢતી', 'performance|appraisal' => 'performance|appraisal|મૂલ્યાંકન', 'compensation' => 'compensation|increment|વધારો',
        'learn|course|training|simulation' => 'course|learning|training|taleem|talim|તાલીમ|કોર્સ', 'session' => 'sessions?(?![a-z])', 'assignment' => 'assignment', 'assessment' => 'assessment|exam|પરીક્ષા',
        'ticket' => 'tickets?(?![a-z])|complain|fariyad|ફરિયાદ', 'faq' => 'faq', 'contract' => 'contract|કરાર', 'asset' => 'assets?(?![a-z])', 'agent|agentic' => 'agents?(?![a-z])|એજન્ટ', 'audit' => 'audit', 'integration' => 'integration',
        'dashboard' => 'dashboard|ડેશબોર્ડ', 'report|analysis|analytics' => 'report|analysis|રિપોર્ટ|રીપોર્ટ',
    ];

    /** Whose page it is: decides between pages of one topic, or alone when no topic is named. */
    private const PEOPLE = ['my ' => 'my|mar[iau]|maro|mare|potan[aiu]|મારી|મારા|મારું|પોતાન', 'employee|people|team' => 'employee|staff|team|karmachari|કર્મચારી|ટીમ'];

    /** What is done there. */
    private const DONE = [
        'create|builder|setup|management' => 'add(?![a-z])|new(?![a-z])|create|make(?![a-z])|umer|nav[oiu]|banav|ઉમેર|નવ[ોીું]|બનાવ', 'configuration|setup|administration|permission|permision' => 'set(?![a-z])|setting|setup|configur|change|badl|સેટ|બદલ', 'approval' => 'approve|approval|manjur|મંજૂર|મંજુર',
        'requests|my ' => 'apply|request|ask|arji|muk(?:vi|vu|u|i)(?![a-z])|મૂક|અરજી', 'history|log' => 'history|log(?![a-z])|juna|જૂના', 'register' => 'register',
    ];

    private static ?array $all = null;

    /** @return array<int,array> */
    public static function all(): array
    {
        if (self::$all === null) {
            self::$all = [];
            foreach (glob(resource_path('agent_guides/*.json')) ?: [] as $file) {
                self::$all = array_merge(self::$all, json_decode((string) file_get_contents($file), true) ?: []);
            }
        }

        return self::$all;
    }

    /** Guides that answer this question, the most specific first. @return array<int,array> */
    public static function match(string $question): array
    {
        $q = Words::plain($question);
        $wantsReport = preg_match(self::REPORT, $q) === 1;
        $found = [];
        foreach (self::all() as $guide) {
            // an entry with a `menu` is a task on that page: its name is no screen's name
            $best = max(isset($guide['menu']) ? 0 : self::named($q, (string) $guide['name']), ...array_map(fn ($group) => self::score($q, $group, $wantsReport), $guide['match']));
            if ($best > 0) {
                $found[] = [$best, $guide];
            }
        }
        usort($found, fn ($a, $b) => $b[0] <=> $a[0]);

        return array_column($found, 1);
    }

    /** The screen asked for by its own name ("leave configuration kevi rite"), which beats any keyword match. */
    private static function named(string $question, string $name): int
    {
        $name = mb_strtolower(trim($name));

        return str_contains($name, ' ') && preg_match('/(?<![a-z])'.preg_quote($name, '/').'(?![a-z])/u', $question) ? 1000 + mb_strlen($name) : 0;
    }

    /** "How do I ...", "kevi rite ..." */
    public static function asks(string $question): bool
    {
        return preg_match('/\bhow (to|do|can|should|does)\b|\bsteps? (to|for)\b|kevi rite|kai rite|kem kar(vu|vi|vo|ay)|કેવી રીતે|કઈ રીતે|કેમ કર(વ|ાય)|कैसे/iu', $question) === 1;
    }

    private static function score(string $q, array $group, bool $wantsReport): int
    {
        $score = 0;
        $asksReport = false;
        foreach ($group as $term) {
            $hit = 0;
            foreach (explode('|', mb_strtolower($term)) as $word) {
                $asksReport = $asksReport || preg_match(self::REPORT, $word);
                $found = preg_match('/^[\x20-\x7e]+$/', $word) ? preg_match('/\b'.preg_quote($word, '/').'/u', $q) : str_contains($q, $word);
                if ($word !== '' && $found) {
                    $hit = max($hit, mb_strlen($word));
                }
            }
            if (! $hit) {
                return 0;
            }
            // more terms beat longer words
            $score += 100 + $hit;
        }

        return $wantsReport && ! $asksReport ? 0 : $score;
    }

    /** `$path` is this user's menu path to the screen, or null when they have no right to it. */
    public static function text(array $guide, ?string $path, bool $gu): string
    {
        if ($path === null) {
            $menu = $guide['menu'] ?? $guide['name'];

            return $gu ? "તમારા login માં \"{$menu}\" page નથી. આ કામ માટે તમારા Admin પાસેથી rights લો." : "Your login does not have the page \"{$menu}\". Ask your Admin for the right.";
        }
        $lang = $guide[$gu ? 'gu' : 'en'];
        $lines = [str_replace('{path}', "**{$path}**", $lang['intro']), ''];
        foreach ($lang['steps'] as $i => $step) {
            $lines[] = ($i + 1).'. '.str_replace('{path}', $path, $step);
        }

        return implode("\n", $lines);
    }

    /**
     * Pages of this login's menu that fit a question no guide answers, the closest first.
     *
     * @param  array<string,string>  $paths  link => "Task Management > My Tasks"
     * @return array<int,string>
     */
    public static function pages(array $paths, string $question, int $limit = 5): array
    {
        $q = Words::plain($question);
        $said = fn (array $list) => array_map(fn ($menu) => '/(?<![a-z])(?:'.$menu.')/iu', array_keys(array_filter($list, fn ($words) => preg_match('/(?<![\p{L}\p{M}])(?:'.$words.')/u', $q))));
        [$topics, $people, $done, $report] = [$said(self::TOPICS), $said(self::PEOPLE), $said(self::DONE), preg_match(self::REPORT, $q) === 1];
        $hits = fn (array $words, string $text) => count(array_filter($words, fn ($word) => preg_match($word, $text)));
        $scores = [];
        foreach (array_unique($paths) as $path) {
            $page = trim(substr((string) strrchr('> '.$path, '>'), 1));
            // a word of the page's own name counts more than one of the menus above it
            $about = 1.5 * ($hits($topics, $page) + $hits($topics, $path)) + $hits($people, $page);
            if (! $topics || ! $hits($topics, $path)) {
                continue;
            }
            $scores[$path] = $about + min(1, $hits($done, $page)) - ((preg_match('/report|analysis/i', $page) === 1) === $report ? 0 : 1) - mb_strlen($page) / 200;
        }
        arsort($scores);
        $best = $scores ? reset($scores) : 0;

        return $best < 1 ? [] : array_slice(array_keys(array_filter($scores, fn ($s) => $s > $best - 1.6)), 0, $limit);
    }
}
