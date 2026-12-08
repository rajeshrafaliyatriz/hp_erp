<?php

namespace Tests\Feature;

use App\Support\Competency\PlanApproval;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPlanApprovalWorld;
use Tests\TestCase;

/**
 * A development plan has a real approval step (PL2a; review points #4 and #23, gap GAP9).
 *
 * Before this, `approval_status` was free text: `update` let any people-manager write any word into it, so the plan's own manager could "approve" it with a PUT, nothing said who
 * decided or when, and 25 plans sat at "pending approval" on live. Now ONE endpoint decides (POST /competency/development-plans/{id}/decision), `update` refuses to write the word, and
 * the pending-approval filter returns the caller's own approvals.
 *
 * The REAL `decide`, `update`, `store`, `show` and `index` are driven on in-memory sqlite (tests/Support/BuildsPlanApprovalWorld); only the login lookup is replaced. Every write is
 * read back through `show` / the table, and the audit row is SELECTed - a check that only lists an audit row proves nothing.
 *
 * What is pinned, and why:
 *  - who may decide: the NAMED approver (even a plain employee), or administrator / HR; NOT a manager who is not the approver, NOT the plan's own person (unless administrator / HR);
 *  - rejecting needs a reason (at most 500 characters), refused with 422 and nothing changed; a decision leaves who / when / why, and exactly one audit row with the person as actor;
 *  - another organisation's plan is 404 before anything else, so a 403 never confirms it exists;
 *  - `update` ignores an approval word that matches what is stored, refuses a changed one, and re-sending the approver on every form save changes nothing; naming a different approver
 *    puts the plan back to waiting and clears the old decision (one audit row);
 *  - the back end answers before the migration: the decision works, and `show` reads it back from the audit log;
 *  - "pending my approval" is the caller's approvals only.
 */
class PlanApprovalTest extends TestCase
{
    use BuildsPlanApprovalWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPlanApprovalWorld();
    }

    private function decide(int $caller, int $planId, array $body, int $tenant = self::T): array
    {
        return $this->reply($this->planController($caller, $tenant)->decide(Request::create('/x', 'POST', $body), $planId));
    }

    private function edit(int $caller, int $planId, array $body, int $tenant = self::T): array
    {
        return $this->reply($this->planController($caller, $tenant)->update(Request::create('/x', 'PUT', $body), $planId));
    }

    private function show(int $caller, int $planId, int $tenant = self::T): array
    {
        return $this->reply($this->planController($caller, $tenant)->show(Request::create('/x', 'GET'), $planId));
    }

    // ---- who may decide ----

    public function test_the_named_approver_who_is_a_plain_employee_approves_and_it_reads_back_with_who_when_and_why(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();

        $made = $this->decide(self::APPROVER, $id, ['decision' => 'approve', 'reason' => 'Fits the role.']);
        $this->assertSame(200, $made['status'], json_encode($made['body']));

        $row = $this->planRow($id);
        $this->assertSame('approved', $row['approval_status']);
        $this->assertSame(self::APPROVER, (int) $row['decided_by']);
        $this->assertNotNull($row['decided_at']);
        $this->assertSame('Fits the role.', $row['decision_reason']);

        $shown = $this->show(self::PERSON, $id)['body']['data'];
        $this->assertSame('approved', $shown['approval_status']);
        $this->assertSame(self::APPROVER, $shown['decision']['by_id']);
        $this->assertSame('Asha Test', $shown['decision']['by_name']);
        $this->assertSame('Fits the role.', $shown['decision']['reason']);
        $this->assertNotNull($shown['decision']['at_label']);

        $audit = $this->planAudit($id);
        $this->assertCount(1, $audit, 'one decision, one audit row');
        $this->assertSame('approved_development_plan', $audit[0]['action']);
        $this->assertSame(self::APPROVER, (int) $audit[0]['user_id'], 'the approver is the actor');
        $this->assertStringContainsString('Fits the role.', $audit[0]['description']);
    }

    public function test_hr_rejects_with_a_reason_and_the_reason_reads_back_and_the_plan_is_not_approved(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();

        $made = $this->decide(self::HR, $id, ['decision' => 'reject', 'reason' => 'Too broad. Narrow it to one competency.']);
        $this->assertSame(200, $made['status'], json_encode($made['body']));

        $shown = $this->show(self::PERSON, $id)['body']['data'];
        $this->assertSame('rejected', $shown['approval_status']);
        $this->assertSame('Too broad. Narrow it to one competency.', $shown['decision']['reason']);
        $this->assertSame('Hari Test', $shown['decision']['by_name']);

        $audit = $this->planAudit($id);
        $this->assertCount(1, $audit);
        $this->assertSame('rejected_development_plan', $audit[0]['action']);
        $this->assertSame(self::HR, (int) $audit[0]['user_id']);
    }

    public function test_a_manager_who_is_not_the_named_approver_is_refused_and_nothing_changes(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();
        $before = $this->planRow($id);

        $refused = $this->decide(self::MANAGER, $id, ['decision' => 'approve']);

        $this->assertSame(403, $refused['status']);
        $this->assertStringContainsString('approver named on this plan', $refused['body']['message']);
        $this->assertSame($before, $this->planRow($id), 'a refusal must write nothing');
        $this->assertSame([], $this->planAudit($id));
    }

    public function test_the_person_the_plan_is_for_cannot_approve_it_and_is_told_why(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();

        $refused = $this->decide(self::PERSON, $id, ['decision' => 'approve']);

        $this->assertSame(403, $refused['status']);
        $this->assertStringContainsString('your own development plan', $refused['body']['message']);
        $this->assertSame('pending_approval', $this->planRow($id)['approval_status']);
        $this->assertSame([], $this->planAudit($id));
    }

    public function test_a_person_named_as_their_own_approver_still_cannot_approve_but_an_administrator_can(): void
    {
        $this->withDecisionColumns();
        // 8 of the 25 waiting plans on live look like this
        $id = $this->seedPlan(['user_id' => self::PERSON, 'approver_id' => self::PERSON]);

        $this->assertSame(403, $this->decide(self::PERSON, $id, ['decision' => 'approve'])['status']);
        $this->assertSame(200, $this->decide(self::ADMIN, $id, ['decision' => 'approve'])['status']);
        $this->assertSame('approved', $this->planRow($id)['approval_status']);
    }

    public function test_an_administrator_who_is_the_person_may_decide_their_own_plan(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan(['user_id' => self::ADMIN, 'approver_id' => self::ADMIN]);

        $this->assertSame(200, $this->decide(self::ADMIN, $id, ['decision' => 'approve'])['status']);
        $this->assertSame('approved', $this->planRow($id)['approval_status']);
    }

    public function test_another_organisations_plan_is_404_for_everybody_even_an_administrator_and_never_403(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan(['sub_institute_id' => self::OTHER, 'user_id' => self::OTHER_PERSON, 'approver_id' => self::OUTSIDER]);

        // the caller is an administrator of organisation T asking about a plan of OTHER
        $this->assertSame(404, $this->decide(self::ADMIN, $id, ['decision' => 'approve'])['status']);
        $this->assertSame(404, $this->decide(self::PERSON, $id, ['decision' => 'approve'])['status']);
        $this->assertSame('pending_approval', $this->planRow($id)['approval_status']);
    }

    // ---- the words: a reason, a valid decision, the states ----

    public function test_rejecting_without_a_reason_is_422_and_changes_nothing_and_a_blank_reason_is_the_same(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();
        $before = $this->planRow($id);

        foreach ([[], ['reason' => ''], ['reason' => '   ']] as $extra) {
            $refused = $this->decide(self::APPROVER, $id, ['decision' => 'reject'] + $extra);
            $this->assertSame(422, $refused['status'], json_encode($extra));
            $this->assertStringContainsString('why you are rejecting', $refused['body']['message']);
        }

        $this->assertSame($before, $this->planRow($id));
        $this->assertSame([], $this->planAudit($id));
    }

    public function test_a_reason_longer_than_500_characters_is_refused_not_cut_and_exactly_500_is_kept_whole(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();

        $this->assertSame(422, $this->decide(self::APPROVER, $id, ['decision' => 'reject', 'reason' => str_repeat('a', 501)])['status']);
        $this->assertSame('pending_approval', $this->planRow($id)['approval_status']);

        $exact = str_repeat('b', 500);
        $this->assertSame(200, $this->decide(self::APPROVER, $id, ['decision' => 'reject', 'reason' => $exact])['status']);
        $this->assertSame($exact, $this->planRow($id)['decision_reason']);
    }

    public function test_a_decision_that_is_not_approve_or_reject_is_422(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();

        foreach ([[], ['decision' => 'maybe'], ['decision' => 'approved'], ['decision' => ['approve']]] as $body) {
            $this->assertSame(422, $this->decide(self::ADMIN, $id, $body)['status'], json_encode($body));
        }
        $this->assertSame('pending_approval', $this->planRow($id)['approval_status']);
    }

    public function test_a_plan_with_no_approver_has_nothing_to_decide_and_the_same_word_twice_is_a_conflict(): void
    {
        $this->withDecisionColumns();
        $none = $this->seedPlan(['approver_id' => null, 'approval_status' => null]);
        $this->assertSame(409, $this->decide(self::ADMIN, $none, ['decision' => 'approve'])['status']);
        $this->assertNull($this->planRow($none)['approval_status']);

        $id = $this->seedPlan();
        $this->assertSame(200, $this->decide(self::APPROVER, $id, ['decision' => 'approve'])['status']);
        $twice = $this->decide(self::APPROVER, $id, ['decision' => 'approve']);
        $this->assertSame(409, $twice['status']);
        $this->assertCount(1, $this->planAudit($id), 'the refused second decision wrote no audit row');
    }

    public function test_a_rejected_plan_can_be_approved_later_so_it_is_never_a_dead_end(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();
        $this->decide(self::APPROVER, $id, ['decision' => 'reject', 'reason' => 'Not yet.']);

        $this->assertSame(200, $this->decide(self::APPROVER, $id, ['decision' => 'approve'])['status']);

        $row = $this->planRow($id);
        $this->assertSame('approved', $row['approval_status']);
        $this->assertNull($row['decision_reason'], 'the old reason must not sit beside the new decision');
        $this->assertCount(2, $this->planAudit($id));
    }

    // ---- the back end before the migration ----

    public function test_before_the_migration_the_decision_still_works_and_show_reads_it_back_from_the_audit_log(): void
    {
        // no withDecisionColumns(): the back end was deployed first
        $this->assertFalse(PlanApproval::available());
        $id = $this->seedPlan();

        $made = $this->decide(self::APPROVER, $id, ['decision' => 'reject', 'reason' => 'Needs a clearer target.']);
        $this->assertSame(200, $made['status'], json_encode($made['body']));

        $shown = $this->show(self::PERSON, $id)['body']['data'];
        $this->assertSame('rejected', $shown['approval_status']);
        $this->assertSame('Asha Test', $shown['decision']['by_name']);
        $this->assertSame('Needs a clearer target.', $shown['decision']['reason']);
        $this->assertNotNull($shown['decision']['at_label']);
    }

    // ---- update stops writing the word ----

    public function test_an_update_that_names_the_same_approval_word_is_ignored_and_a_different_one_is_refused_with_nothing_written(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan(['approval_status' => 'pending_approval']);

        $same = $this->edit(self::MANAGER, $id, ['title' => 'Renamed', 'approval_status' => 'pending_approval']);
        $this->assertSame(200, $same['status'], json_encode($same['body']));
        $this->assertSame('Renamed', $this->planRow($id)['title']);
        $this->assertSame('pending_approval', $this->planRow($id)['approval_status']);

        $before = $this->planRow($id);
        $refused = $this->edit(self::MANAGER, $id, ['title' => 'Sneaky', 'approval_status' => 'approved']);
        $this->assertSame(422, $refused['status']);
        $this->assertSame('Use the approval step to approve or reject a plan.', $refused['body']['message']);
        $this->assertSame($before, $this->planRow($id), 'a refused edit must not write the title either');
        $this->assertSame(422, $this->edit(self::MANAGER, $id, ['approval_status' => 'banana'])['status']);
    }

    public function test_a_plan_cannot_be_approved_through_update_by_clearing_or_spelling_the_word_differently(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan(['approval_status' => 'pending_approval']);

        foreach (['', 'all', 'APPROVED', 'rejected'] as $word) {
            $result = $this->edit(self::ADMIN, $id, ['approval_status' => $word]);
            $this->assertSame(422, $result['status'], "approval_status '{$word}' must not pass");
        }
        $this->assertSame('pending_approval', $this->planRow($id)['approval_status']);
    }

    public function test_the_form_resending_the_same_approver_on_every_save_changes_nothing_about_the_decision(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();
        $this->decide(self::APPROVER, $id, ['decision' => 'approve', 'reason' => 'Good.']);

        $saved = $this->edit(self::MANAGER, $id, ['title' => 'Better title', 'approver_id' => self::APPROVER]);

        $this->assertSame(200, $saved['status']);
        $row = $this->planRow($id);
        $this->assertSame('approved', $row['approval_status']);
        $this->assertSame(self::APPROVER, (int) $row['decided_by']);
        $this->assertSame('Good.', $row['decision_reason']);
    }

    public function test_naming_a_different_approver_puts_an_approved_plan_back_to_waiting_clears_the_old_decision_with_one_audit_row(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();
        $this->decide(self::APPROVER, $id, ['decision' => 'approve', 'reason' => 'Good.']);

        $moved = $this->edit(self::MANAGER, $id, ['approver_id' => self::HR]);
        $this->assertSame(200, $moved['status'], json_encode($moved['body']));

        $row = $this->planRow($id);
        $this->assertSame('pending_approval', $row['approval_status'], 'a different person must decide');
        $this->assertSame(self::HR, (int) $row['approver_id']);
        $this->assertNull($row['decided_by']);
        $this->assertNull($row['decided_at']);
        $this->assertNull($row['decision_reason']);

        $updates = array_values(array_filter($this->planAudit($id), fn ($r) => $r['action'] === 'updated_development_plan'));
        $this->assertCount(1, $updates, 'one audit row for the approver change');
        $this->assertStringContainsString('waiting for a new decision', $updates[0]['description']);
    }

    public function test_naming_a_different_approver_on_a_rejected_plan_also_puts_it_back_to_waiting_and_on_a_waiting_plan_it_stays_waiting(): void
    {
        $this->withDecisionColumns();
        $rejected = $this->seedPlan();
        $this->decide(self::APPROVER, $rejected, ['decision' => 'reject', 'reason' => 'No.']);
        $this->edit(self::MANAGER, $rejected, ['approver_id' => self::HR]);
        $this->assertSame('pending_approval', $this->planRow($rejected)['approval_status']);

        $waiting = $this->seedPlan();
        $this->edit(self::MANAGER, $waiting, ['approver_id' => self::HR]);
        $this->assertSame('pending_approval', $this->planRow($waiting)['approval_status']);
    }

    public function test_clearing_the_approver_leaves_no_approval_word_as_before_and_naming_one_on_an_open_plan_waits_for_them(): void
    {
        $this->withDecisionColumns();
        $id = $this->seedPlan();

        $this->edit(self::MANAGER, $id, ['approver_id' => null]);
        $this->assertNull($this->planRow($id)['approver_id']);
        $this->assertNull($this->planRow($id)['approval_status']);

        $this->edit(self::MANAGER, $id, ['approver_id' => self::APPROVER]);
        $this->assertSame('pending_approval', $this->planRow($id)['approval_status']);
    }

    public function test_an_approver_from_another_organisation_is_refused_on_create_and_on_change(): void
    {
        $this->withDecisionColumns();
        $made = $this->reply($this->planController(self::ADMIN)->store(Request::create('/x', 'POST', [
            'title' => 'A plan', 'user_id_target' => self::PERSON, 'approver_id' => self::OUTSIDER,
        ])));
        $this->assertSame(422, $made['status'], json_encode($made['body']));
        $this->assertSame(0, DB::table('s_competency_development_plans')->count());

        $id = $this->seedPlan();
        $this->assertSame(422, $this->edit(self::ADMIN, $id, ['approver_id' => self::OUTSIDER])['status']);
        $this->assertSame(self::APPROVER, (int) $this->planRow($id)['approver_id']);
    }

    public function test_a_new_plan_with_an_approver_waits_for_them_and_one_without_waits_for_nobody(): void
    {
        $this->withDecisionColumns();
        $with = $this->reply($this->planController(self::ADMIN)->store(Request::create('/x', 'POST', ['title' => 'With', 'user_id_target' => self::PERSON, 'approver_id' => self::APPROVER])));
        $without = $this->reply($this->planController(self::ADMIN)->store(Request::create('/x', 'POST', ['title' => 'Without', 'user_id_target' => self::PERSON])));

        $this->assertSame('pending_approval', $this->planRow($with['body']['data']['id'])['approval_status']);
        $this->assertNull($this->planRow($without['body']['data']['id'])['approval_status']);
    }

    // ---- pending my approval ----

    public function test_pending_my_approval_returns_only_the_plans_i_approve_that_are_still_waiting(): void
    {
        $mine = $this->seedPlan(['approver_id' => self::APPROVER, 'title' => 'Mine, waiting']);
        $this->seedPlan(['approver_id' => self::APPROVER, 'approval_status' => 'approved', 'title' => 'Mine, done']);
        $this->seedPlan(['approver_id' => self::HR, 'title' => 'Somebody else\'s, waiting']);
        $this->seedPlan(['approver_id' => null, 'approval_status' => null, 'title' => 'No approver']);

        $asApprover = $this->reply($this->planController(self::APPROVER)->index(Request::create('/x', 'GET', ['pending_approval' => '1'])));
        $this->assertSame([$mine], array_column($asApprover['body']['data'], 'id'));

        // an administrator who is not the named approver sees none under "pending MY approval" (the plain list still shows everything)
        $asAdmin = $this->reply($this->planController(self::ADMIN)->index(Request::create('/x', 'GET', ['pending_approval' => '1'])));
        $this->assertSame([], $asAdmin['body']['data']);
        $all = $this->reply($this->planController(self::ADMIN)->index(Request::create('/x', 'GET')));
        $this->assertCount(4, $all['body']['data']);
    }

    // ---- the draft migration ----

    public function test_the_draft_migration_adds_three_nullable_columns_runs_twice_without_harm_changes_no_data_and_comes_off_again(): void
    {
        $id = $this->seedPlan(['approval_status' => 'approved']);
        $before = $this->planRow($id);
        $this->assertFalse(PlanApproval::available());

        $this->withDecisionColumns();
        $this->withDecisionColumns(); // a second run, or a host that already has them, adds nothing and does not fail
        $this->assertTrue(PlanApproval::available());

        $after = $this->planRow($id);
        $this->assertSame($before, array_diff_key($after, array_flip(PlanApproval::COLUMNS)), 'no existing value changed');
        foreach (PlanApproval::COLUMNS as $column) {
            $this->assertNull($after[$column], "{$column} starts empty (nullable, no default)");
        }

        $real = database_path('migrations/' . self::MIGRATION);
        $path = is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/M-pl2a/migration-draft/' . self::MIGRATION);
        (require $path)->down();
        $this->assertFalse(PlanApproval::available(), 'down() removes exactly those three columns');
        $this->assertSame($before, $this->planRow($id));
    }

    // ---- the pure rule ----

    public function test_the_pure_rule_matches_the_endpoint_for_each_caller(): void
    {
        $this->assertNull(PlanApproval::refusalToDecide(self::APPROVER, self::PERSON, self::APPROVER, false));
        $this->assertNull(PlanApproval::refusalToDecide(self::APPROVER, self::PERSON, self::HR, true));
        $this->assertNotNull(PlanApproval::refusalToDecide(self::APPROVER, self::PERSON, self::MANAGER, false));
        $this->assertNotNull(PlanApproval::refusalToDecide(self::APPROVER, self::PERSON, self::PERSON, false));
        $this->assertNotNull(PlanApproval::refusalToDecide(self::PERSON, self::PERSON, self::PERSON, false), 'own approver and own person is still refused');
        $this->assertNull(PlanApproval::refusalToDecide(null, self::ADMIN, self::ADMIN, true));
        $this->assertNotNull(PlanApproval::refusalToDecide(null, self::PERSON, 0, false), 'an unidentified caller is never the approver');
    }
}
