<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * An agent made from a job role, with nothing typed by the person. Two things make an agent: the DATA it knows (the role's description, its work
 * tasks and the skills with their written levels) and the TOOLS it can act with. This lists the job roles that already have both, says plainly
 * what each one lacks, and builds the agent from the one the person picks. The agent is stored as a DRAFT in the organisation's own agents
 * (`agentic_agents`) and is switched on by a person in the AI Stack; nothing is invented and nothing runs by itself.
 */
final class G2gRoleAgentBuilder
{
    /** A task counts as one an agent can do when the platform's own classification gives it at least this score. */
    private const DOABLE = 40;
    private const MIN_DESCRIPTION = 80;
    private const MIN_TASKS = 3;
    private const MIN_SKILLS = 3;
    private const MIN_DOABLE = 2;
    private const MAX_LIST = 60;

    /**
     * Only the roles that already have the data and the tools are listed; the others are counted, never shown as choices.
     *
     * @return array{institute:?string, department:?string, candidates:list<array<string,mixed>>, ready:int, total:int, not_ready:int}
     */
    public function candidates(AiRequestScope $scope, string $text = ''): array
    {
        $inst = $scope->selectedInstituteId;
        $depts = DB::table('hrms_departments')->where('sub_institute_id', $inst)->whereNull('deleted_at')->get(['id', 'department']);
        $named = [];
        foreach ($depts as $d) {
            $n = trim((string) $d->department);
            if (mb_strlen($n) >= 4 && $text !== '' && mb_stripos($text, $n) !== false) {
                $named[(int) $d->id] = $n;
            }
        }
        $names = [];
        foreach ($depts as $d) {
            $names[(int) $d->id] = (string) $d->department;
        }
        $roles = DB::table('s_user_jobrole')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotNull('jobrole')->where('jobrole', '<>', '')
            ->when($named !== [], static fn ($q) => $q->whereIn('department_id', array_keys($named)))
            ->orderBy('jobrole')->limit(600)->get(['id', 'jobrole', 'description', 'department_id']);
        $ids = $roles->pluck('id')->all();
        if ($ids === []) {
            return ['institute' => $this->instituteName($inst), 'department' => $named === [] ? null : implode(', ', $named), 'candidates' => [], 'ready' => 0, 'total' => 0, 'not_ready' => 0];
        }
        $tasks = DB::table('s_user_jobrole_task')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereIn('jobrole_id', $ids)->whereNotNull('task')->where('task', '<>', '')
            ->selectRaw('jobrole_id, count(*) c')->groupBy('jobrole_id')->pluck('c', 'jobrole_id')->all();
        $skills = DB::table('s_user_skill_jobrole')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereIn('jobrole_id', $ids)
            ->selectRaw('jobrole_id, count(*) c')->groupBy('jobrole_id')->pluck('c', 'jobrole_id')->all();
        $doable = [];
        try {
            $doable = DB::table('jobrole_task_execution as e')->join('s_user_jobrole_task as t', 't.id', '=', 'e.user_jobrole_task_id')
                ->where('e.sub_institute_id', $inst)->where('e.ai_executability_score', '>=', self::DOABLE)->whereNull('t.deleted_at')->whereIn('t.jobrole_id', $ids)
                ->selectRaw('t.jobrole_id as jid, count(*) c')->groupBy('t.jobrole_id')->pluck('c', 'jid')->all();
        } catch (Throwable) {
            $doable = [];
        }
        $have = DB::table('agentic_agents')->where('sub_institute_id', $inst)->whereNull('deleted_at')->pluck('id', 'name')->all();

        $out = [];
        foreach ($roles as $r) {
            $id = (int) $r->id;
            $c = ['description' => mb_strlen(trim((string) $r->description)) >= self::MIN_DESCRIPTION, 'tasks' => (int) ($tasks[$id] ?? 0) >= self::MIN_TASKS,
                'skills' => (int) ($skills[$id] ?? 0) >= self::MIN_SKILLS, 'tools' => (int) ($doable[$id] ?? 0) >= self::MIN_DOABLE];
            $missing = [];
            if (! $c['description']) {
                $missing[] = 'a written job description';
            }
            if (! $c['tasks']) {
                $missing[] = 'at least ' . self::MIN_TASKS . ' recorded tasks';
            }
            if (! $c['skills']) {
                $missing[] = 'at least ' . self::MIN_SKILLS . ' skills with levels (knowledge, skills, abilities)';
            }
            if (! $c['tools']) {
                $missing[] = 'at least ' . self::MIN_DOABLE . ' tasks the tools can do';
            }
            $score = count(array_filter($c));
            $agentName = self::agentName((string) $r->jobrole);
            $out[] = ['id' => $id, 'name' => trim((string) $r->jobrole), 'department' => $names[(int) $r->department_id] ?? null, 'checks' => $c, 'score' => $score, 'ready' => $score === 4, 'missing' => $missing,
                'counts' => ['tasks' => (int) ($tasks[$id] ?? 0), 'skills' => (int) ($skills[$id] ?? 0), 'agent_tasks' => (int) ($doable[$id] ?? 0)],
                'agent_id' => isset($have[$agentName]) ? (int) $have[$agentName] : null];
        }
        usort($out, static fn ($a, $b) => [$b['score'], $b['counts']['agent_tasks'], $a['name']] <=> [$a['score'], $a['counts']['agent_tasks'], $b['name']]);

        $ready = array_values(array_filter($out, static fn ($x) => $x['ready']));

        return ['institute' => $this->instituteName($inst), 'department' => $named === [] ? null : implode(', ', $named), 'ready' => count($ready), 'total' => count($out), 'not_ready' => count($out) - count($ready),
            'candidates' => array_slice($ready, 0, self::MAX_LIST)];
    }

    /** The agents made from job roles in this organisation, newest first, so the person can see everything that was stored. @return list<array<string,mixed>> */
    public function agents(AiRequestScope $scope): array
    {
        $rows = DB::table('agentic_agents')->where('sub_institute_id', $scope->selectedInstituteId)->whereIn('role', ['job_role', G2gRequirementAgent::ROLE])->whereNull('deleted_at')->orderByDesc('id')->limit(100)
            ->get(['id', 'name', 'description', 'module', 'tools', 'status', 'created_at', 'config_schema', 'role']);
        $inst = $scope->selectedInstituteId;
        $out = [];
        foreach ($rows as $r) {
            $tools = json_decode((string) $r->tools, true);
            $cfg = json_decode((string) $r->config_schema, true);
            $out[] = ['id' => (int) $r->id, 'key' => 'agentic:' . $r->id, 'job_role_id' => $r->role === 'job_role' ? $this->roleIdOf($inst, (string) $r->name, $cfg) : 0, 'kind' => $r->role === 'job_role' ? 'job_role' : 'requirement', 'name' => (string) $r->name, 'description' => (string) $r->description, 'department' => (string) $r->module,
                'tools' => is_array($tools) ? array_values(array_map('strval', $tools)) : [], 'status' => (string) $r->status, 'created_at' => $r->created_at !== null ? (string) $r->created_at : null];
        }

        return $out;
    }

    /** The role an agent was made from: stored with it, or (an agent made before that was stored) found again from its name in this organisation. */
    private function roleIdOf(int $inst, string $agentName, mixed $cfg): int
    {
        $id = is_array($cfg) ? (int) ($cfg['job_role_id'] ?? 0) : 0;
        if ($id > 0) {
            return $id;
        }
        $role = trim((string) preg_replace('/\s+Agent$/i', '', $agentName));
        $found = DB::table('s_user_jobrole')->where('sub_institute_id', $inst)->whereNull('deleted_at')
            ->where(static fn ($q) => $q->whereRaw('lower(jobrole) = ?', [mb_strtolower($role)])->orWhereRaw('lower(jobrole) = ?', [mb_strtolower($agentName)]))->orderBy('id')->value('id');

        return (int) ($found ?? 0);
    }

    private function instituteName(int $inst): ?string
    {
        try {
            $n = DB::table('school_setup')->where('id', $inst)->value('SchoolName');

            return $n !== null && trim((string) $n) !== '' ? trim((string) $n) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed> the stored draft agent */
    public function build(AiRequestScope $scope, int $roleId): array
    {
        $inst = $scope->selectedInstituteId;
        $role = DB::table('s_user_jobrole')->where('id', $roleId)->where('sub_institute_id', $inst)->whereNull('deleted_at')->first(['id', 'jobrole', 'description', 'department_id', 'job_level']);
        if ($role === null) {
            throw new InvalidArgumentException('That job role is not in this organisation.');
        }
        $name = self::agentName((string) $role->jobrole);
        $existing = DB::table('agentic_agents')->where('sub_institute_id', $inst)->where('name', $name)->whereNull('deleted_at')->first(['id', 'status']);
        $tasks = DB::table('s_user_jobrole_task')->where('jobrole_id', $roleId)->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotNull('task')->where('task', '<>', '')
            ->orderBy('critical_work_function')->orderBy('id')->limit(30)->get(['critical_work_function', 'task']);
        if ($tasks->count() < self::MIN_TASKS) {
            throw new InvalidArgumentException('This job role has too few recorded tasks to make an agent from.');
        }
        $skills = DB::table('s_user_skill_jobrole')->where('sub_institute_id', $inst)->whereNull('deleted_at')->where('jobrole_id', $roleId)->orderBy('id')->limit(20)->get(['skill', 'proficiency_level', 'proficiency_description']);
        $dept = $role->department_id ? (string) DB::table('hrms_departments')->where('id', $role->department_id)->where('sub_institute_id', $inst)->value('department') : '';

        $by = [];
        foreach ($tasks as $t) {
            $by[trim((string) $t->critical_work_function) ?: 'General'][] = trim((string) $t->task);
        }
        $work = '';
        foreach ($by as $fn => $list) {
            $work .= "- {$fn}:\n" . implode("\n", array_map(static fn ($x) => '    * ' . mb_substr($x, 0, 200), $list)) . "\n";
        }
        $know = '';
        foreach ($skills as $s) {
            $know .= '- ' . trim((string) $s->skill) . ($s->proficiency_level ? ' (level ' . trim((string) $s->proficiency_level) . ')' : '') . ($s->proficiency_description ? ': ' . mb_substr(trim((string) $s->proficiency_description), 0, 240) : '') . "\n";
        }
        $prompt = "You are the {$role->jobrole}" . ($dept !== '' ? " of the {$dept} department" : '') . ". "
            . "About the role: " . mb_substr(trim((string) $role->description), 0, 1200) . "\n\nYour work (critical work functions and tasks):\n{$work}"
            . ($know !== '' ? "\nWhat you must know and be able to do (skills and their levels):\n{$know}" : '')
            . "\nRules: use only the data and tools you are given; never invent facts about the organisation; say plainly when a task needs a person or a system you do not have; "
            . 'ask before you add or change anything; at the end of a piece of work list what was done, what was partly done and what was not done, with the reason.';
        $tools = $this->toolsFor($tasks->pluck('task')->implode(' '));

        if ($existing !== null) {
            return $this->view((int) $existing->id, $name, (string) $role->jobrole, $dept, (string) $existing->status, $tools, $tasks->count(), $skills->count(), true);
        }
        $id = (int) DB::table('agentic_agents')->insertGetId([
            'sub_institute_id' => $inst, 'origin' => 'tenant', 'name' => $name, 'description' => mb_substr('Does the work of the ' . $role->jobrole . ': ' . trim((string) $role->description), 0, 500),
            'module' => $dept !== '' ? $dept : 'Job roles', 'sub_module' => 'Job Role', 'role' => 'job_role', 'model' => (string) config('ai.agent_builder_model', 'gemini-3.1-flash-lite'),
            'temperature' => 0.3, 'max_tokens' => 3000, 'system_prompt' => $prompt, 'tools' => json_encode($tools), 'config_schema' => json_encode(['job_role_id' => $roleId]), 'status' => 'draft',
            'created_by' => $scope->userId, 'updated_by' => $scope->userId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->view($id, $name, (string) $role->jobrole, $dept, 'draft', $tools, $tasks->count(), $skills->count(), false);
    }

    /** The person's yes: switch the agent on (deployed) or pause it. Only agents made by the engine (from a job role or a requirement) in this organisation can be changed here. @return array<string,mixed> */
    public function setActive(AiRequestScope $scope, int $agentId, bool $active): array
    {
        $row = DB::table('agentic_agents')->where('id', $agentId)->where('sub_institute_id', $scope->selectedInstituteId)->whereIn('role', ['job_role', G2gRequirementAgent::ROLE])->whereNull('deleted_at')->first(['id', 'name']);
        if ($row === null) {
            throw new InvalidArgumentException('That agent is not in this organisation.');
        }
        $status = $active ? 'deployed' : 'paused';
        DB::table('agentic_agents')->where('id', $agentId)->update(['status' => $status, 'updated_by' => $scope->userId, 'updated_at' => now()]);

        return ['id' => (int) $row->id, 'key' => 'agentic:' . $row->id, 'name' => (string) $row->name, 'status' => $status];
    }

    /** The stored agent of this organisation made by the engine (from a job role or a requirement): its role id (0 for a requirement), whether it is switched on, and the short brief it works from. @return array{job_role_id:int,active:bool,name:string,brief:string}|null */
    public function find(AiRequestScope $scope, int $agentId): ?array
    {
        $r = DB::table('agentic_agents')->where('id', $agentId)->where('sub_institute_id', $scope->selectedInstituteId)->whereIn('role', ['job_role', G2gRequirementAgent::ROLE])->whereNull('deleted_at')->first(['name', 'description', 'config_schema', 'role', 'status']);
        if ($r === null) {
            return null;
        }
        $roleId = $r->role === 'job_role' ? $this->roleIdOf($scope->selectedInstituteId, (string) $r->name, json_decode((string) $r->config_schema, true)) : 0;
        if ($r->role === 'job_role' && $roleId < 1) {
            return null;
        }

        return ['job_role_id' => $roleId, 'active' => $r->status === 'deployed', 'name' => (string) $r->name, 'brief' => 'You are "' . $r->name . '". ' . mb_substr((string) $r->description, 0, 420)
            . ' Use only this application\'s real data; never invent; ask before you add or change anything; end with what was done and what was not, with the reason.'];
    }

    public static function agentName(string $role): string
    {
        $role = mb_substr(trim($role), 0, 120);

        return preg_match('/\bagent$/i', $role) === 1 ? $role : $role . ' Agent';
    }

    /** @return list<string> the tools of the platform's own list that this role's work calls for; the knowledge base (the graph) is always there */
    private function toolsFor(string $taskText): array
    {
        $tools = ['knowledge_base'];
        foreach (['sql_query' => '/data|report|record|ticket|metric|analy|track|log\b|database/i', 'data_viz' => '/report|analy|trend|dashboard|metric|forecast/i',
            'email' => '/email|respond|reply|communicat|notify|customer|client/i', 'file_operations' => '/document|prepare|draft|policy|template|record keeping/i'] as $tool => $re) {
            if (preg_match($re, $taskText) === 1) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /** @param list<string> $tools @return array<string,mixed> */
    private function view(int $id, string $name, string $role, string $dept, string $status, array $tools, int $tasks, int $skills, bool $existed): array
    {
        return ['id' => $id, 'key' => 'agentic:' . $id, 'name' => $name, 'role' => $role, 'department' => $dept !== '' ? $dept : null, 'status' => $status, 'tools' => $tools,
            'tasks' => $tasks, 'skills' => $skills, 'already_existed' => $existed];
    }
}
