<?php

namespace Tests\Feature\Leave;

use App\Models\HRMS\HrmsLeaveWorkflowSetting;
use App\Services\Leave\LeaveApprovalWorkflow;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Platform\BuildsPlatformFixWorld;
use Tests\Support\Sb0Fixtures;
use Tests\TestCase;

/**
 * CHARACTERISATION of `App\Services\Leave\LeaveApprovalWorkflow` (the leave engine, over `hrms_leave_approval_steps`) and of the held `leave:escalate` command, as they behave on
 * 15 Dec 2026. Track S0 of the Workflows and Schedules "Stage B".
 *
 * THIS FILE CHANGES NO BEHAVIOUR AND ENDORSES NONE. Where the code does something that looks like a bug or an oddity, the test pins what it does and the comment above it starts
 * `CHARACTERISATION: observed 15 Dec 2026, not endorsed`. A later change must keep these green or edit them on purpose.
 *
 * What other tests already pin and is not repeated: the chain with one step the translator cannot honour falling back to the settings ladder, for the one cause "a role this system does
 * not have" (`Ws021ChainVoidedTest::test_leave_falls_back_to_...`). This file widens that to every cause, because it is the fact that "leave is never left without an approver".
 *
 * What is pinned is what the SERVICE returns and writes. What `LeaveRequestApiController` does with the answer (changing `hrms_emp_leaves.status`, notifying) is not part of this track.
 *
 * Which KIND of check this is: a feature test on the in-memory sqlite database with the clock frozen (`Carbon::setTestNow`). The hourly sweep's `DATE_SUB(... INTERVAL ... HOUR)` is
 * MariaDB's and `Tests\Support\Sb0Fixtures` translates that one shape for sqlite, so the sweeps are pinned here on sqlite with that translation, not on MariaDB. The non-dry-run
 * `leave:escalate` is not run: it notifies people through `LeaveNotifier`, which is another world.
 */
class LeaveApprovalCharacterisationTest extends TestCase
{
    use BuildsPlatformFixWorld;
    use Sb0Fixtures;

    private const FLOW = LeaveApprovalWorkflow::LEAVE_FLOW_KEY;

    private LeaveApprovalWorkflow $wf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sb0Freeze();
        Log::spy();
        $this->sb0InstallMariaDbShims();
        $this->buildPlatformFixWorld();
        $this->sb0BuildLeaveWorld();
        config(['leave.auto_decisions_enabled' => false, 'platform_services.auto_decisions_enabled' => false]);
        $this->wf = new LeaveApprovalWorkflow();
    }

    protected function tearDown(): void
    {
        $this->tearDownPlatformFixWorld();
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ─── fixtures ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $over */
    private function leave(array $over = []): int
    {
        return (int) DB::table('hrms_emp_leaves')->insertGetId($over + ['sub_institute_id' => self::T, 'user_id' => null, 'leave_type_id' => 3, 'status' => 'pending', 'chargeable_days' => 2]);
    }

    /** @param array<string, mixed> $settings */
    private function settings(array $settings, int $tenant = self::T): HrmsLeaveWorkflowSetting
    {
        return HrmsLeaveWorkflowSetting::create(['sub_institute_id' => $tenant] + $settings);
    }

    /** @param list<array<string, mixed>>|null $steps @param array<string, mixed> $over */
    private function leaveChain(?array $steps = null, string $status = 'active', int $tenant = self::T, array $over = []): int
    {
        return $this->chain(self::FLOW, $steps, $status, $tenant, $over);
    }

    /** The two-step platform ladder most decision tests walk: reporting manager (24 h, remind) then HR manager (48 h, escalate). */
    private function twoStepLeaveChain(): int
    {
        return $this->leaveChain([
            $this->step(['name' => 'sb0_first', 'approver_type' => 'reporting_manager', 'sla_hours' => 24, 'on_breach' => 'remind']),
            $this->step(['order' => 2, 'name' => 'sb0_second', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 48, 'on_breach' => 'escalate']),
        ]);
    }

    /** @return list<string> */
    private function ladder(array $settings, int $tenant): array
    {
        $this->settings($settings, $tenant);

        return LeaveApprovalWorkflow::rolesOf($this->wf->chainFor($tenant));
    }

    /** @return array<string, mixed> */
    private function current(int $leaveId): array
    {
        $step = $this->wf->currentStep($leaveId);
        $this->assertNotNull($step, 'a step must be pending here');

        return $step;
    }

    /** @return array<string, mixed> */
    private function decide(int $leaveId, string $decision, ?string $comment = null, ?int $by = null): array
    {
        return $this->wf->recordDecision($leaveId, $this->current($leaveId), $decision, ['user_id' => $by ?? $this->sb0User()], $comment);
    }

    /** @return list<string> */
    private function statuses(int $leaveId): array
    {
        return array_column($this->sb0LeaveRows($leaveId), 'status');
    }

    /** One sweep at a number of hours after the start. @return array<int, array<string, mixed>> */
    private function sweep(int $hours, ?int $tenant = null): array
    {
        $this->sb0HoursAfterT0($hours);

        return $this->wf->escalateOverdue($tenant);
    }

    // ─── the settings ladder ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_tenant_that_never_saved_a_workflow_gets_the_defaults_a_single_reporting_manager_step(): void
    {
        $chain = $this->wf->chainFor(self::T);

        $this->assertSame([[
            'approver_role' => 'reporting_manager', 'approver_user_id' => null, 'approver_user_name' => null, 'step_name' => null, 'sla_hours' => null,
            'on_breach' => null, 'require_comment' => false, 'source' => 'settings', 'workflow_id' => null,
        ]], $chain);
    }

    public function test_with_multi_level_off_only_the_first_enabled_role_decides(): void
    {
        $this->assertSame(['reporting_manager'], $this->ladder(['reporting_manager_enabled' => true, 'department_head_enabled' => true, 'hr_enabled' => true, 'multi_level_enabled' => false], 11));
        $this->assertSame(['department_head'], $this->ladder(['reporting_manager_enabled' => false, 'department_head_enabled' => true, 'hr_enabled' => true, 'multi_level_enabled' => false], 12));
        $this->assertSame(['hr'], $this->ladder(['reporting_manager_enabled' => false, 'department_head_enabled' => false, 'hr_enabled' => true, 'multi_level_enabled' => false], 13));
    }

    public function test_with_multi_level_on_the_first_n_enabled_roles_in_the_fixed_order_decide(): void
    {
        $all = ['reporting_manager_enabled' => true, 'department_head_enabled' => true, 'hr_enabled' => true, 'multi_level_enabled' => true];

        $this->assertSame(['reporting_manager', 'department_head'], $this->ladder($all + ['multi_level_count' => 2], 21));
        $this->assertSame(['reporting_manager', 'department_head', 'hr'], $this->ladder($all + ['multi_level_count' => 3], 22));
        $this->assertSame(['reporting_manager', 'department_head', 'hr'], $this->ladder($all + ['multi_level_count' => 9], 23), 'a count above what is enabled is cut to what is enabled');
        $this->assertSame(['reporting_manager'], $this->ladder($all + ['multi_level_count' => 0], 24), 'a count of zero still means one step');
    }

    public function test_a_tenant_that_switched_every_approver_off_is_given_a_single_hr_step(): void
    {
        $this->assertSame(['hr'], $this->ladder(['reporting_manager_enabled' => false, 'department_head_enabled' => false, 'hr_enabled' => false, 'multi_level_enabled' => true, 'multi_level_count' => 3], 31));
    }

    public function test_opening_a_settings_request_freezes_one_row_per_role_with_the_platform_columns_empty(): void
    {
        $this->settings(['reporting_manager_enabled' => true, 'department_head_enabled' => true, 'hr_enabled' => true, 'multi_level_enabled' => true, 'multi_level_count' => 3]);
        $leave = $this->leave();

        $roles = $this->wf->openFor($leave, self::T);

        $this->assertSame(['reporting_manager', 'department_head', 'hr'], $roles);
        $rows = $this->sb0LeaveRows($leave);
        $this->assertSame(['pending', 'waiting', 'waiting'], array_column($rows, 'status'));
        $this->assertSame($this->sb0Stamp(), $rows[0]['pending_since']);
        $this->assertNull($rows[1]['pending_since']);
        foreach ($rows as $row) {
            $this->assertSame('settings', $row['source']);
            $this->assertNull($row['sla_hours']);
            $this->assertNull($row['on_breach']);
            $this->assertNull($row['workflow_id']);
            $this->assertNull($row['approver_user_id']);
            $this->assertNull($row['step_name']);
            $this->assertSame(0, (int) $row['require_comment']);
        }
    }

    // ─── an active platform chain wins ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_active_platform_chain_wins_over_the_settings_ladder_and_is_frozen_onto_the_request(): void
    {
        $this->settings(['reporting_manager_enabled' => true, 'department_head_enabled' => false, 'hr_enabled' => false]);
        $chain = $this->leaveChain([
            $this->step(['name' => 'sb0_signoff', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 48, 'on_breach' => 'escalate', 'require_comment' => true]),
            $this->step(['order' => 2, 'name' => 'sb0_head', 'approver_type' => 'department_head', 'sla_hours' => 0, 'on_breach' => 'none']),
        ]);
        $leave = $this->leave();

        $roles = $this->wf->openFor($leave, self::T);

        $this->assertSame(['hr_manager', 'department_head'], $roles, 'the settings ladder (reporting manager) is ignored');
        $rows = $this->sb0LeaveRows($leave);
        $this->assertSame(['pending', 'waiting'], array_column($rows, 'status'));
        $this->assertSame('platform', $rows[0]['source']);
        $this->assertSame($chain, (int) $rows[0]['workflow_id']);
        $this->assertSame('sb0_signoff', $rows[0]['step_name']);
        $this->assertSame(48, (int) $rows[0]['sla_hours']);
        $this->assertSame('escalate', $rows[0]['on_breach']);
        $this->assertSame(1, (int) $rows[0]['require_comment']);
        $this->assertSame(0, (int) $rows[1]['sla_hours'], 'a platform step\'s 0 means "explicitly no deadline", not NULL');
    }

    public function test_the_role_list_leave_returns_keeps_duplicates_unlike_the_generic_engine(): void
    {
        $this->leaveChain([
            $this->step(['approver_type' => 'role', 'approver' => 'hr_manager']),
            $this->step(['order' => 2, 'approver_type' => 'role', 'approver' => 'hr_manager']),
        ]);
        $leave = $this->leave();

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. `rolesOf()` (LeaveApprovalWorkflow.php:316) returns one entry per step, so `count()` is the number of steps; the
        // generic engine's `openFor()` returns `array_unique` of the roles (ApprovalEngine.php:229). Two engines, two meanings of "the list of roles".
        $this->assertSame(['hr_manager', 'hr_manager'], $this->wf->openFor($leave, self::T));
    }

    public function test_a_draft_a_disabled_chain_and_another_organisations_chain_leave_the_settings_ladder_in_force(): void
    {
        $this->settings(['reporting_manager_enabled' => false, 'department_head_enabled' => true, 'hr_enabled' => false]);
        $chain = $this->leaveChain([$this->step(['approver_type' => 'role', 'approver' => 'hr_manager'])], 'draft');

        $this->assertSame(['department_head'], LeaveApprovalWorkflow::rolesOf($this->wf->chainFor(self::T)), 'a draft governs nothing');

        DB::table('g2g_platform_workflows')->where('id', $chain)->update(['status' => 'disabled']);
        $this->assertSame(['department_head'], LeaveApprovalWorkflow::rolesOf($this->wf->chainFor(self::T)), 'nor does a disabled one');

        DB::table('g2g_platform_workflows')->where('id', $chain)->update(['status' => 'active', 'sub_institute_id' => self::T2]);
        $this->assertSame(['department_head'], LeaveApprovalWorkflow::rolesOf($this->wf->chainFor(self::T)), 'nor another organisation\'s');
    }

    public function test_a_chain_deleted_while_a_request_is_in_flight_does_not_strand_it(): void
    {
        $chain = $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        DB::table('g2g_platform_workflows')->where('id', $chain)->delete();

        $step = $this->current($leave);
        $this->assertSame($chain, (int) $step['workflow_id'], 'a dangling id');
        $this->assertSame(24, (int) $step['sla_hours'], 'the rule travelled on the row');
        $this->assertSame('hr_manager', $this->decide($leave, 'approved')['next']);
    }

    // ─── a chain that cannot be used falls back to the settings ladder ─────────────────────────────────────────────────────────────

    /** @return array<string, array{0: array<string, mixed>}> */
    private function unusableSteps(): array
    {
        return [
            'a role this system does not have' => [['approver_type' => 'role', 'approver' => 'sb0_ghost']],
            'a role left blank' => [['approver_type' => 'role', 'approver' => '']],
            'a named person that is not a number' => [['approver_type' => 'user', 'approver' => 'abc']],
            'a named person who does not exist' => [['approver_type' => 'user', 'approver' => '99999']],
            'a named person who has been switched off' => [['approver_type' => 'user', 'approver' => (string) $this->sb0User('Sb0Off', 'Person', self::T, ['status' => 0])]],
            'a named person of another organisation' => [['approver_type' => 'user', 'approver' => (string) $this->sb0User('Sb0Other', 'Person', self::T2)]],
            'an approver type this system does not offer' => [['approver_type' => 'committee', 'approver' => '']],
        ];
    }

    public function test_a_chain_with_one_untranslatable_step_falls_back_to_the_settings_ladder_whole_whatever_the_cause(): void
    {
        $this->settings(['reporting_manager_enabled' => false, 'department_head_enabled' => true, 'hr_enabled' => false]);

        foreach ($this->unusableSteps() as $cause => [$bad]) {
            DB::table('g2g_platform_workflows')->delete();
            // the first step is perfectly good: all-or-nothing means it is not used either
            $this->leaveChain([$this->step(['approver_type' => 'role', 'approver' => 'hr_manager']), $this->step($bad + ['order' => 2, 'name' => 'sb0_bad'])]);

            $chain = $this->wf->chainFor(self::T);

            $this->assertSame(['department_head'], LeaveApprovalWorkflow::rolesOf($chain), "{$cause}: the settings ladder, and not the good first step");
            $this->assertSame(['settings'], array_values(array_unique(array_column($chain, 'source'))), $cause);
        }
    }

    public function test_a_leave_request_whose_platform_chain_is_unusable_still_gets_an_approver_and_it_is_the_settings_one(): void
    {
        $this->settings(['reporting_manager_enabled' => true, 'department_head_enabled' => false, 'hr_enabled' => false]);
        $chain = $this->leaveChain([$this->step(['approver_type' => 'role', 'approver' => 'sb0_ghost', 'name' => 'sb0_Ghost'])]);
        $leave = $this->leave();

        $roles = $this->wf->openFor($leave, self::T);

        $this->assertSame(['reporting_manager'], $roles, 'leave is never left without an approver');
        $this->assertSame(['pending'], $this->statuses($leave));
        $this->assertSame('settings', $this->sb0LeaveRows($leave)[0]['source']);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'platform_chain.untranslatable'
            && $context['workflow_id'] === $chain && $context['sub_institute_id'] === self::T && $context['step'] === 'sb0_Ghost');
    }

    public function test_a_chain_with_no_steps_or_unreadable_steps_falls_back_to_the_settings_ladder(): void
    {
        $this->settings(['reporting_manager_enabled' => false, 'department_head_enabled' => true, 'hr_enabled' => false]);
        $chain = $this->leaveChain([]);

        $this->assertSame(['department_head'], LeaveApprovalWorkflow::rolesOf($this->wf->chainFor(self::T)), 'no steps');

        DB::table('g2g_platform_workflows')->where('id', $chain)->update(['steps' => 'this is not json']);
        $this->assertSame(['department_head'], LeaveApprovalWorkflow::rolesOf($this->wf->chainFor(self::T)), 'steps that are not JSON');
    }

    // ─── conditions: which of several chains governs a request ────────────────────────────────────────────────────────────────────

    /** A one-step platform chain for one role, with a condition (or none). */
    private function roleChain(string $role, string $condition = ''): int
    {
        return $this->leaveChain([$this->step(['name' => "sb0_{$role}", 'approver_type' => 'role', 'approver' => $role])], 'active', self::T, ['condition' => $condition]);
    }

    public function test_a_conditional_chain_beats_an_unconditional_one_even_when_the_unconditional_was_saved_first(): void
    {
        $unconditional = $this->roleChain('department_head');
        $conditional = $this->roleChain('hr_manager', 'leave_days > 5');
        $this->assertGreaterThan($unconditional, $conditional, 'the catch-all has the lower id');
        $long = $this->leave(['chargeable_days' => 7]);
        $short = $this->leave(['chargeable_days' => 3]);

        $this->assertSame(['hr_manager'], $this->wf->openFor($long, self::T), 'the condition is met: the conditional chain');
        $this->assertSame(['department_head'], $this->wf->openFor($short, self::T), 'not met: the catch-all');
    }

    public function test_a_condition_that_cannot_be_judged_fails_closed_to_the_catch_all(): void
    {
        $this->roleChain('department_head');
        $this->roleChain('hr_manager', 'leave_days > 5');
        $unknownDays = $this->leave(['chargeable_days' => null]);

        $this->assertSame(['department_head'], $this->wf->openFor($unknownDays, self::T), 'no leave_days in the context');
        $this->assertSame(['department_head'], LeaveApprovalWorkflow::rolesOf($this->wf->chainFor(self::T)), 'no context at all (the console\'s listing)');
    }

    public function test_when_every_active_chain_is_conditional_and_none_matches_the_settings_ladder_governs(): void
    {
        $this->settings(['reporting_manager_enabled' => false, 'department_head_enabled' => false, 'hr_enabled' => true, 'multi_level_enabled' => false]);
        $this->roleChain('administrator', 'leave_days > 5');
        $short = $this->leave(['chargeable_days' => 3]);

        $this->assertSame(['hr'], $this->wf->openFor($short, self::T));
        $this->assertSame('settings', $this->sb0LeaveRows($short)[0]['source']);
    }

    public function test_two_matching_conditional_chains_are_tied_by_the_lower_id(): void
    {
        $first = $this->roleChain('administrator', 'leave_days > 5');
        $second = $this->roleChain('hr_manager', 'leave_days > 1');
        $this->assertGreaterThan($first, $second);

        $this->assertSame(['administrator'], $this->wf->openFor($this->leave(['chargeable_days' => 7]), self::T), 'both match: the one saved first');
        $this->assertSame(['hr_manager'], $this->wf->openFor($this->leave(['chargeable_days' => 3]), self::T), 'only the second matches');
    }

    public function test_a_condition_can_name_the_leave_type_the_days_and_the_requesters_department_together(): void
    {
        $this->roleChain('department_head');
        $this->roleChain('administrator', 'leave_days > 5 AND leave_type_id = 3 AND department_id = 12');
        $inDepartment = $this->sb0User('Sb0In', 'Dept', self::T, ['department_id' => 12]);
        $elsewhere = $this->sb0User('Sb0Out', 'Dept', self::T, ['department_id' => 13]);

        $this->assertSame(['administrator'], $this->wf->openFor($this->leave(['user_id' => $inDepartment, 'chargeable_days' => 7, 'leave_type_id' => 3]), self::T), 'all three met');
        $this->assertSame(['department_head'], $this->wf->openFor($this->leave(['user_id' => $inDepartment, 'chargeable_days' => 7, 'leave_type_id' => 4]), self::T), 'the leave type differs');
        $this->assertSame(['department_head'], $this->wf->openFor($this->leave(['user_id' => $elsewhere, 'chargeable_days' => 7, 'leave_type_id' => 3]), self::T), 'the department differs');
    }

    // ─── recordDecision ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_approving_a_step_hands_the_request_on_and_restarts_the_next_steps_clock(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        $approver = $this->sb0User('Sb0Meera', 'Iyer');

        $this->sb0HoursAfterT0(3);
        $result = $this->wf->recordDecision($leave, $this->current($leave), 'approved', ['user_id' => $approver], 'fine by me');

        $this->assertSame(['final' => false, 'status' => 'pending', 'step' => 1, 'of' => 2, 'next' => 'hr_manager'], $result);
        [$one, $two] = $this->sb0LeaveRows($leave);
        $this->assertSame('approved', $one['status']);
        $this->assertSame('approved', $one['decision']);
        $this->assertSame($approver, (int) $one['approver_id']);
        $this->assertSame('Sb0Meera Iyer', $one['approver_name']);
        $this->assertSame('fine by me', $one['comment']);
        $this->assertSame($this->sb0Stamp(180), $one['decided_at']);
        $this->assertSame('pending', $two['status']);
        $this->assertSame($this->sb0Stamp(180), $two['pending_since']);
    }

    public function test_approving_the_last_step_is_final_approved_and_the_service_does_not_touch_the_request(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        $this->decide($leave, 'approved');

        $result = $this->decide($leave, 'approved');

        $this->assertSame(['final' => true, 'status' => 'approved', 'step' => 2, 'of' => 2, 'next' => null], $result);
        $this->assertSame(['approved', 'approved'], $this->statuses($leave));
        $this->assertNull($this->wf->currentStep($leave));
        $this->assertSame('pending', DB::table('hrms_emp_leaves')->where('id', $leave)->value('status'), 'changing the leave request itself is the caller\'s job on `final`');
    }

    public function test_approved_without_pay_counts_as_an_approval_and_is_echoed_back_as_the_final_status(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        $mid = $this->decide($leave, 'approved_lwp');
        $this->assertSame(['final' => false, 'status' => 'pending', 'step' => 1, 'of' => 2, 'next' => 'hr_manager'], $mid);
        $last = $this->decide($leave, 'approved_lwp');

        $this->assertSame(['final' => true, 'status' => 'approved_lwp', 'step' => 2, 'of' => 2, 'next' => null], $last, 'the status the caller is told to write is the decision word');
        $rows = $this->sb0LeaveRows($leave);
        $this->assertSame(['approved', 'approved'], array_column($rows, 'status'), 'the step is approved');
        $this->assertSame(['approved_lwp', 'approved_lwp'], array_column($rows, 'decision'), 'and remembers it was without pay');
    }

    public function test_rejecting_skips_every_open_step_and_is_final(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        $result = $this->decide($leave, 'rejected', 'no cover');

        $this->assertSame(['final' => true, 'status' => 'rejected', 'step' => 1, 'of' => 2, 'next' => null], $result);
        $this->assertSame(['rejected', 'skipped'], $this->statuses($leave));
        $this->assertSame('no cover', $this->sb0LeaveRows($leave)[0]['comment']);
    }

    public function test_a_decision_word_the_service_does_not_know_is_recorded_as_a_rejection(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        $result = $this->decide($leave, 'approve');

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. Only 'approved' and 'approved_lwp' approve and only 'sent_back' sends back (LeaveApprovalWorkflow.php:535, 544); any
        // other word, a typo included, rejects and skips the rest of the chain. Nothing in the service validates the word.
        $this->assertSame(['final' => true, 'status' => 'approve', 'step' => 1, 'of' => 2, 'next' => null], $result);
        $this->assertSame(['rejected', 'skipped'], $this->statuses($leave));
        $this->assertSame('approve', $this->sb0LeaveRows($leave)[0]['decision']);
    }

    public function test_sending_back_returns_the_later_steps_to_waiting_and_reopening_puts_step_one_in_front_of_its_approver_again(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        $result = $this->decide($leave, 'sent_back', 'attach the form');

        $this->assertSame(['final' => true, 'status' => 'sent_back', 'step' => 1, 'of' => 2, 'next' => null], $result);
        $this->assertSame(['sent_back', 'waiting'], $this->statuses($leave));
        $this->assertNull($this->wf->currentStep($leave));
        $idsBefore = array_column($this->sb0LeaveRows($leave), 'id');

        $this->sb0HoursAfterT0(5);
        $reopened = $this->wf->reopenFor($leave);

        $this->assertSame(1, $reopened);
        $rows = $this->sb0LeaveRows($leave);
        $this->assertSame($idsBefore, array_column($rows, 'id'), 'the chain is not rebuilt: the same two rows');
        $this->assertSame(['pending', 'waiting'], array_column($rows, 'status'));
        $this->assertNull($rows[0]['decision']);
        $this->assertNull($rows[0]['approver_id']);
        $this->assertNull($rows[0]['comment']);
        $this->assertSame($this->sb0Stamp(300), $rows[0]['pending_since'], 'the clock restarts at the resubmission');
    }

    public function test_sending_back_from_a_later_step_wipes_that_step_and_reopening_throws_the_first_approval_away(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        $this->decide($leave, 'approved');

        $this->decide($leave, 'sent_back');

        [$one, $two] = $this->sb0LeaveRows($leave);
        $this->assertSame('approved', $one['status'], 'step 1 is not reset by the send-back itself');
        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. As in the generic engine, the reset covers every step after the first and so also wipes the decision of the step that
        // was sent back (LeaveApprovalWorkflow.php:593-610); the send-back is visible only in the word returned to the caller.
        $this->assertSame('waiting', $two['status']);
        $this->assertNull($two['decision']);

        $this->assertSame(1, $this->wf->reopenFor($leave));
        [$one, $two] = $this->sb0LeaveRows($leave);
        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. `reopenFor()` always returns step 1 to pending and clears its decision, so the amended request is approved by step 1
        // all over again, whichever step sent it back.
        $this->assertSame('pending', $one['status']);
        $this->assertNull($one['decision']);
        $this->assertNull($one['approver_id']);
        $this->assertSame('waiting', $two['status']);
    }

    public function test_reopening_a_request_that_has_no_steps_changes_nothing_and_returns_zero(): void
    {
        $this->assertSame(0, $this->wf->reopenFor($this->leave()));
    }

    public function test_a_reminder_stamp_survives_a_send_back_and_a_reopen_so_the_step_is_never_reminded_again(): void
    {
        $this->leaveChain([$this->step(['name' => 'sb0_first', 'approver_type' => 'reporting_manager', 'sla_hours' => 1, 'on_breach' => 'remind'])]);
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        $this->assertCount(1, $this->sweep(2), 'reminded once');
        $stamp = $this->sb0LeaveRows($leave)[0]['reminded_at'];
        $this->assertNotNull($stamp);

        $this->decide($leave, 'sent_back');
        $this->wf->reopenFor($leave);

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. Neither the send-back reset (LeaveApprovalWorkflow.php:599-610) nor `reopenFor()` (:394-425) clears `reminded_at`, which the
        // generic engine does clear (ApprovalEngine.php:355). After the resubmission the one-shot reminder is already spent.
        $this->assertSame($stamp, $this->sb0LeaveRows($leave)[0]['reminded_at']);
        $this->assertSame([], $this->sweep(10), 'a step that waits again is not reminded again');
    }

    public function test_a_second_decision_on_a_step_already_decided_is_a_conflict_and_changes_nothing(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        $stale = $this->current($leave);
        $first = $this->sb0User('Sb0Meera', 'Iyer');
        $this->wf->recordDecision($leave, $stale, 'approved', ['user_id' => $first], 'first');
        $before = $this->sb0LeaveRows($leave);

        $result = $this->wf->recordDecision($leave, $stale, 'rejected', ['user_id' => $this->sb0User('Sb0Ravi', 'Shah')], 'second');

        $this->assertSame(['final' => false, 'conflict' => true, 'status' => 'pending', 'step' => 1, 'of' => 2, 'next' => null], $result);
        $this->assertSame($before, $this->sb0LeaveRows($leave));
        $this->assertSame(['approved', 'pending'], $this->statuses($leave));
    }

    public function test_an_empty_comment_is_stored_as_null_and_a_missing_user_is_named_by_number(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        $this->wf->recordDecision($leave, $this->current($leave), 'approved', ['user_id' => 987654], '');

        $row = $this->sb0LeaveRows($leave)[0];
        $this->assertNull($row['comment']);
        $this->assertSame('User #987654', $row['approver_name']);
    }

    public function test_a_step_that_requires_a_comment_can_still_be_decided_without_one(): void
    {
        $this->leaveChain([$this->step(['name' => 'sb0_needs_words', 'require_comment' => true])]);
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        $result = $this->decide($leave, 'approved');

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. `require_comment` is frozen on the step and read by the automatic decision only; `recordDecision()` does not check it.
        $this->assertTrue($result['final']);
        $this->assertNull($this->sb0LeaveRows($leave)[0]['comment']);
    }

    public function test_closing_skips_only_the_open_steps_of_that_request(): void
    {
        $this->twoStepLeaveChain();
        $one = $this->leave();
        $two = $this->leave();
        $this->wf->openFor($one, self::T);
        $this->wf->openFor($two, self::T);
        $this->decide($one, 'approved');
        $decided = $this->sb0LeaveRows($one)[0];
        $other = $this->sb0LeaveRows($two);

        $this->assertSame(1, $this->wf->closeOpenSteps($one), 'the pending second step');

        $rows = $this->sb0LeaveRows($one);
        $this->assertSame(['approved', 'skipped'], array_column($rows, 'status'));
        $this->assertSame($decided, $rows[0]);
        $this->assertSame($other, $this->sb0LeaveRows($two));
        $this->assertSame(0, $this->wf->closeOpenSteps($one));
    }

    public function test_steps_for_and_current_step_read_one_request_in_order(): void
    {
        $this->twoStepLeaveChain();
        $one = $this->leave();
        $two = $this->leave();
        $this->wf->openFor($one, self::T);
        $this->wf->openFor($two, self::T);

        $this->assertSame([1, 2], array_map('intval', array_column($this->wf->stepsFor($one), 'step_order')));
        $this->assertSame($one, (int) $this->wf->stepsFor($one)[0]['leave_id']);
        $this->assertSame(1, (int) $this->wf->currentStep($one)['step_order']);
        $this->assertNull($this->wf->currentStep(999999));
    }

    // ─── roleMayDecide ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private function stepRow(array $over = []): array
    {
        return $over + ['approver_role' => 'reporting_manager', 'approver_user_id' => null, 'escalated_at' => null, 'escalated_to' => null];
    }

    public function test_an_administrator_may_decide_every_step_and_no_role_may_decide_none(): void
    {
        $this->assertTrue($this->wf->roleMayDecide($this->stepRow(), 'administrator'));
        $this->assertTrue($this->wf->roleMayDecide($this->stepRow(['approver_role' => 'user', 'approver_user_id' => 5]), 'administrator', 6));
        $this->assertFalse($this->wf->roleMayDecide($this->stepRow(), null));
        $this->assertFalse($this->wf->roleMayDecide($this->stepRow(['approver_role' => 'user', 'approver_user_id' => 5]), null, 5));
    }

    public function test_a_settings_hr_step_may_be_decided_by_either_hr_key_but_a_platform_hr_manager_step_by_that_key_only(): void
    {
        $settingsHr = $this->stepRow(['approver_role' => 'hr']);
        $this->assertTrue($this->wf->roleMayDecide($settingsHr, 'hr_manager'));
        $this->assertTrue($this->wf->roleMayDecide($settingsHr, 'hr_executive'));
        $this->assertFalse($this->wf->roleMayDecide($settingsHr, 'reporting_manager'));

        $platformHr = $this->stepRow(['approver_role' => 'hr_manager']);
        $this->assertTrue($this->wf->roleMayDecide($platformHr, 'hr_manager'));
        $this->assertFalse($this->wf->roleMayDecide($platformHr, 'hr_executive'), 'a bare role key stands for itself and nothing wider');
        $this->assertSame(['hr_manager', 'hr_executive'], LeaveApprovalWorkflow::roleKeysFor('hr'));
        $this->assertSame(['hr_manager'], LeaveApprovalWorkflow::roleKeysFor('hr_manager'));
        $this->assertSame([], LeaveApprovalWorkflow::roleKeysFor('user'));
        $this->assertSame([], LeaveApprovalWorkflow::roleKeysFor('sb0_ghost'));
    }

    public function test_a_role_step_is_decided_by_that_role_and_a_named_person_step_by_that_person_alone(): void
    {
        $role = $this->stepRow(['approver_role' => 'department_head']);
        $this->assertTrue($this->wf->roleMayDecide($role, 'department_head'));
        $this->assertFalse($this->wf->roleMayDecide($role, 'reporting_manager'));

        $named = $this->stepRow(['approver_role' => 'user', 'approver_user_id' => 5]);
        $this->assertTrue($this->wf->roleMayDecide($named, 'employee', 5), 'whatever their role');
        $this->assertFalse($this->wf->roleMayDecide($named, 'employee', 6));
        $this->assertFalse($this->wf->roleMayDecide($named, 'employee', null), 'a caller that forgets the user number locks everybody but an administrator out');
        $this->assertFalse($this->wf->roleMayDecide($this->stepRow(['approver_role' => 'hr_manager', 'approver_user_id' => 5]), 'hr_manager', 6), 'sharing the role does not help');
    }

    public function test_an_escalated_step_may_also_be_decided_by_the_escalation_target_and_keeps_its_own_decider(): void
    {
        $step = $this->stepRow(['approver_role' => 'reporting_manager', 'escalated_at' => '2026-12-15 09:00:00', 'escalated_to' => 'hr']);

        $this->assertTrue($this->wf->roleMayDecide($step, 'hr_manager'));
        $this->assertTrue($this->wf->roleMayDecide($step, 'hr_executive'), '"hr" widens to both HR keys');
        $this->assertTrue($this->wf->roleMayDecide($step, 'reporting_manager'), 'escalation widens, it does not reassign');
        $this->assertFalse($this->wf->roleMayDecide($step, 'department_head'));

        $named = $this->stepRow(['approver_role' => 'user', 'approver_user_id' => 5, 'escalated_at' => '2026-12-15 09:00:00', 'escalated_to' => 'hr']);
        $this->assertTrue($this->wf->roleMayDecide($named, 'hr_manager', 6));
        $this->assertTrue($this->wf->roleMayDecide($named, 'employee', 5));
    }

    public function test_an_escalation_needs_both_the_stamp_and_a_target_that_names_a_role(): void
    {
        $this->assertFalse($this->wf->roleMayDecide($this->stepRow(['escalated_at' => '2026-12-15 09:00:00', 'escalated_to' => null]), 'hr_manager'));
        $this->assertFalse($this->wf->roleMayDecide($this->stepRow(['escalated_at' => null, 'escalated_to' => 'hr']), 'hr_manager'));
        $this->assertFalse($this->wf->roleMayDecide($this->stepRow(['escalated_at' => '2026-12-15 09:00:00', 'escalated_to' => 'department-head']), 'department_head'), 'the screen\'s own spelling names nobody: that is why the target is normalised before it is stamped');
        $this->assertSame('department_head', LeaveApprovalWorkflow::normaliseEscalateTo('department-head'));
        $this->assertSame('administrator', LeaveApprovalWorkflow::normaliseEscalateTo('admin'));
        $this->assertNull(LeaveApprovalWorkflow::normaliseEscalateTo('sb0_ghost'));
    }

    // ─── the sweep: escalateOverdue ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_settings_step_escalates_to_the_tenants_target_after_the_tenant_wide_time_once(): void
    {
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);   // no settings row: the defaults, 24 hours, escalate to "hr"
        $step = $this->sb0LeaveRows($leave)[0];

        $this->assertSame([], $this->sweep(23), 'not yet');

        $rows = $this->sweep(25);

        $this->assertSame([[
            'step_id' => (int) $step['id'], 'leave_id' => $leave, 'sub_institute_id' => self::T, 'from' => 'reporting_manager', 'waiting_since' => $this->sb0Stamp(), 'to' => 'hr', 'action' => 'escalate',
        ]], $rows, 'a tenant with no saved settings is still swept, with the defaults');
        $after = $this->sb0LeaveRows($leave)[0];
        $this->assertSame($this->sb0Stamp(25 * 60), $after['escalated_at']);
        $this->assertSame('hr', $after['escalated_to']);
        $this->assertTrue($this->wf->roleMayDecide($after, 'hr_manager'));
        $this->assertTrue($this->wf->roleMayDecide($after, 'hr_executive'));
        $this->assertSame([], $this->sweep(30), 'one-shot');
    }

    public function test_the_tenant_wide_time_can_be_in_days(): void
    {
        $this->settings(['escalation_time' => 2, 'escalation_unit' => 'days']);
        $this->wf->openFor($this->leave(), self::T);

        $this->assertSame([], $this->sweep(47));
        $this->assertCount(1, $this->sweep(49));
    }

    public function test_switching_the_tenant_wide_escalation_off_stops_settings_steps_but_not_a_platform_steps_own_rule(): void
    {
        $this->settings(['escalation_enabled' => false]);
        $settingsLeave = $this->leave();
        $this->wf->openFor($settingsLeave, self::T);   // a settings step: only the tenant-wide clock governs it
        $this->leaveChain([$this->step(['name' => 'sb0_own_rule', 'approver_type' => 'reporting_manager', 'sla_hours' => 1, 'on_breach' => 'remind'])]);
        $platformLeave = $this->leave();
        $this->wf->openFor($platformLeave, self::T);

        $rows = $this->sweep(50);

        $this->assertSame([$platformLeave], array_column($rows, 'leave_id'));
        $this->assertSame('remind', $rows[0]['action']);
        $this->assertNull($this->sb0LeaveRows($settingsLeave)[0]['escalated_at'], 'the legacy checkbox switched the settings step\'s clock off');
    }

    public function test_a_platform_reminder_is_one_shot_and_never_widens_who_may_decide(): void
    {
        $this->twoStepLeaveChain();
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        $first = $this->sb0LeaveRows($leave)[0];

        $rows = $this->sweep(24);

        $this->assertSame([[
            'step_id' => (int) $first['id'], 'leave_id' => $leave, 'sub_institute_id' => self::T, 'from' => 'reporting_manager', 'waiting_since' => $this->sb0Stamp(), 'to' => null, 'action' => 'remind',
        ]], $rows);
        $after = $this->sb0LeaveRows($leave)[0];
        $this->assertSame($this->sb0Stamp(24 * 60), $after['reminded_at']);
        $this->assertNull($after['escalated_at']);
        $this->assertSame([], $this->sweep(30));
        $this->assertSame($this->sb0Stamp(24 * 60), $this->sb0LeaveRows($leave)[0]['reminded_at']);
    }

    public function test_a_platform_step_escalates_to_the_next_steps_role_and_on_the_last_step_to_the_tenants_target(): void
    {
        $this->settings(['escalate_to' => 'department-head']);
        $this->leaveChain([
            $this->step(['name' => 'sb0_first', 'approver_type' => 'reporting_manager', 'sla_hours' => 1, 'on_breach' => 'escalate']),
            $this->step(['order' => 2, 'name' => 'sb0_last', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 1, 'on_breach' => 'escalate']),
        ]);
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        $this->assertSame(['hr_manager'], array_column($this->sweep(2), 'to'), 'the next step up');
        $this->decide($leave, 'approved');

        $rows = $this->sweep(4);

        // The last step has no step above it, so the tenant's own `escalate_to` ("department-head" on the screen, normalised) is the target. The generic engine has no such fallback.
        $this->assertSame(['department_head'], array_column($rows, 'to'));
        $this->assertSame('department_head', $this->sb0LeaveRows($leave)[1]['escalated_to']);
    }

    public function test_an_escalation_to_a_role_that_already_owns_the_step_is_not_made_and_does_not_burn_the_one_shot(): void
    {
        $this->settings(['escalate_to' => 'hr']);
        $this->leaveChain([$this->step(['name' => 'sb0_last', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 1, 'on_breach' => 'escalate'])]);
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        // a settings step whose role is "hr" escalating to "hr" gains nobody
        $settingsLeave = $this->leave(['sub_institute_id' => self::T2]);
        $this->settings(['reporting_manager_enabled' => false, 'department_head_enabled' => false, 'hr_enabled' => true, 'escalate_to' => 'hr'], self::T2);
        $this->wf->openFor($settingsLeave, self::T2);

        $rows = $this->sweep(30);

        // the platform hr_manager step escalating to "hr" DOES gain hr_executive, so it is made; the settings "hr" step already owns both HR keys, so nothing is made for it
        $this->assertSame([$leave], array_column($rows, 'leave_id'));
        $this->assertSame('hr', $rows[0]['to']);
        $this->assertNull($this->sb0LeaveRows($settingsLeave)[0]['escalated_at'], 'one-shot not spent');
        $this->assertSame([], array_column($this->sweep(40), 'leave_id'), 'and still nothing on the next pass');
    }

    public function test_an_automatic_decision_is_gated_by_the_leave_switch_and_not_by_the_platform_one(): void
    {
        $this->leaveChain([$this->step(['name' => 'sb0_auto', 'approver_type' => 'reporting_manager', 'sla_hours' => 24, 'on_breach' => 'auto_approve'])]);
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        $step = $this->sb0LeaveRows($leave)[0];

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. Leave reads `leave.auto_decisions_enabled` (env G2G_LEAVE_AUTO_DECIDE, LeaveApprovalWorkflow.php:799); the generic engine
        // reads `platform_services.auto_decisions_enabled` (env G2G_PLATFORM_AUTO_DECIDE, ApprovalEngine.php:174). Two kill switches for one chain screen: switching the platform one on
        // changes nothing for a leave step.
        config(['platform_services.auto_decisions_enabled' => true]);
        $skipped = $this->sweep(25);
        $this->assertSame([[
            'step_id' => (int) $step['id'], 'leave_id' => $leave, 'sub_institute_id' => self::T, 'from' => 'reporting_manager', 'waiting_since' => $this->sb0Stamp(), 'to' => null,
            'action' => 'auto_skipped', 'note' => 'auto-decisions are switched off',
        ]], $skipped);
        $this->assertSame(['pending'], $this->statuses($leave));

        config(['leave.auto_decisions_enabled' => true]);
        $reason = 'No response within 24h — decided by the SLA rule on this step.';
        $decided = $this->sweep(26);

        // the leave row carries `final` and `note`; the generic engine's carries `reason` and no `final`
        $this->assertSame([[
            'step_id' => (int) $step['id'], 'leave_id' => $leave, 'sub_institute_id' => self::T, 'from' => 'reporting_manager', 'waiting_since' => $this->sb0Stamp(), 'to' => null,
            'action' => 'auto_approve', 'decision' => 'approved', 'final' => true, 'note' => $reason,
        ]], $decided);
        $after = $this->sb0LeaveRows($leave)[0];
        $this->assertSame('approved', $after['status']);
        $this->assertNull($after['approver_id']);
        $this->assertSame('System — SLA rule', $after['approver_name']);
        $this->assertSame($reason, $after['auto_decided_reason']);
    }

    public function test_an_automatic_final_approval_leaves_the_leave_request_itself_pending_with_no_step_left_to_act_on(): void
    {
        config(['leave.auto_decisions_enabled' => true]);
        $this->leaveChain([$this->step(['name' => 'sb0_auto', 'approver_type' => 'reporting_manager', 'sla_hours' => 1, 'on_breach' => 'auto_approve'])]);
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        $this->sweep(2);

        // CHARACTERISATION: observed 15 Dec 2026, not endorsed. The sweep decides the last step and reports `final => true`, but neither the service nor `leave:escalate` writes the
        // result to `hrms_emp_leaves` (only the caller of a human decision does that). The request stays 'pending' with every step decided: nothing is left to approve it. The
        // switch is off by default, so this has not happened in production. The generic engine's sweep is in the same position for its own domains.
        $this->assertSame(['approved'], $this->statuses($leave));
        $this->assertNull($this->wf->currentStep($leave));
        $this->assertSame('pending', DB::table('hrms_emp_leaves')->where('id', $leave)->value('status'));
    }

    public function test_an_automatic_rejection_and_a_step_that_requires_a_comment_follow_the_same_gates(): void
    {
        config(['leave.auto_decisions_enabled' => true]);
        $this->leaveChain([
            $this->step(['name' => 'sb0_needs_words', 'approver_type' => 'reporting_manager', 'sla_hours' => 1, 'on_breach' => 'auto_reject', 'require_comment' => true]),
        ]);
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);

        $rows = $this->sweep(2);

        $this->assertSame('auto_skipped', $rows[0]['action']);
        $this->assertSame('step requires a comment', $rows[0]['note']);
        $this->assertSame(['pending'], $this->statuses($leave));

        DB::table('hrms_leave_approval_steps')->where('leave_id', $leave)->update(['require_comment' => 0]);
        $decided = $this->sweep(3);
        $this->assertSame('rejected', $decided[0]['decision']);
        $this->assertSame(['rejected'], $this->statuses($leave));
    }

    public function test_the_sweep_ignores_a_deleted_request_and_a_request_that_is_no_longer_pending(): void
    {
        $deleted = $this->leave();
        $approved = $this->leave();
        $live = $this->leave();
        foreach ([$deleted, $approved, $live] as $leave) {
            $this->wf->openFor($leave, self::T);
        }
        DB::table('hrms_emp_leaves')->where('id', $deleted)->update(['deleted_at' => $this->sb0Stamp(1)]);
        DB::table('hrms_emp_leaves')->where('id', $approved)->update(['status' => 'approved']);

        $rows = $this->sweep(30);

        $this->assertSame([$live], array_column($rows, 'leave_id'), 'F-135: the sweep looks at the request, not only at the step');
        $this->assertNull($this->sb0LeaveRows($deleted)[0]['escalated_at']);
        $this->assertNull($this->sb0LeaveRows($approved)[0]['escalated_at']);
    }

    public function test_the_sweep_can_be_limited_to_one_tenant_and_otherwise_takes_every_tenant(): void
    {
        $one = $this->leave();
        $two = $this->leave(['sub_institute_id' => self::T2]);
        $this->wf->openFor($one, self::T);
        $this->wf->openFor($two, self::T2);

        $this->assertSame([$two], array_column($this->sweep(30, self::T2), 'leave_id'), 'only organisation 2');
        $this->assertSame([$one], array_column($this->sweep(31), 'leave_id'), 'then everyone else: organisation 1 (organisation 2 was already escalated)');
    }

    public function test_a_tenant_whose_schedule_override_is_switched_off_is_skipped_by_the_full_sweep_but_not_by_an_explicit_tenant(): void
    {
        $one = $this->leave();
        $two = $this->leave(['sub_institute_id' => self::T2]);
        $this->wf->openFor($one, self::T);
        $this->wf->openFor($two, self::T2);
        DB::table('g2g_platform_scheduled_tasks')->insert(['sub_institute_id' => self::T2, 'task_key' => 'leave.escalate', 'disabled' => 1]);

        $this->assertSame([$one], array_column($this->sweep(30), 'leave_id'), 'organisation 2 switched the task off for itself');
        $this->assertSame([$two], array_column($this->sweep(31, self::T2), 'leave_id'), '--tenant=2 is somebody running it deliberately');
    }

    // ─── leave:escalate ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_dry_run_prints_what_would_happen_and_rolls_everything_back_even_while_the_task_is_held(): void
    {
        config(['platform_services.scheduler_hold' => ['leave.escalate']]);
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        $this->sb0HoursAfterT0(30);
        $before = $this->sb0Dump('hrms_leave_approval_steps');

        $exit = Artisan::call('leave:escalate', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Dry run - nothing will be written.', $output);
        $this->assertStringContainsString('1 breached step(s): 1 escalate', $output);
        $this->assertStringContainsString('Reporting Manager', $output);
        $this->assertSame($before, $this->sb0Dump('hrms_leave_approval_steps'), 'the hold gates the schedule line only; the command still sweeps, and the dry run wrote nothing');
        $this->assertNull($this->sb0LeaveRows($leave)[0]['escalated_at']);
    }

    public function test_the_dry_run_says_nothing_is_overdue_and_honours_the_tenant_option(): void
    {
        $this->wf->openFor($this->leave(), self::T);
        $this->sb0HoursAfterT0(30);

        Artisan::call('leave:escalate', ['--dry-run' => true, '--tenant' => '2']);

        $this->assertStringContainsString('Nothing overdue.', Artisan::output());
    }

    public function test_a_tenant_option_that_is_not_a_positive_whole_number_is_refused_rather_than_sweeping_everyone(): void
    {
        $leave = $this->leave();
        $this->wf->openFor($leave, self::T);
        $this->sb0HoursAfterT0(30);
        $before = $this->sb0Dump('hrms_leave_approval_steps');

        foreach (['abc', '0', '-3', '03x', '1.5'] as $bad) {
            $exit = Artisan::call('leave:escalate', ['--tenant' => $bad]);

            $this->assertSame(1, $exit, "--tenant={$bad}");
            $this->assertStringContainsString('--tenant must be a positive integer', Artisan::output());
        }

        $this->assertSame($before, $this->sb0Dump('hrms_leave_approval_steps'), 'nothing was swept');
    }

    /** What config/platform_services.php says when no SCHEDULER_HOLD is set anywhere, evaluated with the variable removed so a developer's environment file cannot change the answer. @return list<string> */
    private function shippedHoldList(): array
    {
        $saved = [getenv('SCHEDULER_HOLD'), $_ENV['SCHEDULER_HOLD'] ?? null, $_SERVER['SCHEDULER_HOLD'] ?? null];
        putenv('SCHEDULER_HOLD');
        unset($_ENV['SCHEDULER_HOLD'], $_SERVER['SCHEDULER_HOLD']);

        try {
            $config = require config_path('platform_services.php');
        } finally {
            if ($saved[0] !== false) {
                putenv('SCHEDULER_HOLD=' . $saved[0]);
            }
            if ($saved[1] !== null) {
                $_ENV['SCHEDULER_HOLD'] = $saved[1];
            }
            if ($saved[2] !== null) {
                $_SERVER['SCHEDULER_HOLD'] = $saved[2];
            }
        }

        return $config['scheduler_hold'];
    }

    private function scheduledEvent(string $command): Event
    {
        Artisan::call('list');   // loads routes/console.php, which registers the schedule

        $found = collect(app(Schedule::class)->events())->filter(fn (Event $event) => preg_match('/artisan[\'"]?\s+(?:[\'"])?' . preg_quote($command, '/') . '(?:\s|$|[\'"])/', (string) $event->command) === 1);
        $this->assertCount(1, $found, "{$command} must be scheduled exactly once");

        return $found->first();
    }

    public function test_leave_escalate_is_held_by_default_in_the_configuration_and_so_does_not_start_on_the_schedule(): void
    {
        $default = $this->shippedHoldList();
        $this->assertSame(['leave.escalate', 'documents.purge_trash'], $default, 'with no SCHEDULER_HOLD at all, both permanent jobs are held');

        config(['platform_services.scheduler_hold' => $default]);
        $this->assertFalse($this->scheduledEvent('leave:escalate')->filtersPass(app()), 'held: the schedule line is skipped');
        $this->assertTrue($this->scheduledEvent('approvals:escalate')->filtersPass(app()), 'the generic engine\'s sweep is not held');

        config(['platform_services.scheduler_hold' => []]);
        $this->assertTrue($this->scheduledEvent('leave:escalate')->filtersPass(app()), 'released by one setting');
    }
}
