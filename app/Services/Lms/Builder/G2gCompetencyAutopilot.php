<?php

namespace App\Services\Lms\Builder;

use App\Models\User;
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
            'run_as' => null, 'attempts' => [], 'last_run' => null, 'switched_on_by' => null, 'switched_on_at' => null,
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
        if (array_key_exists('department_id', $in)) {
            $d = (int) $in['department_id'];
            if ($d > 0 && ! DB::table('hrms_departments')->where('id', $d)->where('sub_institute_id', $inst)->whereNull('deleted_at')->exists()) {
                throw new InvalidArgumentException('That department does not belong to this organisation.');
            }
            $s['department_id'] = $d > 0 ? $d : null;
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
            if ($on && empty($s['department_id'])) {
                throw new InvalidArgumentException('Choose the department the new courses belong to before switching the autopilot on.');
            }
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
            ->orderBy('id')->get(['id', 'name', 'description', 'code']);

        $out = [];
        foreach ($rows as $r) {
            if (! in_array((int) $r->id, $covered, true)) {
                $out[] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'description' => (string) ($r->description ?? ''), 'code' => (string) ($r->code ?? '')];
            }
        }

        return $out;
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
            $waiting[] = ['id' => $m['id'], 'name' => $m['name'], 'state' => $a === null ? 'waiting' : (string) ($a['status'] ?? 'waiting'), 'attempts' => (int) ($a['count'] ?? 0), 'reason' => $a['reason'] ?? null, 'last' => $a['at'] ?? null];
        }
        $made = [];
        foreach ($attempts as $cid => $a) {
            if (($a['status'] ?? '') === 'created') {
                $made[] = ['competency_id' => (int) $cid, 'name' => (string) ($a['name'] ?? ''), 'course_id' => (int) ($a['course_id'] ?? 0), 'at' => $a['at'] ?? null];
            }
        }
        $departments = DB::table('hrms_departments')->where('sub_institute_id', $inst)->whereNull('deleted_at')->orderBy('department')->get(['id', 'department'])
            ->map(static fn ($d) => ['id' => (int) $d->id, 'label' => (string) $d->department])->all();

        return [
            'enabled' => (bool) $s['enabled'], 'department_id' => $s['department_id'], 'batch' => $s['batch'], 'modules' => $s['modules'], 'lessons' => $s['lessons'],
            'questions' => $s['questions'], 'language' => $s['language'], 'switched_on_at' => $s['switched_on_at'], 'last_run' => $s['last_run'],
            'competencies' => $total, 'without_course' => count($missing), 'waiting' => $waiting, 'created' => $made, 'departments' => $departments,
            'schedule' => 'Checked every 15 minutes while the Laravel scheduler is running on the server. "Run now" works without it.',
        ];
    }

    // -- the cycle -----------------------------------------------------------------------------------------------------

    /**
     * One cycle: up to `batch` competencies without a course get a draft course. @return array<string,mixed>
     */
    public function runOnce(int $inst, bool $force = false): array
    {
        $s = $this->settings($inst);
        if (! $s['enabled'] && ! $force) {
            return ['ran' => false, 'reason' => 'The autopilot is off for this organisation.', 'created' => []];
        }
        if (empty($s['department_id']) || empty($s['run_as']['user_id'])) {
            return ['ran' => false, 'reason' => 'It has no department or no administrator to act as. Switch it on from the screen first.', 'created' => []];
        }
        $user = $this->creator === null ? User::find((int) $s['run_as']['user_id']) : null;
        if ($this->creator === null && $user === null) {
            return ['ran' => false, 'reason' => 'The administrator who switched it on no longer exists. Switch it on again.', 'created' => []];
        }
        $ra = $s['run_as'];
        $scope = new AiRequestScope((int) $ra['user_id'], (string) ($ra['role'] ?? 'administrator'), $inst, [$inst], isset($ra['profile_id']) ? (int) $ra['profile_id'] : null, null, true, false);

        $created = [];
        $stopped = null;
        $todo = [];
        foreach ($this->uncovered($inst) as $c) {
            if ($this->due($s['attempts'][$c['id']] ?? null)) {
                $todo[] = $c;
            }
            if (count($todo) >= (int) $s['batch']) {
                break;
            }
        }

        $token = null;
        $tokenModel = null;
        try {
            foreach ($todo as $c) {
                $a = $s['attempts'][$c['id']] ?? ['count' => 0];
                $a['count'] = (int) ($a['count'] ?? 0) + 1;
                $a['name'] = $c['name'];
                $a['at'] = now()->toIso8601String();
                try {
                    $plan = $this->plan($scope, $c, $s);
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
                            $stopped = "Course #{$a['course_id']} for \"{$c['name']}\" was started but needs a person: " . $a['reason'];
                            break;
                        }
                        throw new \RuntimeException((string) ($r['message'] ?? 'the course could not be created'));
                    }
                    $a['status'] = 'created';
                    $a['course_id'] = (int) $r['course_id'];
                    $a['reason'] = null;
                    $created[] = ['competency' => $c['name'], 'course_id' => (int) $r['course_id'], 'title' => (string) ($plan['title'] ?? '')];
                    $s['attempts'][$c['id']] = $a;
                } catch (Throwable $e) {
                    $a['status'] = 'failed';
                    $a['reason'] = mb_substr($e->getMessage(), 0, 300);
                    if (preg_match('/429|quota|rate.?limit|limit|timed? ?out|timeout|503|unavailable|overloaded/i', $e->getMessage()) === 1) {
                        $a['count'] = max(0, (int) $a['count'] - 1);   // the model's daily allowance ran out: not this competency's fault, so it keeps its attempts
                    }
                    $s['attempts'][$c['id']] = $a;
                    $stopped = "Stopped at \"{$c['name']}\": " . $a['reason'];
                    break;   // the model or the LMS refused; do not hammer it with the rest of the batch
                }
            }
        } finally {
            if ($tokenModel !== null) {
                $tokenModel->delete();   // the token lived only for this cycle
            }
        }

        $s['last_run'] = ['at' => now()->toIso8601String(), 'created' => count($created), 'stopped' => $stopped, 'looked_at' => count($todo)];
        $this->save($inst, $s);

        return ['ran' => true, 'created' => $created, 'stopped' => $stopped, 'looked_at' => count($todo), 'without_course_left' => count($this->uncovered($inst))];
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
        $in = [
            'requirement' => "Create a course that develops the competency \"{$c['name']}\"." . ($c['description'] !== '' ? " What the organisation says it means: {$c['description']}" : ''),
            'department_id' => (int) $s['department_id'], 'modules' => (int) $s['modules'], 'lessons' => (int) $s['lessons'], 'questions' => (int) $s['questions'], 'language' => (string) $s['language'],
        ];
        $r = $this->planner !== null ? (array) ($this->planner)($scope, $in) : app(G2gCourseBuilderAgent::class)->plan($in, $scope);
        if (($r['status'] ?? '') !== 'plan') {
            throw new \RuntimeException((string) ($r['message'] ?? 'the course could not be planned'));
        }
        $plan = (array) $r['plan'];
        $others = array_values(array_filter((array) ($plan['competencies'] ?? []), static fn ($x) => (int) ($x['id'] ?? 0) !== $c['id']));
        $plan['competencies'] = array_merge([['id' => $c['id'], 'name' => $c['name'], 'proficiency_level' => 3, 'is_primary' => true]], array_map(static fn ($x) => ['is_primary' => false] + $x, array_slice($others, 0, 2)));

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
