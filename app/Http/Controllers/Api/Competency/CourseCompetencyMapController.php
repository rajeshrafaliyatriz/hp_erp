<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Services\Events\EventRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * WHICH COMPETENCIES A COURSE DEVELOPS - `course_competency_map`.
 *
 * THE TABLE HAS TWO SHIPPED CONSUMERS AND HAD NO WRITER.
 *
 *   LearningAssigner        turns a competency gap into a course to assign
 *   RemediationRecommender  turns a lapse into a list of courses that fix it
 *
 * Both landed reading this table, both have been reading 56 seeded rows, and
 * nothing in the product could add a 57th. Course creation writes `sub_std_map`
 * and stops. So the two features exist, are correct, and have never had anything
 * to work with beyond whatever the seed happened to cover.
 *
 * FILLING THIS TABLE IS THE ONE CHANGE THAT MAKES ALREADY-BUILT THINGS START
 * WORKING, which is why it is built before the job-role-task map.
 *
 * SYNC SEMANTICS, deliberately, and identical to RoleCompetencyMapController:
 * rows absent from `items` are DELETED for that course. A competency dropped
 * from a course's list must stop being recommended for it, and an append-only
 * writer would leave the recommender citing a link somebody removed.
 * `append` is the one narrow way to ADD a single competency to a course: one
 * row in, nothing out, so it never needs the course's complete list.
 *
 * R20 - THE CHAIN THIS RELIES ON:
 *   route       routes/api.php
 *   middleware  `profile:admin,hr` - RequireProfile, exact role_key since G-AUTH-02
 *   tenant      competencyContext() -> resolveApiIdentity(), never a request field
 *   actor       the same; created_by is never taken from the body (G-SEC-12)
 */
class CourseCompetencyMapController extends Controller
{
    use ResolvesCompetencyContext;

    public function __construct(private readonly EventRecorder $events)
    {
    }

    /**
     * GET /competency/course-map?course_id=
     *
     * THE EMPTY READ IS A REAL ANSWER, NOT A GAP (L-14's note, carried).
     * A course with no competencies mapped is the normal state for every course
     * nobody has mapped yet, and the payload says so rather than leaving the
     * screen to guess from an empty array.
     */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), ['course_id' => 'required|integer']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $sid = (int) $context['sub_institute_id'];
        $courseId = $request->integer('course_id');

        /*
         * TARGET AND ACHIEVED, SIDE BY SIDE.
         *
         * `m.proficiency_level` is the TARGET — what HR says this course is
         * meant to develop somebody to. What learners actually reach is
         * measured separately, from their quiz results, in
         * lms_course_competency_effectiveness.
         *
         * The two must stay in different columns. This method's own store()
         * syncs destructively, so a measured value written into
         * proficiency_level would be erased by the next save of the mapping;
         * and overwriting a declared intention with an observation destroys the
         * comparison that makes either number worth having.
         *
         * LEFT joined, so a course whose quiz nobody has sat yet reads exactly
         * as it did before — a target and no measurement.
         */
        $rows = DB::table('course_competency_map as m')
            ->join('competency as c', 'c.id', '=', 'm.competency_id')
            ->leftJoin('lms_course_competency_effectiveness as e', function ($join) use ($sid) {
                $join->on('e.competency_id', '=', 'm.competency_id')
                     ->on('e.course_id', '=', 'm.course_id')
                     ->where('e.sub_institute_id', '=', $sid);
            })
            ->where('m.sub_institute_id', $sid)
            ->where('m.course_id', $courseId)
            ->orderByDesc('m.is_primary')
            ->orderBy('c.name')
            ->get([
                'm.id', 'm.competency_id', 'm.proficiency_level', 'm.is_primary',
                'c.name as competency_name', 'c.code as competency_code',
                'e.derived_level', 'e.mean_percent', 'e.attempts', 'e.learners',
            ]);

        return response()->json([
            'status' => 1,
            'data'   => $rows->map(fn ($r) => [
                'id'                => (int) $r->id,
                'competency_id'     => (int) $r->competency_id,
                'competency_name'   => $r->competency_name,
                'competency_code'   => $r->competency_code,
                'proficiency_level' => $r->proficiency_level === null ? null : (int) $r->proficiency_level,
                'is_primary'        => (bool) $r->is_primary,
                // Measured, not declared. Null until somebody has sat the quiz.
                'achieved_level'    => $r->derived_level === null ? null : (int) $r->derived_level,
                'mean_percent'      => $r->mean_percent === null ? null : (float) $r->mean_percent,
                'quiz_attempts'     => (int) ($r->attempts ?? 0),
                'quiz_learners'     => (int) ($r->learners ?? 0),
            ])->values(),
            // Stated, not inferred from an empty array: nothing mapped is the
            // expected state for a course nobody has mapped, and the screen
            // should say that rather than imply a failure.
            'empty_is_expected' => $rows->isEmpty(),
        ]);
    }

    /**
     * POST /competency/course-map - SYNC a course's complete competency list.
     */
    public function store(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'course_id'                  => 'required|integer',
            'items'                      => 'required|array|min:1',
            'items.*.competency_id'      => 'required|integer',
            'items.*.proficiency_level'  => 'nullable|integer|min:1|max:5',
            'items.*.is_primary'         => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $sid      = (int) $context['sub_institute_id'];
        $actor    = (int) $context['user_id'];
        $courseId = $request->integer('course_id');

        // The course must be the caller's own. Without this a mapping could be
        // hung off another tenant's course id - the hole G-SEC-29 spent twenty
        // controllers closing.
        $courseOk = DB::table('sub_std_map')
            ->where('id', $courseId)->where('sub_institute_id', $sid)->exists();
        if (!$courseOk) {
            return response()->json(['status' => 0, 'message' => 'Course not found.'], 404);
        }

        // A competency listed twice is user-trippable, so it is reported as a
        // sentence rather than as a unique-constraint violation.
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
        // one message so the user fixes the whole list in one pass.
        $valid = DB::table('competency')
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->whereIn('id', array_keys($seen))->pluck('id')->all();
        $unknown = array_diff(array_keys($seen), $valid);
        if ($unknown) {
            return response()->json([
                'status'  => 0,
                'message' => 'These competencies do not exist in this organisation: ' . implode(', ', $unknown),
            ], 422);
        }

        // FO10 (DEC6 = A): with the organisation's approval gate ON, a competency that is not approved cannot be ADDED to a course; the ones the course already holds are not re-judged.
        // Nothing has been written yet, so a refusal leaves the course exactly as it was. While the gate is OFF (the default) none of this runs.
        if (\App\Support\Competency\ApprovalGate::isOn($sid)) {
            $held = DB::table('course_competency_map')->where('sub_institute_id', $sid)->where('course_id', $courseId)->pluck('competency_id')->all();
            if ($refusal = \App\Support\Competency\ApprovalGate::refusalFor($sid, array_keys($seen), $held, 'a course')) {
                return response()->json($refusal, 422);
            }
        }

        $result = DB::transaction(function () use ($request, $sid, $actor, $courseId, $seen) {
            // SYNC, NOT APPEND. A competency dropped from a course must stop
            // being recommended for it; an append-only writer would leave
            // RemediationRecommender citing a link somebody removed.
            $removed = DB::table('course_competency_map')
                ->where('sub_institute_id', $sid)
                ->where('course_id', $courseId)
                ->whereNotIn('competency_id', array_keys($seen))
                ->delete();

            $n = 0;
            foreach ($request->input('items') as $item) {
                DB::table('course_competency_map')->updateOrInsert(
                    [
                        'sub_institute_id' => $sid,
                        'course_id'        => $courseId,
                        'competency_id'    => (int) $item['competency_id'],
                    ],
                    [
                        'proficiency_level' => isset($item['proficiency_level'])
                            ? (int) $item['proficiency_level'] : null,
                        'is_primary'        => !empty($item['is_primary']) ? 1 : 0,
                        'updated_at'        => now(),
                    ]
                );
                $n++;
            }

            // The open "no course exists" requests are closed and `competency.course_mapped` is recorded - the part of a save that `append` shares (see below).
            $this->closeRequestsAndRecordMapped($sid, $actor, $courseId, array_keys($seen));

            return ['written' => $n, 'removed' => $removed];
        });

        // Graph projection (Phase 9, item 1). Full-replace: the payload carries
        // the COMPLETE current list, same as projectJobroleCompetencyMap() -
        // Neo4jProjector removes any DEVELOPS edge not in it.
        $this->recordMapChanged($sid, $actor, $courseId, $request->input('items'));

        return response()->json([
            'status'  => 1,
            'message' => 'Course competencies saved.',
            // `removed` is reported because a silent deletion is worse than none.
            'data'    => ['course_id' => $courseId] + $result,
        ], 201);
    }

    /**
     * POST /competency/course-map/append - ADD ONE competency to a course and touch nothing else.
     *
     * `store` is a SYNC: it deletes whatever the posted list leaves out, so it is the wrong tool for "this course should also build competency X" - a caller that sends only X wipes the
     * rest, and one that reads the list first can lose to a second person doing the same. This is the narrow one: one row in, nothing out.
     *   - the course must be the caller's own AND still exist (`store` does not look at deleted_at; here a link to a deleted course would be broken on arrival);
     *   - the course must be PUBLISHED (status 1; the picker lists published courses only). A new link gives the course, in this same request, to everybody who was waiting for one for this
     *     competency (see below), and nobody can open a draft: `store` has no such check, this narrow writer says it because it is the one the dashboard's button uses (review of 30 Dec 2026);
     *   - the competency must be the caller's own and not deleted. Another organisation's id answers 404, as `store` does for a course, so an id cannot be probed;
     *   - with the approval gate ON a competency that is not approved cannot be added (as in `store`); one the course already holds is not judged again;
     *   - the unique key (course_id, competency_id) is the guard: two people clicking at once get one row, and the one who lost is told "already linked" instead of an error;
     *   - already linked: 200 with `already_linked`, nothing written, no event. `replayed` is the word the audit floor reads to stay silent as well.
     * After a NEW row the same two things happen as after `store`: the open requests for that competency are closed in the same transaction and `competency.course_mapped` is recorded, and
     * `course_competency_map.changed` carries the course's COMPLETE list, because the graph replaces what it holds for the course with the list it is given.
     * WHAT THE CLICK REALLY DOES TO PEOPLE (the review of 30 Dec 2026 found the first version of this comment wrong): `competency.course_mapped` is handed to CapabilityGapResponder right after the
     * commit, in the SAME request, and it gives the course (an assignment, a gap plan and an enrolment each) to everybody who was waiting for a course for this competency, then empties the
     * waiting list. That is what saving a course's competencies has always done; only the notices that follow from the events it records are left to the clock. A competency nobody is waiting
     * for changes nothing for anybody.
     *
     * Body: `{course_id, competency_id, proficiency_level?, is_primary?}`. Same gate as `store` (`profile:admin,hr`).
     */
    public function append(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'course_id'         => 'required|integer',
            'competency_id'     => 'required|integer',
            'proficiency_level' => 'nullable|integer|min:1|max:5',
            'is_primary'        => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $sid          = (int) $context['sub_institute_id'];
        $actor        = (int) $context['user_id'];
        $courseId     = $request->integer('course_id');
        $competencyId = $request->integer('competency_id');

        $course = DB::table('sub_std_map')
            ->where('id', $courseId)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first(['id', 'status']);
        if ($course === null) {
            return response()->json(['status' => 0, 'message' => 'Course not found.'], 404);
        }
        if ((int) $course->status !== 1) {
            return response()->json(['status' => 0, 'message' => 'This course is not published yet. Publish it first: the people who were waiting for a course are given it the moment it is linked, and nobody can open a draft.'], 422);
        }

        $competency = DB::table('competency')
            ->where('id', $competencyId)->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->first(['id', 'name', 'code']);
        if ($competency === null) {
            return response()->json(['status' => 0, 'message' => 'Competency not found.'], 404);
        }

        if (\App\Support\Competency\ApprovalGate::isOn($sid)) {
            $held = DB::table('course_competency_map')->where('sub_institute_id', $sid)->where('course_id', $courseId)->pluck('competency_id')->all();
            if ($refusal = \App\Support\Competency\ApprovalGate::refusalFor($sid, [$competencyId], $held, 'a course')) {
                return response()->json($refusal, 422);
            }
        }

        $written = DB::transaction(function () use ($request, $sid, $actor, $courseId, $competencyId) {
            // INSERT IGNORE on the unique key: a pair that exists already is not an error and not a second row, whoever got there first.
            $inserted = DB::table('course_competency_map')->insertOrIgnore([[
                'sub_institute_id'  => $sid,
                'course_id'         => $courseId,
                'competency_id'     => $competencyId,
                'proficiency_level' => $request->filled('proficiency_level') ? (int) $request->input('proficiency_level') : null,
                'is_primary'        => $request->boolean('is_primary') ? 1 : 0,
                'created_at'        => now(),
                'updated_at'        => now(),
            ]]);

            if ($inserted === 0) {
                return false;
            }

            $this->closeRequestsAndRecordMapped($sid, $actor, $courseId, [$competencyId]);

            return true;
        });

        $row = DB::table('course_competency_map')
            ->where('sub_institute_id', $sid)->where('course_id', $courseId)->where('competency_id', $competencyId)
            ->first(['id', 'course_id', 'competency_id', 'proficiency_level', 'is_primary']);

        if ($row === null) {
            // Ignored by the unique key, yet no row of THIS organisation holds the pair: an old row of another organisation does. Not ours to touch, and not "already linked" either.
            return response()->json([
                'status'  => 0,
                'message' => 'This course and competency are already linked in a record that belongs to another organisation. Ask support to clean it up.',
            ], 409);
        }

        $shape = [
            'id'                => (int) $row->id,
            'course_id'         => (int) $row->course_id,
            'competency_id'     => (int) $row->competency_id,
            'competency_name'   => $competency->name,
            'competency_code'   => $competency->code,
            'proficiency_level' => $row->proficiency_level === null ? null : (int) $row->proficiency_level,
            'is_primary'        => (bool) $row->is_primary,
        ];

        if (!$written) {
            return response()->json([
                'status'         => 1,
                'message'        => 'This competency is already linked to the course. Nothing was changed.',
                'already_linked' => true,
                'replayed'       => true,
                'data'           => $shape,
            ]);
        }

        // Graph projection: the course's complete list AFTER this row, read back from the table (the graph replaces what it holds with exactly this).
        $this->recordMapChanged($sid, $actor, $courseId, $this->currentItems($sid, $courseId));

        return response()->json([
            'status'         => 1,
            'message'        => 'Competency added to the course.',
            'already_linked' => false,
            'data'           => $shape,
        ], 201);
    }

    /** DELETE /competency/course-map/{id} - drop one mapping row. */
    public function destroy(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        // Captured BEFORE the delete, so the graph event can still be built
        // from THIS course's id even though the row naming it is about to go.
        $courseId = DB::table('course_competency_map')
            ->where('sub_institute_id', $sid)
            ->where('id', (int) $id)
            ->value('course_id');

        $deleted = DB::table('course_competency_map')
            ->where('sub_institute_id', $sid)
            ->where('id', (int) $id)
            ->delete();

        // Graph projection: re-emit this course's complete REMAINING list
        // rather than a one-edge "remove" shape - one event shape only,
        // matching store()'s own full-replace semantics exactly (an empty
        // list correctly clears every DEVELOPS edge on this course).
        if ($deleted && $courseId) {
            $remaining = DB::table('course_competency_map')
                ->where('sub_institute_id', $sid)
                ->where('course_id', $courseId)
                ->get(['competency_id', 'proficiency_level', 'is_primary'])
                ->map(fn ($r) => [
                    'competency_id'     => (int) $r->competency_id,
                    'proficiency_level' => $r->proficiency_level,
                    'is_primary'        => (bool) $r->is_primary,
                ])->all();

            app(EventRecorder::class)->record(
                'course_competency_map.changed',
                $sid,
                'course',
                (int) $courseId,
                $context['user_id'] !== null ? (int) $context['user_id'] : null,
                ['items' => $remaining]
            );
        }

        return response()->json([
            'status'  => 1,
            'message' => $deleted ? 'Mapping removed.' : 'No mapping to remove.',
            'data'    => ['removed' => $deleted],
        ]);
    }

    /*
     * ------------------------------------------------------------------
     * What `store` and `append` do after they have written a row. One copy, so the two cannot drift apart.
     * ------------------------------------------------------------------
     */

    /**
     * CLOSE THE HR REQUEST LOOP, IN THE SAME TRANSACTION, then record that a course now builds these competencies. Call it inside the caller's transaction.
     *
     * If any of these competencies had an open "no course exists" request, mapping a course to it IS the resolution - mark it resolved here rather than leaving CapabilityGapResponder to
     * infer it indirectly. Only affects the competencies handed in, never a competency this course used to map to and no longer does (that is a real regression back to "no course",
     * which this class deliberately does not try to detect or re-open on its own).
     *
     * @param  array<int, int|string>  $competencyIds
     */
    private function closeRequestsAndRecordMapped(int $sid, int $actor, int $courseId, array $competencyIds): void
    {
        $resolvedRequestIds = [];
        $openRequests = DB::table('capability_course_requests')
            ->where('sub_institute_id', $sid)
            ->where('status', 'open')
            ->whereIn('competency_id', $competencyIds)
            ->get(['id', 'competency_id']);

        if ($openRequests->isNotEmpty()) {
            DB::table('capability_course_requests')
                ->whereIn('id', $openRequests->pluck('id'))
                ->update([
                    'status' => 'course_created',
                    'created_course_id' => $courseId,
                    'reviewer_id' => $actor,
                    'reviewed_at' => now(),
                    'updated_at' => now(),
                ]);
            $resolvedRequestIds = $openRequests->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        // EMITTED EVEN WHEN NOTHING WAS OPEN: CapabilityGapResponder's
        // handleCourseMapped() is harmless (and cheap - one lookup per
        // competency) on a competency with no standing request, and this
        // is the one place that reliably knows a mapping just changed.
        $this->events->record(
            'competency.course_mapped',
            $sid,
            'sub_std_map',
            $courseId,
            $actor,
            [
                'course_id' => $courseId,
                'competency_ids' => array_values(array_map('intval', $competencyIds)),
                'resolved_request_ids' => $resolvedRequestIds,
            ]
        );
    }

    /** The graph event: `items` is the course's COMPLETE list, and the projector removes every DEVELOPS edge that is not in it. */
    private function recordMapChanged(int $sid, ?int $actor, int $courseId, array $items): void
    {
        app(EventRecorder::class)->record(
            'course_competency_map.changed',
            $sid,
            'course',
            $courseId,
            $actor,
            ['items' => $items]
        );
    }

    /**
     * The course's complete list as the graph event wants it (the same shape `destroy` sends for what remains).
     *
     * @return list<array{competency_id:int, proficiency_level:?int, is_primary:bool}>
     */
    private function currentItems(int $sid, int $courseId): array
    {
        return DB::table('course_competency_map')
            ->where('sub_institute_id', $sid)
            ->where('course_id', $courseId)
            ->orderBy('id')
            ->get(['competency_id', 'proficiency_level', 'is_primary'])
            ->map(fn ($r) => [
                'competency_id'     => (int) $r->competency_id,
                'proficiency_level' => $r->proficiency_level === null ? null : (int) $r->proficiency_level,
                'is_primary'        => (bool) $r->is_primary,
            ])->all();
    }
}
