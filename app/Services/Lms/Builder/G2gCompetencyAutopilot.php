<?php

namespace App\Services\Lms\Builder;

use App\Models\auth\tbluserModel;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Competency course autopilot: for every competency of the organisation that no course develops yet, the Course Builder
 * agent team prepares ONE draft course. It never publishes (a person does that), and it is OFF until an administrator
 * switches it on.
 *
 * Real data only: the list of competencies is read from the `competency` table, "covered" means a row in
 * `course_competency_map`, and the course content is written by the same agent team the Course Builder agent uses.
 * A new competency is picked up on the next cycle (the scheduler runs this every 15 minutes), so nobody has to ask.
 *
 * Honest limits, kept in the settings so the screen can show them:
 *  - a cycle prepares at most `batch` courses (default 1): the free Gemini tier allows only ~20 calls a day per model and
 *    one course takes about 3-4 calls; when the model refuses, the cycle stops instead of hammering it;
 *  - the course is created AS the administrator who switched the autopilot on (a short-lived token, deleted afterwards);
 *  - a competency that failed is retried later, at most 3 times, then left for a person.
 */
class G2gCompetencyAutopilot
{
    private const MAX_ATTEMPTS = 3;
    private const RETRY_AFTER_MINUTES = 180;

    /**
     * @param (callable(AiRequestScope,array<string,mixed>):array<string,mixed>)|null $planner   scope, input => plan result (a test replaces it)
     * @param (callable(array<string,mixed>,AiRequestScope,string):array<string,mixed>)|null $creator  plan, scope, token => create result (a test replaces it)
     */
    public function __construct(private readonly mixed $planner = null, private readonly mixed $creator = null)
    {
    }

    /** Same rule as the other automation screens: the admin flag, or an administrator/HR role. */
    public static function mayManage(AiRequestScope $scope): bool
    {
        return $scope->isAdmin || in_array(strtolower($scope->role), ['admin', 'administrator', 'hr'], true);
    }

    // -- settings ------------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    public function settings(int $inst): array
    {
        $raw = [];
        if (Storage::disk('local')->exists($this->path($inst))) {
            $raw = (array) json_decode((string) Storage::disk('local')->get($this->path($inst)), true);
        }

        return $raw + [
            'enabled' => false, 'department_id' => null, 'batch' => 1, 'modules' => 1, 'lessons' => 2, 'questions' => 3, 'language' => '',
            'run_as' => null, 'running' => null, 'log' => [], 'attempts' => [], 'last_run' => null, 'switched_on_by' => null, 'switched_on_at' => null,
        ];
    }

    /**
     * Switches the autopilot on/off and stores its choices. Switching on needs a department that really belongs to the
     * organisation, and remembers who did it: the courses are created as that person.
     *
     * @param  array<string,mixed>  $in
     * @return array<string,mixed>
     */
    public function configure(array $in, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $s = $this->settings($inst);
        if (! self::mayManage($scope)) {
            throw new InvalidArgumentException('Only an administrator can switch the course autopilot on or off.');
        }
        foreach (['batch' => [1, 3], 'modules' => [1, 3], 'lessons' => [1, 3], 'questions' => [0, 5]] as $k => [$lo, $hi]) {
            if (isset($in[$k])) {
                $s[$k] = max($lo, min($hi, (int) $in[$k]));
            }
        }
        if (array_key_exists('language', $in)) {
            $s['language'] = trim(strip_tags((string) $in['language']));
        }
        if (array_key_exists('enabled', $in)) {
            $on = (bool) $in['enabled'];
            if ($on && ! $s['enabled']) {
                $s['run_as'] = ['user_id' => $scope->userId, 'role' => $scope->role, 'profile_id' => $scope->userProfileId, 'is_admin' => true];
                $s['switched_on_by'] = $scope->userId;
                $s['switched_on_at'] = now()->toIso8601String();
            }
            $s['enabled'] = $on;
        }
        $this->save($inst, $s);

        return $this->status($scope);
    }

    /** Institutes whose autopilot is switched on. @return array<int,int> */
    public function enabledInstitutes(): array
    {
        $out = [];
        foreach (Storage::disk('local')->files('ai/g2g_competency_autopilot') as $f) {
            $inst = (int) pathinfo($f, PATHINFO_FILENAME);
            if ($inst > 0 && ! empty($this->settings($inst)['enabled'])) {
                $out[] = $inst;
            }
        }

        return $out;
    }

    // -- what is missing -----------------------------------------------------------------------------------------------

    /** Competencies with no course yet, oldest first. @return array<int,array{id:int,name:string,description:string,code:string}> */
    public function uncovered(int $inst): array
    {
        $covered = DB::table('course_competency_map')->where('sub_institute_id', $inst)->pluck('competency_id')->map(static fn ($i) => (int) $i)->all();
        $rows = DB::table('competency')->where('sub_institute_id', $inst)->whereNull('deleted_at')
            ->whereNotIn('status', ['archived', 'retired', 'inactive', 'deprecated'])
            ->orderBy('id')->get(['id', 'name', 'description', 'code', 'competency_type', 'criticality', 'framework_id']);

        $out = [];
        foreach ($rows as $r) {
            if (! in_array((int) $r->id, $covered, true)) {
                $out[] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'description' => (string) ($r->description ?? ''), 'code' => (string) ($r->code ?? ''),
                    'type' => (string) ($r->competency_type ?? ''), 'criticality' => (string) ($r->criticality ?? ''), 'framework_id' => (int) ($r->framework_id ?? 0)];
            }
        }

        return $out;
    }

    /**
     * Everything the organisation has recorded about one competency, which is all the course is built from: its description,
     * category and criticality, its framework, the proficiency levels written for it, and the job roles that need it (with the
     * level each requires). The course's department and job role come from the role that needs it most; no one is asked.
     *
     * @param array<string,mixed> $c a row of uncovered()
     * @return array<string,mixed> ok:bool, reason?:string, department_id, department, jobrole, level, roles, framework, levels
     */
    public function contextFor(int $inst, array $c): array
    {
        $rows = DB::table('jobrole_competency_map as m')
            ->join('s_user_jobrole as j', 'j.id', '=', 'm.jobrole_id')
            ->where('m.sub_institute_id', $inst)->where('m.competency_id', $c['id'])->whereNull('j.deleted_at')
            ->orderByDesc('m.is_mandatory')->orderByDesc('m.required_proficiency')
            ->get(['j.id as jobrole_id', 'j.jobrole', 'j.department_id', 'j.department', 'm.required_proficiency', 'm.is_mandatory']);
        if ($rows->isEmpty()) {
            return ['ok' => false, 'reason' => 'No job role needs this competency yet, so it is not clear which department the course belongs to. Link a role to it, or create the course by hand.'];
        }
        $primary = null;
        foreach ($rows as $r) {
            $dept = (int) $r->department_id > 0 ? DB::table('hrms_departments')->where('id', (int) $r->department_id)->where('sub_institute_id', $inst)->whereNull('deleted_at')->first(['id', 'department']) : null;
            if ($dept !== null) {
                $primary = ['role' => $r, 'dept' => $dept];
                break;
            }
        }
        if ($primary === null) {
            return ['ok' => false, 'reason' => 'The job roles linked to this competency have no department in this organisation, so the course cannot be placed.'];
        }
        $framework = $c['framework_id'] > 0 ? (string) DB::table('s_competency_frameworks')->where('id', $c['framework_id'])->value('name') : '';
        $levels = DB::table('competency_proficiency_levels')->where('sub_institute_id', $inst)->where('competency_id', $c['id'])->orderBy('level')->get(['level', 'descriptor'])
            ->map(static fn ($l) => 'Level ' . $l->level . ': ' . trim((string) $l->descriptor))->all();

        return [
            'ok' => true, 'department_id' => (int) $primary['dept']->id, 'department' => (string) $primary['dept']->department,
            'jobrole' => (string) $primary['role']->jobrole, 'level' => max(1, min(5, (int) $primary['role']->required_proficiency)),
            'roles' => array_values(array_unique($rows->pluck('jobrole')->map(static fn ($x) => (string) $x)->all())),
            'framework' => $framework, 'levels' => $levels,
        ];
    }

    /** @return array<string,mixed> */
    public function status(AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $s = $this->settings($inst);
        $total = DB::table('competency')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotIn('status', ['archived', 'retired', 'inactive', 'deprecated'])->count();
        $missing = $this->uncovered($inst);
        $attempts = (array) $s['attempts'];
        $waiting = [];
        foreach ($missing as $m) {
            $a = $attempts[$m['id']] ?? null;
            if (($a['status'] ?? '') === 'created') {
                continue;   // listed under "created"
            }
            $ctx = $this->contextFor($inst, $m);
            $state = $a === null ? 'waiting' : (string) ($a['status'] ?? 'waiting');
            if (! $ctx['ok'] && $state === 'waiting') {
                $state = 'blocked';
            }
            $waiting[] = ['id' => $m['id'], 'name' => $m['name'], 'state' => $state, 'attempts' => (int) ($a['count'] ?? 0), 'reason' => $ctx['ok'] ? ($a['reason'] ?? null) : $ctx['reason'], 'last' => $a['at'] ?? null,
                'department' => $ctx['department'] ?? null, 'jobrole' => $ctx['jobrole'] ?? null];
        }
        $made = [];
        foreach ($attempts as $cid => $a) {
            if (($a['status'] ?? '') === 'created') {
                $made[] = ['competency_id' => (int) $cid, 'name' => (string) ($a['name'] ?? ''), 'course_id' => (int) ($a['course_id'] ?? 0), 'at' => $a['at'] ?? null];
            }
        }
        $departments = DB::table('hrms_departments')->where('sub_institute_id', $inst)->whereNull('deleted_at')->orderBy('department')->get(['id', 'department'])
            ->map(static fn ($d) => ['id' => (int) $d->id, 'label' => (string) $d->department])->all();

        // One row per competency of the organisation, whatever its state, so the screen can show the whole picture.
        $mapped = DB::table('course_competency_map')->where('sub_institute_id', $inst)->selectRaw('competency_id, min(course_id) as course_id')->groupBy('competency_id')->pluck('course_id', 'competency_id')->all();
        $all = DB::table('competency')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotIn('status', ['archived', 'retired', 'inactive', 'deprecated'])->orderBy('id')->get(['id', 'name', 'created_at']);
        $waitingBy = [];
        foreach ($waiting as $w) {
            $waitingBy[$w['id']] = $w;
        }
        $running = $this->liveRunning($s);
        $rank = ['generating' => 0, 'waiting' => 1, 'failed' => 2, 'partial' => 3, 'blocked' => 3, 'autopilot' => 4, 'existing' => 5];
        $items = [];
        foreach ($all as $r) {
            $id = (int) $r->id;
            $isNew = $r->created_at !== null && now()->diffInHours(\Illuminate\Support\Carbon::parse($r->created_at)) < 24;
            if (isset($mapped[$id])) {
                $by = (($attempts[$id]['status'] ?? '') === 'created') ? 'autopilot' : 'existing';
                $items[] = ['id' => $id, 'name' => (string) $r->name, 'state' => $by, 'course_id' => (int) $mapped[$id], 'new' => $isNew, 'department' => null, 'jobrole' => null, 'reason' => null];
                continue;
            }
            if (($attempts[$id]['status'] ?? '') === 'created' && (int) ($attempts[$id]['course_id'] ?? 0) > 0) {
                // made by the autopilot; the competency map row is simply not visible yet
                $items[] = ['id' => $id, 'name' => (string) $r->name, 'state' => 'autopilot', 'course_id' => (int) $attempts[$id]['course_id'], 'new' => $isNew, 'department' => null, 'jobrole' => null, 'reason' => null];
                continue;
            }
            $w = $waitingBy[$id] ?? ['state' => 'waiting', 'department' => null, 'jobrole' => null, 'reason' => null];
            $state = ($running !== null && (int) ($running['competency_id'] ?? 0) === $id) ? 'generating' : $w['state'];
            $items[] = ['id' => $id, 'name' => (string) $r->name, 'state' => $state, 'course_id' => null, 'new' => $isNew, 'department' => $w['department'], 'jobrole' => $w['jobrole'], 'reason' => $w['reason']];
        }
        usort($items, static fn ($a, $b) => [$rank[$a['state']] ?? 9, $a['id']] <=> [$rank[$b['state']] ?? 9, $b['id']]);
        $withCourse = count(array_filter($items, static fn ($i) => $i['course_id'] !== null));
        // Every competency that has a course, ready to open and publish; the rest stay in the "still to be made" list.
        $ids = array_values(array_unique(array_filter(array_map(static fn ($i) => $i['course_id'], $items))));
        try {
            $rowsT = $ids === [] ? collect() : DB::table('sub_std_map')->where('sub_institute_id', $inst)->whereIn('id', $ids)->get(['id', 'display_name', 'status']);
            $titles = $rowsT->pluck('display_name', 'id')->all();
            $published = $rowsT->filter(static fn ($r) => (string) $r->status !== '0')->pluck('id')->map(static fn ($i) => (int) $i)->all();
        } catch (Throwable) {
            $titles = [];
            $published = [];
        }
        // One row per course (a course can develop several competencies), the primary-first competency names beside it.
        $byCourse = [];
        foreach ($items as $i) {
            if ($i['course_id'] === null) {
                continue;
            }
            $cid = (int) $i['course_id'];
            $byCourse[$cid] ??= ['course_id' => $cid, 'title' => (string) ($titles[$cid] ?? ''), 'competencies' => [], 'by' => 'existing', 'published' => in_array($cid, $published, true)];
            $byCourse[$cid]['competencies'][] = $i['name'];
            if ($i['state'] === 'autopilot') {
                $byCourse[$cid]['by'] = 'autopilot';
            }
        }
        $made = array_values($byCourse);
        usort($made, static fn ($x, $y) => [$x['by'] === 'autopilot' ? 0 : 1, -$x['course_id']] <=> [$y['by'] === 'autopilot' ? 0 : 1, -$y['course_id']]);

        $next = now()->copy()->startOfHour()->addMinutes(15 * ((int) floor(now()->minute / 15) + 1));
        $lastCheck = $s['last_run']['at'] ?? null;
        $schedulerOk = $s['enabled'] ? ($lastCheck !== null && now()->diffInMinutes(\Illuminate\Support\Carbon::parse($lastCheck)) <= 20) : null;
        $flow = [
            'waiting' => count(array_filter($items, static fn ($i) => $i['state'] === 'waiting')),
            'making' => $running !== null ? 1 : 0,
            'ready' => count(array_filter($made, static fn ($m) => $m['by'] === 'autopilot' && ! $m['published'])),
            'published' => count(array_filter($made, static fn ($m) => $m['by'] === 'autopilot' && $m['published'])),
            'needs_person' => count(array_filter($items, static fn ($i) => in_array($i['state'], ['blocked', 'partial', 'failed'], true))),
        ];

        return [
            'flow' => $flow, 'log' => array_reverse((array) ($s['log'] ?? [])),
            'next_check' => $s['enabled'] ? ['at' => $next->toIso8601String(), 'seconds' => (int) now()->diffInSeconds($next)] : null,
            'scheduler_ok' => $schedulerOk, 'last_check' => $lastCheck,
            'items' => $items, 'progress' => ['with_course' => $withCourse, 'total' => count($items), 'percent' => count($items) > 0 ? (int) round($withCourse * 100 / count($items)) : 100],
            'enabled' => (bool) $s['enabled'], 'department_id' => $s['department_id'], 'batch' => $s['batch'], 'modules' => $s['modules'], 'lessons' => $s['lessons'],
            'questions' => $s['questions'], 'language' => $s['language'], 'switched_on_at' => $s['switched_on_at'], 'last_run' => $s['last_run'],
            'running' => $this->liveRunning($s), 'competencies' => $total, 'without_course' => count($missing),
            'counts' => ['pending' => count(array_filter($waiting, static fn ($w) => $w['state'] === 'waiting')), 'failed' => count(array_filter($waiting, static fn ($w) => $w['state'] === 'failed')),
                'needs_person' => count(array_filter($waiting, static fn ($w) => in_array($w['state'], ['partial', 'blocked'], true))), 'created' => count(array_filter($attempts, static fn ($a) => ($a['status'] ?? '') === 'created'))], 'waiting' => $waiting, 'created' => $made, 'departments' => $departments,
            'schedule' => 'Checked every 15 minutes while the Laravel scheduler is running on the server. "Run now" works without it.',
        ];
    }

    // -- the cycle -----------------------------------------------------------------------------------------------------

    /**
     * One cycle: up to `batch` competencies without a course get a draft course. @return array<string,mixed>
     */
    public function runOnce(int $inst, bool $force = false, ?AiRequestScope $actor = null): array
    {
        $s = $this->settings($inst);
        if ($force && $actor !== null) {
            // "Run now" by an administrator: the courses are created as that person.
            $s['run_as'] = ['user_id' => $actor->userId, 'role' => $actor->role, 'profile_id' => $actor->userProfileId, 'is_admin' => true];
        }
        $why = $this->cannotRun($inst, $s, $force);
        if ($why !== null) {
            return ['ran' => false, 'reason' => $why, 'created' => []];
        }
        $user = $this->creator === null ? tbluserModel::find((int) $s['run_as']['user_id']) : null;
        $ra = $s['run_as'];
        $scope = new AiRequestScope((int) $ra['user_id'], (string) ($ra['role'] ?? 'administrator'), $inst, [$inst], isset($ra['profile_id']) ? (int) $ra['profile_id'] : null, null, true, false);

        $created = [];
        $stopped = null;
        $todo = [];
        foreach ($this->uncovered($inst) as $c) {
            if ($this->due($s['attempts'][$c['id']] ?? null)) {
                $c['ctx'] = $this->contextFor($inst, $c);
                if ($c['ctx']['ok']) {
                    $todo[] = $c;   // a competency whose department cannot be told is left for a person, and shown as such
                }
            }
            if (count($todo) >= (int) $s['batch']) {
                break;
            }
        }

        $token = null;
        $tokenModel = null;
        try {
            foreach ($todo as $i => $c) {
                $this->note($s, 'started', "Started the course for \"{$c['name']}\" (" . ($c['ctx']['department'] ?? '') . ' · ' . ($c['ctx']['jobrole'] ?? '') . ')');
                $s['running'] = ['competency_id' => $c['id'], 'competency' => $c['name'], 'step' => 'Designing the course with the AI team', 'position' => $i + 1, 'of' => count($todo), 'started_at' => now()->toIso8601String()];
                $this->save($inst, $s);
                $a = $s['attempts'][$c['id']] ?? ['count' => 0];
                $a['count'] = (int) ($a['count'] ?? 0) + 1;
                $a['name'] = $c['name'];
                $a['at'] = now()->toIso8601String();
                try {
                    $plan = $this->plan($scope, $c, $s);
                    $s['running']['step'] = 'Creating the draft course in the LMS';
                    $this->save($inst, $s);
                    if ($token === null) {
                        if ($this->creator === null) {
                            $newToken = $user->createToken('competency-autopilot', ['*'], now()->addMinutes(30));
                            $token = $newToken->plainTextToken;
                            $tokenModel = $newToken->accessToken;
                        } else {
                            $token = 'test';
                        }
                    }
                    $r = $this->creator !== null ? (array) ($this->creator)($plan, $scope, $token) : app(G2gCourseBuilderAgent::class)->create($plan, $scope, $token);
                    if (($r['status'] ?? '') !== 'created') {
                        if ((int) ($r['course_id'] ?? 0) > 0) {
                            // The draft course exists but a later step stopped: keep it, do not make a second one; a person finishes it.
                            $a['status'] = 'partial';
                            $a['course_id'] = (int) $r['course_id'];
                            $a['reason'] = mb_substr((string) ($r['message'] ?? ''), 0, 300);
                            $s['attempts'][$c['id']] = $a;
                            $this->note($s, 'partial', "Course #{$a['course_id']} for \"{$c['name']}\" was started but needs a person: " . $a['reason'], (int) $a['course_id']);
                            $stopped = "Course #{$a['course_id']} for \"{$c['name']}\" was started but needs a person: " . $a['reason'];
                            break;
                        }
                        throw new \RuntimeException((string) ($r['message'] ?? 'the course could not be created'));
                    }
                    $a['status'] = 'created';
                    $a['course_id'] = (int) $r['course_id'];
                    $a['reason'] = null;
                    $created[] = ['competency' => $c['name'], 'course_id' => (int) $r['course_id'], 'title' => (string) ($plan['title'] ?? '')];
                    $this->note($s, 'created', "Course #{$r['course_id']} \"" . ($plan['title'] ?? '') . "\" is ready for you to review and publish (for \"{$c['name']}\")", (int) $r['course_id']);
                    $s['attempts'][$c['id']] = $a;
                } catch (Throwable $e) {
                    $a['status'] = 'failed';
                    $a['reason'] = mb_substr($e->getMessage(), 0, 300);
                    if (preg_match('/429|quota|rate.?limit|limit|timed? ?out|timeout|503|unavailable|overloaded/i', $e->getMessage()) === 1) {
                        $a['count'] = max(0, (int) $a['count'] - 1);   // the model's daily allowance ran out: not this competency's fault, so it keeps its attempts
                    }
                    $s['attempts'][$c['id']] = $a;
                    $this->note($s, 'failed', "Could not make the course for \"{$c['name']}\": " . $a['reason']);
                    $stopped = "Stopped at \"{$c['name']}\": " . $a['reason'];
                    break;   // the model or the LMS refused; do not hammer it with the rest of the batch
                }
            }
        } finally {
            if ($tokenModel !== null) {
                $tokenModel->delete();   // the token lived only for this cycle
            }
        }

        $s['running'] = null;
        $s['last_run'] = ['at' => now()->toIso8601String(), 'created' => count($created), 'stopped' => $stopped, 'looked_at' => count($todo), 'courses' => $created];
        $this->save($inst, $s);

        return ['ran' => true, 'created' => $created, 'stopped' => $stopped, 'looked_at' => count($todo), 'without_course_left' => count($this->uncovered($inst))];
    }

    /** One line in the activity log (newest last, 40 kept). @param array<string,mixed> $s */
    private function note(array &$s, string $type, string $text, ?int $courseId = null): void
    {
        $s['log'] = array_slice(array_merge((array) ($s['log'] ?? []), [['at' => now()->toIso8601String(), 'type' => $type, 'text' => $text, 'course_id' => $courseId]]), -40);
    }

    /** The cycle that is running right now, unless it is stale (a crashed process). @param array<string,mixed> $s @return array<string,mixed>|null */
    private function liveRunning(array $s): ?array
    {
        $r = $s['running'] ?? null;
        if (! is_array($r) || empty($r['started_at']) || now()->diffInMinutes(\Illuminate\Support\Carbon::parse($r['started_at'])) >= 10) {
            return null;
        }

        return $r + ['seconds' => (int) now()->diffInSeconds(\Illuminate\Support\Carbon::parse($r['started_at']))];
    }

    /** Why a cycle cannot start, or null. @param array<string,mixed> $s */
    public function cannotRun(int $inst, array $s, bool $force): ?string
    {
        if (! $s['enabled'] && ! $force) {
            return 'The autopilot is off for this organisation.';
        }
        if (empty($s['run_as']['user_id'])) {
            return 'No administrator to act as. Press "Yes, switch it on" or "Run one cycle now" from the screen.';
        }
        if ($this->creator === null && tbluserModel::find((int) $s['run_as']['user_id']) === null) {
            return 'The administrator who switched it on no longer exists. Switch it on again.';
        }
        $r = $s['running'] ?? null;
        if (is_array($r) && ! empty($r['started_at']) && now()->diffInMinutes(\Illuminate\Support\Carbon::parse($r['started_at'])) < 10) {
            return 'A cycle is already running (' . ($r['competency'] ?? '') . '). Wait for it to finish.';
        }

        return null;
    }

    /**
     * Starts a cycle in a separate process so the screen can show live progress instead of waiting on one long request.
     * Falls back to running here when no PHP command-line binary can be found.
     *
     * @return array<string,mixed>
     */
    public function start(int $inst, AiRequestScope $actor): array
    {
        $s = $this->settings($inst);
        $s['run_as'] = ['user_id' => $actor->userId, 'role' => $actor->role, 'profile_id' => $actor->userProfileId, 'is_admin' => true];
        $why = $this->cannotRun($inst, $s, true);
        if ($why !== null) {
            return ['started' => false, 'reason' => $why];
        }
        $this->save($inst, $s);
        $php = PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        if (! is_file($php) || $this->creator !== null) {
            $r = $this->runOnce($inst, true, $actor);

            return ['started' => false, 'ran_here' => true] + $r;
        }
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg(base_path('artisan')) . ' ai:competency-course-autopilot --institute=' . $inst . ' --force';
        if (PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start /B "" ' . $cmd . ' > NUL 2>&1', 'r'));
        } else {
            exec($cmd . ' > /dev/null 2>&1 &');
        }

        return ['started' => true];
    }

    /** @param array<string,mixed>|null $a */
    private function due(?array $a): bool
    {
        if ($a === null) {
            return true;
        }
        if (in_array($a['status'] ?? '', ['created', 'partial'], true)) {
            return false;
        }
        if ((int) ($a['count'] ?? 0) >= self::MAX_ATTEMPTS) {
            return false;
        }

        return empty($a['at']) || now()->diffInMinutes(\Illuminate\Support\Carbon::parse($a['at'])) >= self::RETRY_AFTER_MINUTES;
    }

    /**
     * The plan for one competency, built from what the organisation wrote about it. The competency itself is always the
     * course's primary mapped competency (the model may add others, but only real ones).
     *
     * @param array{id:int,name:string,description:string,code:string} $c
     * @param array<string,mixed> $s
     * @return array<string,mixed>
     */
    private function plan(AiRequestScope $scope, array $c, array $s): array
    {
        $x = (array) ($c['ctx'] ?? []);
        $lines = ["Create a course that develops the competency \"{$c['name']}\"."];
        foreach ([
            'What the organisation says it means' => $c['description'], 'Competency type' => $c['type'], 'Criticality' => $c['criticality'], 'Framework' => (string) ($x['framework'] ?? ''),
            'Job role it is for' => (string) ($x['jobrole'] ?? '') . (isset($x['level']) ? " (the role needs proficiency level {$x['level']} of 5)" : ''),
            'Other roles that need it' => implode(', ', array_slice(array_diff((array) ($x['roles'] ?? []), [(string) ($x['jobrole'] ?? '')]), 0, 5)),
            'Written proficiency levels' => implode(' | ', (array) ($x['levels'] ?? [])),
        ] as $label => $value) {
            if (trim((string) $value) !== '') {
                $lines[] = "{$label}: " . trim((string) $value);
            }
        }
        $in = [
            'requirement' => implode("\n", $lines), 'department_id' => (int) ($x['department_id'] ?? 0), 'jobrole' => (string) ($x['jobrole'] ?? ''),
            'modules' => (int) $s['modules'], 'lessons' => (int) $s['lessons'], 'questions' => (int) $s['questions'], 'language' => (string) $s['language'],
        ];
        $r = $this->planner !== null ? (array) ($this->planner)($scope, $in) : app(G2gCourseBuilderAgent::class)->plan($in, $scope);
        if (($r['status'] ?? '') !== 'plan') {
            throw new \RuntimeException((string) ($r['message'] ?? 'the course could not be planned'));
        }
        $plan = (array) $r['plan'];
        $others = array_values(array_filter((array) ($plan['competencies'] ?? []), static fn ($x) => (int) ($x['id'] ?? 0) !== $c['id']));
        $plan['competencies'] = array_merge([['id' => $c['id'], 'name' => $c['name'], 'proficiency_level' => (int) ($x['level'] ?? 3), 'is_primary' => true]], array_map(static fn ($x) => ['is_primary' => false] + $x, array_slice($others, 0, 2)));

        return $plan;
    }

    private function path(int $inst): string
    {
        return "ai/g2g_competency_autopilot/{$inst}.json";
    }

    /** @param array<string,mixed> $s */
    private function save(int $inst, array $s): void
    {
        Storage::disk('local')->put($this->path($inst), json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
}
