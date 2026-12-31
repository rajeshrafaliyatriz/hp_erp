<?php

namespace App\Support\Agents;

use Illuminate\Support\Facades\DB;

/** The staff itself: who works here, in which department and job role, and one person's record. Read only. */
final class PeopleTools extends Module
{
    public const KEY = 'employees';

    public const TITLE = 'Employees';

    public const ABOUT = 'Employees by department, job role or user role, new and inactive ones, and one employee\'s details: job, manager, shift, contact.';

    public const LIKE = 'which women sit in the design section';

    public const RECORDS = 'employees or departments';

    public const GLOSSARY = ', karmachari = employee, vibhag = department, hoddo = job role';

    public const WORDS = '(?:my|mari|his|her|eni|whose|which|kai) shift(?![a-z])|shift (?:kai|of|ni|no|nu|timings?|time)(?![a-z])|director(?:y|ies)|head ?-?count|new join\w*|joiners?|joining dates?|contact (?:number|detail)s?|(?:phone|mobile|contact) (?:no|number|list)\w*|e-?mail (?:id|address)|reporting manager|report(?:s|ing)? to|job ?(?:role|title)s?|designations?|(?:people|employees?|staff|persons?) work(?:s|ing)? (?:here|for|at)(?![a-z])|employee (?:list|details?|directory|code|count|record)s?|(?:employee|staff) (?:ni )?(?:yadi|mahiti|vigat)|who works|કર્મચારીની (?:યાદી|માહિતી|વિગત)|હોદ્દ\p{M}*';

    public const WEAK = 'join(?:ed|ing|ee)?s?(?![a-z])|joda\w*|જોડા\p{L}*|employees?(?![a-z])|staff(?![a-z])|karmachari\w*|people|persons?|profile|departments?|vibhag\w*|team(?![a-z])|manager|mobile|phone|contact|e-?mail|birth ?da(?:y|te)s?|janm ?(?:divas|din|tarikh)\w*|કર્મચારી|સ્ટાફ|વિભાગ|ટીમ|મોબાઇલ|ફોન|જન્મ';

    public const GENERAL = 'employees?|staff|karmachari\w*|people|persons?|departments?|vibhag\w*|team|manager|કર્મચારી|સ્ટાફ|વિભાગ|ટીમ';

    protected const ASIDE = 'most|largest|biggest|smallest|fewest|reporting|new|here|sauthi|vadh\w*|સૌથી|વધ\S*';

    public const LABELS = ['employee_list' => 'Employees', 'employee_profile' => 'One employee\'s details'];

    public const PAGES = [
        '/module/organizational-management/user-management/employee-directory' => 'Employee Directory', '/module/reports/organization-management-report/employee-info-report' => 'Employee Info Report', '/module/talent-management/employee-profiles' => 'Employee Profiles',
    ];

    public const PERSON = 'employee_profile';

    protected const ASKS = [
        'employee_profile' => 'profile|contact|mobile|phone|e-?mail|reporting manager|manager (?:of|kon)|reports? to|details? of|who is|kon chh?e|(?:maro|mara|my) manager|મોબાઇલ|ફોન|પ્રોફાઇલ',
        'employee_list' => 'birth ?da(?:y|te)s?|janm ?(?:divas|din|tarikh)|જન્મ|employees?|staff|karmachari\w*|people|persons?|director|head ?-?count|join\w*|departments?|vibhag\w*|designations?|job|team|who works|inactive|left|કર્મચારી|સ્ટાફ|વિભાગ|ટીમ|હોદ્દ',
    ];

    protected const STATES = ['inactive' => 'inactive|not active|left|resigned|ex|chh?odi (?:g\w*|didh\w*)|disabled|નિષ્ક્રિય|છોડી ગયેલ\p{L}*\p{M}*', 'active' => 'active|working|current|સક્રિય'];

    protected const AHEAD = INF;

    /** What can be asked of one employee => its words. */
    private const DETAILS = [
        'Mobile' => 'mobile|phone|contact|call|મોબાઇલ|મોબાઈલ|ફોન|નંબર|સંપર્ક', 'E-mail' => 'e-?mail(?: ?id)?|mail|ઇમેલ|ઈમેલ|ઇમેઇલ', 'Reporting manager' => 'manager|reports?(?: to)?|reporting|boss|senior|under|મેનેજર', 'Department' => 'dep(?:t|artment)|vibhag|વિભાગ', 'Job role' => 'job(?: ?(?:role|title))?|designation|hodd\w*|હોદ્દો',
        'Joined' => 'join\w*|joda\w*|જોડા\S*', 'Employee code' => '(?:employee |staff |emp )?(?:code|id(?! card))', 'Shift' => 'shift|timings?|શિફ્ટ', 'Birth date' => 'birth ?da(?:te|y)|dob|janm\w*|જન્મ\S*', 'City' => 'city|address|sarnam\w*|સરનામું',
    ];

    /** @var array<int,string>|null */
    private ?array $jobs = null;

    /** @var array<int,string>|null */
    private ?array $roles = null;

    public static function may(Scope $scope, string $tool): bool
    {
        return $tool !== 'employee_list' || self::others($scope);
    }

    public static function definitions(): array
    {
        return [
            self::tool('employee_list', 'Employees, counted and listed.', self::departmentField() + ['designation' => ['type' => 'string', 'description' => 'job role, only if named'], 'role' => ['type' => 'string', 'description' => 'user role (HR, manager ...), only if named'], 'status' => ['type' => 'string', 'enum' => ['active', 'inactive']], 'team' => ['type' => 'boolean'],
                'group_by' => ['type' => 'string', 'enum' => ['department', 'designation', 'role']]] + self::periodFields()),
            self::tool('employee_profile', 'One employee\'s details: department, job role, manager, shift, e-mail, mobile.', self::searchField()),
        ];
    }

    public static function guidance(): array
    {
        return ['"Who joined ...", "how many employees": employee_list, its period is the joining date. One named employee: employee_profile.'];
    }

    public static function agents(Scope $scope): array
    {
        return self::others($scope) ? [['name' => 'People Desk', 'role' => 'Employees and departments', 'blurb' => 'Finds an employee, a department\'s staff or this month\'s new joiners.',
            'can' => ['One employee\'s details', 'Staff of a department or job role', 'New joiners and inactive staff', 'Department wise strength'],
            'prompts' => ['How many employees are there, department wise?', 'Who joined this month?', 'Show my profile']]] : [];
    }

    public static function chips(Scope $scope): array
    {
        return self::others($scope) ? [['label' => 'Department strength', 'text' => 'Department wise employee count'], ['label' => 'New joiners', 'text' => 'Who joined this month?'], ['label' => 'My profile', 'text' => 'Show my profile']] : [['label' => 'My profile', 'text' => 'Show my profile']];
    }

    protected function knows(string &$rest): array
    {
        $said = [];
        foreach ($this->jobs() as $name) {
            if (mb_strlen($name) >= 4 && preg_match('/'.self::loosely($name).'/iu', $rest, $m)) {
                $rest = str_replace($m[0], ' ', $rest);
                $said['designation'] = $name;
                break;
            }
        }
        foreach ($this->roles() as $name) {
            $plain = mb_strtolower($name);
            // "employees" is everybody, not the role Employee
            if (! in_array($plain, ['employee', 'employees', 'staff', 'user'], true) && self::cut($rest, preg_quote($plain, '/').'s?(?: role| profile)?')) {
                $said['role'] = $name;
                break;
            }
        }
        // an organisation without an HR department has people of that role
        if (! isset($said['role']) && preg_grep('/\bhr\b/i', $this->roles()) && self::cut($rest, 'hr(?: (?:dep(?:t|artment)|vibhag|team|staff|people))?')) {
            $said['role'] = 'HR';
        }

        return $said;
    }

    /** "Show Rahul's details", "who is Rahul", "Rahul Patel": one person's record is asked for, though no module is named. */
    public function meant(string $message): bool
    {
        [$said, $rest] = $this->understood($message);
        if (! isset($said['person']) && ! isset($said['people']) || Words::change($message)) {
            return false;
        }

        return Words::has($message, 'profile|details?|info(?:rmation)?|who(?:[\'’]?s| is)|kon chh?e|mahiti|vigat\w*|પ્રોફાઇલ|માહિતી|વિગત\S*|કોણ છે') || (! Words::mine($message) && ! Words::pronoun($message) && Words::nothing($rest));
    }

    /** One person named: that person's record, or "who reports to Rahul", "Rahul's team". */
    public function plainly(string $message): ?array
    {
        [$said] = $this->understood($message);
        $who = array_intersect_key($said, ['person' => 1, 'people' => 1]);
        if (! $who || Words::change($message)) {
            // "accounts team ma kon che" is a list, "kon che" alone one person
            $group = array_intersect_key($said, ['department' => 1, 'designation' => 1, 'role' => 1, 'team' => 1, 'all' => 1]);
            $call = parent::plainly($message);

            return $call && $call[0] === 'employee_profile' && ($group || Words::has($message, self::DETAILS['Birth date']))
                ? ['employee_list', array_diff_key($said, ['all' => 1]), $this->nothingElse($message, 'kon|who')] : $call;
        }
        if (isset($who['person']) && ! Words::has($message, 'who(?:m)? (?:does|do)|kon[aei]|કોના|કોની') && (preg_match('/(?:reports?|reporting) to\s+(?!who)\S/iu', $message) || Words::has($message, '(?:employees?|staff|people|who (?:is|are|works?)) under|under ma|niche(?: na)?|team|ટીમ\S*|નીચે\S*'))) {
            return ['employee_list', ['under' => $who['person']], true];
        }

        return ['employee_profile', $who, $this->meant($message) || Words::has($message, implode('|', self::DETAILS))];
    }

    protected function employeeList(array $args, string $question): array
    {
        if (Words::has($question, self::DETAILS['Birth date'])) {
            return ['text' => $this->t('The employee list of the ERP does not carry birth dates, so I cannot tell whose birthday it is. For one employee I can: give me the name.', 'ERP ની કર્મચારી યાદીમાં જન્મ તારીખ આવતી નથી, એટલે કોનો જન્મદિવસ છે તે કહી શકાતું નથી. એક કર્મચારીની કહી શકું: નામ આપો.')];
        }
        $found = $this->scope->get('employees-management', ['status' => ($args['status'] ?? '') === 'inactive' ? 0 : 1]);
        if ($found[0] !== 200) {
            return $this->denied(['status' => $found[0], 'says' => $found[1]['message'] ?? '']);
        }
        $rows = $found[1]['data'] ?? [];
        $labels = [($args['status'] ?? '') === 'inactive' ? $this->t('inactive', 'inactive') : ''];
        if (isset($args['department'])) {
            $in = array_flip($this->departmentIds($args['department']));
            $rows = array_filter($rows, fn ($r) => isset($in[(int) $r['department_id']]));
            $labels[] = $args['department'];
        }
        foreach (['designation' => 'jobrole', 'role' => 'profile_name'] as $key => $column) {
            if (isset($args[$key])) {
                $rows = array_filter($rows, fn ($r) => mb_stripos((string) $r[$column], $args[$key]) !== false);
                $labels[] = $args[$key];
            }
        }
        if (isset($args['team'])) {
            $rows = array_filter($rows, fn ($r) => (int) $r['reporting_manager_id'] === $this->scope->user || (int) $r['employee_id'] === $this->scope->user);
            $labels[] = $this->t('your team', 'તમારી team');
        } elseif (isset($args['under'])) {
            $rows = array_filter($rows, fn ($r) => in_array((int) $args['under'], [(int) $r['reporting_manager_id'], (int) $r['employee_id']], true));
            $labels[] = $this->t('reporting to ', '').($args['under'] === $this->scope->user ? $this->t('you', 'તમારી team') : $this->nameOf((int) $args['under']).$this->t('', ' ની team'));
        }
        $undated = 0;
        [$from, $to, $label] = $this->period($args, '');
        if ($from || $to) {
            $undated = count(array_filter($rows, fn ($r) => self::day((string) $r['joined_date']) === ''));
            $rows = array_filter($rows, fn ($r) => self::day((string) $r['joined_date']) !== '' && (! $from || $r['joined_date'] >= $from) && (! $to || substr($r['joined_date'], 0, 10) <= $to));
            usort($rows, fn ($a, $b) => $b['joined_date'] <=> $a['joined_date']);
            $labels[] = $this->t('joined ', '').$label.$this->t('', ' માં જોડાયેલા');
        }
        $rows = array_values(array_map(fn ($r) => ['name' => self::spaced((string) $r['full_name']), 'code' => (string) $r['employee_no']] + $r, $rows));
        $n = count($rows);
        $note = $undated ? $this->t(" {$undated} employees have no joining date in the ERP, so they cannot be counted here.", " {$undated} કર્મચારીની joining date ERP માં નથી, એટલે તે આમાં ગણાયા નથી.") : '';
        if (! $n) {
            return $this->reply($labels, 'No employee matches this.'.$note, 'આવો કોઈ કર્મચારી નથી.'.$note);
        }
        $by = $args['group_by'] ?? (array_intersect_key($args, ['department' => 1, 'designation' => 1, 'role' => 1, 'team' => 1, 'under' => 1, 'period' => 1]) ? '' : 'department');
        $column = ['department' => 'department_name', 'designation' => 'jobrole', 'role' => 'profile_name'][$by] ?? null;
        $counts = $column ? self::tally($rows, $column) : [];
        $coded = array_filter(array_column($rows, 'code')) !== [];
        $columns = ($coded ? ['Code' => 'code'] : []) + ['Name' => 'name', 'Department' => 'department_name', 'Job role' => 'jobrole', 'User role' => 'profile_name', 'Mobile' => 'mobile'] + ($from || $to ? ['Joined' => fn ($r) => self::day((string) $r['joined_date'])] : []);
        $groups = count($counts);
        $title = ['department' => 'department', 'designation' => 'job role', 'role' => 'user role'][$by] ?? '';

        return $this->reply($labels,
            '**'.self::many($n, 'employee').'**'.($groups > 1 ? " in {$groups} {$title}s. Most: ".array_key_first($counts).' ('.reset($counts).').' : '.').$note.$this->shown($n),
            "**{$n} કર્મચારી**".($groups > 1 ? ", {$groups} {$title} માં. સૌથી વધુ: ".array_key_first($counts).' ('.reset($counts).').' : '.').$note.$this->shown($n), [
                $groups > 1 ? self::bars('Employees by '.$title, array_slice($counts, 0, 12, true)) : null,
                $groups > 12 ? self::table('Employees by '.$title, [ucfirst($title) => 'name', 'Employees' => 'n'], array_map(fn ($name, $count) => ['name' => $name, 'n' => $count], array_keys($counts), $counts)) : null,
                isset($args['group_by']) && ! isset($args['department']) && $n > 200 ? null : self::table('Employees', $columns, $rows)]);
    }

    protected function employeeProfile(array $args, string $question): array
    {
        $person = $this->who($args, Words::mine($question));
        if (! $person) {
            return ['ask' => 'search', 'text' => $this->t('Which employee? Give the name or the employee code.', 'કયા કર્મચારી? નામ કે employee code આપો.')];
        }
        $me = $this->isMe($person);
        if (! $me && ! self::others($this->scope)) {
            return $this->ownOnly();
        }
        // what a colleague keeps private is left out by the ERP's own rule
        [$status, $body] = $this->scope->get('employees-management/'.$person['id']);
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $r = $body['data'];
        $manager = $this->staff()[(int) ($r['reporting_manager_id'] ?: $r['employee_id'])] ?? null;
        $job = DB::table('s_user_jobrole')->where('id', (int) $r['allocated_standards'])->where('sub_institute_id', $this->scope->org)->whereNull('deleted_at')->value('jobrole');
        $inside = $me || $this->scope->is('admin', 'hr');
        $about = array_filter([
            'Name' => $person['name'], 'Employee code' => (string) $r['employee_no'], 'Department' => $person['department'], 'Job role' => (string) $job, 'User role' => (string) ($this->roles()[(int) $r['user_profile_id']] ?? ''),
            'Reporting manager' => $manager['name'] ?? '', 'Shift' => trim(($r['shift_name'] ?? '').($r['shift_start'] ? ' ('.self::clock($r['shift_start']).' - '.self::clock($r['shift_end']).')' : '')), 'E-mail' => (string) $r['email'], 'Mobile' => (string) $r['mobile'],
            'Joined' => self::day((string) $r['joined_date']), 'City' => $inside ? (string) $r['city'] : '', 'Gender' => $inside ? (['M' => 'Male', 'F' => 'Female'][(string) $r['gender']] ?? '') : '', 'Birth date' => $inside ? self::day((string) $r['birthdate']) : '',
        ], fn ($v) => trim((string) $v) !== '');
        $missing = $manager ? '' : $this->t(' No reporting manager is set.', ' Reporting manager નાખેલા નથી.');
        $line = implode(', ', array_filter([$job, $person['department']]));
        $asked = Words::has($question, 'profile|details?|everything|mahiti|vigat|પ્રોફાઇલ|માહિતી|વિગત') ? [] : array_keys(array_filter(self::DETAILS, fn ($words) => Words::has($question, $words)));
        if ($asked) {
            // the one thing asked for, not the whole record
            $say = fn (string $none, string $hidden) => implode("\n", array_map(fn ($k) => "- {$k}: ".(isset($about[$k]) ? "**{$about[$k]}**" : (in_array($k, ['City', 'Birth date'], true) && ! $inside ? $hidden : $none)), $asked));

            return $this->reply([$me ? $this->t('You', 'તમે') : self::whoLine($person)], $say('not entered in the ERP', 'not shown to your login'), $say('ERP માં નાખેલું નથી', 'તમારા login ને દેખાતું નથી'));
        }

        return $this->reply([$me ? $this->t('You', 'તમે') : ''], "**{$person['name']}**".($line ? ": {$line}." : '.').$missing, "**{$person['name']}**".($line ? ": {$line}." : '.').$missing, [
            self::table($me ? 'Your profile' : 'Employee', ['Detail' => 'k', 'Value' => 'v'], array_map(fn ($k, $v) => ['k' => $k, 'v' => $v], array_keys($about), $about))]);
    }

    /** @return array<int,string>  job roles, the longest name first */
    private function jobs(): array
    {
        return $this->jobs ??= DB::table('s_user_jobrole')->where('sub_institute_id', $this->scope->org)->whereNull('deleted_at')->orderByRaw('CHAR_LENGTH(jobrole) DESC')->distinct()->pluck('jobrole')->map(fn ($n) => self::spaced((string) $n))->filter()->values()->all();
    }

    /** @return array<int,string>  id => name of the user roles, the longest name first */
    private function roles(): array
    {
        return $this->roles ??= DB::table('tbluserprofilemaster')->where('sub_institute_id', $this->scope->org)->orderByRaw('CHAR_LENGTH(name) DESC')->pluck('name', 'id')->map(fn ($n) => self::spaced((string) $n))->all();
    }
}
