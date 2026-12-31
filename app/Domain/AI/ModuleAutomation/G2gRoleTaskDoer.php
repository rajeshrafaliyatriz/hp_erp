<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * "Do the tasks of this job role": every recorded task of the role is worked on, a few at a time, and each one ends as completed, partly done or
 * not done, with a reason. What the application can do for a work task is write: a document, plan, checklist, analysis, lesson outline. That is
 * done here and kept as a DRAFT for a person to review. What needs a person's hands or another system (deploy a model, run an experiment) is
 * reported as not done, with that reason, and is never claimed. Nothing in the application is changed by this.
 *
 * It is a run on disk, advanced a few tasks per request (the screen calls advance while it says "working"), so a slow or used-up AI model
 * pauses it instead of losing it, and "continue" picks up where it stopped.
 */
final class G2gRoleTaskDoer
{
    private const CHUNK = 3;
    private const MAX_TASKS = 30;
    private const MAX_ATTEMPTS = 2;

    private const STOP = ['that', 'with', 'from', 'this', 'their', 'have', 'been', 'into', 'such', 'other', 'which', 'while', 'where', 'when', 'will', 'also', 'ensure', 'support', 'related', 'assist', 'activities', 'tasks', 'work', 'using', 'across', 'within'];
    private const SOURCES_PER_TASK = 3;
    private const SAMPLE_ROWS = 5;

    /** @var list<array{name:string,description:string,words:list<string>}>|null */
    private ?array $catalogue = null;

    /**
     * @param (callable(array<int,array{role:string,content:string}>, int, int):array<string,mixed>)|null $ai overrides the AI call (a test)
     * @param (callable(AiRequestScope, string):list<array{source:string,description:string,total:int,sample:list<string>}>)|null $data overrides the data lookup (a test)
     */
    public function __construct(private readonly mixed $ai = null, private readonly ?string $root = null, private readonly mixed $data = null)
    {
    }

    /** @return array<string,mixed> */
    public function start(AiRequestScope $scope, int $roleId): array
    {
        $inst = $scope->selectedInstituteId;
        $role = DB::table('s_user_jobrole')->where('id', $roleId)->where('sub_institute_id', $inst)->whereNull('deleted_at')->first(['id', 'jobrole', 'description', 'department_id']);
        if ($role === null) {
            throw new InvalidArgumentException('That job role is not in this organisation.');
        }
        $rows = DB::table('s_user_jobrole_task')->where('jobrole_id', $roleId)->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotNull('task')->where('task', '<>', '')
            ->orderBy('critical_work_function')->orderBy('id')->limit(self::MAX_TASKS)->get(['id', 'critical_work_function', 'task']);
        $totalTasks = DB::table('s_user_jobrole_task')->where('jobrole_id', $roleId)->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotNull('task')->where('task', '<>', '')->count();
        if ($rows->isEmpty()) {
            throw new InvalidArgumentException('This job role has no tasks recorded, so there is nothing to do.');
        }
        $dept = $role->department_id ? DB::table('hrms_departments')->where('id', $role->department_id)->where('sub_institute_id', $inst)->value('department') : null;
        $tasks = [];
        foreach ($rows as $i => $r) {
            $tasks[] = ['n' => $i + 1, 'duty_id' => (int) ($r->id ?? 0), 'function' => trim((string) $r->critical_work_function), 'task' => trim((string) $r->task), 'status' => 'queued', 'deliverable' => '', 'reason' => '', 'blocker' => '', 'data' => [], 'attempts' => 0];
        }
        $run = ['id' => 'roletask-' . bin2hex(random_bytes(6)), 'by' => $scope->userId, 'at' => now()->toIso8601String(), 'role' => ['id' => (int) $role->id, 'name' => trim((string) $role->jobrole),
            'description' => mb_substr((string) $role->description, 0, 500), 'department' => $dept], 'tasks' => $tasks, 'total_tasks' => $totalTasks, 'status' => 'working', 'message' => ''];
        $this->save($inst, $run);

        return $this->view($run);
    }

    /** The runs already made for a role in this organisation, newest first, so a finished piece of work can be opened again later. @return list<array<string,mixed>> */
    public function recent(AiRequestScope $scope, int $roleId, int $limit = 8): array
    {
        $out = [];
        foreach (glob($this->dir($scope->selectedInstituteId) . '/roletask-*.json') ?: [] as $file) {
            $run = json_decode((string) file_get_contents($file), true);
            if (! is_array($run) || (int) ($run['role']['id'] ?? 0) !== $roleId) {
                continue;
            }
            $v = $this->view($run);
            $out[] = ['id' => $v['id'], 'at' => (string) ($run['at'] ?? ''), 'status' => $v['status'], 'counts' => $v['counts']];
        }
        usort($out, static fn ($a, $b) => strcmp($b['at'], $a['at']));

        return array_slice($out, 0, $limit);
    }

    /** @return array<string,mixed> */
    public function get(string $id, AiRequestScope $scope): array
    {
        return $this->view($this->load($scope->selectedInstituteId, $id));
    }

    /** Works on the next few tasks. A used-up or failing model pauses the run; nothing is lost. @return array<string,mixed> */
    public function advance(string $id, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $run = $this->load($inst, $id);
        if (! in_array($run['status'], ['working', 'paused'], true)) {
            return $this->view($run);
        }
        $todo = array_keys(array_filter($run['tasks'], static fn ($t) => $t['status'] === 'queued'));
        if ($todo === []) {
            $run['status'] = 'done';
            $this->save($inst, $run);

            return $this->view($run);
        }
        $run['status'] = 'working';
        $run['message'] = '';
        // A task with a Published procedure is done by that procedure, one per request (it takes more than one model call).
        foreach ($todo as $idx) {
            if (($eso = $this->procedureFor($inst, $run['tasks'][$idx])) !== null) {
                return $this->byProcedure($run, $idx, $eso, $scope);
            }
        }
        $batch = array_slice($todo, 0, self::CHUNK);
        // What the organisation really has for each task is read first (read-only, as the person); the model only judges and writes from that.
        $facts = [];
        foreach ($batch as $idx) {
            $facts[$idx] = $this->dataFor($scope, (string) $run['tasks'][$idx]['task'] . ' ' . (string) $run['tasks'][$idx]['function']);
        }
        try {
            $answer = $this->ask($this->messages($run, $batch, $facts), $inst, $scope->userId);
        } catch (Throwable $e) {
            $run['status'] = 'paused';
            $run['message'] = 'The AI model could not answer just now (' . mb_substr($e->getMessage(), 0, 200) . '). Press continue to try again; the tasks done so far are kept.';
            $this->save($inst, $run);

            return $this->view($run);
        }
        $byN = [];
        foreach ((array) ($answer['tasks'] ?? []) as $a) {
            if (is_array($a) && isset($a['n'])) {
                $byN[(int) $a['n']] = $a;
            }
        }
        foreach ($batch as $idx) {
            $t = &$run['tasks'][$idx];
            $t['data'] = array_map(static fn ($f) => ['source' => $f['source'], 'total' => $f['total']], $facts[$idx]);
            $a = $byN[$t['n']] ?? null;
            $status = is_array($a) ? (string) ($a['status'] ?? '') : '';
            if (in_array($status, ['completed', 'partly', 'not_done'], true)) {
                $t['status'] = $status;
                $t['deliverable'] = $status === 'not_done' ? '' : mb_substr(trim((string) ($a['deliverable'] ?? '')), 0, 2500);
                $t['reason'] = mb_substr(trim(strip_tags((string) ($a['reason'] ?? ''))), 0, 400);
                $b = (string) ($a['blocker'] ?? '');
                $t['blocker'] = $status === 'completed' ? '' : (in_array($b, ['not_enough_data', 'needs_person', 'needs_system'], true) ? $b : ($facts[$idx] === [] ? 'not_enough_data' : 'needs_person'));
                if ($status !== 'not_done' && $t['deliverable'] === '') {
                    $t['status'] = 'not_done';
                    $t['reason'] = 'The AI gave no written result for this task.';
                }
            } elseif (++$t['attempts'] >= self::MAX_ATTEMPTS) {
                $t['status'] = 'not_done';
                $t['reason'] = 'The AI did not give a usable answer for this task.';
            }
            unset($t);
        }
        if (count(array_filter($run['tasks'], static fn ($t) => $t['status'] === 'queued')) === 0) {
            $run['status'] = 'done';
        }
        $this->save($inst, $run);

        return $this->view($run);
    }

    /** The published procedure of this task that an agent may follow, or null. */
    private function procedureFor(int $inst, array $task): ?array
    {
        // A test replaces the data lookup and the model; it has no database to read procedures from.
        if ($this->data !== null || empty($task['duty_id'])) {
            return null;
        }
        try {
            $eso = app(\App\Services\Competency\EsoRunService::class)->forDuty($inst, (int) $task['duty_id']);
        } catch (Throwable $e) {
            // No procedure can be read: the task is done the ordinary way.
            report($e);

            return null;
        }

        return $eso !== null && \App\Services\Competency\EsoTaskAgent::refusal($eso, $eso['mode']) === null ? $eso : null;
    }

    /** @return array<string,mixed> */
    private function byProcedure(array $run, int $idx, array $eso, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $t = &$run['tasks'][$idx];
        $facts = $this->dataFor($scope, $t['task'] . ' ' . $t['function']);
        try {
            $done = app(\App\Services\Competency\EsoRunService::class)->run($eso, ['id' => 0, 'title' => $t['task']], $facts, '', $inst, $scope->userId);
        } catch (Throwable $e) {
            $run['status'] = 'paused';
            $run['message'] = 'The AI model could not answer just now (' . mb_substr($e->getMessage(), 0, 200) . '). Press continue to try again; the tasks done so far are kept.';
            $this->save($inst, $run);

            return $this->view($run);
        }
        $finished = in_array($done['status'], ['ready', 'auto'], true);
        $t['status'] = $finished ? ($done['left_for_person'] === [] ? 'completed' : 'partly') : ($done['status'] === 'needs_person' ? 'partly' : 'not_done');
        $t['deliverable'] = $t['status'] === 'not_done' ? '' : $done['result'];
        $t['blocker'] = $t['status'] === 'completed' ? '' : ($done['status'] === 'need_info' ? 'not_enough_data' : 'needs_person');
        $t['reason'] = mb_substr(match (true) {
            $done['status'] === 'escalated' => 'Stopped by the procedure: ' . $done['escalation'],
            $done['status'] === 'need_info' => 'Missing: ' . implode('; ', $done['missing']),
            $done['status'] === 'needs_person' => 'The result did not pass the procedure check.',
            $done['left_for_person'] !== [] => 'Left for a person: ' . implode('; ', $done['left_for_person']),
            default => 'Done as the procedure says.',
        }, 0, 400);
        $t['data'] = array_map(static fn ($f) => ['source' => $f['source'], 'total' => $f['total']], $facts);
        $t['eso'] = ['id' => (int) $eso['id'], 'version' => (int) $eso['version']];
        unset($t);
        if (count(array_filter($run['tasks'], static fn ($x) => $x['status'] === 'queued')) === 0) {
            $run['status'] = 'done';
        }
        $this->save($inst, $run);

        return $this->view($run);
    }

    /** @param array<string,mixed> $run @param list<int> $batch @param array<int,list<array{source:string,description:string,total:int,sample:list<string>}>> $facts @return array<int,array{role:string,content:string}> */
    private function messages(array $run, array $batch, array $facts): array
    {
        $lines = [];
        foreach ($batch as $idx) {
            $t = $run['tasks'][$idx];
            $lines[] = "{$t['n']}. " . ($t['function'] !== '' ? "[{$t['function']}] " : '') . $t['task'];
            if ($facts[$idx] === []) {
                $lines[] = '   Data this organisation has for it: NONE (no data source of the application relates to this task).';
            }
            foreach ($facts[$idx] as $f) {
                $lines[] = "   Data read from the organisation: {$f['source']} ({$f['description']}) - {$f['total']} row(s). Sample: " . implode(' | ', $f['sample']);
            }
        }

        return [
            ['role' => 'system', 'content' => 'You work inside a learning and HR application and do the work tasks of a job role from the DATA this organisation really has. Under each task you are shown the data read for it, or NONE. '
                . 'For each task decide: "completed" only when the task can be fully done by writing (a document, plan, checklist, analysis, summary) AND the data shown is enough for it - build the deliverable from that data and name the figures you used; '
                . '"partly" when part of it can be done from the data shown (say what is still missing); "not_done" when it cannot be done, and then give the VALID reason in "reason" and one "blocker": '
                . '"not_enough_data" (name the data that is missing, for example no records of X are stored), "needs_person" (needs a person\'s judgment or hands-on work) or "needs_system" (needs another system or tool this application does not have). '
                . 'You cannot run code, deploy or change systems. Never invent data, figures or facts about this organisation; use only what is shown. '
                . 'Return only JSON: {"tasks":[{"n":1,"status":"completed|partly|not_done","blocker":"","deliverable":"markdown, under 200 words, empty when not_done","reason":"one plain sentence"}]}. Write in the language of the role text.'],
            ['role' => 'user', 'content' => 'Job role: ' . $run['role']['name'] . ($run['role']['department'] ? ' (department ' . $run['role']['department'] . ')' : '') . "\n"
                . ($run['role']['description'] !== '' ? 'About the role: ' . mb_substr($run['role']['description'], 0, 400) . "\n" : '') . "Tasks:\n" . implode("\n", $lines)],
        ];
    }

    /** @return list<array{source:string,description:string,total:int,sample:list<string>}> the data this organisation has that relates to a task; empty when nothing does */
    public function dataFor(AiRequestScope $scope, string $taskText): array
    {
        if ($this->data !== null) {
            return ($this->data)($scope, $taskText);
        }
        try {
            $catalog = app(\App\Domain\AI\Reports\ModuleDataSourceCatalog::class);
            if ($this->catalogue === null) {
                $this->catalogue = [];
                foreach ($catalog->all() as $s) {
                    $this->catalogue[] = ['name' => (string) $s['name'], 'description' => (string) ($s['description'] ?? ''), 'words' => $this->words($s['name'] . ' ' . ($s['description'] ?? ''))];
                }
            }
            $w = $this->words($taskText);
            $scored = [];
            foreach ($this->catalogue as $s) {
                $hits = count(array_intersect($w, $s['words']));
                if ($hits >= 2) {
                    $scored[] = ['s' => $s, 'hits' => $hits];
                }
            }
            usort($scored, static fn ($a, $b) => $b['hits'] <=> $a['hits']);
            $out = [];
            foreach (array_slice($scored, 0, self::SOURCES_PER_TASK) as $x) {
                try {
                    $r = $catalog->run($x['s']['name'], $scope, ['limit' => self::SAMPLE_ROWS]);
                } catch (Throwable) {
                    continue;
                }
                $sample = [];
                foreach (array_slice((array) ($r['rows'] ?? []), 0, self::SAMPLE_ROWS) as $row) {
                    $bits = [];
                    foreach (array_slice((array) $row, 0, 6, true) as $k => $v) {
                        $bits[] = $k . '=' . mb_substr(is_scalar($v) ? (string) $v : json_encode($v), 0, 40);
                    }
                    $sample[] = implode(', ', $bits);
                }
                $out[] = ['source' => $x['s']['name'], 'description' => mb_substr($x['s']['description'], 0, 120), 'total' => (int) ($r['total'] ?? count((array) ($r['rows'] ?? []))), 'sample' => $sample];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        preg_match_all('/\p{L}{4,}/u', mb_strtolower($text), $m);

        return array_values(array_unique(array_diff($m[0], self::STOP)));
    }

    /** @param array<int,array{role:string,content:string}> $messages @return array<string,mixed> */
    private function ask(array $messages, int $inst, int $userId): array
    {
        if ($this->ai !== null) {
            return ($this->ai)($messages, $inst, $userId);
        }

        return app(G2gAgentAi::class)->json($messages, $inst, $userId, ['module' => 'agent_builder', 'related_type' => 'role_tasks', 'deepseek_tables' => []]);
    }

    /** @param array<string,mixed> $run @return array<string,mixed> */
    private function view(array $run): array
    {
        $count = static fn (string $s) => count(array_filter($run['tasks'], static fn ($t) => $t['status'] === $s));

        return [
            'id' => $run['id'], 'status' => $run['status'], 'message' => (string) $run['message'], 'role' => $run['role'], 'total_tasks' => (int) ($run['total_tasks'] ?? count($run['tasks'])),
            'tasks' => array_map(static fn ($t) => array_diff_key($t, ['attempts' => 1]), $run['tasks']),
            'counts' => ['completed' => $count('completed'), 'partly' => $count('partly'), 'not_done' => $count('not_done'), 'queued' => $count('queued'), 'total' => count($run['tasks'])],
            'note' => 'The written results are drafts for a person to review. Nothing in the application was changed.',
        ];
    }

    /** @return array<string,mixed> */
    private function load(int $inst, string $id): array
    {
        $file = $this->dir($inst) . '/' . basename($id) . '.json';
        $run = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($run)) {
            throw new InvalidArgumentException('No such run in this organisation.');
        }

        return $run;
    }

    /** @param array<string,mixed> $run */
    private function save(int $inst, array $run): void
    {
        if (file_put_contents($this->dir($inst) . "/{$run['id']}.json", json_encode($run, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) === false) {
            throw new RuntimeException('The run could not be saved.');
        }
    }

    private function dir(int $inst): string
    {
        $dir = ($this->root ?? storage_path('app/ai/g2g_role_tasks')) . '/' . $inst;
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('The run could not be saved.');
        }

        return $dir;
    }
}
