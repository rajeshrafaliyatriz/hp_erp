<?php

namespace App\Services\Lms\Builder\CourseSources;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The Job Role catalogue: one draft course per job role, built from the role's own critical work functions and tasks
 * (`s_user_jobrole_task`), the competencies mapped to it and its description. "Already has a course" is read from the LMS itself:
 * a course whose `jobrole` is this role's name (the Course Builder writes it, so courses made by hand count too).
 *
 * The tasks travel with the context (`tasks`) so the autopilot can report how many of them the course really covers.
 */
final class JobRoleSource implements CourseSource
{
    private const DEAD = ['inactive', 'archived', 'retired', 'deprecated', '0'];
    private const MAX_TASKS = 40;

    /** The role list is read once per source object (a request builds one): it is thousands of rows over a remote database, and one request asks for it several times. */
    private array $itemsMemo = [];
    private array $optionsMemo = [];

    public function key(): string
    {
        return 'jobrole';
    }

    public function label(): string
    {
        return 'Job roles';
    }

    public function noun(): string
    {
        return 'job role';
    }

    public function describe(): string
    {
        return 'The Job Role catalogue: the organisation\'s job roles, each with its department, category, critical work functions, tasks and mapped competencies.';
    }

    public function tables(): array
    {
        return ['s_user_jobrole', 's_user_jobrole_task', 'jobrole_competency_map', 'competency', 'sub_std_map', 'hrms_departments'];
    }

    public function items(int $inst): array
    {
        return $this->itemsMemo[$inst] ??= $this->readItems($inst);
    }

    private function readItems(int $inst): array
    {
        $rows = DB::table('s_user_jobrole')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotNull('jobrole')->where('jobrole', '<>', '')
            ->where(static function ($q) {
                $q->whereNull('status')->orWhereNotIn(DB::raw('lower(status)'), self::DEAD);
            })
            ->orderBy('id')->get(['id', 'jobrole', 'description', 'department_id', 'jobrole_category', 'job_level', 'created_at']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'name' => trim((string) $r->jobrole), 'description' => (string) ($r->description ?? ''), 'code' => '', 'type' => (string) ($r->jobrole_category ?? ''),
                'criticality' => (string) ($r->job_level ?? ''), 'framework_id' => 0, 'created_at' => $r->created_at !== null ? (string) $r->created_at : null,
                'attrs' => ['department_id' => (int) ($r->department_id ?? 0), 'category' => (string) ($r->jobrole_category ?? '')]];
        }

        return $out;
    }

    public function courseMap(int $inst): array
    {
        $byName = [];
        foreach (DB::table('sub_std_map')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotNull('jobrole')->where('jobrole', '<>', '')->orderBy('id')->get(['id', 'jobrole']) as $c) {
            $byName[mb_strtolower(trim((string) $c->jobrole))] ??= (int) $c->id;
        }
        $map = [];
        foreach ($this->items($inst) as $i) {
            if (isset($byName[mb_strtolower($i['name'])])) {
                $map[$i['id']] = $byName[mb_strtolower($i['name'])];
            }
        }

        return $map;
    }

    public function context(int $inst, array $r): array
    {
        $deptId = (int) ($r['attrs']['department_id'] ?? 0);
        $dept = $deptId > 0 ? DB::table('hrms_departments')->where('id', $deptId)->where('sub_institute_id', $inst)->whereNull('deleted_at')->first(['id', 'department']) : null;
        if ($dept === null) {
            return ['ok' => false, 'reason' => 'This job role has no department in this organisation, so it is not clear where the course belongs. Give the role a department, or create the course by hand.'];
        }
        $tasks = [];
        $total = 0;
        try {
            $q = DB::table('s_user_jobrole_task')->where('jobrole_id', $r['id'])->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotNull('task')->where('task', '<>', '');
            $total = (clone $q)->count();
            foreach ($q->orderBy('critical_work_function')->orderBy('id')->limit(self::MAX_TASKS)->get(['critical_work_function', 'task']) as $t) {
                $tasks[] = ['function' => trim((string) $t->critical_work_function), 'task' => trim((string) $t->task)];
            }
        } catch (Throwable) {
            $tasks = [];
        }
        $comps = [];
        $level = 3;
        try {
            $rows = DB::table('jobrole_competency_map as m')->join('competency as c', 'c.id', '=', 'm.competency_id')->where('m.sub_institute_id', $inst)->where('m.jobrole_id', $r['id'])->whereNull('c.deleted_at')
                ->orderByDesc('m.required_proficiency')->limit(12)->get(['c.name', 'm.required_proficiency']);
            foreach ($rows as $c) {
                $comps[] = trim((string) $c->name) . ' (level ' . (int) $c->required_proficiency . ')';
            }
            if ($rows->isNotEmpty()) {
                $level = max(1, min(5, (int) round($rows->avg('required_proficiency'))));
            }
        } catch (Throwable) {
            $comps = [];
        }

        return [
            'ok' => true, 'department_id' => (int) $dept->id, 'department' => (string) $dept->department, 'jobrole' => $r['name'], 'level' => $level,
            'roles' => [], 'framework' => (string) ($r['attrs']['category'] ?? ''), 'levels' => $comps,
            'tasks' => $tasks, 'tasks_total' => $total,
        ];
    }

    public function promptLines(array $r, array $x): array
    {
        $byFunction = [];
        foreach ((array) ($x['tasks'] ?? []) as $t) {
            $byFunction[$t['function'] !== '' ? $t['function'] : 'General'][] = $t['task'];
        }
        $lines = [];
        foreach ($byFunction as $fn => $tasks) {
            $lines[] = "{$fn}: " . implode('; ', $tasks);
        }

        return [
            'What the organisation says the role is' => mb_substr((string) $r['description'], 0, 1200), 'Role category' => (string) $r['type'], 'Job level' => (string) $r['criticality'],
            'Critical work functions and the tasks under each (teach a person to do these tasks)' => mb_substr(implode(' | ', $lines), 0, 5000),
            'Competencies the role needs' => implode(', ', (array) ($x['levels'] ?? [])),
        ];
    }

    public function mapsAsCompetency(): bool
    {
        return false;
    }

    public function filterOptions(int $inst): array
    {
        return $this->optionsMemo[$inst] ??= $this->readOptions($inst);
    }

    private function readOptions(int $inst): array
    {
        $items = $this->items($inst);
        $deptIds = array_values(array_unique(array_filter(array_map(static fn ($i) => (int) $i['attrs']['department_id'], $items))));
        $depts = $deptIds === [] ? [] : DB::table('hrms_departments')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereIn('id', $deptIds)->orderBy('department')->get(['id', 'department'])
            ->map(static fn ($d) => ['id' => (string) $d->id, 'label' => (string) $d->department])->all();
        $cats = array_values(array_unique(array_filter(array_map(static fn ($i) => (string) $i['attrs']['category'], $items))));
        sort($cats);
        $roles = array_map(static fn ($i) => ['id' => (string) $i['id'], 'label' => $i['name']], $items);
        usort($roles, static fn ($a, $b) => strcasecmp($a['label'], $b['label']));

        return [
            'jobrole' => ['label' => 'Job role', 'options' => $roles],
            'department' => ['label' => 'Department', 'options' => $depts],
            'category' => ['label' => 'Role category', 'options' => array_map(static fn ($c) => ['id' => $c, 'label' => $c], $cats)],
        ];
    }

    public function matches(array $item, array $filters): bool
    {
        $a = (array) ($item['attrs'] ?? []);
        foreach ($filters as $k => $v) {
            $have = match ($k) {
                'jobrole' => (string) $item['id'],
                'department' => (string) ($a['department_id'] ?? ''),
                'category' => (string) ($a['category'] ?? ''),
                default => null,
            };
            if ($have !== null && $have !== (string) $v) {
                return false;
            }
        }

        return true;
    }
}
