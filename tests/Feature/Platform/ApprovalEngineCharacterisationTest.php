<?php

namespace Tests\Feature\Platform;

use App\Services\Platform\ApprovalEngine;
use App\Services\Platform\WorkflowChainSelector;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Sb0Fixtures;
use Tests\TestCase;

/**
 * CHARACTERISATION of `App\Services\Platform\ApprovalEngine` (and the chain selection it stands on) as it behaves on 15 Dec 2026. Track S0 of the Workflows and Schedules "Stage B".
 *
 * THIS FILE CHANGES NO BEHAVIOUR AND ENDORSES NONE. Every assertion is something the code does today; where that looks like a bug or an oddity the test says so in a comment that starts
 * `CHARACTERISATION: observed 15 Dec 2026, not endorsed`. A later change to the engine must either keep these tests green or edit them on purpose.
 *
 * What other tests already pin and is NOT repeated here: the voided chain and its audit event (`Ws021ChainVoidedTest`), the switch for automatic decisions as a configuration key and
 * the refusal to save one (`Ws021Ws022DefinedPiecesTest`, `Ws022Ws023DeadOptionsTest`), the chain write gate.
 *
 * Which KIND of check this is: a feature test on the in-memory sqlite database, driving the engine class and its two commands directly with the clock frozen (`Carbon::setTestNow`).
 * The hourly sweep's `DATE_SUB(... INTERVAL ... HOUR)` is MariaDB's; `Tests\Support\Sb0Fixtures` translates that one shape for sqlite, so the sweeps are pinned HERE on sqlite with that
 * translation, and nothing in this file proves them on MariaDB.
 */
class ApprovalEngineCharacterisationTest extends TestCase
{
    use BuildsPlatformFixWorld;
    use Sb0Fixtures;

    private const FLOW = 'sb0_hr.sb0_offer.approval';

    private const FLOW_B = 'sb0_hr.sb0_exit.clearance';

    private const FLOW_C = 'sb0_hr.sb0_transfer.approval';

    private const SUBJECT = 'sb0_subject';

    private ApprovalEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sb0Freeze();
        Log::spy();
        $this->sb0InstallMariaDbShims();
        $this->buildPlatformFixWorld();
        // the answer must not depend on a developer's environment file
        config(['platform_services.auto_decisions_enabled' => false]);
        $this->engine = new ApprovalEngine();
    }

    protected function tearDown(): void
    {
        $this->tearDownPlatformFixWorld();
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ─── fixtures ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A two-step chain: the reporting manager (24 h, remind) then the HR manager (48 h, escalate). @param array<string, mixed> $first @param array<string, mixed> $second */
    private function twoStepChain(array $first = [], array $second = [], string $flow = self::FLOW, int $tenant = self::T): int
    {
        return $this->chain($flow, [
            $this->step($first + ['name' => 'sb0_first', 'approver_type' => 'reporting_manager', 'sla_hours' => 24, 'on_breach' => 'remind']),
            $this->step($second + ['order' => 2, 'name' => 'sb0_second', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 48, 'on_breach' => 'escalate']),
        ], 'active', $tenant);
    }

    /** A three-step chain with no deadlines: reporting manager, department head, HR manager. @param array<string, mixed> $second */
    private function threeStepChain(array $second = []): int
    {
        return $this->chain(self::FLOW, [
            $this->step(['name' => 'sb0_first', 'sla_hours' => 0, 'on_breach' => 'none']),
            $this->step($second + ['order' => 2, 'name' => 'sb0_second', 'approver_type' => 'department_head', 'sla_hours' => 0, 'on_breach' => 'none']),
            $this->step(['order' => 3, 'name' => 'sb0_third', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 0, 'on_breach' => 'none']),
        ]);
    }

    private function open(int $subjectId = 7, string $flow = self::FLOW, int $tenant = self::T): array
    {
        return $this->engine->openFor($tenant, $flow, self::SUBJECT, $subjectId);
    }

    /** @return array<string, mixed> the step now awaiting a decision */
    private function current(int $subjectId = 7): array
    {
        $step = $this->engine->currentStep(self::SUBJECT, $subjectId);
        $this->assertNotNull($step, 'a step must be pending here');

        return $step;
    }

    /** @return array<string, mixed> */
    private function decide(int $subjectId, string $decision, ?string $comment = null, ?int $by = null): array
    {
        return $this->engine->recordDecision(self::SUBJECT, $subjectId, $this->current($subjectId), $decision, ['user_id' => $by ?? $this->sb0User()], $comment);
    }

    /** @return list<string> */
    private function statuses(int $subjectId = 7): array
    {
        return array_column($this->sb0EngineRows(self::SUBJECT, $subjectId), 'status');
    }

    /** What the sweep returns, one pass, at a given number of minutes after the start. @return array<int, array<string, mixed>> */
    private function sweepAfterMinutes(int $minutes): array
    {
        $this->sb0MinutesAfterT0($minutes);

        return $this->engine->escalateOverdue();
    }

    private function snapshot(): array
    {
        return $this->sb0Dump('g2g_platform_approval_steps');
    }

    // ─── openFor / chainFor ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_opening_a_two_step_chain_freezes_a_pending_first_step_and_a_waiting_second_and_returns_the_roles(): void
    {
        $chain = $this->twoStepChain();

        $roles = $this->open();

        $this->assertSame(['reporting_manager', 'hr_manager'], $roles);
        $rows = $this->sb0EngineRows(self::SUBJECT, 7);
        $this->assertCount(2, $rows);

        [$one, $two] = $rows;
        $this->assertSame(1, (int) $one['step_order']);
        $this->assertSame('pending', $one['status']);
        $this->assertSame($this->sb0Stamp(), $one['pending_since'], 'the first step\'s clock starts at submission');
        $this->assertSame('reporting_manager', $one['approver_role']);
        $this->assertNull($one['approver_user_id']);
        $this->assertSame('sb0_first', $one['step_name']);
        $this->assertSame(24, (int) $one['sla_hours']);
        $this->assertSame('remind', $one['on_breach']);
        $this->assertSame(0, (int) $one['require_comment']);
        $this->assertSame('platform', $one['source']);
        $this->assertSame($chain, (int) $one['workflow_id']);
        $this->assertSame(self::FLOW, $one['flow_key']);
        $this->assertSame(self::SUBJECT, $one['subject_type']);
        $this->assertSame(7, (int) $one['subject_id']);
        $this->assertSame(self::T, (int) $one['sub_institute_id']);
        $this->assertNull($one['decision']);
        $this->assertNull($one['decided_at']);

        $this->assertSame(2, (int) $two['step_order']);
        $this->assertSame('waiting', $two['status']);
        $this->assertNull($two['pending_since'], 'a waiting step has no clock yet');
        $this->assertSame('hr_manager', $two['approver_role']);
        $this->assertSame(48, (int) $two['sla_hours']);
        $this->assertSame('escalate', $two['on_breach']);
    }

    public function test_the_role_list_openfor_returns_is_deduplicated_while_every_step_is_still_written(): void
    {
        $person = $this->sb0User('Sb0Ravi', 'Shah');
        $this->chain(self::FLOW, [
            $this->step(['name' => 'sb0_a', 'approver_type' => 'role', 'approver' => 'hr_manager']),
            $this->step(['order' => 2, 'name' => 'sb0_b', 'approver_type' => 'role', 'approver' => 'hr_manager']),
            $this->step(['order' => 3, 'name' => 'sb0_c', 'approver_type' => 'user', 'approver' => (string) $person]),
        ]);

        $roles = $this->open();

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. `array_unique` (ApprovalEngine.php:229) folds two steps of one role into one entry, so `count($roles)` is NOT the
        // number of steps; `LeaveApprovalWorkflow::openFor()` (LeaveApprovalWorkflow.php:316) returns every step's role, duplicates included. A named-person step contributes 'user'.
        $this->assertSame(['hr_manager', 'user'], $roles);
        $this->assertCount(3, $this->sb0EngineRows(self::SUBJECT, 7));
    }

    public function test_opening_when_no_chain_exists_writes_nothing_and_returns_an_empty_list(): void
    {
        $this->assertSame([], $this->open());
        $this->assertSame([], $this->engine->chainFor(self::T, self::FLOW));
        $this->assertSame(0, DB::table('g2g_platform_approval_steps')->count());
    }

    public function test_a_draft_a_disabled_chain_and_another_organisations_chain_govern_nothing(): void
    {
        $this->twoStepChain();
        DB::table('g2g_platform_workflows')->update(['status' => 'draft']);
        $this->assertSame([], $this->open(1));

        DB::table('g2g_platform_workflows')->update(['status' => 'disabled']);
        $this->assertSame([], $this->open(2));

        DB::table('g2g_platform_workflows')->update(['status' => 'active', 'sub_institute_id' => self::T2]);
        $this->assertSame([], $this->open(3), 'a chain of organisation 2 is not organisation 1\'s');

        $this->assertSame(0, DB::table('g2g_platform_approval_steps')->count());
    }

    public function test_opening_the_same_subject_twice_throws_on_the_unique_index_and_keeps_the_first_freeze(): void
    {
        $this->twoStepChain();
        $this->open();
        $before = $this->snapshot();

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. A second `openFor()` for the same subject (a re-submission after a send-back would do this) is not a quiet no-op: the
        // unique index (subject_type, subject_id, step_order) of the migration makes the insert throw. The engine has no re-open of its own (leave has `reopenFor()`).
        try {
            $this->open();
            $this->fail('the second freeze should have thrown');
        } catch (QueryException $e) {
            $this->assertStringContainsString('UNIQUE', strtoupper($e->getMessage()));
        }

        $this->assertSame($before, $this->snapshot(), 'the first freeze is untouched');
    }

    public function test_the_chain_is_frozen_so_deleting_it_afterwards_does_not_touch_the_open_steps(): void
    {
        $chain = $this->twoStepChain();
        $this->open();

        DB::table('g2g_platform_workflows')->where('id', $chain)->delete();

        $this->assertSame([], $this->engine->chainFor(self::T, self::FLOW), 'the point governs nothing now');
        $step = $this->current();
        $this->assertSame($chain, (int) $step['workflow_id'], 'a dangling id: the chain it came from is gone');
        $result = $this->decide(7, 'approved');
        $this->assertSame('hr_manager', $result['next'], 'and the request still walks the frozen ladder');
    }

    public function test_the_selector_says_why_it_chose_nothing_or_something(): void
    {
        $selector = new WorkflowChainSelector();

        $this->assertSame(['chain' => null, 'reason' => 'no_active_chain'], $selector->select(self::T, self::FLOW));

        $conditional = $this->chain(self::FLOW, null, 'active', self::T, ['condition' => 'sb0_amount > 5']);
        $none = $selector->select(self::T, self::FLOW);
        $this->assertNull($none['chain']);
        $this->assertSame('no_matching_chain', $none['reason'], 'every active chain is conditional and no context was given');
        $this->assertSame('no_matching_chain', $selector->select(self::T, self::FLOW, ['sb0_amount' => 5])['reason'], '5 > 5 is false');

        $hit = $selector->select(self::T, self::FLOW, ['sb0_amount' => 6]);
        $this->assertSame('selected', $hit['reason']);
        $this->assertSame($conditional, (int) $hit['chain']->id);
    }

    public function test_a_conditional_chain_beats_an_unconditional_one_even_when_it_was_saved_later(): void
    {
        $unconditional = $this->twoStepChain();
        $conditional = $this->chain(self::FLOW, [$this->step(['name' => 'sb0_big', 'approver_type' => 'role', 'approver' => 'administrator'])], 'active', self::T, ['condition' => 'sb0_amount > 5']);

        $this->assertGreaterThan($unconditional, $conditional);
        $this->assertSame(['administrator'], array_column($this->engine->chainFor(self::T, self::FLOW, ['sb0_amount' => 9]), 'approver_role'));
        $this->assertSame(['reporting_manager', 'hr_manager'], array_column($this->engine->chainFor(self::T, self::FLOW, ['sb0_amount' => 2]), 'approver_role'), 'condition not met: the catch-all');
        $this->assertSame(['reporting_manager', 'hr_manager'], array_column($this->engine->chainFor(self::T, self::FLOW), 'approver_role'), 'no context at all fails closed: the catch-all');
    }

    public function test_translation_fills_the_defaults_and_normalises_a_role_key(): void
    {
        $steps = (new WorkflowChainSelector())->translateSteps([['approver_type' => 'role', 'approver' => '  HR_Manager ']], self::T, 55);

        $this->assertSame([[
            'step_name' => null, 'sla_hours' => 0, 'on_breach' => 'none', 'require_comment' => false, 'source' => 'platform', 'workflow_id' => 55,
            'approver_role' => 'hr_manager', 'approver_user_id' => null, 'approver_user_name' => null,
        ]], $steps);
    }

    public function test_a_named_person_step_freezes_the_person_and_the_sentinel_role_user(): void
    {
        $person = $this->sb0User('Sb0Ravi', 'Shah', self::T, ['middle_name' => 'K']);
        $this->chain(self::FLOW, [$this->step(['name' => 'sb0_named', 'approver_type' => 'user', 'approver' => (string) $person])]);

        $this->open();

        $row = $this->sb0EngineRows(self::SUBJECT, 7)[0];
        $this->assertSame('user', $row['approver_role']);
        $this->assertSame($person, (int) $row['approver_user_id']);
        $this->assertSame('Sb0Ravi K Shah', $row['approver_user_name']);
    }

    // ─── stepsFor / currentStep ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_current_step_is_the_pending_step_with_the_lowest_order_and_null_when_nothing_is_pending(): void
    {
        $this->assertNull($this->engine->currentStep(self::SUBJECT, 7), 'never opened');

        $this->twoStepChain();
        $this->open();
        $current = $this->engine->currentStep(self::SUBJECT, 7);
        $this->assertSame(1, (int) $current['step_order']);
        $this->assertSame('pending', $current['status']);

        $this->decide(7, 'approved');
        $this->assertSame(2, (int) $this->engine->currentStep(self::SUBJECT, 7)['step_order']);

        $this->decide(7, 'approved');
        $this->assertNull($this->engine->currentStep(self::SUBJECT, 7), 'finished');
    }

    public function test_steps_for_returns_one_subjects_steps_in_order_and_not_another_subjects(): void
    {
        $this->twoStepChain();
        $this->open(7);
        $this->open(8);

        $steps = $this->engine->stepsFor(self::SUBJECT, 7);

        $this->assertSame([1, 2], array_map('intval', array_column($steps, 'step_order')));
        $this->assertSame([7], array_values(array_unique(array_map('intval', array_column($steps, 'subject_id')))));
        $this->assertSame([], $this->engine->stepsFor('sb0_other_subject', 7), 'the subject type is part of the key');
    }

    // ─── recordDecision ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_approving_a_step_hands_the_request_on_and_restarts_the_next_steps_clock(): void
    {
        $this->twoStepChain();
        $this->open();
        $approver = $this->sb0User('Sb0Meera', 'Iyer');

        $this->sb0HoursAfterT0(3);
        $result = $this->engine->recordDecision(self::SUBJECT, 7, $this->current(), 'approved', ['user_id' => $approver], 'looks fine');

        $this->assertSame(['final' => false, 'status' => 'pending', 'step' => 1, 'of' => 2, 'next' => 'hr_manager'], $result);
        [$one, $two] = $this->sb0EngineRows(self::SUBJECT, 7);
        $this->assertSame('approved', $one['status']);
        $this->assertSame('approved', $one['decision']);
        $this->assertSame($approver, (int) $one['approver_id']);
        $this->assertSame('Sb0Meera Iyer', $one['approver_name'], 'first and last name only');
        $this->assertSame('looks fine', $one['comment']);
        $this->assertSame($this->sb0Stamp(180), $one['decided_at']);
        $this->assertNull($one['auto_decided_reason']);
        $this->assertSame('pending', $two['status']);
        $this->assertSame($this->sb0Stamp(180), $two['pending_since'], 'the next approver\'s wait is measured from the hand-over, not from the submission');
    }

    public function test_approving_the_last_step_ends_the_chain_as_final_approved(): void
    {
        $this->twoStepChain();
        $this->open();
        $this->decide(7, 'approved');

        $result = $this->decide(7, 'approved');

        $this->assertSame(['final' => true, 'status' => 'approved', 'step' => 2, 'of' => 2, 'next' => null], $result);
        $this->assertSame(['approved', 'approved'], $this->statuses());
        $this->assertNull($this->engine->currentStep(self::SUBJECT, 7));
    }

    public function test_rejecting_a_step_skips_every_step_still_open_and_is_final(): void
    {
        $this->threeStepChain();
        $this->open();

        $result = $this->decide(7, 'rejected', 'not this year');

        $this->assertSame(['final' => true, 'status' => 'rejected', 'step' => 1, 'of' => 3, 'next' => null], $result);
        $this->assertSame(['rejected', 'skipped', 'skipped'], $this->statuses());
        $this->assertSame('not this year', $this->sb0EngineRows(self::SUBJECT, 7)[0]['comment']);
    }

    public function test_a_rejection_at_a_later_step_leaves_the_earlier_approval_as_it_was(): void
    {
        $this->threeStepChain();
        $this->open();
        $this->decide(7, 'approved');

        $result = $this->decide(7, 'rejected');

        $this->assertSame(['final' => true, 'status' => 'rejected', 'step' => 2, 'of' => 3, 'next' => null], $result);
        $this->assertSame(['approved', 'rejected', 'skipped'], $this->statuses());
    }

    public function test_a_decision_word_the_engine_does_not_know_is_recorded_as_a_rejection(): void
    {
        $this->threeStepChain();
        $this->open();

        $result = $this->decide(7, 'approve');

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. Only the exact word 'approved' approves and only 'sent_back' sends back (ApprovalEngine.php:319-320); any other string, a
        // typo such as 'approve' included, takes the rejection branch and ends the chain. The decision word is stored verbatim. Nothing in the engine validates it.
        $this->assertSame(['final' => true, 'status' => 'approve', 'step' => 1, 'of' => 3, 'next' => null], $result, 'the returned status echoes the word given');
        $rows = $this->sb0EngineRows(self::SUBJECT, 7);
        $this->assertSame('rejected', $rows[0]['status']);
        $this->assertSame('approve', $rows[0]['decision']);
        $this->assertSame(['rejected', 'skipped', 'skipped'], $this->statuses());
    }

    public function test_sending_back_at_the_first_step_returns_the_rest_to_waiting_and_leaves_nobody_pending(): void
    {
        $this->threeStepChain();
        $this->open();

        $result = $this->decide(7, 'sent_back', 'please attach the form');

        $this->assertSame(['final' => true, 'status' => 'sent_back', 'step' => 1, 'of' => 3, 'next' => null], $result);
        $this->assertSame(['sent_back', 'waiting', 'waiting'], $this->statuses());
        $this->assertSame('sent_back', $this->sb0EngineRows(self::SUBJECT, 7)[0]['decision']);
        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. Nothing is pending after a send-back and the engine has no `reopenFor()`; the domain that sent the record back is
        // the only thing that can put it in front of an approver again.
        $this->assertNull($this->engine->currentStep(self::SUBJECT, 7));
    }

    public function test_sending_back_from_a_later_step_wipes_that_steps_own_decision_and_keeps_the_earlier_approval(): void
    {
        $this->threeStepChain();
        $this->open();
        $this->decide(7, 'approved');

        $result = $this->decide(7, 'sent_back', 'amend');

        $this->assertSame(['final' => true, 'status' => 'sent_back', 'step' => 2, 'of' => 3, 'next' => null], $result);
        [$one, $two, $three] = $this->sb0EngineRows(self::SUBJECT, 7);
        $this->assertSame('approved', $one['status'], 'step 1 is not reset: the reset covers step_order > 1 only');
        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. The reset (ApprovalEngine.php:347-357) covers EVERY step after the first, the one that was just sent back included, so the
        // send-back itself leaves no trace on a later step: its status goes back to waiting and its decision, approver and comment are cleared in the same transaction.
        $this->assertSame('waiting', $two['status']);
        $this->assertNull($two['decision']);
        $this->assertNull($two['approver_id']);
        $this->assertNull($two['comment']);
        $this->assertNull($two['decided_at']);
        $this->assertSame('waiting', $three['status']);
        $this->assertNull($this->engine->currentStep(self::SUBJECT, 7), 'and nobody is pending');
    }

    public function test_sending_back_clears_the_later_steps_reminder_and_escalation_stamps_but_not_an_automatic_decision_reason(): void
    {
        $this->threeStepChain(['approver_type' => 'department_head', 'sla_hours' => 1, 'on_breach' => 'auto_approve']);
        $this->open();
        $this->decide(7, 'approved');
        config(['platform_services.auto_decisions_enabled' => true]);
        $this->sweepAfterMinutes(120);
        $this->assertSame(['approved', 'approved', 'pending'], $this->statuses(), 'the second step decided itself');
        DB::table('g2g_platform_approval_steps')->where('subject_id', 7)->where('step_order', 3)->update(['reminded_at' => $this->sb0Stamp(120), 'escalated_at' => $this->sb0Stamp(120), 'escalated_to' => 'administrator']);

        $this->decide(7, 'sent_back');

        [$one, $two, $three] = $this->sb0EngineRows(self::SUBJECT, 7);
        $this->assertSame('approved', $one['status']);
        $this->assertSame('waiting', $two['status']);
        $this->assertNull($two['decision']);
        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. The reset list (ApprovalEngine.php:352-357) has no `auto_decided_reason`, so a step that decided itself and is then
        // reset to waiting still carries the sentence "decided by the SLA rule" next to a waiting status.
        $this->assertSame('No response within 1h — decided by the SLA rule on this step.', $two['auto_decided_reason']);
        $this->assertSame('waiting', $three['status']);
        $this->assertNull($three['reminded_at']);
        $this->assertNull($three['escalated_at']);
        $this->assertNull($three['escalated_to']);
        $this->assertNull($three['pending_since']);
    }

    public function test_a_second_decision_on_a_step_already_decided_is_a_conflict_and_changes_nothing(): void
    {
        $this->twoStepChain();
        $this->open();
        $stale = $this->current();
        $first = $this->sb0User('Sb0Meera', 'Iyer');
        $second = $this->sb0User('Sb0Ravi', 'Shah');
        $this->engine->recordDecision(self::SUBJECT, 7, $stale, 'approved', ['user_id' => $first], 'first');
        $before = $this->snapshot();

        $result = $this->engine->recordDecision(self::SUBJECT, 7, $stale, 'rejected', ['user_id' => $second], 'second');

        $this->assertSame(['final' => false, 'conflict' => true, 'status' => 'pending', 'step' => 1, 'of' => 2, 'next' => null], $result);
        $this->assertSame($before, $this->snapshot(), 'not one column of one row moved');
        $this->assertSame($first, (int) $this->sb0EngineRows(self::SUBJECT, 7)[0]['approver_id']);
        $this->assertSame(['approved', 'pending'], $this->statuses(), 'the rejection did not skip the second step');
    }

    public function test_deciding_a_step_whose_turn_has_not_come_is_a_conflict_too(): void
    {
        $this->twoStepChain();
        $this->open();
        $waiting = $this->sb0EngineRows(self::SUBJECT, 7)[1];
        $before = $this->snapshot();

        $result = $this->engine->recordDecision(self::SUBJECT, 7, $waiting, 'approved', ['user_id' => $this->sb0User()]);

        $this->assertSame(['final' => false, 'conflict' => true, 'status' => 'pending', 'step' => 2, 'of' => 2, 'next' => null], $result);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_empty_comment_is_stored_as_null_and_a_missing_user_is_named_by_number(): void
    {
        $this->twoStepChain();
        $this->open();

        $this->engine->recordDecision(self::SUBJECT, 7, $this->current(), 'approved', ['user_id' => 987654], '');

        $row = $this->sb0EngineRows(self::SUBJECT, 7)[0];
        $this->assertNull($row['comment']);
        $this->assertSame('User #987654', $row['approver_name']);
        $this->assertSame(987654, (int) $row['approver_id'], 'the id is stored whether or not such a person exists');
    }

    public function test_a_step_that_requires_a_comment_can_still_be_decided_without_one(): void
    {
        $this->chain(self::FLOW, [$this->step(['name' => 'sb0_needs_words', 'require_comment' => true])]);
        $this->open();
        $this->assertSame(1, (int) $this->current()['require_comment']);

        $result = $this->decide(7, 'approved');

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. `require_comment` is frozen onto the step and read by the sweep's automatic decision, but `recordDecision()` never
        // checks it: a person's approval with no comment goes through (ApprovalEngine.php:298-345). Whether a caller refuses first was not part of this track.
        $this->assertTrue($result['final']);
        $this->assertNull($this->sb0EngineRows(self::SUBJECT, 7)[0]['comment']);
    }

    // ─── closeOpenSteps ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_closing_skips_only_the_open_steps_and_touches_no_decided_row(): void
    {
        $this->threeStepChain();
        $this->open(7);
        $this->open(8);
        $this->sb0HoursAfterT0(1);
        $this->decide(7, 'approved');
        $decided = $this->sb0EngineRows(self::SUBJECT, 7)[0];
        $other = $this->sb0EngineRows(self::SUBJECT, 8);

        $this->sb0HoursAfterT0(2);
        $closed = $this->engine->closeOpenSteps(self::SUBJECT, 7);

        $this->assertSame(2, $closed, 'the pending step and the waiting one');
        $rows = $this->sb0EngineRows(self::SUBJECT, 7);
        $this->assertSame(['approved', 'skipped', 'skipped'], array_column($rows, 'status'));
        $this->assertSame($decided, $rows[0], 'the decided row is byte for byte what it was');
        $this->assertSame($this->sb0Stamp(120), $rows[1]['updated_at']);
        $this->assertNull($rows[1]['decision'], 'skipped is a status, not a decision');
        $this->assertSame($other, $this->sb0EngineRows(self::SUBJECT, 8), 'another subject is not touched');
        $this->assertSame(0, $this->engine->closeOpenSteps(self::SUBJECT, 7), 'nothing is left to close');
    }

    public function test_closing_a_subject_that_was_never_opened_closes_nothing(): void
    {
        $this->assertSame(0, $this->engine->closeOpenSteps(self::SUBJECT, 404));
    }

    // ─── roleMayDecide ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private function stepRow(array $over = []): array
    {
        return $over + ['approver_role' => 'reporting_manager', 'approver_user_id' => null, 'escalated_at' => null, 'escalated_to' => null];
    }

    public function test_an_administrator_may_decide_any_step(): void
    {
        $this->assertTrue($this->engine->roleMayDecide($this->stepRow(), 'administrator'));
        $this->assertTrue($this->engine->roleMayDecide($this->stepRow(['approver_role' => 'user', 'approver_user_id' => 5]), 'administrator', 6), 'a named person\'s step too');
        $this->assertTrue($this->engine->roleMayDecide($this->stepRow(['escalated_at' => 'x', 'escalated_to' => 'hr_manager']), 'administrator', null));
    }

    public function test_no_role_may_decide_nothing_not_even_the_named_person(): void
    {
        $this->assertFalse($this->engine->roleMayDecide($this->stepRow(), null));
        $this->assertFalse($this->engine->roleMayDecide($this->stepRow(['approver_role' => 'user', 'approver_user_id' => 5]), null, 5), 'the user number does not help when there is no role');
    }

    public function test_a_role_step_is_decided_by_exactly_that_role_key(): void
    {
        $step = $this->stepRow(['approver_role' => 'hr_manager']);

        $this->assertTrue($this->engine->roleMayDecide($step, 'hr_manager'));
        $this->assertFalse($this->engine->roleMayDecide($step, 'hr_executive'), 'no aliasing: the other HR key is a different role here');
        $this->assertFalse($this->engine->roleMayDecide($step, 'reporting_manager'));
        $this->assertFalse($this->engine->roleMayDecide($step, 'employee'));
        $this->assertFalse($this->engine->roleMayDecide($step, 'hr'), '"hr" is a leave-screen word, not a role key');
    }

    public function test_a_reporting_manager_step_is_decided_by_any_holder_of_that_role_key_whoever_they_manage(): void
    {
        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. A step translated from `approver_type = reporting_manager` freezes the role key 'reporting_manager', and roleMayDecide
        // (ApprovalEngine.php:264-287) takes only a role key and a user id: it cannot know whose manager the person is. Any holder of the role key passes this check; whether a
        // caller narrows it to the requester's own manager is outside the engine.
        $step = $this->stepRow(['approver_role' => 'reporting_manager']);

        $this->assertTrue($this->engine->roleMayDecide($step, 'reporting_manager', 1));
        $this->assertTrue($this->engine->roleMayDecide($step, 'reporting_manager', 999));
    }

    public function test_a_named_person_step_is_decided_by_that_person_and_not_by_their_role(): void
    {
        $step = $this->stepRow(['approver_role' => 'user', 'approver_user_id' => 5]);

        $this->assertTrue($this->engine->roleMayDecide($step, 'employee', 5));
        $this->assertTrue($this->engine->roleMayDecide($this->stepRow(['approver_role' => 'user', 'approver_user_id' => '5']), 'employee', 5), 'a string id from the database is cast');
        $this->assertFalse($this->engine->roleMayDecide($step, 'employee', 6), 'somebody else, whatever their role');
        $this->assertFalse($this->engine->roleMayDecide($step, 'employee', null), 'no user number: only an administrator');
        $this->assertFalse($this->engine->roleMayDecide($this->stepRow(['approver_role' => 'hr_manager', 'approver_user_id' => 5]), 'hr_manager', 6), 'sharing the named person\'s role does not help');
    }

    public function test_an_escalated_step_may_also_be_decided_by_the_escalation_target_and_keeps_its_own_decider(): void
    {
        $roleStep = $this->stepRow(['approver_role' => 'reporting_manager', 'escalated_at' => '2026-12-15 09:00:00', 'escalated_to' => 'hr_manager']);

        $this->assertTrue($this->engine->roleMayDecide($roleStep, 'hr_manager'), 'widened');
        $this->assertTrue($this->engine->roleMayDecide($roleStep, 'reporting_manager'), 'and not reassigned');
        $this->assertFalse($this->engine->roleMayDecide($roleStep, 'department_head'), 'a third role gains nothing');

        $namedStep = $this->stepRow(['approver_role' => 'user', 'approver_user_id' => 5, 'escalated_at' => '2026-12-15 09:00:00', 'escalated_to' => 'hr_manager']);
        $this->assertTrue($this->engine->roleMayDecide($namedStep, 'hr_manager', 6));
        $this->assertTrue($this->engine->roleMayDecide($namedStep, 'employee', 5), 'the named person keeps the right');
        $this->assertFalse($this->engine->roleMayDecide($namedStep, 'employee', 6));
    }

    public function test_escalation_needs_both_the_stamp_and_the_target_to_widen_anything(): void
    {
        $this->assertFalse($this->engine->roleMayDecide($this->stepRow(['escalated_at' => '2026-12-15 09:00:00', 'escalated_to' => null]), 'hr_manager'), 'stamped, no target');
        $this->assertFalse($this->engine->roleMayDecide($this->stepRow(['escalated_at' => null, 'escalated_to' => 'hr_manager']), 'hr_manager'), 'a target with no stamp');
    }

    public function test_the_engines_role_keys_for_a_step_role_are_the_bare_key_and_nothing_wider(): void
    {
        $this->assertSame(['hr_manager'], ApprovalEngine::roleKeysFor('hr_manager'));
        $this->assertSame(['reporting_manager'], ApprovalEngine::roleKeysFor('reporting_manager'));
        $this->assertSame(['administrator'], ApprovalEngine::roleKeysFor('administrator'));
        $this->assertSame([], ApprovalEngine::roleKeysFor('hr'), 'leave\'s "hr" means both HR keys; here it means nothing');
        $this->assertSame([], ApprovalEngine::roleKeysFor('user'), 'a named person is nobody\'s role');
        $this->assertSame([], ApprovalEngine::roleKeysFor('sb0_ghost'));
    }

    // ─── the sweep: escalateOverdue ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_reminder_stamps_reminded_at_once_and_never_widens_who_may_decide(): void
    {
        $this->twoStepChain();
        $this->open();
        $first = $this->sb0EngineRows(self::SUBJECT, 7)[0];

        $rows = $this->sweepAfterMinutes(24 * 60);

        $this->assertSame([[
            'step_id' => (int) $first['id'], 'subject_type' => self::SUBJECT, 'subject_id' => 7, 'sub_institute_id' => self::T,
            'from' => 'reporting_manager', 'waiting_since' => $this->sb0Stamp(), 'to' => null, 'action' => 'remind',
        ]], $rows);
        $after = $this->sb0EngineRows(self::SUBJECT, 7)[0];
        $this->assertSame($this->sb0Stamp(24 * 60), $after['reminded_at']);
        $this->assertNull($after['escalated_at'], 'a reminder is not an escalation');
        $this->assertNull($after['escalated_to']);
        $this->assertSame('pending', $after['status']);

        $this->assertSame([], $this->sweepAfterMinutes(26 * 60), 'the next hourly pass reminds nobody again');
        $this->assertSame($this->sb0Stamp(24 * 60), $this->sb0EngineRows(self::SUBJECT, 7)[0]['reminded_at'], 'and the stamp is the first one');
    }

    public function test_an_escalation_stamps_the_next_steps_role_once_and_widens_the_step_without_reassigning_it(): void
    {
        $this->twoStepChain(['on_breach' => 'escalate']);
        $this->open();
        $first = $this->sb0EngineRows(self::SUBJECT, 7)[0];

        $rows = $this->sweepAfterMinutes(25 * 60);

        $this->assertSame([[
            'step_id' => (int) $first['id'], 'subject_type' => self::SUBJECT, 'subject_id' => 7, 'sub_institute_id' => self::T,
            'from' => 'reporting_manager', 'waiting_since' => $this->sb0Stamp(), 'to' => 'hr_manager', 'action' => 'escalate',
        ]], $rows);
        $after = $this->sb0EngineRows(self::SUBJECT, 7);
        $this->assertSame($this->sb0Stamp(25 * 60), $after[0]['escalated_at']);
        $this->assertSame('hr_manager', $after[0]['escalated_to']);
        $this->assertSame('pending', $after[0]['status'], 'still the reporting manager\'s step');
        $this->assertSame('waiting', $after[1]['status'], 'the second step is untouched');
        $this->assertTrue($this->engine->roleMayDecide($after[0], 'hr_manager'));
        $this->assertTrue($this->engine->roleMayDecide($after[0], 'reporting_manager'));

        $this->assertSame([], $this->sweepAfterMinutes(30 * 60), 'one-shot');
        $this->assertSame($this->sb0Stamp(25 * 60), $this->sb0EngineRows(self::SUBJECT, 7)[0]['escalated_at']);
    }

    public function test_an_escalation_that_would_widen_nothing_does_nothing_and_does_not_use_up_its_one_shot(): void
    {
        // the last step: there is no next step to escalate to
        $this->chain(self::FLOW, [$this->step(['name' => 'sb0_only', 'on_breach' => 'escalate', 'sla_hours' => 1])]);
        $this->open(1);
        // the next step is a named person
        $person = $this->sb0User();
        $this->chain(self::FLOW_B, [
            $this->step(['name' => 'sb0_a', 'on_breach' => 'escalate', 'sla_hours' => 1]),
            $this->step(['order' => 2, 'name' => 'sb0_named', 'approver_type' => 'user', 'approver' => (string) $person]),
        ]);
        $this->open(2, self::FLOW_B);
        // the next step has the same role
        $this->chain(self::FLOW_C, [
            $this->step(['name' => 'sb0_b', 'approver_type' => 'role', 'approver' => 'hr_manager', 'on_breach' => 'escalate', 'sla_hours' => 1]),
            $this->step(['order' => 2, 'name' => 'sb0_c', 'approver_type' => 'role', 'approver' => 'hr_manager']),
        ]);
        $this->open(3, self::FLOW_C);

        $rows = $this->sweepAfterMinutes(5 * 60);

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. The engine escalates only to the NEXT step's role and has no tenant-wide fallback target (leave falls back to its
        // `escalate_to` setting for the last step, LeaveApprovalWorkflow.php:737), so an `escalate` on the last step of a chain never does anything, however long it waits, and the
        // sweep does not even report it (ApprovalEngine.php:498-504).
        $this->assertSame([], $rows);
        foreach ([1, 2, 3] as $subject) {
            $this->assertNull($this->sb0EngineRows(self::SUBJECT, $subject)[0]['escalated_at'], "subject {$subject}");
            $this->assertNull($this->sb0EngineRows(self::SUBJECT, $subject)[0]['escalated_to'], "subject {$subject}");
        }
    }

    public function test_a_step_set_to_do_nothing_or_with_no_deadline_or_an_unknown_action_is_never_acted_on(): void
    {
        $this->chain(self::FLOW, [$this->step(['name' => 'sb0_none', 'on_breach' => 'none', 'sla_hours' => 24])]);
        $this->open(1);
        $this->chain(self::FLOW_B, [$this->step(['name' => 'sb0_no_deadline', 'on_breach' => 'remind', 'sla_hours' => 0])]);
        $this->open(2, self::FLOW_B);
        $this->chain(self::FLOW_C, [$this->step(['name' => 'sb0_unknown_action', 'on_breach' => 'sb0_shout', 'sla_hours' => 1])]);
        $this->open(3, self::FLOW_C);
        $before = $this->snapshot();

        $rows = $this->sweepAfterMinutes(1000 * 60);

        $this->assertSame([], $rows);
        $this->assertSame($before, $this->snapshot(), 'not one column moved');
    }

    public function test_a_step_is_due_at_exactly_its_deadline_and_not_a_second_before(): void
    {
        $this->chain(self::FLOW, [$this->step(['name' => 'sb0_day', 'on_breach' => 'remind', 'sla_hours' => 24])]);
        $this->open();

        Carbon::setTestNow(Carbon::parse(self::SB0_T0)->addHours(24)->subSecond());
        $this->assertSame([], $this->engine->escalateOverdue(), 'one second early');

        Carbon::setTestNow(Carbon::parse(self::SB0_T0)->addHours(24));
        $this->assertCount(1, $this->engine->escalateOverdue(), 'exactly 24 hours: `pending_since <= now - sla` is inclusive');
    }

    public function test_only_pending_steps_are_swept_a_waiting_or_decided_step_is_not(): void
    {
        $this->twoStepChain(['on_breach' => 'remind', 'sla_hours' => 1], ['on_breach' => 'remind', 'sla_hours' => 1]);
        $this->open(7);
        $this->open(8);
        $this->decide(8, 'rejected');
        $this->open(9);
        $this->decide(9, 'approved');
        $this->decide(9, 'approved');

        $rows = $this->sweepAfterMinutes(10 * 60);

        $this->assertSame([7], array_map(fn ($row) => $row['subject_id'], $rows), 'the pending first step of subject 7 only: its second step is waiting, 8 was rejected, 9 is finished');
        $this->assertNull($this->sb0EngineRows(self::SUBJECT, 7)[1]['reminded_at']);
    }

    public function test_one_sweep_touches_every_organisation_and_every_workflow_point_in_one_pass(): void
    {
        $this->twoStepChain();
        $this->twoStepChain([], [], self::FLOW, self::T2);
        $this->twoStepChain([], [], self::FLOW_B);
        $this->open(1);
        $this->open(2, self::FLOW, self::T2);
        $this->open(3, self::FLOW_B);

        $rows = $this->sweepAfterMinutes(25 * 60);

        $this->assertCount(3, $rows);
        $this->assertEqualsCanonicalizing([[1, self::T], [2, self::T2], [3, self::T]], array_map(fn ($row) => [$row['subject_id'], $row['sub_institute_id']], $rows));
        $this->assertSame(['remind'], array_values(array_unique(array_column($rows, 'action'))));
        $this->assertSame(3, DB::table('g2g_platform_approval_steps')->whereNotNull('reminded_at')->count());
    }

    public function test_an_automatic_decision_is_reported_but_not_made_while_the_switch_is_off_and_is_reported_again_every_pass(): void
    {
        $this->twoStepChain(['on_breach' => 'auto_approve']);
        $this->open();
        $first = $this->sb0EngineRows(self::SUBJECT, 7)[0];
        $before = $this->snapshot();

        $expected = [[
            'step_id' => (int) $first['id'], 'subject_type' => self::SUBJECT, 'subject_id' => 7, 'sub_institute_id' => self::T,
            'from' => 'reporting_manager', 'waiting_since' => $this->sb0Stamp(), 'to' => null, 'action' => 'auto_skipped', 'note' => 'auto-decisions are switched off',
        ]];

        $this->assertSame($expected, $this->sweepAfterMinutes(25 * 60));
        $this->assertSame($before, $this->snapshot(), 'the step is left exactly as it was');
        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. A skipped automatic decision leaves no stamp (ApprovalEngine.php:535-537), so every hourly pass reports the same step
        // again for as long as it waits.
        $this->assertSame($expected, $this->sweepAfterMinutes(26 * 60));
    }

    public function test_an_automatic_rejection_is_not_made_while_the_switch_is_off(): void
    {
        $this->twoStepChain(['on_breach' => 'auto_reject']);
        $this->open();

        $rows = $this->sweepAfterMinutes(25 * 60);

        $this->assertSame('auto_skipped', $rows[0]['action']);
        $this->assertSame(['pending', 'waiting'], $this->statuses());
    }

    public function test_an_automatic_approval_decides_in_the_name_of_the_system_and_hands_on_when_the_switch_is_on(): void
    {
        config(['platform_services.auto_decisions_enabled' => true]);
        $this->twoStepChain(['on_breach' => 'auto_approve']);
        $this->open();
        $first = $this->sb0EngineRows(self::SUBJECT, 7)[0];
        $reason = 'No response within 24h — decided by the SLA rule on this step.';

        $rows = $this->sweepAfterMinutes(25 * 60);

        $this->assertSame([[
            'step_id' => (int) $first['id'], 'subject_type' => self::SUBJECT, 'subject_id' => 7, 'sub_institute_id' => self::T,
            'from' => 'reporting_manager', 'waiting_since' => $this->sb0Stamp(), 'to' => null, 'action' => 'auto_approve', 'decision' => 'approved', 'reason' => $reason,
        ]], $rows);
        [$one, $two] = $this->sb0EngineRows(self::SUBJECT, 7);
        $this->assertSame('approved', $one['status']);
        $this->assertSame('approved', $one['decision']);
        $this->assertNull($one['approver_id'], 'nobody decided it');
        $this->assertSame('System — SLA rule', $one['approver_name']);
        $this->assertSame($reason, $one['auto_decided_reason']);
        $this->assertSame($this->sb0Stamp(25 * 60), $one['decided_at']);
        $this->assertSame('pending', $two['status']);
        $this->assertSame($this->sb0Stamp(25 * 60), $two['pending_since']);
    }

    public function test_an_automatic_rejection_ends_the_chain_when_the_switch_is_on(): void
    {
        config(['platform_services.auto_decisions_enabled' => true]);
        $this->twoStepChain(['on_breach' => 'auto_reject']);
        $this->open();

        $rows = $this->sweepAfterMinutes(25 * 60);

        $this->assertSame('auto_reject', $rows[0]['action']);
        $this->assertSame('rejected', $rows[0]['decision']);
        $this->assertSame(['rejected', 'skipped'], $this->statuses());
        $this->assertNull($this->sb0EngineRows(self::SUBJECT, 7)[0]['approver_id']);
    }

    public function test_an_automatic_approval_of_the_last_step_reports_no_final_outcome_and_leaves_nothing_pending(): void
    {
        config(['platform_services.auto_decisions_enabled' => true]);
        $this->chain(self::FLOW, [$this->step(['name' => 'sb0_only', 'on_breach' => 'auto_approve', 'sla_hours' => 24])]);
        $this->open();

        $rows = $this->sweepAfterMinutes(25 * 60);

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. The sweep decides the last step on its own, but its report row carries no `final`, `status` or `next` (unlike
        // `recordDecision()`, and unlike leave's row, which has `final`), and neither the engine nor `approvals:escalate` writes anything to the domain's own table. A domain record
        // waiting on this chain therefore never learns that its chain finished; the step table says approved and nothing is pending (ApprovalEngine.php:552-565).
        $this->assertSame('auto_approve', $rows[0]['action']);
        $this->assertArrayNotHasKey('final', $rows[0]);
        $this->assertArrayNotHasKey('next', $rows[0]);
        $this->assertSame(['approved'], $this->statuses());
        $this->assertNull($this->engine->currentStep(self::SUBJECT, 7));
    }

    public function test_a_step_that_requires_a_comment_is_never_decided_by_itself_even_with_the_switch_on(): void
    {
        config(['platform_services.auto_decisions_enabled' => true]);
        $this->twoStepChain(['on_breach' => 'auto_approve', 'require_comment' => true]);
        $this->open();

        $rows = $this->sweepAfterMinutes(25 * 60);

        $this->assertSame('auto_skipped', $rows[0]['action']);
        $this->assertSame('step requires a comment', $rows[0]['note']);
        $this->assertSame(['pending', 'waiting'], $this->statuses());
    }

    // ─── approvals:escalate ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Three overdue steps of three kinds: a reminder, an escalation and an automatic approval. */
    private function threeKindsOverdue(): void
    {
        $this->twoStepChain();
        $this->twoStepChain(['on_breach' => 'escalate'], [], self::FLOW_B);
        $this->chain(self::FLOW_C, [$this->step(['name' => 'sb0_auto', 'on_breach' => 'auto_approve', 'sla_hours' => 24])]);
        $this->open(1);
        $this->open(2, self::FLOW_B);
        $this->open(3, self::FLOW_C);
        $this->sb0HoursAfterT0(25);
    }

    public function test_the_dry_run_prints_the_counts_and_rolls_everything_back_even_a_real_decision(): void
    {
        config(['platform_services.auto_decisions_enabled' => true]);
        $this->threeKindsOverdue();
        $before = $this->snapshot();

        $exit = Artisan::call('approvals:escalate', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Dry run - nothing will be written.', $output);
        $this->assertStringContainsString('3 breached step(s): 1 remind, 1 escalate, 1 auto_approve', $output);
        $this->assertStringContainsString('sb0_subject #2', $output);
        $this->assertSame($before, $this->snapshot(), 'the reminder, the escalation and the automatic approval were all rolled back');
    }

    public function test_the_real_run_makes_the_same_changes_the_dry_run_only_described(): void
    {
        config(['platform_services.auto_decisions_enabled' => true]);
        $this->threeKindsOverdue();

        $exit = Artisan::call('approvals:escalate');
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('Dry run', $output);
        $this->assertStringContainsString('3 breached step(s): 1 remind, 1 escalate, 1 auto_approve', $output);
        $this->assertNotNull($this->sb0EngineRows(self::SUBJECT, 1)[0]['reminded_at']);
        $this->assertSame('hr_manager', $this->sb0EngineRows(self::SUBJECT, 2)[0]['escalated_to']);
        $this->assertSame('approved', $this->sb0EngineRows(self::SUBJECT, 3)[0]['status']);
    }

    public function test_the_command_says_nothing_is_overdue_when_nothing_is(): void
    {
        $this->twoStepChain();
        $this->open();

        $exit = Artisan::call('approvals:escalate');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Nothing overdue.', Artisan::output());
    }

    public function test_the_command_warns_about_the_automatic_decisions_it_did_not_make(): void
    {
        $this->twoStepChain(['on_breach' => 'auto_approve']);
        $this->open();
        $this->sb0HoursAfterT0(25);

        Artisan::call('approvals:escalate');
        $output = Artisan::output();

        $this->assertStringContainsString('1 breached step(s): 1 auto_skipped', $output);
        $this->assertStringContainsString('1 step(s) were due to be decided automatically and were not. Set platform_services.auto_decisions_enabled to allow it, or change those steps to escalate.', $output);
    }
}
