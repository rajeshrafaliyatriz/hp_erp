<?php

namespace App\Services\Lms\Builder\CourseSources;

use Illuminate\Support\Facades\DB;

/** The Competency module: one draft course per competency that no course develops yet ("covered" = a course_competency_map row). */
final class CompetencySource implements CourseSource
{
    private const DEAD = ['archived', 'retired', 'inactive', 'deprecated'];

    public function key(): string
    {
        return 'competency';
    }

    public function label(): string
    {
        return 'Competencies';
    }

    public function noun(): string
    {
        return 'competency';
    }

    public function describe(): string
    {
        return 'The Competency module: the competencies the organisation defined, with their proficiency levels and the job roles that need them.';
    }

    public function tables(): array
    {
        return ['competency', 'course_competency_map', 'jobrole_competency_map', 'competency_proficiency_levels', 's_user_jobrole', 'hrms_departments'];
    }

    public function items(int $inst): array
    {
        $rows = DB::table('competency')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotIn('status', self::DEAD)
            ->orderBy('id')->get(['id', 'name', 'description', 'code', 'competency_type', 'criticality', 'framework_id', 'created_at']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'description' => (string) ($r->description ?? ''), 'code' => (string) ($r->code ?? ''),
                'type' => (string) ($r->competency_type ?? ''), 'criticality' => (string) ($r->criticality ?? ''), 'framework_id' => (int) ($r->framework_id ?? 0),
                'created_at' => $r->created_at !== null ? (string) $r->created_at : null, 'attrs' => []];
        }

        return $out;
    }

    public function courseMap(int $inst): array
    {
        return DB::table('course_competency_map')->where('sub_institute_id', $inst)->selectRaw('competency_id, min(course_id) as course_id')->groupBy('competency_id')
            ->pluck('course_id', 'competency_id')->map(static fn ($v) => (int) $v)->all();
    }

    public function context(int $inst, array $c): array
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

    public function promptLines(array $c, array $x): array
    {
        return [
            'What the organisation says it means' => (string) $c['description'], 'Competency type' => (string) $c['type'], 'Criticality' => (string) $c['criticality'],
            'Framework' => (string) ($x['framework'] ?? ''),
            'Job role it is for' => (string) ($x['jobrole'] ?? '') . (isset($x['level']) ? " (the role needs proficiency level {$x['level']} of 5)" : ''),
            'Other roles that need it' => implode(', ', array_slice(array_diff((array) ($x['roles'] ?? []), [(string) ($x['jobrole'] ?? '')]), 0, 5)),
            'Written proficiency levels' => implode(' | ', (array) ($x['levels'] ?? [])),
        ];
    }

    public function mapsAsCompetency(): bool
    {
        return true;
    }

    public function filterOptions(int $inst): array
    {
        return [];
    }

    public function matches(array $item, array $filters): bool
    {
        return true;
    }
}
