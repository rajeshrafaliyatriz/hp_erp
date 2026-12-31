<?php

namespace App\Support\Agents;

use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskExecutionApprovalWorkflow;
use App\Services\TaskManagement\TaskOptionSetService;
use App\Services\TaskManagement\TaskStatusTransitionService;
use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Tasks: lists, one task, reports; giving a task, moving one's own, reviewing finished ones. */
final class TaskTools extends Module
{
    public const KEY = 'tasks';

    public const TITLE = 'Tasks';

    public const ABOUT = 'Tasks of an employee, department or project, overdue and finished work, task reports, creating a task, changing its status and approving finished tasks.';

    public const LIKE = 'get the shop floor people to clean the store by Thursday';

    public const RECORDS = 'tasks, work or projects';

    public const GLOSSARY = ', kaam = task, baki kaam = unfinished tasks, sopvu = assign, puru = completed';

    public const WORDS = 'tasks?(?![a-z])|to-?dos?(?![a-z])|assignments?|overdue|kaam\w*|kam(?:o|ni|na|nu|no|ne)?(?![a-z])|projects?(?![a-z])|workload|deadlines?|ટાસ્ક|કામ|પ્રોજેક્ટ';

    public const GENERAL = 'kaam\w*|kam(?:o|ni|na|nu|no|ne)?|deadlines?|assignments?|projects?|કામ|પ્રોજેક્ટ';

    /** "Rahul ne kaho ke report mokle", but not "mane kaho ke ..." */
    private const TOLD = '(?!(?:mane|amne|ene|aene|tene)(?![a-z]))[a-z]+ ?ne '.Words::SAY.'|(?!(?:મને|અમને|એને|તેને)(?![\p{L}\p{M}]))[\p{L}\p{M}]+ ?ને (?:કહો|કહેજો|કહી દો|કહી દેજો|જણાવો)(?: કે)?(?![\p{L}\p{M}])';

    public const WEAK = 'due|priority|urgent|assign(?:ed)?(?![a-z])|remind(?:er)?|busy (?:with|on)(?![a-z])|(?:is|are) (?:free|idle)(?![a-z])|free (?:che|chhe)(?![a-z])|navr[aio](?![a-z])|નવર[ાોી]|finished|completed|(?<!not |n.t |nt )work(?![a-z])|(?:tell|ask|inform) (?!(?:me|us|them|the|my|our) )\w+(?: \w+){0,2} (?:to|that)(?![a-z])|'.self::TOLD;

    protected const ASIDE = 'wise|vise|busy|sop(?:y[aou]|el\w*)|aa?pya|assigned';

    public const LABELS = [
        'task_list' => 'Tasks', 'task_report' => 'Task reports',
        'create_task' => 'Create a task', 'update_task' => 'Change a task\'s status', 'review_task' => 'Approve or send back a task',
    ];

    public const ACTIONS = ['create_task', 'update_task', 'review_task'];

    protected const ABOUT_OTHERS = ['review_task'];

    public const WRITES = [
        'create_task' => ['POST', 'task-management/my-tasks/quick'], 'assign_task' => ['POST', 'task-management/legacy-tasks/idempotent'],
        'update_task' => ['PATCH', 'task-management/my-tasks/{id}/status'], 'review_task' => ['PATCH', 'task-management/workspace/{id}/approval'],
    ];

    public const PAGES = [
        '/module/task-management/task-management-dashboard' => 'Task Management Dashboard', '/module/task-management/projects-and-workstreams' => 'Projects and Workstreams',
        '/module/task-management/dependencies-and-workstreams' => 'Dependencies', '/module/task-management/task-calendar' => 'Task Calendar', '/module/task-management/reports-and-analysis' => 'Reports and Analysis',
        '/module/reports/organization-management-report/task-analysis-report' => 'Task Analysis Report',
    ];

    public const PERSON = 'task_list';

    protected const ASKS = [
        'review_task' => 'approve(?!d)|reject(?!ed)|send back|review(?!ed)|(?:na)?manjur (?:kar(?!el)|api|aap(?!el))|pachh?[ui] mokl(?!el)|મંજૂર કર(?!ેલ)|મંજુર કર(?!ેલ)|નામંજૂર કર(?!ેલ)|પાછું મોકલ(?!ેલ)',
        'create_task' => '(?:create|add|make|give|assign|set)(?: \w+){0,3} (?:task|to-?do|kaam|work|reminder)(?!s? (?:report|list|summary))|new (?:task|to-?do|kaam|reminder)(?!s)|(?:navu|navo|nava|ek) (?:task|kaam|kam)|(?:task|kaam|kam)(?:(?! (?:report|list|yadi)) \w+){0,4} (?:banav\w*|umer\w*|aapo|aapvu|aapvanu|apo|sop\w*|add|create|assign|muk\w*)|(?:assign(?!ed|ment|ee)|sop(?!el)\w*)|remind|(?:tell|ask) (?!(?:me|us|them|the|my|our) )\w+(?: \w+){0,2} to(?![a-z])|(?:tell|ask|inform) (?!(?:me|us|them|the|my|our) )\w+(?: \w+){0,2} that(?: \S+)+? (?:must|should|(?:has|have|needs?) to)(?![a-z])|'.self::TOLD.'|ટાસ્ક(?: \S+){0,4} (?:બનાવ|ઉમેર|આપો|સોંપ)|કામ(?: \S+){0,4} (?:સોંપ|આપો|ઉમેર)|નવું (?:કામ|ટાસ્ક)|સોંપ',
        'update_task' => '(?:mark|move|change|update|set|put|start|complete|finish|close|reopen|(?<!on )hold)(?![a-z])|(?:puru|puri|puro|purn|complete|finish|done|chalu|sharu|hold|close|band)(?: \w+){0,2} (?:kar(?!el)\w*|thay(?!el)\w*|thai\w*|muk\w*)|status badl|પૂરું|પુરું|પૂર્ણ|ચાલુ કર|શરૂ કર|સ્ટેટસ બદલ',
        'task_report' => 'who (?:has|have|had|did|completed|finished)(?: \w+){0,3} (?:most|highest|maximum)|(?:most(?! recent| of| likely| urgent| important)|highest|maximum)(?![a-z])|sauthi|સૌથી|(?:department|employee|status|priority|project|month|dept|staff|person|assignee)[\s-]*(?:wise|vise)|(?:by|per|each|every) (?:department|employee|status|priority|project|month|person)|report|summary|analysis|workload|productivity|રિપોર્ટ|(?:વિભાગ|મહિના|કર્મચારી|પ્રોજેક્ટ) (?:પ્રમાણે|મુજબ)',
        'task_list' => 'tasks?|finished|completed|busy (?:with|on)|to-?dos?|kaam|kam|overdue|due|deadline|projects?|work|assignments?|ટાસ્ક|કામ|પ્રોજેક્ટ',
    ];

    protected const STATES = [
        'overdue' => 'overdue|over due|past due|(?:(?:running|falling|lagging) )?behind(?: schedule)?|delayed|late|mudat (?:vit|puri)\w*|(?:tarikh|date) (?:vit|puri)\w*|modu (?:thay|thai)\w*|મુદત વીત\p{L}*\p{M}*',
        'to_review' => '(?:waiting|pending|awaiting) (?:for )?(?:approval|review)|(?:to|for) (?:review|approve|approval)|not (?:approved|reviewed)(?: yet)?|unapproved|manjuri? (?:baki|nathi|mate)\w*|મંજૂરી (?:બાકી|માટે)',
        'sent_back' => 'sent back|rejected|returned|rework|pachh?[aiu] (?:mokl|aav)\w*|namanjur\w*|નામંજૂર|પાછ\p{M}* (?:મોકલ|આવ)\p{L}*\p{M}*',
        'approved' => 'approved|reviewed|manjur(?: thay\w*)?|મંજૂર|મંજુર',
        'on_hold' => 'on ?hold|hold|blocked|stuck|atk\w*|અટક\p{L}*\p{M}*',
        'in_progress' => 'in ?-?progress|ongoing|running|started|working on|chalu|chalta|ચાલુ',
        'open' => '(?:un|not )(?:finished|completed?|done)|incomplete|pending|open|remaining|left|baki(?: rahel\w*)?|adhur\w*|(?:puru|pura|complete) (?:nathi|na) ?\w*|બાકી|અધૂર\p{M}*',
        'completed' => 'completed?|finish(?:ed)?|done|closed|pur[aiou](?: (?:thay|thai|kar)\w*)?|purn|પૂર\p{M}*(?: થયેલ\p{L}*\p{M}*)?|પુર\p{M}*|પૂર્ણ',
    ];

    private const SHOWN = ['PENDING' => 'Pending', 'IN-PROGRESS' => 'In progress', 'ON HOLD' => 'On hold', 'COMPLETED' => 'Completed'];

    private const STATED = ['overdue' => 'Overdue', 'to_review' => 'Waiting for approval', 'sent_back' => 'Sent back', 'approved' => 'Approved', 'on_hold' => 'On hold', 'in_progress' => 'In progress', 'open' => 'Not finished', 'completed' => 'Completed'];

    private const DELAYS = ['Dependency', 'Resource', 'Scope', 'Technical', 'Approval', 'External', 'Other'];

    /** @var array<int,string>|null */
    private ?array $projects = null;

    /** @var array<int,string>|null */
    private ?array $priorities = null;

    public static function may(Scope $scope, string $tool): bool
    {
        return $tool !== 'review_task' || $scope->in(SubjectAuthority::TASK_PRIVILEGED);
    }

    public static function definitions(): array
    {
        $filters = [
            'status' => ['type' => 'string', 'enum' => ['open', 'overdue', 'in_progress', 'on_hold', 'completed', 'to_review', 'approved', 'sent_back']],
            'priority' => ['type' => 'string', 'description' => 'only if named'], 'project' => ['type' => 'string', 'description' => 'only if named'],
        ] + self::departmentField() + ['team' => ['type' => 'boolean'], 'due' => ['type' => 'boolean', 'description' => 'the period is about the due date'], 'created' => ['type' => 'boolean', 'description' => 'new tasks: the period is about the day they were made']] + self::periodFields();
        $title = fn (string $what) => ['title' => ['type' => 'string', 'description' => $what]];

        return [
            self::tool('task_list', 'Tasks of the user, of one employee, of a department or of everybody.', self::searchField() + $filters + $title('words of the title, to find one task') + ['given' => ['type' => 'boolean', 'description' => 'tasks the user gave to others']]),
            self::tool('task_report', 'Number of tasks, grouped, with finished and overdue ones; or who has none.', ['group_by' => ['type' => 'string', 'enum' => ['employee', 'department', 'status', 'priority', 'project', 'month']], 'idle' => ['type' => 'boolean', 'description' => 'employees without unfinished tasks']] + self::searchField() + $filters),
            self::tool('create_task', 'Prepare a new task for the user or for an employee.', $title('what has to be done, short, in the user\'s own words') + self::searchField() + ['priority' => $filters['priority']] + self::periodFields(), ['title']),
            self::tool('update_task', 'Prepare a change of the status of one of the user\'s own tasks.', $title('words of the task\'s title') + ['status' => ['type' => 'string', 'enum' => ['open', 'in_progress', 'on_hold', 'completed']]]),
            self::tool('review_task', 'Prepare the approval of an employee\'s finished task, or sending it back.', $title('words of the task\'s title') + self::searchField()),
        ];
    }

    public static function guidance(): array
    {
        return ['Showing or counting tasks: task_list. "wise", report or workload: task_report. Giving somebody work or "add a task": create_task. Finishing or starting the user\'s own task: update_task.'];
    }

    public static function agents(Scope $scope): array
    {
        return self::others($scope)
            ? [['name' => 'Task Desk', 'role' => 'Tasks and follow-up', 'blurb' => 'Shows what is unfinished and overdue, by person, department or project, and prepares new tasks and status changes for you to confirm.',
                'can' => ['Your tasks and your team\'s', 'Overdue and finished work', 'Employee, department and project reports', 'New tasks, status and approval'],
                'prompts' => ['Show my unfinished tasks', 'Which tasks are overdue?', 'Employee wise task report']]]
            : [['name' => 'Task Desk', 'role' => 'Your tasks', 'blurb' => 'Shows what you have to finish and what is overdue, and prepares new tasks and status changes for you to confirm.',
                'can' => ['Your unfinished tasks', 'What is overdue', 'A new task for yourself', 'Starting and finishing a task'],
                'prompts' => ['Show my unfinished tasks', 'Which of my tasks are overdue?', 'Mark my task as completed']]];
    }

    public static function chips(Scope $scope): array
    {
        return [['label' => 'My tasks', 'text' => 'Show my unfinished tasks'], ['label' => 'Overdue tasks', 'text' => 'Which tasks are overdue?'], ['label' => 'Add a task', 'text' => 'Add a task for me: '], ['label' => 'Finish a task', 'text' => 'Mark my task as completed']];
    }

    protected function knows(string &$rest): array
    {
        $said = [];
        if (self::cut($rest, '(?:has|have|having|with|got) (?:no|zero)(?: \w+)? (?:tasks?|work|kaam)|without (?:any |a )?(?:tasks?|work|kaam)|(?:koi )?(?:kaam|kam|tasks?) (?:nathi|vagar\w*)|(?:is|are) (?:free|idle)|free (?:che|chhe)|navr[aio]|કામ (?:નથી|વગર\S*)|નવર[ાોી]')) {
            $said['idle'] = 1;
        }
        if (self::cut($rest, '(?:that |which )?(?:i|me|we) (?:gave|assigned|have given|have assigned|aapel\w*|apel\w*|sopel\w*)(?: to (?:others?|staff))?|(?:given|assigned|created) by me|mara (?:aapel|apel|sopel)\w*|મેં (?:આપેલ|સોંપેલ)\p{L}*\p{M}*')) {
            $said['given'] = 1;
        }
        foreach ($this->projects() as $name) {
            if (mb_strlen($name) >= 4 && preg_match('/'.self::loosely($name).'/iu', $rest, $m)) {
                $rest = str_replace($m[0], ' ', $rest);
                $said['project'] = $name;
                break;
            }
        }
        foreach ($this->priorities() as $name) {
            $also = ['Urgent' => '|tatkal\w*|critical|તાત્કાલિક', 'High' => '|vadhu mahatv\w*'][$name] ?? '';
            if (self::cut($rest, '(?:'.preg_quote(mb_strtolower($name), '/').$also.')(?: priority)?')) {
                $said['priority'] = $name;
                break;
            }
        }
        if (self::cut($rest, 'due(?: dates?| by| on)?|deadlines?|mudat|મુદત')) {
            $said['due'] = 1;
        } elseif (self::cut($rest, 'new(?:ly)?(?: (?:added|created|assigned))?|created|added|nav[aiu]|નવ[ાીુ]\p{M}*')) {
            $said['created'] = 1;
        }

        return $said;
    }

    // ---- lookups ----------------------------------------------------------------------------------------------------

    protected function taskList(array $args, string $question): array
    {
        $found = $this->tasks($args);
        if ($found === null) {
            return $this->ownOnly();
        }
        [$rows, $labels, $person] = $found;
        if (isset($args['title'])) {
            $rows = $this->titled($rows, $args['title']);
            $labels[] = '«'.$args['title'].'»';
        }
        $me = $this->isMe($person);
        $only = $me && ! isset($args['person']) ? $this->onlyMine($question, ! $rows) : '';
        if (! $rows) {
            $years = array_diff($this->scope->years, [$this->scope->syear]);

            return $this->reply($labels, 'No task matches this.'.($years ? " Tasks are kept per year; this is {$this->scope->syear}." : '').$only, 'આવું કોઈ task મળ્યું નથી.'.($years ? " Task વર્ષ પ્રમાણે રહે છે; આ {$this->scope->syear} છે." : '').$only);
        }
        if (count($rows) === 1) {
            return $this->oneTask($rows[0], $labels);
        }
        $n = count($rows);
        $states = self::tally($rows, fn ($r) => self::SHOWN[$r['status']]);
        $late = count(array_filter($rows, fn ($r) => $r['late']));
        $split = implode(', ', array_map(fn ($s, $c) => $c.' '.mb_strtolower($s), array_keys($states), $states));
        $left = count(array_filter($rows, fn ($r) => $r['left']));
        $columns = ['Task' => 'title'] + ($person ? [] : ['Assigned to' => 'assignee', 'Department' => 'department']) + (array_filter(array_column($rows, 'project')) ? ['Project' => 'project'] : []) + ['Priority' => 'priority', 'Due' => 'due', 'Status' => fn ($r) => $r['state']]
            + (($args['status'] ?? '') === 'sent_back' ? ['Remark' => 'approve_remarks'] : []);
        $stats = count($states) > 1 || $late ? self::stats(['Tasks' => $n] + $states + ['Overdue' => $late]) : null;
        $hint = ($args['status'] ?? '') === 'to_review' && self::may($this->scope, 'review_task') ? $this->t(' Say "approve the task ..." to decide one.', ' મંજૂર કરવા «... task approve karo» લખો.') : '';

        return $this->reply($labels,
            '**'.self::many($n, 'task').'**'.(count($states) > 1 ? ": {$split}." : ' ('.mb_strtolower(array_key_first($states)).').').($late ? " {$late} ".($late === 1 ? 'is' : 'are').' past the due date.' : '').($left ? " {$left} belong to nobody who works here now." : '').$only.$hint.$this->shown($n),
            "**{$n} task**".(count($states) > 1 ? ": {$split}." : ' ('.mb_strtolower(array_key_first($states)).').').($late ? " {$late} ની due date વીતી ગઈ છે." : '').($left ? " {$left} task એવા છે જેના કર્મચારી હવે અહીં નથી." : '').$only.$hint.$this->shown($n),
            [$stats, self::table($me ? 'Your tasks' : 'Tasks', $columns, $rows)]);
    }

    private function oneTask(array $r, array $labels): array
    {
        $about = array_filter(['Task' => $r['title'], 'Description' => self::cutShort((string) $r['description'], 600), 'Assigned to' => $r['assignee'].($r['department'] !== '' ? ', '.$r['department'] : ''), 'Given by' => $r['owner'], 'Project' => $r['project'], 'Priority' => $r['priority'],
            'Start' => self::day($r['start']), 'Due' => self::day($r['due']), 'Status' => $r['state'], 'Last remark' => self::cutShort((string) $r['remark'], 300), 'Approval remark' => (string) $r['approve_remarks'], 'Changed on' => self::day(substr((string) $r['updated'], 0, 10))], fn ($v) => trim((string) $v) !== '');
        $late = $r['late'] ? $this->t(' Its due date has passed.', ' તેની due date વીતી ગઈ છે.') : '';

        return $this->reply(array_slice($labels, 0, 1), "One task: **{$r['title']}**, ".mb_strtolower($r['state']).'.'.$late, "એક task: **{$r['title']}**, ".mb_strtolower($r['state']).'.'.$late, [
            self::table('Task', ['Detail' => 'k', 'Value' => 'v'], array_map(fn ($k, $v) => ['k' => $k, 'v' => $v], array_keys($about), $about))]);
    }

    /** Employees this login may see who have no unfinished task. */
    private function idle(array $args): array
    {
        $found = $this->tasks(['status' => 'open'] + array_intersect_key($args, ['team' => 1]), true);
        $team = array_flip($this->team());
        if ($found === null || (! self::others($this->scope) && ! $team)) {
            return $this->ownOnly();
        }
        $busy = array_flip(array_column($found[0], 'assignee_id'));
        $in = isset($args['department']) ? array_flip($this->departmentTitles($args['department'])) : null;
        $people = array_filter($this->staff(), fn ($p) => (self::others($this->scope) && ! isset($args['team']) || isset($team[$p['id']])) && ($in === null || isset($in[$p['department']])));
        $free = array_values(array_diff_key($people, $busy));
        [$n, $of] = [count($free), count($people)];

        return $this->reply([$args['department'] ?? '', isset($args['team']) ? $this->t('your team', 'તમારી team') : '', (string) $this->scope->syear],
            $n ? "**{$n} of {$of} employees** have no unfinished task.".$this->shown($n) : "Every one of the {$of} employees has an unfinished task.", $n ? "**{$of} માંથી {$n} કર્મચારી** પાસે કોઈ બાકી task નથી.".$this->shown($n) : "બધા {$of} કર્મચારી પાસે બાકી task છે.",
            [$n ? self::table('Without an unfinished task', (array_filter(array_column($free, 'number')) ? ['Code' => 'number'] : []) + ['Employee' => 'name', 'Department' => 'department'], $free) : null]);
    }

    protected function taskReport(array $args, string $question): array
    {
        if (isset($args['idle'])) {
            return $this->idle($args);
        }
        $found = $this->tasks($args, true);
        if ($found === null) {
            return $this->ownOnly();
        }
        [$rows, $labels, $person] = $found;
        $only = $this->isMe($person) && ! isset($args['person']) ? $this->onlyMine($question, true) : '';
        if (! $rows) {
            return $this->reply($labels, 'No task in this selection, so there is nothing to report.'.$only, 'આમાં કોઈ task નથી, એટલે report ખાલી છે.'.$only);
        }
        $by = $args['group_by'] ?? 'employee';
        [$heading, $key] = [
            'employee' => ['Employee', fn ($r) => $r['left'] ? 'Not assigned, or left' : $r['assignee']], 'department' => ['Department', 'department'], 'status' => ['Status', fn ($r) => self::SHOWN[$r['status']]],
            'priority' => ['Priority', 'priority'], 'project' => ['Project', fn ($r) => $r['project'] ?: 'No project'], 'month' => ['Due in', fn ($r) => $r['due'] ? substr($r['due'], 0, 7) : 'No due date'],
        ][$by] ?? ['Employee', 'assignee'];
        $groups = [];
        foreach ($rows as $r) {
            // two people of one name are two rows
            $name = trim((string) (is_string($key) ? $r[$key] : $key($r))) ?: 'Not filled';
            $id = $by === 'employee' && ! $r['left'] ? $r['assignee_id'] : $name;
            $groups[$id] ??= ['name' => $name, 'department' => $by === 'employee' && ! $r['left'] ? $r['department'] : '', 'all' => 0, 'PENDING' => 0, 'IN-PROGRESS' => 0, 'ON HOLD' => 0, 'COMPLETED' => 0, 'late' => 0];
            $groups[$id]['all']++;
            $groups[$id][$r['status']]++;
            $groups[$id]['late'] += $r['late'] ? 1 : 0;
        }
        $by === 'month' ? ksort($groups) : uasort($groups, fn ($a, $b) => ($b['all'] - $b['COMPLETED']) <=> ($a['all'] - $a['COMPLETED']) ?: $b['all'] <=> $a['all'] ?: strcmp($a['name'], $b['name']));
        $groups = array_values(array_map(fn ($g) => $by === 'month' && preg_match('/^\d{4}-\d\d$/', $g['name']) ? ['name' => date('M Y', strtotime($g['name'].'-01'))] + $g : $g, $groups));
        $groups = isset($args['limit']) ? array_slice($groups, 0, (int) $args['limit']) : $groups;
        $n = count($rows);
        $done = count(array_filter($rows, fn ($r) => $r['status'] === 'COMPLETED'));
        $late = count(array_filter($rows, fn ($r) => $r['late']));
        $open = $n - $done;
        $share = self::percent($done / $n * 100);
        $bars = array_filter(array_column(array_slice($groups, 0, 12), 'all', 'name'));
        $most = $by !== 'month' && $by !== 'status' && $groups[0]['all'] > $groups[0]['COMPLETED'] ? $groups[0] : null;

        return $this->reply($labels,
            '**'.self::many($n, 'task')."**: {$done} finished ({$share}), {$open} not finished, {$late} of them overdue.".($most ? " Most unfinished: {$most['name']} (".($most['all'] - $most['COMPLETED']).').' : '').$only.$this->shown(count($groups)),
            "**{$n} task**: {$done} પૂરા ({$share}), {$open} બાકી, તેમાંથી {$late} ની due date વીતી ગઈ છે.".($most ? " સૌથી વધુ બાકી: {$most['name']} (".($most['all'] - $most['COMPLETED']).').' : '').$only.$this->shown(count($groups)), [
                self::stats(['Tasks' => $n, 'Finished' => $done, 'Not finished' => $open, 'Overdue' => $late]),
                count($bars) > 1 ? self::bars('Tasks by '.$by, $bars) : null,
                self::table('Tasks by '.mb_strtolower($heading === 'Due in' ? 'due month' : $heading), [$heading => 'name'] + (array_filter(array_column($groups, 'department')) ? ['Department' => 'department'] : []) + ['Tasks' => 'all', 'Pending' => 'PENDING', 'In progress' => 'IN-PROGRESS', 'On hold' => 'ON HOLD', 'Finished' => 'COMPLETED', 'Overdue' => 'late',
                    'Finished %' => fn ($g) => self::percent($g['COMPLETED'] / $g['all'] * 100)], $groups)]);
    }

    // ---- changes ----------------------------------------------------------------------------------------------------

    /** "Mane mara kaam aapo" asks to be shown one's tasks; "Rahul ne kaam aapo" gives Rahul one. */
    public function plainly(string $message): ?array
    {
        $call = parent::plainly($message);
        [$said] = $this->understood($message);
        // "who has no task", "who is free", "kona pase kaam nathi"
        if (isset($said['idle']) && ! isset($said['person']) && ! Words::change($message)) {
            return ['task_report', array_intersect_key($said, ['idle' => 1, 'department' => 1, 'team' => 1]), $this->nothingElse($message, 'task')];
        }
        if ($call && $call[0] === 'create_task' && preg_match('/\bmane\b.*\b(?:tasks?|kaam|kam|list|yadi)\b.*\b(?:aapo|apo|aapjo|apjo)\b/iu', $message)) {
            $has = array_diff_key($said, ['side' => 1]);

            return ['task_list', $has + (isset($has['person']) || isset($has['department']) || isset($has['team']) ? [] : ['person' => $this->scope->user]), true];
        }

        return $call;
    }

    protected function createTask(array $args, string $question): array
    {
        if (! isset($args['person']) && ($name = $this->receiver($question)) !== '') {
            return $this->nobody($name);
        }
        $person = $this->who($args);
        $me = $this->isMe($person);
        if (! $me && ! self::others($this->scope) && ! in_array($person['id'], $this->team(), true)) {
            return $this->ownOnly();
        }
        $dates = array_filter(When::days($question, 0), fn ($d) => $d >= self::today());
        $due = $dates ? max($dates) : '';
        if ($due === '' && isset($args['period'])) {
            $due = $this->period($args, 'custom')[1] ?? '';
        }
        $title = $this->title($question, (string) ($args['title'] ?? ''));
        $priority = $args['priority'] ?? 'Medium';
        $fields = [
            self::field('title', 'Task', 'text', mb_substr($title, 0, $me ? 191 : 255), ['required' => true, 'max' => $me ? 191 : 255]),
            self::field('due_date', 'Due date', 'date', $due >= self::today() ? $due : '', ['required' => true]),
            self::field('priority', 'Priority', 'select', $priority, ['required' => true] + self::options(array_combine($this->priorities(), $this->priorities()))),
            self::field('description', 'Details', 'textarea', '', ['max' => 5000]),
        ];
        $details = [['For', $me ? $this->scope->userName : self::whoLine($person)]] + ($me ? [] : [1 => ['Given by', $this->scope->userName]]);
        $fixed = ['syear' => (string) $this->scope->syear];

        return $me
            ? $this->form('create_task', 'New task', 'Create task', $details, $fields, $fixed, $this->t('The task is ready. Check the title and the due date, then press Confirm.', 'Task તૈયાર છે. નામ અને due date જોઈ લો, પછી Confirm દબાવો.'))
            // the key makes a second press of Confirm return the same task, not make another
            : $this->form('assign_task', 'New task for an employee', 'Give the task', $details, $fields, $fixed + ['assignee_id' => $person['id'], 'idempotency_key' => 'agent-'.Str::uuid()], $this->t('The task is ready. Check the title and the due date, then press Confirm. The employee is told by the ERP.', 'Task તૈયાર છે. નામ અને due date જોઈ લો, પછી Confirm દબાવો. કર્મચારીને ERP જાણ કરશે.'));
    }

    protected function updateTask(array $args, string $question): array
    {
        $to = ['open' => 'PENDING', 'in_progress' => 'IN-PROGRESS', 'on_hold' => 'ON HOLD', 'completed' => 'COMPLETED'][$args['status'] ?? ''] ?? '';
        if ($to === '' || $to === 'PENDING') {
            $to = match (true) {
                Words::has($question, 'complete\w*|finish\w*|done|close\w*|pur[aiou]\w*|purn|thai gay\w*|પૂર\S*|પુર\S*') => 'COMPLETED', Words::has($question, 'start\w*|begin|reopen|chalu|sharu|shuru|progress|ચાલુ|શરૂ') => 'IN-PROGRESS',
                Words::has($question, 'hold|stop|atk\w*|rok\w*|અટક\S*|રોક\S*') => 'ON HOLD', default => $to,
            };
        }
        [$mine] = $this->tasks(['person' => $this->scope->user]);
        $moves = app(TaskStatusTransitionService::class);
        $rows = array_values(array_filter($mine, fn ($r) => (isset($args['id']) ? $r['id'] === (int) $args['id'] : ($to === '' ? $r['status'] !== 'COMPLETED' : $r['status'] !== $to && $moves->allows($r['status'], $to)))));
        if (! $rows) {
            return ['text' => $mine ? $this->t('None of your tasks can be moved to that status.', 'તમારું કોઈ task આ status માં બદલી શકાય તેવું નથી.')
                : $this->t("You have no task in {$this->scope->syear}. Only the person a task is assigned to can change its status.", "{$this->scope->syear} માં તમારું કોઈ task નથી. Task નો status તે જેને સોંપાયું હોય તે જ બદલી શકે.")];
        }
        $rows = isset($args['id']) ? $rows : $this->titled($rows, (string) ($args['title'] ?? ''), $question);
        if (! $rows) {
            return ['text' => $this->t('No unfinished task of yours has that name. Say "show my tasks" to see them.', 'આ નામનું તમારું કોઈ બાકી task નથી. જોવા માટે «mara task batavo» લખો.')];
        }
        if (count($rows) > 1) {
            $n = count($rows);

            return $this->pick("{$n} of your tasks fit.".($n > 20 ? ' The first 20 are listed.' : '').' Which one?', "તમારા {$n} task આમાં આવે છે.".($n > 20 ? ' પહેલા 20 બતાવ્યા છે.' : '').' કયું?', 'Your tasks', ['Task' => 'title', 'Due' => 'due', 'Status' => 'state'], $rows);
        }
        $r = $rows[0];
        $allowed = array_filter(self::SHOWN, fn ($label, $status) => $status !== $r['status'] && $moves->allows($r['status'], $status), ARRAY_FILTER_USE_BOTH);
        $remark = self::wording($question, 'remarks?|comment|note|because|reason|karan|kem ?ke|કારણ(?: કે)?|નોંધ');

        return $this->form('update_task', 'Change the status of a task', 'Save status', array_values(array_filter([['Task', $r['title']], $r['due'] ? ['Due', self::day($r['due'])] : null, ['Status now', $r['state']]])), [
            self::field('status', 'New status', 'select', isset($allowed[$to]) ? $to : '', ['required' => true] + self::options($allowed)),
            self::field('remarks', 'Remark', 'textarea', self::sentence($remark), ['required' => true, 'max' => 5000]),
            self::field('delay_category', 'Why it is on hold', 'select', '', ['when' => ['ON HOLD'], 'on' => 'status'] + self::options(array_combine(self::DELAYS, self::DELAYS))),
        ], ['syear' => (string) $this->scope->syear], $this->t('Check the new status, write a short remark (the ERP asks for one) and press Confirm.', 'નવો status જોઈ લો, ટૂંકી remark લખો (ERP માં જરૂરી છે) અને Confirm દબાવો.'), ['id' => $r['id']]);
    }

    protected function reviewTask(array $args, string $question): array
    {
        [$rows] = $this->tasks(['status' => 'to_review'] + array_intersect_key($args, ['person' => 1])) ?? [[]];
        $rows = array_values(array_filter($rows, fn ($r) => ! isset($args['id']) || $r['id'] === (int) $args['id']));
        $all = count($rows);
        $rows = isset($args['id']) ? $rows : $this->titled($rows, (string) ($args['title'] ?? ''), $question);
        if (! $rows) {
            return ['text' => $all ? $this->t('No finished task with that name is waiting for approval.', 'આ નામનું કોઈ પૂરું થયેલું task મંજૂરી માટે બાકી નથી.')
                : $this->t('No finished task'.(isset($args['person']) ? ' of this employee' : '').' is waiting for approval. Only completed tasks can be approved or sent back.', (isset($args['person']) ? 'આ કર્મચારીનું ' : '').'કોઈ પૂરું થયેલું task મંજૂરી માટે બાકી નથી. ફક્ત completed task જ મંજૂર કે પાછું મોકલી શકાય.')];
        }
        if (count($rows) > 1) {
            $n = count($rows);

            return $this->pick("{$n} finished tasks are waiting for approval.".($n > 20 ? ' The first 20 are listed.' : '').' Which one?', "{$n} પૂરા થયેલા task મંજૂરી માટે બાકી છે.".($n > 20 ? ' પહેલા 20 બતાવ્યા છે.' : '').' કયું?', 'Waiting for approval', ['Task' => 'title', 'Assigned to' => 'assignee', 'Due' => 'due'], $rows);
        }
        $r = $rows[0];
        $workflow = app(TaskExecutionApprovalWorkflow::class);
        $step = $workflow->currentStep($r['id']);
        if ($step && ! $workflow->roleMayDecide($step, $this->scope->roleKey, $this->scope->user)) {
            $role = ucwords(str_replace('_', ' ', (string) ($step['approver_role'] ?? '')));

            return ['text' => $this->t("This task waits for another approver".($role ? " ({$role})" : '').', so your login cannot decide it.', 'આ task બીજા approver'.($role ? " ({$role})" : '').' ની મંજૂરી માટે છે, એટલે તમારું login નક્કી કરી શકે નહીં.')];
        }
        $all = $question.' '.implode(' ', array_slice($this->said, -2, 1));

        return $this->form('review_task', 'Review a finished task', 'Save decision', array_values(array_filter([['Task', $r['title']], ['Done by', $r['assignee'].($r['department'] !== '' ? ', '.$r['department'] : '')], $r['due'] ? ['Due', self::day($r['due'])] : null, trim((string) $r['remark']) !== '' ? ['Their remark', self::cutShort((string) $r['remark'], 300)] : null])), [
            self::field('decision', 'Decision', 'select', Words::has($all, 'reject|send back|sent back|namanjur|pachh?[ui] mokl\w*|na ?pad\w*|નામંજૂર|નામંજુર|પાછું') ? 'reject' : 'approve', ['required' => true] + self::options(['approve' => 'Approve', 'reject' => 'Send back'])),
            self::field('remarks', 'Remark for the employee', 'textarea', self::sentence(self::wording($question, 'remarks?|comment|because|reason|karan|kem ?ke|કારણ(?: કે)?')), ['max' => 5000]),
        ], ['syear' => (string) $this->scope->syear], $this->t('Check the task and the decision, then press Confirm. A task that is sent back goes on hold.', 'Task અને નિર્ણય જોઈ લો, પછી Confirm દબાવો. પાછું મોકલેલું task On hold થાય છે.'), ['id' => $r['id']]);
    }

    // ---- reading ----------------------------------------------------------------------------------------------------

    /**
     * Tasks this login may see, unfinished ones first, the nearest due date first.
     *
     * The same rows as the ERP's own task list (WorkspaceController: organisation, year, not deleted, and its rule for
     * private and linked tasks), read in one go: page by page a large organisation takes half a minute.
     *
     * @return array{0:array<int,array>, 1:array<int,string>, 2:?array}|null  rows, labels, person; null: not this login's to see
     */
    private function tasks(array $args, bool $report = false): ?array
    {
        $everybody = self::others($this->scope);
        $team = $this->team();
        $person = isset($args['person']) ? $this->who($args) : null;
        $wide = $everybody || isset($args['given']) || isset($args['team']);
        if (! $person && ! $wide) {
            $person = $report && $team ? null : $this->who([]);
        }
        if ($person && ! $everybody && ! $this->isMe($person) && ! in_array($person['id'], $team, true)) {
            return null;
        }
        $query = DB::table('task as t')
            ->leftJoin('tbluser as a', fn ($j) => $j->on('a.id', '=', 't.task_allocated_to')->on('a.sub_institute_id', '=', 't.sub_institute_id'))
            ->leftJoin('tbluser as o', 'o.id', '=', 't.task_allocated')
            ->leftJoin('hrms_departments as d', 'd.id', '=', 'a.department_id')
            ->leftJoin('hrms_departments as only', fn ($j) => $j->on('only.id', '=', 't.task_allocated_to')->on('only.sub_institute_id', '=', 't.sub_institute_id')->whereNull('a.id'))
            ->leftJoin(DB::raw('(SELECT task_id, MIN(project_id) AS project_id FROM task_management_project_tasks GROUP BY task_id) pt'), 'pt.task_id', '=', 't.id')
            ->leftJoin('task_management_projects as p', 'p.id', '=', 'pt.project_id')
            ->where('t.sub_institute_id', $this->scope->org)->where('t.SYEAR', (string) $this->scope->syear)->whereNull('t.deleted_at');
        LinkedTaskService::whereVisibleTo($query, 't', $this->scope->user, $this->scope->in(SubjectAuthority::TASK_PRIVILEGED));
        match (true) {
            isset($args['given']) => $query->where('t.task_allocated', $this->scope->user)->where('t.task_allocated_to', '<>', $this->scope->user)->when($person && ! $this->isMe($person), fn ($q) => $q->where('t.task_allocated_to', $person['id'])),
            (bool) $person => $query->where('t.task_allocated_to', $person['id']),
            isset($args['team']) || ! $everybody => $query->whereIn('t.task_allocated_to', $team),
            default => null,
        };
        if (isset($args['department'])) {
            $query->whereIn(DB::raw('COALESCE(d.id, only.id, 0)'), $this->departmentIds($args['department']) ?: [-1]);
        }
        if (isset($args['priority'])) {
            $query->where('t.task_type', $args['priority']);
        }
        if (isset($args['project'])) {
            $query->whereIn('pt.project_id', array_keys(array_filter($this->projects(), fn ($name) => mb_stripos($name, $args['project']) !== false)) ?: [0]);
        }
        $done = "UPPER(COALESCE(t.status,'PENDING')) = 'COMPLETED'";
        $work = LinkedTaskService::notOngoingSql('t');
        $approved = "LOWER(TRIM(COALESCE(t.approve_status,''))) IN ('approved','1','yes')";
        $today = self::today();
        match ($args['status'] ?? '') {
            'open' => $query->whereRaw("NOT ({$done})"), 'completed' => $query->whereRaw($done), 'on_hold' => $query->whereRaw("UPPER(COALESCE(t.status,'')) = 'ON HOLD'"),
            'in_progress' => $query->whereRaw("UPPER(COALESCE(t.status,'')) IN ('IN-PROGRESS','IN PROGRESS','IN-PROGRES')"), 'overdue' => $query->whereRaw("t.task_date < ? AND NOT ({$done}) AND {$work}", [$today]),
            'to_review' => $query->whereRaw("{$done} AND NOT ({$approved}) AND {$work}"), 'approved' => $query->whereRaw($approved), 'sent_back' => $query->whereRaw("LOWER(TRIM(COALESCE(t.approve_status,''))) = 'rejected'"),
            default => null,
        };
        [$from, $to, $label] = $this->period($args, isset($args['created']) ? 'this_month' : '');
        if (isset($args['created'])) {
            $from && $query->where('t.created_at', '>=', $from.' 00:00:00');
            $to && $query->where('t.created_at', '<=', $to.' 23:59:59');
            $label = $this->t('created ', '').$label.$this->t('', ' માં બનેલા');
        } elseif ($from || $to) {
            $finished = in_array($args['status'] ?? '', ['completed', 'approved', 'to_review'], true) && ! isset($args['due']);
            if ($finished) { // the day the work was finished, as the ERP's "Finished this month"
                $from && $query->where('t.updated_at', '>=', $from.' 00:00:00');
                $to && $query->where('t.updated_at', '<=', $to.' 23:59:59');
                $label = $this->t('finished ', '').$label.$this->t('', ' માં પૂરા થયેલા');
            } elseif (isset($args['due']) || ($args['status'] ?? '') === 'overdue') {
                $from && $query->where('t.task_date', '>=', $from);
                $to && $query->where('t.task_date', '<=', $to);
                $label = $this->t('due ', 'due ').$label;
            } else { // the days a task runs, as the ERP's task calendar
                $from && $query->whereRaw('COALESCE(t.task_date, t.planned_start_date) >= ?', [$from]);
                $to && $query->whereRaw('COALESCE(t.planned_start_date, t.task_date) <= ?', [$to]);
            }
        }
        $rows = $query->orderByRaw("CASE WHEN {$done} THEN 1 ELSE 0 END")->orderByRaw('t.task_date IS NULL')->orderByRaw("CASE WHEN {$done} THEN NULL ELSE t.task_date END")->orderByDesc('t.task_date')->orderByDesc('t.id')
            ->selectRaw("t.id, t.task_title, t.task_description, t.task_type, t.task_date, t.planned_start_date, t.status, t.status_label, t.reply, t.approve_status, t.approve_remarks, t.updated_at, ({$approved}) as approved, ({$work}) as is_work, a.id as assignee_id,
                (a.id IS NULL OR a.status <> 1 OR a.deleted_at IS NOT NULL) as gone, p.name as project, COALESCE(d.department, only.department) as department, TRIM(CONCAT_WS(' ', a.first_name, a.middle_name, a.last_name)) as assignee, TRIM(CONCAT_WS(' ', o.first_name, o.middle_name, o.last_name)) as owner")
            ->get()->map(function ($t) use ($today) {
                $status = strtoupper(trim((string) $t->status));
                $status = ['IN PROGRESS' => 'IN-PROGRESS', 'IN-PROGRES' => 'IN-PROGRESS'][$status] ?? (isset(self::SHOWN[$status]) ? $status : 'PENDING');
                $due = $t->task_date ? substr((string) $t->task_date, 0, 10) : '';
                $back = strtolower(trim((string) $t->approve_status)) === 'rejected';

                return ['id' => (int) $t->id, 'title' => self::spaced((string) $t->task_title) ?: 'No title', 'description' => $t->task_description, 'assignee_id' => (int) $t->assignee_id, 'assignee' => self::spaced((string) $t->assignee) ?: 'Unassigned', 'owner' => self::spaced((string) $t->owner), 'department' => trim((string) $t->department),
                    'project' => trim((string) $t->project), 'priority' => trim((string) $t->task_type), 'start' => $t->planned_start_date ? substr((string) $t->planned_start_date, 0, 10) : '', 'due' => $due, 'status' => $status, 'remark' => $t->reply, 'approve_remarks' => $t->approve_remarks, 'updated' => $t->updated_at,
                    'late' => $due !== '' && $due < $today && $status !== 'COMPLETED' && $t->is_work, 'left' => (bool) $t->gone,
                    'state' => (trim((string) $t->status_label) ?: self::SHOWN[$status]).($t->approved ? ', approved' : ($back ? ', sent back' : ''))];
            })->all();

        return [$rows, [
            $person ? ($this->isMe($person) ? $this->t('You', 'તમે') : self::whoLine($person)) : (isset($args['team']) || ! $everybody && ! isset($args['given']) ? $this->t('Your team', 'તમારી team') : ''), isset($args['given']) ? $this->t('given by you', 'તમે આપેલા') : '',
            $args['department'] ?? '', $args['project'] ?? '', isset($args['priority']) ? $args['priority'].' priority' : '', self::STATED[$args['status'] ?? ''] ?? '', $label,
        ], $person];
    }

    /** Employees whose supervisor is this user, as "my team" is counted in the ERP's task screens. @return array<int,int> */
    private function team(): array
    {
        return array_map('intval', DB::table('tbluser')->where('employee_id', $this->scope->user)->where('sub_institute_id', $this->scope->org)->where('status', 1)->whereNull('deleted_at')->pluck('id')->all());
    }

    /** @return array<int,string>  id => name */
    private function projects(): array
    {
        return $this->projects ??= DB::table('task_management_projects')->where('sub_institute_id', $this->scope->org)->whereNull('archived_at')->orderByRaw('CHAR_LENGTH(name) DESC')->pluck('name', 'id')->map(fn ($n) => self::spaced((string) $n))->all();
    }

    /** @return array<int,string> */
    private function priorities(): array
    {
        return $this->priorities ??= app(TaskOptionSetService::class)->priorityNames($this->scope->org);
    }

    /**
     * The tasks whose title holds the most of the words given; all of them when no word is left to go by.
     *
     * @param  string  $question  an order: its words that are no everyday words are taken for the title when none is given
     */
    private function titled(array $rows, string $title, string $question = ''): array
    {
        if ($title === '' && $question !== '') {
            $title = preg_match('/["“«]([^"”»]{2,})["”»]/u', $question, $m) ? $m[1] : (string) preg_replace('/(?<![\p{L}\p{M}])(?:'.self::WORDS.'|'.implode('|', array_diff_key(self::ASKS, ['task_list' => 1, 'task_report' => 1])).')[\p{L}\p{M}]*/iu', ' ', $this->understood($question)[1]);
        }
        $words = array_unique(array_filter(preg_split('/[^\p{L}\p{M}\p{N}]+/u', Words::plain($title)), fn ($w) => mb_strlen($w) >= 3 || ctype_digit($w)));
        if (! $words) {
            return $rows;
        }
        $hits = array_map(fn ($r) => count(array_filter($words, fn ($w) => str_contains(Words::plain($r['title']), $w))), $rows);
        $best = $hits ? max($hits) : 0;
        // half of the words at least: one common word does not make it the task that is meant
        $enough = $question === '' ? (int) ceil(count($words) / 2) : 1;

        return $best >= $enough ? array_values(array_intersect_key($rows, array_filter($hits, fn ($h) => $h === $best))) : [];
    }

    /** "Rahul ne salary report banavvanu kaam aapo": what has to be done is in there, and only the model can tell which part it is. */
    public function unread(string $tool, string $message): bool
    {
        return $tool === 'create_task' && $this->title($message, '') === '';
    }

    /** What has to be done, in the user's own words: quoted, after a colon or "to", else as the model read it. */
    private function title(string $question, string $read): string
    {
        // the name asked for afterwards is a line of its own
        $text = self::spaced((string) current(array_filter(explode("\n", $question), fn ($line) => trim($line) !== '')));
        if (preg_match('/["“«]([^"”»]{3,})["”»]/u', $text, $m) || preg_match('/(?:task|kaam|kam|to-?do|ટાસ્ક|કામ|me|mane|name[ds]?|title|called)\s*[:=-]\s*(.{3,})$/iu', $text, $m) || preg_match('/^.{4,80}?:\s+(.{3,})$/u', $text, $m)) {
            return self::sentence($this->untimed($m[1]));
        }
        if ($read !== '') {
            return self::sentence(self::spaced($read));
        }
        // "assign a task to Rahul to prepare the report": what follows the first "to" that has no name behind it
        if (preg_match('/\b(?:task|to-?do|remind(?:er)?|assign|ask|tell|give)\b.*$/iu', $text, $order)) {
            preg_match_all('/\bto\s+(?=(?!(?:me|him|her|them|do)\b)([a-z].{3,})$)/iu', $order[0], $all);
            $nobody = $this->receiver($text);
            foreach ($all[1] as $words) {
                if (! $this->mentioned(strtok($words, ' ')) && ($nobody === '' || ! str_starts_with(Words::plain($words), $nobody))) {
                    return self::sentence($this->untimed($words));
                }
            }
        }
        // "tell Rahul that the bank letter must be ready by Monday"
        if (preg_match('/\b(?:tell|ask|inform)\b.*?\bthat\s+(.{4,})$/iu', $text, $m)) {
            return self::sentence($this->untimed($m[1]));
        }
        // "Rahul ne kaho ke report Friday sudhi ma mokle"
        if (preg_match('/ne\s+'.Words::SAY.'\s*(.{4,})$/iu', $text, $m) || preg_match('/ને\s+(?:કહો|કહેજો|કહી દો|કહી દેજો|જણાવો)(?:\s+કે)?\s+(.{4,})$/u', $text, $m)) {
            return self::sentence($this->untimed($m[1]));
        }
        // "assign the salary report to Rahul", "Rahul ne salary report nu kaam sopo"
        if (preg_match('/\b(?:assign|give)\s+(?:the |an? )?+((?:(?!\b(?:task|work|kaam|to)\b).){3,}?)(?:\s+(?:task|work|kaam))?\s+to\s/iu', $text, $m) || preg_match('/\bne\s+((?:(?!\b(?:task|kaam|kam|ek|navu)\b).){3,}?)\s+(?:nu\s+|no\s+|mate(?:nu)?\s+)?(?:kaam|kam|task)\s+(?:aap|apo|sop|assign|banav)/iu', $text, $m)) {
            return $this->mentioned($m[1]) ? '' : self::sentence($this->untimed($m[1]));
        }

        return '';
    }

    /** Whom an order gives the work to, when the ERP has nobody of that name: "assign a task to Xyz to ...", "Xyz ne kaam aapo". */
    private function receiver(string $question): string
    {
        $text = Words::plain(self::spaced($question));
        if (! preg_match('/\b(?:assign|give|sop\w*|task|work|kaam)\b[^:]*?\bto\s+(\p{L}{3,}(?:\s\p{L}{3,})?)\s+(?:to|for|by)\b/u', $text, $m) && ! preg_match('/\b(?:assign|give)\b[^:]*?\bto\s+(\p{L}{3,}(?:\s\p{L}{3,})?)\s*$/u', $text, $m) && ! preg_match('/^(\p{L}{3,}(?:\s\p{L}{3,})?)\s+ne\s.*\b(?:kaam|kam|task)\b/u', $text, $m)) {
            return '';
        }

        return preg_match('/^(?:me|him|her|them|myself|mane|ene|aene|tene|temne|do|the|my|our)\b/', $m[1]) || $this->mentioned($m[1]) ? '' : $m[1];
    }

    /** "prepare the salary report by Friday" without its date, which has a field of its own. */
    private function untimed(string $title): string
    {
        $day = '(?:today|tomorrow|day after tomorrow|aaj|aaje|kal|kale|aa?vti ?kal\w*|(?:next |this )?(?:week|month|monday|tuesday|wednesday|thursday|friday|saturday|sunday|somvar|mangalvar|budhvar|guruvar|shukravar|shanivar|ravivar)|\d{1,2}(?:st|nd|rd|th)?[\s\/.-]+(?:\d{1,2}|[a-z]{3,9})(?:[\s\/.,-]+\d{2,4})?)';

        $ends = ['/[,\s]+(?:by|before|on|due|till|until|for)\s+'.$day.'\s*\.?$/iu', '/[,\s]+'.$day.'\s+(?:sudhi ?(?:ma|maa)?|pahela)\s*\.?(?=$|\s+(?:mokl|kar|aap|ap|puru|banav|lai|muk|pahoch)\w*\s*\.?$)/iu', '/[,\s]+(?:with\s+)?(?:high|low|medium|urgent)\s+priority\s*\.?$/iu', '/[,\s]+(?:today|tomorrow|day after tomorrow|aaje|a?avti ?kale|kale)\s*\.?$/iu'];

        // twice: "by Friday, high priority"
        return trim((string) preg_replace($ends, '', (string) preg_replace($ends, '', $title)), ' .,');
    }

    private static function cutShort(string $text, int $length): string
    {
        $text = self::spaced(html_entity_decode(strip_tags($text)));

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 3).'...' : $text;
    }
}
