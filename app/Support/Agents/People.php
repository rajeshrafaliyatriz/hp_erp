<?php

namespace App\Support\Agents;

use Illuminate\Support\Facades\DB;

/**
 * Who and which department a message is about, read from its own words against the organisation's staff. Only names, codes
 * and departments are held here: what the login may see of a person is decided where the records are read.
 */
trait People
{
    /** Everyday words that are also names: alone they never mean a person. */
    private const ORDINARY = 'raja|rajao|leave|holiday|task|kaam|kam|work|team|admin|administrator|user|test|demo|super|hr|manager|employee|staff|all|my|me|may|march|april|june|august|day|man|kal|aaj|aje|divas|mahina|hajri|report|list|new|old|high|low|medium|urgent|office|home|field|sales|account|accounts|finance|support|it|department|head|lead|executive|recruiter|auditor|project|status|pending|complete|completed|approve|approved|reject|rejected|punch|in|out|on|off|today|tomorrow|yesterday|week|month|year|sir|madam|bhai|ben|kumar|kumari|singh|shri|mr|mrs|ms|dr|the|and|for|from|with|who|what|how|many|show|give|tell|please|mari|maru|mara|maro|mare|mane|kon|ketla|ketli|ketlu|batavo|batao|joiye|chhe|che|nathi|baki|puri|late|present|absent|half|full|sick|casual|earned|paid|balance|good|morning|evening|night|time|date|name|number|code|mobile|email|profile|birthday';

    /** @var array<int,array{id:int, name:string, short:string, number:string, department:string}>|null */
    private ?array $staff = null;

    /** @var array<int,string>|null */
    private ?array $departments = null;

    /** Everybody who works here now, by id. `short` is the name without a middle name. @return array<int,array{id:int, name:string, short:string, number:string, department:string}> */
    protected function staff(): array
    {
        return $this->staff ??= DB::table('tbluser as u')->leftJoin('hrms_departments as d', 'd.id', '=', 'u.department_id')
            ->where('u.sub_institute_id', $this->scope->org)->where('u.status', 1)->whereNull('u.deleted_at')->orderBy('u.first_name')->orderBy('u.id')
            ->get(['u.id', 'u.first_name', 'u.middle_name', 'u.last_name', 'u.employee_no', 'd.department'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => ['id' => (int) $u->id, 'name' => self::spaced("{$u->first_name} {$u->middle_name} {$u->last_name}"), 'short' => self::spaced("{$u->first_name} {$u->last_name}"), 'number' => trim((string) $u->employee_no), 'department' => trim((string) $u->department)]])->all();
    }

    /** @return array<int,string>  id => name */
    protected function departments(): array
    {
        return $this->departments ??= DB::table('hrms_departments')->where('sub_institute_id', $this->scope->org)->where('status', 1)->whereNull('deleted_at')
            ->orderBy('department')->pluck('department', 'id')->map(fn ($d) => trim((string) $d))->all();
    }

    protected static function spaced(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** "b.sc it", "BSc IT" and "B.Sc.IT" are the same name. */
    protected static function loosely(string $name): string
    {
        $signs = preg_split('/[^\p{L}\p{M}\p{N}]*/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY);

        return '(?<![\p{L}\p{M}\p{N}])'.implode('[^\p{L}\p{M}\p{N}]{0,3}', array_map(fn ($s) => preg_quote($s, '/'), $signs)).'(?![\p{L}\p{M}\p{N}])';
    }

    /**
     * The person a message names, by employee code, full name, or one name that is no everyday word. Several ids: the name
     * fits more than one. What was taken for the name is cut out of `$rest`.
     *
     * @param  bool  $name  the text is given as a name, so everyday words count as well
     * @return array<int,int>
     */
    protected function mentioned(string $message, ?string &$rest = null, bool $name = false): array
    {
        $rest ??= Words::plain($message);
        foreach ($this->staff() as $id => $p) {
            if ($p['number'] === '') {
                continue;
            }
            // a code that is only a number is a number like any other, unless the message says what it is
            $code = ctype_digit($p['number']) && ! $name ? '(?:code|emp(?:loyee)?|id|no|number|#)[\s.:#-]*(?:no|number|code|id)?[\s.:#-]*'.$p['number'].'(?!\d)' : self::loosely($p['number']);
            if (preg_match('/'.$code.'/iu', $rest)) {
                $rest = (string) preg_replace('/'.$code.'/iu', ' ', $rest, 1);

                return [$id];
            }
        }
        if ($whole = $this->whole($rest)) {
            return [$whole];
        }
        $index = [];
        foreach ($this->staff() as $id => $p) {
            foreach (preg_split('/[^\p{L}\p{M}]+/u', mb_strtolower($p['name']), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                mb_strlen($word) >= 3 && $index[$word][$id] = $id;
            }
        }
        // a name in Gujarati letters is found by its sound
        $sounds = [];
        if (preg_match('/\p{Gujarati}/u', $rest)) {
            foreach ($index as $word => $ids) {
                $sounds[Words::sounds((string) $word)] = ($sounds[Words::sounds((string) $word)] ?? []) + $ids;
            }
        }
        preg_match_all('/[\p{L}\p{M}]+(?:[\'’]s)?/u', $rest, $found, PREG_OFFSET_CAPTURE);
        $runs = [];
        $last = -2;
        foreach ($found[0] as $i => [$token, $at]) {
            $title = preg_match('/^(sir|madam|mam|bhai|bhai?\w{0,2}|ben|benn?[aeiou]?|ji|mr|mrs|ms|dr|shri|smt|(?:ભાઈ|ભાઇ|બેન|બહેન|સર|મેડમ|જી)(?:ની|ના|નું|નો|ને|એ)?)$/u', $token) === 1;
            if ($title && $last === $i - 1 && $runs) {
                $runs[count($runs) - 1]['cut'][] = [$at, strlen($token)];
                $last = $i;

                continue;
            }
            $ids = null;
            foreach (self::forms($token) as $form) {
                if (isset($index[$form])) {
                    [$ids, $plain] = [$index[$form], preg_match('/^(?:'.self::ORDINARY.')$/u', $form) === 1];
                    break;
                }
                if ($sounds && strlen($sound = preg_match('/\p{Gujarati}/u', $form) ? Words::sounds($form) : '') >= 2 && isset($sounds[$sound])) {
                    [$ids, $plain] = [$sounds[$sound], Words::nothing($token) || Modules::named($token) !== []];
                    break;
                }
            }
            if ($ids === null) {
                continue;
            }
            $cut = [$at, strlen($token)];
            if ($last === $i - 1 && $runs && ($both = array_intersect_key(end($runs)['ids'], $ids))) {
                $runs[count($runs) - 1] = ['ids' => $both, 'plain' => end($runs)['plain'] && $plain, 'words' => end($runs)['words'] + 1, 'cut' => [...end($runs)['cut'], $cut]];
            } else {
                $runs[] = ['ids' => $ids, 'plain' => $plain, 'words' => 1, 'cut' => [$cut]];
            }
            $last = $i;
        }
        $runs = array_filter($runs, fn ($r) => $name || ! $r['plain'] || $r['words'] > 1);
        if (! $runs) {
            return [];
        }
        // the fullest name decides: "Patel department ma Rahul Shah"
        usort($runs, fn ($a, $b) => $b['words'] <=> $a['words'] ?: count($a['ids']) <=> count($b['ids']));
        foreach (array_reverse($runs[0]['cut']) as [$at, $length]) {
            $rest = substr($rest, 0, $at).' '.substr($rest, $at + $length);
        }
        $ids = array_values($runs[0]['ids']);
        // "Rahul Patel" when there is also a Rahul Mahesh Patel: the one whose whole name it is
        $said = $runs[0]['words'];
        $whole = array_values(array_filter($ids, fn ($id) => count(explode(' ', $this->staff()[$id]['name'])) === $said));

        return $said > 1 && count($whole) === 1 ? $whole : $ids;
    }

    /**
     * The one person whose whole name is written, cut out of the text; 0 when there is none, or two of that name. Read before
     * anything else, because names have departments, roles and numbers in them: "Sales Kumar", "Demo Employee 3", "Patel R".
     */
    protected function whole(string &$rest): int
    {
        $found = array_filter(array_map(fn ($p) => str_contains($p['short'], ' ') && ! preg_match('/^(?:(?:'.self::ORDINARY.')\s*)+$/iu', $p['short'])
            && preg_match('/'.self::loosely($p['name']).'|'.self::loosely($p['short']).'/iu', $rest, $m) ? $m[0] : null, $this->staff()));
        if (count($found) !== 1) {
            return 0;
        }
        $rest = str_replace(reset($found), ' ', $rest);

        return (int) array_key_first($found);
    }

    /** "rahulni", "rahulbhai ne" and "Rahul's" are all said of Rahul. @return array<int,string> */
    private static function forms(string $token): array
    {
        $token = preg_replace('/[\'’]s$/u', '', $token);
        $forms = [$token];
        foreach (['/(?:ni|nu|na|no|ne|thi|ma|e)$/u', '/(?:bhai|ben|kumar|ji|sir)(?:ni|nu|na|no|ne|thi|e)?$/u', '/(?:ની|ના|નું|નો|ને|થી|માં|એ)$/u', '/(?:ભાઈ|ભાઇ|બેન|બહેન|કુમાર|જી|સર)(?:ની|ના|નું|નો|ને|થી|એ)?$/u'] as $ending) {
            $base = (string) preg_replace($ending, '', $token);
            if ($base !== $token && mb_strlen($base) >= (preg_match('/\p{Gujarati}/u', $base) ? 2 : 3)) {
                $forms[] = $base;
            }
        }

        return $forms;
    }

    /** The department a message names, as the ERP writes it; '' when it names none. What was taken for it is cut out of `$rest`. */
    protected function department(string $message, ?string &$rest = null): string
    {
        $rest ??= Words::plain($message);
        $word = '(?:dep(?:t|artment)s?|vibhag|વિભાગ|ડિપાર્ટમેન્ટ)[\p{L}\p{M}]*\.?';
        if (preg_match('/(?<![a-z])(?:my|mar[aiou]|our|amar[aiou])\s+(?:own\s+)?'.$word.'/iu', $rest, $m) && $this->scope->department) {
            $rest = str_replace($m[0], ' ', $rest);

            return $this->departments()[$this->scope->department] ?? '';
        }
        $best = null;
        foreach ($this->departments() as $title) {
            foreach (self::departmentNames($title) as $name) {
                if (preg_match('/'.self::loosely($name).'/iu', $rest, $m) && (! $best || mb_strlen($m[0]) > mb_strlen($best[1]))) {
                    $best = [$title, $m[0]];
                }
            }
        }
        $team = '(?:team|section|ટીમ)(?![\p{L}\p{M}])';
        if (! $best && preg_match('/((?:[\p{L}\p{M}&]+\s+){1,3})(?:'.$word.'|('.$team.'))/iu', $rest, $m)) {
            // "computer dept" for "Computer Science": the words in front of "department", shortest reading last
            $words = preg_split('/\s+/', trim($m[1]));
            while ($words && ! $best) {
                $said = implode(' ', $words);
                // "is the whole team in": what stands before "team" is not always a department
                $none = mb_strlen($said) < 2 || (isset($m[2]) && $said !== 'it' && Words::nothing($said));
                $like = '/(?<![\p{L}])'.preg_quote($said, '/').(mb_strlen($said) <= 3 ? '(?![\p{L}])' : '').'/iu';
                $fits = $none ? [] : array_values(array_unique(array_filter($this->departments(), fn ($d) => preg_match($like, $d) || self::initials($d) === $said)));
                $best = $fits ? [count($fits) === 1 ? $fits[0] : $said, $said] : null;
                array_shift($words);
            }
        }
        if (! $best) {
            return '';
        }
        $rest = (string) preg_replace('/'.preg_quote($best[1], '/').'(?:\s*(?:'.$word.'|'.$team.'))?/iu', ' ', $rest, 1);

        return $best[0];
    }

    /** "Human Resources" is also HR; "Accounts / Billing" is also either of the two. @return array<int,string> */
    private static function departmentNames(string $title): array
    {
        $parts = array_map('trim', preg_split('/\s*[\/,]\s*/', $title));
        $also = preg_match('/^human resources?$/i', $title) ? ['hr', 'hrms'] : (preg_match('/^information technology$/i', $title) ? ['it department', 'it dept'] : []);

        return array_filter([$title, ...$parts, ...$also], fn ($n) => mb_strlen($n) >= 3 || $n === 'hr');
    }

    /** "Quality Assurance" is "qa", "Research & Development" is "rd". */
    private static function initials(string $title): string
    {
        preg_match_all('/(?<![\p{L}\p{M}])(?!(?:and|of|the)(?!\p{L}))\p{L}/iu', $title, $m);

        return mb_strtolower(implode('', $m[0]));
    }

    /** Ids of the departments a name stands for. @return array<int,int> */
    protected function departmentIds(string $name): array
    {
        if (str_starts_with($name, 'Without ')) { // 0: people whose department is not filled in stay
            $out = $this->departmentIds(substr($name, 8));

            return $out ? [0, ...array_values(array_diff(array_keys($this->departments()), $out))] : [];
        }
        $bare = fn (string $s) => preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', mb_strtolower($s));
        $exact = array_keys(array_filter($this->departments(), fn ($d) => $bare($d) === $bare($name)));

        return $exact ?: array_keys(array_filter($this->departments(), fn ($d) => $bare($name) !== '' && str_contains($bare($d), $bare($name))));
    }

    /** The same departments by their names; '' for people without one. @return array<int,string> */
    protected function departmentTitles(string $name): array
    {
        return array_map(fn ($id) => $this->departments()[$id] ?? '', $this->departmentIds($name));
    }

    /** "Name (EMP-12), Accounts": the way a person is written in every answer. */
    protected static function whoLine(array $person): string
    {
        return $person['name'].($person['number'] !== '' ? " ({$person['number']})" : '').($person['department'] !== '' ? ', '.$person['department'] : '');
    }

    /** Several people fit a name: a table to choose from. */
    protected function which(array $ids): array
    {
        $people = array_values(array_intersect_key($this->staff(), array_flip($ids)));
        $coded = array_filter(array_column($people, 'number')) !== [];
        $n = count($people);

        return ['ask' => 'search', 'text' => $coded
            ? $this->t("{$n} employees match. Tell me the full name or the employee code of the one you mean.", "{$n} કર્મચારી મળ્યા. જેનું જોઈએ તેનું પૂરું નામ કે employee code આપો.")
            : $this->t("{$n} employees match. Tell me the full name of the one you mean.", "{$n} કર્મચારી મળ્યા. જેનું જોઈએ તેનું પૂરું નામ આપો."),
            'blocks' => [self::table($this->t('Employees', 'કર્મચારી'), ($coded ? ['Code' => 'number'] : []) + ['Name' => 'name', 'Department' => 'department'], $people, 25)]];
    }

    protected function nobody(string $search): array
    {
        return ['ask' => 'search', 'text' => $this->t("No employee here matches «{$search}». Give the full name or the employee code.", "«{$search}» નામ કે code વાળો કોઈ કર્મચારી મળ્યો નથી. પૂરું નામ કે employee code આપો.")];
    }
}
