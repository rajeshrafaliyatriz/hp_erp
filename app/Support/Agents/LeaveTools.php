<?php

namespace App\Support\Agents;

use App\Services\Leave\LeaveAnalyticsService;
use App\Services\Leave\LeaveApprovalWorkflow;
use App\Services\Leave\LeaveDayCounter;
use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;

/** Leave: balance, requests, who is away, reports, holidays; applying, deciding and cancelling. */
final class LeaveTools extends Module
{
    public const KEY = 'leave';

    public const TITLE = 'Leave';

    public const ABOUT = 'Leave balance, leave requests, who is on leave, leave reports and holidays; applying for leave, approving and cancelling it.';

    public const LIKE = 'I will not come next Thursday, my son is ill';

    public const RECORDS = 'leave, leave balance or holidays';

    public const GLOSSARY = ', raja = leave, jaher raja = public holiday, mandagi = sickness, manjur = approved, joiye = want';

    public const WORDS = '(?<!first to )(?<!last to )leaves?(?! (?:it|early|home|for home|the (?:office|building|company|organi[sz]ation|job))\b)(?![a-z])|holidays?|raja(?:o|ni|na|nu|no|ne|on[iau])?(?![a-z])|chh?utt?i|vacation|રજા|છુટ્ટી|તહેવાર';

    /** "I will not come tomorrow", "hu kale nahi aavu": wants leave without saying so. */
    /** "Who is not on leave today", "kon raja par nathi". */
    private const PRESENT = '(?:not|isn.?t|aren.?t) on (?:any )?leave|raja (?:par|upar|per) (?:nahi|nathi)|(?:nathi|nahi) raja (?:par|upar)|રજા (?:પર|ઉપર) નથી';

    private const STAYING = '(?:will not|won.?t|cannot|can ?not|can.?t|not (?:be )?able to|unable to)(?: be able to)? (?:come|attend|make it|be in|be there)(?! on time| early)(?![a-z])'
        .'|(?:nahi|nai|nathi|na) (?:aa?vu|aa?vish|aa?vi sh?ak\w*|aa?vva?n[oiu]|aa?van[oi])(?![a-z])|(?:aa?vi sh?ak\w*|aa?vish|aa?vva?n[oi]|aa?van[oi]) (?:nahi|nai|nathi)(?![a-z])|(?:નહીં|નહિ|નથી) (?:આવું|આવી શક\S*|આવવાન[ોીા])|(?:આવી શક\S*|આવીશ|આવવાન[ોીા]) (?:નહીં|નહિ|નથી)';

    /**
     * Holidays by name, however they are spelled, one group for each: the number of the group tells that "Deepavali" in a
     * question and "Diwali Vacation" in the ERP are the same.
     */
    private const FESTIVALS = '(?:(republic day|prajasattak\w*(?: din| divas)?|પ્રજાસત્તાક(?: દિ(?:ન|વસ))?)|(independence day|swatantrata\w*(?: din| divas)?|સ્વતંત્રતા(?: દિ(?:ન|વસ))?)|(gandhi ?jaya?nti|ગાંધી ?જયંત[િી])|((?:makar )?sankra?nti?|uttrayan|uttarayan|(?:મકર )?સંક્રાંત[િી]|ઉત્તરાયણ)'
        .'|((?:ma?ha ?)?shiv ?a?ratri|(?:મહા ?)?શિવરાત્ર[િી])|(holi|dhuleti|dhulandi|હોળી|ધુળેટી)|(ram ?navami|રામ ?નવમી)|(mahavir ?jaya?nti|મહાવીર ?જયંત[િી])|(good friday|ગુડ ફ્રાઇડે)|(ambedkar ?jaya?nti|આંબેડકર ?જયંત[િી])|(maharashtra day|labou?r day)|(gujarat (?:day|sthapana)\w*)'
        .'|((?:bakri ?|ramzan ?|ramadan ?)?eid(?:[ -](?:ul|al|e)[ -]\w+)?|bakrid|ઈદ|ઇદ)|(muharram|moharram|મોહરમ)|(ra(?:th|tha) ?yatra|રથ ?યાત્રા)|(raksha ?bandhan|rakhi|રક્ષા ?બંધન|રાખડી)|(janm ?ash?tami|જન્માષ્ટમી)|(ganesh ?(?:chaturthi|chauth|utsav)|ગણેશ ?(?:ચતુર્થી|ચોથ))|(nava?ratri|નવરાત્ર[િી])'
        .'|(duss?h?era|dash?era|dasara|vijaya? ?dash?ami|દશેરા)|(dhan ?teras|ધનતેરસ)|(diwali|divali|dee?pa[vw]ali|દિવાળી)|(gudi ?pad[wv]a|ગુડી ?પડવો)|(new year.?s?(?: day)?|nutan varsh\w*|be(?:sa)?stu varas|besatu varas|નૂતન વર્ષ|બેસતુ[ંં]? વર્ષ)|(bhai ?(?:bij|beej|dooj|duj)|ભાઈ ?બીજ|ભાઇ ?બીજ)|(guru ?nanak(?: ?jaya?nti)?|ગુરુ ?નાનક(?: ?જયંત[િી])?)|(christmas|x-?mas|nata?l|નાતાલ|ક્રિસમસ)'
        .'|(labh ?pan?ch\w*|લાભ ?પાંચમ)|(vasant ?panch\w*|વસંત ?પંચમી)|(kali ?chau?das\w*|કાળી ?ચૌદશ)|(buddha? ?(?:purnima|jaya?nti)|બુદ્ધ ?(?:પૂર્ણિમા|જયંત[િી]))|(parsi new year|pateti|પતેતી)|(samvatsari|સંવત્સરી)|(easter)|(onam)|(pongal))(?![\p{L}\p{M}])';

    /** "I have to go home for two days", "mare hospital javanu che" */
    private const GOING = '(?:have|has|need|want|got) to (?:go|leave|travel|be|stay)(?: \w+){0,2} (?:home|away|abroad|hospital|village|native|out of (?:town|station))(?![a-z])|mare(?: \w+){0,4} (?:hospital|gaam|gam|bahargam|bahar gam|lagna?|marriage|funeral)(?: \w+){0,2} (?:java\w*|jav[iu]\w*)';

    /** "Did the boss say yes to my Goa trip", whatever the trip is called */
    private const AGREED = '(?:(?:say|says|said) (?:yes|ok|okay|no)|agree|agrees|agreed) to (?:my|his|her|their|our)(?: \w+){0,3} (?:trip|tour|days?|break|absence|wedding|function|holiday|vacation)(?![a-z])';

    public const WEAK = self::STAYING.'|'.self::GOING.'|'.self::FESTIVALS.'|(?:cl|sl|el|pl|lwp)(?![a-z])|festival|tahevar|(?<!right )(?<!straight )away(?![a-z])|(?:tak(?:e|es|en|ing)|took|get|need|want)(?: \w+){0,3} off(?![a-z])|(?:days?|time) off(?![a-z])|(?:is|are|am|was|were|be|been) off(?![a-z])|(?:who|whos|anybody|anyone|somebody|someone|everybody|everyone|nobody)(?: \w+){0,3} off(?![a-z])|'.self::AGREED.'|(?:say|says|said) (?:yes|ok|okay|no) to (?:my|his|her|their|our)(?![a-z])|h?[an]a? padi(?![a-z])|હા પાડી|ના પાડી';

    protected const ASIDE = 'away|off|half|full|application|arji|jaher|public|જાહેર';

    public const LABELS = [
        'leave_balance' => 'Leave balance', 'leave_list' => 'Leave requests', 'on_leave' => 'Who is on leave', 'leave_report' => 'Leave reports', 'holidays' => 'Holidays',
        'apply_leave' => 'Apply for leave', 'decide_leave' => 'Approve or reject a leave', 'cancel_leave' => 'Cancel or withdraw a leave',
    ];

    public const ACTIONS = ['apply_leave', 'decide_leave', 'cancel_leave'];

    protected const ABOUT_OTHERS = ['decide_leave', 'cancel_leave'];

    public const WRITES = [
        'apply_leave' => ['POST', 'leave/requests'], 'decide_leave' => ['POST', 'leave/requests/{id}/decision'],
        'cancel_leave' => ['POST', 'leave/requests/{id}/cancel'], 'withdraw_leave' => ['DELETE', 'leave/requests/{id}'],
    ];

    public const PAGES = [
        '/module/hrit-solutions/leave-management/leave-requests' => 'Leave Requests', '/module/hrit-solutions/leave-management/leave-dashboard' => 'Leave Dashboard',
        '/module/hrit-solutions/leave-management/leave-reports' => 'Leave Reports', '/module/reports/hrms-reports/leave-report' => 'Leave Report', '/module/reports/hrms-reports/leave-summery-report' => 'Leave Summary Report',
    ];

    public const PERSON = 'leave_balance';

    protected const ASKS = [
        'decide_leave' => 'approve(?!d| by)|reject(?!ed)|sanction(?!ed)|send back|namanjur (?:kar(?!el)|api|aap(?!el))|manjur (?:kar(?!el)|api|aap(?!el))|મંજૂર કર(?!ેલ)|મંજુર કર(?!ેલ)|નામંજૂર કર(?!ેલ)',
        'cancel_leave' => 'cancel(?!l?ed|lation| thay| karel)|withdraw(?!n)|radd?(?! thay| karel)(?: kar\w*)?(?![a-z])|kadhi nakh|pachh?i khench|રદ(?! થયેલ| કરેલ)',
        'apply_leave' => self::STAYING.'|'.self::GOING.'|apply|(?:need|want|take|request(?: for)?|book) (?:an? |some |one |\d+ (?:day|days) )?(?:\w+ )?(?:leave|day off|half day)|(?:raja|chh?utt?i|leave)(?:(?! (?:jov[aiu]|janv[au])(?![a-z])) \w+){0,3} (?:joi[ye]\w*|joye\w*|levi|levu|levani|levano|muk\w*|mangu|apjo)|(?:joi[ye]\w*|levi|muk\w*)(?: \w+){0,3} raja|(?:can|could|may|want to|need to|like to|have to|going to|will|must)(?: \w+){0,2} (?:take|get|have|be)(?: \w+){0,3} off(?![a-z])|(?:take|taking|need|want|get)(?: \w+){0,3} (?:days?|time) off(?![a-z])|રજા(?: \S+){0,3} (?:જોઈ|જોઇ|લેવી|મૂક|મુક)|રજા માટે અરજી|half ?-?day(?: leave| raja)?(?! leaves| rajao)|(?:leave|raja) (?:application|arji) (?:for|mate|make|banav\w*|kar(?!el)\w*|muk\w*)',
        'holidays' => 'holidays?|jaher raja\w*|public holiday|festival|tahevar|rajao|છુટ્ટી|તહેવાર|જાહેર રજા|રજાઓ',
        'leave_balance' => 'balance|remaining|left|baki|bachi|bachel\w*|entitle\w*|quota|(?:ketl[iao]|how many) (?:raja|leaves?) (?:chhe|che|do i have|have i|mali?|male|malshe)|બાકી|બેલેન્સ|બચી',
        'leave_report' => '(?:taken|took|has|have|had|lidh\w*|on)(?: \w+){0,2} (?:most|highest|maximum)|(?:most(?! recent| of| likely)|highest|maximum)(?![a-z])|sauthi|સૌથી|(?:department|employee|type|month|status|dept|staff|person)[\s-]*(?:wise|vise)|(?:by|per|each|every) (?:department|employee|type|month|status)|report|summary|analysis|રિપોર્ટ|(?:વિભાગ|મહિના|પ્રકાર) (?:પ્રમાણે|મુજબ)',
        'on_leave' => self::STAYING.'|(?:anybody|anyone|somebody|someone|everybody|everyone|nobody)(?: \w+){0,3} (?:away|off)(?![a-z])|(?:is|are|was|were|be) (?:away|off)(?![a-z])|who(?:\'s| is| are| will be| was| were| all)?(?: \w+){0,2} (?:on leave|away|off)|on leave|on holiday|kon(?: \w+){0,3} (?:raja|leave|chh?utt?i)|(?:raja|leave|chh?utt?i) (?:par|upar|per|pr) |કોણ(?: \S+){0,3} રજા|રજા (?:પર|ઉપર)',
        'leave_list' => '(?:say|says|said) (?:yes|ok|okay|no) to|(?:agree|agrees|agreed) to|(?:ha|na) padi|(?:હા|ના) પાડી|(?:tak(?:e|es|en|ing)|took)(?: \w+){0,3} off(?![a-z])|(?:days?|time) off(?![a-z])|request|application|arji|history|list|status|record|detail|taken|lidh\w*|my leaves?|mar[iu] raja\w*|pending|approved|rejected|cancelled|sent back|અરજી|લીધ|યાદી|મારી રજા|leaves?|raja|chh?utt?i|રજા',
    ];

    protected const STATES = [
        'pending' => 'pending|awaiting|waiting|not approved|unapproved|to approve|for approval|manjur(?:i)? (?:nathi|baki|thavani)|baki manjuri|પેન્ડિંગ|મંજૂર નથી|મંજૂરી બાકી',
        'sent_back' => 'sent back|returned', 'rejected' => 'rejected|refused|declined|namanjur(?: \w+)?|નામંજૂર|નામંજુર', 'cancelled' => 'cancell?ed|(?:radd?|cancel) (?:thay|kar)el\w*|રદ થયેલ\p{L}*\p{M}*',
        'approved_lwp' => 'lwp|without pay|unpaid', 'approved' => 'approved|sanctioned|manjur(?: (?:thayel\w*|thai|thaya|thayeli))?|મંજૂર|મંજુર',
    ];

    private const SHOWN = ['pending' => 'Pending', 'approved' => 'Approved', 'approved_lwp' => 'Approved without pay', 'rejected' => 'Rejected', 'sent_back' => 'Sent back', 'cancelled' => 'Cancelled', '' => 'Not set'];

    /** @var array<int,array{label:string, code:string}>|null */
    private ?array $types = null;

    public static function definitions(): array
    {
        $type = ['leave_type' => ['type' => 'string', 'description' => 'leave type (sick, casual ...), only if named']];
        $status = ['status' => ['type' => 'string', 'enum' => ['pending', 'approved', 'rejected', 'sent_back', 'cancelled', 'approved_lwp']]];
        $one = ['which' => ['type' => 'string', 'enum' => ['next', 'last'], 'description' => 'only the next or the last one']];

        return [
            self::tool('leave_balance', 'Leave days an employee has left, by leave type; or of all employees or a department.', self::searchField() + $type + self::departmentField() + ['all' => ['type' => 'boolean', 'description' => 'of all employees']] + self::periodFields()),
            self::tool('leave_list', 'Leave requests of one employee or of everybody: dates, type, days, status.', self::searchField() + $status + $type + self::departmentField() + ['team' => ['type' => 'boolean']] + $one + self::periodFields()),
            self::tool('on_leave', 'Who is on leave on a day or in a period.', self::departmentField() + self::periodFields()),
            self::tool('leave_report', 'Number of leave requests and days, grouped.', ['group_by' => ['type' => 'string', 'enum' => ['department', 'employee', 'type', 'month', 'status']]] + $status + $type + self::departmentField() + self::periodFields()),
            self::tool('holidays', 'Holidays of the organisation.', ['name' => ['type' => 'string', 'description' => 'one holiday (Diwali, Republic Day ...), only if named']] + $one + self::periodFields()),
            self::tool('apply_leave', 'Prepare a leave application. Use when the user wants leave.', ['reason' => ['type' => 'string', 'description' => 'why, in the user\'s own words']] + $type + self::searchField() + self::periodFields()),
            self::tool('decide_leave', 'Prepare the approval or rejection of an employee\'s leave request.', self::searchField() + $type + self::periodFields()),
            self::tool('cancel_leave', 'Prepare cancelling or withdrawing a leave.', self::searchField() + $type + self::periodFields()),
        ];
    }

    public static function guidance(): array
    {
        return ['"ketli raja baki" / "leaves left" is leave_balance. "raja joiye", "I need leave", "apply for leave" is apply_leave. "Approve leave of ..." is decide_leave.'];
    }

    public static function agents(Scope $scope): array
    {
        return self::wide($scope)
            ? [['name' => 'Leave Desk', 'role' => 'Leave and holidays', 'blurb' => 'Tells who is on leave and what is pending, and prepares applications and approvals for you to confirm.',
                'can' => ['Leave balance and history', 'Who is on leave today or next week', 'Pending requests and approvals', 'Department and type reports'],
                'prompts' => ['Who is on leave today?', 'Show pending leave requests', 'Mari ketli raja baki chhe?']]]
            : [['name' => 'Leave Desk', 'role' => 'Your leave', 'blurb' => 'Tells your leave balance and requests, and prepares an application for you to confirm.',
                'can' => ['Your leave balance', 'Your requests and their status', 'A new leave application', 'Holidays'],
                'prompts' => ['Mari ketli raja baki chhe?', 'Show my leave requests', 'Show the upcoming holidays']]];
    }

    public static function chips(Scope $scope): array
    {
        return array_values(array_filter([['label' => 'My leave balance', 'text' => 'What is my leave balance?'], self::wide($scope) ? ['label' => 'On leave today', 'text' => 'Who is on leave today?'] : null,
            ['label' => 'Apply for leave', 'text' => 'Mare kale raja joiye chhe'], ['label' => 'Holidays', 'text' => 'Show the upcoming holidays']]));
    }

    /** The page may be there while the leave settings keep the role to its own leave: then that is the reason. */
    protected function ownOnly(): array
    {
        return self::others($this->scope) && ! self::wide($this->scope)
            ? ['text' => $this->t("The leave settings let your role ({$this->scope->profileName}) see only its own leave. An administrator can change that in Leave Configuration > Roles & Access.", "Leave ના settings પ્રમાણે તમારો role ({$this->scope->profileName}) ફક્ત પોતાની રજા જોઈ શકે છે. Administrator તે Leave Configuration > Roles & Access માં બદલી શકે.")]
            : parent::ownOnly();
    }

    /** Sees other people's leave as well: both the page and the leave settings of the role say so. */
    private static function wide(Scope $scope): bool
    {
        return self::others($scope) && $scope->leave()['scope'] !== 'Self';
    }

    protected function knows(string &$rest): array
    {
        $also = ['sick' => 'sick|mandagi|bimari|માંદગી|બીમારી', 'casual' => 'casual|કેઝ્યુઅલ', 'earned' => 'earned|privilege', 'paid' => 'paid', 'maternity' => 'maternity|prasuti|પ્રસૂતિ', 'paternity' => 'paternity', 'medical' => 'medical'];
        $said = [];
        // cut here as one phrase: "not" by itself changes a question ("who is not on leave")
        self::cut($rest, self::STAYING);
        // "next leave", "mari chhelli raja", "when did I last take leave"; "next week" is a time
        $kind = '(?=(?: (?:public|approved|jaher|sick|casual|my|જાહેર))? (?:leaves?|holidays?|raja|chh?utt?i|vacation|festival|tahevar|રજા|તહેવાર)(?![\p{L}\p{M}]))';
        if (self::cut($rest, '(?:next|upcoming|coming|aavt[aiou]|aa?vnar[iao]|(?:have |aana )?pachh?i n[iao]|(?:હવે |આના )?પછીની|આવતી|આગામી)'.$kind)) {
            $said['which'] = 'next';
        } elseif (self::cut($rest, '(?:last|latest|(?:most )?recent|previous|chh?ell[aio]|છેલ્લ[ીાો]|ગઈ)'.$kind.'|last(?= (?:take|took|taken|have|had|apply|applied|go|went)(?![a-z]))')) {
            $said['which'] = 'last';
        }
        if (preg_match('/(?<![\p{L}\p{M}])'.self::FESTIVALS.'/iu', $rest, $m) && ! $this->mentioned($m[0])) {
            $rest = str_replace($m[0], ' ', $rest);
            $said['name'] = self::sentence($m[0]);
        }
        foreach ($this->types() as $type) {
            $bare = self::spaced((string) preg_replace('/\([^)]*\)|\bleaves?\b/i', ' ', $type['label']));
            $words = array_filter([preg_quote(mb_strtolower($bare), '/'), $also[mb_strtolower(explode(' ', $bare)[0])] ?? '', mb_strlen($type['code']) >= 2 ? preg_quote(mb_strtolower($type['code']), '/') : '']);
            if (self::cut($rest, '(?:'.implode('|', $words).')(?=(?:\s+leaves?)?(?:\s+(?:raja|type|na|ni|nu)|\b))')) {
                return ['leave_type' => $type['label']] + $said;
            }
        }

        return $said;
    }

    /** "Sick leave tomorrow" is an application; "who has taken the most leave" counts by employee. */
    public function plainly(string $message): ?array
    {
        $call = parent::plainly($message);
        [$said] = $this->understood($message);
        if ($call && $call[0] === 'leave_report' && ! isset($call[1]['group_by']) && Words::has($message, 'who|which employee|kon\w*|most|highest|maximum|sauthi|કોણ|કોની|સૌથી')) {
            // "taken" is leave that was approved, not every request
            return ['leave_report', ['group_by' => 'employee'] + $call[1] + (Words::has($message, 'taken|took|had|lidh\w*|લીધ\S*') ? ['status' => 'approved'] : []), true];
        }
        if ($call && $call[0] === 'leave_list' && Words::has($message, self::AGREED)) {
            return [$call[0], $call[1], true];
        }
        if ($call && $call[0] === 'on_leave' && ! array_intersect_key($said, ['person' => 1, 'people' => 1]) && Words::has($message, self::PRESENT)) {
            return [$call[0], $call[1], true];
        }
        if ($call && $call[0] === 'on_leave' && (isset($said['person']) || isset($said['people']))) {
            $has = array_intersect_key($said, array_flip(['person', 'people', 'period', 'from_date', 'to_date', 'status', 'leave_type']));

            return ['leave_list', $has + (isset($has['period']) || isset($has['from_date']) ? [] : ['period' => 'today']), $this->nothingElse($message, static::ASKS['on_leave'])];
        }
        $people = array_intersect_key($said, ['person' => 1, 'people' => 1, 'department' => 1, 'team' => 1, 'all' => 1, 'status' => 1, 'leave_type' => 1]);
        // "Republic day kyare che", "Diwali ni raja", "next raja kyare che": a holiday, when nobody's leave is spoken of
        if (! $people && (isset($said['name']) || isset($said['which'])) && (! $call || in_array($call[0], ['holidays', 'leave_list', 'leave_balance'], true)) && ! Words::has($message, 'my|leaves?')) {
            return ['holidays', array_intersect_key($said, ['name' => 1, 'which' => 1, 'period' => 1, 'from_date' => 1, 'to_date' => 1]), $this->nothingElse($message, 'celebrat')];
        }
        // "Rahul ni rajao" are Rahul's, not the holidays
        if ($call && $call[0] === 'holidays' && (isset($said['person']) || isset($said['people'])) && ! Words::has($message, 'holidays?|jaher.*|public|festivals?|tahevar\w*|તહેવાર\S*|જાહેર.*')) {
            return ['leave_list', array_intersect_key($said, array_flip(['person', 'people', 'period', 'from_date', 'to_date', 'status', 'leave_type', 'which'])), true];
        }
        $own = ! array_intersect_key($said, ['person' => 1, 'people' => 1, 'department' => 1, 'team' => 1, 'all' => 1, 'status' => 1, 'group_by' => 1]) || ($said['person'] ?? 0) === $this->scope->user;
        if ($call && $call[0] === 'leave_list' && $own && isset($said['period']) && ! Words::question($message) && ! Words::has($message, 'leaves|requests?|applications?|status|history|details?|rajao|arji|upcoming|aavnar\w*|taken|lidh\w*|leel\w*|રજાઓ|અરજી\S*|લીધ\S*')) {
            [$from] = $this->period($said, 'custom');
            if ($from && $from >= self::today()) {
                return ['apply_leave', $said, false];
            }
        }

        return $call;
    }

    // ---- lookups ----------------------------------------------------------------------------------------------------

    protected function leaveBalance(array $args, string $question): array
    {
        if (! isset($args['person']) && (isset($args['all']) || isset($args['department']))) {
            return $this->balances($args);
        }
        $person = $this->who($args);
        $me = $this->isMe($person);
        if (! $me && ! ($this->scope->in(SubjectAuthority::RECORD_OWNERS) && self::others($this->scope))) {
            return $this->ownOnly();
        }
        [$from] = $this->period($args, 'today', $this->thisYear());
        $year = $this->scope->leaveYear($from ?? self::today());
        [$status, $body] = $this->scope->get('leave/balances', ['employee_id' => $person['id'], 'syear' => $year['syear']]);
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = array_values(array_filter($body['data']['leave_types'] ?? [], fn ($t) => $t['total'] > 0 || $t['used'] > 0));
        $all = $body['data']['overall'] ?? ['total' => 0, 'used' => 0, 'remaining' => 0];
        $label = [$me ? $this->t('You', 'તમે') : self::whoLine($person), $this->yearLabel($year)];
        [$total, $used, $left] = array_map(self::number(...), [$all['total'], $all['used'], $all['remaining']]);
        $columns = ['Leave type' => 'leave_type', 'For the year' => fn ($t) => self::number($t['total']), 'Used' => fn ($t) => self::number($t['used']), 'Left' => fn ($t) => $t['total'] > 0 ? self::number($t['remaining']) : 'No quota'];
        $kind = $this->types()[$this->typeCalled((string) ($args['leave_type'] ?? '')) ?? 0]['label'] ?? '';
        $of = current(array_filter($rows, fn ($t) => $kind !== '' && strcasecmp(trim($t['leave_type']), trim($kind)) === 0));
        if ($of && $of['total'] > 0) {
            [$total, $used, $left] = array_map(self::number(...), [$of['total'], $of['used'], $of['remaining']]);

            return $this->reply([$label[0], $kind, $label[1]],
                ($me ? 'You have' : $person['name'].' has')." **{$left} days** of {$kind} left, out of {$total} for the year. {$used} days are approved or waiting for approval.",
                ($me ? 'તમારી' : $person['name'].' ની')." {$kind}: **{$left} દિવસ** બાકી છે, વર્ષની {$total} માંથી. {$used} દિવસ મંજૂર થયેલી કે મંજૂરી બાકી છે.",
                [self::stats(['Left' => $left, 'Used' => $used, 'For the year' => $total]), count($rows) > 1 ? self::table('All leave types', $columns, $rows) : null]);
        }
        if ((float) $all['total'] <= 0 && ($entered = $this->entered($year['syear'], $person['id']))) {
            return $this->reply($label,
                'A yearly quota is entered for '.($me ? 'you' : $person['name']).': **'.self::number(array_sum($entered))." days**. But the ERP's own leave balance does not count a quota entered employee by employee for these leave types, so its screens show 0. Leave approved or asked for so far: {$used} days.",
                ($me ? 'તમારો' : $person['name'].' નો').' વર્ષનો ક્વોટા નાખેલો છે: **'.self::number(array_sum($entered))." દિવસ**. પણ આ leave type માટે કર્મચારી પ્રમાણે નાખેલો ક્વોટા ERP ના balance માં ગણાતો નથી, એટલે તેની screen પર 0 દેખાય છે. અત્યાર સુધી મંજૂર કે માંગેલી રજા: {$used} દિવસ.",
                [self::table('Quota entered', ['Leave type' => 'type', 'For the year' => 'days', 'Used' => 'used'], array_map(fn ($type, $days) => ['type' => $type, 'days' => self::number($days), 'used' => self::number(array_column($rows, 'used', 'leave_type')[$type] ?? 0)], array_keys($entered), $entered))]);
        }
        if ((float) $all['total'] <= 0) {
            return $this->reply($label,
                'No yearly leave entitlement is entered in the ERP '.($me ? 'for you' : 'for this employee')." for this leave year, so there is no balance to give. Leave approved or asked for so far: {$used} days.",
                'આ leave year માટે ERP માં '.($me ? 'તમારી' : 'આ કર્મચારીની')." વાર્ષિક રજાનો ક્વોટા નાખેલો નથી, એટલે balance આપી શકાતું નથી. અત્યાર સુધી મંજૂર કે માંગેલી રજા: {$used} દિવસ.",
                $rows ? [self::table('Leave used', ['Leave type' => 'leave_type', 'Days used' => fn ($t) => self::number($t['used'])], $rows)] : []);
        }

        $none = $kind === '' ? ['', ''] : ["No quota of {$kind} is entered for ".($me ? 'you' : $person['name']).' this year. ', "આ વર્ષે ".($me ? 'તમારો' : $person['name'].' નો')." {$kind} નો ક્વોટા નાખેલો નથી. "];

        return $this->reply($label,
            $none[0].($me ? 'You have' : $person['name'].' has')." **{$left} days** of leave left in all, out of {$total} for the year. {$used} days are approved or waiting for approval.",
            $none[1].($me ? 'તમારી' : $person['name'].' ની')." કુલ **{$left} દિવસ** રજા બાકી છે, વર્ષની {$total} માંથી. {$used} દિવસ મંજૂર થયેલી કે મંજૂરી બાકી છે.",
            [self::stats(['Left' => $left, 'Used' => $used, 'For the year' => $total]), self::table('By leave type', $columns, $rows)]);
    }

    /** Everybody's balance, or a department's, by the ERP's own calculation; the least leave left first. */
    private function balances(array $args): array
    {
        if (! ($this->scope->in(SubjectAuthority::RECORD_OWNERS) && self::wide($this->scope))) {
            return $this->ownOnly();
        }
        $year = $this->scope->leaveYear($this->period($args, 'today', $this->thisYear())[0] ?? self::today());
        $ledger = app(LeaveAnalyticsService::class);
        [$quota, $used] = [$ledger->entitlementByType($this->scope->org, $year['syear']), $ledger->consumedByType($this->scope->org, $year['syear'])];
        $kind = $this->types()[$this->typeCalled((string) ($args['leave_type'] ?? '')) ?? 0]['label'] ?? '';
        [$quota, $used] = $kind === '' ? [$quota, $used] : [array_intersect_key($quota, [$kind => 1]), array_intersect_key($used, [$kind => 1])];
        $reach = $this->scope->leaveReach();
        $in = isset($args['department']) ? $this->departmentTitles($args['department']) : null;
        $rows = [];
        foreach ($this->staff() as $id => $p) {
            if (($reach !== null && ! in_array($id, $reach, true)) || ($in !== null && ! in_array($p['department'], $in, true))) {
                continue;
            }
            [$total, $taken] = [array_sum(array_column($quota, $id)), array_sum(array_column($used, $id))];
            $rows[] = $p + ['total' => $total, 'used' => $taken, 'left' => max($total - $taken, 0)];
        }
        $labels = [$args['department'] ?? '', $kind, $this->reach(), $this->yearLabel($year)];
        $given = array_filter($rows, fn ($r) => $r['total'] > 0);
        $n = count($rows);
        $days = self::number(array_sum(array_column($rows, 'used')));
        if (! $given) {
            $entered = count(array_intersect(array_column($rows, 'id'), array_keys($this->entered($year['syear']))));
            $en = $entered ? "A yearly quota is entered for {$entered} employees, but the ERP's own leave balance does not count a quota entered employee by employee for these leave types, so it shows 0 for everybody." : 'No yearly leave entitlement is entered in the ERP for this leave year, so there is no balance to give.';
            $gu = $entered ? "{$entered} કર્મચારીનો વર્ષનો ક્વોટા નાખેલો છે, પણ આ leave type માટે કર્મચારી પ્રમાણે નાખેલો ક્વોટા ERP ના balance માં ગણાતો નથી, એટલે બધાનું balance 0 દેખાય છે." : 'આ leave year માટે ERP માં રજાનો ક્વોટા નાખેલો નથી, એટલે balance આપી શકાતું નથી.';
            $taken = array_values(array_filter($rows, fn ($r) => $r['used'] > 0));

            return $this->reply($labels, "{$en} Leave approved or asked for so far: ".self::days($days).'.', "{$gu} અત્યાર સુધી મંજૂર કે માંગેલી રજા: {$days} દિવસ.", [$taken ? self::table('Leave used', ['Employee' => 'name', 'Department' => 'department', 'Days used' => fn ($r) => self::number($r['used'])], $taken) : null]);
        }
        usort($rows, fn ($a, $b) => ($a['total'] <= 0) <=> ($b['total'] <= 0) ?: $a['left'] <=> $b['left'] ?: strcmp($a['name'], $b['name']));
        $none = count(array_filter($given, fn ($r) => $r['left'] <= 0));
        $without = $n - count($given);

        return $this->reply($labels,
            '**'.self::many($n, 'employee').'**, '.self::number(array_sum(array_column($rows, 'left')))." days left in all; {$days} days are approved or waiting for approval.".($none ? " {$none} have nothing left." : '').($without ? " {$without} have no entitlement entered." : '').$this->shown($n),
            "**{$n} કર્મચારી**, કુલ ".self::number(array_sum(array_column($rows, 'left')))." દિવસ બાકી; {$days} દિવસ મંજૂર થયેલા કે મંજૂરી બાકી.".($none ? " {$none} ની કોઈ રજા બાકી નથી." : '').($without ? " {$without} નો ક્વોટા નાખેલો નથી." : '').$this->shown($n),
            [self::table('Leave balance', (array_filter(array_column($rows, 'number')) ? ['Code' => 'number'] : []) + ['Employee' => 'name', 'Department' => 'department', 'For the year' => fn ($r) => $r['total'] > 0 ? self::number($r['total']) : 'No quota', 'Used' => fn ($r) => self::number($r['used']), 'Left' => fn ($r) => $r['total'] > 0 ? self::number($r['left']) : ''], $rows)]);
    }

    /**
     * Quotas HR entered employee by employee, which the ERP's balance counts for some leave types only.
     *
     * @return array  leave type => days of one employee, or employee => days of everybody
     */
    private function entered(int $year, ?int $person = null): array
    {
        $rows = DB::table('hrms_leave_allocation as a')->leftJoin('hrms_leave_types as t', 't.id', '=', 'a.leave_type_id')->where('a.sub_institute_id', $this->scope->org)->where('a.year', $year)->whereNull('a.deleted_at')->where('a.value', '>', 0)
            ->when($person, fn ($q) => $q->where('a.employee_id', $person), fn ($q) => $q->whereNotNull('a.employee_id'))->get(['a.employee_id', 't.leave_type', 'a.value']);
        $days = [];
        foreach ($rows as $r) {
            $key = $person ? trim((string) $r->leave_type) : (int) $r->employee_id;
            $days[$key] = ($days[$key] ?? 0) + (float) $r->value;
        }

        return $days;
    }

    protected function leaveList(array $args, string $question): array
    {
        $everybody = self::wide($this->scope);
        if (! $everybody && isset($args['person']) && $args['person'] !== $this->scope->user) {
            return $this->ownOnly();
        }
        $which = $args['which'] ?? '';
        $today = self::today();
        if ($which !== '' && ! array_intersect_key($args, ['period' => 1, 'from_date' => 1, 'to_date' => 1])) {
            // the last one may be of the year before
            $args += $which === 'next' ? ['from_date' => $today] : ['from_date' => date('Y-m-d', strtotime($this->thisYear()[0].' -1 year')), 'to_date' => $today];
        }
        $found = $this->requests($args + ($everybody ? [] : ['person' => $this->scope->user]), 'all_year');
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $rows = $found['rows'];
        if ($which !== '' && (isset($args['person']) || ! $everybody)) {
            return $this->oneLeave($which, $rows, $args);
        }
        $only = $everybody || isset($args['person']) ? '' : $this->onlyMine($question, ! $rows);
        $person = isset($args['person']) || ! $everybody ? $this->who($args) : null;
        $me = $this->isMe($person);
        $labels = [$person ? ($me ? $this->t('You', 'તમે') : self::whoLine($person)) : ($args['department'] ?? ''), $args['leave_type'] ?? '', self::SHOWN[$args['status'] ?? '-'] ?? '', $found['label']];
        if (! $rows && $person && ! isset($args['status']) && ! isset($args['leave_type'])) {
            return $this->reply($labels, ($me ? 'You have' : $person['name'].' has').' asked for no leave then, and none is approved.'.$only, ($me ? 'તમે' : $person['name'].' એ').' તે સમયે કોઈ રજા માંગી નથી અને કોઈ રજા મંજૂર નથી.'.$only);
        }
        if (! $rows) {
            return $this->reply($labels, 'No leave request matches this.'.$only, 'આવી કોઈ રજાની અરજી મળી નથી.'.$only);
        }
        $n = count($rows);
        $days = self::number(array_sum(array_column($rows, 'days')));
        $states = self::tally($rows, fn ($r) => self::SHOWN[(string) $r['status']] ?? $r['status']);
        $split = implode(', ', array_map(fn ($s, $c) => $c.' '.mb_strtolower($s), array_keys($states), $states));
        $columns = ($person ? [] : ['Employee' => 'employee_name', 'Department' => 'department']) + ['Type' => 'leave_type', 'From' => 'from_date', 'To' => 'to_date', 'Days' => fn ($r) => self::number($r['days']), 'Status' => fn ($r) => self::SHOWN[(string) $r['status']] ?? $r['status']]
            + ($person ? ['Reason' => 'reason'] : []);
        $waiting = count(array_filter($rows, fn ($r) => $r['status'] === 'pending'));

        return $this->reply($labels,
            '**'.self::many($n, 'leave request').'**, '.self::days($days).' in all'.(count($states) > 1 ? ": {$split}." : " ({$split}).").($waiting && ! $me && $this->scope->leave()['approve_leave'] ? ' Say "approve leave of ..." to decide one.' : '').$only.$this->shown($n),
            "**{$n} રજાની અરજી**, કુલ {$days} દિવસ".(count($states) > 1 ? ": {$split}." : " ({$split}).").($waiting && ! $me && $this->scope->leave()['approve_leave'] ? ' મંજૂર કરવા «... ની leave approve karo» લખો.' : '').$only.$this->shown($n),
            [count($states) > 1 && ! $person ? self::stats($states) : null, self::table('Leave requests', $columns, $rows)]);
    }

    /** "When is my next leave", "Rahul ni chhelli raja". @param  array<int,array>  $rows  the newest first */
    private function oneLeave(string $which, array $rows, array $args): array
    {
        $person = $this->who($args);
        $labels = [$this->isMe($person) ? $this->t('You', 'તમે') : self::whoLine($person), $args['leave_type'] ?? ''];
        $rows = array_filter($rows, fn ($r) => isset($args['status']) || ! in_array($r['status'], ['rejected', 'cancelled'], true));
        if (! $rows) {
            return $this->reply($labels, $which === 'next' ? 'No leave is asked for or approved from today on.' : 'No leave is entered in this leave year or the one before.', $which === 'next' ? 'આજથી આગળની કોઈ રજા માંગેલી કે મંજૂર નથી.' : 'આ કે ગયા leave year માં કોઈ રજા નોંધાયેલી નથી.');
        }
        $r = $which === 'next' ? end($rows) : reset($rows);
        $state = self::SHOWN[(string) $r['status']] ?? $r['status'];
        $when = fn (string $to) => self::day($r['from_date']).($r['to_date'] && $r['to_date'] !== $r['from_date'] ? $to.self::day($r['to_date']) : '').' ('.date('l', (int) strtotime($r['from_date'])).')';

        return $this->reply($labels, ($which === 'next' ? 'The next leave: ' : 'The last leave: ').'**'.$when(' to ')."**, {$r['leave_type']}, ".self::days($r['days']).'. Status: '.mb_strtolower($state).'.', ($which === 'next' ? 'આવતી રજા: ' : 'છેલ્લી રજા: ').'**'.$when(' થી ')."**, {$r['leave_type']}, ".self::number($r['days'])." દિવસ. Status: {$state}.");
    }

    protected function onLeave(array $args, string $question): array
    {
        [$from, $to, $label] = $this->period($args, 'today', $this->thisYear());
        $day = $from === $to;
        if (! self::wide($this->scope)) {
            $mine = $this->requests(['person' => $this->scope->user, 'status' => 'approved'] + $args, 'today')['rows'] ?? [];

            return $this->reply([$label], 'Your login can see only your own leave, not who else is away. '.($mine ? 'You have approved leave then.' : 'You have no approved leave then.'),
                'તમારું login ફક્ત તમારી પોતાની રજા જોઈ શકે છે, બીજું કોણ રજા પર છે તે નહીં. '.($mine ? 'તે દિવસે તમારી મંજૂર રજા છે.' : 'તે દિવસે તમારી કોઈ મંજૂર રજા નથી.'));
        }
        $found = $this->requests(array_diff_key($args, ['person' => 1]), 'today');
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $away = array_values(array_filter($found['rows'], fn ($r) => in_array($r['status'], ['approved', 'approved_lwp'], true)));
        $asked = array_values(array_filter($found['rows'], fn ($r) => $r['status'] === 'pending'));
        $n = count(array_unique(array_column($away, 'employee_id')));
        $more = count($asked);
        $labels = [$args['department'] ?? '', $this->reach(), $label];
        $table = fn (string $title, array $rows) => $rows ? self::table($title, ['Employee' => 'employee_name', 'Department' => 'department', 'Type' => 'leave_type', 'From' => 'from_date', 'To' => 'to_date', 'Days' => fn ($r) => self::number($r['days']), 'Part' => fn ($r) => (float) $r['days'] < 1 ? 'Half day' : 'Full day'], $rows) : null;

        // "who is not on leave": everybody but these
        [$en, $gu] = Words::has($question, self::PRESENT) ? ($n ? ['Everybody except the people listed here is not on leave. ', 'નીચે બતાવેલા સિવાય બીજું કોઈ રજા પર નથી. '] : ['', '']) : ['', ''];

        return $this->reply($labels,
            $en.($n ? '**'.self::many($n, 'employee').'** '.($n === 1 ? 'is' : 'are').' on approved leave'.($day ? '' : ' in this period').'.' : 'Nobody is on approved leave'.($day ? ' that day' : ' in this period').'.').($more ? ' '.self::many($more, 'more request').' for these dates '.($more === 1 ? 'is' : 'are').' still waiting for approval.' : ''),
            $gu.($n ? "**{$n} કર્મચારી** મંજૂર રજા પર છે." : 'મંજૂર રજા પર કોઈ નથી.').($more ? " આ તારીખની બીજી {$more} અરજી હજી મંજૂરી માટે બાકી છે." : ''),
            [$table('On leave', $away), $table('Waiting for approval', $asked)]);
    }

    protected function leaveReport(array $args, string $question): array
    {
        if (! self::wide($this->scope)) {
            return $this->ownOnly();
        }
        $found = $this->requests(array_diff_key($args, ['person' => 1]), 'all_year');
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $rows = $found['rows'];
        $by = $args['group_by'] ?? 'department';
        [$heading, $key] = [
            'department' => ['Department', 'department'], 'employee' => ['Employee', fn ($r) => $r['employee_name'].($r['employee_no'] ? " ({$r['employee_no']})" : '')], 'type' => ['Leave type', 'leave_type'],
            'month' => ['Month', fn ($r) => date('Y-m', (int) strtotime($r['from_date']))], 'status' => ['Status', fn ($r) => self::SHOWN[(string) $r['status']] ?? $r['status']],
        ][$by] ?? ['Department', 'department'];
        $labels = [$args['department'] ?? '', $args['leave_type'] ?? '', self::SHOWN[$args['status'] ?? '-'] ?? '', $this->reach(), $found['label']];
        if (! $rows) {
            return $this->reply($labels, 'No leave request in this period, so there is nothing to report.', 'આ સમયમાં કોઈ રજાની અરજી નથી, એટલે report ખાલી છે.');
        }
        $groups = [];
        foreach ($rows as $r) {
            $name = trim((string) (is_string($key) ? $r[$key] : $key($r))) ?: 'Not filled';
            $g = $groups[$name] ?? ['name' => $name, 'requests' => 0, 'days' => 0.0, 'approved' => 0.0, 'pending' => 0];
            $groups[$name] = ['requests' => $g['requests'] + 1, 'days' => $g['days'] + $r['days'], 'approved' => $g['approved'] + (str_starts_with((string) $r['status'], 'approved') ? $r['days'] : 0), 'pending' => $g['pending'] + ($r['status'] === 'pending' ? 1 : 0)] + $g;
        }
        $by === 'month' ? ksort($groups) : uasort($groups, fn ($a, $b) => $b['days'] <=> $a['days'] ?: strcmp($a['name'], $b['name']));
        $groups = array_values(array_map(fn ($g) => $by === 'month' ? ['name' => date('M Y', strtotime($g['name'].'-01'))] + $g : $g, $groups));
        $n = count($rows);
        $days = self::number(array_sum(array_column($rows, 'days')));
        $taken = self::number(array_sum(array_column($groups, 'approved')));
        $top = $by === 'month' ? collect($groups)->sortByDesc('days')->first() : $groups[0];

        return $this->reply($labels,
            '**'.self::many($n, 'request').'** for '.self::days($days).", of which {$taken} approved. Most days: {$top['name']} (".self::number($top['days']).').'.$this->shown(count($groups)),
            "**{$n} અરજી**, કુલ {$days} દિવસ, તેમાંથી {$taken} દિવસ મંજૂર. સૌથી વધુ: {$top['name']} (".self::number($top['days']).' દિવસ).'.$this->shown(count($groups)),
            [count($groups) > 1 ? self::bars("Days by {$by}", array_map(floatval(...), array_column(array_slice($groups, 0, 12), 'days', 'name')), self::number(...)) : null,
                self::table('Leave by '.mb_strtolower($heading), [$heading => 'name', 'Requests' => 'requests', 'Days' => fn ($g) => self::number($g['days']), 'Approved days' => fn ($g) => self::number($g['approved']), 'Pending requests' => 'pending'], $groups)]);
    }

    protected function holidays(array $args, string $question): array
    {
        if (isset($args['name'])) {
            return $this->holiday((string) $args['name'], $args);
        }
        $today = self::today();
        if (($args['which'] ?? '') === 'last' && ! isset($args['period'])) {
            $found = $this->calendar((int) $today - 1, (int) $today);
            $past = array_filter($found['rows'] ?? [], fn ($h) => $h['from_date'] < $today);

            return ! isset($found['rows']) ? $this->denied($found) : ($past ? $this->reply([], 'The last holiday was **'.end($past)['holiday_name'].'**, on '.$this->dates(end($past)).'.', 'છેલ્લી રજા **'.end($past)['holiday_name'].'** હતી, '.$this->dates(end($past)).'.')
                : $this->reply([], 'No holiday is entered in the ERP for this year or the last.', 'આ કે ગયા વર્ષની કોઈ રજા ERP માં નાખેલી નથી.'));
        }
        $asked = isset($args['to_date']) || ! in_array($args['period'] ?? 'custom', ['custom'], true) || ($args['from_date'] ?? $today) !== $today; // "upcoming" is what is shown anyway
        $calendar = [substr($today, 0, 4).'-01-01', substr($today, 0, 4).'-12-31'];
        [$from, $to, $label] = $asked ? $this->period($args, 'all_year', $calendar) : [$today, null, $this->t('upcoming', 'આવનારી')];
        $found = $this->calendar((int) ($from ?? $today), (int) ($to ?? (int) ($from ?? $today) + 1));
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $rows = array_values(array_filter($found['rows'], fn ($h) => (! $from || ($h['to_date'] ?: $h['from_date']) >= $from) && (! $to || $h['from_date'] <= $to)));
        $table = $this->holidayTable(...);
        if (! $rows) {
            $past = $asked ? [] : array_filter($found['rows'], fn ($h) => str_starts_with($h['from_date'], substr($today, 0, 4)));

            return $this->reply([$label], 'No '.($asked ? 'holiday is entered in the ERP for this period.' : 'upcoming holiday is entered in the ERP.').($past ? ' These are the holidays of this year so far.' : ''),
                ($asked ? 'આ સમય માટે ERP માં કોઈ રજા નાખેલી નથી.' : 'ERP માં આવનારી કોઈ જાહેર રજા નાખેલી નથી.').($past ? ' આ વર્ષની થઈ ગયેલી રજાઓ આ છે.' : ''), $past ? [$table('Holidays of '.substr($today, 0, 4), $past)] : []);
        }
        $n = count($rows);
        $next = current(array_filter($rows, fn ($h) => $h['from_date'] >= $today)) ?: null;

        if ($next && ($args['which'] ?? '') === 'next') {
            return $this->reply([$label], "The next holiday is **{$next['holiday_name']}**, on ".$this->dates($next).'.', "હવે પછીની રજા **{$next['holiday_name']}** છે, ".$this->dates($next).'.', $n > 1 ? [$table('Upcoming holidays', $rows)] : []);
        }

        return $this->reply([$label], '**'.self::many($n, 'holiday').'**.'.($next ? " Next: {$next['holiday_name']} on ".$this->dates($next).'.' : ''),
            "**{$n} રજા**.".($next ? " હવે પછીની: {$next['holiday_name']}, ".$this->dates($next).'.' : ''), [$table('Holidays', $rows)]);
    }

    /** "Republic day kyare che": the coming one of that name, else the last. */
    private function holiday(string $name, array $args): array
    {
        $today = self::today();
        $year = (int) $today;
        [$from, $to, $label] = $this->period($args, '', [$year.'-01-01', $year.'-12-31']);
        [$first, $last] = [(int) ($from ?? $year - 1), (int) ($to ?? $year + 1)];
        $found = $this->calendar($first, $last);
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        // a name that is none of FESTIVALS is looked for by its words
        $words = array_filter(preg_split('/[^\p{L}\p{M}\p{N}]+/u', Words::plain($name)), fn ($w) => mb_strlen($w) >= 3 && ! in_array($w, ['day', 'holiday', 'vacation', 'jayanti'], true));
        $same = ($n = self::festival($name)) ? fn ($h) => self::festival($h['holiday_name']) === $n : fn ($h) => array_filter($words, fn ($w) => str_contains(Words::plain($h['holiday_name']), $w)) !== [];
        $rows = array_values(array_filter($found['rows'], fn ($h) => $same($h) && (! $from || ($h['to_date'] ?: $h['from_date']) >= $from) && (! $to || $h['from_date'] <= $to)));
        $coming = array_filter($rows, fn ($h) => ($h['to_date'] ?: $h['from_date']) >= $today);
        $h = $coming ? reset($coming) : end($rows);
        if (! $h) {
            $now = array_filter($found['rows'], fn ($h) => str_starts_with($h['from_date'], (string) $year));

            return $this->reply([$label], "No holiday called «{$name}» is entered in the ERP".($label ? ' for this time' : " for {$first} to {$last}").'.', "«{$name}» નામની કોઈ રજા ERP માં".($label ? ' આ સમય માટે' : " {$first} થી {$last} સુધી").' નાખેલી નથી.', $now ? [$this->holidayTable("Holidays of {$year}", $now)] : []);
        }
        $entered = array_filter($found['rows'], fn ($r) => $r['from_date'] > $today) !== [];
        $more = $coming || $label ? ['', ''] : [' The next one is not entered in the ERP yet.', $entered ? ' હવે પછીની હજી ERP માં નાખેલી નથી.' : ' આવતા વર્ષની રજાઓ હજી ERP માં નાખેલી નથી.'];

        return $this->reply([$label], "**{$h['holiday_name']}** ".($coming ? 'is' : 'was').' on '.$this->dates($h).'.'.$more[0], "**{$h['holiday_name']}**: ".$this->dates($h).'.'.$more[1], count($rows) > 1 ? [$this->holidayTable('Holidays', $rows)] : []);
    }

    /** Which of FESTIVALS a name is; 0: none. */
    private static function festival(string $name): int
    {
        return preg_match('/(?<![\p{L}\p{M}])'.self::FESTIVALS.'/iu', Words::plain($name), $m) ? count($m) - 1 : 0;
    }

    /** @return array{rows?:array<int,array>, status?:int, says?:string}  the holidays entered for these calendar years, in the order of their dates */
    private function calendar(int $first, int $last): array
    {
        $rows = [];
        foreach (range($first, max($first, $last)) as $year) {
            [$status, $body] = $this->scope->get('leave/holidays', ['calendar_year' => $year]);
            if ($status !== 200) {
                return ['status' => $status, 'says' => $body['message'] ?? ''];
            }
            $rows += array_column($body['data'] ?? [], null, 'id');
        }
        usort($rows, fn ($a, $b) => $a['from_date'] <=> $b['from_date']);

        return ['rows' => $rows];
    }

    /** "26-01-2027 (Tuesday)", "08-11-2026 (Sunday) to 12-11-2026" */
    private function dates(array $h): string
    {
        return self::day($h['from_date']).' ('.date('l', (int) strtotime($h['from_date'])).')'.($h['to_date'] && $h['to_date'] !== $h['from_date'] ? $this->t(' to ', ' થી ').self::day($h['to_date']) : '');
    }

    private function holidayTable(string $title, array $rows): array
    {
        return self::table($title, ['Date' => 'from_date', 'To' => fn ($h) => $h['to_date'] && $h['to_date'] !== $h['from_date'] ? self::day($h['to_date']) : '', 'Day' => fn ($h) => date('l', (int) strtotime($h['from_date'])), 'Holiday' => 'holiday_name',
            'For' => fn ($h) => ($n = count($h['department_names'] ?? [])) && $n < count($this->departments()) ? ($n > 3 ? $n.' departments' : implode(', ', $h['department_names'])) : 'Everybody'], $rows);
    }

    // ---- changes ----------------------------------------------------------------------------------------------------

    protected function applyLeave(array $args, string $question): array
    {
        $person = $this->who($args);
        $me = $this->isMe($person);
        if (! $me && ! $this->scope->in(SubjectAuthority::RECORD_OWNERS)) {
            // a colleague named in the reason, not somebody to apply for
            [$person, $me] = [$this->who([]), true];
        }
        if (! $this->types()) {
            return ['text' => $this->t('No leave type is set up in the ERP yet, so leave cannot be applied for. HR can add one in Leave Configuration.', 'ERP માં હજી કોઈ leave type બનાવેલો નથી, એટલે રજાની અરજી થઈ શકતી નથી. HR Leave Configuration માં બનાવી શકે.')];
        }
        $half = Words::has($question, 'half ?-?day|half leave|ad(?:a|h)\w* (?:divas|raja)|aadha? (?:din|divas)|અડધ\p{M}*\p{L}* (?:દિવસ|રજા)\p{L}*\p{M}*');
        [$from, $to] = $this->span($args, $question, $half);
        $type = isset($args['leave_type']) ? $this->typeCalled($args['leave_type']) : null;
        $type ??= count($this->types()) === 1 ? array_key_first($this->types()) : null;
        $slot = $half ? (Words::has($question, 'second half|afternoon|bapor\w*|bija? (?:half|ad\w+)|બપોર\p{L}*\p{M}*') ? 'second_half' : (Words::has($question, 'first half|morning|savar\w*|pehl[aou] half|સવાર\p{L}*\p{M}*') ? 'first_half' : '')) : '';
        $year = $this->scope->leaveYear($from ?: self::today());
        [$details, $notes] = [[['Employee', $me ? $this->scope->userName : self::whoLine($person)]], []];

        if ($from) {
            $department = (int) DB::table('tbluser')->where('id', $person['id'])->value('department_id');
            $count = app(LeaveDayCounter::class)->breakdown($this->scope->org, $department ?: null, $from, $to ?: $from, $half ? '0.5' : '1');
            $off = implode(', ', array_map(fn ($d) => self::day($d['date']).' '.$d['reason'], array_slice($count['excluded'], 0, 4)));
            $details[] = ['Days counted', self::number($count['days']).($off ? " (not counted: {$off})" : '')];
            if ($count['days'] <= 0) {
                $notes[] = $this->t('Every day of this range is a weekly off or a holiday, so the ERP will not take it: choose other dates.', 'આ બધા દિવસ weekly off કે holiday છે, એટલે ERP આ અરજી નહીં લે: બીજી તારીખ પસંદ કરો.');
            }
            if ($from < $year['start'] || ($to ?: $from) > $year['end']) {
                $notes[] = $this->t('One application must stay inside one leave year ('.$this->yearLabel($year).'): make two.', 'એક અરજી એક જ leave year ('.$this->yearLabel($year).') ની અંદર હોવી જોઈએ: બે અરજી કરો.');
            }
            $clash = current(array_filter($this->requests(['person' => $person['id'], 'from_date' => $from, 'to_date' => $to ?: $from], 'custom')['rows'] ?? [], fn ($r) => in_array($r['status'], ['pending', 'approved', 'approved_lwp'], true)));
            if ($clash) {
                $dates = self::day($clash['from_date']).($clash['to_date'] !== $clash['from_date'] ? ' - '.self::day($clash['to_date']) : '');
                $notes[] = $clash['status'] === 'pending' && $clash['from_date'] === $from
                    ? $this->t("A request from {$dates} is already waiting: confirming this form changes that one.", "{$dates} ની અરજી પહેલેથી મંજૂરી માટે છે: આ form Confirm કરશો તો તે જ અરજી બદલાશે.")
                    : $this->t("There is already leave on {$dates} (".mb_strtolower(self::SHOWN[$clash['status']]).'), so the ERP will refuse these dates.', "{$dates} ની રજા પહેલેથી છે (".mb_strtolower(self::SHOWN[$clash['status']]).'), એટલે ERP આ તારીખ નહીં લે.');
            }
        }
        if ($type) {
            [, $body] = $this->scope->get('leave/balances', ['employee_id' => $person['id'], 'syear' => $year['syear']]);
            $row = current(array_filter($body['data']['leave_types'] ?? [], fn ($t) => $t['leave_type'] === $this->types()[$type]['label'])) ?: null;
            if ($row && $row['total'] > 0) {
                $details[] = ['Balance', self::number($row['remaining']).' of '.self::number($row['total']).' days left']; // this leave type only
            }
        }
        // "Rahul will not come tomorrow": the name is no reason
        $reason = $this->reason($me ? $question : (string) preg_replace('/(?<![\p{L}\p{M}])(?:'.implode('|', array_map(fn ($w) => preg_quote($w, '/'), explode(' ', $person['name']))).')(?:(?:ne|ni|na|bhai|ben|ને|ની|ના)*)(?![\p{L}\p{M}])/iu', ' ', $question)) ?: trim((string) ($args['reason'] ?? ''));
        $fields = [
            self::field('leave_type_id', 'Leave type', 'select', $type ?? '', ['required' => true] + self::options(array_column($this->types(), 'label', 'id'))),
            self::field('day_type', 'Full or half day', 'select', $half ? 'half' : 'full', ['required' => true] + self::options(['full' => 'Full day', 'half' => 'Half day'])),
            self::field('from_date', 'From', 'date', $from, ['required' => true]),
            self::field('to_date', 'To', 'date', $to ?: $from, ['required' => true, 'when' => ['full'], 'on' => 'day_type']),
            self::field('slot', 'Which half', 'select', $slot, ['required' => true, 'when' => ['half'], 'on' => 'day_type'] + self::options(['first_half' => 'First half', 'second_half' => 'Second half'])),
            self::field('comment', 'Reason', 'textarea', mb_substr(self::sentence($reason), 0, 255), ['required' => true, 'max' => 255]),
        ];
        $ready = $this->t('The leave application is ready. Check it and press Confirm to send it for approval.', 'રજાની અરજી તૈયાર છે. જોઈ લો અને મંજૂરી માટે મોકલવા Confirm દબાવો.');

        return $this->form('apply_leave', $me ? 'Leave application' : 'Leave application for an employee', 'Send application', $details, $fields, ['syear' => $year['syear']] + ($me ? [] : ['employee_id' => $person['id']]), trim($ready."\n\n".implode("\n\n", $notes)));
    }

    protected function decideLeave(array $args, string $question): array
    {
        $rights = $this->scope->leave();
        if (! $rights['approve_leave']) {
            return ['text' => $this->t("Your role ({$this->scope->profileName}) may not approve leave. That is set in Leave Configuration > Roles & Access.", "તમારા role ({$this->scope->profileName}) ને રજા મંજૂર કરવાના rights નથી. તે Leave Configuration > Roles & Access માં નક્કી થાય છે.")];
        }
        // an administrator may decide any step, also one whose role nobody has; everybody else only what waits for them
        $found = $this->requests(['status' => 'pending'] + ($this->scope->roleKey === 'administrator' ? [] : ['waiting' => 1]) + $args, 'any');
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $rows = array_values(array_filter($found['rows'], fn ($r) => (int) $r['employee_id'] !== $this->scope->user && (! isset($args['id']) || (int) $r['id'] === (int) $args['id'])));
        if (! $rows) {
            $whose = isset($args['person']) ? $this->who($args)['name'] : '';
            $own = ($args['person'] ?? 0) === $this->scope->user;

            return ['text' => match (true) {
                $own => $this->t('You cannot decide your own leave; another approver has to.', 'પોતાની રજા પોતે મંજૂર કરી શકાતી નથી; બીજા approver એ કરવી પડે.'),
                $whose !== '' => $this->t("No leave of {$whose} is waiting for your approval.", "{$whose} ની કોઈ રજા તમારી મંજૂરી માટે બાકી નથી."),
                default => $this->t('No leave request is waiting for your approval.', 'તમારી મંજૂરી માટે કોઈ રજાની અરજી બાકી નથી.'),
            }];
        }
        if (count($rows) > 1) {
            $n = count($rows);

            return $this->pick("{$n} leave requests are waiting for approval.".($n > 20 ? ' The first 20 are listed; name the employee to see theirs.' : '').' Which one?', "{$n} રજાની અરજી મંજૂરી માટે બાકી છે.".($n > 20 ? ' પહેલી 20 બતાવી છે; બીજી માટે કર્મચારીનું નામ આપો.' : '').' કઈ?', 'Waiting for approval', ['Employee' => 'employee_name', 'Type' => 'leave_type', 'From' => 'from_date', 'To' => 'to_date', 'Days' => fn ($r) => self::number($r['days'])], $rows);
        }
        $r = $rows[0];
        [, $one] = $this->scope->get('leave/requests/'.$r['id'], ['syear' => $this->scope->leaveYear($r['from_date'])['syear']]);
        $balance = current(array_filter($one['data']['balances'] ?? [], fn ($b) => $b['leave_type'] === $r['leave_type'] && $b['total'] > 0)) ?: null;
        $all = $question.' '.implode(' ', array_slice($this->said, -2, 1));
        $decision = Words::has($all, 'reject|refuse|decline|namanjur|na ?pad\w*|નામંજૂર|નામંજુર|ના પાડ\p{L}*\p{M}*') ? 'rejected' : (Words::has($all, 'send back|sent back|pach\w* mokl\w*|પાછી મોકલ\p{L}*\p{M}*') ? 'sent_back' : (Words::has($all, 'lwp|without pay|unpaid|vagar pagare?') ? 'approved_lwp' : 'approved'));
        $step = app(LeaveApprovalWorkflow::class)->currentStep((int) $r['id']);
        $details = [['Employee', $r['employee_name'].($r['department'] ? ', '.$r['department'] : '')], ['Leave', $r['leave_type'].', '.self::days($r['days'])], ['Dates', self::day($r['from_date']).($r['to_date'] && $r['to_date'] !== $r['from_date'] ? ' to '.self::day($r['to_date']) : '')], ['Reason', (string) $r['reason'] ?: '-']];
        if ($balance) {
            $details[] = ['Balance', self::number($balance['remaining']).' of '.self::number($balance['total']).' days left'];
        }
        if ($step && ! empty($step['approver_role'])) {
            $details[] = ['Approval step', LeaveApprovalWorkflow::label((string) $step['approver_role'])];
        }

        return $this->form('decide_leave', 'Decide a leave request', 'Save decision', $details, [
            self::field('status', 'Decision', 'select', $decision, ['required' => true] + self::options(['approved' => 'Approve', 'approved_lwp' => 'Approve without pay', 'rejected' => 'Reject', 'sent_back' => 'Send back to correct'])),
            self::field('hod_comment', 'Comment for the employee', 'text', '', ['max' => 50]),
        ], ['syear' => $this->scope->leaveYear($r['from_date'])['syear']], $this->t('Check the request and the decision, then press Confirm. The employee is told by the ERP.', 'અરજી અને નિર્ણય જોઈ લો, પછી Confirm દબાવો. કર્મચારીને ERP જાણ કરશે.'), ['id' => (int) $r['id']]);
    }

    protected function cancelLeave(array $args, string $question): array
    {
        $person = $this->who($args);
        $me = $this->isMe($person);
        if (! $me && ! $this->scope->leave()['approve_leave']) {
            return $this->ownOnly();
        }
        $found = $this->requests(['person' => $person['id']] + $args, 'any');
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $today = self::today();
        // a waiting request can be withdrawn by its owner; approved leave can be cancelled until it begins
        $rows = array_values(array_filter($found['rows'], fn ($r) => (! isset($args['id']) || (int) $r['id'] === (int) $args['id']) && ($r['status'] === 'pending' ? $me : in_array($r['status'], ['approved', 'approved_lwp'], true) && $r['from_date'] > $today)));
        if (! $rows) {
            return ['text' => ($me ? $this->t('You have no leave that can be cancelled for this.', 'આ માટે તમારી કોઈ રજા cancel થઈ શકે તેવી નથી.') : $this->t("{$person['name']} has no approved leave that can be cancelled.", "{$person['name']} ની cancel થઈ શકે તેવી કોઈ મંજૂર રજા નથી."))
                .' '.$this->t('A request can be withdrawn while it is waiting, and approved leave can be cancelled until the day before it starts.', 'મંજૂરી બાકી હોય ત્યાં સુધી અરજી પાછી ખેંચાય, અને મંજૂર રજા શરૂ થાય તેના આગલા દિવસ સુધી cancel થાય.')];
        }
        if (count($rows) > 1) {
            $n = count($rows);

            return $this->pick("{$n} leaves can be cancelled. Which one?", "{$n} રજા cancel થઈ શકે છે. કઈ?", 'Leave', ['Type' => 'leave_type', 'From' => 'from_date', 'To' => 'to_date', 'Days' => fn ($r) => self::number($r['days']), 'Status' => fn ($r) => self::SHOWN[$r['status']]], $rows);
        }
        $r = $rows[0];
        $waiting = $r['status'] === 'pending';
        $details = [['Employee', $r['employee_name']], ['Leave', $r['leave_type'].', '.self::days($r['days'])], ['Dates', self::day($r['from_date']).($r['to_date'] && $r['to_date'] !== $r['from_date'] ? ' to '.self::day($r['to_date']) : '')], ['Status', self::SHOWN[$r['status']]]];

        return $this->form($waiting ? 'withdraw_leave' : 'cancel_leave', $waiting ? 'Withdraw a leave request' : 'Cancel approved leave', $waiting ? 'Withdraw it' : 'Cancel the leave', $details,
            $waiting ? [] : [self::field('reason', 'Why it is cancelled', 'text', self::sentence($this->reason($question)), ['max' => 100])], ['syear' => $this->scope->leaveYear($r['from_date'])['syear']],
            $waiting ? $this->t('This request has not been decided yet. Confirm to withdraw it.', 'આ અરજી હજી મંજૂર થઈ નથી. પાછી ખેંચવા Confirm દબાવો.') : $this->t('This leave is approved. Confirm to cancel it; the days go back to the balance.', 'આ રજા મંજૂર થયેલી છે. Cancel કરવા Confirm દબાવો; દિવસ balance માં પાછા આવશે.'), ['id' => (int) $r['id']]);
    }

    // ---- reading ----------------------------------------------------------------------------------------------------

    /**
     * Leave requests this login may see, the newest first.
     *
     * @param  array  $args  the conditions of a call; `waiting`: only those this login has to decide
     * @param  string  $default  period when none is said; "any": the last, this and the next leave year
     * @return array{rows?:array<int,array>, label?:string, status?:int, says?:string}
     */
    private function requests(array $args, string $default): array
    {
        $today = self::today();
        [$from, $to, $label] = $this->period($args, $default, $default === 'any' ? [null, null] : $this->thisYear());
        $years = $from || $to
            ? range($this->scope->leaveYear($from ?? $to)['syear'], $this->scope->leaveYear($to ?? date('Y-m-d', strtotime($today.' +1 year')))['syear'])
            : range($this->scope->leaveYear($today)['syear'] - 1, $this->scope->leaveYear($today)['syear'] + 1);
        $query = array_filter(['employee_id' => $args['person'] ?? null, 'status' => $args['status'] ?? null, 'from_date' => $from, 'to_date' => $to, 'awaiting_me' => $args['waiting'] ?? null]);
        $rows = [];
        foreach (array_unique($years) as $year) {
            $found = $this->pages('leave/requests', ['syear' => $year] + $query);
            if (! isset($found['rows'])) {
                return $found;
            }
            foreach ($found['rows'] as $r) {
                $rows[$r['id']] = $r;
            }
        }
        if (isset($args['department'])) {
            $in = array_flip($this->departmentIds($args['department']));
            $rows = array_filter($rows, fn ($r) => isset($in[(int) $r['department_id']]));
        }
        if (isset($args['leave_type'])) {
            $type = $this->typeCalled($args['leave_type']);
            $rows = array_filter($rows, fn ($r) => (int) $r['leave_type_id'] === $type);
        }
        if (isset($args['team'])) {
            $team = array_flip(DB::table('tbluser')->where('sub_institute_id', $this->scope->org)->where('reporting_manager_id', $this->scope->user)->pluck('id')->all());
            $rows = array_filter($rows, fn ($r) => isset($team[(int) $r['employee_id']]));
        }
        usort($rows, fn ($a, $b) => $b['from_date'] <=> $a['from_date'] ?: $b['id'] <=> $a['id']);

        return ['rows' => array_values($rows), 'label' => $label === '' || (in_array($args['period'] ?? $default, ['all_year', 'last_year', 'next_year'], true) && ! isset($args['to_date'])) ? $this->yearLabel($this->scope->leaveYear($from ?? $today)) : $label];
    }

    /** @return array{0:string,1:string} */
    private function thisYear(): array
    {
        $year = $this->scope->leaveYear(self::today());

        return [$year['start'], $year['end']];
    }

    /** "leave year 2026-27" */
    private function yearLabel(array $year): string
    {
        $end = substr($year['end'], 0, 4);

        return $this->t('leave year ', 'leave year ').$year['syear'].($end !== (string) $year['syear'] ? '-'.substr($end, -2) : '');
    }

    /** 1.0 is "1 day", 2.5 is "2.5 days" */
    private static function days(float|int|string $n): string
    {
        return self::number($n).((float) $n === 1.0 ? ' day' : ' days');
    }

    /** Whose leave the role may see, when that is not everybody's. */
    private function reach(): string
    {
        return ['Team' => $this->t('your team', 'તમારી team'), 'Department' => $this->t('your department', 'તમારો department')][$this->scope->leave()['scope']] ?? '';
    }

    /** @return array<int,array{id:int, label:string, code:string}>  by id */
    private function types(): array
    {
        return $this->types ??= collect($this->scope->get('leave/options')[1]['data']['leave_types'] ?? [])
            ->mapWithKeys(fn ($t) => [(int) $t['value'] => ['id' => (int) $t['value'], 'label' => trim((string) $t['label']), 'code' => trim((string) $t['code'])]])->all();
    }

    private function typeCalled(string $name): ?int
    {
        $name = mb_strtolower(trim($name));
        foreach ([fn ($t) => mb_strtolower($t['label']) === $name || mb_strtolower($t['code']) === $name, fn ($t) => str_contains(mb_strtolower($t['label']), (string) preg_replace('/\s*leaves?$/', '', $name))] as $same) {
            foreach ($this->types() as $id => $t) {
                if ($name !== '' && $same($t)) {
                    return $id;
                }
            }
        }

        return null;
    }

    /** First and last day of the leave asked for, '' when not said. "Kal thi 3 divas" counts the days on from the first. */
    private function span(array $args, string $question, bool $half): array
    {
        // a leave is mostly asked for ahead, now and then for a day some weeks back
        $dates = When::days($question, 0.1);
        if (! $dates) {
            [$from, $to] = isset($args['period']) || isset($args['from_date']) ? $this->period($args, 'custom', [null, null]) : [null, null];
            [$from, $to] = [$from ?? '', $to ?? $from ?? ''];
        } else {
            [$from, $to] = [min($dates), max($dates)];
        }
        // "3 days from Monday", "two days off next week"
        if ($from !== '' && count($dates) <= 1 && ! $half && preg_match('/(?<![\d\/.-])(\d{1,2}|ek|be|tran|char|panch|two|three|four|five)\s*(?:days?|divas\w*|દિવસ)/iu', Words::digits($question), $m)) {
            $n = (int) $m[1] ?: (['ek' => 1, 'be' => 2, 'two' => 2, 'tran' => 3, 'three' => 3, 'char' => 4, 'four' => 4, 'panch' => 5, 'five' => 5][mb_strtolower($m[1])] ?? 1);
            $until = date('Y-m-d', strtotime($from.' +'.(max(1, $n) - 1).' days'));
            $to = $dates ? $until : min($to, $until);
        }

        return [$from, $half ? $from : $to];
    }

    /**
     * Why somebody wants leave, in their own words: after "because", in a part of the message that says neither a date nor
     * leave, or what is written before or after those words.
     */
    private function reason(string $message): string
    {
        if ($said = self::wording($message, 'reason|karan|because(?: of)?|due to|as i|since i|kem ?ke|kaaran|કારણ(?: કે)?|કેમ કે')) {
            return $said;
        }
        $known = '(?:leaves?|raja|chh?utt?i\w*|half|full|day|days|divas\w*|sick|casual|earned|paid|cl|sl|pl|el|apply|application|request|cancel\w*|withdraw|kar\w*|jo[iy]\w*|levi|muk\w*|mare|mari|maru|mane|please|need|want|take|chh?e|today|tomorrow|morning|noon|afternoon|evening|savar\w*|bapor\w*|first|second|pehl[aiou]|bij[aiou]|aaj\w*|kal\w*|monday|tuesday|wednesday|thursday|friday|saturday|sunday|\w*var(?:e|na|ni|nu|thi)?|next|this|last|week|month|after|coming|one|two|three|four|five|ek|be|tran|char|panch|can|could|may|will|would|shall|like|have|get|be|am|going|taking|off|let|hu|hun|thase|thashe|hase|hashe|padse|padshe|leva|mang(?:u|iye)|chh?[ou]|sh?aku|from|to|till|until|thi|sudhi|on|ni|nu|na|ne|me|my|i|a|an|the|is|and|ane|january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|sept|oct|nov|dec|\d\S*|રજા\S*|જોઈએ|જોઇએ|છે|કાલે?|આજે?|પરમ ?દિવસે?|દિવસ\S*|થી|સુધી|મારે|મારી|મને|હું|ની|નું|ના|માં|માટે|તારીખ\S*|અડધ\S*|અર્ધ\S*|આખ\S*|સવાર\S*|બપોર\S*|પહેલ\S*|બીજ\S*|(?:સોમ|મંગળ|બુધ|ગુરુ?|શુક્ર|શનિ|રવિ) ?વાર\S*|આવત\S*|આવનાર\S*|અઠવાડિય\S*|મહિન\S*|એક|બે|ત્રણ|ચાર|પાંચ|લેવી|મૂક\S*|મુક\S*|કર\S*|પણ|અને)';
        $message = (string) preg_replace('/(?<![\p{L}\p{M}])(?:'.self::STAYING.')/iu', ' ', $message);
        $best = '';
        foreach (preg_split('/[,.;?!\n]+|(?<![\p{L}])(?:for|mate|etle|to attend|as)(?![\p{L}])|માટે|એટલે/iu', $message) as $part) {
            // cut the everyday words of an application off both ends
            $part = preg_replace(['/^(?:\s*'.$known.'(?![\p{L}\p{M}]))+/iu', '/(?:(?<![\p{L}\p{M}])'.$known.'\s*)+$/iu'], '', self::spaced($part));
            $part = self::spaced((string) $part);
            if (mb_strlen($part) > max(3, mb_strlen($best))) {
                $best = $part;
            }
        }

        return $best;
    }
}
