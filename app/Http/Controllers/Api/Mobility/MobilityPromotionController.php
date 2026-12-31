<?php

namespace App\Http\Controllers\Api\Mobility;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\Events\EventRecorder;
use App\Support\Performance\PerformanceTeam;
use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Models\Mobility\MobilityPromotion;
use App\Http\Controllers\Api\Mobility\Concerns\ResolvesMobilityContext;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;

class MobilityPromotionController extends Controller
{
    use ResolvesMobilityContext;
    // Reused, not reimplemented - the SAME required-vs-measured comparison
    // CompetencyGapController/SkillMatchingController already use.
    use ResolvesCompetencyGap;

    public function __construct(private EventRecorder $events)
    {
    }

    public function index(Request $request)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $paging = $this->mobilityPaging($request, 10);

        $query = MobilityPromotion::where('sub_institute_id', $subInstituteId);

        // S10 - an employee sees their own moves, not the organisation's.
        // Not narrowed at all for an elevated caller. See
        // ResolvesMobilityContext::scopeMobilityToSelf().
        $this->scopeMobilityToSelf($query, $context);

        if ($status = $request->input('status')) {
            if (strtolower($status) !== 'all') {
                $query->where('status', $status);
            }
        }

        $total = $query->count();
        $items = $query->orderBy('effective_date', 'desc')
            ->offset(($paging['page'] - 1) * $paging['per_page'])
            ->limit($paging['per_page'])
            ->get();

        $userIds = $items->pluck('user_id')->all();
        $directory = $this->mobilityDirectory($subInstituteId, $userIds);

        foreach ($items as $item) {
            $item->employee = $directory[$item->user_id] ?? null;
        }

        return $this->mobilityResponse($items, 'Success', 200, [
            'total' => $total,
            'page' => $paging['page'],
            'per_page' => $paging['per_page'],
        ]);
    }

    public function store(Request $request)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $actorId = $context['user_id'];

        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer',
            'current_designation' => 'nullable|string|max:191',
            'proposed_designation' => 'required|string|max:191',
            'effective_date' => 'required|date',
            // No `status`: a promotion is always CREATED Pending (like a transfer, see MobilityTransferController::store). It used to be accepted from the request, so a
            // promotion could be created already 'Completed' and rewrote the person's designation at once, with no review. Completing is update()'s job.
            'remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        /*
         * The subject must belong to the caller's organisation.
         *
         * `required|integer` proved only that a number was sent. The tenant guard
         * lived solely in the WHERE clause of the two profile writes, so a foreign
         * user_id produced a promotion row that updated nobody - and then inserted
         * an org_designation row into the CALLER's tenant for a person who is not
         * in it.
         */
        $subjectInTenant = DB::table('tbluser')
            ->where('id', (int) $request->input('user_id'))
            ->where('sub_institute_id', $subInstituteId)
            ->exists();

        if (!$subjectInTenant) {
            return $this->mobilityError('Employee not found.', 404);
        }

        // One transaction: the promotion row, tbluser and org_designation are three
        // tables describing one fact. Committing some of them is worse than none.
        $promo = DB::transaction(function () use ($validator, $subInstituteId, $actorId) {
            $promo = MobilityPromotion::create(array_merge($validator->validated(), [
                'status' => 'Pending',
                'sub_institute_id' => $subInstituteId,
                'created_by' => $actorId,
            ]));

            return $promo;
        });

        return $this->mobilityResponse($promo, 'Promotion recorded successfully', 201);
    }

    public function update(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $promo = MobilityPromotion::where('sub_institute_id', $context['sub_institute_id'])
            ->find($id);

        if (!$promo) {
            return $this->mobilityError('Promotion record not found', 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|string|in:Pending,Approved,Completed,Cancelled',
            'remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $oldStatus = $promo->status;

        /*
         * COMPLETING NEEDS A DESIGNATION TO WRITE, AND THE SCHEMA DISAGREES.
         *
         * `s_mobility_promotions.proposed_designation` is NULLABLE, but
         * completePromotionInProfile() writes it into `org_designation.designation`
         * which is NOT NULL. store() requires the field, so a promotion created
         * through the API always has one - but a row from an import, a seed or a
         * direct edit does not, and completing it raises
         *
         *     SQLSTATE[23000] 1048 Column 'designation' cannot be null
         *
         * INSIDE the transaction, so the status change rolls back too. The user
         * presses Complete, sees a 500, and nothing happens - with no indication
         * that the missing field is the reason.
         *
         * Refused here instead, before the transaction, naming the field.
         */
        if ($request->input('status') === 'Completed' && $oldStatus !== 'Completed'
            && trim((string) $promo->proposed_designation) === '') {
            return $this->mobilityError(
                'This promotion has no proposed designation, so it cannot be completed - '
                . 'completing it writes that designation onto the employee record. '
                . 'Set one first.',
                422
            );
        }

        // One transaction: the promotion row and the two HR-master writes below
        // describe one fact. See store() for why.
        DB::transaction(function () use ($promo, $request, $context, $oldStatus) {
            $changes = [
                'status' => $request->input('status'),
                'updated_by' => $context['user_id'],
            ];

            /*
             * ONLY WRITE REMARKS WHEN THEY WERE SENT - see the identical guard in
             * MobilityTransferController::update(). Unconditionally assigning
             * $request->input('remarks') meant that pressing Complete, which
             * sends only a status, NULLED the justification for the promotion.
             *
             * has(), not filled(): an explicit empty string is a deliberate
             * clearing and is still honoured. Only an absent key means "leave it".
             */
            if ($request->has('remarks')) {
                $changes['remarks'] = $request->input('remarks');
            }

            $promo->update($changes);

            if ($promo->status === 'Completed' && $oldStatus !== 'Completed') {
                $this->completePromotionInProfile($promo);
            }
        });

        return $this->mobilityResponse($promo, 'Promotion updated successfully');
    }

    /**
     * GET /api/mobility/promotions/{id}/readiness
     *
     * Phase 9, item 6 - "promotion readiness". Doc-flagged: deterministic
     * traversal only, no LLM layer - this is the SQL gap comparison
     * (`ResolvesCompetencyGap`, the same trait CompetencyGapController and
     * SkillMatchingController already use), not a new computation.
     *
     * The target role is resolved from `proposed_designation` the SAME way
     * `completePromotionInProfile()` already does - a name match against
     * `s_user_jobrole`, because that is the only link this table carries. A
     * designation that is not a catalogue role (many are not - see that
     * method's own note) has nothing to compare against, and this says so
     * rather than guessing.
     */
    public function readiness(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $promo = MobilityPromotion::where('sub_institute_id', $sid)->find($id);

        if (!$promo) {
            return $this->mobilityError('Promotion record not found', 404);
        }

        /*
         * WHOSE GAPS THESE ARE (cold review, 23 Dec 2026).
         *
         * This read was tenant-only, so any employee could read a named colleague's competency gaps against the role they are proposed into by counting promotion ids. The gaps of a
         * person are for that person, for the people who read the organisation's people records (administrator, HR, executive, auditor) and for the two line-management roles
         * (reporting manager, department head): SubjectAuthority::RECORD_READERS is exactly those. Refused BEFORE anything about the promotion (its role, its designation) is looked up
         * or said, and a promotion of another organisation is already a 404 above.
         */
        $verdict = SubjectAuthority::verdict((int) ($context['user_id'] ?? 0), (int) $promo->user_id, $sid, SubjectAuthority::RECORD_READERS);

        if ($verdict === SubjectAuthority::NOT_FOUND) {
            return $this->mobilityError('Promotion record not found', 404);
        }

        if ($verdict !== SubjectAuthority::OK) {
            return $this->mobilityError('You may only view your own promotion readiness.', 403);
        }

        // A reporting manager or a department head reads the readiness of the people of their TEAM and of no other (23 Dec 2026, the owner's "team nu"); HR, executives and auditors
        // read everybody's, and a person their own.
        if (!PerformanceTeam::includes((int) ($context['user_id'] ?? 0), $sid, (int) $promo->user_id)) {
            return $this->mobilityError('You can only open the records of the people in your team.', 403);
        }

        $jobroleId = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('jobrole', $promo->proposed_designation)
            ->value('id');

        if (!$jobroleId) {
            return response()->json([
                'status'  => 1,
                'message' => 'The proposed designation is not a catalogue job role, so there is nothing to compare readiness against.',
                'data'    => ['promotion_id' => (int) $promo->id, 'gap' => null],
            ]);
        }

        $gap = $this->competencyGapFor($sid, (int) $promo->user_id, (int) $jobroleId);

        return response()->json([
            'status' => 1,
            'data'   => [
                'promotion_id' => (int) $promo->id,
                'user_id'      => (int) $promo->user_id,
                'jobrole_id'   => (int) $jobroleId,
                'jobrole'      => $promo->proposed_designation,
                'gap'          => $gap,
            ],
        ]);
    }

    private function completePromotionInProfile(MobilityPromotion $promo)
    {
        // 1. Update tbluser allocated_standards if the proposed designation is a job role
        $jobroleId = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $promo->sub_institute_id)
            ->whereNull('deleted_at')
            ->where('jobrole', $promo->proposed_designation)
            ->value('id');

        /*
         * A LOOKUP MISS MUST NOT WRITE THE NAME. THIS WAS `$jobroleId ?: $name`.
         *
         * `tbluser.allocated_standards` holds a NUMERIC s_user_jobrole id - 21 of
         * 21 populated rows in tenant 6, verified. Every join that reads it
         * compares against that id. Writing the typed job-role NAME on a lookup
         * miss therefore corrupts the employee's role for every one of those
         * joins, silently, and the row still looks plausible on screen.
         *
         * This is not theoretical: completing one promotion during testing set a
         * real employee's allocated_standards to 'Senior Analyst' where the
         * correct value was '4342'. It had to be restored from the other host.
         *
         * So a miss leaves the column ALONE. The mobility record still completes
         * and still carries the intended role in its own column - the employee's
         * master row simply is not rewritten with something the rest of the
         * system cannot read. The job-role picker (rather than free text) is the
         * other half of this fix, on the client.
         */

        /*
         * Only touched when the designation resolves to a real job role. A
         * promotion whose designation is not a job role (many are not - "Senior
         * Analyst" is a title, not necessarily a catalogue entry) still records
         * the promotion and still updates org_designation below; it just does not
         * overwrite the employee's role id with a name.
         */
        if ($jobroleId) {
            DB::table('tbluser')
                ->where('id', $promo->user_id)
                ->where('sub_institute_id', $promo->sub_institute_id)
                ->update([
                    'allocated_standards' => $jobroleId,
                    'updated_at' => now(),
                ]);
        } else {
            Log::info('Promotion completed without changing the job role: designation is not a job role', [
                'promotion'   => $promo->id,
                'designation' => $promo->proposed_designation,
                'tenant'      => $promo->sub_institute_id,
            ]);
        }

        // 2. Update org_designation record: the person's FIRST non-deleted row, the one the Employee record and its History read (S1, 30 Dec 2026: this used to take any row of the person,
        //    with no order and no filter, so a person with a deleted or a second row was promoted on a row no screen looks at). The person's own row is locked first, so two writers at once
        //    leave one row (the table has no unique index on user_id).
        DB::table('tbluser')
            ->where('id', $promo->user_id)
            ->where('sub_institute_id', $promo->sub_institute_id)
            ->lockForUpdate()
            ->value('id');

        $existing = DB::table('org_designation')
            ->where('user_id', $promo->user_id)
            ->where('sub_institute_id', $promo->sub_institute_id)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->first();

        if ($existing) {
            DB::table('org_designation')
                ->where('id', $existing->id)
                ->update([
                    'designation' => $promo->proposed_designation,
                    'updated_at' => now(),
                ]);
        } else {
            DB::table('org_designation')->insert([
                'user_id' => $promo->user_id,
                'sub_institute_id' => $promo->sub_institute_id,
                'designation' => $promo->proposed_designation,
                'branch' => 'Main',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        /*
         * TELL THE REST OF THE SYSTEM THE ROLE CHANGED.
         *
         * `employee.role_assigned` was emitted by exactly ONE place - the HR
         * Employee Directory screen (EmployeeDirectoryController:387) - so a
         * promotion completed through Mobility & Succession changed the
         * employee's designation and told nobody.
         *
         * That matters because the event is consumed: LearningAssigner reacts to
         * `employee.role_assigned` by assigning the new role's MANDATORY courses
         * (LearningAssigner:92,178). Someone moved by HR through the directory
         * got their new role's training; the identical move made through this
         * module did not, and nothing reported the difference.
         *
         * Emitted INSIDE the caller's transaction, alongside the tbluser and
         * org_designation writes, because the event and the state change are one
         * fact - the contract EventRecorder exists to keep.
         */
        $this->events->record(
            'employee.role_assigned',
            (int) $promo->sub_institute_id,
            'employee',
            (int) $promo->user_id,
            $promo->updated_by ? (int) $promo->updated_by : null,
            [
                'source'               => 'mobility.promotion',
                'promotion_id'         => (int) $promo->id,
                'current_designation'  => $promo->current_designation,
                'proposed_designation' => $promo->proposed_designation,
                'jobrole_id'           => $jobroleId ?: null,
            ]
        );
    }
}
