<?php

namespace App\Services\Lms\Builder\CourseSources;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The Skills module: one draft course per skill of the organisation's own skill library (`s_users_skills`). The LMS has no
 * course-to-skill map, so "already has a course" is what this automation itself made (its own record), never a guess from titles.
 * Nothing about competencies is touched: a skill course is not mapped to a competency, so it can never hide a competency that
 * still needs its own course.
 */
final class SkillSource implements CourseSource
{
    /** skill_status values that mean "do not teach this any more". */
    private const DEAD = ['Deprecated', 'Inactive'];

    public function key(): string
    {
        return 'skill';
    }

    public function label(): string
    {
        return 'Skills';
    }

    public function noun(): string
    {
        return 'skill';
    }

    public function describe(): string
    {
        return 'The Skills module: the organisation\'s own skill library (each skill has a department, category, proficiency level, description and the job roles that use it).';
    }

    public function tables(): array
    {
        return ['s_users_skills', 's_jobrole_skills', 's_skill_knowledge_ability', 's_user_jobrole', 'hrms_departments'];
    }

    public function items(int $inst): array
    {
        $rows = DB::table('s_users_skills')->where('sub_institute_id', $inst)->whereNull('deleted_at')->where('status', 'Active')
            ->where(static function ($q) {
                $q->whereNull('approve_status')->orWhere('approve_status', 'Approved');
            })
            ->where(static function ($q) {
                $q->whereNull('skill_status')->orWhereNotIn('skill_status', self::DEAD);
            })
            ->whereNotNull('title')->where('title', '<>', '')
            ->orderBy('id')
            ->get(['id', 'title', 'description', 'skill_code', 'competency_type', 'skill_importance', 'department_id', 'category', 'sub_category', 'skill_status', 'proficiency_level', 'created_at']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'name' => trim((string) $r->title), 'description' => (string) ($r->description ?? ''), 'code' => (string) ($r->skill_code ?? ''),
                'type' => (string) ($r->competency_type ?? ''), 'criticality' => (string) ($r->skill_importance ?? ''), 'framework_id' => 0,
                'created_at' => $r->created_at !== null ? (string) $r->created_at : null,
                'attrs' => ['department_id' => (int) ($r->department_id ?? 0), 'category' => (string) ($r->category ?? ''), 'sub_category' => (string) ($r->sub_category ?? ''),
                    'skill_status' => (string) ($r->skill_status ?? ''), 'proficiency' => (string) ($r->proficiency_level ?? '')]];
        }

        return $out;
    }

    public function courseMap(int $inst): array
    {
        return [];   // no course-to-skill map exists; the automation's own record says which skills were done
    }

    public function context(int $inst, array $s): array
    {
        $attrs = (array) ($s['attrs'] ?? []);
        $deptId = (int) ($attrs['department_id'] ?? 0);
        $dept = $deptId > 0 ? DB::table('hrms_departments')->where('id', $deptId)->where('sub_institute_id', $inst)->whereNull('deleted_at')->first(['id', 'department']) : null;
        if ($dept === null) {
            return ['ok' => false, 'reason' => 'This skill has no department in this organisation, so it is not clear where the course belongs. Give the skill a department, or create the course by hand.'];
        }

        // Job roles that use the skill: the reference table is keyed by skill code; only roles this organisation really has are used.
        $roles = [];
        $primaryRole = '';
        $roleLevel = 0;
        if ($s['code'] !== '') {
            try {
                $ref = DB::table('s_jobrole_skills')->where('skill_code', $s['code'])->get(['jobrole', 'proficiency_level']);
                $names = $ref->pluck('jobrole')->map(static fn ($n) => trim((string) $n))->filter()->unique()->values()->all();
                $own = $names === [] ? collect() : DB::table('s_user_jobrole')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereIn('jobrole', $names)->orderByRaw('department_id = ? desc', [$deptId])->get(['jobrole', 'department_id']);
                $roles = $own->pluck('jobrole')->map(static fn ($n) => (string) $n)->unique()->values()->all();
                $primaryRole = $roles[0] ?? '';
                foreach ($ref as $r) {
                    if (trim((string) $r->jobrole) === $primaryRole) {
                        $roleLevel = (int) $r->proficiency_level;
                        break;
                    }
                }
            } catch (Throwable) {
                $roles = [];
            }
        }
        $levelText = $roleLevel > 0 ? $roleLevel : (int) preg_replace('/\D+/', '', (string) ($attrs['proficiency'] ?? ''));

        // What a person at each level can do, and the knowledge / abilities the skill is made of (the organisation's own rows).
        $levels = [];
        try {
            $rows = DB::table('s_skill_knowledge_ability')->where('skill_id', $s['id'])->where('sub_institute_id', $inst)->whereNull('deleted_at')
                ->orderBy('proficiency_level')->limit(40)->get(['proficiency_level', 'proficiency_description', 'classification', 'classification_item']);
            $byLevel = [];
            foreach ($rows as $r) {
                $lv = 'Level ' . trim((string) $r->proficiency_level);
                $byLevel[$lv]['d'] = trim((string) $r->proficiency_description);
                if (trim((string) $r->classification_item) !== '') {
                    $byLevel[$lv]['items'][] = trim((string) $r->classification) . ': ' . trim((string) $r->classification_item);
                }
            }
            foreach ($byLevel as $lv => $x) {
                $levels[] = "{$lv}: " . ($x['d'] ?? '') . (empty($x['items']) ? '' : ' (' . implode('; ', array_slice(array_unique($x['items']), 0, 4)) . ')');
            }
        } catch (Throwable) {
            $levels = [];
        }

        return [
            'ok' => true, 'department_id' => (int) $dept->id, 'department' => (string) $dept->department,
            'jobrole' => $primaryRole, 'level' => max(1, min(5, $levelText > 0 ? $levelText : 3)),
            'roles' => $roles, 'framework' => (string) ($attrs['category'] ?? ''), 'levels' => $levels,
        ];
    }

    public function promptLines(array $s, array $x): array
    {
        $attrs = (array) ($s['attrs'] ?? []);

        return [
            'What the organisation says it means' => (string) $s['description'], 'Skill category' => trim((string) ($attrs['category'] ?? '') . ((string) ($attrs['sub_category'] ?? '') !== '' ? ' / ' . $attrs['sub_category'] : '')),
            'Skill type' => (string) $s['type'], 'Importance' => (string) $s['criticality'], 'Skill status' => (string) ($attrs['skill_status'] ?? ''),
            'Job role it is for' => (string) ($x['jobrole'] ?? '') . ((string) ($x['jobrole'] ?? '') !== '' && isset($x['level']) ? " (proficiency level {$x['level']} of 5)" : ''),
            'Other roles that use it' => implode(', ', array_slice(array_diff((array) ($x['roles'] ?? []), [(string) ($x['jobrole'] ?? '')]), 0, 5)),
            'What a person can do at each level' => mb_substr(implode(' | ', (array) ($x['levels'] ?? [])), 0, 1500),
        ];
    }

    public function mapsAsCompetency(): bool
    {
        return false;
    }

    public function filterOptions(int $inst): array
    {
        $items = $this->items($inst);
        $deptIds = array_values(array_unique(array_filter(array_map(static fn ($i) => (int) $i['attrs']['department_id'], $items))));
        $depts = $deptIds === [] ? [] : DB::table('hrms_departments')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereIn('id', $deptIds)->orderBy('department')->get(['id', 'department'])
            ->map(static fn ($d) => ['id' => (string) $d->id, 'label' => (string) $d->department])->all();
        $cats = array_values(array_unique(array_filter(array_map(static fn ($i) => (string) $i['attrs']['category'], $items))));
        sort($cats);
        $status = array_values(array_unique(array_filter(array_map(static fn ($i) => (string) $i['attrs']['skill_status'], $items))));
        sort($status);

        return [
            'department' => ['label' => 'Department', 'options' => $depts],
            'category' => ['label' => 'Category', 'options' => array_map(static fn ($c) => ['id' => $c, 'label' => $c], $cats)],
            'skill_status' => ['label' => 'Skill status', 'options' => array_map(static fn ($c) => ['id' => $c, 'label' => $c], $status)],
        ];
    }

    public function matches(array $item, array $filters): bool
    {
        $a = (array) ($item['attrs'] ?? []);
        foreach ($filters as $k => $v) {
            $have = match ($k) {
                'department' => (string) ($a['department_id'] ?? ''),
                'category' => (string) ($a['category'] ?? ''),
                'skill_status' => (string) ($a['skill_status'] ?? ''),
                default => null,
            };
            if ($have !== null && $have !== (string) $v) {
                return false;
            }
        }

        return true;
    }
}
