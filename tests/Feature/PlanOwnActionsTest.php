<?php

namespace Tests\Feature;

use App\Support\Competency\PlanApproval;
use Illuminate\Http\Request;
use Tests\Support\BuildsPlanApprovalWorld;
use Tests\TestCase;

/**
 * The person a development plan is FOR ticks off their own actions (PL2a; owner decision DEC20: "an employee can tick off the actions on their own plan; they still cannot approve or
 * change anyone else's").
 *
 * Before this, `PUT .../actions/{actionId}` was gated to managers at the route, so an employee could not tick their own action and any manager could edit any plan's actions. The route
 * is now open to the person too (the lead removes the gate from THAT route), so the CONTROLLER enforces who may do what:
 *  - a people-manager keeps every field, exactly as before, whatever state the plan is in;
 *  - the plan's own person may change ONLY `status`, and only while the plan is not waiting and not rejected (approval NULL or approved); another key is a named 403; a waiting plan is
 *    409 "waiting for approval", a rejected one 409 "not approved";
 *  - anybody else (a colleague, the named approver who is a plain employee) is refused; another organisation's plan is 404 first;
 *  - a tick leaves one audit row with the PERSON as the actor, and the plan's progress follows.
 *
 * The REAL `updateAction` is driven on in-memory sqlite; every write is read back from the table and the audit row is SELECTed. "Own" is the plan's person, never the action's
 * `owner_id` (NULL on all 377 organisation-1 actions).
 */
class PlanOwnActionsTest extends TestCase
{
    use BuildsPlanApprovalWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPlanApprovalWorld();
    }

    private function tick(int $caller, int $planId, int $actionId, array $body, int $tenant = self::T): array
    {
        return $this->reply($this->planController($caller, $tenant)->updateAction(Request::create('/x', 'PUT', $body), $planId, $actionId));
    }

    /** A plan for PERSON in the given approval state, with two actions. */
    private function planWith(?string $approval, ?int $approver = self::APPROVER): array
    {
        $plan = $this->seedPlan(['approval_status' => $approval, 'approver_id' => $approver]);

        return [$plan, $this->seedAction($plan), $this->seedAction($plan, ['title' => 'Read the playbook', 'sequence' => 1])];
    }

    // ---- the person ticks their own action ----

    public function test_the_person_ticks_their_own_action_on_an_approved_plan_and_it_reads_back_with_the_audit_row_and_the_progress(): void
    {
        [$plan, $first, $second] = $this->planWith('approved');

        $done = $this->tick(self::PERSON, $plan, $first, ['status' => 'completed']);
        $this->assertSame(200, $done['status'], json_encode($done['body']));
        $this->assertSame(50, $done['body']['data']['plan_progress']);

        $row = $this->actionRow($first);
        $this->assertSame('completed', $row['status']);
        $this->assertNotNull($row['completed_at']);
        $this->assertSame(self::PERSON, (int) $row['updated_by']);
        $this->assertSame('pending', $this->actionRow($second)['status'], 'the other action is untouched');
        $this->assertSame(50, (int) $this->planRow($plan)['progress']);

        $audit = $this->planAudit($plan);
        $this->assertCount(1, $audit);
        $this->assertSame('completed_plan_action', $audit[0]['action']);
        $this->assertSame(self::PERSON, (int) $audit[0]['user_id'], 'the person is the actor');
        $this->assertSame('Priya Test', $audit[0]['actor_name']);

        $listed = $this->reply($this->planController(self::PERSON)->actions(Request::create('/x', 'GET'), $plan));
        $this->assertSame('completed', collect($listed['body']['data'])->firstWhere('id', $first)['status'], 'read back through the real list');
    }

    public function test_the_person_can_untick_and_set_in_progress_and_blocked_on_a_plan_with_no_approver(): void
    {
        [$plan, $first] = $this->planWith(null, null);

        $this->assertSame(200, $this->tick(self::PERSON, $plan, $first, ['status' => 'in_progress'])['status']);
        $this->assertSame('in_progress', $this->actionRow($first)['status']);
        $this->assertSame(200, $this->tick(self::PERSON, $plan, $first, ['status' => 'blocked'])['status']);
        $this->assertSame(200, $this->tick(self::PERSON, $plan, $first, ['status' => 'completed'])['status']);
        $this->assertSame(200, $this->tick(self::PERSON, $plan, $first, ['status' => 'pending'])['status']);
        $this->assertSame('pending', $this->actionRow($first)['status']);
        $this->assertNull($this->actionRow($first)['completed_at'], 'unticking clears the completion time');
    }

    public function test_the_screens_own_context_keys_do_not_count_as_a_field_the_person_tried_to_change(): void
    {
        [$plan, $first] = $this->planWith('approved');

        $done = $this->tick(self::PERSON, $plan, $first, [
            'status' => 'completed', 'token' => 'x', 'sub_institute_id' => self::T, 'syear' => '2026', 'financial_year' => '2026', 'user_id' => self::PERSON,
            'organization_id' => 1, 'org_type' => 'x', 'profile_id' => 3, 'type' => 'API',
        ]);

        $this->assertSame(200, $done['status'], json_encode($done['body']));
    }

    // ---- what the person may NOT do ----

    public function test_the_person_cannot_rename_or_move_an_action_and_the_403_names_the_field_and_nothing_is_written(): void
    {
        [$plan, $first] = $this->planWith('approved');
        $before = $this->actionRow($first);

        $renamed = $this->tick(self::PERSON, $plan, $first, ['title' => 'Something else']);
        $this->assertSame(403, $renamed['status']);
        $this->assertStringContainsString('title', $renamed['body']['message']);

        // a tick that smuggles another field along is refused as a whole
        $mixed = $this->tick(self::PERSON, $plan, $first, ['status' => 'completed', 'due_date' => '2027-01-01', 'owner_id' => self::ADMIN]);
        $this->assertSame(403, $mixed['status']);
        $this->assertStringContainsString('due date', $mixed['body']['message']);
        $this->assertStringContainsString('owner', $mixed['body']['message']);

        $this->assertSame($before, $this->actionRow($first), 'a refused tick must write nothing, not even the status');
        $this->assertSame([], $this->planAudit($plan));
    }

    public function test_a_plan_waiting_for_approval_is_409_and_a_rejected_plan_is_409_with_its_own_sentence(): void
    {
        [$waiting, $a] = $this->planWith('pending_approval');
        [$rejected, $b] = $this->planWith('rejected');

        $w = $this->tick(self::PERSON, $waiting, $a, ['status' => 'completed']);
        $this->assertSame(409, $w['status']);
        $this->assertSame('This plan is waiting for approval.', $w['body']['message']);

        $r = $this->tick(self::PERSON, $rejected, $b, ['status' => 'completed']);
        $this->assertSame(409, $r['status']);
        $this->assertSame('This plan was not approved.', $r['body']['message']);

        $this->assertSame('pending', $this->actionRow($a)['status']);
        $this->assertSame('pending', $this->actionRow($b)['status']);
        $this->assertSame([], $this->planAudit($waiting));
    }

    public function test_a_colleague_and_the_named_approver_who_is_a_plain_employee_cannot_tick_somebody_elses_action(): void
    {
        [$plan, $first] = $this->planWith('approved');

        foreach ([self::COLLEAGUE, self::APPROVER] as $caller) {
            $refused = $this->tick($caller, $plan, $first, ['status' => 'completed']);
            $this->assertSame(403, $refused['status'], "caller {$caller}");
        }
        $this->assertSame('pending', $this->actionRow($first)['status']);
        $this->assertSame([], $this->planAudit($plan));
    }

    public function test_another_organisations_plan_is_404_first_for_everybody(): void
    {
        $plan = $this->seedPlan(['sub_institute_id' => self::OTHER, 'user_id' => self::OTHER_PERSON, 'approver_id' => null, 'approval_status' => null]);
        $action = $this->seedAction($plan, ['sub_institute_id' => self::OTHER]);

        $this->assertSame(404, $this->tick(self::PERSON, $plan, $action, ['status' => 'completed'])['status']);
        $this->assertSame(404, $this->tick(self::ADMIN, $plan, $action, ['title' => 'x'])['status']);
        $this->assertSame('pending', $this->actionRow($action)['status']);
    }

    public function test_the_status_must_be_a_real_one_and_must_be_there(): void
    {
        [$plan, $first] = $this->planWith('approved');

        $this->assertSame(422, $this->tick(self::PERSON, $plan, $first, ['status' => 'done'])['status']);
        $this->assertSame(422, $this->tick(self::PERSON, $plan, $first, ['token' => 'x'])['status'], 'a request that says nothing to change is not a tick');
        $this->assertSame('pending', $this->actionRow($first)['status']);
    }

    // ---- the manager path is exactly as before ----

    public function test_a_people_manager_still_changes_every_field_whatever_state_the_plan_is_in(): void
    {
        [$waiting, $first] = $this->planWith('pending_approval');

        foreach ([self::MANAGER, self::HR, self::ADMIN] as $caller) {
            $done = $this->tick($caller, $waiting, $first, ['title' => "Edited by {$caller}", 'due_date' => '2027-02-01', 'owner_id' => self::PERSON, 'status' => 'in_progress']);
            $this->assertSame(200, $done['status'], "caller {$caller}: " . json_encode($done['body']));
        }

        $row = $this->actionRow($first);
        $this->assertSame('Edited by 11', $row['title']);
        $this->assertSame('2027-02-01', substr((string) $row['due_date'], 0, 10));
        $this->assertSame(self::PERSON, (int) $row['owner_id']);
        $this->assertSame('in_progress', $row['status']);

        $audit = $this->planAudit($waiting);
        $this->assertCount(3, $audit);
        $this->assertSame([self::MANAGER, self::HR, self::ADMIN], array_map(fn ($r) => (int) $r['user_id'], $audit));
    }

    public function test_a_manager_who_is_also_the_person_keeps_the_full_manager_rights(): void
    {
        $plan = $this->seedPlan(['user_id' => self::MANAGER, 'approver_id' => self::HR, 'approval_status' => 'pending_approval']);
        $action = $this->seedAction($plan);

        $this->assertSame(200, $this->tick(self::MANAGER, $plan, $action, ['title' => 'Mine to edit'])['status']);
        $this->assertSame('Mine to edit', $this->actionRow($action)['title']);
    }

    // ---- the rest of the actions stay manager-only at the route ----

    public function test_adding_and_deleting_an_action_and_editing_the_plan_are_still_gated_to_managers_at_the_route(): void
    {
        $routes = file_get_contents(base_path('routes/api.php'));

        foreach ([
            "Route::post('/competency/development-plans/{id}/actions'",
            "Route::delete('/competency/development-plans/{id}/actions/{actionId}'",
            "Route::put('/competency/development-plans/{id}'",
            "Route::post('/competency/development-plans'",
        ] as $needle) {
            $line = collect(explode("\n", $routes))->first(fn ($l) => str_contains($l, $needle));
            $this->assertNotNull($line, "route not found: {$needle}");
            $this->assertStringContainsString("subject:people_managers", $line, "{$needle} must stay gated to managers");
        }
    }

    // ---- the pure rule ----

    public function test_the_pure_rule_for_what_the_person_may_send_and_when(): void
    {
        $this->assertSame([], PlanApproval::keysThePersonMayNotSend(['status', 'token', 'user_id']));
        $this->assertSame(['title', 'due_date'], PlanApproval::keysThePersonMayNotSend(['title', 'status', 'due_date']));
        $this->assertNull(PlanApproval::actionStatusBlock(null));
        $this->assertNull(PlanApproval::actionStatusBlock('approved'));
        $this->assertNotNull(PlanApproval::actionStatusBlock('pending_approval'));
        $this->assertNotNull(PlanApproval::actionStatusBlock('rejected'));
    }
}
