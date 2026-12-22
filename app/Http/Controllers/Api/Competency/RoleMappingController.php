<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Events\EventRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The Role Mapping Matrix: competencies (rows) x job roles (columns), each cell
 * carrying the required proficiency level for that (competency, role) pair.
 *
 * Cells live in the existing tenant-scoped s_user_skill_jobrole table
 * (jobrole, skill, proficiency_level) — the same table the old frontend wrote
 * required proficiency to and that the command-center analytics count as
 * "roles mapped". There is no clean JSON CRUD for a single cell today (the only
 * existing writer is session-guarded, array-payloaded and coupled to a skill
 * upsert), so these additive endpoints provide it without touching that writer.
 */
class RoleMappingController extends Controller
{
    use \App\Http\Controllers\Concerns\ResolvesJobRoleId;

    use ResolvesCompetencyContext;

    /* ----------------------------------------------------------------- *
     * Column source: job roles ranked by how many skills they have mapped.
     * ----------------------------------------------------------------- */
    public function roles(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $perPage = min(max((int) $request->input('per_page', 8), 1), 50);
        $page = max((int) $request->input('page', 1), 1);
        $search = $this->activeFilter($request->input('search'));
        $category = $this->activeFilter($request->input('category'));

        $query = DB::table('s_user_skill_jobrole as m')
            ->where('m.sub_institute_id', $sid)
            ->whereNull('m.deleted_at')
            ->whereNotNull('m.jobrole')
            ->where('m.jobrole', '!=', '');

        // Rank only by mappings whose skill is in the chosen category.
        if ($category !== null) {
            $titles = $this->categorySkillTitles($sid, $category);
            $query->whereIn('m.skill', empty($titles) ? ['\0__none__'] : $titles);
        }
        if ($search !== null) {
            $query->where('m.jobrole', 'like', "%{$search}%");
        }

        $grouped = $query
            ->select('m.jobrole', DB::raw('COUNT(DISTINCT m.skill) as mapped_count'))
            ->groupBy('m.jobrole')
            ->orderByDesc('mapped_count')
            ->orderBy('m.jobrole');

        $all = $grouped->get();
        $total = $all->count();
        $rows = $all->forPage($page, $perPage)->values();

        // Attach a department label per role (best-effort, from s_user_jobrole).
        $roleNames = $rows->pluck('jobrole')->all();
        $departments = [];
        if (!empty($roleNames)) {
            $departments = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->whereIn('jobrole', $roleNames)
                ->select('jobrole', 'department')
                ->get()
                ->keyBy('jobrole');
        }

        $data = $rows->map(fn ($r) => [
            'jobrole'      => $r->jobrole,
            'department'   => $departments[$r->jobrole]->department ?? null,
            'mapped_count' => (int) $r->mapped_count,
        ])->all();

        return response()->json([
            'status'     => 1,
            'message'    => 'Job roles fetched successfully',
            'data'       => $data,
            'pagination' => [
                'page'      => $page,
                'per_page'  => $perPage,
                'total'     => $total,
                'last_page' => (int) max(ceil($total / $perPage), 1),
            ],
        ]);
    }

    /* ----------------------------------------------------------------- *
     * The matrix for one category across a set of selected roles.
     * ----------------------------------------------------------------- */
    public function matrix(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $category = $this->activeFilter($request->input('category'));
        $roles = $this->rolesInput($request->input('jobroles'));

        // Rows: competencies in the selected category (fallback: all approved).
        $compQuery = DB::table('s_users_skills')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('approve_status', 'Approved');
        if ($category !== null) {
            $compQuery->where('category', $category);
        }
        $competencies = $compQuery
            ->orderBy('title')
            ->limit(300)
            ->get(['id', 'title', 'description', 'category', 'sub_category', 'competency_type', 'proficiency_level'])
            ->map(fn ($c) => [
                'id'              => (int) $c->id,
                'title'           => $c->title,
                'description'     => $c->description,
                'category'        => $c->category,
                'sub_category'    => $c->sub_category,
                'competency_type' => $c->competency_type,
                'proficiency_level' => $c->proficiency_level,
            ])
            ->values();

        $titles = $competencies->pluck('title')->all();

        // Cells: existing mappings for these (role, skill) pairs.
        $cells = [];
        if (!empty($roles) && !empty($titles)) {
            $rows = DB::table('s_user_skill_jobrole')
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->whereIn('jobrole', $roles)
                ->whereIn('skill', $titles)
                ->get(['id', 'jobrole', 'skill', 'proficiency_level']);

            foreach ($rows as $row) {
                // Last write wins if duplicates exist for the same pair.
                $cells[$row->jobrole][$row->skill] = [
                    'id'    => (int) $row->id,
                    'level' => $this->normalizeLevel($row->proficiency_level),
                    'raw'   => $row->proficiency_level,
                ];
            }
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Matrix fetched successfully',
            'data'    => [
                'category'     => $category,
                'roles'        => array_values($roles),
                'competencies' => $competencies,
                'cells'        => $cells,
            ],
        ]);
    }

    /* ----------------------------------------------------------------- *
     * Set / update one cell's required proficiency.
     * ----------------------------------------------------------------- */
    public function upsertCell(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'jobrole'           => 'required|string|max:191',
            'skill'             => 'required_without:competency_id|string|max:191',
            'competency_id'     => 'required_without:skill|integer',
            'proficiency_level' => 'required|string|max:20',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $jobrole = $request->input('jobrole');
        $skill = $this->resolveSkillTitle($sid, $request->input('skill'), $request->input('competency_id'));
        if ($skill === null) {
            return response()->json(['status' => 0, 'message' => 'Competency not found'], 404);
        }
        $level = (string) $request->input('proficiency_level');

        $existing = DB::table('s_user_skill_jobrole')
            ->where('sub_institute_id', $sid)
            ->where('jobrole', $jobrole)
            ->where('skill', $skill)
            ->whereNull('deleted_at')
            ->first();

        if ($existing) {
            DB::table('s_user_skill_jobrole')->where('id', $existing->id)->update([
                'proficiency_level' => $level,
                // An untouched legacy row gets keyed the first time anyone
                // edits it, so the backlog shrinks through ordinary use as
                // well as through the backfill command.
                'jobrole_id'        => $existing->jobrole_id
                    ?: $this->jobRoleIdByName($jobrole, (int) $sid),
                'updated_by'        => $context['user_id'],
                'updated_at'        => now(),
            ]);
            $id = (int) $existing->id;
        } else {
            // Carry over the skill's catalog metadata where available.
            $skillRow = DB::table('s_users_skills')
                ->where('sub_institute_id', $sid)
                ->where('title', $skill)
                ->whereNull('deleted_at')
                ->first();

            $id = DB::table('s_user_skill_jobrole')->insertGetId([
                'jobrole'           => $jobrole,
                /*
                 * THE MATRIX WAS THE SOURCE OF THE PROBLEM, SO IT KEYS FROM NOW ON.
                 *
                 * Every one of the 84,380 live rows in this table was written
                 * name-only, which is why an id-based merge could not move any
                 * of them. New cells carry the id; the backfill handles the
                 * history. NULL where the name is ambiguous - nothing guesses.
                 */
                'jobrole_id'        => $this->jobRoleIdByName($jobrole, (int) $sid),
                'skill'             => $skill,
                'type'              => 'S',
                'proficiency_level' => $level,
                'skill_code'        => $skillRow->skill_code ?? null,
                'sub_institute_id'  => $sid,
                'created_by'        => $context['user_id'],
                'updated_by'        => $context['user_id'],
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
        }

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'mapped_role_competency',
            'Set "' . $skill . '" to level ' . $level . ' for "' . $jobrole . '"',
            'role_mapping',
            $id,
            $jobrole . ' - ' . $skill,
            $existing
                ? $this->diffChanges($existing, ['proficiency_level' => $level], ['proficiency_level' => 'Required Proficiency'])
                : null
        );

        // Graph projection. Re-read the row rather than trust either branch's
        // local variables: the insert branch above never sets skill_id, so the
        // row's own current columns are the only honest source of what is
        // actually keyed after this write.
        $fresh = DB::table('s_user_skill_jobrole')->where('id', $id)->first(['jobrole_id', 'skill_id', 'proficiency_level']);
        if ($fresh) {
            app(EventRecorder::class)->record(
                'jobrole_skill_map.changed',
                (int) $sid,
                'jobrole_skill_map',
                $fresh->jobrole_id !== null ? (int) $fresh->jobrole_id : null,
                $context['user_id'] !== null ? (int) $context['user_id'] : null,
                [
                    'action'            => 'add',
                    'jobrole_id'        => $fresh->jobrole_id !== null ? (int) $fresh->jobrole_id : null,
                    'skill_id'          => $fresh->skill_id !== null ? (int) $fresh->skill_id : null,
                    'proficiency_level' => $fresh->proficiency_level,
                ]
            );
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Mapping saved successfully',
            'data'    => ['id' => $id, 'jobrole' => $jobrole, 'skill' => $skill, 'proficiency_level' => $level],
        ]);
    }

    /* ----------------------------------------------------------------- *
     * Clear a cell (soft delete the mapping row).
     * ----------------------------------------------------------------- */
    public function deleteCell(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'jobrole'       => 'required|string|max:191',
            'skill'         => 'required_without:competency_id|string|max:191',
            'competency_id' => 'required_without:skill|integer',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $jobrole = $request->input('jobrole');
        $skill = $this->resolveSkillTitle($sid, $request->input('skill'), $request->input('competency_id'));
        if ($skill === null) {
            return response()->json(['status' => 0, 'message' => 'Competency not found'], 404);
        }

        // Captured BEFORE the soft-delete: the graph event needs to say what
        // this mapping WAS keyed to, and the row is gone (deleted_at set) by
        // the time anything downstream could ask.
        $doomed = DB::table('s_user_skill_jobrole')
            ->where('sub_institute_id', $sid)
            ->where('jobrole', $jobrole)
            ->where('skill', $skill)
            ->whereNull('deleted_at')
            ->first(['jobrole_id', 'skill_id']);

        $affected = DB::table('s_user_skill_jobrole')
            ->where('sub_institute_id', $sid)
            ->where('jobrole', $jobrole)
            ->where('skill', $skill)
            ->whereNull('deleted_at')
            ->update([
                'deleted_at' => now(),
                'deleted_by' => $context['user_id'],
            ]);

        if ($affected === 0) {
            return response()->json(['status' => 0, 'message' => 'Mapping not found'], 404);
        }

        if ($doomed && $doomed->jobrole_id !== null && $doomed->skill_id !== null) {
            app(EventRecorder::class)->record(
                'jobrole_skill_map.changed',
                (int) $sid,
                'jobrole_skill_map',
                (int) $doomed->jobrole_id,
                $context['user_id'] !== null ? (int) $context['user_id'] : null,
                [
                    'action'     => 'remove',
                    'jobrole_id' => (int) $doomed->jobrole_id,
                    'skill_id'   => (int) $doomed->skill_id,
                ]
            );
        }

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'unmapped_role_competency',
            'Cleared "' . $skill . '" from "' . $jobrole . '"',
            'role_mapping',
            null,
            $jobrole . ' - ' . $skill
        );

        return response()->json(['status' => 1, 'message' => 'Mapping cleared successfully']);
    }

    /* ----------------------------------------------------------------- *
     * Helpers
     * ----------------------------------------------------------------- */

    /** Distinct skill titles belonging to a category (for scoping). */
    private function categorySkillTitles(int $sid, string $category): array
    {
        return DB::table('s_users_skills')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('approve_status', 'Approved')
            ->where('category', $category)
            ->distinct()
            ->pluck('title')
            ->all();
    }

    /** Normalise a mixed proficiency value ("4", "Advanced") to an int 1..6 or null. */
    private function normalizeLevel($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        $map = [
            'awareness' => 1, 'basic' => 2, 'foundational' => 2, 'working knowledge' => 2,
            'intermediate' => 3, 'applied' => 3, 'applied expertise' => 3,
            'advanced' => 4, 'advanced practice' => 4,
            'expert' => 5, 'strategic' => 5, 'strategic leadership' => 5,
        ];
        return $map[strtolower(trim((string) $value))] ?? null;
    }

    /** Resolve the canonical skill title from an explicit title or a competency_id. */
    private function resolveSkillTitle(int $sid, $skill, $competencyId): ?string
    {
        if (is_string($skill) && trim($skill) !== '') {
            return trim($skill);
        }
        if (is_numeric($competencyId)) {
            $row = DB::table('s_users_skills')
                ->where('sub_institute_id', $sid)
                ->where('id', (int) $competencyId)
                ->whereNull('deleted_at')
                ->first();
            return $row->title ?? null;
        }
        return null;
    }

    /** Accept jobroles as an array or comma-separated string; drop blanks. */
    private function rolesInput($input): array
    {
        if (is_array($input)) {
            $roles = $input;
        } elseif (is_string($input) && $input !== '') {
            $roles = explode(',', $input);
        } else {
            return [];
        }

        return collect($roles)
            ->map(fn ($r) => trim((string) $r))
            ->filter(fn ($r) => $r !== '' && $r !== 'all')
            ->unique()
            ->values()
            ->all();
    }
}
