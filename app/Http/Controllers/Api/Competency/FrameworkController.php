<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMatrixGate;
use App\Support\Competency\ApprovalGate;
use App\Support\Competency\CompetencyNames;
use App\Support\Competency\FrameworkAdoption;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * CRUD for competency frameworks (s_competency_frameworks). Backs the
 * "Create Framework" quick action and the Framework Mapping screen.
 */
class FrameworkController extends Controller
{
    use ResolvesCompetencyContext;

    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $perPage = min(max((int) $request->input('per_page', 15), 1), 200);
        $page = max((int) $request->input('page', 1), 1);

        $query = DB::table('s_competency_frameworks')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at');

        if ($status = $this->activeFilter($request->input('status'))) {
            $query->where('status', $status);
        }
        if ($search = $this->activeFilter($request->input('search'))) {
            $query->where('name', 'like', "%{$search}%");
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->forPage($page, $perPage)->get();

        return response()->json([
            'status'     => 1,
            'message'    => 'Frameworks fetched successfully',
            'data'       => $rows,
            'pagination' => [
                'page'      => $page,
                'per_page'  => $perPage,
                'total'     => $total,
                'last_page' => (int) max(ceil($total / $perPage), 1),
            ],
        ]);
    }

    /**
     * THE FRAMEWORK'S LINK TO A JOB ROLE, RESOLVED TO AN ID.
     *
     * ── WHY THIS EXISTS ─────────────────────────────────────────────────────
     *
     * `s_competency_frameworks.jobrole` is a TEXT column holding the role's
     * NAME, while its sibling `department_id` is already a proper id - so the
     * name was the odd one out, not a house style. A name is not a key: rename
     * the role and the framework quietly stops pointing at it, and two roles
     * sharing a name inside one organisation cannot be told apart. This was the
     * last place in the capability chain still keyed that way.
     *
     * ── THE PRECEDENCE ──────────────────────────────────────────────────────
     *
     *   1. an explicit `jobrole_id`, IF the tenant owns it
     *   2. otherwise the name, IF it resolves to exactly one live role
     *   3. otherwise NULL
     *
     * ── IT REFUSES TO GUESS, AND THAT IS THE POINT ──────────────────────────
     *
     * An ambiguous name yields NULL rather than the first match. The backfill
     * migration made the same choice and left 2 of 32 frameworks unkeyed - both
     * "Head of Treasury", which exists twice in tenant 1. A coin-toss link that
     * looks authoritative is worse than a visibly missing one: the earlier
     * name-matched provenance backfill resolved 5,470 rows by guessing and none
     * of them can now be trusted.
     *
     * ── THE OWNERSHIP CHECK IS NOT OPTIONAL ─────────────────────────────────
     *
     * Whitelisting an id column without it is how a tenant-1 caller could attach
     * a task to tenant 2's role - a hole I opened and then found by testing when
     * `jobrole_id` was added to job role tasks. The foreign key added alongside
     * this enforces EXISTENCE only, never tenancy, so this check is the guard
     * that actually keeps organisations apart.
     */
    private function resolveJobroleId(Request $request, int $subInstituteId): ?int
    {
        $explicit = $request->input('jobrole_id');

        if ($explicit !== null && $explicit !== '') {
            $owned = DB::table('s_user_jobrole')
                ->where('id', (int) $explicit)
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->exists();

            return $owned ? (int) $explicit : null;
        }

        $name = trim((string) $request->input('jobrole', ''));
        if ($name === '') {
            return null;
        }

        // limit(2) is enough to tell "exactly one" from "more than one", and
        // avoids dragging back every namesake just to count them.
        $matches = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(TRIM(jobrole)) = ?', [mb_strtolower($name)])
            ->limit(2)
            ->pluck('id');

        return $matches->count() === 1 ? (int) $matches->first() : null;
    }

    /**
     * A level EXACTLY as written: 1-5 as a number or as text ('3', ' 3 ', 'Level 3'), nothing else. Unlike normaliseProficiency (which keeps only the digits, so '-1' reads as 1 and
     * '2.5' as 25), this refuses anything it cannot read as itself - used where a level is SAVED and a wrong one must be an error, not a different number.
     */
    private function exactLevel($value): ?int
    {
        if (is_int($value)) {
            return ($value >= 1 && $value <= 5) ? $value : null;
        }
        if (is_string($value) && preg_match('/^\s*(?:level\s*)?([1-5])\s*$/i', $value, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * A PROFICIENCY TARGET, AS A NUMBER ON THE 1-5 SCALE.
     *
     * Accepts 3, '3' or 'Level 3' and returns 3. The string forms are tolerated
     * because this column held `varchar` until 2026_08_24_100000 and an older
     * client mid-deploy will still send 'Level 3'; normalising is what stops
     * that landing in a TINYINT column as 0.
     *
     * ANYTHING OUTSIDE 1-5 BECOMES NULL RATHER THAN BEING CLAMPED. A level the
     * scale cannot express is missing information, and rounding it into a real
     * level would invent a requirement somebody could then be measured against.
     * The measured scale is 1-5 across every operational table:
     * `s_proficiency_knowledge`/`_ability`/`_attitude`/`_behaviour` and the
     * framework targets themselves.
     */
    private function normaliseProficiency($value): ?int
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $value);
        if ($digits === '') {
            return null;
        }

        $level = (int) $digits;

        return ($level >= 1 && $level <= 5) ? $level : null;
    }

    public function store(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'name'          => 'required|string|max:191',
            'description'   => 'nullable|string',
            'version'       => 'nullable|string|max:30',
            'status'        => 'nullable|in:draft,active,archived',
            'department_id' => 'nullable|integer',
            'jobrole'       => 'nullable|string|max:191',
            // The id is what the chain resolves through. `jobrole` stays as the
            // human label and as the fallback when no id is sent.
            'jobrole_id'    => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $id = DB::table('s_competency_frameworks')->insertGetId([
            'sub_institute_id' => $context['sub_institute_id'],
            'name'             => $request->input('name'),
            'description'      => $request->input('description'),
            'version'          => $request->input('version', 'v1.0'),
            'status'           => $request->input('status', 'draft'),
            'department_id'    => $request->input('department_id'),
            'jobrole'          => $request->input('jobrole'),
            'jobrole_id'       => $this->resolveJobroleId($request, (int) $context['sub_institute_id']),
            'created_by'       => $context['user_id'],
            'updated_by'       => $context['user_id'],
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'created_framework',
            'Created framework "' . $request->input('name') . '"',
            'framework',
            $id,
            $request->input('name')
        );

        // Graph projection needs to hear about this - after the write commits,
        // not inside it, same convention as every other EventRecorder call site.
        app(\App\Services\Events\EventRecorder::class)->record(
            'framework.changed',
            (int) $context['sub_institute_id'],
            'framework',
            (int) $id,
            $context['user_id'] !== null ? (int) $context['user_id'] : null,
            [
                'name' => $request->input('name'),
                'version' => $request->input('version', 'v1.0'),
                'status' => $request->input('status', 'draft'),
            ]
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Framework created successfully',
            'data'    => ['id' => $id],
        ], 201);
    }

    public function destroy(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $existing = DB::table('s_competency_frameworks')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->first();

        if (!$existing) {
            return response()->json(['status' => 0, 'message' => 'Framework not found'], 404);
        }

        DB::table('s_competency_frameworks')->where('id', $id)->update([
            'deleted_at' => now(),
            'deleted_by' => $context['user_id'],
        ]);

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'deleted_framework',
            'Deleted framework "' . $existing->name . '"',
            'framework',
            (int) $id,
            $existing->name
        );

        return response()->json(['status' => 1, 'message' => 'Framework deleted successfully']);
    }

    /* ----------------------------------------------------------------- *
     * Show one framework with its competency items.
     * ----------------------------------------------------------------- */
    public function show(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $framework = DB::table('s_competency_frameworks')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->first();

        if (!$framework) {
            return response()->json(['status' => 0, 'message' => 'Framework not found'], 404);
        }

        $framework->items = $this->frameworkItems($context['sub_institute_id'], (int) $id);

        return response()->json([
            'status'  => 1,
            'message' => 'Framework fetched successfully',
            'data'    => $framework,
        ]);
    }

    /* ----------------------------------------------------------------- *
     * Update framework metadata.
     * ----------------------------------------------------------------- */
    public function update(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $framework = DB::table('s_competency_frameworks')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->first();

        if (!$framework) {
            return response()->json(['status' => 0, 'message' => 'Framework not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name'          => 'required|string|max:191',
            'description'   => 'nullable|string',
            'version'       => 'nullable|string|max:30',
            'status'        => 'nullable|in:draft,active,archived',
            'department_id' => 'nullable|integer',
            'jobrole'       => 'nullable|string|max:191',
            // The id is what the chain resolves through. `jobrole` stays as the
            // human label and as the fallback when no id is sent.
            'jobrole_id'    => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $update = [
            'name'          => $request->input('name'),
            'description'   => $request->input('description'),
            'version'       => $request->input('version', $framework->version),
            'status'        => $request->input('status', $framework->status),
            'department_id' => $request->input('department_id'),
            'jobrole'       => $request->input('jobrole'),
            'jobrole_id'    => $this->resolveJobroleId($request, (int) $context['sub_institute_id']),
        ];

        DB::table('s_competency_frameworks')->where('id', $id)->update($update + [
            'updated_by'    => $context['user_id'],
            'updated_at'    => now(),
        ]);

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'updated_framework',
            'Updated framework "' . $request->input('name') . '"',
            'framework',
            (int) $id,
            $request->input('name'),
            $this->diffChanges($framework, $update, [
                'name'          => 'Framework Name',
                'description'   => 'Description',
                'version'       => 'Version',
                'status'        => 'Status',
                'department_id' => 'Department',
                'jobrole'       => 'Job Role',
                'jobrole_id'    => 'Job Role (link)',
            ])
        );

        app(\App\Services\Events\EventRecorder::class)->record(
            'framework.changed',
            (int) $context['sub_institute_id'],
            'framework',
            (int) $id,
            $context['user_id'] !== null ? (int) $context['user_id'] : null,
            [
                'name' => $request->input('name'),
                'version' => $update['version'],
                'status' => $update['status'],
            ]
        );

        return response()->json(['status' => 1, 'message' => 'Framework updated successfully', 'data' => ['id' => (int) $id]]);
    }

    /* ----------------------------------------------------------------- *
     * Clone a framework (metadata + items) as a fresh draft.
     * ----------------------------------------------------------------- */
    public function clone(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $source = DB::table('s_competency_frameworks')
            ->where('id', $id)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first();

        if (!$source) {
            return response()->json(['status' => 0, 'message' => 'Framework not found'], 404);
        }

        $name = $request->input('name') ?: ($source->name . ' (Copy)');

        $newId = DB::table('s_competency_frameworks')->insertGetId([
            'sub_institute_id' => $sid,
            'name'             => $name,
            'description'      => $source->description,
            'version'          => 'v1.0',
            'status'           => 'draft',
            'department_id'    => $source->department_id,
            'jobrole'          => $source->jobrole,
            // Carried too, or a clone would keep the label and silently lose the
            // link - leaving a copy that looks role-scoped and resolves to nothing.
            // Safe to copy directly: a clone is always within the same tenant.
            'jobrole_id'       => $source->jobrole_id ?? null,
            'created_by'       => $context['user_id'],
            'updated_by'       => $context['user_id'],
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $items = DB::table('s_competency_framework_items')
            ->where('framework_id', $id)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->get();

        foreach ($items as $item) {
            DB::table('s_competency_framework_items')->insert([
                'sub_institute_id'     => $sid,
                'framework_id'         => $newId,
                'competency_id'        => $item->competency_id,
                'required_proficiency' => $item->required_proficiency,
                'created_by'           => $context['user_id'],
                'created_at'           => now(),
                'updated_at'           => now(),
            ]);
        }

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'cloned_framework',
            'Cloned framework "' . $source->name . '" as "' . $name . '"',
            'framework',
            (int) $newId,
            $name
        );

        $actor = $context['user_id'] !== null ? (int) $context['user_id'] : null;

        app(\App\Services\Events\EventRecorder::class)->record(
            'framework.changed',
            $sid,
            'framework',
            (int) $newId,
            $actor,
            ['name' => $name, 'version' => 'v1.0', 'status' => 'draft']
        );

        // Each copied item is a genuinely new edge on the NEW framework node,
        // not a resync of the source's - so each gets its own add event.
        foreach ($items as $item) {
            app(\App\Services\Events\EventRecorder::class)->record(
                'framework_item.changed',
                $sid,
                'framework',
                (int) $newId,
                $actor,
                [
                    'action' => 'add',
                    'competency_id' => (int) $item->competency_id,
                    'required_proficiency' => $item->required_proficiency,
                ]
            );
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Framework cloned successfully',
            'data'    => ['id' => (int) $newId, 'name' => $name],
        ], 201);
    }

    /* ----------------------------------------------------------------- *
     * Framework items (competency -> required proficiency).
     * ----------------------------------------------------------------- */
    public function items(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Framework items fetched successfully',
            'data'    => $this->frameworkItems($context['sub_institute_id'], (int) $id),
        ]);
    }

    public function storeItem(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        /*
         * `required_proficiency` IS A LEVEL ON A 1-5 SCALE, NOT A SENTENCE.
         *
         * It was validated as `string|max:50` and written raw, so this column
         * held 'Level 3' while `jobrole_competency_map.required_proficiency`
         * held the integer 3 for the identical idea. Two incompatible types for
         * one concept is why a framework's target could never be compared to,
         * defaulted into, or reconciled against a role's target - the broken
         * link between frameworks and job roles.
         *
         * The column is now TINYINT (2026_08_24_100000). `string` is still
         * accepted so an older client sending 'Level 3' is not rejected mid-
         * deploy, but it is NORMALISED below rather than stored as written.
         */
        $validator = Validator::make($request->all(), [
            'competency_id'        => 'required|integer|min:1',
            'required_proficiency' => 'nullable',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $framework = DB::table('s_competency_frameworks')
            ->where('id', $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();
        if (!$framework) {
            return response()->json(['status' => 0, 'message' => 'Framework not found'], 404);
        }

        $competencyId = (int) $request->input('competency_id');

        /*
         * P1 (owner decision 4, 7 Dec 2026): THIS ROW IS A MEMBER'S DEFAULT LEVEL, so it is written only for a MEMBER - a live competency of THIS organisation that is filed under THIS
         * framework (`competency.framework_id`, the one membership source: FrameworkAdoption). A row for anything else is an orphan that no screen reads, and it used to be accepted for any
         * integer, including another organisation's competency.
         */
        $isMember = DB::table('competency')
            ->where('id', $competencyId)
            ->where('sub_institute_id', $sid)
            ->where('framework_id', (int) $id)
            ->whereNull('deleted_at')
            ->exists();
        if (!$isMember) {
            return response()->json([
                'status'  => 0,
                'message' => 'That competency is not filed under this framework, so it cannot have a default level here. File it under the framework in the Competency Library first.',
            ], 422);
        }

        /*
         * THE LEVEL: sent (a number 1-5, 'Level 3' from an older client, or null / '' for "no default") or LEFT OUT. A level that is sent and is not on the 1-5 scale is REFUSED: it used to be
         * stored as "no default" and answered "saved", which is silent data loss. A request that leaves the key out keeps the level the row already holds.
         */
        $levelSent = array_key_exists('required_proficiency', $request->all());
        $rawLevel  = $request->input('required_proficiency');
        $required  = $this->exactLevel($rawLevel);
        if ($levelSent && $required === null && $rawLevel !== null && $rawLevel !== '' && $rawLevel !== []) {
            return response()->json([
                'status'  => 0,
                'message' => 'Choose a level from 1 to 5, or leave it empty for no default level.',
            ], 422);
        }

        $existing = DB::table('s_competency_framework_items')
            ->where('framework_id', $id)
            ->where('competency_id', $competencyId)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first();

        if ($existing && !$levelSent) {
            $required = $existing->required_proficiency !== null ? (int) $existing->required_proficiency : null;
        }

        if ($existing) {
            DB::table('s_competency_framework_items')->where('id', $existing->id)->update([
                'required_proficiency' => $required,
                'updated_at'           => now(),
            ]);
            $itemId = (int) $existing->id;
        } else {
            $itemId = DB::table('s_competency_framework_items')->insertGetId([
                'sub_institute_id'     => $sid,
                'framework_id'         => (int) $id,
                'competency_id'        => $competencyId,
                'required_proficiency' => $required,
                'created_by'           => $context['user_id'],
                'created_at'           => now(),
                'updated_at'           => now(),
            ]);
        }

        // QF3: resolved inside this organisation (competency or skill, see CompetencyNames) - it used to be the bare-id skills lookup.
        $competencyName = CompetencyNames::resolve((int) $sid, $competencyId, now());

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            $existing ? 'updated_framework_item' : 'added_framework_item',
            ($existing ? 'Updated' : 'Added') . ' competency "' . ($competencyName ?: ('#' . $competencyId))
                . '" in framework "' . $framework->name . '"',
            'framework_item',
            $itemId,
            $competencyName ?: ('Competency #' . $competencyId),
            $existing
                ? $this->diffChanges(
                    $existing,
                    ['required_proficiency' => $required],
                    ['required_proficiency' => 'Required Proficiency']
                )
                : null
        );

        app(\App\Services\Events\EventRecorder::class)->record(
            'framework_item.changed',
            $sid,
            'framework',
            (int) $id,
            $context['user_id'] !== null ? (int) $context['user_id'] : null,
            [
                'action' => 'add',
                'competency_id' => $competencyId,
                'required_proficiency' => $required,
            ]
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Framework item saved successfully',
            'data'    => ['id' => $itemId, 'competency_id' => $competencyId, 'required_proficiency' => $required],
        ], 201);
    }

    public function destroyItem(Request $request, $id, $itemId)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $item = DB::table('s_competency_framework_items')
            ->where('id', $itemId)
            ->where('framework_id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->first();

        if (!$item) {
            return response()->json(['status' => 0, 'message' => 'Framework item not found'], 404);
        }

        DB::table('s_competency_framework_items')->where('id', $itemId)->update([
            'deleted_at' => now(),
        ]);

        $competencyName = CompetencyNames::resolve((int) $context['sub_institute_id'], $item->competency_id, $item->created_at ?? null);
        $frameworkName = DB::table('s_competency_frameworks')->where('id', $id)->value('name');

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'deleted_framework_item',
            'Removed competency "' . ($competencyName ?: ('#' . $item->competency_id))
                . '" from framework "' . ($frameworkName ?: ('#' . $id)) . '"',
            'framework_item',
            (int) $itemId,
            $competencyName ?: ('Competency #' . $item->competency_id)
        );

        app(\App\Services\Events\EventRecorder::class)->record(
            'framework_item.changed',
            (int) $context['sub_institute_id'],
            'framework',
            (int) $id,
            $context['user_id'] !== null ? (int) $context['user_id'] : null,
            [
                'action' => 'remove',
                'competency_id' => (int) $item->competency_id,
            ]
        );

        return response()->json(['status' => 1, 'message' => 'Framework item removed successfully']);
    }

    /* ----------------------------------------------------------------- *
     * Per-category weighting (s_competency_framework_weights).
     * ----------------------------------------------------------------- */
    public function weights(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        // All approved categories in the catalog, so every category can be weighted.
        $categories = DB::table('s_users_skills')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('approve_status', 'Approved')
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->select('category', DB::raw('COUNT(*) as c'))
            ->groupBy('category')
            ->orderByDesc('c')
            ->pluck('category')
            ->all();

        $saved = DB::table('s_competency_framework_weights')
            ->where('sub_institute_id', $sid)
            ->where('framework_id', (int) $id)
            ->whereNull('deleted_at')
            ->pluck('weight', 'category')
            ->all();

        $rows = [];
        foreach ($categories as $category) {
            $rows[] = [
                'category' => $category,
                'weight'   => isset($saved[$category]) ? (float) $saved[$category] : 0.0,
            ];
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Weighting fetched successfully',
            'data'    => $rows,
        ]);
    }

    public function saveWeights(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'weights'            => 'required|array',
            'weights.*.category' => 'required|string|max:191',
            'weights.*.weight'   => 'required|numeric|min:0|max:100',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // Each category that actually moved becomes one line of the audit
        // entry's Change Summary, so a re-weighting reads as a single event.
        $changes = [];

        foreach ($request->input('weights') as $row) {
            $category = $row['category'];
            $weight = (float) $row['weight'];

            $existing = DB::table('s_competency_framework_weights')
                ->where('sub_institute_id', $sid)
                ->where('framework_id', (int) $id)
                ->where('category', $category)
                ->whereNull('deleted_at')
                ->first();

            if ($existing) {
                if ((float) $existing->weight !== $weight) {
                    $changes[] = [
                        'field' => 'weight:' . $category,
                        'label' => $category . ' Weight',
                        'old'   => $existing->weight . '%',
                        'new'   => $weight . '%',
                    ];
                }

                DB::table('s_competency_framework_weights')->where('id', $existing->id)->update([
                    'weight'     => $weight,
                    'updated_by' => $context['user_id'],
                    'updated_at' => now(),
                ]);
            } else {
                $changes[] = [
                    'field' => 'weight:' . $category,
                    'label' => $category . ' Weight',
                    'old'   => null,
                    'new'   => $weight . '%',
                ];

                DB::table('s_competency_framework_weights')->insert([
                    'sub_institute_id' => $sid,
                    'framework_id'     => (int) $id,
                    'category'         => $category,
                    'weight'           => $weight,
                    'created_by'       => $context['user_id'],
                    'updated_by'       => $context['user_id'],
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }
        }

        $frameworkName = DB::table('s_competency_frameworks')->where('id', $id)->value('name');

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'updated_framework_weights',
            'Updated category weighting for "' . ($frameworkName ?: ('framework #' . $id)) . '"',
            'framework_weight',
            (int) $id,
            $frameworkName ?: ('Framework #' . $id),
            $changes
        );

        return response()->json(['status' => 1, 'message' => 'Weighting saved successfully']);
    }

    /* ----------------------------------------------------------------- *
     * FO9 (DEC3 = A, 7 Dec 2026): a role ADOPTS a framework. Two steps: a preview that writes nothing, then an apply that adds only what the person confirmed.
     *
     * Membership is `competency.framework_id`; a target row only carries a member's optional default level (see App\Support\Competency\FrameworkAdoption).
     * The preview is a GET, which the frozen-route sanity test cannot lock by route, so BOTH calls ask the matrix lock themselves (the add right on Competency Framework,
     * an administrator always passing); the apply route carries the same `capgate` as well, as every other framework write does.
     * Requirements are written ONLY through RoleCompetencyMapController::appendMissing - the one writer of `jobrole_competency_map` - which never changes a row that exists.
     * ----------------------------------------------------------------- */

    /**
     * The lock, the framework and the role, in the order that leaks nothing: lock (403) -> framework of THIS organisation (404) -> the role id is given (422) -> role of THIS organisation (404).
     *
     * @return array{0: array{sub_institute_id:int, user_id:int|null}, 1: int, 2: object, 3: object}|\Symfony\Component\HttpFoundation\Response
     */
    private function adoptionTarget(Request $request, $id)
    {
        // `handle` wants a Response back from "the rest of the request": a 204 means the lock let the call through (a refusal is 401 / 403 / 500, never 204)
        $lock = (new RequireMatrixGate())->handle($request, fn () => response()->noContent(), FrameworkAdoption::LOCK);
        if ($lock->getStatusCode() !== 204) {
            return $lock;
        }

        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        $framework = DB::table('s_competency_frameworks')
            ->where('id', (int) $id)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first();
        if (!$framework) {
            return response()->json(['status' => 0, 'message' => 'Framework not found'], 404);
        }

        $validator = Validator::make($request->all(), ['jobrole_id' => 'required|integer|min:1']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => 'Choose the job role that should adopt this framework.', 'errors' => $validator->errors()], 422);
        }

        $role = DB::table('s_user_jobrole')
            ->where('id', (int) $request->input('jobrole_id'))
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first(['id', 'jobrole']);
        if (!$role) {
            return response()->json(['status' => 0, 'message' => 'Job role not found.'], 404);
        }

        return [$context, $sid, $framework, $role];
    }

    /**
     * What adopting would do: the framework's members of THIS organisation, their default levels, what the role already requires, and what the approval gate would refuse.
     *
     * @return array{0: array<string,mixed>, 1: int}  the FrameworkAdoption::preview() answer and the number of members that can be offered (archived ones are not)
     */
    private function adoptionPreview(int $sid, object $framework, int $roleId): array
    {
        $members = DB::table('competency')
            ->where('sub_institute_id', $sid)
            ->where('framework_id', (int) $framework->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'approve_status', 'framework_id'])
            ->map(fn ($c) => (array) $c)
            ->all();

        $keyed = [];
        foreach ($members as $m) {
            $keyed[(int) $m['id']] = $m;
        }
        $items = DB::table('s_competency_framework_items')
            ->where('sub_institute_id', $sid)
            ->where('framework_id', (int) $framework->id)
            ->whereNull('deleted_at')
            ->get(['framework_id', 'competency_id', 'required_proficiency']);

        $defaults = [];
        foreach (FrameworkAdoption::defaults($keyed, $items) as $key => $level) {
            $defaults[(int) substr($key, strpos($key, ':') + 1)] = $level;
        }

        $held = DB::table('jobrole_competency_map')
            ->where('sub_institute_id', $sid)
            ->where('jobrole_id', $roleId)
            ->pluck('required_proficiency', 'competency_id')
            ->all();

        $unusable = [];
        foreach (ApprovalGate::unusable($sid, array_values(array_diff(array_keys($keyed), array_keys($held)))) as $blocked) {
            $unusable[(int) $blocked['id']] = $blocked['reason'];
        }

        $preview = FrameworkAdoption::preview($members, $defaults, $held, $unusable);

        return [$preview, count($preview['proposals']) + count($preview['already_required'])];
    }

    /**
     * Why this framework cannot be adopted, or null when it is ACTIVE (P1, 7 Dec 2026). `status` is draft | active | archived; anything else, including nothing, is not active.
     * Said in the words of the state, with what to do about it.
     */
    private function notActiveSentence($status): ?string
    {
        return match (strtolower(trim((string) $status))) {
            'active'   => null,
            'draft'    => 'This framework is still a draft, so no role can adopt it yet. Set its status to active first.',
            'archived' => 'This framework is archived, so no role can adopt it. Set its status to active first.',
            default    => 'This framework has no status set, so no role can adopt it. Set its status to active first.',
        };
    }

    /** How many active people hold the role (deleted and inactive people are not counted). */
    private function peopleInRole(int $sid, int $roleId): int
    {
        return (int) DB::table('tbluser')
            ->where('sub_institute_id', $sid)
            ->where('jobtitle_id', $roleId)
            ->whereNull('deleted_at')
            ->where('status', 1)
            ->count();
    }

    /** GET /competency/frameworks/{id}/adopt-preview?jobrole_id= - writes nothing. */
    public function adoptPreview(Request $request, $id)
    {
        $target = $this->adoptionTarget($request, $id);
        if (!is_array($target)) {
            return $target;
        }
        [, $sid, $framework, $role] = $target;

        [$preview, $active] = $this->adoptionPreview($sid, $framework, (int) $role->id);
        $message = FrameworkAdoption::nothingToAdd((string) $framework->status, $active, $preview);

        // P1 (owner decision 4, 7 Dec 2026): only an ACTIVE framework can be adopted. Anything else is a sentence, never a table somebody could tick.
        $notActive = $this->notActiveSentence($framework->status);
        if ($notActive !== null) {
            $preview = FrameworkAdoption::preview([], [], [], []);
            $message = $notActive;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Adoption preview fetched successfully',
            'data'    => [
                'framework'      => [
                    'id'         => (int) $framework->id,
                    'name'       => $framework->name,
                    'status'     => $framework->status,
                    'jobrole_id' => $framework->jobrole_id !== null ? (int) $framework->jobrole_id : null,
                ],
                'role'           => ['id' => (int) $role->id, 'name' => $role->jobrole],
                'people_in_role' => $this->peopleInRole($sid, (int) $role->id),
                'adoptable'      => $message === null,
                'message'        => $message,
                'members'        => $active,
            ] + $preview,
        ]);
    }

    /**
     * POST /competency/frameworks/{id}/adopt   { jobrole_id, competency_ids: [...] }
     *
     * Adds the confirmed members as requirements at the framework's own default level and nothing else: it never changes or removes a requirement the role has, never writes a level the
     * framework did not give, and refuses the WHOLE call (nothing written) when one id is outside the framework, archived, or has no default level. A second call with the same ids adds
     * nothing and records nothing. One audit row per call that added something.
     */
    public function adopt(Request $request, $id)
    {
        $target = $this->adoptionTarget($request, $id);
        if (!is_array($target)) {
            return $target;
        }
        [$context, $sid, $framework, $role] = $target;

        $validator = Validator::make($request->all(), ['competency_ids' => 'required|array|min:1', 'competency_ids.*' => 'integer|min:1']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => 'Choose at least one competency to add.', 'errors' => $validator->errors()], 422);
        }

        // P1 (owner decision 4, 7 Dec 2026): only an ACTIVE framework can be adopted (it used to be "anything but archived").
        $notActive = $this->notActiveSentence($framework->status);
        if ($notActive !== null) {
            return response()->json(['status' => 0, 'message' => $notActive], 422);
        }

        [$preview, $active] = $this->adoptionPreview($sid, $framework, (int) $role->id);
        if ($active === 0) {
            return response()->json(['status' => 0, 'message' => FrameworkAdoption::nothingToAdd((string) $framework->status, 0, $preview)], 422);
        }

        $asked = array_values(array_unique(array_map('intval', (array) $request->input('competency_ids'))));
        $names = DB::table('competency')->where('sub_institute_id', $sid)->whereIn('id', $asked)->pluck('name', 'id')->all();
        $chosen = FrameworkAdoption::select($asked, $preview, $names);
        if ($chosen['refusal'] !== null) {
            return response()->json(['status' => 0, 'message' => $chosen['refusal']], 422);
        }

        $actor = $context['user_id'] !== null ? (int) $context['user_id'] : null;
        $written = ['refusal' => null, 'added' => [], 'skipped' => []];
        if ($chosen['add'] !== []) {
            $written = app(RoleCompetencyMapController::class)->appendMissing(
                $sid,
                (int) $role->id,
                $actor,
                array_map(fn ($a) => ['competency_id' => $a['competency_id'], 'required_proficiency' => $a['level']], $chosen['add'])
            );
            if ($written['refusal'] !== null) {
                return response()->json($written['refusal']['body'], $written['refusal']['status']);
            }
        }

        $levelOf = [];
        foreach ($chosen['add'] as $a) {
            $levelOf[$a['competency_id']] = $a;
        }
        $added = array_map(fn ($w) => [
            'id'            => $w['id'],
            'competency_id' => $w['competency_id'],
            'name'          => $levelOf[$w['competency_id']]['name'] ?? ($names[$w['competency_id']] ?? null),
            'level'         => $w['required_proficiency'],
        ], $written['added']);

        // already there: the ones the preview saw held, plus any that appeared between the preview and this write
        $there = array_values(array_unique(array_merge($chosen['already'], $written['skipped'])));
        $alreadyThere = array_map(fn ($c) => ['competency_id' => $c, 'name' => $names[$c] ?? null], $there);

        if ($added !== []) {
            $list = implode(', ', array_map(fn ($a) => $a['name'] . ' at level ' . $a['level'], $added));
            $this->logCompetencyActivity(
                $sid,
                $context['user_id'],
                'adopted_framework',
                'Adopted framework "' . $framework->name . '" for role "' . $role->jobrole . '": added ' . count($added) . ' requirement' . (count($added) === 1 ? '' : 's') . ' (' . $list . ').',
                'framework',
                (int) $framework->id,
                $framework->name,
                array_map(fn ($a) => ['field' => 'requirement', 'label' => (string) $a['name'], 'old' => null, 'new' => 'Level ' . $a['level']], $added)
            );
        }

        return response()->json([
            'status'  => 1,
            'message' => $added === []
                ? 'Nothing to add: ' . $role->jobrole . ' already requires these competencies.'
                : 'Added ' . count($added) . ' requirement' . (count($added) === 1 ? '' : 's') . ' to ' . $role->jobrole . ' from the framework "' . $framework->name . '".',
            'data'    => [
                'framework'      => ['id' => (int) $framework->id, 'name' => $framework->name],
                'role'           => ['id' => (int) $role->id, 'name' => $role->jobrole],
                'added'          => $added,
                'already_there'  => $alreadyThere,
                'people_in_role' => $this->peopleInRole($sid, (int) $role->id),
            ],
        ], $added === [] ? 200 : 201);
    }

    /* ----------------------------------------------------------------- *
     * Shared: framework items with the name (and category columns) of the row each saved id points at.
     *
     * QF3: this used to LEFT JOIN `s_users_skills` on the bare competency id, so every tenant-6 item showed an unrelated skill of ANOTHER organisation (and that
     * skill's category). CompetencyNames resolves each id inside this organisation - competency or skill - by the rule documented on that class.
     * ----------------------------------------------------------------- */
    private function frameworkItems(int $sid, int $frameworkId): array
    {
        $rows = DB::table('s_competency_framework_items')
            ->where('framework_id', $frameworkId)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->get(['id', 'competency_id', 'required_proficiency', 'created_at']);

        $found = CompetencyNames::lookupMany(
            $sid,
            $rows->map(fn ($r) => ['id' => $r->competency_id, 'saved_at' => $r->created_at])->all()
        );

        return $rows
            ->map(fn ($r, $i) => [
                'id'                   => (int) $r->id,
                'competency_id'        => (int) $r->competency_id,
                'competency_name'      => $found[$i]['name'],
                'category'             => $found[$i]['category'],
                'sub_category'         => $found[$i]['sub_category'],
                'competency_type'      => $found[$i]['competency_type'],
                'required_proficiency' => $r->required_proficiency,
            ])
            // same order as before (category, then name), now in PHP because the two columns come from different tables
            ->sortBy(fn ($r) => [mb_strtolower((string) $r['category']), mb_strtolower((string) $r['competency_name'])])
            ->values()
            ->all();
    }
}
