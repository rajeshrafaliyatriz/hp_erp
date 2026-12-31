<?php

namespace App\Support\Agents;

use Carbon\CarbonImmutable;

/**
 * Days, months and periods as people say them: "5 to 7 January", "since August", "gaya mahine", "kal thi", "સોમવારે".
 * "Kal", "Monday" and a date without a year can lie on either side of today: the verb tells which, else the way these
 * records are looked at.
 */
final class When
{
    private const MONTHS = ['jan(?:uary)?|જાન્યુઆરી', 'feb(?:ruary)?|ફેબ્રુઆરી', 'mar(?:ch)?|માર્ચ', 'apr(?:il)?|એપ્રિલ', 'may|મે', 'june?|જૂન|જુન', 'july?|જુલાઈ|જુલાઇ', 'aug(?:ust)?|ઓગસ્ટ|ઑગસ્ટ',
        'sept?(?:ember)?|સપ્ટેમ્બર', 'oct(?:ober)?|ઓક્ટોબર|ઑક્ટોબર', 'nov(?:ember)?|નવેમ્બર', 'dec(?:ember)?|ડિસેમ્બર'];

    /** Months whose name is also another word ("ketla jan": how many people) and so need something beside them that says so. */
    private const ALONE = [
        0 => 'january|જાન્યુઆરી|(?<!ketla |ketala |badha |ghana |aatla |etla |thoda |kul |koi )jan(?!\s+(?:raja|hajar|gerhajar|aa?vya|hata|chh?e|loko)(?![a-z]))',
        4 => '(?<=in |of |for |to |thi |and |ane |from |since |till |until |last |next |during )may|may(?=\s+(?:month|mahin|20\d\d|to|thi|ma|n[aiou]|sudhi))|મે(?=\s+(?:મહિન|માં|થી|સુધી|ન[ીાોું]))|(?<=થી )મે',
    ];

    private const WEEKDAYS = ['monday|som ?[vw]a+r|સોમ ?વાર', 'tuesday|mangal ?[vw]a+r|મંગળ ?વાર', 'wednesday|budh ?[vw]a+r|બુધ ?વાર', 'thursday|gur[uo]? ?[vw]a+r|ગુર[ુૂ] ?વાર', 'friday|sh?ukra? ?[vw]a+r|શુક્ર ?વાર',
        'saturday|sh?ani ?[vw]a+r|શનિ ?વાર', 'sunday|ravi ?[vw]a+r|રવિ ?વાર'];

    private const LAST = 'last|previous|past|gay[aeou]|gai|ગયા|ગઈ|ગઇ|ગત';

    private const NEXT = 'next|coming|aa?vt[aeiou]|avat[aeiou]|આવતા|આવતી';

    private const YEAR = "(?:year(?:['’]?s)?|var(?:sh|as)\\w*|વર્ષ[\\p{L}\\p{M}]*)";

    /** Periods with a name that are known by the module only: which day its year begins with. */
    private const YEARS = ['all_year', 'last_year', 'next_year'];

    /** Words that put the time before today, and after it. */
    private const PAST = 'was|were|did|didn|came|went|had|took|taken|held|been|joined|completed|finished|resigned|overdue|hat[aiou]|hto|naho?t\w*|gay[aeiou]|gai|aa?v(?:ya|yu|yo|el\w*)|lidh\w*|didh\w*|kar(?:ya|yu|yo|el\w*)|tha(?:ya|yu|yo|yel\w*)|bhar(?:ya|yu|yo|el\w*)|aa?p(?:ya|yu|yo|el\w*)|mal(?:ya|yu|yo|el\w*)'
        .'|હત\p{M}+|નહોત\p{M}+|નહત\p{M}+|ગય\p{M}+|ગયેલ\p{M}*|આવ્ય\p{M}+|આવેલ\p{M}*|લીધ\p{M}+|લીધેલ\p{M}*|કર્ય\p{M}+|કરેલ\p{M}*|થય\p{M}+|થયેલ\p{M}*|મળ્ય\p{M}+|આપ્ય\p{M}+';

    private const COMING = 'will|shall|won|going to|to be|upcoming|coming|planned|(?:ha|tha|aa?v|le|kar|ja|rahe|reh|mal|aa?p|de|bhar|muk|bha?nav)(?:sh?e|sh?u)|(?:kar|ja|la|aa?v|rah|aa?p|muk)ish|(?:ja|aa?v|le)v?an[aiou]|(?:ja|aa?v)nar\w*'
        .'|[\p{L}\p{M}]+(?<!વિ)શે|[\p{L}\p{M}]+[ઈી]શ|(?:જ|આવ|લે)વાન\p{M}+|(?:જ|આવ)નાર\p{M}*';

    /** What is told about has been. */
    private const TOLD = 'reports?|summary|history|trends?|analysis|statistics|રિપોર્ટ|રીપોર્ટ|અહેવાલ';

    /** Words before and after a day or month that open or close a period. */
    private const SIDES = [
        'since' => ['since', ''], 'from' => ['from|starting(?: from)?', 'thi|onwards?|થી'], 'after' => ['after', 'pachh?i|baad|પછી|બાદ'],
        'before' => ['before', 'pe?he?l+a|પહેલા\p{M}*'], 'until' => ['until|till|up ?to|by', 'sudhi\w*|સુધી[\p{L}\p{M}]*'],
    ];

    private const NUMBERS = ['one' => 1, 'ek' => 1, 'two' => 2, 'be' => 2, 'બે' => 2, 'three' => 3, 'tran' => 3, 'ત્રણ' => 3, 'four' => 4, 'char' => 4, 'ચાર' => 4, 'five' => 5, 'panch' => 5, 'પાંચ' => 5, 'six' => 6, 'chha' => 6, 'છ' => 6, 'seven' => 7, 'sat' => 7, 'સાત' => 7, 'ten' => 10, 'das' => 10, 'દસ' => 10];

    private const EDGE = '(?<![\p{L}\p{M}\p{N}])';

    private const STOP = '(?![\p{L}\p{M}\p{N}])';

    /**
     * Takes the period out of a text: what stays holds neither it nor its "from" and "until".
     *
     * @param  string  $message  the whole message, for its verb
     * @param  float  $ahead  a date without a year is the nearest one, and one to come counts this much further than one that
     *                        has been: with 3, June is the last one up to October. INF: only what has been is meant
     * @return array{period?:string, from_date?:string, to_date?:string}
     */
    public static function take(string &$rest, string $message, float $ahead): array
    {
        $way = self::way(Words::plain($message));
        $rest = self::dated(self::loose($rest), $way < 0 || (! $way && $ahead === INF));
        $chain = self::first($rest, self::spots($rest, $way ?: ($ahead === INF ? -1 : 1)));
        $upcoming = '/'.self::EDGE.'(?:upcoming|aa?vnar[aeiou]?|આવનાર\p{M}*)'.self::STOP.'/u';
        if (! $chain) {
            $rest = (string) preg_replace($upcoming, ' ', $rest, -1, $n);

            return $n ? ['period' => 'custom', 'from_date' => self::today()->toDateString()] : [];
        }
        [$first, $last] = [$chain[0], end($chain)];
        $rest = substr($rest, 0, $first['at']).' ‣ '.substr($rest, $last['at'] + $last['long']);
        $side = '';
        foreach (self::SIDES as $name => [$before, $after]) {
            $words = self::EDGE."(?:{$before})\\s+(?:the\\s+|month of\\s+)*‣".($after === '' ? '' : "|‣\\s*(?:{$after})".self::STOP);
            $rest = (string) preg_replace("/{$words}/u", ' ‣ ', $rest, -1, $n);
            $side = $side ?: ($n ? $name : '');
        }
        $rest = (string) preg_replace(['/'.self::EDGE.'between\s+‣/u', $upcoming, '/‣/u'], ' ', $rest);
        if ($side === 'since' && $way >= 0) {
            $chain = self::first($text = self::dated(self::loose(' '.Words::plain($message).' '), true), self::spots($text, -1)) ?: $chain;
            $way = -1;
        }
        if (count($chain) === 1 && $first['key'] !== '' && ($side === '' || ! $first['all'])) {
            return ['period' => $first['key']] + ($side === 'since' && $first['key'] === 'last_year' ? ['to_date' => self::today()->toDateString()] : []);
        }
        // "from June to this year": up to today
        if (! end($chain)['all']) {
            $chain[count($chain) - 1]['all'] = [[self::today(), self::today()]];
        }
        $weight = $way > 0 ? 0.0 : ($way < 0 ? INF : $ahead);
        // "this year till August": which day the year begins with, and so which August it is, is the module's to say
        if (! $first['all']) {
            $end = self::place([end($chain)], $weight)[1];

            return ['period' => $first['key'], 'to_date' => ($first['key'] === 'last_year' && isset(end($chain)['all'][1]) ? $end->subYear() : $end)->toDateString()];
        }
        [$from, $to] = self::place($chain, $weight);
        // "5 thi 7 January sudhi" is a period already
        [$from, $to] = count($chain) > 1 || ($first['day'] && $from < $to) ? [$from, $to] : match ($side) {
            'since', 'from' => [$from, null], 'after' => [$to->addDay(), null], 'before' => [null, $from->subDay()], 'until' => [null, $to], default => [$from, $to],
        };

        return ['period' => 'custom'] + array_filter(['from_date' => $from?->toDateString(), 'to_date' => $to?->toDateString()]);
    }

    /**
     * Every day of a message in the order written, for forms: "15/7/2026", "3 January", "today", "aavti kale", "Monday"; "5 to 7
     * January" gives both its ends.
     *
     * @param  float  $ahead  as in take(); 0: only a coming day is meant. "Kal" and "Monday" are to come, unless the words around
     *                        them say that they have been: "kal hu bimar hato"
     * @return array<int,string>
     */
    public static function days(string $message, float $ahead): array
    {
        $text = self::dated(self::loose(' '.Words::plain($message).' '), $ahead === INF);
        $days = fn (int $lean) => array_values(array_filter(self::spots($text, $lean), fn ($s) => $s['day']));
        $spots = $days($ahead === INF ? -1 : 1);
        if ($spots && is_finite($ahead) && $ahead > 0 && self::way(self::clause($text, $spots[0]['at'])) < 0) {
            [$spots, $ahead] = [$days(-1), INF];
        }
        $found = [];
        while ($spots) {
            $chain = self::first($text, $spots, false);
            $spots = array_slice($spots, count($chain));
            foreach (self::place($chain, $ahead) as $day) {
                $found[] = $day->toDateString();
            }
        }

        return array_values(array_unique($found));
    }

    /** The verb: 1 it is to come, -1 it has been, 0 it does not say. */
    private static function way(string $text): int
    {
        $says = fn (string $words) => preg_match('/'.self::EDGE.'(?<!to be )(?:'.$words.')'.self::STOP.'/u', $text);

        return ($says(self::COMING) - $says(self::PAST)) ?: ($says(self::COMING) ? 0 : -$says(self::TOLD));
    }

    /** The part of a message between commas and "because" in which this place lies: the reason for a leave has a verb of its own. */
    private static function clause(string $text, int $at): string
    {
        foreach (preg_split('/[,;!?\n]+|\.(?=\s)|'.self::EDGE.'(?:because|karan|kaaran|kem ?ke|etle|as|due to|કારણ|કેમ ?કે|એટલે)'.self::STOP.'/u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) as [$part, $from]) {
            if ($at >= $from && $at < $from + strlen($part)) {
                return $part;
            }
        }

        return $text;
    }

    /** A space between the name of a day or month and what hangs on it: "somvarthi", "junema", "જુલાઈની", "5thi". */
    private static function loose(string $text): string
    {
        $latin = 'january|february|march|april|may|june|july|august|september|october|november|december|(?:som|mangal|budh|gur[uo]?|sh?ukra?|sh?ani|ravi) ?[vw]a+r|aaj|ka+l|tarikh';
        $gujarati = implode('|', array_map(fn ($words) => implode('|', array_filter(explode('|', $words), fn ($w) => ! preg_match('/[a-z]/', $w))), [...self::MONTHS, ...self::WEEKDAYS])).'|આજ|(?:ગઈ ?|ગઇ ?|આવતી ?)?કાલ|તારીખ|અત્યાર';

        return (string) preg_replace([
            '/'.self::EDGE."({$latin})(?:e|(thi|sudhi\\w*|ma|n[aiou]))".self::STOP.'/u', '/'.self::EDGE.'(\d{1,2})(thi|sudhi)(?![a-z])/u',
            '/'.self::EDGE."({$gujarati})(?:ે|એ)?(થી|સુધી[\\p{L}\\p{M}]*|માં|ની|ના|નું|નો|ને)?".self::STOP.'/u',
        ], '$1 $2', $text);
    }

    /**
     * "June last year", "gaya varshe June ma", "2025 na June ma": the year said beside a month or date is written into it, to be
     * read with it. "This year till August" stays as it is.
     *
     * @param  bool  $past  what has been is meant: "June this year", asked in January, is the last June
     */
    private static function dated(string $text, bool $past): string
    {
        [$edge, $stop, $month] = [self::EDGE, self::STOP, '(?<month>'.implode('|', self::MONTHS).')'];
        [$th, $in] = ['(?:st|nd|rd|th|mi|મી)?', '(?:of|in|ma|n[aiou]|માં|ની|ના|નું)'];
        $said = '(?:(?<last>'.self::LAST.')|(?<next>'.self::NEXT.')|this|current|aa|chalu|આ|ચાલુ) '.self::YEAR;
        $days = "(?:\\d{1,2}{$th}(?:\\s*(?:to|thi|and|ane|થી|અને|-|–|,)\\s*\\d{1,2}{$th})*\\s+(?:of\\s+)?)?";
        $today = self::today();
        $year = fn (array $m) => match (true) {
            ($m['year'] ?? '') !== '' => $m['year'], ($m['last'] ?? '') !== '' => $today->year - 1, ($m['next'] ?? '') !== '' => $today->year + 1,
            default => $past && self::month($m['month']) > $today->month ? $today->year - 1 : $today->year,
        };
        $text = (string) preg_replace_callback("/{$edge}(?:{$said}|(?<year>(?:19|20)\\d\\d)(?=\\s+(?:ma|n[aiou]|માં|ની|ના|નું)\\s))\\s+(?:{$in}\\s+)?(?<side>(?:since|from|after|before|between)\\s+)?"
            ."(?<date>{$days}{$month}(?:\\s+\\d{1,2}{$th}(?=\\s*$|\\s+(?!days?|divas|દિવસ)\\p{L}))?){$stop}(?!\\s+(?:i|we|you|he|she|they){$stop}|\\s*(?:sudhi|સુધી)|[\\s,-]+(?:19|20)\\d\\d)/u", fn ($m) => ($m['side'] ?? '').$m['date'].' '.$year($m), $text);

        return (string) preg_replace_callback("/{$edge}(?<date>{$days}{$month}(?:\\s+(?:month|mahin\\w*|મહિન[\\p{L}\\p{M}]*))?(?:\\s+\\d{1,2}{$th})?)(?:\\s+{$in})?[\\s,]+(?:(?:of|in|the)\\s+)*{$said}{$stop}/u", fn ($m) => $m['date'].' '.$year($m), $text);
    }

    /** 1 to 12 */
    private static function month(string $name): int
    {
        return current(array_keys(array_filter(self::MONTHS, fn ($words) => preg_match("/^(?:{$words})$/u", $name) === 1))) + 1;
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Kolkata')->startOfDay();
    }

    /**
     * Every day, month and period a text names, in the order written: where it stands, all it may stand for with the earliest
     * first, and the name of the period when it has one. "This year" has no days here: see take().
     *
     * @param  int  $lean  where "kal", "Monday" and "the 15th" lie: 1 to come, -1 past
     * @return array<int, array{at:int, long:int, all:array<int,array{0:CarbonImmutable,1:CarbonImmutable}>, key:string, day:bool}>
     */
    private static function spots(string $text, int $lean): array
    {
        $today = self::today();
        $found = [];
        $day = true;
        $each = function (string $pattern, callable $read, string $key = '') use ($text, &$found, &$day) {
            preg_match_all('/'.self::EDGE."(?:{$pattern})(?:['’]s)?".self::STOP.'/u', $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
            foreach ($all as $m) {
                $spans = array_values(array_filter((array) $read(array_map(fn ($g) => $g[0], $m))));
                if ($spans || in_array($key, self::YEARS, true)) {
                    $found[] = ['at' => $m[0][1], 'long' => strlen($m[0][0]), 'all' => array_map(fn ($s) => is_array($s) ? $s : [$s, $s], $spans), 'key' => $key, 'day' => $day];
                }
            }
        };
        $real = fn (int $y, int $m, int $d) => checkdate($m, $d, $y) ? CarbonImmutable::create($y, $m, $d, 0, 0, 0, 'Asia/Kolkata') : null;
        $years = fn (?string $said) => $said ? [(int) $said] : range($today->year - 4, $today->year + 4);
        $which = self::month(...);
        [$month, $th, $join] = ['(?:'.implode('|', self::MONTHS).')', '(?:st|nd|rd|th|mi|મી)?', '(?:to|thi|till|se|and|ane|થી|અને|-|–|&|,)'];
        [$last, $next, $now] = [self::LAST, self::NEXT, 'this|current|aa|chalu|આ|ચાલુ'];

        // ---- days
        $each('((?:19|20)\d\d)-(\d{1,2})-(\d{1,2})', fn ($m) => [$real((int) $m[1], (int) $m[2], (int) $m[3])]);
        $each('(?<![\/.-])(\d{1,2})([-\/.])(\d{1,2})\2((?:19|20)\d\d|\d\d)(?!\/)', fn ($m) => [$real((int) (strlen($m[4]) === 2 ? '20'.$m[4] : $m[4]), (int) $m[3], (int) $m[1])]);
        // "5/1 thi 7/1"; "1/2 day" is half a day
        $short = '(?<![\/.-])(?!1\/2\b|24\/7\b)(\d{1,2})\/(\d{1,2})(?!\/)';
        $each("(?<=on |from |to |till |until |upto |by |since |date |dt |dt\\. |tarikh |thi |and |ane |- ){$short}|{$short}(?=\\s*(?:to|thi|till|until|sudhi|pachh?i|and|ane|n[aiou]|ne|ma|e|raja\\w*|leave|-|–|થી|સુધી|ની|ના|નું|ને|માં|રજા)(?![a-z]))",
            fn ($m) => array_map(fn ($y) => $real($y, (int) ($m[2] ?? $m[4]), (int) ($m[1] ?? $m[3])), $years(null)));
        $spans = function (string $numbers, int $of, array $in) use ($real) {
            preg_match_all('/\d+/', $numbers, $n);
            $days = array_map(intval(...), $n[0]);
            preg_match('/to|thi|till|se|થી|-|–/u', $numbers) || sort($days);
            [$a, $b] = [$days[0], end($days)];

            // "28 to 3 January" begins in December
            return array_map(fn ($y) => ($to = $real($y, $of, $b)) && ($from = $a > $b ? $real($of === 1 ? $y - 1 : $y, $of - 1 ?: 12, $a) : $real($y, $of, $a)) ? [$from, $to] : null, $in);
        };
        $each("(?<![\\/.-])(\\d{1,2}{$th}(?:\\s*{$join}\\s*\\d{1,2}{$th})*)[\\s-]*(?:of\\s+)?({$month})(?:[\\s,-]+(?:of\\s+)?((?:19|20)\\d\\d))?", fn ($m) => $spans($m[1], $which($m[2]), $years($m[3])));
        $each("({$month})\\s+(\\d{1,2}{$th}(?![\\d\\/.:]|\\s*(?:days?|divas|દિવસ|people|persons?|employees?|staff|tasks?|leaves?|raja|jan[ao]?|hours?|kalak|times?|karmachari)(?![a-z]))(?:\\s*{$join}\\s*\\d{1,2}{$th}(?![\\d\\/.:]|\\s*{$month}))*)(?:[\\s,]+((?:19|20)\\d\\d))?",
            fn ($m) => $spans($m[2], $which($m[1]), $years($m[3])));
        $each("({$month})\\s+(?:month\\s+|mahin\\w*\\s+|મહિન\\p{M}*\\s+)?(?:n[aiou]\\s+|ની\\s+|ના\\s+)?(\\d{1,2}){$th}\\s*(?:tarikh|તારીખ)", fn ($m) => array_map(fn ($y) => $real($y, $which($m[1]), (int) $m[2]), $years(null)));
        $of = fn (int $day, array $months) => array_map(fn ($n) => ($first = $today->startOfMonth()->addMonths($n)) ? $real($first->year, $first->month, $day) : null, $months);
        $each("(?:({$last})|({$next})|{$now})\\s+(?:month|mahin\\w*|મહિન\\p{M}*)\\s*(?:n[aiou]\\s+|ma\\s+|ની\\s+|ના\\s+|માં\\s+)?(\\d{1,2}){$th}\\s*(?:tarikh|તારીખ)", fn ($m) => $of((int) $m[3], [$m[1] ? -1 : ($m[2] ? 1 : 0)]));
        $each("(\\d{1,2}){$th}\\s+(?:of\\s+)?(?:({$last})|({$next})|this|current) month", fn ($m) => $of((int) $m[1], [$m[2] ? -1 : ($m[3] ? 1 : 0)]));
        $each("(\\d{1,2}){$th}\\s*(?:tarikh|તારીખ)|(?:tarikh|તારીખ)\\s*(\\d{1,2})(?![\\/.-]\\d)|(?<=on |from |to |till |until |since |by |the )(\\d{1,2})(?:st|nd|rd|th)(?!\\s*(?:of|{$month})(?![a-z]))",
            fn ($m) => array_filter($of((int) ($m[1] ?? $m[2] ?? $m[3]), $lean > 0 ? range(0, 12) : range(-12, 0)), fn ($d) => $d && ($lean > 0 ? $d >= $today : $d <= $today)));

        $each('today|aaj(?: ?ka+l)?|aje|atyare?|(?:this|aa) (?:morning|afternoon|evening|savare?|bapore?|sanje?)|tonight|આજ|અત્યાર|(?<=till |until |upto |up to )now', fn () => [$today], 'today');
        $each("tomorrow|(?:{$next}) ?(?:ka+l|કાલ)", fn () => [$today->addDay()], 'tomorrow');
        $each("yesterday|(?:{$last}) ?(?:ka+l|કાલ)", fn () => [$today->subDay()], 'yesterday');
        $each('ka+l|કાલ', fn () => [$today->addDays($lean)], $lean > 0 ? 'tomorrow' : 'yesterday');
        $each('day after tomorrow', fn () => [$today->addDays(2)]);
        $each('day before yesterday', fn () => [$today->subDays(2)]);
        $each("(?:({$last})\\s+|({$next})\\s+)?(?:para?m ?(?:divas\\w*|dive?se?|dahad\\w*|di)|પરમ ?(?:દિવસ|દહાડ)\\p{M}*)", fn ($m) => [$today->addDays($m[1] ? -2 : ($m[2] ? 2 : 2 * $lean))]);
        [$count, $unit] = ['(\d{1,3}|'.implode('|', array_keys(self::NUMBERS)).')', '(days?|divas\w*|દિવસ\p{L}*\p{M}*|weeks?|athvadiy\w*|અઠવાડિય\p{M}*|months?|mahin\w*|મહિન\p{M}*)'];
        $number = fn (string $said) => (int) $said ?: self::NUMBERS[$said] ?? 1;
        $measure = fn (string $said) => preg_match('/^(?:w|ath|અ)/u', $said) ? 'week' : (preg_match('/^(?:m|મ)/u', $said) ? 'month' : 'day');
        $each("{$count}\\s+{$unit}\\s+(?:ago|back|earlier|pe?he?l[aeiou]\\w*|પહેલ\\p{M}*)", function ($m) use ($today, $number, $measure) {
            $n = $number($m[1]);

            return match ($measure($m[2])) {
                'day' => [$today->subDays($n)], 'week' => [[$today->startOfWeek()->subWeeks($n), $today->startOfWeek()->subWeeks($n)->addDays(6)]], default => [[$today->startOfMonth()->subMonths($n), $today->startOfMonth()->subMonths($n)->endOfMonth()->startOfDay()]],
            };
        });
        $week = 'week|athvadiy\w*|saptah|અઠવાડિય[\p{L}\p{M}]*|સપ્તાહ';
        foreach (self::WEEKDAYS as $i => $words) {
            $in = fn (?string $was, ?string $comes) => [$today->startOfWeek()->addDays($i + ($was ? -7 : ($comes ? 7 : 0)))];
            $each("(?:({$last})|({$next})|{$now}) (?:{$week})\\s+(?:on\\s+|n[aiou]\\s+|ma\\s+)?(?:{$words})", fn ($m) => $in($m[1], $m[2]));
            $each("(?:{$words})\\s+(?:of\\s+)?(?:({$last})|({$next})|this|current) week", fn ($m) => $in($m[1], $m[2]));
            $each("(?<!every )(?<!each )(?<!all )(?<!dar )(?<!darek )(?<!har )(?<!દર )(?<!દરેક )(?:({$last})\\s+|({$next})\\s+|(?:{$now})\\s+)?(?:{$words})", function ($m) use ($i, $today, $lean) {
                $to = ($i + 1 - $today->dayOfWeekIso + 7) % 7;
                $ways = $m[1] ? [$to - 7] : ($m[2] ? [$to ?: 7] : ($lean < 0 ? [$to - 14, $to - 7, ...($to ? [] : [0])] : [$to ?: 7, ($to ?: 7) + 7]));

                return array_map(fn ($n) => $today->addDays($n), $ways);
            });
        }

        // ---- weeks, months and years
        $day = false;
        [$monday, $first] = [$today->startOfWeek(), $today->startOfMonth()];
        $whole = fn (CarbonImmutable $month) => [$month, $month->endOfMonth()->startOfDay()];
        $each("(?:{$now}) (?:{$week})", fn () => [[$monday, $monday->addDays(6)]], 'this_week');
        $each("(?:{$next}) (?:{$week})", fn () => [[$monday->addWeek(), $monday->addDays(13)]], 'next_week');
        $each("(?:{$last}) (?:{$week})", fn () => [[$monday->subWeek(), $monday->subDay()]]);
        [$months, $year] = ['month|mahin\w*|મહિન[\p{L}\p{M}]*', self::YEAR];
        $each("(?:{$now}) (?:{$months})", fn () => [$whole($first)], 'this_month');
        $each("(?:{$next}) (?:{$months})", fn () => [$whole($first->addMonth())], 'next_month');
        $each("(?:{$last}) (?:{$months})", fn () => [$whole($first->subMonth())], 'last_month');
        $each("(?:{$last}) (?:{$year})", fn () => [], 'last_year');
        $each("(?:{$next}) (?:{$year})", fn () => [], 'next_year');
        $each("(?:{$now}|whole|all|full|entire|aa?kh[aiu]|આખા|આખું) (?:{$year})", fn () => [], 'all_year');
        $steps = fn (array $m, int $way) => match ($measure($m[2])) {
            'week' => $today->addWeeks($way * $number($m[1]))->subDays($way), 'month' => $today->addMonthsNoOverflow($way * $number($m[1]))->subDays($way), default => $today->addDays($way * ($number($m[1]) - 1)),
        };
        $each("(?:{$last}|chh?ell\\w*|છેલ્લા)\\s+{$count}\\s+{$unit}", fn ($m) => [[$steps($m, -1), $today]]);
        $each("(?:{$next})\\s+{$count}\\s+{$unit}", fn ($m) => [[$today, $steps($m, 1)]]);
        foreach (self::MONTHS as $i => $words) {
            $each("(?:({$last})\\s+|({$next})\\s+|(?:{$now})\\s+)?(?:".(self::ALONE[$i] ?? $words).")(?:\\s+(?:{$months}))?(?:[\\s,]+(?:of\\s+)?((?:19|20)\\d\\d))?", fn ($m) => array_filter(
                array_map(fn ($y) => $whole($real($y, $i + 1, 1)), $years($m[3])), fn ($span) => ! ($m[1] && $span[1] >= $today) && ! ($m[2] && $span[0] <= $today)));
        }
        $each('(?:in|during|of|for|year|sal|varsh\w*|વર્ષ)\s+(20\d\d)(?![-\/]\d)|(20\d\d)(?:\s+(?:ma|na|ni|nu|year|માં|ના|ની)|(?=\s*\W?\s*$))(?![-\/]\d)', fn ($m) => [[$real((int) ($m[1] ?? $m[2]), 1, 1), $real((int) ($m[1] ?? $m[2]), 12, 31)]]);

        // the longest reading of a place counts: "15 July 2026", not "15 July"
        usort($found, fn ($a, $b) => [$a['at'], -$a['long']] <=> [$b['at'], -$b['long']]);
        $spots = [];
        foreach ($found as $spot) {
            if (! $spots || $spot['at'] >= end($spots)['at'] + end($spots)['long']) {
                $spots[] = $spot;
            }
        }

        return $spots;
    }

    /**
     * The first of the spots with those that belong to it: "April to June", "1 June thi aaj sudhi", "between April and June".
     *
     * @param  bool  $skip  pass over a "today" that only says when something is asked: "aaje mane June ni hajri batavo"
     */
    private static function first(string $text, array $spots, bool $skip = true): array
    {
        $chain = [];
        foreach ($spots as $spot) {
            $was = $chain ? end($chain) : null;
            if (! $was) {
                $chain = [$spot];

                continue;
            }
            $gap = trim(substr($text, $was['at'] + $was['long'], $spot['at'] - $was['at'] - $was['long']));
            $gap = (string) preg_replace('/^(?:n[aiou]|ma|માં|ની|ના|નું)(?![\p{L}\p{M}])\s*/u', '', $gap);
            $to = preg_match('/^(?:to|thi|till|until|up ?to|through|se|થી|-|–)(?:\s+(?:lai\w*|લઈ\p{M}*ને))?(?:\s+the)?$/u', $gap) === 1
                || ($gap === '' && preg_match('/^\s*(?:sudhi|સુધી)/u', substr($text, $spot['at'] + $spot['long'])) === 1);
            // "January and March" are two months, not three
            $and = preg_match('/^(?:and|ane|અને|&|,)$/u', $gap) === 1 && ($spot['day'] && $was['day'] || preg_match('/between\s+$/u', substr($text, 0, $chain[0]['at'])) === 1);
            if ($to || $and) {
                $chain[] = $spot;
            } elseif ($skip && count($chain) === 1 && $was['key'] === 'today') {
                $chain = [$spot];
            } else {
                break;
            }
        }

        return $chain;
    }

    /**
     * First and last day of a chain of spots: of all they may stand for the nearest to today, a period around today first.
     *
     * @param  float  $weight  how much further a coming one counts; 0: the next one, INF: the latest that has begun
     * @return array{0:CarbonImmutable, 1:CarbonImmutable}
     */
    private static function place(array $chain, float $weight, bool $turned = false): array
    {
        $today = self::today();
        // "20 July to 15 July" is written the wrong way round; a day that comes back every year has no year of its own
        [$a, $b] = array_map(fn ($s) => $s['day'] && isset($s['all'][1]) && $s['all'][0][0]->format('md') === $s['all'][1][0]->format('md') ? $s['all'][0][0]->format('md') : '', [$chain[0], end($chain)]);
        if ($a > $b && substr($a, 0, 2) === substr($b, 0, 2)) {
            $chain = [end($chain), $chain[0]];
        }
        [$starts, $ends] = [$chain[0]['all'], end($chain)['all']];
        $best = null;
        $least = INF;
        foreach ($starts as $i => $start) {
            $end = count($chain) === 1 ? $start : current(array_filter($ends, fn ($e) => $e[1] >= $start[0]));
            // of two starts before one end the later is meant
            if (! $end || (count($chain) > 1 && isset($starts[$i + 1]) && $starts[$i + 1][0] <= $end[1])) {
                continue;
            }
            $away = $end[1] < $today ? $end[1]->diffInDays($today) : ($start[0] > $today ? $today->diffInDays($start[0]) * $weight : 0.0);
            if ($best === null || $away < $least) {
                [$best, $least] = [[$start[0], $end[1]], $away];
            }
        }

        return $best ?? ($turned ? [$starts[0][0], end($ends)[1]] : self::place([end($chain), $chain[0]], $weight, true));
    }
}
