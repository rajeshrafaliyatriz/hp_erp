<?php

namespace App\Services\Lms\Builder;

use App\Models\auth\tbluserModel;
use App\Services\Ai\AiRequestScope;
use App\Services\Lms\Builder\CourseSources\CompetencySource;
use App\Services\Lms\Builder\CourseSources\CourseSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Course autopilot: for every item of ONE module (a "source": competencies, skills, ...) that no course covers yet, the Course
 * Builder agent team prepares ONE draft course, one item after another. It never publishes (a person does that), and it is OFF
 * until an administrator switches it on.
 *
 * The class keeps its old name because the competency autopilot was first; with no source given it IS that autopilot, with the
 * same settings file and the same behaviour. Another source only changes WHERE the items come from (see CourseSources/).
 *
 * Real data only: the items are read from the module's own table, and the course content is written by the same agent team the
 * Course Builder agent uses. A new item is picked up on the next cycle (the scheduler runs this every 5 minutes), so nobody has to ask.
 *
 * A "job" is one requirement somebody gave (their own words plus the filters the engine understood from it: a department, a
 * category ...). The competency autopilot works on every competency when it has no job (as it always did); every other source
 * works ONLY on what a job asks for, so a requirement can never start thousands of courses nobody asked for.
 *
 * Honest limits, kept in the settings so the screen can show them:
 *  - a cycle prepares at most `batch` courses (default 1): the free Gemini tier allows only ~20 calls a day per model and
 *    one course takes about 3-4 calls; when the model refuses, the cycle stops instead of hammering it;
 *  - the course is created AS the administrator who switched the autopilot on (a short-lived token, deleted afterwards);
 *  - an item that failed is retried later, at most 3 times, then left for a person.
 */
class G2gCompetencyAutopilot
{
    /** Errors that say the AI provider itself is out of allowance, balance or reach: every other competency would fail the same way, and none of them is to blame. */
    private const PROVIDER_PROBLEM = '/\\b(?:429|503|402|401|403)\\b|quota|rate.?limit|limit|timed? ?out|timeout|unavailable|overloaded|insufficient|balance|billing|credit|api.?key|permission denied|refused the request/i';

    private const MAX_ATTEMPTS = 3;
    private const RETRY_AFTER_MINUTES = 180;
    private const MAX_JOBS = 12;
    private const LIST_CAP = 300;

    private readonly CourseSource $source;

    /**
     * @param (callable(AiRequestScope,array<string,mixed>):array<string,mixed>)|null $planner   scope, input => plan result (a test replaces it)
     * @param (callable(array<string,mixed>,AiRequestScope,string):array<string,mixed>)|null $creator  plan, scope, token => create result (a test replaces it)
     */
    public function __construct(private readonly mixed $planner = null, private readonly mixed $creator = null, ?CourseSource $source = null)
    {
        $this->source = $source ?? new CompetencySource();
    }

    public function source(): CourseSource
    {
        return $this->source;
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
            'run_as' => null, 'running' => null, 'log' => [], 'attempts' => [], 'last_run' => null, 'switched_on_by' => null, 'switched_on_at' => null, 'jobs' => [],
        ];
    }

    /**
     * Switches the autopilot on/off and stores its choices. Switching on needs a department that really belongs to the
     * organisation, and remembers who did it: the courses are created as that person.
     *
     * `job` adds a requirement ({requirement, filters, language}); `remove_job` takes one away by its id. Both are administrator-only,
     * like switching on, because they decide which courses get made.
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
        if (isset($in['job']) && is_array($in['job'])) {
            $s['jobs'] = $this->withJob((array) $s['jobs'], $inst, $in['job'], $scope);
        }
        if (isset($in['remove_job'])) {
            $s['jobs'] = array_values(array_filter((array) $s['jobs'], static fn ($j) => (string) ($j['id'] ?? '') !== (string) $in['remove_job']));
        }
        if (! empty($in['retry_failed'])) {
            // After the cause was fixed (a topped-up balance, a new key): give every failed item its turn again at once.
            foreach ((array) $s['attempts'] as $id => $a) {
                if (($a['status'] ?? '') === 'failed') {
                    unset($s['attempts'][$id]);
                }
            }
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

    /**
     * Adds one requirement. Every filter is checked against the organisation's real values: an unknown one is refused, never
     * dropped, because dropping it would widen the work to more courses than the person asked for.
     *
     * @param array<int,array<string,mixed>> $jobs
     * @param array<string,mixed> $job
     * @return array<int,array<string,mixed>>
     */
    private function withJob(array $jobs, int $inst, array $job, AiRequestScope $scope): array
    {
        $options = $this->source->filterOptions($inst);
        $filters = [];
        foreach ((array) ($job['filters'] ?? []) as $k => $v) {
            $k = (string) $k;
            $v = (string) $v;
            if ($v === '') {
                continue;
            }
            $ok = isset($options[$k]) && in_array($v, array_map(static fn ($o) => (string) $o['id'], $options[$k]['options']), true);
            if (! $ok) {
                throw new InvalidArgumentException("'{$v}' is not a value this organisation has for \"{$k}\" in the {$this->source->label()}.");
            }
            $filters[$k] = $v;
        }
        ksort($filters);
        $requirement = mb_substr(trim(strip_tags((string) ($job['requirement'] ?? ''))), 0, 600);
        $language = trim(strip_tags((string) ($job['language'] ?? '')));
        $allowed = (array) config('lms.languages', []);
        if ($language !== '' && $allowed !== [] && ! in_array($language, $allowed, true)) {
            $language = '';   // not a language the Course Builder offers: the course falls back to the language of the request
        }
        foreach ($jobs as $j) {
            if (($j['filters'] ?? []) == $filters) {
                return $jobs;   // the same scope again: it is already being done, no second job
            }
        }
        if (count($jobs) >= self::MAX_JOBS) {
            throw new InvalidArgumentException('There are already ' . self::MAX_JOBS . ' requirements for the ' . $this->source->label() . '. Remove one first.');
        }
        $jobs[] = ['id' => substr(md5($requirement . json_encode($filters) . microtime(true)), 0, 8), 'requirement' => $requirement, 'filters' => $filters, 'language' => $language,
            'by' => $scope->userId, 'at' => now()->toIso8601String()];

        return $jobs;
    }

    /** Institutes whose autopilot is switched on. @return array<int,int> */
    public function enabledInstitutes(): array
    {
        $out = [];
        foreach (Storage::disk('local')->files($this->dir()) as $f) {
            $inst = (int) pathinfo($f, PATHINFO_FILENAME);
            if ($inst > 0 && ! empty($this->settings($inst)['enabled'])) {
                $out[] = $inst;
            }
        }

        return $out;
    }

    // -- what is missing -----------------------------------------------------------------------------------------------

    /**
     * Items with no course yet that somebody asked for, oldest first. Coverage is read from the LMS when the module has a map to
     * courses (competencies); otherwise it is what this automation itself made (skills).
     *
     * @return array<int,array<string,mixed>>
     */
    public function uncovered(int $inst): array
    {
        return $this->uncoveredIn($inst, $this->settings($inst));
    }

    /** @param array<string,mixed> $s @return array<int,array<string,mixed>> */
    private function uncoveredIn(int $inst, array $s): array
    {
        $covered = $this->coverage($inst, $s);
        $out = [];
        foreach ($this->source->items($inst) as $i) {
            if (! isset($covered[$i['id']]) && $this->inScope($i, $s)) {
                $out[] = $i;
            }
        }

        return $out;
    }

    /** Item id => course id for everything that already has a course. @param array<string,mixed> $s @return array<int,int> */
    private function coverage(int $inst, array $s): array
    {
        $map = $this->source->courseMap($inst);
        if (! $this->source->mapsAsCompetency()) {
            // the LMS keeps no link from a course to this kind of item, so what this automation made is the only record there is
            foreach ((array) ($s['attempts'] ?? []) as $id => $a) {
                if (in_array($a['status'] ?? '', ['created', 'partial'], true) && (int) ($a['course_id'] ?? 0) > 0) {
                    $map[(int) $id] = (int) $a['course_id'];
                }
            }
        }

        return $map;
    }

    /** Whether somebody asked for this item. @param array<string,mixed> $item @param array<string,mixed> $s */
    private function inScope(array $item, array $s): bool
    {
        $jobs = (array) ($s['jobs'] ?? []);
        if ($jobs === []) {
            return ! $this->requiresJob();
        }

        return $this->jobFor($item, $s) !== null;
    }

    /** The first requirement that covers the item. @param array<string,mixed> $item @param array<string,mixed> $s @return array<string,mixed>|null */
    private function jobFor(array $item, array $s): ?array
    {
        foreach ((array) ($s['jobs'] ?? []) as $j) {
            if ($this->source->matches($item, (array) ($j['filters'] ?? []))) {
                return (array) $j;
            }
        }

        return null;
    }

    /**
     * What a requirement with these filters would cover, from the real data: how many items, how many already have a course, and which
     * come first. Reads only; nothing is stored.
     *
     * @param array<string,string> $filters
     * @return array{total:int,done:int,todo:int,sample:array<int,string>}
     */
    public function preview(int $inst, array $filters): array
    {
        $s = $this->settings($inst);
        $covered = $this->coverage($inst, $s);
        $total = 0;
        $done = 0;
        $sample = [];
        foreach ($this->source->items($inst) as $i) {
            if (! $this->source->matches($i, $filters)) {
                continue;
            }
            $total++;
            if (isset($covered[$i['id']])) {
                $done++;
            } elseif (count($sample) < 6) {
                $sample[] = $i['name'];
            }
        }

        return ['total' => $total, 'done' => $done, 'todo' => $total - $done, 'sample' => $sample];
    }

    /** Only the competency autopilot may work without a requirement (it always did); every other source waits to be asked. */
    private function requiresJob(): bool
    {
        return $this->source->key() !== 'competency';
    }

    /**
     * Everything the organisation has recorded about one item, which is all the course is built from. The course's department
     * and job role come from the data itself; no one is asked.
     *
     * @param array<string,mixed> $c a row of items()
     * @return array<string,mixed> ok:bool, reason?:string, department_id, department, jobrole, level, roles, framework, levels
     */
    public function contextFor(int $inst, array $c): array
    {
        return $this->source->context($inst, $c);
    }

    /** @return array<string,mixed> */
    public function status(AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $s = $this->settings($inst);
        $noun = $this->source->noun();
        $everyItem = $this->source->items($inst);
        $covered = $this->coverage($inst, $s);
        $scoped = array_values(array_filter($everyItem, fn ($i) => $this->inScope($i, $s)));
        $total = count($scoped);
        $missing = $this->uncoveredIn($inst, $s);
        $attempts = (array) $s['attempts'];
        $waiting = [];
        // Working out where a course belongs costs a few queries per item; a big list (hundreds of skills) shows the first ones only.
        $budget = $this->source->mapsAsCompetency() ? PHP_INT_MAX : 40;
        foreach ($missing as $m) {
            $a = $attempts[$m['id']] ?? null;
            if (($a['status'] ?? '') === 'created') {
                continue;   // listed under "created"
            }
            $ctx = $budget-- > 0 ? $this->contextFor($inst, $m) : ['ok' => true, 'unchecked' => true];
            $state = $a === null ? 'waiting' : (string) ($a['status'] ?? 'waiting');
            if (! $ctx['ok'] && $state === 'waiting') {
                $state = 'blocked';
            }
            $waiting[] = ['id' => $m['id'], 'name' => $m['name'], 'state' => $state, 'attempts' => (int) ($a['count'] ?? 0), 'reason' => $ctx['ok'] ? ($a['reason'] ?? null) : $ctx['reason'], 'last' => $a['at'] ?? null,
                'department' => $ctx['department'] ?? null, 'jobrole' => $ctx['jobrole'] ?? null];
        }
        $departments = DB::table('hrms_departments')->where('sub_institute_id', $inst)->whereNull('deleted_at')->orderBy('department')->get(['id', 'department'])
            ->map(static fn ($d) => ['id' => (int) $d->id, 'label' => (string) $d->department])->all();

        // One row per item of the organisation that somebody asked for, whatever its state, so the screen can show the whole picture.
        $waitingBy = [];
        foreach ($waiting as $w) {
            $waitingBy[$w['id']] = $w;
        }
        $running = $this->liveRunning($s);
        $rank = ['generating' => 0, 'waiting' => 1, 'failed' => 2, 'partial' => 3, 'blocked' => 3, 'autopilot' => 4, 'existing' => 5];
        $items = [];
        foreach ($scoped as $r) {
            $id = (int) $r['id'];
            $isNew = $r['created_at'] !== null && \Illuminate\Support\Carbon::parse($r['created_at'])->diffInHours(now()) < 24;
            $madeByMe = ($attempts[$id]['status'] ?? '') === 'created' && (int) ($attempts[$id]['course_id'] ?? 0) > 0;
            if ($madeByMe) {
                // made by the autopilot; the LMS's own map row may simply not be visible yet
                $items[] = ['id' => $id, 'name' => $r['name'], 'state' => 'autopilot', 'course_id' => (int) $attempts[$id]['course_id'], 'new' => $isNew, 'department' => null, 'jobrole' => null, 'reason' => null];
                continue;
            }
            if (isset($covered[$id])) {
                $items[] = ['id' => $id, 'name' => $r['name'], 'state' => 'existing', 'course_id' => (int) $covered[$id], 'new' => $isNew, 'department' => null, 'jobrole' => null, 'reason' => null];
                continue;
            }
            $w = $waitingBy[$id] ?? ['state' => 'waiting', 'department' => null, 'jobrole' => null, 'reason' => null];
            $state = ($running !== null && (int) ($running['competency_id'] ?? 0) === $id) ? 'generating' : $w['state'];
            $items[] = ['id' => $id, 'name' => $r['name'], 'state' => $state, 'course_id' => null, 'new' => $isNew, 'department' => $w['department'], 'jobrole' => $w['jobrole'], 'reason' => $w['reason']];
        }
        usort($items, static fn ($a, $b) => [$rank[$a['state']] ?? 9, $a['id']] <=> [$rank[$b['state']] ?? 9, $b['id']]);
        $withCourse = count(array_filter($items, static fn ($i) => $i['course_id'] !== null));
        // Every item that has a course, ready to open and publish; the rest stay in the "still to be made" list.
        $ids = array_values(array_unique(array_filter(array_map(static fn ($i) => $i['course_id'], $items))));
        try {
            $rowsT = $ids === [] ? collect() : DB::table('sub_std_map')->where('sub_institute_id', $inst)->whereIn('id', $ids)->get(['id', 'display_name', 'status']);
            $titles = $rowsT->pluck('display_name', 'id')->all();
            $published = $rowsT->filter(static fn ($r) => (string) $r->status !== '0')->pluck('id')->map(static fn ($i) => (int) $i)->all();
        } catch (Throwable) {
            $titles = [];
            $published = [];
        }
        // One row per course (a course can develop several items), the primary-first names beside it.
        $byCourse = [];
        foreach ($items as $i) {
            if ($i['course_id'] === null) {
                continue;
            }
            $cid = (int) $i['course_id'];
            $byCourse[$cid] ??= ['course_id' => $cid, 'title' => (string) ($titles[$cid] ?? ''), 'competencies' => [], 'by' => 'existing', 'published' => in_array($cid, $published, true)];
            $byCourse[$cid]['competencies'][] = $i['name'];
            $byCourse[$cid]['coverage'] ??= $attempts[$i['id']]['coverage'] ?? null;
            if ($i['state'] === 'autopilot') {
                $byCourse[$cid]['by'] = 'autopilot';
            }
        }
        $made = array_values($byCourse);
        usort($made, static fn ($x, $y) => [$x['by'] === 'autopilot' ? 0 : 1, -$x['course_id']] <=> [$y['by'] === 'autopilot' ? 0 : 1, -$y['course_id']]);

        $next = now()->copy()->startOfHour()->addMinutes(5 * ((int) floor(now()->minute / 5) + 1));
        $lastCheck = $s['last_run']['at'] ?? null;
        // With no requirement there is nothing to check: saying "a check is due" would hide that the autopilot is waiting for a person.
        $needsRequirement = $this->requiresJob() && (array) $s['jobs'] === [];
        $working = $s['enabled'] && ! $needsRequirement;
        $schedulerOk = $working ? ($lastCheck !== null && \Illuminate\Support\Carbon::parse($lastCheck)->diffInMinutes(now()) <= 12) : null;
        $flow = [
            'waiting' => count(array_filter($items, static fn ($i) => $i['state'] === 'waiting')),
            'making' => $running !== null ? 1 : 0,
            'ready' => count(array_filter($made, static fn ($m) => $m['by'] === 'autopilot' && ! $m['published'])),
            'published' => count(array_filter($made, static fn ($m) => $m['by'] === 'autopilot' && $m['published'])),
            'needs_person' => count(array_filter($items, static fn ($i) => in_array($i['state'], ['blocked', 'partial', 'failed'], true))),
        ];
        $itemsTotal = count($items);

        return [
            'source' => $this->source->key(), 'source_label' => $this->source->label(), 'noun' => $noun, 'source_note' => $this->source->describe(),
            'jobs' => $this->jobsView($inst, $s, $everyItem, $covered, $attempts),
            'needs_requirement' => $needsRequirement,
            'filter_options' => $this->optionsWithCounts($inst, $everyItem, $covered),
            'uncovered_all' => count(array_filter($everyItem, static fn ($i) => ! isset($covered[$i['id']]))),
            'work_report' => $this->workReport($items, $attempts),
            'flow' => $flow, 'log' => array_reverse((array) ($s['log'] ?? [])),
            'next_check' => $working ? ['at' => $next->toIso8601String(), 'seconds' => (int) now()->diffInSeconds($next)] : null,
            'scheduler_ok' => $schedulerOk, 'last_check' => $lastCheck,
            'items' => array_slice($items, 0, self::LIST_CAP), 'items_total' => $itemsTotal,
            'progress' => ['with_course' => $withCourse, 'total' => $itemsTotal, 'percent' => $itemsTotal > 0 ? (int) round($withCourse * 100 / $itemsTotal) : 100],
            'enabled' => (bool) $s['enabled'], 'department_id' => $s['department_id'], 'batch' => $s['batch'], 'modules' => $s['modules'], 'lessons' => $s['lessons'],
            'questions' => $s['questions'], 'language' => $s['language'], 'switched_on_at' => $s['switched_on_at'], 'last_run' => $s['last_run'],
            'running' => $this->liveRunning($s), 'competencies' => $total, 'without_course' => count($missing),
            'counts' => ['pending' => count(array_filter($waiting, static fn ($w) => $w['state'] === 'waiting')), 'failed' => count(array_filter($waiting, static fn ($w) => $w['state'] === 'failed')),
                'needs_person' => count(array_filter($waiting, static fn ($w) => in_array($w['state'], ['partial', 'blocked'], true))), 'created' => count(array_filter($attempts, static fn ($a) => ($a['status'] ?? '') === 'created'))], 'waiting' => array_slice($waiting, 0, self::LIST_CAP), 'created' => $made, 'departments' => $departments,
            'schedule' => 'Checked every 5 minutes while the Laravel scheduler is running on the server. "Run now" works without it.',
        ];
    }

    /**
     * The filters a requirement can use, each value with how many courses choosing it would mean, so a person sees the size of
     * the work before saying yes.
     *
     * @param array<int,array<string,mixed>> $everyItem
     * @param array<int,int> $covered
     * @return array<string,array<string,mixed>>
     */
    private function optionsWithCounts(int $inst, array $everyItem, array $covered): array
    {
        $open = array_filter($everyItem, static fn ($i) => ! isset($covered[$i['id']]));
        $out = [];
        foreach ($this->source->filterOptions($inst) as $key => $f) {
            $options = [];
            foreach (array_slice($f['options'], 0, 300) as $o) {
                $options[] = $o + ['todo' => count(array_filter($open, fn ($i) => $this->source->matches($i, [$key => (string) $o['id']])))];
            }
            $out[$key] = ['label' => $f['label'], 'options' => $options];
        }

        return $out;
    }

    /**
     * What was done and what could not be, in plain figures: items with a course made by the autopilot, items that could not be
     * done (with the reason), and - for items that have tasks - how many tasks the written courses cover.
     *
     * @param array<int,array<string,mixed>> $items
     * @param array<int|string,mixed> $attempts
     * @return array<string,mixed>
     */
    private function workReport(array $items, array $attempts): array
    {
        $done = 0;
        $couldNot = [];
        $tasks = 0;
        $covered = 0;
        $notCovered = [];
        foreach ($items as $i) {
            if ($i['state'] === 'autopilot') {
                $done++;
                $cov = $attempts[$i['id']]['coverage'] ?? null;
                if (is_array($cov)) {
                    $tasks += (int) $cov['tasks'];
                    $covered += (int) $cov['covered'];
                    foreach ((array) $cov['not_covered'] as $t) {
                        $notCovered[] = ['item' => $i['name'], 'task' => $t];
                    }
                }
            } elseif (in_array($i['state'], ['failed', 'blocked', 'partial'], true)) {
                $couldNot[] = ['name' => $i['name'], 'state' => $i['state'], 'reason' => (string) ($i['reason'] ?? '')];
            }
        }

        return ['done' => $done, 'could_not' => array_slice($couldNot, 0, 30), 'could_not_count' => count($couldNot), 'tasks' => $tasks, 'tasks_covered' => $covered, 'tasks_not_covered' => array_slice($notCovered, 0, 20),
            'method' => $tasks > 0 ? 'Task coverage is estimated by matching the words of each task with the written lessons.' : null];
    }

    /**
     * Each requirement with what it covers and how far it is. An item that two requirements cover is counted under both, but
     * only ever gets one course.
     *
     * @param array<int,array<string,mixed>> $everyItem
     * @param array<int,int> $covered
     * @param array<int|string,mixed> $attempts
     * @return array<int,array<string,mixed>>
     */
    private function jobsView(int $inst, array $s, array $everyItem, array $covered, array $attempts): array
    {
        $options = $this->source->filterOptions($inst);
        $out = [];
        foreach ((array) ($s['jobs'] ?? []) as $j) {
            $filters = (array) ($j['filters'] ?? []);
            $mine = array_filter($everyItem, fn ($i) => $this->source->matches($i, $filters));
            $done = count(array_filter($mine, static fn ($i) => isset($covered[$i['id']]) || ($attempts[$i['id']]['status'] ?? '') === 'created'));
            $labels = [];
            foreach ($filters as $k => $v) {
                $label = (string) $v;
                foreach ((array) ($options[$k]['options'] ?? []) as $o) {
                    if ((string) $o['id'] === (string) $v) {
                        $label = (string) $o['label'];
                    }
                }
                $labels[] = ['key' => (string) $k, 'name' => (string) ($options[$k]['label'] ?? $k), 'value' => $label];
            }
            $out[] = ['id' => (string) $j['id'], 'requirement' => (string) ($j['requirement'] ?? ''), 'filters' => $labels, 'language' => (string) ($j['language'] ?? ''),
                'by' => $j['by'] ?? null, 'at' => $j['at'] ?? null, 'total' => count($mine), 'done' => $done];
        }

        return $out;
    }

    // -- the cycle -----------------------------------------------------------------------------------------------------

    /**
     * One cycle: up to `batch` items without a course get a draft course. @return array<string,mixed>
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
        foreach ($this->uncoveredIn($inst, $s) as $c) {
            if ($this->due($s['attempts'][$c['id']] ?? null)) {
                $c['ctx'] = $this->contextFor($inst, $c);
                if ($c['ctx']['ok']) {
                    $todo[] = $c;   // an item whose department cannot be told is left for a person, and shown as such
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
                $s['running'] = ['competency_id' => $c['id'], 'competency' => $c['name'], 'step' => "Checking what the organisation recorded about this {$this->source->noun()}", 'position' => $i + 1, 'of' => count($todo), 'started_at' => now()->toIso8601String()];
                $this->save($inst, $s);
                $x = (array) ($c['ctx'] ?? []);
                $this->note($s, 'checked', "Checked the data of \"{$c['name']}\": " . ($c['description'] !== '' ? 'description, ' : '') . (($x['framework'] ?? '') !== '' ? "framework {$x['framework']}, " : '')
                    . count((array) ($x['levels'] ?? [])) . ' written proficiency level(s), ' . count((array) ($x['roles'] ?? [])) . " job role(s) need it; goes to {$x['department']} for {$x['jobrole']} at level {$x['level']}");
                $s['running']['step'] = 'Designing the course with the AI team';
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
                    $a['coverage'] = $plan['_coverage'] ?? null;
                    $created[] = ['competency' => $c['name'], 'course_id' => (int) $r['course_id'], 'title' => (string) ($plan['title'] ?? '')];
                    $this->note($s, 'created', "Course #{$r['course_id']} \"" . ($plan['title'] ?? '') . "\" is ready for you to review and publish (for \"{$c['name']}\")", (int) $r['course_id']);
                    $s['attempts'][$c['id']] = $a;
                } catch (Throwable $e) {
                    $a['status'] = 'failed';
                    $a['reason'] = mb_substr($e->getMessage(), 0, 300);
                    if (preg_match(self::PROVIDER_PROBLEM, $e->getMessage()) === 1) {
                        $a['count'] = max(0, (int) $a['count'] - 1);   // the model's daily allowance ran out: not this item's fault, so it keeps its attempts
                    }
                    $s['attempts'][$c['id']] = $a;
                    $this->note($s, 'failed', "Could not make the course for \"{$c['name']}\": " . $a['reason']);
                    $stopped = "\"{$c['name']}\" failed: " . $a['reason'];
                    if (preg_match(self::PROVIDER_PROBLEM, $e->getMessage()) === 1) {
                        break;   // the model itself is out of allowance: the rest of the batch would fail the same way
                    }
                    continue;    // this item is set aside with its reason; the next one is taken straight away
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

        return ['ran' => true, 'created' => $created, 'stopped' => $stopped, 'looked_at' => count($todo), 'without_course_left' => count($this->uncoveredIn($inst, $s))];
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
        if (! is_array($r) || empty($r['started_at']) || \Illuminate\Support\Carbon::parse($r['started_at'])->diffInMinutes(now()) >= 10) {
            return null;
        }

        return $r + ['seconds' => (int) \Illuminate\Support\Carbon::parse($r['started_at'])->diffInSeconds(now())];
    }

    /** Why a cycle cannot start, or null. @param array<string,mixed> $s */
    public function cannotRun(int $inst, array $s, bool $force): ?string
    {
        if (! $s['enabled'] && ! $force) {
            return 'The autopilot is off for this organisation.';
        }
        if ($this->requiresJob() && (array) ($s['jobs'] ?? []) === []) {
            return 'Nobody has said which ' . strtolower($this->source->label()) . ' to make courses for yet. Describe what you need first.';
        }
        if (empty($s['run_as']['user_id'])) {
            return 'No administrator to act as. Press "Yes, switch it on" or "Run one cycle now" from the screen.';
        }
        if ($this->creator === null && tbluserModel::find((int) $s['run_as']['user_id']) === null) {
            return 'The administrator who switched it on no longer exists. Switch it on again.';
        }
        $r = $s['running'] ?? null;
        if (is_array($r) && ! empty($r['started_at']) && \Illuminate\Support\Carbon::parse($r['started_at'])->diffInMinutes(now()) < 10) {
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
        $php = G2gAutopilotNudge::phpBinary();
        if ($this->creator !== null) {
            $r = $this->runOnce($inst, true, $actor);

            return ['started' => false, 'ran_here' => true] + $r;
        }
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg(base_path('artisan')) . ' ai:competency-course-autopilot --institute=' . $inst . ' --source=' . escapeshellarg($this->source->key()) . ' --force';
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

        return empty($a['at']) || \Illuminate\Support\Carbon::parse($a['at'])->diffInMinutes(now()) >= self::RETRY_AFTER_MINUTES;
    }

    /**
     * The plan for one item, built from what the organisation wrote about it, plus the requirement of the person who asked for it.
     * A competency is always the course's primary mapped competency (the model may add others, but only real ones); a course made
     * from any other kind of item is mapped to no competency at all.
     *
     * @param array<string,mixed> $c a row of items() with its `ctx`
     * @param array<string,mixed> $s
     * @return array<string,mixed>
     */
    private function plan(AiRequestScope $scope, array $c, array $s): array
    {
        $x = (array) ($c['ctx'] ?? []);
        $job = $this->jobFor($c, $s);
        $lines = [$this->source->mapsAsCompetency() ? "Create a course that develops the competency \"{$c['name']}\"." : "Create a course that teaches the {$this->source->noun()} \"{$c['name']}\"."];
        $facts = $this->source->promptLines($c, $x);
        if ($job !== null && trim((string) ($job['requirement'] ?? '')) !== '') {
            $facts['What the person who asked for this course wrote'] = trim((string) $job['requirement']);
        }
        foreach ($facts as $label => $value) {
            if (trim((string) $value) !== '') {
                $lines[] = "{$label}: " . trim((string) $value);
            }
        }
        $in = [
            'requirement' => implode("\n", $lines), 'department_id' => (int) ($x['department_id'] ?? 0), 'jobrole' => (string) ($x['jobrole'] ?? ''),
            'modules' => (int) $s['modules'], 'lessons' => (int) $s['lessons'], 'questions' => (int) $s['questions'],
            'language' => (string) (($job['language'] ?? '') !== '' ? $job['language'] : $s['language']),
        ];
        $r = $this->planner !== null ? (array) ($this->planner)($scope, $in) : app(G2gCourseBuilderAgent::class)->plan($in, $scope);
        if (($r['status'] ?? '') !== 'plan') {
            throw new \RuntimeException((string) ($r['message'] ?? 'the course could not be planned'));
        }
        $plan = (array) $r['plan'];
        if (! $this->source->mapsAsCompetency()) {
            $plan['competencies'] = [];
            $plan['_coverage'] = $this->taskCoverage((array) ($x['tasks'] ?? []), (int) ($x['tasks_total'] ?? 0), $plan);

            return $plan;
        }
        $others = array_values(array_filter((array) ($plan['competencies'] ?? []), static fn ($x) => (int) ($x['id'] ?? 0) !== $c['id']));
        $plan['competencies'] = array_merge([['id' => $c['id'], 'name' => $c['name'], 'proficiency_level' => (int) ($x['level'] ?? 3), 'is_primary' => true]], array_map(static fn ($x) => ['is_primary' => false] + $x, array_slice($others, 0, 2)));

        return $plan;
    }

    /**
     * How many of the item's tasks the written course really teaches, estimated by words: a task counts as covered when at least half
     * of its meaningful words appear in ONE module of the course (title, lesson titles and lesson text). It is an estimate, and it is
     * shown as one; null when the item has no tasks or the plan has no modules to look in (nothing is claimed then).
     *
     * @param array<int,array{function:string,task:string}> $tasks the tasks that were given to the course team
     * @param array<string,mixed> $plan
     * @return array{tasks:int,given:int,covered:int,not_covered:array<int,string>,method:string}|null
     */
    private function taskCoverage(array $tasks, int $totalTasks, array $plan): ?array
    {
        $modules = (array) ($plan['modules'] ?? []);
        if ($tasks === [] || $modules === []) {
            return null;
        }
        $words = static function (string $t): array {
            preg_match_all('/\p{L}{4,}/u', mb_strtolower($t), $m);
            $stop = ['that', 'with', 'from', 'this', 'their', 'have', 'been', 'into', 'such', 'other', 'which', 'while', 'where', 'when', 'will', 'also', 'ensure', 'support', 'related'];

            return array_values(array_unique(array_map(static fn ($w) => mb_substr($w, 0, 5), array_diff($m[0], $stop))));
        };
        $bag = [];
        foreach ($modules as $mod) {
            $text = (string) ($mod['title'] ?? '') . ' ' . (string) ($mod['description'] ?? '');
            foreach ((array) ($mod['lessons'] ?? []) as $l) {
                $text .= ' ' . (string) ($l['title'] ?? '') . ' ' . (string) ($l['body'] ?? '');
            }
            $bag[] = array_flip($words($text));
        }
        $covered = 0;
        $missing = [];
        foreach ($tasks as $t) {
            $w = $words((string) $t['task']);
            $hit = false;
            foreach ($bag as $b) {
                if ($w !== [] && count(array_filter($w, static fn ($x) => isset($b[$x]))) / count($w) >= 0.5) {
                    $hit = true;
                    break;
                }
            }
            $hit ? $covered++ : $missing[] = mb_substr((string) $t['task'], 0, 160);
        }

        return ['tasks' => max($totalTasks, count($tasks)), 'given' => count($tasks), 'covered' => $covered, 'not_covered' => array_slice($missing, 0, 12), 'method' => 'estimated by matching words'];
    }

    /** The competency autopilot keeps its original folder, so what was already switched on keeps running. */
    private function dir(): string
    {
        return $this->source->key() === 'competency' ? 'ai/g2g_competency_autopilot' : 'ai/g2g_course_autopilot/' . $this->source->key();
    }

    private function path(int $inst): string
    {
        return $this->dir() . "/{$inst}.json";
    }

    /** @param array<string,mixed> $s */
    private function save(int $inst, array $s): void
    {
        Storage::disk('local')->put($this->path($inst), json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
}
