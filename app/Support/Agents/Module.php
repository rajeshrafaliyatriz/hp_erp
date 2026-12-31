<?php

namespace App\Support\Agents;

/**
 * One area of the ERP the agent can talk about. A new one is a class that extends this and one line in Modules::ALL; the
 * chat, the permission labels, saved agents and the browser's lists read everything else from here.
 *
 * Records are read through the ERP's own API as the signed-in user. Figures, tables and sentences are built in PHP, never by
 * the model. A change is only prepared: the tool returns a form, and nothing is saved until the person confirms it in the
 * browser, which then calls the ERP's own endpoint.
 */
abstract class Module
{
    use People;

    public const KEY = '';

    public const TITLE = '';

    /** What can be asked, in one line: for people on the Agents page, and for the model when it has to choose a module. */
    public const ABOUT = '';

    /** What somebody says who means this module without naming it: an example for the model when it has to choose. */
    public const LIKE = '';

    /** "For anything about this organisation's own ... you must call a tool." */
    public const RECORDS = '';

    /** Gujarati words in English letters, for the model: ", raja = leave". */
    public const GLOSSARY = '';

    /**
     * Words that mean this module (one regular expression, matched from the start of a word): English, Gujarati in
     * English letters, Gujarati script. Where two modules claim the same words the longer claim wins.
     */
    public const WORDS = '';

    /** Which of these words are general: "late" is about attendance, but "late tasks" is not. */
    public const GENERAL = '';

    /** Words that point here only when no module is named outright. */
    public const WEAK = '';

    /** Words of this module's phrases ("come to work") that say nothing more once it is known what is asked. */
    protected const ASIDE = '';

    /** Tool name => what it is called on screen. Tool names are kept in saved agents: do not rename one. */
    public const LABELS = [];

    /** The tools that prepare a change. */
    public const ACTIONS = [];

    /** Changes that are about another employee: a name in them that fits nobody is asked about, never left out. */
    protected const ABOUT_OTHERS = [];

    /** Form name => [method, path]: what the browser may send once it is confirmed (hyper_agents/lib/actions/g2g.ts). */
    public const WRITES = [];

    /** The pages of the ERP that show other people's records of this kind, link => name. One's own are open to everybody. */
    public const PAGES = [];

    /** The tool that shows one person. */
    public const PERSON = '';

    /** Tool => the words that ask for it (one regular expression), the most particular first. */
    protected const ASKS = [];

    /** State of a record => its words here: "baki" is a balance for leave and unfinished for a task. */
    protected const STATES = [];

    /** How a date without a year is read, see When::take(). */
    protected const AHEAD = 3.0;

    /** Rows of a table sent to the browser. */
    protected const ROWS = 100;

    /** What the user has written in this conversation, the question last. @var array<int,string> */
    public array $said = [];

    /** Conditions of the lookup before this one: checked then, so they need not be in the messages at hand. */
    public array $known = [];

    /** Id of the employee the conversation is already about; 0: nobody. */
    public int $subject = 0;

    /** @var array<int,string>  what was read, for the lines above the answer */
    protected array $steps = [];

    /** @var array<string,array{0:array,1:string}> */
    private array $understood = [];

    /** @var array<string,array>  by message, what it wants left out and no lookup can leave out */
    private array $left = [];

    public function __construct(protected Scope $scope, protected bool $gu) {}

    /** The tools as the model sees them, changes last. Keep them few and short: the model runs on a CPU. */
    abstract public static function definitions(): array;

    /** May this login use the tool at all? What it then sees is narrowed by the ERP's own rules. */
    public static function may(Scope $scope, string $tool): bool
    {
        return true;
    }

    /** A user who may use none of its lookups does not see the module. */
    public static function open(Scope $scope): bool
    {
        foreach (array_diff(array_keys(static::LABELS), static::ACTIONS) as $tool) {
            if (static::may($scope, $tool)) {
                return true;
            }
        }

        return false;
    }

    /** Has this login a page that shows other people's records of this kind? */
    public static function others(Scope $scope): bool
    {
        return $scope->sees(...array_keys(static::PAGES));
    }

    /**
     * Runs the tool "leave_list" as the method leaveList($args, $question).
     *
     * The method returns text and blocks, and may add `ask`: the argument its text asks the person for. The next message is
     * then taken as the answer. `args` in the result is what was used, for "only approved" next.
     *
     * @param  bool  $sure  the arguments were read here from the user's own words, not chosen by the model
     * @return array{text:string, blocks?:array<int,array>, steps?:array<int,string>, args?:array, ask?:string}
     */
    public function run(string $name, array $args, string $question = '', bool $sure = false): array
    {
        if (! isset(static::LABELS[$name])) {
            return ['text' => $this->t('I cannot do that yet.', 'આ હું હજી કરી શકતો નથી.')];
        }
        if (! static::may($this->scope, $name)) {
            return $this->refused($name);
        }
        $args = $this->heard($name, $args, $question, $sure);
        $method = lcfirst(str_replace('_', '', ucwords($name, '_')));
        $result = match (true) {
            isset($args['people']) => $this->which($args['people']),
            isset($args['nobody']) => $this->nobody($args['nobody']),
            default => $this->$method($args, $question),
        };
        unset($args['people'], $args['nobody']);
        if (! empty($this->left[$question]) && ! in_array($name, static::ACTIONS, true)) {
            $result['text'] = $this->t('I can leave out a department, but not this: what follows is with it.', 'હું ફક્ત department બાકાત રાખી શકું છું, આ નહીં: નીચેનો જવાબ તેની સાથેનો છે.')."\n\n".$result['text'];
        }
        if (isset($result['among'])) { // the records of a list to choose from, for the answer to come
            $args['among'] = $result['among'];
            unset($result['among']);
        }

        return $result + ['steps' => $this->steps, 'args' => $args];
    }

    /** Lines that help the model choose between these tools. */
    public static function guidance(): array
    {
        return [];
    }

    /** Ready-made agents: name, role, blurb, can (list), prompts (list). Only what this login can be answered. */
    public static function agents(Scope $scope): array
    {
        return [];
    }

    /** Example questions for the home screen: label, text. */
    public static function chips(Scope $scope): array
    {
        return [];
    }

    // ---- what the user said -----------------------------------------------------------------------------------------

    /** Names of this module's own things in a message (a leave type, a priority), cut out of `$rest`. */
    protected function knows(string &$rest): array
    {
        return [];
    }

    /**
     * Everything a message says outright - person, department, period, grouping, size, state and what the module itself
     * knows - and the words left over: '' when it says nothing else.
     *
     * @return array{0:array<string,mixed>, 1:string}
     */
    public function understood(string $message): array
    {
        return $this->understood[$message] ??= (function () use ($message) {
            $rest = Words::plain($message);
            $said = [];
            if (self::cut($rest, '(?:my|mar[iaou]|our|amar[iaou]|મારી|અમારી)\s+(?:team|ટીમ)[\p{L}\p{M}]*')) {
                $said['team'] = 1;
            }
            if (self::cut($rest, 'all (?:the |our )?(?:employees?|staff|people|members)|every ?(?:one|body|employee)(?:s|’s|\'s)?|(?:whole|entire) staff|badh[aei]?j? (?:karmachari\w*|employees?|staff|loko\w*)|badha(?:ni|na|nu)|બધા(?:જ)? (?:કર્મચારી|સ્ટાફ|લોકો)\p{L}*\p{M}*|બધા(?:ની|ના|નું)')) {
                $said['all'] = 1;
            }
            $whole = $this->whole($rest);
            if (($department = $this->department($rest, $rest)) !== '') {
                $said['department'] = $department;
            } elseif (! isset($said['team']) && self::cut($rest, 'team (?:members?|ma|na|ni|nu)')) { // "accounts team ma" is that department
                $said['team'] = 1;
            }
            $said += $this->knows($rest);
            $people = $whole ? [$whole] : $this->mentioned($message, $rest);
            if (count($people) > 1) {
                $said['people'] = $people;
            } elseif ($people) {
                $said['person'] = $people[0];
            } elseif (! isset($said['team']) && Words::mine($rest)) {
                $said['person'] = $this->scope->user;
                self::cut($rest, Words::SELF);
            } elseif ($this->subject && Words::pronoun($rest)) {
                $said['person'] = $this->subject;
            }
            if (isset($said['person'])) {
                self::cut($rest, 'his|her|hers|their|he|she|him|them|(?:this|that|same) (?:person|employee|one)|(?:aa|te) (?:karmachari|vyakti|bhai|ben)|a?e(?:n|mn)[a-z]{1,2}|te(?:n|mn)[a-z]{1,2}|એ(?:ની|ના|નું|ને|નો)|તે(?:ની|ના|નું|ને|નો|મની|મના)|આ કર્મચારી');
            }
            [$out, $plain] = Words::without($message);
            if ($plain) {
                self::cut($rest, Words::EXCEPT);
            }
            [$words, $rest] = Words::read($rest, static::AHEAD, static::STATES);
            $said += $words;

            return $out === '' || $out === Words::plain($message) ? [$said, $rest] : $this->less($message, $said, $rest, $out, $plain);
        })();
    }

    /** "Everybody except HR": what is named there is no condition. A department is left out; anything else cannot be, and the answer says so. */
    private function less(string $message, array $said, string $rest, string $out, bool $plain): array
    {
        $these = array_diff_key($this->understood($out)[0], ['period' => 1, 'from_date' => 1, 'to_date' => 1, 'group_by' => 1, 'limit' => 1, 'all' => 1]);
        $same = array_filter($these, fn ($value, $key) => ($said[$key] ?? null) === $value, ARRAY_FILTER_USE_BOTH);
        // "pending task mara sivay": of what stands before it, the person is meant
        $these = array_intersect_key($same, ['person' => 1, 'people' => 1]) ?: $these;
        $same = array_intersect_key($same, $these);
        // "except accounts" for "Accounts & Finance": there the word department is not needed
        foreach (! $these && ! isset($said['department']) ? array_unique([$out, (string) preg_replace('/^.*\s/u', '', $out)]) : [] as $name) {
            if (($department = $this->department($name.' department')) !== '') {
                $same = ['department' => $department];
                $said['department'] = $department;
                self::cut($rest, implode('|', array_map(fn ($w) => preg_quote($w, '/'), preg_split('/\s+/', $name))));
                break;
            }
        }
        if (isset($same['department'])) {
            $said['department'] = 'Without '.$said['department'];
            unset($said['team']);
            self::cut($rest, '(?:badha |all )?(?:departments?|depts?|vibhag\w*)');
        } elseif ($same) {
            $said = array_diff_key($said, $same) + (isset($same['person']) || isset($same['people']) ? ['all' => 1] : []);
        }
        if ($same && ! $plain) {
            self::cut($rest, 'not|assigned|given|which|that|who|aren.?t|isn.?t');
        }
        $this->left[$message] = isset($same['department']) || ! ($same || $plain) ? [] : $these + ['?' => 1];

        return [$said, trim((string) preg_replace('/\s+/', ' ', $rest))];
    }

    /** Takes every match of these whole words out of the text. */
    protected static function cut(string &$text, string $words): bool
    {
        $text = (string) preg_replace('/(?<![\p{L}\p{M}\p{N}])(?:'.$words.')(?![\p{L}\p{M}\p{N}])/iu', ' ', $text, -1, $n);

        return $n > 0;
    }

    /**
     * The call a message spells out by itself, so that the model is not needed: its words name one of the tools. The last
     * value tells whether every other word was understood as well.
     *
     * @return array{0:string, 1:array, 2:bool}|null
     */
    public function plainly(string $message): ?array
    {
        $text = Words::plain($message);
        foreach (static::ASKS as $tool => $words) {
            // a question never opens a form, and an order to change something is never answered with a list
            if (in_array($tool, static::ACTIONS, true) ? Words::question($text) : Words::change($text) && ! Words::question($text)) {
                continue;
            }
            if (preg_match('/(?<![\p{L}\p{M}\p{N}])(?:'.$words.')/iu', $text)) {
                [$said] = $this->understood($message);
                $has = $this->takes($tool);

                // a list is of everybody anyway
                return [$tool, array_intersect_key($said, $has), ! array_diff_key($said, $has + ['all' => 1]) && $this->nothingElse($message, $words)];
            }
        }

        return null;
    }

    /** An order whose words leave something for the model to read, like the title of a new task. Anything else opens its form at once. */
    public function unread(string $tool, string $message): bool
    {
        return false;
    }

    /**
     * A lookup that follows another one keeps its conditions: "pending leave this month", then "department wise".
     *
     * @param  array  $before  the arguments of the lookup before it
     */
    public function continued(string $tool, array $args, array $before): array
    {
        $before = array_intersect_key(array_diff_key($before, ['id' => 1, 'title' => 1]), $this->takes($tool));
        if (array_intersect_key($args, ['person' => 1, 'people' => 1, 'department' => 1, 'team' => 1])) {
            unset($before['person'], $before['department'], $before['team']);
        }
        if (isset($args['period'])) {
            unset($before['period'], $before['from_date'], $before['to_date']);
        }

        return $args + $before;
    }

    /** Name of the employee with this id; '' when nobody here has it. */
    public function nameOf(int $id): string
    {
        return $this->staff()[$id]['name'] ?? '';
    }

    /** A name in an order that fits nobody here, '' when there is none: "approve the leave of Xyz" must not be taken for everybody's. */
    protected function stranger(string $message): string
    {
        $own = implode('|', array_filter([static::WORDS, static::WEAK, ...array_values(static::ASKS)]));
        foreach (preg_split('/\s+/', $this->understood($message)[1], -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (mb_strlen($word) < 3 || preg_match('/\d/', $word) || preg_match('/^(?:'.$own.')/iu', $word) || Words::nothing($word) || When::days($word, 1)) {
                continue;
            }
            $name = preg_quote($word, '/');
            if (preg_match('/(?<![\p{L}\p{M}])(?:of|for)\s+'.$name.'(?![\p{L}\p{M}])|(?<![\p{L}\p{M}])'.$name.'(?:\s*(?:bhai|ben))?(?:[\'’]s|\s*(?:ni|nu|na|no|ne)(?![a-z]))/iu', Words::plain($message)) || preg_match('/(?:ની|ના|નું|નો|ને)$/u', $word)) {
                return (string) preg_replace('/(?<=\p{L}|\p{M})(?:ની|ના|નું|નો|ને)$/u', '', $word);
            }
        }

        return '';
    }

    /**
     * Is every word of the message a condition, a name, one of these words or an everyday word? Each word for itself: in
     * "kon Xyz ma raja par che" the phrase about leave has something in it that was not understood.
     */
    protected function nothingElse(string $message, string $words): bool
    {
        // "sauthi vadhare" is one word: most
        $rest = (string) preg_replace('/(sauthi|સૌથી)\s+(?:vadh\w*|och\w*|વધ\S*|ઓછ\S*)/iu', '$1', $this->understood($message)[1]);
        $own = '/^(?:'.implode('|', array_filter([$words, static::WORDS, static::WEAK, static::ASIDE])).')[\p{L}\p{M}]*$/iu';
        foreach (preg_split('/\s+/', $rest, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (! preg_match($own, $word) && ! Words::nothing($word)) {
                return false;
            }
        }

        return true;
    }

    /** What a tool may be narrowed by: the arguments the model is told of, and the person they lead to. */
    private function takes(string $tool): array
    {
        $definition = current(array_filter(static::definitions(), fn ($d) => $d['function']['name'] === $tool));
        $has = (array) ($definition['function']['parameters']['properties'] ?? []);

        return $has + (isset($has['search']) ? ['person' => [], 'people' => [], 'nobody' => []] : []) + (isset($has['period']) ? ['from_date' => [], 'to_date' => []] : []);
    }

    /**
     * The arguments of a call, corrected by what the question says outright. What the model adds and nobody wrote is dropped:
     * the small model now and then makes up a name, a date or a size, and the answer would be about something nobody asked.
     */
    private function heard(string $tool, array $args, string $question, bool $sure): array
    {
        $has = $this->takes($tool);
        $now = array_intersect_key($this->understood($question)[0], $has);
        if ($sure) {
            if (in_array($tool, static::ABOUT_OTHERS, true) && ! array_intersect_key($args, ['person' => 1, 'people' => 1, 'id' => 1]) && ($name = $this->stranger($question)) !== '') {
                $args['nobody'] = $name;
            }

            return array_filter($args, fn ($a) => $a !== null && $a !== '' && $a !== []);
        }
        // what is to be left out is no condition, though the model takes it for one
        $args = array_diff_key(array_intersect_key($args, $has), $this->left[$question] ?? []);
        if (array_intersect_key($this->left[$question] ?? [], ['person' => 1, 'people' => 1])) {
            unset($args['search']);
        }
        unset($args['person'], $args['people'], $args['nobody']);
        $earlier = [];
        foreach ($this->said as $message) {
            foreach ($this->understood($message)[0] as $key => $value) {
                $earlier[$key][] = $value;
            }
        }
        if (isset($args['limit']) && ! in_array((int) $args['limit'], $earlier['limit'] ?? [], true)) {
            unset($args['limit']);
        }
        // a date in words this reader does not know ("since Diwali") is left to the model
        if (isset($now['period']) || (! isset($earlier['period']) && ! Words::time(implode("\n", $this->said ?: [$question])))) {
            unset($args['period'], $args['from_date'], $args['to_date']);
        }
        foreach ($has as $key => $property) {
            if (! isset($args[$key])) {
                continue;
            }
            if (isset($property['enum'])) {
                $args[$key] = self::choice((string) $args[$key], $property['enum']);
            } elseif (($property['type'] ?? '') === 'string' && ! str_ends_with($key, '_date') && ! $this->spoken($key, (string) $args[$key])) {
                unset($args[$key]);
            }
        }
        if (isset($args['department'])) {
            $given = (string) $args['department'];
            unset($args['department']);
            if ($named = $this->department($given) ?: ($this->departmentIds($given) ? $given : '')) {
                $args['department'] = $named;
            }
        }
        $search = trim((string) ($args['search'] ?? ''));
        unset($args['search']);
        if ($search !== '' && ! Words::mine($search)) {
            $args += $this->called($search);
            // the name it chose is the one that counts, also when the message has two
            if (isset($args['person']) || isset($args['people'])) {
                unset($now['person'], $now['people']);
            }
        }
        if (isset($now['person']) || isset($now['people'])) {
            unset($args['person'], $args['people'], $args['nobody']);
        }

        return array_filter($now + $args, fn ($a) => $a !== null && $a !== '' && $a !== []);
    }

    /** The people a name stands for. @return array{person?:int, people?:array<int,int>, nobody?:string} */
    private function called(string $name): array
    {
        $rest = null;
        $ids = $this->mentioned($name, $rest, true);
        if (! $ids) {
            $plain = Words::plain($name);
            $ids = array_values(array_map(fn ($p) => $p['id'], array_filter($this->staff(), fn ($p) => mb_strlen($plain) >= 3 && mb_stripos($p['name'], $plain) !== false)));
        }

        return count($ids) === 1 ? ['person' => $ids[0]] : ($ids ? ['people' => $ids] : ['nobody' => $name]);
    }

    /** One of the allowed values, however the model spelled it; null when it is none of them. */
    private static function choice(string $value, array $allowed): ?string
    {
        $value = str_replace([' ', '-'], '_', mb_strtolower(trim($value)));
        foreach ([fn ($a) => $a === $value, fn ($a) => str_starts_with($a, $value) || str_starts_with($value, $a)] as $same) {
            foreach ($allowed as $a) {
                if ($value !== '' && $same(str_replace([' ', '-'], '_', mb_strtolower($a)))) {
                    return $a;
                }
            }
        }

        return null;
    }

    /** Did the user write this, now or earlier? What was said in Gujarati script cannot be compared letter by letter. */
    protected function spoken(string $key, string $value): bool
    {
        if (isset($this->known[$key]) && strcasecmp((string) $this->known[$key], $value) === 0) {
            return true;
        }
        $talk = Words::plain(implode("\n", $this->said));
        if (preg_match('/[\x{0900}-\x{097F}\x{0A80}-\x{0AFF}]/u', $talk)) {
            return true;
        }
        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', Words::plain($value)), fn ($w) => mb_strlen($w) >= 3);

        return array_filter($words, fn ($w) => str_contains($talk, $w)) !== [];
    }

    /**
     * The last call again with what its answer asked for: "Which employee?" - "Rahul Patel"; "Which one?" - "2".
     *
     * @return array|null  the arguments; null when the message does not give it
     */
    public function answered(string $tool, array $args, string $message): ?array
    {
        $ask = (string) $args['ask'];
        unset($args['ask']);
        $value = self::spaced(trim($message, " \t\n\r.,!"));
        if ($ask === 'search') {
            [$said] = $this->understood($value);
            $found = array_intersect_key($said, ['person' => 1, 'people' => 1]) ?: $this->called((string) preg_replace('/\s+(?:ni|nu|na|no|ne|ma|નું|ની|ના|નો|ને)$/iu', '', $value));

            return $found + $args;
        }
        if ($ask === 'pick') {
            // "2", "number 2", "bijo", "15 January vali"
            $among = array_map('intval', explode(',', (string) ($args['among'] ?? '')));
            $nth = preg_match('/^(?:no\.?|number|#)?\s*(\d{1,2})(?:st|nd|rd|th)?(?:\s+(?:one|number|no))?$/i', Words::digits($value), $m) ? (int) $m[1]
                : (int) array_search(true, [1 => (bool) preg_match('/^(?:first|pehl[aiou]|pahel[aiou]|પહેલ)/iu', $value), 2 => (bool) preg_match('/^(?:second|bij[aiou]|બીજ)/iu', $value), 3 => (bool) preg_match('/^(?:third|trij[aiou]|ત્રીજ)/iu', $value)], true);
            $said = array_intersect_key($this->understood($value)[0], $this->takes($tool));

            return isset($among[$nth - 1]) ? ['id' => $among[$nth - 1]] + array_diff_key($args, ['among' => 1]) : ($said ? $said + array_diff_key($args, ['among' => 1]) : null);
        }

        return $value === '' ? null : [$ask => $value] + $args;
    }

    /**
     * The last lookup again, narrowed by a message that says nothing but how: "only approved", "last month?", "and Rahul?".
     *
     * @return array|null  the new arguments; null when the message is a question of its own
     */
    public function narrowed(string $tool, array $args, string $message): ?array
    {
        if (in_array($tool, static::ACTIONS, true) || mb_strlen($message) > 80) {
            return null;
        }
        // "badha batavo" after "only approved": the same again without its conditions
        if (preg_match('/^\W*(?:(?:show|ane|and|now|have|hve) )*(?:all|badh[aiu]j?|બધ\p{M}*)(?: of them| batav\w*| aapo| apo| બતાવ\S*| આપો)?\W*$/iu', $message)) {
            return array_intersect_key($args, ['period' => 1, 'from_date' => 1, 'to_date' => 1, 'group_by' => 1]);
        }
        [$said, $rest] = $this->understood($message);
        if (! $said || $rest !== '' || array_diff_key($said, $this->takes($tool) + ['all' => 1])) {
            return null;
        }
        if (isset($said['period'])) {
            unset($args['from_date'], $args['to_date']);
        }
        // one person's records are not a department's, and the other way round
        if (isset($said['person']) || isset($said['people'])) {
            unset($args['department'], $args['team'], $args['person']);
        } elseif (isset($said['department']) || isset($said['team']) || isset($said['all'])) {
            unset($args['department'], $args['team'], $args['person'], $args['all']);
        }

        return array_intersect_key($said, $this->takes($tool)) + $args;
    }

    // ---- the tool list ----------------------------------------------------------------------------------------------

    /** A tool call, as Ollama returns one. */
    public static function call(string $name, array $args = []): array
    {
        return ['function' => ['name' => $name, 'arguments' => $args]];
    }

    /** One entry of the tool list, in Ollama's "tools" format. */
    public static function tool(string $name, string $description, array $properties = [], array $required = []): array
    {
        return ['type' => 'function', 'function' => [
            'name' => $name, 'description' => $description,
            'parameters' => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required],
        ]];
    }

    protected static function searchField(): array
    {
        return ['search' => ['type' => 'string', 'description' => 'employee name or code, only if the user names one']];
    }

    protected static function departmentField(): array
    {
        return ['department' => ['type' => 'string', 'description' => 'department, only if named']];
    }

    protected static function periodFields(): array
    {
        return [
            'period' => ['type' => 'string', 'enum' => ['today', 'yesterday', 'tomorrow', 'this_week', 'next_week', 'this_month', 'last_month', 'next_month', 'all_year', 'last_year', 'next_year', 'custom']],
            'from_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, for custom'],
            'to_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, for custom'],
        ];
    }

    // ---- reading ----------------------------------------------------------------------------------------------------

    /**
     * All rows of a list of the API, page after page.
     *
     * @param  string  $list  where the rows are in the answer: "data", "data.tasks"
     * @param  string  $pages  where the number of pages is
     * @return array{rows?:array<int,array>, cut?:bool, body?:array, status?:int, says?:string}
     */
    protected function pages(string $path, array $query, string $list = 'data', string $pages = 'pagination.last_page', int $size = 200, int $max = 3000): array
    {
        $rows = [];
        $page = 1;
        do {
            [$status, $body] = $this->scope->get($path, $query + ['page' => $page, 'per_page' => $size]);
            if ($status !== 200) {
                return ['status' => $status, 'says' => (string) ($body['message'] ?? '')];
            }
            array_push($rows, ...array_values((array) data_get($body, $list, [])));
            $last = (int) data_get($body, $pages, 1);
        } while ($page++ < $last && count($rows) < $max);

        return ['rows' => $rows, 'cut' => $page <= $last, 'body' => $body];
    }

    /** The employee a call is about: the one named, else, with `$own`, whoever is signed in. */
    protected function who(array $args, bool $own = true): ?array
    {
        $id = (int) ($args['person'] ?? 0) ?: ($own ? $this->scope->user : 0);

        return $id ? ($this->staff()[$id] ?? ['id' => $id, 'name' => $id === $this->scope->user ? $this->scope->userName : '#'.$id, 'number' => '', 'department' => '']) : null;
    }

    protected function isMe(?array $person): bool
    {
        return $person !== null && $person['id'] === $this->scope->user;
    }

    protected function t(string $en, string $gu): string
    {
        return $this->gu ? $gu : $en;
    }

    /** Why the ERP gave no answer, in words. */
    protected function denied(array $found): array
    {
        $status = (int) ($found['status'] ?? 500);

        return ['text' => match (true) {
            $status === 403 => $this->t('Your login does not have the right to see this in the ERP.', 'આ માહિતી જોવાના rights તમારા login માં નથી.'),
            in_array($status, [400, 404, 422], true) && ($found['says'] ?? '') !== '' => (string) $found['says'],
            default => $this->t('The ERP could not return this information just now.', 'ERP આ માહિતી અત્યારે આપી શક્યું નથી.'),
        }];
    }

    /** Why a login may not use a tool, and which page it would need. */
    protected function refused(string $tool): array
    {
        $label = static::LABELS[$tool];
        $pages = implode(' / ', array_slice(array_values(static::PAGES), 0, 2));

        return ['text' => $this->t("«{$label}» is not open to your login ({$this->scope->profileName}). It needs a role that may see other employees' records, and the page \"{$pages}\" in the menu. Your Admin can give both.",
            "«{$label}» તમારા login ({$this->scope->profileName}) માટે ખુલ્લું નથી. તેના માટે બીજા કર્મચારીના records જોઈ શકે તેવો role અને menu માં \"{$pages}\" page જોઈએ. બંને તમારા Admin આપી શકે.")];
    }

    /** Said when a login asks for somebody else's records and may see only its own. */
    protected function ownOnly(): array
    {
        $pages = implode(' / ', array_slice(array_values(static::PAGES), 0, 2));

        return ['text' => $this->t("Your login can see only your own records here. For other employees you need the page \"{$pages}\" in your menu; ask your Admin.",
            "તમારું login અહીં ફક્ત તમારા પોતાના records જોઈ શકે છે. બીજા કર્મચારી માટે તમારા menu માં \"{$pages}\" page જોઈએ; તમારા Admin ને કહો.")];
    }

    /** Added to a list of one's own records when everybody's were asked for, and to an empty one. */
    protected function onlyMine(string $question, bool $empty = false): string
    {
        return $empty || (! Words::mine($question) && Words::has($question, 'all|every\w*|whole|entire|who|whose|employees?|staff|people|departments?|badh\w*|kon\w*|karmachari\w*|vibhag\w*|બધ\S*|કોણ|કોના|કર્મચારી\S*|સ્ટાફ|વિભાગ\S*'))
            ? $this->t(' Your login can see only your own records here.', ' તમારું login અહીં ફક્ત તમારા પોતાના records જોઈ શકે છે.') : '';
    }

    /** Organisation and filters an answer is about. */
    protected function scopeLine(array $labels = []): string
    {
        return implode(' · ', array_filter([$this->scope->orgName, ...$labels]));
    }

    /** An answer: what it is about, the sentence, and the blocks under it. */
    protected function reply(array $labels, string $en, string $gu, array $blocks = [], array $more = []): array
    {
        return ['text' => $this->scopeLine($labels)."\n\n".$this->t($en, $gu), 'blocks' => array_values(array_filter($blocks))] + $more;
    }

    // ---- dates ------------------------------------------------------------------------------------------------------

    protected static function today(): string
    {
        return now('Asia/Kolkata')->toDateString();
    }

    /**
     * @param  array{0:?string,1:?string}  $year  what "the whole year" is here
     * @return array{0:?string,1:?string,2:string} from, to, label
     */
    protected function period(array $args, string $default, ?array $year = null): array
    {
        $now = now('Asia/Kolkata');
        $year ??= [$now->format('Y-01-01'), $now->format('Y-12-31')];
        $by = fn (int $n) => $year[0] ? array_map(fn ($day) => date('Y-m-d', strtotime("{$day} {$n} year")), $year) : [null, null];
        $date = fn (string $key) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($args[$key] ?? '')) ? $args[$key] : null;
        $period = (string) ($args['period'] ?? '') ?: ($date('from_date') || $date('to_date') ? 'custom' : $default);
        $months = fn (int $n) => [$now->copy()->startOfMonth()->addMonthsNoOverflow($n), $now->copy()->startOfMonth()->addMonthsNoOverflow($n)->endOfMonth()];
        [$from, $to] = array_map(fn ($d) => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : $d, match ($period) {
            'today' => [$now, $now],
            'yesterday' => [$now->copy()->subDay(), $now->copy()->subDay()],
            'tomorrow' => [$now->copy()->addDay(), $now->copy()->addDay()],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'next_week' => [$now->copy()->startOfWeek()->addWeek(), $now->copy()->startOfWeek()->addDays(13)],
            'this_month' => $months(0),
            'last_month' => $months(-1),
            'next_month' => $months(1),
            'all_year' => $year,
            'last_year' => $by(-1),
            'next_year' => $by(1),
            'custom' => [$date('from_date'), $date('to_date')],
            default => [null, null],
        });
        // "this year until August": the August of that year
        if (in_array($period, ['all_year', 'last_year', 'next_year'], true) && ($end = $date('to_date'))) {
            $to = $from && $end < $from ? date('Y-m-d', strtotime($end.' +1 year')) : $end;
        }
        $label = match (true) {
            $from !== null && $from === $to => self::day($from),
            in_array($period, ['this_month', 'last_month', 'next_month'], true) => date('F Y', strtotime((string) $from)),
            // "in November" is said as the month
            $from && $to && str_ends_with($from, '-01') && $to === date('Y-m-t', strtotime($from)) => date('F Y', strtotime($from)),
            $from && $to => self::day($from).$this->t(' to ', ' થી ').self::day($to),
            (bool) $from => $this->t('from ', '').self::day($from).$this->t('', ' થી'),
            (bool) $to => $this->t('until ', '').self::day($to).$this->t('', ' સુધી'),
            default => '',
        };

        return [$from, $to, $label];
    }

    protected static function day(?string $date): string
    {
        return $date && ! str_starts_with($date, '0000') ? date('d-m-Y', (int) strtotime($date)) : '';
    }

    /** "2026-08-01 09:31:00" and "09:31:00" are 09:31. */
    protected static function clock(?string $time): string
    {
        return preg_match('/(\d{2}:\d{2})(?::\d{2})?\s*$/', (string) $time, $m) ? $m[1] : '';
    }

    // ---- showing ----------------------------------------------------------------------------------------------------

    /** @param  array<string,string|int|float|null>  $items  label => value */
    protected static function stats(array $items): array
    {
        return ['kind' => 'stats', 'items' => array_map(fn ($label, $value) => ['label' => $label, 'value' => (string) $value], array_keys($items), $items)];
    }

    /** @param  array<string,string|int|\Closure>  $columns  heading => key of the row, or a function of the row */
    protected static function table(string $title, array $columns, array $rows, int $limit = self::ROWS): array
    {
        return ['kind' => 'table', 'title' => $title, 'columns' => array_keys($columns), 'rows' => array_map(fn ($r) => array_map(function ($c) use ($r) {
            $value = $c instanceof \Closure ? $c($r) : ($r[$c] ?? '');
            if (is_string($value) && preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:[ T]00:00:00.*)?$/', $value, $d)) {
                return $d[1] === '0000' ? '' : "{$d[3]}-{$d[2]}-{$d[1]}";
            }

            return is_scalar($value) ? $value : '';
        }, array_values($columns)), array_slice(array_values($rows), 0, $limit))];
    }

    /** @param  array<string,int|float>  $counts  label => value */
    protected static function bars(string $title, array $counts, ?callable $show = null): array
    {
        return ['kind' => 'bars', 'title' => $title, 'items' => array_map(fn ($label, $value) => ['label' => (string) $label, 'value' => $value, 'display' => $show ? $show($value) : (string) $value], array_keys($counts), $counts)];
    }

    /** How many rows have each value, largest first, or in the order of the values. @return array<string,int> */
    protected static function tally(array $rows, string|callable $key, bool $inOrder = false, ?callable $weight = null): array
    {
        $counts = [];
        foreach ($rows as $r) {
            $value = trim((string) (is_string($key) ? ($r[$key] ?? '') : $key($r)));
            $value = $value === '' ? 'Not filled' : $value;
            $counts[$value] = ($counts[$value] ?? 0) + ($weight ? $weight($r) : 1);
        }
        $inOrder ? ksort($counts, SORT_NATURAL) : arsort($counts);

        return $counts;
    }

    /** "1 request", "87 requests" */
    protected static function many(int $n, string $one, ?string $more = null): string
    {
        return $n.' '.($n === 1 ? $one : ($more ?? $one.'s'));
    }

    /** 2.0 days is "2", 0.5 is "0.5" */
    protected static function number(float|int|string|null $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /** 74.5 is "74.5%", 75.0 is "75%" */
    protected static function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
    }

    /** Said when a table is shorter than the list it comes from. */
    protected function shown(int $total, int $limit = self::ROWS): string
    {
        return $total > $limit ? $this->t(" The first {$limit} are listed.", " પહેલા {$limit} બતાવ્યા છે.") : '';
    }

    // ---- changes ----------------------------------------------------------------------------------------------------

    /**
     * A form to read, correct and confirm. `action` is a key of WRITES and of the browser's list of allowed writes.
     *
     * @param  array<int,array{0:string,1:string}>  $details  what the change is about
     * @param  array<int,array>  $fields  see field()
     * @param  array<string,mixed>  $fixed  sent as it is
     * @param  array{id?:int}  $more  id: the record the endpoint's {id} stands for
     */
    protected function form(string $action, string $title, string $confirm, array $details, array $fields, array $fixed, string $text, array $more = []): array
    {
        return ['text' => $text, 'blocks' => [['kind' => 'action', 'action' => $action, 'title' => $title, 'confirm' => $confirm, 'details' => $details, 'fields' => $fields, 'fixed' => (object) $fixed] + $more]];
    }

    protected static function field(string $name, string $label, string $type, mixed $value = '', array $more = []): array
    {
        return ['name' => $name, 'label' => $label, 'type' => $type, 'value' => (string) $value] + $more;
    }

    /** @param  array<int|string,string>  $options  value => label */
    protected static function options(array $options): array
    {
        return ['options' => array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => $label], array_keys($options), array_values($options))];
    }

    /** Several records fit an order: a numbered table to choose from. */
    protected function pick(string $en, string $gu, string $title, array $columns, array $rows): array
    {
        $rows = array_slice(array_values($rows), 0, 20);

        return ['ask' => 'pick', 'text' => $this->t($en.' Tell me its number in the list.', $gu.' યાદીમાંનો નંબર કહો.'), 'among' => implode(',', array_column($rows, 'id')),
            'blocks' => [self::table($title, ['No.' => 'no'] + $columns, array_map(fn ($r, $i) => ['no' => $i + 1] + $r, $rows, array_keys($rows)))]];
    }

    /** A title or reason in the user's own words: what is written in quotes, else after one of these words. */
    protected static function wording(string $message, string $after): string
    {
        return preg_match('/["“«]([^"”»]{3,})["”»]/u', $message, $m) || preg_match('/(?<![\p{L}\p{M}])(?:'.$after.')\s*(?:is|che|chhe|છે|:|-|=)?\s*(.{3,})$/isu', $message, $m) ? self::spaced(rtrim($m[1], ' .')) : '';
    }

    /** A name or sentence as it was typed, with a capital in front. */
    protected static function sentence(string $typed): string
    {
        return mb_strtoupper(mb_substr($typed, 0, 1)).mb_substr($typed, 1);
    }
}
