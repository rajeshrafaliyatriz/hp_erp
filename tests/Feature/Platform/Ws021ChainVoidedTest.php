<?php

namespace Tests\Feature\Platform;

use App\Models\HRMS\HrmsLeaveWorkflowSetting;
use App\Services\Events\EventRecorder;
use App\Services\Leave\LeaveApprovalWorkflow;
use App\Services\Platform\ApprovalEngine;
use App\Services\Platform\PlatformRegistry;
use App\Services\Platform\WorkflowChainSelector;
use App\Services\Talent\RequisitionApprovalWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\RecordingEventRecorder;
use Tests\TestCase;

/**
 * WS-021: when ONE step of an active approval chain cannot be turned into an approver, the chain cannot be used.
 *
 * HISTORY. Until 15 Dec 2026 the whole chain was then abandoned, nothing was frozen onto the record, and the record went through as if no chain had been configured: nobody was
 * told. This file first PINNED that (a "characterisation": a later change had to be a deliberate edit of these tests and not an accident). The owner then left the decision to the
 * engineer ("take the best decision, nothing half-done"), and the tests below were edited ON PURPOSE to the new behaviour:
 *
 *   NOW: a chain somebody configured is never silently dropped and never blocks the business. The record is gated by ONE step of its own, asked of an administrator
 *   ("Administrator check: the approval chain could not be read"); an administrator decides it in the usual way. Leave already behaves like this (pinned last).
 *
 *   1. THE NEW BEHAVIOUR, cause by cause, and what the fallback step is and who may decide it.
 *   2. THE AUDIT EVENT, unchanged in shape: one `platform.approval.chain_voided` event says which organisation, which workflow point, which record, which chain and WHY. It is
 *      recorded after the decision is made and can change nothing: an event store that is down must leave the outcome as it was (pinned below).
 *
 * Where the fall-through is: `ApprovalEngine::chainFor()` ends in `translateSteps(...) ?? []`, and `translateSteps()` returns null for the first step `translateOneStep()`
 * cannot honour. Every enforced point except leave goes through it (attendance regularisation, requisition, offer, exit clearance, transfer, capability review, task approval).
 * Leave has its own, different fall-through: it falls back to the organisation's leave settings, so a leave request is never ungated (pinned last).
 *
 * Which KIND of check this is: a feature test on the in-memory database calling the engine and the point adapters directly (the six domains' own controllers are far larger
 * worlds and are not this finding). It does not prove what any one domain's endpoint does with an empty ladder; that is read in source in the report.
 */
class Ws021ChainVoidedTest extends TestCase
{
    use BuildsPlatformFixWorld;

    private const OFFER = 'talent.recruitment.offer';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPlatformFixWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownPlatformFixWorld();
        parent::tearDown();
    }

    private function recorder(): RecordingEventRecorder
    {
        $recorder = new RecordingEventRecorder();
        $this->app->instance(EventRecorder::class, $recorder);

        return $recorder;
    }

    private function user(int $tenant = self::T, int $status = 1): int
    {
        return (int) DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'first_name' => 'Ravi', 'last_name' => 'Shah', 'sub_institute_id' => $tenant, 'status' => $status]);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> a step the platform cannot honour => a fragment its reason must contain */
    private function badSteps(): array
    {
        return [
            'a role this system does not have' => [['approver_type' => 'role', 'approver' => 'hr_manger'], '"hr_manger"'],
            'a role left blank' => [['approver_type' => 'role', 'approver' => ''], 'names none'],
            'a named person that is not a number' => [['approver_type' => 'user', 'approver' => 'abc'], '"abc"'],
            'a named person who does not exist' => [['approver_type' => 'user', 'approver' => '99999'], 'user 99999'],
            'a named person who has been switched off' => [['approver_type' => 'user', 'approver' => (string) $this->user(self::T, 0)], 'not an active person'],
            'a named person of another organisation' => [['approver_type' => 'user', 'approver' => (string) $this->user(self::T2)], 'not an active person'],
            'an approver type this system does not offer' => [['approver_type' => 'committee', 'approver' => ''], '"committee"'],
            'a step that is not a step' => [['__not_a_step__' => true], 'not a step'],
        ];
    }

    // ─── 1. today's behaviour, cause by cause ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_step_that_cannot_be_honoured_voids_the_whole_chain_and_an_administrator_is_asked_instead(): void
    {
        $this->recorder();
        $engine = new ApprovalEngine();

        foreach ($this->badSteps() as $cause => [$bad]) {
            DB::table('g2g_platform_workflows')->delete();
            DB::table('g2g_platform_approval_steps')->delete();
            // the first step is perfectly good: all-or-nothing means it is thrown away too
            $steps = isset($bad['__not_a_step__']) ? [$this->step(), 'garbage'] : [$this->step(), $this->step($bad + ['id' => 'stp_bad', 'order' => 2, 'name' => 'Second'])];
            $this->chain(self::OFFER, $steps, 'active');

            $this->assertSame(['administrator'], array_column($engine->chainFor(self::T, self::OFFER), 'approver_role'), "{$cause}: the chain is abandoned, one administrator step stands in");
            $this->assertSame(['administrator'], $engine->openFor(self::T, self::OFFER, 'talent_offer', 41), "{$cause}: the record gets an administrator to decide it, not nobody");
            $rows = DB::table('g2g_platform_approval_steps')->get();
            $this->assertCount(1, $rows, "{$cause}: not even the good first step is frozen onto the record: only the administrator check");
            $this->assertSame('pending', $rows[0]->status);
        }
    }

    public function test_the_selector_says_nothing_but_null_and_a_log_line_when_it_gives_up(): void
    {
        Log::spy();
        $selector = new WorkflowChainSelector();

        $this->assertNull($selector->translateSteps([$this->step(), $this->step(['approver_type' => 'role', 'approver' => 'ghost', 'name' => 'Ghost'])], self::T, 9));

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'platform_chain.untranslatable'
            && $context['sub_institute_id'] === self::T && $context['workflow_id'] === 9 && $context['step'] === 'Ghost' && $context['approver_type'] === 'role');
    }

    public function test_a_chain_that_can_be_honoured_is_frozen_onto_the_record_as_before(): void
    {
        $recorder = $this->recorder();
        $this->chain(self::OFFER, [$this->step(), $this->step(['order' => 2, 'name' => 'HR', 'approver_type' => 'role', 'approver' => 'hr_manager'])], 'active');

        $roles = (new ApprovalEngine())->openFor(self::T, self::OFFER, 'talent_offer', 41);

        $this->assertSame(['reporting_manager', 'hr_manager'], $roles);
        $this->assertSame(2, DB::table('g2g_platform_approval_steps')->count());
        $this->assertSame([], $recorder->lines, 'nothing is audited when nothing is voided');
    }

    public function test_no_chain_and_a_draft_chain_are_not_a_void_and_are_not_audited(): void
    {
        $recorder = $this->recorder();
        $engine = new ApprovalEngine();

        $this->assertSame([], $engine->openFor(self::T, self::OFFER, 'talent_offer', 1), 'no chain at all');
        $this->chain(self::OFFER, [$this->step(['approver_type' => 'role', 'approver' => 'ghost'])], 'draft');
        $this->assertSame([], $engine->openFor(self::T, self::OFFER, 'talent_offer', 2), 'a draft governs nothing, however broken');
        $this->chain(self::OFFER, [$this->step(['approver_type' => 'role', 'approver' => 'ghost'])], 'active', self::T2);
        $this->assertSame([], $engine->openFor(self::T, self::OFFER, 'talent_offer', 3), 'another organisation\'s chain is not this one\'s');

        $this->assertSame([], $recorder->lines);
    }

    public function test_a_chain_with_no_readable_steps_is_abandoned_the_same_way(): void
    {
        $recorder = $this->recorder();
        $engine = new ApprovalEngine();

        $empty = $this->chain(self::OFFER, [], 'active');
        $this->assertSame(['administrator'], $engine->openFor(self::T, self::OFFER, 'talent_offer', 1));
        DB::table('g2g_platform_workflows')->where('id', $empty)->update(['steps' => 'this is not json']);
        $this->assertSame(['administrator'], $engine->openFor(self::T, self::OFFER, 'talent_offer', 2));

        $lines = $recorder->of('platform.approval.chain_voided');
        $this->assertCount(2, $lines, 'both are audited: the chain governs, and gives the record nothing');
        $this->assertStringContainsString('no steps', $lines[0]['payload']['reason']);
        $this->assertStringContainsString('could not be read', $lines[1]['payload']['reason']);
    }

    public function test_the_console_still_lists_such_a_chain_as_the_one_governing_the_point(): void
    {
        $admin = $this->person('administrator', ['talent' => ['view']]);
        $this->chain(self::OFFER, [$this->step(['approver_type' => 'role', 'approver' => 'ghost'])], 'active');

        $points = $this->api('GET', '/workflow/points?module=talent', $admin)->assertOk()->json('data.points');
        $chain = collect($points)->firstWhere('key', self::OFFER)['workflows'][0];

        // The screen decides "in force" from selection alone. It cannot see that the engine will throw the chain away, so it says the chain governs while it does not.
        $this->assertTrue($chain['effective']);
        $this->assertNull($chain['ineffective_reason']);
    }

    public function test_every_ladder_the_registry_itself_suggests_can_be_honoured(): void
    {
        $selector = new WorkflowChainSelector();

        foreach ((new PlatformRegistry())->payload()['workflows'] as $point) {
            $this->assertNotNull($selector->translateSteps($point['suggested_steps'], self::T, 0), "{$point['key']}: the suggestion offered when somebody adds a first chain must itself work");
        }
    }

    // ─── 2. the audit event ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_event_says_which_organisation_which_point_which_record_which_chain_and_why(): void
    {
        $recorder = $this->recorder();
        $chain = $this->chain(self::OFFER, [$this->step(), $this->step(['order' => 2, 'name' => 'HR', 'approver_type' => 'role', 'approver' => 'hr_manger'])], 'active', self::T, ['name' => 'Offers']);

        (new ApprovalEngine())->openFor(self::T, self::OFFER, 'talent_offer', 41);

        $lines = $recorder->of('platform.approval.chain_voided');
        $this->assertCount(1, $lines, 'one event for one voided chain');
        $this->assertSame(self::T, $lines[0]['tenant']);
        $this->assertSame('talent_offer', $lines[0]['entityType'], 'filed under the record, so the record\'s own history shows it');
        $this->assertSame(41, $lines[0]['entityId']);
        $this->assertNull($lines[0]['actor'], 'the engine does not know who submitted: the system recorded it');
        $payload = $lines[0]['payload'];
        $this->assertSame(self::OFFER, $payload['flow_key']);
        $this->assertSame($chain, $payload['workflow_id']);
        $this->assertSame('Offers', $payload['workflow_name']);
        $this->assertSame('talent_offer', $payload['record_type']);
        $this->assertSame(41, $payload['record_id']);
        $this->assertSame('Step 2 ("HR") cannot be used: it names the role "hr_manger", which this system does not have.', $payload['reason']);
        $this->assertStringContainsString('administrator check was opened in its place', $payload['effect'], 'the event says what was done about it, not that nothing was');
    }

    public function test_each_cause_is_put_in_words(): void
    {
        $recorder = $this->recorder();

        foreach ($this->badSteps() as $cause => [$bad, $fragment]) {
            DB::table('g2g_platform_workflows')->delete();
            $steps = isset($bad['__not_a_step__']) ? [$this->step(), 'garbage'] : [$this->step(), $this->step($bad + ['order' => 2, 'name' => 'Second'])];
            $this->chain(self::OFFER, $steps, 'active');
            $before = count($recorder->of('platform.approval.chain_voided'));

            (new ApprovalEngine())->chainFor(self::T, self::OFFER);

            $lines = $recorder->of('platform.approval.chain_voided');
            $this->assertCount($before + 1, $lines, "{$cause}: one more event");
            $reason = end($lines)['payload']['reason'];
            $this->assertStringStartsWith('Step 2', $reason, $cause);
            $this->assertStringContainsString($fragment, $reason, $cause);
        }
    }

    public function test_the_check_made_before_a_record_exists_is_audited_too_and_names_the_chain_instead_of_a_record(): void
    {
        $recorder = $this->recorder();
        $chain = $this->chain('talent.recruitment.requisition', [$this->step(['approver_type' => 'role', 'approver' => 'ghost', 'name' => 'Boss'])], 'active');

        // the posting does not exist yet: this is the question `store()` asks to decide between 'Requested' and 'Active'
        $this->assertTrue((new RequisitionApprovalWorkflow())->wouldApply(self::T), 'the posting is held for an administrator: it is no longer ungated');

        $lines = $recorder->of('platform.approval.chain_voided');
        $this->assertCount(1, $lines);
        $this->assertSame('platform_workflow', $lines[0]['entityType']);
        $this->assertSame($chain, $lines[0]['entityId']);
        $this->assertNull($lines[0]['payload']['record_type']);
        $this->assertNull($lines[0]['payload']['record_id']);
        $this->assertSame('talent.recruitment.requisition', $lines[0]['payload']['flow_key']);
    }

    public function test_the_event_reaches_the_real_event_store(): void
    {
        (require base_path('database/migrations/2026_08_10_140000_create_g2g_event_store.php'))->up();
        $this->chain(self::OFFER, [$this->step(['approver_type' => 'role', 'approver' => 'ghost'])], 'active');

        (new ApprovalEngine())->openFor(self::T, self::OFFER, 'talent_offer', 41);

        $row = DB::table('g2g_event')->where('type', 'platform.approval.chain_voided')->first();
        $this->assertNotNull($row);
        $this->assertSame(self::T, (int) $row->sub_institute_id);
        $this->assertSame('talent_offer', $row->entity_type);
        $this->assertSame(41, (int) $row->entity_id);
        $this->assertNull($row->actor_id);
        $this->assertSame(self::OFFER, json_decode($row->payload, true)['flow_key']);
    }

    public function test_an_event_store_that_is_down_changes_no_outcome(): void
    {
        $recorder = $this->recorder();
        $recorder->failWith = 'the event store is down';
        $this->chain(self::OFFER, [$this->step(['approver_type' => 'role', 'approver' => 'ghost'])], 'active');

        $this->assertSame(['administrator'], (new ApprovalEngine())->openFor(self::T, self::OFFER, 'talent_offer', 41), 'same answer as when the event is written');
        $this->assertSame(1, DB::table('g2g_platform_approval_steps')->count(), 'the administrator check is still opened');
    }

    public function test_a_missing_event_table_changes_no_outcome_either(): void
    {
        // no recorder bound, no g2g_event table in this world: the real recorder throws on the insert
        $this->chain(self::OFFER, [$this->step(['approver_type' => 'role', 'approver' => 'ghost'])], 'active');

        $this->assertSame(['administrator'], (new ApprovalEngine())->openFor(self::T, self::OFFER, 'talent_offer', 41));
    }

    // ─── the administrator check: what it is and who may decide it ─────────────────────────────────────────────────────────────────────

    public function test_the_administrator_check_is_one_ordinary_pending_step_that_says_why_it_exists(): void
    {
        $chain = $this->chain(self::OFFER, [$this->step(['approver_type' => 'role', 'approver' => 'ghost'])], 'active');

        (new ApprovalEngine())->openFor(self::T, self::OFFER, 'talent_offer', 41);

        $row = DB::table('g2g_platform_approval_steps')->first();
        $this->assertSame('Administrator check: the approval chain could not be read', $row->step_name);
        $this->assertSame('administrator', $row->approver_role);
        $this->assertNull($row->approver_user_id);
        $this->assertSame(1, (int) $row->step_order);
        $this->assertSame($chain, (int) $row->workflow_id, 'it points at the chain that could not be read, so a person can find and fix it');
        $this->assertSame(self::OFFER, $row->flow_key);
        $this->assertSame('none', $row->on_breach, 'no clock: it simply waits for an administrator');
        $this->assertNotNull($row->pending_since);
    }

    public function test_only_an_administrator_may_decide_it_and_deciding_it_finishes_the_approval(): void
    {
        $this->chain(self::OFFER, [$this->step(['approver_type' => 'role', 'approver' => 'ghost'])], 'active');
        $engine = new ApprovalEngine();
        $engine->openFor(self::T, self::OFFER, 'talent_offer', 41);
        $step = $engine->currentStep('talent_offer', 41);

        $this->assertTrue($engine->roleMayDecide($step, 'administrator', 1));
        $this->assertFalse($engine->roleMayDecide($step, 'hr_manager', 2), 'an HR manager does not stand in for the broken chain');
        $this->assertFalse($engine->roleMayDecide($step, 'employee', 3));

        // recordDecision builds the approver's name with MySQL's CONCAT_WS, which sqlite does not have.
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$parts) => implode($separator, array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
        $result = $engine->recordDecision('talent_offer', 41, $step, 'approved', ['user_id' => $this->user()]);
        $this->assertTrue($result['final'], 'one administrator decision completes the approval');
        $this->assertSame('approved', $result['status']);
    }

    public function test_a_chain_that_can_be_read_is_not_replaced_and_no_chain_still_means_nothing_to_enforce(): void
    {
        $engine = new ApprovalEngine();
        $this->assertSame([], $engine->openFor(self::T, self::OFFER, 'talent_offer', 1), 'no chain: nothing is enforced, exactly as before');

        $this->chain(self::OFFER, [$this->step()], 'active');
        $this->assertSame(['reporting_manager'], $engine->openFor(self::T, self::OFFER, 'talent_offer', 2), 'a good chain is used as it is');
    }

    // ─── leave is the one point that is NOT ungated ────────────────────────────────────────────────────────────────────────────────────

    public function test_leave_falls_back_to_the_organisations_own_settings_so_a_leave_request_is_never_ungated(): void
    {
        (require base_path('database/migrations/2026_07_25_100100_create_hrms_leave_workflow_settings_table.php'))->up();
        HrmsLeaveWorkflowSetting::create(['sub_institute_id' => self::T, 'reporting_manager_enabled' => true, 'department_head_enabled' => false, 'hr_enabled' => false, 'multi_level_enabled' => false]);
        $this->chain('hrms.leave.approval', [$this->step(['approver_type' => 'role', 'approver' => 'ghost'])], 'active');

        $chain = app(LeaveApprovalWorkflow::class)->chainFor(self::T);

        $this->assertSame(['reporting_manager'], array_column($chain, 'approver_role'), 'the settings ladder governs');
        $this->assertSame(['settings'], array_unique(array_column($chain, 'source')), 'and says it is the settings ladder, not the broken chain');
    }
}
