<?php

namespace App\Support\Agents;

use App\Services\Attendance\RosterTimeline;
use Illuminate\Support\Facades\DB;

/** Attendance: one person's days, a day of the whole staff, reports, punching and corrections. */
final class AttendanceTools extends Module
{
    public const KEY = 'attendance';

    public const TITLE = 'Attendance';

    public const ABOUT = 'Attendance of an employee, who is present, absent or late, attendance reports, punching in and out, and correcting a day.';

    public const LIKE = 'was the whole accounts team in yesterday morning';

    public const RECORDS = 'attendance, punches or shifts';

    public const GLOSSARY = ', hajri = attendance, gerhajar = absent, modu = late, sudharo = correct';

    public const WORDS = self::WENT.'|attendance|h[ae]*jri|haajar|hajar(?![a-z])|ger ?hajar|present(?![a-z])|absent|punch|clock(?:ed)? ?(?:in|out)|check(?:ed)? ?(?:in|out)(?![a-z])|late(?![a-z])|late ?comers?|mod[aiou](?![a-z])|regulari[sz]|shift|work(?:ing)? hours|kalak(?: \w+){0,2} (?:kaam|kam)(?![a-z])|(?:kaam|kam|office|nokri|duty) (?:par |per |pr |upar |ma )?(?:nathi )?(?:aa?v(?:e|i|o|se|she|y[aou]|el\w*))(?![a-z])|ketl[ao] divas(?: \w+){0,2} (?:kaam|kam) kar\w*|હાજરી|હાજર|ગેરહાજર|પંચ|મોડ[ાીુો]|(?:kaam|kam|nokri|duty) (?:par|per|pr|upar)(?: (?:kon|ketl[ao]|koi|badha))? (?:che|chhe|hat[aiou]|nathi)(?![a-z])|કલાક(?: \S+){0,2} કામ|(?:કામ|નોકરી) (?:પર|ઉપર) (?:આવ|છે|હત|નથી)|ઓફિસે? આવ';

    public const GENERAL = 'late|late ?comers?|mod[aiou]|present|absent|shift|work(?:ing)? hours|check(?:ed)? ?(?:in|out)|મોડ[ાીુો]';

    /** "My card did not work", "thumb lagyo nathi": the punch of that day is missing. */
    private const REFUSED = '(?<!credit )(?<!debit )(?<!atm )(?<!sim )(?:(?:card|biometrics?|thumb(?: ?print)?|finger ?print|punch(?:ing)? machine)(?: \w+){0,2} (?:did|does|do|is|was|has|could|would)(?:n.?t| not) (?:work|read|scan|tak|punch|register|recogni[sz])\w*'
        .'|(?:card|biometrics?|thumb(?: ?print)?|finger ?print|punch(?:ing)? machine)(?: \w+){0,2} (?:(?:na|nathi|nahi) (?:chal|lag|tha|aa?v)\w*|(?:chal|lag|tha|aa?v)\w* (?:na|nathi|nahi|naho?t\w*))(?![a-z])|(?:કાર્ડ|થમ્બ|અંગૂઠ\S*|ફિંગર\S*)(?: \S+){0,2} (?:(?:ન|નથી|નહીં) (?:ચાલ|લાગ|થ)\S*|(?:ચાલ|લાગ|થ)\S* (?:નથી|નહીં|નહિ|નહોત\S*)))';

    private const PLACE = '(?:office|offis|duty|nokri|kaam|kam) (?:ma|par|per|pr|upar)(?![a-z])';

    private const PLACE_GU = '(?:ઓફિસ|ઑફિસ|નોકરી|ડ્યુટી|કામ) ?(?:માં|પર|ઉપર)';

    /** "When did Rahul leave", but not "when did I last take leave". */
    private const WENT = '(?:when|what time) (?:did|do|does)(?: \w+){1,3}? (?:come|arrive|reach|go(?: home)?|(?<!take )(?<!taken )(?<!get )(?<!have )(?<!on )(?<!for )(?<!my )(?<!his )(?<!her )(?<!the )(?<!sick )(?<!casual )leave)(?! (?:start|end|begin|finish|request|balance|application)s?)(?![a-z])';

    /** "Rahul ketla vagye aavyo", "hu kyare gayo": when somebody came or went. */
    private const CAME = '(?:ketla vag\w*|kyare|kay[ai] (?:samaye|time))(?: \w+){0,3} (?:aa?v(?:y[aou]|i)|gay[aou]|nikl\w*|nikal\w*|pahon?ch\w*|poch\w*)(?![a-z])|(?:ક્યારે|કેટલા વાગ્યે)(?: \S+){0,3} (?:આવ્ય|આવી|ગય|નીકળ|પહોંચ)';

    /** "Is the accounts team in yet?", "who is here?": said of a group; of one person it is the name that tells. */
    private const HERE = '(?:team|department|dept|staff|everybody|everyone|anybody|anyone|somebody|someone|nobody|who)(?: (?:is|are|not|all|else|has|have|come|now|still|already|yet)){0,3} (?:in|here|reached|arrived)(?: (?:yet|already|today|now|so far|this morning|till now))?(?=\W*$)'
        .'|(?:kon|ketl[ao]|badh[ao]|koi)(?: \w+){0,3} '.self::PLACE.'|'.self::PLACE.'(?: \w+){0,2} (?:kon|ketl[ao]|koi)(?![a-z])|(?:કોણ|કેટલા)(?: \S+){0,3} '.self::PLACE_GU.'|'.self::PLACE_GU.'(?: \S+){0,2} (?:કોણ|કેટલા)';

    public const WEAK = self::REFUSED.'|'.self::ENDS.'|'.self::HERE.'|'.self::CAME.'|corrections?(?![a-z])|(?:who|whos|anybody|anyone|somebody|someone|everybody|everyone|kon)(?: \w+){0,2} missing(?![a-z])|(?:come|comes|coming|came|report(?:ed)?)(?: \w+)? (?:to|in|into|for|at|on) (?:the )?(?:work|office|duty|time)(?![a-z])|(?:turn|show)(?:ed|s)? up(?![a-z])|(?:at|in|on|to) (?:the )?(?:work|office|duty)(?![a-z])|hours?(?! of)(?: \w+){1,3} work(?:ed|ing)?(?![a-z])|work(?:ed|ing)?(?: \w+){0,2} hours?(?![a-z])|days?(?: \w+){1,3} work(?:ed|ing)?(?![a-z])|(?:has|have|did) (?!(?:the|my|our|your|any|this|that) (?!team|staff|manager|boss))(?:\w+ ){1,3}?(?:come|arrived?|reach(?:ed)?)(?![a-z])|came|aa?vy[aou](?![a-z])|(?<!salary )(?<!pagar )(?<!payment )(?<!paisa )(?<!slip )(?<!mail )(?<!message )aa?vi (?:che|chhe|hati|nathi|gai)(?![a-z])|nathi aa?vi(?![a-z])|આવ્ય[ાોું]|આવી (?:છે|હતી|નથી)';

    protected const ASIDE = 'in(?![a-z])|leave|arrive|reach|go(?![a-z])|vag[ye]\w*|offis|ઑફિસ|વાગ\S*|here|reached|arrived|team(?![a-z])|department|dept|requests?|applications?|arji|come|comes|coming|came|turn|turned|turns|show|showed|shows|up|work|worked|working|hours?|office|duty|kaam|kam|nokri|par|upar|aa?v\w*|નોકરી|કામ|ઓફિસ|આવ\S*|હત\S*';

    /** Who came first or went last on a day. "Last week" and "the first of June" are times, not people. */
    private const FIRST = '(?:first|earliest)(?! (?:half|week|day|shift|time|of|\d))|(?:sauthi |sau thi )(?:pahel|pehl|vahel)\w*|(?:pahel|pehl|vahel)[uo]|સૌથી (?:પહેલ|વહેલ)\S*|પહેલ[ુો]\S*';

    private const LAST = '(?:last|latest)(?! (?:week|month|year|night|few|couple|quarter|evening|shift|day|time|\d|mon|tue|wed|thu|fri|sat|sun|jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec))|(?:sauthi |sau thi )(?:chh?el|mod[aiu])\w*|chh?elle|સૌથી (?:છેલ્લ|મોડ)\S*|છેલ્લે';

    private const COMING = 'come|comes|came|arrives?|arrived|reach(?:es|ed)?|(?:punch|check|clock)(?:ed)?[\s-]?in|aa?vy[aou]|aa?vi|aa?vel\w*|pahon?ch\w*|poch\w*|આવ\S*|પહોંચ\S*';

    private const GOING = 'to leave|left|to go|goes|went|gone|(?:punch|check|clock)(?:ed)?[\s-]?out|gay[aou]|gai|nikl\w*|nikal\w*|ગય\S*|ગઈ|નીકળ\S*';

    private const ENDS = '(?:'.self::FIRST.'|'.self::LAST.')(?: \S+){0,4} (?:'.self::COMING.'|'.self::GOING.')(?![\p{L}\p{M}])|(?:'.self::COMING.'|'.self::GOING.')(?: \S+){0,2} (?:'.self::FIRST.'|'.self::LAST.')(?![\p{L}\p{M}])|(?:'.self::FIRST.'|'.self::LAST.') (?:in|out)(?=\W*$| today| yesterday| on )';

    public const LABELS = [
        'attendance_person' => 'One employee\'s attendance', 'attendance_day' => 'Attendance of a day', 'attendance_report' => 'Attendance reports', 'correction_list' => 'Attendance correction requests',
        'punch' => 'Punch in or out', 'correct_attendance' => 'Correct a day\'s attendance', 'decide_correction' => 'Approve or reject a correction',
    ];

    public const ACTIONS = ['punch', 'correct_attendance', 'decide_correction'];

    protected const ABOUT_OTHERS = ['correct_attendance', 'decide_correction'];

    public const WRITES = [
        'punch_in' => ['POST', 'attendance/punch-in'], 'punch_out' => ['POST', 'attendance/punch-out'], 'correct_attendance' => ['POST', 'attendance/regularisations'],
        'correct_employee_attendance' => ['POST', 'attendance/admin/corrections'], 'decide_correction' => ['POST', 'attendance/regularisations/{id}/decision'],
    ];

    public const PAGES = [
        '/module/hrit-solutions/attendance-management/attendance-reports' => 'Attendance Reports', '/module/hrit-solutions/attendance-management/manage-employee-attendance' => 'Manage Employee Attendance',
        '/module/hrit-solutions/attendance-management/monthly-attendance-report' => 'Monthly Attendance Report', '/module/reports/hrms-reports/attendance-report' => 'Attendance Report',
        '/module/reports/hrms-reports/new-attendance-report' => 'New Attendance Report', '/module/reports/hrms-reports/dept-wise-attendance-report' => 'Department Wise Attendance Report', '/module/reports/hrms-reports/monthly-attendance-report' => 'Monthly Attendance Report',
    ];

    public const PERSON = 'attendance_person';

    protected const ASKS = [
        'decide_correction' => 'approve(?!d)|reject(?!ed)|(?:na)?manjur (?:kar(?!el)|api|aap(?!el))|મંજૂર કર(?!ેલ)|મંજુર કર(?!ેલ)|નામંજૂર કર(?!ેલ)',
        'correct_attendance' => self::REFUSED.'|correct(?!ed|ions?(?: requests?| list|s)|ion$)|regulari[sz]e|forgot|forget|missed|bhul\w*|rahi g\w*|sudhar\w*|fix|wrong|khot[iauo]|change my (?:punch|attendance)|ભૂલ|સુધાર|રહી ગ|ખોટ',
        'punch' => 'punch (?:me )?(?:in|out)|check ?(?:in|out)|clock (?:me )?(?:in|out)|punch (?:kar|maar|mar|lag)\w*|(?:mari |my )?(?:h[ae]*jri|attendance) (?:pur|bhar|mark|lag)\w*|mark (?:my )?(?:attendance|present)|પંચ (?:ઇન|ઈન|આઉટ|કર)|હાજરી પૂર',
        'correction_list' => '(?:corrections?|regulari[sz]ations?|sudhar[ao])(?: (?:requests?|applications?|arji))?',
        'attendance_report' => '(?:department|employee|day|month|date|dept|staff|person)[\s-]*(?:wise|vise)|(?:by|per|each|every) (?:department|employee|day|month)|(?:vibhag|mahin\w*|divas|tarikh|karmachari) (?:pramane|mujab|wise|vise)|report|summary|percent\w*|\d+(?:\.\d+)? ?(?:%|taka)|below|above|less than|more than|(?:thi|karta) (?:och\w*|vadh\w*)|(?:most|least|poorest|best|worst|lowest|highest|always|often|usually|regularly|frequently|kayam|hamesha|roj|daily)(?![a-z])|sauthi(?: (?:vadh|och)\w*)?|સૌથી(?: (?:વધ|ઓછ)\S*)?|ટકા|રિપોર્ટ|(?:વિભાગ|મહિના|દિવસ|કર્મચારી) (?:પ્રમાણે|મુજબ)',
        'attendance_day' => self::HERE.'|'.self::WENT.'|'.self::CAME.'|(?:come|comes|coming|came|report(?:ed)?)(?: \w+)? (?:to|in|into|for|at|on) (?:the )?(?:work|office|duty|time)|(?:turn|show)(?:ed|s)? up|(?:at|in|on|to) (?:the )?(?:work|office|duty)|(?:kaam|kam|office|nokri|duty) (?:par |per |pr |upar |ma )?(?:nathi )?aa?v\w*|kalak|કલાક|(?:કામ|નોકરી|ઓફિસે?) (?:પર |ઉપર )?આવ|attendance|h[ae]*jri|who|kon|ketl\w*|how many|absent|late|present|haajar|hajar|ger ?hajar|mod[aiou]|not (?:come|here)|n(?:athi|a) (?:aavy|avy)\w*|હાજરી|હાજર|ગેરહાજર|કોણ|કેટલ|મોડ|shift|hours|punch',
    ];

    protected const STATES = [
        'absent' => 'absent|not (?:in|here)(?=(?: (?:yet|today|now|so far|this morning|till now))?\W*$)|(?<!punch )(?<!punch is )(?<!punches )(?<!in )(?<!out )missing(?! (?:a |the |their |my )?(?:punch|out|in)(?![a-z]))|ger ?hajar|(?:nathi|na) aa?vi|aa?vi nathi|(?:did|do|does|has|have)(?:n.?t| not) (?:punch(?:ed)?(?! out)|turn(?:ed)? up|show(?:ed)? up|come|came|report(?:ed)?)(?: (?:to|at|for|in) (?:the )?(?:work|office|duty))?|not (?:come|here|present|punched(?: in)?|(?:in|at) (?:the )?(?:office|work|duty))|(?:nathi|na) (?:aavya|avya|aavyu|avyu|aavyo|avyo)|(?:aavya|avya|aavyu|avyu|aavyo|avyo|aavel\w*) nathi|ગેરહાજર|નથી આવ્યા|આવ્યા નથી', 'late' => 'late(?: ?comers?)?|mod[aiou](?: \w*avy\w*)?|મોડ[ાીુો](?: આવ\p{L}*\p{M}*)?',
        'leave' => 'on leave', 'present' => 'present|haajar|hajar|હાજર',
        'pending' => 'pending|waiting(?: for approval)?|baki|બાકી', 'approved' => 'approved|manjur(?: thayel\w*)?|મંજૂર', 'rejected' => 'rejected|namanjur(?: thayel\w*)?|નામંજૂર',
    ];

    /** Those of STATES that a correction request has, not a day. */
    private const DECIDED = ['pending', 'approved', 'rejected'];

    /** A day that is not over has no attendance yet, so a date without a year is a past one. */
    protected const AHEAD = INF;

    private const SHOWN = ['present' => 'Present', 'incomplete' => 'In, not out yet', 'late' => 'Late', 'leave' => 'On leave', 'absent' => 'Absent', 'holiday' => 'Holiday', 'weekend' => 'Weekly off', 'upcoming' => 'Not started', 'unset' => 'No record'];

    private const MODES = ['office' => 'Office', 'home' => 'Home', 'field' => 'Field'];

    /** Lists of everybody are for HR and administrators, as in the ERP's own attendance screens. */
    public static function may(Scope $scope, string $tool): bool
    {
        return ! in_array($tool, ['attendance_day', 'attendance_report'], true) || ($scope->is('admin', 'hr') && self::others($scope));
    }

    public static function definitions(): array
    {
        $status = ['status' => ['type' => 'string', 'enum' => ['present', 'absent', 'late', 'leave', 'missing_out']]];

        return [
            self::tool('attendance_person', 'Attendance of one employee, or of the user: days present, absent, late, punch times.', self::searchField() + self::periodFields()),
            self::tool('attendance_day', 'All employees on one day: who is present, absent, late or on leave, who came first or left last.', $status + ['edge' => ['type' => 'string', 'enum' => ['first_in', 'last_in', 'first_out', 'last_out'], 'description' => 'who came first or last, who left first or last']] + self::departmentField() + self::periodFields()),
            self::tool('attendance_report', 'Attendance of a month or longer for all employees, grouped, with percentages.', ['group_by' => ['type' => 'string', 'enum' => ['employee', 'department', 'day', 'month']], 'below' => ['type' => 'number', 'description' => 'only employees under this percentage'], 'above' => ['type' => 'number']] + $status + self::departmentField() + self::periodFields()),
            self::tool('correction_list', 'Requests to correct attendance.', ['status' => ['type' => 'string', 'enum' => ['pending', 'approved', 'rejected']]] + self::searchField()),
            self::tool('punch', 'Prepare punching the user in or out now.', ['side' => ['type' => 'string', 'enum' => ['in', 'out']]]),
            self::tool('correct_attendance', 'Prepare a correction of a past day: a forgotten or wrong punch.', ['reason' => ['type' => 'string', 'description' => 'why, in the user\'s own words']] + self::searchField() + self::periodFields()),
            self::tool('decide_correction', 'Prepare the approval or rejection of a correction request.', self::searchField()),
        ];
    }

    public static function guidance(): array
    {
        return ['One named employee or "my": attendance_person. Everybody on one day ("who is absent today"): attendance_day. A month, percentages or "department wise": attendance_report.'];
    }

    public static function agents(Scope $scope): array
    {
        return self::may($scope, 'attendance_day')
            ? [['name' => 'Attendance Desk', 'role' => 'Attendance and punches', 'blurb' => 'Shows who came, who is late and whose punch is missing, and prepares corrections for you to confirm.',
                'can' => ['Present, absent and late today', 'One employee\'s month', 'Department and month reports', 'Punch and correction requests'],
                'prompts' => ['Who is absent today?', 'Show my attendance this month', 'Department wise attendance last month']]]
            : [['name' => 'Attendance Desk', 'role' => 'Your attendance', 'blurb' => 'Shows your days and hours, and prepares a punch or a correction for you to confirm.',
                'can' => ['Your attendance, day by day', 'Punch in and out', 'A forgotten or wrong punch', 'Your correction requests'],
                'prompts' => ['Show my attendance this month', 'Punch in', 'I forgot to punch out yesterday']]];
    }

    public static function chips(Scope $scope): array
    {
        return array_values(array_filter([['label' => 'My attendance', 'text' => 'Show my attendance this month'], self::may($scope, 'attendance_day') ? ['label' => 'Absent today', 'text' => 'Who is absent today?'] : null,
            ['label' => 'Punch in', 'text' => 'Punch in'], ['label' => 'Forgot to punch out', 'text' => 'I forgot to punch out yesterday']]));
    }

    protected function knows(string &$rest): array
    {
        $said = [];
        foreach (['first' => self::FIRST, 'last' => self::LAST] as $end => $which) {
            foreach (['in' => self::COMING, 'out' => self::GOING] as $side => $did) {
                if (Words::has($rest, "(?:{$which})(?: \S+){0,4} (?:{$did})|(?:{$did})(?: \S+){0,2} (?:{$which})|(?:{$which}) {$side}(?=\W*$| today| yesterday| on )")) {
                    self::cut($rest, $which);
                    self::cut($rest, $did.'|'.$side.'|kon|કોણ');

                    return ['edge' => $end.'_'.$side];
                }
            }
        }
        if (self::cut($rest, '(?:no|not|missing|without)(?: an?| the| their| his| her)? punch(?:ed)?[\s-]?out|punch[\s-]?out(?: is| was)? missing|punch[\s-]?out (?:nathi|baki)')) {
            $said['status'] = 'missing_out';
        } elseif (self::cut($rest, '(?:punch|check|clock)(?:ed)?[\s-]?(?:me )?in|પંચ ઇન|પંચ ઈન')) {
            $said['side'] = 'in';
        } elseif (self::cut($rest, '(?:punch|check|clock)(?:ed)?[\s-]?(?:me )?out|પંચ આઉટ')) {
            $said['side'] = 'out';
        }

        return $said + ($limit = Words::limit($rest)) + ($limit && self::cut($rest, '(?:below|under|less than|above|over|more than|at ?least)?\s*\d+(?:\.\d+)?\s*(?:%|percent|taka|ટકા)?(?:\s*(?:thi|karta|થી|કરતાં?)\s*(?:och\w*|vadh\w*|nich\w*|upar|ઓછ\S*|વધ\S*))?') ? [] : []);
    }

    /** One person is asked about, or the login may see nobody else: then it is that person's attendance, whichever list the words fit. */
    public function plainly(string $message): ?array
    {
        $call = parent::plainly($message);
        [$said] = $this->understood($message);
        if (isset($said['edge']) && ! isset($said['person']) && ! isset($said['people'])) {
            return ['attendance_day', array_diff_key($said, ['group_by' => 1, 'all' => 1]), $this->nothingElse($message, self::ENDS)];
        }
        // "Rahul aaje aavyo che", "has Rahul come today"
        if (! $call && (isset($said['person']) || isset($said['people'])) && ! Words::change($message) && Words::has($message, 'aa?vy[aou]|aa?vi|come|came|arrived?|reach(?:ed)?|આવ્ય[ાોું]|આવી')) {
            return ['attendance_person', array_diff_key($said, ['status' => 1, 'side' => 1, 'group_by' => 1]), $this->nothingElse($message, 'come|came|arrive|reach')];
        }
        if (! $call || ! in_array($call[0], ['attendance_day', 'attendance_report'], true)) {
            return $call;
        }
        if (in_array($said['status'] ?? '', self::DECIDED, true)) {
            return ['correction_list', array_intersect_key($said, ['status' => 1, 'person' => 1, 'people' => 1]), $call[2]];
        }
        $one = isset($said['person']) || isset($said['people']);
        $everybody = isset($said['department']) || in_array($said['group_by'] ?? '', ['department', 'employee'], true) || Words::has($message, 'who|kon|ketl\w*|how many|all|badha|everyone|everybody|staff|employees?|કોણ|કેટલા|બધા');
        if ($one || (! $everybody && ! self::may($this->scope, 'attendance_day'))) {
            return ['attendance_person', array_diff_key($said, ['status' => 1, 'side' => 1, 'group_by' => 1]), $call[2] || $one];
        }
        // a month of everybody is a report; "today" or one date is a day
        if ($call[0] === 'attendance_day') {
            [$from, $to] = $this->period($said, 'today', $this->year());
            if ($from !== $to) {
                return ['attendance_report', array_diff_key($said, ['side' => 1]), $call[2]];
            }
        }

        return $call;
    }

    public function run(string $name, array $args, string $question = '', bool $sure = false): array
    {
        if (! $sure && in_array($name, ['attendance_day', 'attendance_report'], true)) {
            $said = $this->understood($question)[0];
            if (isset($said['person']) || isset($said['people'])) {
                $name = 'attendance_person';
            }
        }

        return parent::run($name, $args, $question, $sure) + ['tool' => $name];
    }

    // ---- lookups ----------------------------------------------------------------------------------------------------

    protected function attendancePerson(array $args, string $question): array
    {
        $person = $this->who($args);
        $me = $this->isMe($person);
        if (! $me && ! ($this->scope->is('admin', 'hr') && self::others($this->scope))) {
            return $this->ownOnly();
        }
        $today = self::today();
        [$from, $to, $label] = $this->sofar($args);
        $who = $me ? $this->t('You', 'તમે') : self::whoLine($person);
        if ($from > $today) {
            // "hu kale modo aavish": nothing in the ERP takes that
            $ahead = Words::has($question, 'late|mod[aiou]|early|vah?el\w*|મોડ\S*|વહેલ\S*') ? ['The ERP has no request for coming late or leaving early, so tell your manager. For half a day you can ask for a half-day leave.', 'મોડા આવવા કે વહેલા જવા માટે ERP માં કોઈ અરજી નથી, એટલે તમારા manager ને જણાવો. અડધા દિવસ માટે half day રજા માંગી શકાય.']
                : ['That day has not come yet, so there is no attendance.', 'તે દિવસ હજી આવ્યો નથી, એટલે હાજરી નથી.'];

            return $this->reply([$who, self::day($from)], ...$ahead);
        }
        [$status, $a] = $this->scope->get('attendance/my-attendance', ['from_date' => $from, 'to_date' => $to, 'employee' => $person['id']]);
        if ($status !== 200 || empty($a['calendar'])) {
            return $this->denied(['status' => $status === 200 ? 500 : $status, 'says' => $a['message'] ?? '']);
        }
        $days = array_map(fn ($d) => $d + ['in' => self::clock($d['punchin_time']), 'out' => self::clock($d['punchout_time']), 'shown' => $this->dayShown($d, $today)], $a['calendar']);
        if ($from === $to) {
            return $this->oneDay($days[0], $who, $me, $person, $today);
        }
        $came = (int) $a['presentDays'] + (int) $a['lateDays'];
        // a working day that is not over is neither present nor absent until the first punch, whatever the ERP counts it as
        $waiting = current(array_filter($days, fn ($d) => $d['date'] === $today && $d['shown'] === 'Not punched in yet'));
        $absent = (int) $a['absentDays'] - ($waiting && $waiting['status'] === 'absent' ? 1 : 0);
        $open = count(array_filter($days, fn ($d) => $d['in'] !== '' && $d['out'] === '' && $d['date'] < $today));
        $working = (int) $a['workingDays'] - ($waiting ? 1 : 0);
        $rows = array_filter($days, fn ($d) => $d['shown'] !== '' && $d['shown'] !== 'Weekly off');
        $extra = count(array_filter($days, fn ($d) => $d['in'] !== '' && ! $d['is_working_day']));
        $counted = $came + (int) $a['leaveDays'] + $absent;
        if (! $rows && ! $working) {
            return $this->reply([$who, $label], 'No attendance is recorded in this period, and no work schedule is set, so absent days cannot be counted either.', 'આ સમયમાં કોઈ હાજરી નોંધાયેલી નથી, અને work schedule પણ નાખેલો નથી, એટલે ગેરહાજર દિવસ પણ ગણી શકાતા નથી.');
        }
        $en = ($me ? 'You came' : $person['name'].' came').' on **'.self::many($came, 'day').'**'.($extra ? ", {$extra} of them on a day off" : ($working ? " of {$working} working days" : '')).((int) $a['lateDays'] ? ", late on {$a['lateDays']}" : '').((int) $a['leaveDays'] ? '. On leave: '.self::many((int) $a['leaveDays'], 'day') : '').($a['has_roster'] ? '. Absent: '.self::many($absent, 'day') : '').'.'
            .($a['has_roster'] ? '' : ' No work schedule is set'.($me ? ' for you' : '').', so absent and late days cannot be counted.').($open ? ' The punch-out is missing on '.self::many($open, 'day').'.' : '').($waiting ? ' No punch-in yet today.' : '');
        $gu = ($me ? 'તમે' : $person['name'])." **{$came} દિવસ** હાજર".($extra ? " (તેમાંથી {$extra} રજાના દિવસે)" : ($working ? " ({$working} કામના દિવસમાંથી)" : '')).((int) $a['lateDays'] ? ", {$a['lateDays']} દિવસ મોડા" : '').((int) $a['leaveDays'] ? ". રજા: {$a['leaveDays']} દિવસ" : '').($a['has_roster'] ? ". ગેરહાજર: {$absent} દિવસ" : '').'.'
            .($a['has_roster'] ? '' : ' Work schedule નાખેલો નથી, એટલે ગેરહાજર અને મોડા દિવસ ગણી શકાતા નથી.').($open ? " {$open} દિવસ punch-out બાકી છે." : '').($waiting ? ' આજે હજી punch-in થયું નથી.' : '');
        $columns = ['Date' => 'date', 'Day' => fn ($d) => substr($d['day_name'], 0, 3), 'Status' => 'shown', 'In' => 'in', 'Out' => 'out', 'Hours' => fn ($d) => $this->hours($d['in'], $d['out']), 'Mode' => fn ($d) => $d['in'] !== '' ? self::MODES[$d['work_mode']] ?? '' : ''];

        return $this->reply([$who, $label], $en, $gu, [
            self::stats(['Present' => $came] + ($a['has_roster'] ? ['Late' => (int) $a['lateDays'], 'Absent' => $absent] : []) + ['On leave' => (int) $a['leaveDays']] + ($a['has_roster'] && $counted ? ['Attendance' => self::percent($came / $counted * 100)] : [])),
            self::table('Days', $columns, array_reverse($rows)),
        ]);
    }

    private function oneDay(array $d, string $who, bool $me, array $person, string $today): array
    {
        $shift = '';
        if ($d['date'] === $today) {
            [, $s] = $this->scope->get('attendance/self-summary', ['employee' => $person['id']]);
            $shift = ! empty($s['shift']['expected_in']) ? self::clock($s['shift']['expected_in']).' - '.self::clock($s['shift']['expected_out']) : '';
        }
        $name = $me ? 'You' : $person['name'];
        $nameGu = $me ? 'તમે' : $person['name'];
        $hours = $this->hours($d['in'], $d['out']);
        [$en, $gu] = match (true) {
            $d['in'] !== '' && $d['out'] !== '' => ["{$name} came at **{$d['in']}** and left at **{$d['out']}**".($hours ? " ({$hours} hours)" : '').'.', "{$nameGu} **{$d['in']}** વાગ્યે આવ્યા અને **{$d['out']}** વાગ્યે ગયા".($hours ? " ({$hours} કલાક)" : '').'.'],
            $d['in'] !== '' => ["{$name} came at **{$d['in']}**. ".($d['date'] === $today ? 'No punch-out yet.' : 'The punch-out is missing.'), "{$nameGu} **{$d['in']}** વાગ્યે આવ્યા. ".($d['date'] === $today ? 'હજી punch-out થયું નથી.' : 'Punch-out બાકી છે.')],
            $d['shown'] === 'Not punched in yet' => ["{$name} ".($me ? 'have' : 'has').' not punched in yet today.', "{$nameGu} આજે હજી punch-in કર્યું નથી."],
            $d['shown'] === '' => ['No attendance is recorded for this day, and no work schedule says whether it was a working day.', 'આ દિવસની કોઈ હાજરી નોંધાયેલી નથી, અને તે કામનો દિવસ હતો કે નહીં તેનો schedule પણ નથી.'],
            default => ["{$name}: **{$d['shown']}**.", "{$nameGu}: **{$d['shown']}**."],
        };
        $late = $d['status'] === 'late' ? $this->t(' That was late.', ' મોડા આવ્યા.') : '';

        return $this->reply([$who, self::day($d['date']).', '.$d['day_name']], $en.$late, $gu.$late, $shift || $d['in'] !== '' ? [self::stats(['In' => $d['in'] ?: '-', 'Out' => $d['out'] ?: '-'] + ($hours ? ['Hours' => $hours] : []) + ($shift ? ['Shift' => $shift] : []))] : []);
    }

    /** What one day of the calendar is called. */
    private function dayShown(array $d, string $today): string
    {
        return match (true) {
            $d['status'] === 'leave' => 'On leave'.($d['leave_type'] ? ' ('.$d['leave_type'].')' : ''),
            $d['date'] === $today && ($d['status'] === 'absent' || in_array($d['status'], [null, 'upcoming'], true) && $d['is_working_day'] && ! $d['is_holiday']) => 'Not punched in yet',
            $d['status'] !== null => self::SHOWN[$d['status']] ?? ucfirst((string) $d['status']),
            (bool) $d['is_holiday'] => 'Holiday'.($d['holiday_name'] ? ' ('.$d['holiday_name'].')' : ''),
            ! $d['is_working_day'] => 'Weekly off',
            default => '',
        };
    }

    private function hours(string $in, string $out): string
    {
        if ($in === '' || $out === '') {
            return '';
        }
        $minutes = (strtotime($out) - strtotime($in)) / 60;

        return $minutes > 0 ? sprintf('%d:%02d', intdiv((int) $minutes, 60), $minutes % 60) : '';
    }

    protected function attendanceDay(array $args, string $question): array
    {
        $today = self::today();
        [$from, $to] = $this->period($args, 'today', $this->year());
        if ($from !== $to && isset($args['edge'])) {
            return $this->reply([self::day($from).' - '.self::day($to)], 'Who came first or left last can be told for one day. Name the day, for example "who came first on 20 August".', 'સૌથી પહેલા કોણ આવ્યું કે છેલ્લે કોણ ગયું તે એક દિવસ માટે કહી શકાય. દિવસ લખો, જેમ કે "20 August ના સૌથી પહેલા કોણ આવ્યું".');
        }
        if ($from !== $to) {
            return $this->attendanceReport($args, $question) + ['tool' => 'attendance_report'];
        }
        if ($from > $today) {
            return $this->reply([self::day($from)], 'That day has not come yet, so there is no attendance.', 'તે દિવસ હજી આવ્યો નથી, એટલે હાજરી નથી.');
        }
        $grid = $this->grid(substr($from, 0, 7), $args);
        if (! isset($grid['rows'])) {
            return $this->denied($grid);
        }
        $rows = [];
        foreach ($grid['rows'] as $e) {
            $d = $e['days'][$from] ?? ['status' => 'unset'];
            // the ERP calls today without a punch "upcoming" here and "absent" elsewhere
            $state = $from === $today && in_array($d['status'], ['absent', 'upcoming'], true) ? 'waiting' : $d['status'];
            $rows[] = ['employee' => $e['name'], 'code' => $e['employee_code'], 'department' => $e['department_name'], 'state' => $state, 'in' => $d['in'] ?? '', 'out' => $d['out'] ?? '', 'late' => ! empty($d['is_late']), 'minutes' => (int) ($d['late_minutes'] ?? 0),
                'shown' => $state === 'waiting' ? 'Not punched in yet' : (! empty($d['is_late']) ? 'Late'.($state === 'incomplete' ? ', not out yet' : '') : ($state === 'incomplete' && $from < $today ? 'Punch-out missing' : self::SHOWN[$state] ?? $state))];
        }
        if (isset($args['edge'])) {
            return $this->firstOrLast((string) $args['edge'], $rows, [$args['department'] ?? '', self::day($from).', '.date('l', (int) strtotime($from))], $from === $today);
        }
        $is = fn (array $r, string $what) => match ($what) {
            'present' => in_array($r['state'], ['present', 'incomplete'], true), 'absent' => in_array($r['state'], ['absent', 'waiting'], true), 'late' => $r['late'], 'leave' => $r['state'] === 'leave', 'missing_out' => $r['state'] === 'incomplete', default => true,
        };
        $count = fn (string $what) => count(array_filter($rows, fn ($r) => $is($r, $what)));
        $all = count($rows);
        [$present, $late, $leave, $absent] = array_map($count, ['present', 'late', 'leave', 'absent']);
        $none = count(array_filter($rows, fn ($r) => $r['state'] === 'unset'));
        $off = count(array_filter($rows, fn ($r) => in_array($r['state'], ['weekend', 'holiday'], true)));
        $want = $args['status'] ?? '';
        $list = array_values(array_filter($rows, fn ($r) => $want === '' ? ! in_array($r['state'], ['unset', 'weekend', 'holiday'], true) : $is($r, $want)));
        $rank = ['absent' => 0, 'waiting' => 0, 'leave' => 1, 'incomplete' => 2, 'present' => 3];
        usort($list, fn ($a, $b) => ($rank[$a['state']] ?? 4) <=> ($rank[$b['state']] ?? 4) ?: strcmp($a['department'].$a['employee'], $b['department'].$b['employee']));
        $labels = [$args['department'] ?? '', self::day($from).', '.date('l', (int) strtotime($from))];
        $stats = self::stats(['Employees' => $all, 'Present' => $present, 'Late' => $late, 'On leave' => $leave, $from === $today ? 'Not punched in yet' : 'Absent' => $absent] + ($none ? ['No schedule or punch' => $none] : []) + ($off ? ['Holiday or weekly off' => $off] : []));
        $columns = (array_filter(array_column($list, 'code')) ? ['Code' => 'code'] : []) + ['Employee' => 'employee', 'Department' => 'department', 'Status' => 'shown', 'In' => 'in', 'Out' => 'out'] + ($want === 'late' ? ['Late by' => fn ($r) => $r['minutes'].' min'] : []);
        $n = count($list);
        $named = ['present' => ['present', 'હાજર'], 'absent' => [$from === $today ? 'not punched in yet' : 'absent', $from === $today ? 'એ હજી punch-in કર્યું નથી' : 'ગેરહાજર'], 'late' => ['late', 'મોડા'], 'leave' => ['on leave', 'રજા પર'], 'missing_out' => ['without a punch-out', 'નું punch-out બાકી']][$want] ?? null;
        $en = $named ? '**'.self::many($n, 'employee')."** {$named[0]}, out of {$all}." : "**{$present} of {$all}** employees present".($late ? ", {$late} of them late" : '').". On leave: {$leave}. ".($from === $today ? 'Not punched in yet' : 'Absent').": {$absent}.";
        $gu = $named ? "**{$n} કર્મચારી** {$named[1]}, કુલ {$all} માંથી." : "**{$all} માંથી {$present}** કર્મચારી હાજર".($late ? ", તેમાંથી {$late} મોડા" : '').". રજા પર: {$leave}. ".($from === $today ? 'હજી punch-in નથી કર્યું' : 'ગેરહાજર').": {$absent}.";
        $why = $none ? $this->t(" {$none} have neither a work schedule nor a punch, so the ERP cannot say whether they are absent.", " {$none} નો work schedule કે punch નથી, એટલે તે ગેરહાજર છે કે નહીં તે ERP કહી શકતું નથી.") : '';

        return $this->reply($labels, $en.$why.$this->shown($n), $gu.$why.$this->shown($n), [$stats, $list ? self::table($named ? ucfirst($named[0]) : 'Employees', $columns, $list) : null]);
    }

    /** The one who came first or last, or left first or last, by the punches of the day. */
    private function firstOrLast(string $edge, array $rows, array $labels, bool $running): array
    {
        [$end, $side] = explode('_', $edge) + [1 => 'in'];
        $rows = array_values(array_filter($rows, fn ($r) => $r[$side] !== ''));
        if (! $rows) {
            return $side === 'in' ? $this->reply($labels, 'Nobody has a punch-in on this day.', 'આ દિવસે કોઈનું punch-in નથી.') : $this->reply($labels, 'Nobody has a punch-out on this day.', 'આ દિવસે કોઈનું punch-out નથી.');
        }
        usort($rows, fn ($a, $b) => ($end === 'first' ? $a[$side] <=> $b[$side] : $b[$side] <=> $a[$side]) ?: strcmp($a['employee'], $b['employee']));
        $same = array_column(array_filter($rows, fn ($r) => $r[$side] === $rows[0][$side]), 'employee');
        $names = implode(', ', array_slice($same, 0, 3)).(count($same) > 3 ? $this->t(' and '.(count($same) - 3).' more', ' અને બીજા '.(count($same) - 3)) : '');
        $did = ['first_in' => ['came first', 'સૌથી પહેલા આવ્યા'], 'last_in' => ['came last', 'સૌથી છેલ્લે આવ્યા'], 'first_out' => ['left first', 'સૌથી પહેલા ગયા'], 'last_out' => ['left last', 'સૌથી છેલ્લે ગયા']][$end.'_'.$side];

        return $this->reply($labels, "**{$names}** {$did[0]}".($running ? ' so far' : '').", at {$rows[0][$side]}.".$this->shown(count($rows)), "**{$names}** {$rows[0][$side]} વાગ્યે {$did[1]}".($running ? ' (અત્યાર સુધીમાં)' : '').'.'.$this->shown(count($rows)),
            [self::table($side === 'in' ? 'By punch-in' : 'By punch-out', ['Employee' => 'employee', 'Department' => 'department', 'In' => 'in', 'Out' => 'out'], $rows)]);
    }

    protected function attendanceReport(array $args, string $question): array
    {
        $today = self::today();
        [$from, $to, $label] = $this->sofar($args);
        if ($from > $today) {
            return $this->reply([self::day($from)], 'That time has not come yet, so there is no attendance.', 'તે સમય હજી આવ્યો નથી, એટલે હાજરી નથી.');
        }
        $first = date('Y-m-01', strtotime(substr($to, 0, 7).'-01 -11 months'));
        $longer = $from < $first ? $this->t(' A report covers twelve months at most, so it begins here with '.self::day($first).'.', ' Report વધુમાં વધુ 12 મહિનાનો બને છે, એટલે તે '.self::day($first).' થી શરૂ થાય છે.') : '';
        [$from, , $label] = $longer ? $this->sofar(['from_date' => $first, 'to_date' => $to]) : [$from, $to, $label];
        $by = $args['group_by'] ?? 'employee';
        $groups = [];
        $all = ['present' => 0, 'late' => 0, 'leave' => 0, 'absent' => 0, 'open' => 0];
        $people = [];
        for ($month = substr($from, 0, 7); $month <= substr($to, 0, 7); $month = date('Y-m', strtotime($month.'-01 +1 month'))) {
            $grid = $this->grid($month, $args);
            if (! isset($grid['rows'])) {
                return $this->denied($grid);
            }
            foreach ($grid['rows'] as $e) {
                foreach ($e['days'] as $date => $d) {
                    if ($date < $from || $date > $to || ($date === $today && $d['status'] === 'absent')) {
                        continue;
                    }
                    $kind = ['present' => 'present', 'incomplete' => 'present', 'leave' => 'leave', 'absent' => 'absent'][$d['status']] ?? null;
                    if (! $kind) {
                        continue;
                    }
                    $key = ['employee' => $e['user_id'], 'department' => $e['department_name'] ?: 'Not filled', 'day' => $date, 'month' => $month][$by] ?? $e['user_id'];
                    $groups[$key] ??= ['key' => $key, 'name' => ['day' => $date, 'month' => date('M Y', strtotime($month.'-01')), 'department' => $e['department_name'] ?: 'Not filled'][$by] ?? $e['name'], 'code' => $e['employee_code'], 'department' => $e['department_name']] + $all;
                    $groups[$key][$kind]++;
                    $groups[$key]['late'] += ! empty($d['is_late']) ? 1 : 0;
                    $groups[$key]['open'] += $d['status'] === 'incomplete' && $date < $today ? 1 : 0;
                    $people[$e['user_id']] = true;
                }
            }
        }
        $share = fn (array $g) => ($n = $g['present'] + $g['leave'] + $g['absent']) ? $g['present'] / $n * 100 : 0;
        $groups = array_map(fn ($g) => $g + ['share' => $share($g)], $groups);
        $labels = [$args['department'] ?? '', $label];
        if (! $groups) {
            return $this->reply($labels, 'No attendance is recorded in this period.', 'આ સમયમાં કોઈ હાજરી નોંધાયેલી નથી.');
        }
        foreach ($groups as $g) {
            foreach ($all as $k => $v) {
                $all[$k] += $g[$k];
            }
        }
        if ($by === 'employee' && (isset($args['below']) || isset($args['above']))) {
            $groups = array_filter($groups, fn ($g) => (! isset($args['below']) || $g['share'] < (float) $args['below']) && (! isset($args['above']) || $g['share'] > (float) $args['above']));
            $labels[] = isset($args['below']) ? $this->t('below ', '').self::percent((float) $args['below']).$this->t('', ' થી ઓછી') : $this->t('above ', '').self::percent((float) $args['above']).$this->t('', ' થી વધુ');
        }
        $sort = ['absent' => 'absent', 'late' => 'late', 'leave' => 'leave', 'missing_out' => 'open'][$args['status'] ?? ''] ?? null;
        if (in_array($by, ['day', 'month'], true)) {
            uasort($groups, fn ($a, $b) => $a['key'] <=> $b['key']);
        } else {
            uasort($groups, fn ($a, $b) => $sort ? $b[$sort] <=> $a[$sort] : ($a['share'] <=> $b['share'] ?: strcmp($a['name'], $b['name'])));
        }
        if ($sort && ! in_array($by, ['day', 'month'], true)) {
            $groups = array_filter($groups, fn ($g) => $g[$sort] > 0);
        }
        $rows = array_values(isset($args['limit']) ? array_slice($groups, 0, (int) $args['limit']) : $groups);
        $n = count($rows);
        $total = self::percent($share($all));
        $heading = ['employee' => 'Employee', 'department' => 'Department', 'day' => 'Date', 'month' => 'Month'][$by] ?? 'Employee';
        $columns = ($by === 'employee' && array_filter(array_column($rows, 'code')) ? ['Code' => 'code'] : []) + [$heading => 'name'] + ($by === 'employee' ? ['Department' => 'department'] : []) + ['Present' => 'present', 'Late' => 'late', 'On leave' => 'leave', 'Absent' => 'absent', 'No punch-out' => 'open', 'Attendance' => fn ($g) => self::percent($g['share'])];
        $count = count($people);
        // a month without a single punch is a place where attendance is not kept here, rather than everybody staying away
        $unused = ! $all['present'] && $all['absent'] ? [' No punch-in of anybody is recorded in this period, so every working day counts as absent.', ' આ સમયમાં કોઈનું punch-in નોંધાયેલું નથી, એટલે બધા કામના દિવસ ગેરહાજર ગણાય છે.'] : ['', ''];

        return $this->reply($labels,
            "Attendance is **{$total}**: {$all['present']} days present, {$all['leave']} on leave and {$all['absent']} absent, for ".self::many($count, 'employee').'.'.($by === 'employee' && $n < $count ? " {$n} of them match." : '').$unused[0].$longer.$this->shown($n),
            "હાજરી **{$total}** છે: {$count} કર્મચારીના {$all['present']} દિવસ હાજર, {$all['leave']} રજા અને {$all['absent']} ગેરહાજર.".($by === 'employee' && $n < $count ? " તેમાંથી {$n} આ શરતમાં આવે છે." : '').$unused[1].$longer.$this->shown($n), [
                self::stats(['Attendance' => $total, 'Present days' => $all['present'], 'Late' => $all['late'], 'On leave' => $all['leave'], 'Absent' => $all['absent'], 'No punch-out' => $all['open']]),
                in_array($by, ['department', 'month'], true) && $n > 1 ? self::bars('Attendance by '.$by, array_map(fn ($s) => round($s, 1), array_column(array_slice($rows, 0, 12), 'share', 'name')), self::percent(...)) : null,
                $rows ? self::table('Attendance by '.mb_strtolower($heading), $columns, $rows) : null,
            ]);
    }

    protected function correctionList(array $args, string $question): array
    {
        $approver = $this->scope->leave()['approve_leave'];
        $mine = ! $approver || ($args['person'] ?? 0) === $this->scope->user;
        [$status, $body] = $this->scope->get('attendance/regularisations', ['scope' => $mine ? 'mine' : 'team', 'limit' => 200] + (isset($args['status']) ? ['status' => $args['status']] : []));
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = array_values(array_filter($body['data'] ?? [], fn ($r) => (! isset($args['status']) || $r['status'] === $args['status']) && ($mine || ! isset($args['person']) || (int) $r['employee_id'] === (int) $args['person'])));
        $labels = [$mine ? $this->t('Your requests', 'તમારી અરજી') : (isset($args['person']) ? self::whoLine($this->who($args)) : ''), ucfirst($args['status'] ?? '')];
        if (! $rows) {
            return $this->reply($labels, 'There is no attendance correction request'.($mine ? ' of yours' : '').'.', 'હાજરી સુધારવાની કોઈ અરજી નથી.');
        }
        $n = count($rows);
        $waiting = count(array_filter($rows, fn ($r) => $r['status'] === 'pending'));

        return $this->reply($labels, '**'.self::many($n, 'correction request')."**, {$waiting} waiting for approval.".$this->shown($n), "**{$n} અરજી**, તેમાંથી {$waiting} મંજૂરી માટે બાકી.".$this->shown($n), [
            self::table('Correction requests', ($mine ? [] : ['Employee' => 'employee_name', 'Department' => 'department']) + ['Day' => 'day', 'Was' => fn ($r) => (self::clock($r['original_in_time']) ?: '-').' - '.(self::clock($r['original_out_time']) ?: '-'),
                'Asked for' => fn ($r) => (self::clock($r['requested_in_time']) ?: '-').' - '.(self::clock($r['requested_out_time']) ?: '-'), 'Reason' => 'reason', 'Status' => fn ($r) => ucfirst($r['status'])], $rows)]);
    }

    // ---- changes ----------------------------------------------------------------------------------------------------

    protected function punch(array $args, string $question): array
    {
        $today = self::today();
        [$status, $a] = $this->scope->get('attendance/my-attendance', ['from_date' => $today, 'to_date' => $today, 'employee' => $this->scope->user]);
        if ($status !== 200 || empty($a['calendar'])) {
            return $this->denied(['status' => $status === 200 ? 500 : $status, 'says' => $a['message'] ?? '']);
        }
        [$in, $out] = [self::clock($a['calendar'][0]['punchin_time']), self::clock($a['calendar'][0]['punchout_time'])];
        $side = $args['side'] ?? ($in === '' ? 'in' : 'out');
        if (Words::times($question) || array_diff(When::days($question, INF), [$today])) {
            // another time or day than now is a correction, which somebody approves
            return $this->correctAttendance($args + ['side' => $side], $question);
        }
        if ($side === 'in' && $in !== '') {
            return ['text' => $this->t("You have already punched in today, at {$in}. If that is wrong, say \"correct my punch-in to 9:30\".", "તમે આજે {$in} વાગ્યે punch-in કરી દીધું છે. ખોટું હોય તો «mari punch-in 9:30 karo» લખો.")];
        }
        if ($side === 'out' && $out !== '') {
            return ['text' => $this->t("You have already punched out today, at {$out}. If that is wrong, say \"correct my punch-out to 18:30\".", "તમે આજે {$out} વાગ્યે punch-out કરી દીધું છે. ખોટું હોય તો «mari punch-out 18:30 karo» લખો.")];
        }
        if ($side === 'out' && $in === '') {
            return ['text' => $this->t('There is no punch-in for today, so you cannot punch out. Say "correct my attendance, in 9:30 out 18:30" to ask for a correction.', 'આજનું punch-in નથી, એટલે punch-out થઈ શકતું નથી. સુધારવા «mari hajri sudharo, in 9:30 out 18:30» લખો.')];
        }
        $now = now('Asia/Kolkata')->format('H:i');
        $details = [['Employee', $this->scope->userName], ['Date', self::day($today)], ['Time', "When you press Confirm (now {$now})"]];
        $when = $this->t('The time saved is the moment you press Confirm.', 'તમે Confirm દબાવો તે સમય નોંધાશે.');

        // the browser's server puts in the date and time of the moment it is confirmed
        return $side === 'in'
            ? $this->form('punch_in', 'Punch in', 'Punch in', $details, [self::field('work_mode', 'Working from', 'select', Words::has($question, 'home|ghar\w*|wfh|ઘરે') ? 'home' : (Words::has($question, 'field|site|bahar') ? 'field' : 'office'), ['required' => true] + self::options(self::MODES))], ['employee' => $this->scope->user, 'indate' => '@date', 'intime' => '@time'], $when)
            : $this->form('punch_out', 'Punch out', 'Punch out', [...$details, ['Punched in at', $in]], [], ['employee' => $this->scope->user, 'outdate' => '@date', 'outtime' => '@time'], $when);
    }

    protected function correctAttendance(array $args, string $question): array
    {
        $person = $this->who($args);
        $me = $this->isMe($person);
        if (! $me && ! $this->scope->is('admin', 'hr')) {
            return $this->ownOnly();
        }
        $today = self::today();
        $day = current(array_filter(When::days($question, INF), fn ($d) => $d <= $today)) ?: (($from = $this->period($args, '')[0]) && $from <= $today ? $from : '');
        $now = $day ? ($this->scope->get('attendance/my-attendance', ['from_date' => $day, 'to_date' => $day, 'employee' => $person['id']])[1]['calendar'][0] ?? []) : [];
        [$was, $left] = [self::clock($now['punchin_time'] ?? ''), self::clock($now['punchout_time'] ?? '')];
        [$in, $out] = $this->sides(Words::times($question), $question, $args['side'] ?? '', $was, $left);
        $details = [['Employee', $me ? $this->scope->userName : self::whoLine($person)]];
        if ($day) {
            $details[] = ['In the ERP now', $was === '' && $left === '' ? 'No punch' : 'In '.($was ?: '-').', out '.($left ?: '-')];
        }
        $reason = self::wording($question, 'reason|karan|because|as i|kem ?ke|કારણ(?: કે)?') ?: (Words::has($question, 'forgot|forget|bhul\w*|missed|rahi g\w*|ભૂલ\S*|રહી ગ\S*') ? 'Forgot to punch '.($in && ! $out ? 'in' : ($out && ! $in || ($args['side'] ?? '') === 'out' ? 'out' : (($args['side'] ?? '') === 'in' ? 'in' : 'in or out'))) : trim((string) ($args['reason'] ?? '')));
        $names = $me ? ['requested_in_time', 'requested_out_time'] : ['in_time', 'out_time'];
        $fields = [
            self::field('day', 'Day', 'date', $day, ['required' => true]),
            self::field($names[0], 'Correct punch-in (empty: unchanged)', 'time', $in), self::field($names[1], 'Correct punch-out (empty: unchanged)', 'time', $out),
            self::field('reason', 'Reason', 'textarea', self::sentence($reason), ['required' => true, 'max' => 255]),
        ];

        return $me
            ? $this->form('correct_attendance', 'Attendance correction request', 'Send request', $details, $fields, [], $this->t('Check the day and the times, then press Confirm. The attendance changes when your approver accepts it.', 'દિવસ અને સમય જોઈ લો, પછી Confirm દબાવો. Approver મંજૂર કરશે ત્યારે હાજરી બદલાશે.'))
            : $this->form('correct_employee_attendance', 'Correct an employee\'s attendance', 'Save correction', $details, $fields, ['user_id' => $person['id']], $this->t('Check the day and the times, then press Confirm. This changes the attendance at once, and the ERP keeps who changed it and why.', 'દિવસ અને સમય જોઈ લો, પછી Confirm દબાવો. હાજરી તરત બદલાશે, અને કોણે કેમ બદલી તે ERP માં નોંધાશે.'));
    }

    protected function decideCorrection(array $args, string $question): array
    {
        if (! $this->scope->leave()['approve_leave']) {
            return ['text' => $this->t("Your role ({$this->scope->profileName}) may not approve attendance corrections. It is the same right as approving leave, set in Leave Configuration > Roles & Access.", "તમારા role ({$this->scope->profileName}) ને હાજરીનો સુધારો મંજૂર કરવાના rights નથી. તે રજા મંજૂર કરવાનો જ right છે, Leave Configuration > Roles & Access માં નક્કી થાય છે.")];
        }
        [$status, $body] = $this->scope->get('attendance/regularisations', ['scope' => 'team', 'status' => 'pending', 'limit' => 200]);
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = array_values(array_filter($body['data'] ?? [], fn ($r) => $r['status'] === 'pending' && (! isset($args['person']) || (int) $r['employee_id'] === (int) $args['person']) && (! isset($args['id']) || (int) $r['id'] === (int) $args['id'])));
        if (! $rows) {
            return ['text' => $this->t('No attendance correction is waiting for your approval'.(isset($args['person']) ? ' from this employee' : '').'.', 'હાજરી સુધારવાની કોઈ અરજી તમારી મંજૂરી માટે બાકી નથી.')];
        }
        $asked = fn ($r) => (self::clock($r['requested_in_time']) ?: '-').' - '.(self::clock($r['requested_out_time']) ?: '-');
        if (count($rows) > 1) {
            $n = count($rows);

            return $this->pick("{$n} corrections are waiting. Which one?", "{$n} સુધારા મંજૂરી માટે બાકી છે. કયો?", 'Waiting for you', ['Employee' => 'employee_name', 'Day' => 'day', 'Asked for' => $asked, 'Reason' => 'reason'], $rows);
        }
        $r = $rows[0];

        return $this->form('decide_correction', 'Decide an attendance correction', 'Save decision', [['Employee', $r['employee_name'].($r['department'] ? ', '.$r['department'] : '')], ['Day', self::day($r['day'])], ['In the ERP now', (self::clock($r['original_in_time']) ?: '-').' - '.(self::clock($r['original_out_time']) ?: '-')], ['Asked for', $asked($r)], ['Reason', (string) $r['reason'] ?: '-']], [
            self::field('status', 'Decision', 'select', Words::has($question, 'reject|namanjur|na ?pad\w*|નામંજૂર|નામંજુર') ? 'rejected' : 'approved', ['required' => true] + self::options(['approved' => 'Approve', 'rejected' => 'Reject'])),
            self::field('reviewer_comment', 'Comment', 'text', '', ['max' => 255]),
        ], [], $this->t('Approving changes the attendance of that day.', 'મંજૂર કરવાથી તે દિવસની હાજરી બદલાશે.'), ['id' => (int) $r['id']]);
    }

    // ---- reading ----------------------------------------------------------------------------------------------------

    /** Every employee's days of a month, as HR's own attendance grid shows them. */
    private function grid(string $month, array $args): array
    {
        $found = $this->pages('attendance/admin/grid', ['month' => $month], 'data.employees', 'data.meta.total_pages');
        if (isset($found['rows'], $args['department'])) {
            $in = array_flip($this->departmentIds($args['department']));
            $found['rows'] = array_values(array_filter($found['rows'], fn ($e) => isset($in[(int) $e['department_id']])));
        }

        return isset($found['rows']) ? ['rows' => $this->settled($found['rows'], $month)] + $found : $found;
    }

    /**
     * A row without any punch is only "recorded" in the grid, though it may be an absence or a weekly off. The ERP's own rule for
     * a day says which, so that a report and the employee's own page agree.
     */
    private function settled(array $rows, string $month): array
    {
        $blank = array_filter($rows, fn ($e) => in_array('recorded', array_column($e['days'], 'status'), true));
        if (! $blank) {
            return $rows;
        }
        $ids = array_column($blank, 'user_id');
        [$from, $to] = [$month.'-01', date('Y-m-t', (int) strtotime($month.'-01'))];
        $line = RosterTimeline::load($this->scope->org, $ids, $from, $to);
        $during = fn (string $table) => DB::table($table)->where('sub_institute_id', $this->scope->org)->whereNull('deleted_at')->where('from_date', '<=', $to)->whereRaw('COALESCE(to_date, from_date) >= ?', [$from]);
        $holidays = $during('hrms_holidays')->get(['from_date', 'to_date', 'department']);
        $leaves = $during('hrms_emp_leaves')->whereIn('user_id', $ids)->whereIn('status', ['approved', 'approved_lwp'])->get(['user_id', 'from_date', 'to_date']);
        $holds = fn (object $r, string $date) => substr((string) $r->from_date, 0, 10) <= $date && substr((string) ($r->to_date ?: $r->from_date), 0, 10) >= $date;
        foreach ($blank as $i => $e) {
            foreach ($e['days'] as $date => $d) {
                if ($d['status'] === 'recorded') {
                    $rows[$i]['days'][$date]['status'] = $line->evaluate($e['user_id'], $date, null, null, [
                        'is_holiday' => $holidays->contains(fn ($h) => $holds($h, $date) && (in_array(trim((string) $h->department), ['', '0'], true) || in_array((string) $e['department_id'], array_map(trim(...), explode(',', $h->department)), true))),
                        'leave' => $leaves->contains(fn ($l) => (int) $l->user_id === $e['user_id'] && $holds($l, $date)) ? 'leave' : null,
                    ])['status'];
                }
            }
        }

        return $rows;
    }

    /** The year attendance is counted in is the leave year. @return array{0:string,1:string} */
    private function year(): array
    {
        $year = $this->scope->leaveYear(self::today());

        return [$year['start'], $year['end']];
    }

    /**
     * The days asked about, up to today, and what they are called. "Until August" begins with the year that August is in.
     *
     * @return array{0:string, 1:string, 2:string}
     */
    private function sofar(array $args): array
    {
        [$from, $to] = $this->period($args, 'this_month', $this->year());
        $start = $this->year()[0];
        while (! $from && $to && $to < $start) {
            $start = date('Y-m-d', strtotime($start.' -1 year'));
        }
        [$from, $to] = [$from ?? $start, min($to ?? self::today(), self::today())];

        return [$from, $to, $this->period(['from_date' => $from, 'to_date' => $to], 'custom')[2]];
    }

    /**
     * Which of the times is the punch-in and which the punch-out. "Out 6:30" after a punch-in at 9:30 is 18:30.
     *
     * @return array{0:string,1:string}
     */
    private function sides(array $times, string $question, string $side, string $was, string $left): array
    {
        $later = fn (string $out, string $in) => $out !== '' && $in !== '' && $out <= $in && $out < '12:00' ? sprintf('%02d%s', (int) substr($out, 0, 2) + 12, substr($out, 2)) : $out;
        if (count($times) >= 2) {
            [$in, $out] = preg_match('/\bout\b.*\bin\b/i', $question) && ! preg_match('/\bin\b.*\bout\b/i', $question) ? [$times[1], $times[0]] : [$times[0], $times[1]];

            return [$in, $later($out, $in)];
        }
        if (! $times) {
            return ['', ''];
        }
        $side = $side ?: (Words::has($question, 'out|left|gay[ao]|nikl\w*|sanj\w*|evening|સાંજ\S*|ગય\S*') ? 'out' : (Words::has($question, 'in|came|avy[ao]|aavy[ao]|savar\w*|morning|સવાર\S*|આવ્ય\S*') ? 'in' : ($was !== '' && $left === '' ? 'out' : 'in')));

        return $side === 'out' ? ['', $later($times[0], $was ?: '09:00')] : [$times[0], ''];
    }
}
