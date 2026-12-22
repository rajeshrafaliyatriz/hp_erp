<?php

namespace App\Services\Lms\Content;

use App\Domain\AI\Core\Contracts\ContentSource;
use Illuminate\Database\Query\Builder;
use App\Domain\AI\Support\ActiveRowFilter;
use Illuminate\Support\Facades\DB;

/**
 * G2G's content source: the tenant's active competencies that no course develops yet.
 *
 * "No course develops it" is read from the table the product already uses for that: `course_competency_map`
 * (written when a course is published). Nothing is stored to remember what is pending, so the list is always the real
 * state: once the writer creates a (draft) course and maps the competency, it drops out by itself, and a re-run cannot
 * generate the same competency twice.
 *
 * Only competencies a job role is mapped to (`jobrole_competency_map`) and whose role sits in a department
 * (`s_user_jobrole.department_id` -> `hrms_departments`) are returned, because a G2G course must belong to a
 * department. A competency with no such role is not guessed at: it is simply not offered.
 *
 * Mandatory role competencies come first. Read-only: this class never writes.
 */
final class G2gPendingCompetencySource implements ContentSource
{
    /** @return list<array<string,mixed>> */
    public function pending(int $tenantId, int $limit): array
    {
        $limit = max(0, $limit);
        if ($limit === 0) {
            return [];
        }

        // The competencies to work on, mandatory first, then by id so the order is stable between runs.
        $ids = $this->candidates($tenantId)
            ->select('c.id')
            ->selectRaw('MAX(jcm.is_mandatory) as mandatory')
            ->groupBy('c.id')
            ->orderByDesc('mandatory')
            ->orderBy('c.id')
            ->limit($limit)
            ->pluck('c.id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        if ($ids === []) {
            return [];
        }

        $rows = $this->candidates($tenantId)
            ->whereIn('c.id', $ids)
            ->select([
                'c.id as competency_id',
                'c.name as competency_name',
                'c.code as competency_code',
                'c.description as competency_description',
                'c.criticality as criticality',
                'jcm.jobrole_id',
                'jcm.is_mandatory',
                'jcm.required_proficiency',
                'jr.jobrole as jobrole_name',
                'd.id as department_id',
                'd.department as department_name',
            ])
            ->orderByDesc('jcm.is_mandatory')
            ->orderByDesc('jcm.required_proficiency')
            ->orderBy('d.id')
            ->orderBy('jr.id')
            ->get()
            ->groupBy('competency_id');

        $items = [];
        foreach ($ids as $id) {
            $group = $rows->get($id);
            if ($group === null || $group->isEmpty()) {
                continue;
            }

            // The course belongs to the department of the strongest mapping (mandatory, then highest proficiency).
            $first = $group->first();
            $departmentId = (int) $first->department_id;
            $inDepartment = $group->filter(static fn ($r) => (int) $r->department_id === $departmentId);

            $items[] = [
                'competency_id' => (int) $first->competency_id,
                'competency_name' => (string) $first->competency_name,
                'competency_code' => $first->competency_code,
                'competency_description' => $first->competency_description,
                'criticality' => $first->criticality,
                'department_id' => $departmentId,
                'department_name' => (string) $first->department_name,
                'jobrole_ids' => $inDepartment->pluck('jobrole_id')->map(static fn ($v) => (int) $v)->unique()->values()->all(),
                'jobrole_names' => $inDepartment->pluck('jobrole_name')->filter()->unique()->values()->all(),
                'required_proficiency' => (int) $group->max('required_proficiency'),
                'kasba' => $this->kasba($tenantId, (int) $first->competency_id),
            ];
        }

        return $items;
    }

    public function countPending(int $tenantId): int
    {
        return (int) $this->candidates($tenantId)->distinct()->count('c.id');
    }

    /** Competencies with no course, reachable through a job role that sits in a department. */
    private function candidates(int $tenantId): Builder
    {
        return DB::table('competency as c')
            ->join('jobrole_competency_map as jcm', function ($join) use ($tenantId) {
                $join->on('jcm.competency_id', '=', 'c.id')
                    ->where('jcm.sub_institute_id', '=', $tenantId);
            })
            ->join('s_user_jobrole as jr', function ($join) use ($tenantId) {
                $join->on('jr.id', '=', 'jcm.jobrole_id')
                    ->where('jr.sub_institute_id', '=', $tenantId)
                    ->whereNull('jr.deleted_at');
            })
            ->join('hrms_departments as d', function ($join) use ($tenantId) {
                $join->on('d.id', '=', 'jr.department_id')
                    ->where('d.sub_institute_id', '=', $tenantId)
                    ->whereNull('d.deleted_at');
            })
            ->where('c.sub_institute_id', $tenantId)
            // `competency.status` is 'active' | 'draft' | 'published' | '1' depending on the tenant, so ask "not retired", never
            // "is active" (see ActiveRowFilter). Filtered in a sub-query so the unqualified `status` column is not ambiguous.
            ->whereIn('c.id', function ($sub) {
                $sub->select('id')->from('competency');
                ActiveRowFilter::apply($sub, 'competency');
            })
            ->whereNull('c.deleted_at')
            ->whereNotExists(function ($q) use ($tenantId) {
                $q->select(DB::raw(1))
                    ->from('course_competency_map as ccm')
                    ->whereColumn('ccm.competency_id', 'c.id')
                    ->where('ccm.sub_institute_id', $tenantId);
            });
    }

    /** The K/S/A/B/A items under a competency, as the label the author sees. */
    private function kasba(int $tenantId, int $competencyId): array
    {
        return DB::table('competency_kasba_item')
            ->where('sub_institute_id', $tenantId)
            ->where('competency_id', $competencyId)
            ->whereNotNull('item_label')
            ->orderBy('id')
            ->limit(25)
            ->get(['kasba_type', 'item_label'])
            ->map(static fn ($r) => ['type' => (string) $r->kasba_type, 'label' => (string) $r->item_label])
            ->all();
    }
}
