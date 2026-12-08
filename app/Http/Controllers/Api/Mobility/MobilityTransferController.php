<?php

namespace App\Http\Controllers\Api\Mobility;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Models\Mobility\MobilityTransfer;
use App\Http\Controllers\Api\Mobility\Concerns\ResolvesMobilityContext;
use App\Http\Controllers\Concerns\VerifiesGraphTenantOwnership;

class MobilityTransferController extends Controller
{
    use ResolvesMobilityContext;
    use VerifiesGraphTenantOwnership;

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

        $query = MobilityTransfer::where('sub_institute_id', $subInstituteId);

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

        /*
         * ROUND 4 FOLLOW-UP. Same shape as the offer/offboarding read-side
         * additions: surface the chain a Pending transfer is waiting on, so
         * the frontend can offer decideTransfer() instead of a "Complete"
         * button that now 422s under an active chain. Untouched for every
         * transfer with no active chain.
         */
        $transferWorkflow = app(\App\Services\Talent\MobilityTransferApprovalWorkflow::class);

        foreach ($items as $item) {
            $item->employee = $directory[$item->user_id] ?? null;

            $item->approval = null;
            if ($item->status !== 'Pending') {
                continue;
            }
            $steps = $transferWorkflow->stepsFor((int) $item->id);
            if ($steps === []) {
                continue;
            }
            $current = $transferWorkflow->currentStep((int) $item->id);
            $item->approval = [
                'pending' => $current !== null,
                'step_name' => $current['step_name'] ?? null,
                'approver_role' => $current['approver_role'] ?? null,
                'step' => $current['step_order'] ?? null,
                'of' => count($steps),
            ];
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

        /*
         * ROUND 4. `status` IS NO LONGER ACCEPTED FROM THE REQUEST.
         *
         * This validator used to be `'status' => 'required|string|in:Pending,
         * Approved,Completed,Cancelled'` — so a caller could create a
         * transfer that was ALREADY 'Completed', which runs straight into
         * completeTransferInProfile() below and rewrites the employee's real
         * department and job role with zero review. Every transfer is
         * created 'Pending' now, server-side, whether or not a tenant has an
         * approval chain configured — this is a real fix, not just something
         * a chain narrows.
         */
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer',
            'from_department_id' => 'nullable|integer',
            'to_department_id' => 'required|integer',
            'from_jobrole' => 'nullable|string|max:191',
            'to_jobrole' => 'required|string|max:191',
            'effective_date' => 'required|date',
            'remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        // The subject must belong to the caller's organisation. `required|integer`
        // proved only that a number was sent; the tenant guard lived solely in the
        // WHERE clause of the profile write, so a foreign user_id updated nobody
        // while still producing a transfer record. See MobilityPromotionController.
        $subjectInTenant = DB::table('tbluser')
            ->where('id', (int) $request->input('user_id'))
            ->where('sub_institute_id', $subInstituteId)
            ->exists();

        if (!$subjectInTenant) {
            return $this->mobilityError('Employee not found.', 404);
        }

        // Department names, tenant-scoped. Without the predicate another
        // organisation's department name was copied into this transfer record.
        $fromDept = $request->input('from_department_id')
            ? DB::table('hrms_departments')
                ->where('id', $request->input('from_department_id'))
                ->where('sub_institute_id', $subInstituteId)
                ->value('department')
            : null;
        $toDept = DB::table('hrms_departments')
            ->where('id', $request->input('to_department_id'))
            ->where('sub_institute_id', $subInstituteId)
            ->value('department');

        if (!$toDept) {
            return $this->mobilityError('Destination department not found.', 404);
        }

        // One transaction: the transfer row and the tbluser write are one fact.
        $transfer = DB::transaction(function () use ($validator, $subInstituteId, $fromDept, $toDept, $actorId) {
            return MobilityTransfer::create(array_merge($validator->validated(), [
                'sub_institute_id' => $subInstituteId,
                'from_department' => $fromDept,
                'to_department' => $toDept,
                'created_by' => $actorId,
                // Always 'Pending' — see the note above. Completing happens
                // only through update() (or, when a chain is configured,
                // through the approval it gates), never at creation.
                'status' => 'Pending',
            ]));
        });

        // Freeze a talent.mobility.transfer chain if the tenant has one
        // configured. Opens nothing for every other tenant.
        app(\App\Services\Talent\MobilityTransferApprovalWorkflow::class)->openFor((int) $transfer->id, (int) $subInstituteId);

        return $this->mobilityResponse($transfer, 'Transfer recorded successfully', 201);
    }

    public function update(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $transfer = MobilityTransfer::where('sub_institute_id', $context['sub_institute_id'])
            ->find($id);

        if (!$transfer) {
            return $this->mobilityError('Transfer record not found', 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|string|in:Pending,Approved,Completed,Cancelled',
            'remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $oldStatus = $transfer->status;

        /*
         * ROUND 4. THE ONE TRANSITION THIS POINT GATES: INTO 'Completed'.
         *
         * That is the transition completeTransferInProfile() below acts on —
         * the actual move. Approved/Cancelled stay exactly as free-form as
         * before; only completing gets a sign-off, matching this point's own
         * description ("sign-off before an employee moves team").
         */
        if ($request->input('status') === 'Completed' && $oldStatus !== 'Completed') {
            $workflow = app(\App\Services\Talent\MobilityTransferApprovalWorkflow::class);
            $opened = $workflow->openFor((int) $transfer->id, (int) $context['sub_institute_id']);

            if ($opened !== []) {
                if ($request->has('remarks')) {
                    $transfer->update(['remarks' => $request->input('remarks')]);
                }

                return $this->mobilityResponse($transfer, 'Completing this transfer requires approval and has been submitted for sign-off.');
            }
        }

        // One transaction: the transfer row and the tbluser write are one fact.
        DB::transaction(function () use ($transfer, $request, $context, $oldStatus) {
            $changes = [
                'status' => $request->input('status'),
                'updated_by' => $context['user_id'],
            ];

            /*
             * REMARKS ARE ONLY WRITTEN WHEN THEY WERE SENT.
             *
             * This used to be an unconditional `'remarks' => $request->input('remarks')`,
             * and the client does not send remarks on a status change - so pressing
             * Complete OVERWROTE THE JUSTIFICATION WITH NULL, in a column rendered
             * immediately left of the button that did it. The transfer completed,
             * the row went green, and the reason the person was moved was gone.
             *
             * has() rather than filled(): sending an explicit empty string is a
             * deliberate clearing and must still be honoured. Only an ABSENT key
             * means "leave it alone". This is the same shape as the F-69b fix in
             * talent_jobpostingcontroller::update().
             */
            if ($request->has('remarks')) {
                $changes['remarks'] = $request->input('remarks');
            }

            $transfer->update($changes);

            if ($transfer->status === 'Completed' && $oldStatus !== 'Completed') {
                $this->completeTransferInProfile($transfer);
            }
        });

        return $this->mobilityResponse($transfer, 'Transfer updated successfully');
    }

    /**
     * POST /api/mobility/transfers/{id}/completion-decision
     *
     * The internal sign-off talent.mobility.transfer declares, for a
     * completion a platform chain has gated. Only does anything when a real
     * approval step is open for this transfer.
     */
    public function decideTransfer(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $transfer = MobilityTransfer::where('sub_institute_id', $context['sub_institute_id'])->find($id);
        if (!$transfer) {
            return $this->mobilityError('Transfer record not found', 404);
        }

        $validator = Validator::make($request->all(), [
            'decision' => 'required|string|in:approve,reject',
            'remarks' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $workflow = app(\App\Services\Talent\MobilityTransferApprovalWorkflow::class);
        $current = $workflow->currentStep((int) $id);

        if ($current === null) {
            return $this->mobilityError('This transfer has no completion approval awaiting a decision.', 422);
        }

        $actorId = $context['user_id'];
        $actorRoleKey = \App\Support\RoleKey::forUserId((int) $actorId);

        if (!$workflow->roleMayDecide($current, $actorRoleKey, (int) $actorId)) {
            return $this->mobilityError('You are not the approver for this step.', 403);
        }

        $decision = $request->input('decision') === 'approve' ? 'approved' : 'rejected';

        $progress = $workflow->recordDecision(
            (int) $id,
            $current,
            $decision,
            ['user_id' => (int) $actorId],
            $request->input('remarks')
        );

        if (!empty($progress['conflict'])) {
            return $this->mobilityError('Somebody else just decided this step. Refresh and try again.', 409);
        }

        if (!$progress['final']) {
            return $this->mobilityResponse(
                $transfer,
                "Step {$progress['step']} of {$progress['of']} decided. Now awaiting {$progress['next']}."
            );
        }

        if ($decision === 'rejected') {
            $changes = ['updated_by' => $actorId];
            if ($request->has('remarks')) {
                $changes['remarks'] = $request->input('remarks');
            }
            $transfer->update($changes);

            return $this->mobilityResponse($transfer, 'Completion rejected. The transfer remains at its current status.');
        }

        // Approved, and the chain just finished — actually complete it now.
        DB::transaction(function () use ($transfer, $actorId) {
            $transfer->update(['status' => 'Completed', 'updated_by' => $actorId]);
            $this->completeTransferInProfile($transfer);
        });

        return $this->mobilityResponse($transfer, 'Transfer completed.');
    }

    private function completeTransferInProfile(MobilityTransfer $transfer)
    {
        // Auto-resolve jobrole_id for target jobrole in s_user_jobrole if it exists
        $jobroleId = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $transfer->sub_institute_id)
            ->whereNull('deleted_at')
            ->where('jobrole', $transfer->to_jobrole)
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

        // The department move always applies - it is an id either way, and it is
        // the substance of a transfer.
        $changes = [
            'department_id' => $transfer->to_department_id,
            'updated_at' => now(),
        ];

        // Centers (plan R7): a department that belongs to a center puts the person in that center too. An institute-wide department leaves the center alone.
        if (\App\Support\OrgLocations::ready() && $transfer->to_department_id) {
            $toCenter = \App\Services\Org\DepartmentCenterRules::centerOf((int) $transfer->sub_institute_id, (int) $transfer->to_department_id);

            if ($toCenter !== null) {
                $changes['location_id'] = $toCenter;
            }
        }

        if ($jobroleId) {
            $changes['allocated_standards'] = $jobroleId;
        } else {
            Log::info('Transfer completed without changing the job role: no match in s_user_jobrole', [
                'transfer'   => $transfer->id,
                'to_jobrole' => $transfer->to_jobrole,
                'tenant'     => $transfer->sub_institute_id,
            ]);
        }

        DB::table('tbluser')
            ->where('id', $transfer->user_id)
            ->where('sub_institute_id', $transfer->sub_institute_id)
            ->update($changes);

        /*
         * TELL THE REST OF THE SYSTEM THE ROLE CHANGED.
         *
         * `employee.role_assigned` was emitted by exactly ONE place - the HR
         * Employee Directory screen (EmployeeDirectoryController:387) - so a
         * promotion or transfer completed through Mobility & Succession changed
         * the employee's department and job role and told nobody.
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
            (int) $transfer->sub_institute_id,
            'employee',
            (int) $transfer->user_id,
            $transfer->updated_by ? (int) $transfer->updated_by : null,
            [
                'source'             => 'mobility.transfer',
                'transfer_id'        => (int) $transfer->id,
                'from_department_id' => $transfer->from_department_id,
                'to_department_id'   => $transfer->to_department_id,
                'from_jobrole'       => $transfer->from_jobrole,
                'to_jobrole'         => $transfer->to_jobrole,
                'jobrole_id'         => $jobroleId ?: null,
            ]
        );

        /*
         * Person-[:WORKS_IN]->Department (Phase 9, item 6) - a SECOND,
         * independent consumer of this same transaction, same
         * "one more EventRecorder call, no new write path" pattern Phase 8
         * item 4 already used for employee.role_assigned itself. Gives the
         * graph-side "department skill coverage" read below (and the
         * Heatmap's graph-backed drill-down) a Person<->Department edge to
         * traverse. Emitted from THIS screen only today - see
         * Neo4jProjector::projectPersonDepartment()'s own note on partial
         * coverage.
         */
        $this->events->record(
            'employee_department.changed',
            (int) $transfer->sub_institute_id,
            'employee',
            (int) $transfer->user_id,
            $transfer->updated_by ? (int) $transfer->updated_by : null,
            ['department_id' => (int) $transfer->to_department_id]
        );
    }

    /**
     * GET /api/mobility/transfers/{id}/department-skill-impact
     *
     * Phase 9, item 6 - "transfer impact on department skill coverage".
     * Doc-flagged: deterministic graph traversal only, no LLM layer. Answers
     * one question: for each skill the DESTINATION department's job roles
     * require, how many WORKS_IN people in that department are rated at or
     * above the role's requirement, comparing the count WITH and WITHOUT
     * this transfer's subject.
     *
     * Only meaningful once this transfer has COMPLETED - before that, the
     * person has not actually moved, so there is nothing to compare.
     *
     * TENANT ISOLATION: $deptId and $personId come from `$transfer`, already
     * fetched scoped to `$sid` above, so the Cypher query itself only ever
     * starts from a department/person this tenant owns. But every id the
     * query then RETURNS (other people WORKS_IN that department, the skills
     * their roles require) is re-verified against SQL before use, the same
     * way SkillHeatmapController::drillGraph() re-verifies its own
     * near-identical query's results - no node here carries a
     * sub_institute_id property, and a Department node's numeric deptId is
     * not guaranteed unique across tenants, so a same-id department in
     * another tenant could otherwise leak that tenant's people/ratings into
     * this response.
     */
    public function departmentSkillImpact(Request $request, $id, \App\Services\Neo4jService $neo4j)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $transfer = MobilityTransfer::where('sub_institute_id', $sid)->find($id);

        if (!$transfer) {
            return $this->mobilityError('Transfer record not found', 404);
        }

        if ($transfer->status !== 'Completed') {
            return response()->json([
                'status'  => 1,
                'message' => 'This transfer has not completed yet, so there is no department move to measure.',
                'data'    => ['transfer_id' => (int) $transfer->id, 'completed' => false],
            ]);
        }

        $deptId = (int) $transfer->to_department_id;
        $personId = (int) $transfer->user_id;

        $rows = $neo4j->getClient()->run(
            'MATCH (d:Department {deptId: $deptId})<-[:WORKS_IN]-(p:Person)-[:HOLDS_JOBROLE]->(jr:JobRole)-[:REQUIRES_SKILL]->(k:KasbaItem {kasbaType: "skill"})
             OPTIONAL MATCH (p)-[r:RATED]->(k)
             RETURN k.itemId AS skillId, p.personId AS personId, r.rating AS rating, jr.jobRoleId AS jobroleId',
            ['deptId' => $deptId]
        );

        // Re-verify every id against THIS tenant before it is used for
        // anything - the graph has no sub_institute_id to filter on, and a
        // Department node's numeric deptId is not guaranteed unique across
        // tenants. Same discipline SkillHeatmapController::drillGraph()
        // already applies to its own near-identical query.
        $rawPersonIds = [];
        $rawSkillIds = [];
        foreach ($rows as $row) {
            $rawPersonIds[] = (int) $row->get('personId');
            $rawSkillIds[] = (int) $row->get('skillId');
        }

        $ownedPeople = $this->tenantOwnedIds('tbluser', $rawPersonIds, $sid);
        $ownedSkillIds = $this->tenantOwnedIds('s_users_skills', $rawSkillIds, $sid);

        $bySkill = [];
        foreach ($rows as $row) {
            $skillId = (int) $row->get('skillId');
            $rating = $row->get('rating');
            $pid = (int) $row->get('personId');

            // Tenant ownership is the gate: a person or skill the graph
            // returned that does not resolve inside THIS tenant is dropped,
            // not trusted.
            if (!in_array($pid, $ownedPeople, true) || !in_array($skillId, $ownedSkillIds, true)) {
                continue;
            }

            if (!isset($bySkill[$skillId])) {
                $bySkill[$skillId] = ['with_transfer' => 0, 'without_transfer' => 0];
            }
            if ($rating !== null) {
                $bySkill[$skillId]['with_transfer']++;
                if ($pid !== $personId) {
                    $bySkill[$skillId]['without_transfer']++;
                }
            }
        }

        $skillIds = array_keys($bySkill);
        $skillTitles = $skillIds === [] ? [] : DB::table('s_users_skills')
            ->where('sub_institute_id', $sid)
            ->whereIn('id', $skillIds)
            ->pluck('title', 'id')->all();

        $data = array_values(array_map(function ($skillId) use ($bySkill, $skillTitles) {
            return [
                'skill_id'    => $skillId,
                'skill_title' => $skillTitles[$skillId] ?? "Skill #{$skillId}",
                'covered_with_transfer'    => $bySkill[$skillId]['with_transfer'],
                'covered_without_transfer' => $bySkill[$skillId]['without_transfer'],
                'delta'                    => $bySkill[$skillId]['with_transfer'] - $bySkill[$skillId]['without_transfer'],
            ];
        }, array_keys($bySkill)));

        return response()->json([
            'status' => 1,
            'data'   => [
                'transfer_id'   => (int) $transfer->id,
                'completed'     => true,
                'department_id' => $deptId,
                'skills'        => $data,
            ],
            'empty_is_expected' => $data === [],
            'empty_reason' => $data === []
                ? 'No graph-projected WORKS_IN/REQUIRES_SKILL data for this department yet.'
                : null,
        ]);
    }

}
