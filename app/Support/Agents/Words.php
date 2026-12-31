<?php

namespace App\Support\Agents;

/**
 * What a message says outright, in English, Gujarati script or Gujarati typed in English letters. Read here because the
 * small offline model now and then drops a condition, or adds one nobody asked for.
 */
final class Words
{
    /** "department wise", "by month", "vibhag pramane" */
    private const GROUPS = [
        'department' => 'dep(?:t|artment)|vibhag|વિભાગ|ડિપાર્ટમેન્ટ', 'employee' => 'employee|staff|person|people|member|assignee|karmachari|vyakti|manas|કર્મચારી|વ્યક્તિ',
        'type' => '(?:leave |raja )?type|(?:raja na )?prakar|પ્રકાર', 'status' => 'status|sthiti|સ્થિતિ', 'priority' => 'priority|પ્રાયોરિટી', 'project' => 'project|પ્રોજેક્ટ',
        'month' => 'month|mahin[aoe]|મહિન\p{M}*|માસ', 'day' => 'day|date|divase?|tarikhe?|દિવસે?|તારીખે?', 'designation' => 'designation|job ?(?:title|role)|hodd[ao]|હોદ્દા', 'role' => 'role|profile',
    ];

    /** One group is asked for above the others: "which department takes the most", "kaya mahina ma sauthi vadhare". */
    private const MOST = 'most|least|more|highest|lowest|maximum|minimum|fewest|best|worst|poorest|busiest|sauthi|vadh\w*|och\w*|સૌથી|વધુ|વધારે|ઓછ\S*';

    /** Words that add nothing to a condition: with only these left over, the message is about the lookup before it. */
    private const FILLER = 'only|just|show|me|list|yadi|the|a|an|of|for|in|on|and|or|to|is|are|was|were|what|about|how|many|much|give|get|tell|see|please|plz|now|then|also|same|this|that|it|them|from|with|by|wise|ok|okay|yes|instead|again|too|ones?|those|which'
        .'|khali|fakt|fakat|bas|batav\w*|batao|dekhad\w*|aap\w*|apo|ap|mane|na|ni|nu|no|ne|ma|mate|thi|vala|vali|valu|wala|j|pan|ane|have|hve|pachi|pachhi|tya|kem|su|shu|che|chhe|chh?[ou]|chh?iye|hata|hati|hatu|ketl\w*|badh\w*|kar\w*|joi\w*|joy\w*|jova|ek|aa|ae|e|e?nu|tena|teni|tenu|thay\w*|kon'
        .'|યાદી|ફક્ત|માત્ર|ખાલી|બતાવ\p{L}*\p{M}*|બતાવો|બતાવ|દેખાડો|આપો|આપ|મને|ના|ની|નું|નો|ને|માં|માટે|થી|વાળા|વાળી|વાળું|જ|પણ|અને|હવે|પછી|શું|છે|છો|હતા|હતી|હતું|કેટલા|કેટલી|કેટલું|બધા|બધી|કરો|જોઈએ|આ|એ|એક|તેના|તેની|તેનું';

    /** More words of a question that add nothing to what it asks. "Why", "not" and a number are none of them: they change the question. */
    private const EVERYDAY = 'i|we|you|us|our|my|mine|your|do|does|did|have|has|had|been|be|am|will|would|can|could|should|there|any|some|anybody|anyone|somebody|someone|nobody|go|goes|going|went|who|whos|whose|whom|when|where|at|up|take|takes|taken|took|taking|total|count|number|numbers|current|currently|right|still|yet|already|days?|time|his|her|their|detail|details|info|information|record|records|data|day|all|every|entire|employees?|staff|people|persons?|members?|karmachari\w*|sau|samay|make|create|generate|prepare|need|want|check|find|view|know|say|like|look|looking|wish|require|times|banav\w*|jove|joye'
        .'|hu|hun|kaho|kahejo|kaheje|kahi|vaa?r|vakhat|janv(?:u|a|anu|ani)|mang(?:u|iye)|sh?ak(?:u|ay|iye)|mar[iau]|maro|mare|amar[iaou]|ame|tame|tamar[iau]|aaj\w*|aje|joiye|joie|kone|kon[aiu]|koi|koni|kyare|kyan|kya|kai|kaya|levi|levani|leva|levay\w*|lidhi|lidha|lidhel\w*|gay\w*|aavy\w*|avy\w*|aavel\w*|aavi|avi|rahi|rahe\w*|rahya|rahyu|malshe|male|malse|mali|hase|hashe|hoy|hoi|potan[aiu]|kul|jov\w*|ke|k|to|par|upar|pase|sathe|loko|jan[ao]?|divas|thash\w*|thav\w*|mahiti|vigat|kya\w*'
        .'|કર્મચારી\p{L}*\p{M}*|સ્ટાફ|હું|અમે|અમારી|અમારા|તમે|તમારી|મારી|મારા|મારું|મારો|મારે|કોણ|કોણે|કોના|કોની|કોને|કોઈ|ક્યારે|ક્યાં|કયા|કઈ|લીધી|લીધા|લેવી|લેવાની|લેવા|ગયા|ગયું|ગઈ|આવ્યા|આવ્યું|આવ્યો|આવી|રહી|રહ્યા|રહેલી|રહેલા|કુલ|દિવસ|પર|ઉપર|પાસે|સાથે|કરવા|કરવાની|હોય|હશે|થઈ|થયા|થયેલી|થયેલા|મળશે|લોકો\p{L}*\p{M}*|લેવાય\p{L}*\p{M}*|કે|તો|માહિતી|વિગત|સમય|બધું|સૌ|નંબર';

    /** Gujarati letters by their sound, for names: see sounds(). */
    private const LETTERS = ['જ્ઞ' => 'gn', 'ક' => 'k', 'ખ' => 'k', 'ગ' => 'g', 'ઘ' => 'g', 'ઙ' => 'n', 'ચ' => 'c', 'છ' => 'c', 'જ' => 'j', 'ઝ' => 'j', 'ઞ' => 'n', 'ટ' => 't', 'ઠ' => 't', 'ડ' => 'd', 'ઢ' => 'd', 'ણ' => 'n', 'ત' => 't', 'થ' => 't', 'દ' => 'd', 'ધ' => 'd', 'ન' => 'n',
        'પ' => 'p', 'ફ' => 'f', 'બ' => 'b', 'ભ' => 'b', 'મ' => 'm', 'ય' => 'y', 'ર' => 'r', 'લ' => 'l', 'ળ' => 'l', 'વ' => 'v', 'શ' => 's', 'ષ' => 's', 'સ' => 's', 'હ' => 'h', 'અ' => '', 'આ' => '', 'ા' => '', 'ઇ' => 'i', 'ઈ' => 'i', 'િ' => 'i', 'ી' => 'i', 'ઉ' => 'u', 'ઊ' => 'u', 'ુ' => 'u', 'ૂ' => 'u',
        'એ' => 'e', 'ે' => 'e', 'ઐ' => 'i', 'ૈ' => 'i', 'ઓ' => 'o', 'ો' => 'o', 'ઔ' => 'u', 'ૌ' => 'u', 'ૃ' => 'ri', 'ં' => 'n', 'ઁ' => 'n'];

    /** Said of oneself, as one regular expression of whole words. */
    public const SELF = 'i|me|my|mine|myself|mar[iau]|maro|mare|hu|hun|મારી|મારું|મારા|મારો|મારે|હું|મેં';

    /** "I want to see", "can I get", "mare ... jovi che": the one who asks, not the one who is asked about. */
    private const ASKER = '(?:show|give|tell|let|send|get)\s+me'
        .'|i(?:[\'’]?(?:d|ll|m))?(?:\s+(?:just|also|only|really|now|still|would|will|am))*\s+(?:want|wish|need|require|like|looking)'
        .'|(?:can|could|may|(?:how|where) (?:can|do|could))\s+i\s+(?:(?:please|also|now|just)\s+)*(?:see|get|view|know|check|find|look|have)'
        .'|(?:hu|hun)(?=\s(?:.*\s)?(?:mang(?:u|iye)|sh?aku))|mare(?=\s(?:.*\s)?(?:jo[iv]\w*|janv\w*|mang\w*))|હું(?=\s(?:.*\s)?(?:માંગુ|માગુ|શકું))|મારે(?=\s(?:.*\s)?(?:જોવ|જોઈ|જોઇ|જાણવ))';

    private const EDGE = '(?<![\p{L}\p{M}\p{N}])';

    private const STOP = '(?![\p{L}\p{M}\p{N}])';

    /** Gujarati and Hindi digits as 0-9. */
    public static function digits(string $message): string
    {
        return strtr($message, array_combine(mb_str_split('૦૧૨૩૪૫૬૭૮૯०१२३४५६७८९'), [...range(0, 9), ...range(0, 9)]));
    }

    public static function plain(string $message): string
    {
        return mb_strtolower(self::digits($message));
    }

    /** Is any of these words in the message? `$words` is a regular expression, matched as whole words. */
    public static function has(string $message, string $words): bool
    {
        return preg_match('/'.self::EDGE.'(?:'.$words.')'.self::STOP.'/u', self::plain($message)) === 1;
    }

    /**
     * Period, grouping, size and state named in the message, and what is left of it: '' when it says nothing else.
     *
     * @param  float  $ahead  how a date without a year is read, see When::take()
     * @param  array<string,string>  $states  the states of a record in this module, state => its words
     * @return array{0:array<string,int|string>, 1:string}
     */
    public static function read(string $message, float $ahead = 3, array $states = []): array
    {
        $said = [];
        $rest = ' '.self::plain($message).' ';
        [$take, $edge, $stop] = [self::taker($rest), self::EDGE, self::STOP];

        foreach (self::GROUPS as $key => $words) {
            if ($take("{$edge}(?:{$words})[\\s-]*(?:wise|vise|vice|pramane|mujab|પ્રમાણે|મુજબ|વાઇઝ|વાઈઝ){$stop}", fn () => null)
                || $take("{$edge}(?:by|per|each|every|dar(?:ek)?|દરેક)\\s+(?:{$words}){$stop}", fn () => null)) {
                $said['group_by'] = $key;
                break;
            }
        }
        if (! isset($said['group_by']) && self::has($rest, self::MOST)) {
            foreach (self::GROUPS as $key => $words) {
                if ($take("{$edge}(?:which|what|kay[aiou]|kai|kya|કયા|કયો|કયું|કઈ)\\s+(?:{$words})(?:\\s*(?:ma|માં))?{$stop}", fn () => null)) {
                    $said['group_by'] = $key;
                    break;
                }
            }
        }
        $take("{$edge}(?:top|first|pehla|pahela|ટોપ|પહેલા)\\s+(\\d{1,3}){$stop}", function ($m) use (&$said) {
            $said['limit'] = (int) $m[1];
        });
        foreach ($states as $state => $words) {
            if ($take("{$edge}(?:{$words}){$stop}", fn () => null)) {
                $said['status'] = $state;
                break;
            }
        }
        $said = When::take($rest, $message, $ahead) + $said;
        $rest = preg_replace('/[^\p{L}\p{M}\p{N}\s]+/u', ' ', $rest);
        $rest = preg_replace("/{$edge}(?:".self::FILLER."){$stop}/u", ' ', $rest);

        return [$said, trim((string) preg_replace('/\s+/', ' ', $rest))];
    }

    /** Is nothing left but everyday words? Then the question was understood whole. */
    public static function nothing(string $rest): bool
    {
        return self::read((string) preg_replace('/'.self::EDGE.'(?:'.self::EVERYDAY.')'.self::STOP.'/u', ' ', self::plain($rest)))[1] === '';
    }

    /** Finds a pattern in the text, hands over its groups and takes it out, so that it is read only once. */
    private static function taker(string &$rest): \Closure
    {
        return function (string $pattern, callable $use) use (&$rest): bool {
            if (! preg_match('/'.$pattern.'/u', $rest, $m, PREG_OFFSET_CAPTURE)) {
                return false;
            }
            $groups = array_map(fn ($g) => is_array($g) && $g[1] >= 0 ? $g[0] : '', $m);
            if ($use($groups) === false) {
                return false;
            }
            $rest = substr($rest, 0, $m[0][1]).' '.substr($rest, $m[0][1] + strlen($m[0][0]));

            return true;
        };
    }

    /** The message speaks of a time, though perhaps not in a way read() knows ("since Diwali"). */
    public static function time(string $message): bool
    {
        return preg_match('/\b(days?|dates?|weeks?|months?|years?|quarter|fortnight|since|from|till|until|between|before|after|during|today|yesterday|tomorrow|ago|last|past|recent\w*|upcoming|coming|next|now|tarikh\w*|divas\w*|mahin\w*|varsh\w*|varas\w*|athvadiy\w*|saptah|gai|gay[aeou]|kal\w*|aaj\w*|aje|haal|pach?hi|sudhi)\b'
            .'|\d{1,2}[-\/.]\d{1,2}|\d{1,2}(?:st|nd|rd|th)\b|\b20\d\d\b|\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)|દિવસ|તારીખ|મહિન|વર્ષ|અઠવાડિ|આજ|કાલ|ગયા|ગઈ|છેલ્લા|પછી|સુધી|થી|હમણાં/iu', $message) === 1;
    }

    /**
     * Clock times of a message as HH:MM, in the order written: "10:30", "4 pm", "sanje 5 vage", "14.15". A time that does not
     * say morning or evening is given as written: "in 9:30 out 6:30" is for the caller to put in order.
     *
     * @return array<int,string>
     */
    public static function times(string $message): array
    {
        $text = (string) preg_replace('/(?<!\d)\d{1,4}[-\/.]\d{1,2}[-\/.]\d{2,4}(?!\d)/', ' ', self::plain($message));
        $part = '(savar\w*|morning|bapor\w*|noon|afternoon|sanj\w*|evening|rat(?:re|e|na|ri)?|night|સવાર\p{M}*|બપોર\p{M}*|સાંજ\p{M}*|રાત\p{M}*)';
        preg_match_all("/(?:{$part}\\s+(?:na\\s+|ના\\s+)?)?(?<![\\p{L}\\d.:\\/-])(\\d{1,2})(?:[:.](\\d{2}))?(?![\\d\\/-]|[:.]\\d)\\s*(a\\.?m\\b\\.?|p\\.?m\\b\\.?|(?:o.?clock|vag[ye]\\w*|વાગ\\p{L}*\\p{M}*))?/u", $text, $all, PREG_SET_ORDER);
        $times = [];
        foreach ($all as $m) {
            [$hour, $minute, $mark] = [(int) $m[2], $m[3] ?? '', $m[4] ?? ''];
            // a bare number is no time
            if ($hour > 23 || (int) $minute > 59 || ($minute === '' && $mark === '')) {
                continue;
            }
            $late = preg_match('/^p/', $mark) || preg_match('/^(sanj|evening|afternoon|rat|night|સાંજ|રાત)/u', $m[1]) || (preg_match('/^(bapor|noon|બપોર)/u', $m[1]) && $hour < 7);
            $early = preg_match('/^a/', $mark) || preg_match('/^(savar|morning|સવાર)/u', $m[1]);
            $times[] = sprintf('%02d:%02d', $late && $hour < 12 ? $hour + 12 : ($early && $hour === 12 ? 0 : $hour), (int) $minute);
        }

        return $times;
    }

    /** "below 75%", "75% thi ochhi", "more than 5 days". @return array{below?:float, above?:float} */
    public static function limit(string $message): array
    {
        $text = (string) preg_replace('/(?<=\d),(?=\d)/', '', self::plain($message));
        $n = '(\d+(?:\.\d+)?)\s*(?:%|percent|per ?cent|taka|ટકા|days?|divas|દિવસ)?';
        $than = '(?:thi|karta|થી|કરતાં?)';
        foreach (['below' => "(?:below|under|less than|lower than|fewer than|up ?to|at most|maximum)\\s+{$n}|{$n}\\s*{$than}\\s*(?:pan\\s+)?(?:och\\w*|nich\\w*|kam|ઓછ|નીચ)",
            'above' => "(?:above|over|more than|greater than|higher than|at ?least|minimum|exceeding)\\s+{$n}|{$n}\\s*{$than}\\s*(?:pan\\s+)?(?:vadh\\w*|upar|jyada|વધ|ઉપર)"] as $side => $words) {
            if (preg_match("/{$words}/u", $text, $m)) {
                return [$side => (float) end($m)];
            }
        }

        return [];
    }

    /** Asks to be told or shown something, so it is no order to change anything. */
    public static function question(string $message): bool
    {
        return preg_match('/\?|^\W*(?:did|does|is|are|was|were|has|had|am|(?:do|have) (?:i|we|you|they|the|all|any\w*|every\w*))\b|\b(?:give|get|send|tell) me (?:the|my|all|list|details?|today\w*|pending|overdue|open|completed)\b|\b(how|what|which|who|whose|when|where|why|show|ketl\w*|kon|kone|kona|kyare|kya|kaya|kem|su|shu|batav\w*|batao|dekhad\w*)\b|કેટલ|કોણ|કોના|કયા|કઈ|ક્યારે|ક્યાં|કેમ|શું|બતાવ|દેખાડ/iu', $message) === 1
            || (preg_match('/\b(?:list|report)\b/iu', $message) === 1 && ! self::order($message));
    }

    /** "Rahul ne kaho ke ...": work for him, as in "tell Rahul to ..." */
    public const SAY = '(?:kaho|kahejo|kaheje|kahe|kehjo|kejo|jan karo|kahi (?:do|dejo|de|deje))(?: ke| k)?(?![a-z])';

    /** "Assign the salary report to Rahul" and "mark the report task as done" are orders, though they speak of a report. */
    private static function order(string $message): bool
    {
        return preg_match('/^\W*(?:(?:please|pls|kindly) )?(?:(?:(?:tell|ask|inform)(?! (?:me|us)\b)|mark|assign|approve|reject|cancel|withdraw|complete|finish|start|close|reopen|move|change|update|put|remind|apply|correct|punch)\b|(?:add|create|make|give)\b(?! (?:\w+ ){0,3}(?:report|list|summary)\b(?! (?:task|kaam|work)\b)))'
            .'|\b(?:kaam|kam|task)\b(?:(?! (?:report|list|yadi)) \w+){0,4} (?:aapo|apo|sop\w*|umer\w*|banav\w*|add|assign)\b|\b(?!(?:mane|amne)\b)\w+ ?ne '.self::SAY.'/iu', $message) === 1;
    }

    /** How a name sounds: "Darshna", "Darshanaa" and "દર્શના" are the same. Vowels a and the h of kh, bh, sh are left out, as people spell them as they like. */
    public static function sounds(string $name): string
    {
        $name = strtr(strtr(mb_strtolower($name), self::LETTERS), ['ph' => 'f', 'ee' => 'i', 'oo' => 'u', 'x' => 'ks', 'q' => 'k', 'w' => 'v', 'z' => 'j', 'ck' => 'k']);

        return (string) preg_replace(['/(?<=[bcdgjkpst])h+/', '/[^b-z]+/', '/(.)\1+/', '/n(?=[bp])/'], ['', '', '$1', 'm'], $name);
    }

    /** "his attendance", "eni raja", "aa karmachari na kaam": the person already being talked about. */
    public static function pronoun(string $message): bool
    {
        return preg_match('/\b(a?ema(n?thi|ma)?|a?en[uiaoe]|a?emn[aiou]|ten[uiaoe]|temn[aiou]|aama|aa (karmachari|employee|bhai|ben|vyakti)|this (person|employee|staff|one)|that (person|employee|one)|same (person|employee)|his|he|she|him|her|their|them)\b'
            .'|એમાંથી|એમાં|એની|એના|એનું|એને|એનો|આની|આના|આનું|તેની|તેના|તેનું|તેને|તેનો|તેમની|તેમના|આ કર્મચારી|આમાંથી/iu', $message) === 1;
    }

    /** "my timesheet", "mari raja", "મારા કામ", "am I present": the signed-in user's own. */
    public static function mine(string $message): bool
    {
        $asked = (string) preg_replace('/'.self::EDGE.'(?:'.self::ASKER.')'.self::STOP.'/iu', ' ', $message);

        return preg_match('/'.self::EDGE.'(?:'.self::SELF.')'.self::STOP.'/iu', $asked) === 1;
    }

    /** The message asks to change something, so showing a record would not answer it. */
    public static function change(string $message): bool
    {
        // "interviews I have to take" asks which they are: only there is taking no change
        $message = (string) preg_replace('/\b(interviews?)(?: that)?(?: (?:do )?(?:i|we))?(?: (?:have|need))? to (?:take|attend)\b/iu', '$1', $message);

        return preg_match('/\b(add|create|make|take|fill|enter|put|edit|update|change|modify|correct|delete|remove|cancel(?! (?:thay|kar)el)|withdraw|approve|reject|assign|apply|mark|send|punch|complete|finish|start|close|reopen'
            .'|umer\w*|badl\w*|sudhar\w*|kadh\w*|nondh\w*|pur(?:o|i|vi|vo|avo|u)|bhar(?:o|vi|vu|i)|mokl\w*|muk(?:o|i|vi|vu|vo|u|va|je|jo)?|manjur\w*|namanjur\w*|sop\w*|aapi do|banav\w*)\b|ઉમેર|બદલ|સુધાર|કાઢ|નોંધ|પૂર(?:ો|વી|ી|ું)|ભર(?:ો|વી|ી)|મોકલ|મૂક|મુક|રદ|મંજૂર|મંજુર|સોંપ|બનાવ/iu', $message) === 1;
    }

    /** What "... na karo" stops, and what "... na aapo" refuses. */
    private const DOING = 'manjur|namanjur|approve|reject|cancel|radd?|withdraw|punch(?: (?:in|out))?|mark|assign|add|save|submit|update|change|edit|complete|puru|puri|puro|finish|start|sharu|chalu|close|band|delete|create|correct|apply|send|allot'
        .'|મંજૂર|મંજુર|નામંજૂર|નામંજુર|રદ|પૂરું|પૂરુ|પુરુ|પૂરી|શરૂ|ચાલુ|બંધ|સુધારો|ફેરફાર|અરજી';

    private const GIVEN = 'raja|leaves?|manjuri|permission|approval|kaam|kam|tasks?|રજા|મંજૂરી|મંજુરી|પરવાનગી|કામ|ટાસ્ક';

    /**
     * "don't approve ...", "leave manjur na karo", "મંજૂર ન કરો": a change that is not wanted, whose form must not open.
     * "Punch nathi karyu" is a fact, "kem manjur na karo?" a question and "Rahul ne kaho ke ..." work for somebody else.
     */
    public static function declined(string $message): bool
    {
        $message = trim((string) preg_replace('/\s+/u', ' ', $message));
        if (preg_match('/^\W*(?:(?:i|we) (?:do not|don.?t) (?:want|wish|need)(?: \w+)? to|(?:(?:please|pls|plz|no|ok|okay|kindly|and|but)\W+)*(?:do not|don.?t|never|(?:there is )?no need to|(?:you )?need not)(?! (?:i|we|you|they|forget|fail|hesitate|delay)\b)) (?:\w+ ){0,2}?'
            .'(?:(?:give|send|make|add|create)(?! (?:me|us)\b)|approve|reject|cancel|withdraw|punch|mark|assign|apply|save|submit|change|update|edit|finish|complete|start|close|reopen|delete|remove|take|put|move|correct)\b/iu', $message) === 1) {
            return true;
        }
        $no = '(?:na|nahin?|nai|mat|ન|ના|નહીં|નહિ|નહી)';
        $wish = '(?:(?:kar|aap|ap|le|muk|sop|sonp|banav|bhar|umer)v[aiou]|(?:કર|આપ|લે|મૂક|મુક|સોંપ|બનાવ|ભર|ઉમેર)વ\p{M}*)';

        return preg_match('/'.self::EDGE.'(?:(?:'.self::DOING.") {$no} ".'(?:kar(?:o|sho|jo|ta|v[aiou])|કર(?:ો|શો|જો|તા|વ\p{M}*))'."|(?:nathi|નથી) {$wish}|{$wish} (?:nathi|નથી)|(?:".self::GIVEN.") {$no} "
            .'(?:(?:aap|ap|muk|sop|sonp)(?:o|sho|jo|ta)|lo|lesho|leta|(?:આપ|મૂક|મુક|સોંપ)(?:ો|શો|જો|તા)|લો|લેશો|લેતા)|(?:should|must) ?(?:not|n.?t) be (?:approved|rejected|cancell?ed|marked|assigned|given|saved|changed))'.self::STOP.'(?! (?:to|તો)'.self::STOP.')/iu', $message) === 1
            && ! preg_match('/[?:]|'.self::EDGE.self::SAY.'|\b(?:how|what|which|who|whose|when|where|why|ketl\w*|kon|kone|kona|kyare|kya|kaya|kem|su|shu|batav\w*)\b|કેટલ|કોણ|કોના|કયા|કઈ|ક્યારે|ક્યાં|કેમ|શું|બતાવ/iu', $message);
    }

    public const EXCEPT = 'except(?:ing)?(?: for)?|exclud(?:e|ing)|other than|apart from|besides|leaving out|all but|(?:do not|don.?t) (?:count|include)|si?vaa?y|shivay|સિવાય';

    /**
     * What a message wants left out - "except the HR department", "HR sivay", "other than mine" - and whether its words can
     * mean nothing else: "not in HR" leaves a department out, "who is not in today" does not.
     *
     * @return array{0:string, 1:bool}  '' when nothing is
     */
    public static function without(string $message): array
    {
        $plain = self::plain($message);

        return match (true) {
            preg_match('/((?:\S+\s+){1,5})(?:si?vaa?y|shivay|સિવાય)'.self::STOP.'/u', $plain, $m) === 1 => [trim($m[1]), true],
            preg_match('/'.self::EDGE.'(?:'.self::EXCEPT.')\s+(.+)$/u', $plain, $m) === 1 => [trim($m[1]), true],
            preg_match('/'.self::EDGE.'(?:not (?:in|from|of|with|assigned to|given to)|(?:which|that|who) (?:are|is) not(?! (?:in|on|at|from|of|with|assigned|given)\b)|(?:aren|isn).t(?! (?:in|on|at)\b))\s+(?!(?:the )?(?:office|here|there|yet|today|now|present|work\w*|com\w*)\b)(.+)$/u', $plain, $m) === 1 => [trim($m[1]), false],
            default => ['', false],
        };
    }

    /** Two things asked for in one message: "attendance and leave balance". */
    public static function both(string $message): bool
    {
        return preg_match('/\b(and|ane|aney|tatha|with|sathe|plus|both|banne|beu|also)\b|[&,+]|અને|તથા|સાથે|બંને|બન્ને/iu', $message) === 1;
    }
}
