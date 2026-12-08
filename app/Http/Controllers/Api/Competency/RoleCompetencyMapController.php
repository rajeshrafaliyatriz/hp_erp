<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Support\Competency\ApprovalGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * SLICE 1, ITEM 3 — what a job role REQUIRES. The heart of the slice.
 *
 * Writes `jobrole_competency_map`: job role, competency, required proficiency,
 * mandatory or not.
 *
 * ─── EVERYTHING BY KEY ──────────────────────────────────────────────────────
 * NO NAME IS EVER WRITTEN INTO THIS TABLE. It has no text key at all, and that
 * is deliberate: it is what makes the rename proof (item 9) possible. Rename a
 * job role and the mapping survives, because the mapping never knew the name.
 *
 * That property is not a side effect to be preserved by care - it is enforced by
 * the schema having nowhere to put a name, and this controller must never add
 * one.
 *
 * ─── R20, THE CHAIN ─────────────────────────────────────────────────────────
 *   route      routes/api.php - /competency/role-map
 *   middleware `profile:admin,hr` on writes; RequireProfile matches exact
 *              role_key since G-AUTH-02
 *   tenant     competencyContext() -> resolveApiIdentity(). Never a request field
 *   actor      created_by from the same, never from the body (G-SEC-12)
 *
 * ─── BULK UPSERT ────────────────────────────────────────────────────────────
 * Modelled on masterSetupController's bulk `insert($insertData)` (M-03) rather
 * than written from scratch, but with the deduplication done by the database:
 * `uq_jcm (sub_institute_id, jobrole_id, competency_id)`.
 *
 * A user CAN trip that key by mapping the same competency twice, so it is
 * checked here and answered with a sentence - a raw SQLSTATE reaching a user is
 * the API failing to own its own schema.
 *
 * store() is a SYNC, not an append: competencies absent from the payload are
 * REMOVED from that role. Without it a dropped requirement would persist and
 * every later gap would include something nobody asked for.
 */
class RoleCompetencyMapController extends Controller
{
    use ResolvesCompetencyContext;

    /** What this job role requires, resolved to names for display only. */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), ['jobrole_id' => 'required|integer']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $sid = $context['sub_institute_id'];

        $rows = DB::table('jobrole_competency_map as m')
            ->join('competency as c', 'c.id', '=', 'm.competency_id')
            ->where('m.sub_institute_id', $sid)
            ->where('m.jobrole_id', $request->integer('jobrole_id'))
            ->orderBy('c.name')
            ->get([
                'm.id', 'm.competency_id', 'm.required_proficiency', 'm.is_mandatory',
                'c.name as competency_name', 'c.code as competency_code',
            ]);

        return response()->json([
            'status' => 1,
            'data'   => $rows->map(fn ($r) => [
                'id'                   => (int) $r->id,
                'competency_id'        => (int) $r->competency_id,
                // Display only. The mapping is keyed on competency_id; this name
                // is read through the join every time and never stored here.
                'competency_name'      => $r->competency_name,
                'competency_code'      => $r->competency_code,
                'required_proficiency' => (int) $r->required_proficiency,
                'is_mandatory'         => (bool) $r->is_mandatory,
            ])->values(),
        ]);
    }

    /**
     * Bulk upsert the requirements for ONE job role.
     *
     * Upsert rather than insert: re-saving a role's requirements is the ordinary
     * case, and making the caller delete first would lose the mapping on any
     * failure between the two calls.
     */
    public function store(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'jobrole_id'                    => 'required|integer',
            'items'                         => 'required|array|min:1',
            'items.*.competency_id'         => 'required|integer',
            'items.*.required_proficiency'  => 'required|integer|min:1|max:5',
            'items.*.is_mandatory'          => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $sid       = $context['sub_institute_id'];
        $actor     = $context['user_id'];
        $jobroleId = $request->integer('jobrole_id');

        // The job role must be the caller's own. Without this a mapping could be
        // hung off another tenant's role id.
        $roleOk = DB::table('s_user_jobrole')
            ->where('id', $jobroleId)
            ->where('sub_institute_id', $sid)
            ->exists();

        if (!$roleOk) {
            return response()->json(['status' => 0, 'message' => 'Job role not found.'], 404);
        }

        // uq_jcm is user-trippable: the same competency listed twice.
        $seen = [];
        foreach ($request->input('items') as $i => $item) {
            $cid = (int) $item['competency_id'];
            if (isset($seen[$cid])) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'Item ' . ($i + 1) . ' repeats a competency already in this list.',
                ], 422);
            }
            $seen[$cid] = true;
        }

        // Every competency must exist inside the caller's own tenant. Reported as
        // one message rather than failing on the first, so the user fixes the
        // whole list in one pass.
        $valid = DB::table('competency')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereIn('id', array_keys($seen))
            ->pluck('id')
            ->all();

        $unknown = array_diff(array_keys($seen), $valid);
        if ($unknown) {
            return response()->json([
                'status'  => 0,
                'message' => 'These competencies do not exist in this organisation: ' . implode(', ', $unknown),
            ], 422);
        }

        // FO10 (DEC6 = A): with the organisation's approval gate ON, a competency that is not approved cannot be ADDED to a requirement. It is judged only for the competencies this
        // role does not already require: a requirement it already holds is not re-judged, or one re-opened competency would make the whole role impossible to save. All or nothing:
        // a refusal writes nothing and records no event. With the gate OFF (the default) none of this runs and the save is exactly what it was.
        if (ApprovalGate::isOn($sid)) {
            $already = DB::table('jobrole_competency_map')
                ->where('sub_institute_id', $sid)
                ->where('jobrole_id', $jobroleId)
                ->pluck('competency_id')
                ->map(fn ($c) => (int) $c)
                ->all();

            $blocked = ApprovalGate::unusable($sid, array_values(array_diff(array_keys($seen), $already)));
            if ($blocked) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'Approval is switched on for this organisation, so only approved competencies can be added as a requirement. Not approved: '
                        . implode(', ', array_map(fn ($b) => $b['name'] . ' (' . $b['reason'] . ')', $blocked))
                        . '. Approve them first, or take them out of the list.',
                    'data'    => ['unusable' => $blocked],
                ], 422);
            }
        }

        $result = DB::transaction(function () use ($request, $sid, $actor, $jobroleId, $seen) {
            // SYNC SEMANTICS, not append.
            //
            // The first version only added and updated, so a competency DROPPED
            // from a role's list survived forever and every later gap
            // calculation included a requirement nobody asked for. Rows absent
            // from the payload are removed - scoped to THIS role and THIS
            // tenant, never wider.
            $removed = DB::table('jobrole_competency_map')
                ->where('sub_institute_id', $sid)
                ->where('jobrole_id', $jobroleId)
                ->whereNotIn('competency_id', array_keys($seen))
                ->delete();

            $n = 0;
            foreach ($request->input('items') as $item) {
                DB::table('jobrole_competency_map')->updateOrInsert(
                    [
                        'sub_institute_id' => $sid,
                        'jobrole_id'       => $jobroleId,
                        'competency_id'    => (int) $item['competency_id'],
                    ],
                    [
                        'required_proficiency' => (int) $item['required_proficiency'],
                        'is_mandatory'         => !empty($item['is_mandatory']) ? 1 : 0,
                        'created_by'           => $actor,
                        'updated_at'           => now(),
                    ]
                );
                $n++;
            }

            return ['written' => $n, 'removed' => $removed];
        });

        // Graph projection needs to hear about this. This is a full-replace
        // operation (sync semantics, not append - see above), so the payload
        // carries the COMPLETE current list: Neo4jProjector removes any
        // REQUIRES_COMPETENCY edge not in it, the same way this method
        // deletes any row not in it.
        app(\App\Services\Events\EventRecorder::class)->record(
            'jobrole_competency_map.changed',
            (int) $sid,
            'jobrole',
            (int) $jobroleId,
            $actor !== null ? (int) $actor : null,
            ['items' => $request->input('items')]
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Requirements saved.',
            // `removed` is reported because a silent deletion is worse than none:
            // the caller can see that dropping an item from the list took effect.
            'data'    => ['jobrole_id' => $jobroleId] + $result,
        ], 201);
    }

    /**
     * ADD requirements to ONE job role WITHOUT touching anything it already has (FO9: a role adopts a framework).
     *
     * `store()` above is a SYNC - rows absent from its payload are removed - so it cannot be asked to "add these two". This is the append twin, kept beside it so there is still ONE writer
     * of `jobrole_competency_map`, with the same checks: the role must be the caller's own, every competency must exist in the caller's organisation, a level is 1-5, and with the
     * approval gate ON a competency that is not approved cannot be added (the same ApprovalGate refusal). A (role, competency) pair that already exists is SKIPPED, not rewritten: its
     * level, mandatory flag, creator and timestamps are exactly what they were. New rows are not mandatory (like a row added in Role Requirements). All or nothing: a refusal writes
     * nothing, and the graph hears about the change inside the same transaction, with the COMPLETE list the role now has (its projection removes any edge that is not in the list).
     *
     * @param  list<array{competency_id:int, required_proficiency:int}>  $items
     * @return array{refusal: ?array{status:int, body:array<string,mixed>}, added: list<array{id:int, competency_id:int, required_proficiency:int}>, skipped: list<int>}
     */
    public function appendMissing(int $sid, int $jobroleId, ?int $actor, array $items): array
    {
        $none = ['refusal' => null, 'added' => [], 'skipped' => []];
        $refuse = fn (int $status, string $message, array $extra = []) => ['refusal' => ['status' => $status, 'body' => ['status' => 0, 'message' => $message] + $extra], 'added' => [], 'skipped' => []];

        $roleOk = DB::table('s_user_jobrole')->where('id', $jobroleId)->where('sub_institute_id', $sid)->whereNull('deleted_at')->exists();
        if (!$roleOk) {
            return $refuse(404, 'Job role not found.');
        }

        $wanted = [];
        foreach ($items as $item) {
            $cid = (int) $item['competency_id'];
            $level = (int) $item['required_proficiency'];
            if ($cid <= 0 || $level < 1 || $level > 5) {
                return $refuse(422, 'A requirement needs a competency and a level from 1 to 5.');
            }
            $wanted[$cid] = $level;
        }
        if ($wanted === []) {
            return $none;
        }

        $valid = DB::table('competency')->where('sub_institute_id', $sid)->whereNull('deleted_at')->whereIn('id', array_keys($wanted))->pluck('id')->map(fn ($c) => (int) $c)->all();
        $unknown = array_diff(array_keys($wanted), $valid);
        if ($unknown) {
            return $refuse(422, 'These competencies do not exist in this organisation: ' . implode(', ', $unknown));
        }

        $already = DB::table('jobrole_competency_map')->where('sub_institute_id', $sid)->where('jobrole_id', $jobroleId)->pluck('competency_id')->map(fn ($c) => (int) $c)->all();
        $gate = ApprovalGate::refusalFor($sid, array_keys($wanted), $already, 'a role requirement');
        if ($gate !== null) {
            return ['refusal' => ['status' => 422, 'body' => $gate], 'added' => [], 'skipped' => []];
        }

        return DB::transaction(function () use ($sid, $jobroleId, $actor, $wanted) {
            // read again INSIDE the transaction: a row somebody added a moment ago is skipped, never rewritten (and uq_jcm would refuse a duplicate anyway)
            $held = DB::table('jobrole_competency_map')->where('sub_institute_id', $sid)->where('jobrole_id', $jobroleId)->pluck('competency_id')->map(fn ($c) => (int) $c)->all();
            $added = [];
            $skipped = [];

            foreach ($wanted as $cid => $level) {
                if (in_array($cid, $held, true)) {
                    $skipped[] = $cid;
                    continue;
                }
                $rowId = DB::table('jobrole_competency_map')->insertGetId([
                    'sub_institute_id'     => $sid,
                    'jobrole_id'           => $jobroleId,
                    'competency_id'        => $cid,
                    'required_proficiency' => $level,
                    'is_mandatory'         => 0,
                    'created_by'           => $actor,
                    'created_at'           => now(),
                    'updated_at'           => now(),
                ]);
                $added[] = ['id' => (int) $rowId, 'competency_id' => $cid, 'required_proficiency' => $level];
            }

            if ($added !== []) {
                $complete = DB::table('jobrole_competency_map')->where('sub_institute_id', $sid)->where('jobrole_id', $jobroleId)->orderBy('id')
                    ->get(['competency_id', 'required_proficiency', 'is_mandatory'])
                    ->map(fn ($r) => ['competency_id' => (int) $r->competency_id, 'required_proficiency' => (int) $r->required_proficiency, 'is_mandatory' => (bool) $r->is_mandatory])
                    ->all();

                app(\App\Services\Events\EventRecorder::class)->record('jobrole_competency_map.changed', $sid, 'jobrole', $jobroleId, $actor, ['items' => $complete]);
            }

            return ['refusal' => null, 'added' => $added, 'skipped' => $skipped];
        });
    }

    /** Remove one requirement. Scoped to the caller's tenant. */
    public function destroy(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $deleted = DB::table('jobrole_competency_map')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->delete();

        return response()->json(
            $deleted
                ? ['status' => 1, 'message' => 'Requirement removed.']
                : ['status' => 0, 'message' => 'Requirement not found.'],
            $deleted ? 200 : 404
        );
    }
}
