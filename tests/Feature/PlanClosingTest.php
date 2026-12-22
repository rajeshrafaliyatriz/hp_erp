<?php

namespace Tests\Feature;

use App\Support\Competency\PlanClosing;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPlanClosingWorld;
use Tests\TestCase;

/**
 * A development plan closes only when the gap is met, or a manager closes it with a reason (PL2b; review point #4: "Completed just means every action was ticked, not that the gap
 * closed"; decisions DEC15 and DEC20).
 *
 * The REAL `updateAction`, `close`, `update`, `show`, `history` and `gaps` are driven on in-memory sqlite (tests/Support/BuildsPlanClosingWorld) against the REAL gap trait, REAL
 * settings store and REAL role resolution; only the login lookup is replaced. Every write is read back through the table or an endpoint, and the audit row is SELECTed.
 *
 * What is pinned, and why:
 *  - SWITCH OFF = TODAY: the last tick completes the plan by itself, `show` carries no new key, the gap summary has exactly the keys it had, and `close` is unreachable (a LITERAL of the
 *    old answer, so a default that flips to ON fails here first);
 *  - SWITCH ON: the last tick leaves the plan active at 100 percent; `close` is refused with the ENGINE's word on a gap (and on a rating only the person gave, when that engine switch is
 *    on), allowed when the engine says met, and a people manager's reason closes it anyway and reads back from the audit log;
 *  - who: the plan's own person never closes their own plan (whatever their role), the named approver closes only what the engine shows as met, a colleague is refused, another
 *    organisation's plan is 404 before any of that;
 *  - a plan with no competency closes exactly as it always did; a number that is not a competency (an older skill) is "not measured", never somebody else's competency;
 *  - the plan's own bar (its recorded target level) is used when the role does not require the competency; no bar at all is "no target", never met.
 */
class PlanClosingTest extends TestCase
{
    use BuildsPlanClosingWorld;

    private int $item = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPlanClosingWorld();
        Carbon::setTestNow('2026-12-07 12:00:00');

        // competency 1 "Negotiation", required level 3 by the role; the person is not rated yet
        [$this->item] = $this->requirement(1, 'Negotiation', 3);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rated(int $level, string $source = 'manual', string $at = '2026-12-01 10:00:00'): void
    {
        $this->rate(self::PERSON, $this->item, $level, $source, $source === 'self' ? self::PERSON : 999, $at);
    }

    private function tick(int $caller, int $planId, int $actionId, string $status = 'completed'): array
    {
        return $this->reply($this->planController($caller)->updateAction(Request::create('/x', 'PUT', ['status' => $status]), $planId, $actionId));
    }

    private function close(int $caller, int $planId, array $body = [], int $tenant = self::TENANT): array
    {
        return $this->reply($this->planController($caller, $tenant)->close(Request::create('/x', 'POST', $body), $planId));
    }

    private function edit(int $caller, int $planId, array $body): array
    {
        return $this->reply($this->planController($caller)->update(Request::create('/x', 'PUT', $body), $planId));
    }

    private function show(int $caller, int $planId): array
    {
        return $this->reply($this->planController($caller)->show(Request::create('/x', 'GET'), $planId));
    }

    // ---- the switch is OFF: today, exactly ----

    public function test_with_the_switch_off_the_last_tick_completes_the_plan_by_itself_exactly_as_today(): void
    {
        $this->closeOnlyWhenGapMet(false);
        $plan = $this->planFor();
        $first = $this->actionOn($plan);
        $last = $this->actionOn($plan);

        $one = $this->tick(self::MANAGER, $plan, $first);
        $this->assertSame(200, $one['status']);
        $this->assertSame(50, $one['body']['data']['plan_progress']);
        $this->assertSame('active', $this->planRow($plan)['status'], 'half done: still active');

        $two = $this->tick(self::PERSON, $plan, $last);   // the person ticks their own last action (the plan is approved)
        $this->assertSame(200, $two['status'], json_encode($two['body']));

        // THE FROZEN LITERAL of what the old code did: 100 percent completes the plan and stamps the time
        $row = $this->planRow($plan);
        $this->assertSame(100, (int) $row['progress']);
        $this->assertSame('completed', $row['status']);
        $this->assertNotNull($row['completed_at']);
        $this->assertSame(100, $two['body']['data']['plan_progress']);

        $shown = $this->show(self::PERSON, $plan)['body']['data'];
        $this->assertSame('completed', $shown['status']);
        $this->assertSame('Completed', $shown['status_label']);
        $this->assertArrayNotHasKey('closing', $shown, 'nothing new in the answer while the switch is off');
    }

    public function test_with_the_switch_off_show_has_exactly_the_keys_it_had_and_close_is_unreachable(): void
    {
        $this->closeOnlyWhenGapMet(false);
        $plan = $this->planFor();

        $keys = array_keys($this->show(self::MANAGER, $plan)['body']['data']);
        sort($keys);
        $this->assertSame([
            'action_counts', 'approval_status', 'approver_id', 'career_path', 'career_path_id', 'competency_id', 'competency_name', 'competency_source', 'completed_at', 'department',
            'department_id', 'due_date', 'due_date_label', 'employee_initials', 'employee_name', 'employee_no', 'focus_areas', 'framework_id', 'id', 'jobrole', 'next_milestone',
            'objective', 'owner_initials', 'owner_name', 'progress', 'source', 'start_date', 'start_date_label', 'starting_level', 'status', 'status_label', 'target_level', 'title', 'user_id',
        ], $keys);

        $this->rated(5);
        $closed = $this->close(self::MANAGER, $plan);
        $this->assertSame(409, $closed['status']);
        $this->assertSame(PlanClosing::switchedOff(), $closed['body']['message']);
        $this->assertSame('active', $this->planRow($plan)['status'], 'nothing was written');
        $this->assertSame([], $this->planAudit($plan));

        // the form can still set Completed, as always
        $this->assertSame(200, $this->edit(self::MANAGER, $plan, ['status' => 'completed'])['status']);
        $this->assertSame('completed', $this->planRow($plan)['status']);
    }

    // ---- the switch is ON: the last tick no longer completes the plan ----

    public function test_with_the_switch_on_the_last_tick_leaves_the_plan_active_at_100_percent_and_the_detail_says_it_waits_for_a_re_measure(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();
        $first = $this->actionOn($plan);
        $last = $this->actionOn($plan);

        $this->tick(self::MANAGER, $plan, $first);
        $this->assertFalse($this->show(self::MANAGER, $plan)['body']['data']['closing']['awaiting'], 'half done: nothing to re-measure yet');

        $two = $this->tick(self::PERSON, $plan, $last);
        $this->assertSame(200, $two['status'], json_encode($two['body']));
        $this->assertSame(100, $two['body']['data']['plan_progress']);

        $row = $this->planRow($plan);
        $this->assertSame(100, (int) $row['progress']);
        $this->assertSame('active', $row['status'], 'it did NOT complete by itself');
        $this->assertNull($row['completed_at']);

        $closing = $this->show(self::PERSON, $plan)['body']['data']['closing'];
        $this->assertTrue($closing['on']);
        $this->assertTrue($closing['applies']);
        $this->assertTrue($closing['awaiting']);
        $this->assertFalse($closing['may_close'], 'the plan\'s own person is shown no Close action');
        $this->assertFalse($closing['may_override']);

        $manager = $this->show(self::MANAGER, $plan)['body']['data']['closing'];
        $this->assertTrue($manager['may_close']);
        $this->assertTrue($manager['may_override']);

        $approver = $this->show(self::APPROVER, $plan)['body']['data']['closing'];
        $this->assertTrue($approver['may_close'], 'the named approver may try');
        $this->assertFalse($approver['may_override'], 'but not override');
    }

    public function test_a_plan_with_no_competency_still_completes_by_itself_and_closes_without_being_measured(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor(['competency_id' => null]);
        $only = $this->actionOn($plan);

        $this->tick(self::PERSON, $plan, $only);
        $this->assertSame('completed', $this->planRow($plan)['status'], 'nothing to re-measure: as today');
        $this->assertFalse($this->show(self::PERSON, $plan)['body']['data']['closing']['applies']);

        $other = $this->planFor(['competency_id' => null, 'title' => 'No competency, still open']);
        $closed = $this->close(self::MANAGER, $other);
        $this->assertSame(200, $closed['status'], json_encode($closed['body']));
        $this->assertNull($closed['body']['data']['capability']);
        $this->assertSame('completed', $this->planRow($other)['status']);
        $this->assertStringContainsString('nothing to re-measure', $this->planAudit($other)[0]['description']);
    }

    // ---- close: the engine decides ----

    public function test_close_is_refused_on_a_gap_with_the_engines_word_and_writes_nothing(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();
        $this->rated(2);   // the role needs 3

        $refused = $this->close(self::MANAGER, $plan);

        $this->assertSame(409, $refused['status']);
        $this->assertSame('Still a gap: "Negotiation" is at 2 and this plan needs 3.', $refused['body']['message']);
        $this->assertSame(['gap'], $refused['body']['errors']['capability']);
        $this->assertSame('gap', $refused['body']['data']['state']);
        $this->assertTrue($refused['body']['data']['can_override'], 'a people manager is told they may close it with a reason');

        $this->assertSame('active', $this->planRow($plan)['status']);
        $this->assertNull($this->planRow($plan)['completed_at']);
        $this->assertSame([], $this->planAudit($plan), 'a refusal leaves no audit row');
    }

    public function test_close_is_allowed_when_the_engine_says_met_and_reads_back_with_the_audit_row(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor(['progress' => 50]);
        $this->rated(4);

        $closed = $this->close(self::MANAGER, $plan);

        $this->assertSame(200, $closed['status'], json_encode($closed['body']));
        $this->assertSame('completed', $closed['body']['data']['status']);
        $this->assertFalse($closed['body']['data']['closed_with_reason']);
        $this->assertSame('met', $closed['body']['data']['capability']['state']);

        $row = $this->planRow($plan);
        $this->assertSame('completed', $row['status']);
        $this->assertNotNull($row['completed_at']);
        $this->assertSame(self::MANAGER, (int) $row['updated_by']);
        $this->assertSame(50, (int) $row['progress'], 'closed early: the progress is left honest, not painted to 100');

        $shown = $this->show(self::PERSON, $plan)['body']['data'];
        $this->assertSame('Completed', $shown['status_label']);
        $this->assertFalse($shown['closing']['awaiting']);

        $audit = $this->planAudit($plan);
        $this->assertCount(1, $audit);
        $this->assertSame('completed_development_plan', $audit[0]['action']);
        $this->assertSame(self::MANAGER, (int) $audit[0]['user_id']);
        $this->assertSame('Mona Test', $audit[0]['actor_name']);
        $this->assertStringContainsString('the capability shows the gap is met', $audit[0]['description']);
    }

    public function test_a_plan_on_an_archived_competency_is_not_closed_as_met_on_ratings_that_no_longer_count(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor(['progress' => 50]);
        $this->rated(4);
        // FO11: archive writes competency.approve_status = 'Cancelled'; an archived competency no longer counts anywhere in the gap
        if (! \Illuminate\Support\Facades\Schema::hasColumn('competency', 'approve_status')) {
            \Illuminate\Support\Facades\Schema::table('competency', fn ($t) => $t->string('approve_status')->nullable());
        }
        DB::table('competency')->where('id', 1)->update(['approve_status' => 'Cancelled']);

        $closed = $this->close(self::MANAGER, $plan);

        $this->assertSame(409, $closed['status'], json_encode($closed['body']));
        $this->assertStringContainsString('archived', json_encode($closed['body']));
        $this->assertSame('active', $this->planRow($plan)['status'], 'nothing was written');

        // a manager's written reason still closes it; RESTORING the competency brings the ordinary verdict back
        $this->assertSame(200, $this->close(self::MANAGER, $plan, ['reason' => 'The competency was retired.'])['status']);
    }

    public function test_the_verdict_is_the_gap_trait_s_own_row_the_plans_gaps_tab_shows(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();
        $this->rated(2);

        $tab = $this->reply($this->planController(self::MANAGER)->gaps(Request::create('/x', 'GET'), $plan))['body']['data']['competency_gaps']['items'];
        $this->assertSame('gap', $tab[0]['state'], 'the Gaps tab says gap for this person and competency');

        $this->assertSame(409, $this->close(self::MANAGER, $plan)['status'], 'so close says gap too');

        $this->rate(self::PERSON, $this->item, 5, 'manual', 999, '2026-12-05 10:00:00');   // a later, higher rating changes both answers together
        $tab = $this->reply($this->planController(self::MANAGER)->gaps(Request::create('/x', 'GET'), $plan))['body']['data']['competency_gaps']['items'];
        $this->assertSame('met', $tab[0]['state']);
        $this->assertSame(200, $this->close(self::MANAGER, $plan)['status']);
    }

    public function test_a_manager_closes_a_gap_with_a_reason_and_it_reads_back_from_the_history(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();
        $this->rated(2);

        $closed = $this->close(self::HR, $plan, ['reason' => 'Moved to the sales team: the role changed.']);

        $this->assertSame(200, $closed['status'], json_encode($closed['body']));
        $this->assertTrue($closed['body']['data']['closed_with_reason']);
        $this->assertSame('gap', $closed['body']['data']['capability']['state'], 'the engine still said gap: it is recorded, not hidden');
        $this->assertSame('completed', $this->planRow($plan)['status']);

        $audit = $this->planAudit($plan);
        $this->assertCount(1, $audit);
        $this->assertSame('completed_development_plan_with_reason', $audit[0]['action']);
        $this->assertSame(self::HR, (int) $audit[0]['user_id']);
        $this->assertStringContainsString('reads "Still a gap"', $audit[0]['description']);
        $this->assertSame('Moved to the sales team: the role changed.', PlanClosing::reasonIn($audit[0]['description']));

        // post then read: the plan's history endpoint, which the screen shows, carries the reason
        $history = $this->reply($this->planController(self::PERSON)->history(Request::create('/x', 'GET'), $plan))['body']['data'];
        $this->assertSame('completed_development_plan_with_reason', $history[0]['action']);
        $this->assertStringContainsString('Moved to the sales team', $history[0]['description']);
    }

    public function test_a_reason_over_500_characters_is_refused_and_nothing_is_written(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();
        $this->rated(2);

        $refused = $this->close(self::MANAGER, $plan, ['reason' => str_repeat('x', 501)]);

        $this->assertSame(422, $refused['status']);
        $this->assertSame('The reason can be at most 500 characters.', $refused['body']['message']);
        $this->assertSame('active', $this->planRow($plan)['status']);
        $this->assertSame([], $this->planAudit($plan));

        $this->assertSame(200, $this->close(self::MANAGER, $plan, ['reason' => str_repeat('x', 500)])['status'], '500 is allowed');
    }

    public function test_a_rating_only_the_person_gave_is_unverified_when_that_engine_switch_is_on_and_the_close_says_so(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();
        $this->rated(5, 'self');

        // engine switches OFF: today's engine counts a self-rating, so the plan closes (the plan switch does not make the engine stricter than it is)
        $this->assertSame(200, $this->close(self::MANAGER, $this->planFor(['title' => 'Own rating, engine switches off']))['status']);

        $this->setSwitch('self_rating_is_unverified', true);
        $refused = $this->close(self::MANAGER, $plan);
        $this->assertSame(409, $refused['status']);
        $this->assertStringStartsWith('Unverified:', $refused['body']['message']);
        $this->assertSame(['unverified'], $refused['body']['errors']['capability']);

        $this->rate(self::PERSON, $this->item, 4, 'manual', 999, '2026-12-05 10:00:00');   // somebody else rates it
        $this->assertSame(200, $this->close(self::MANAGER, $plan)['status']);
    }

    public function test_an_old_rating_is_stale_when_the_window_is_set(): void
    {
        $this->closeOnlyWhenGapMet();
        $this->setSwitch('stale_after_days', 180);
        $plan = $this->planFor();
        $this->rated(5, 'manual', '2025-01-01 10:00:00');

        $refused = $this->close(self::MANAGER, $plan);

        $this->assertSame(409, $refused['status']);
        $this->assertSame('Stale: re-check first. The newest rating of "Negotiation" is older than 180 days.', $refused['body']['message']);
    }

    public function test_a_person_nobody_has_rated_is_not_measured_yet(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();

        $refused = $this->close(self::MANAGER, $plan);

        $this->assertSame(409, $refused['status']);
        $this->assertStringStartsWith('Not measured yet:', $refused['body']['message']);
        $this->assertSame(['unmeasured'], $refused['body']['errors']['capability']);
    }

    // ---- when the role does not require the competency: the plan's own bar ----

    public function test_when_the_role_does_not_require_it_the_plans_own_target_level_is_the_bar(): void
    {
        $this->closeOnlyWhenGapMet();
        [$other] = $this->competency(2, 'Presenting', [1]);   // a competency the role does NOT require
        $plan = $this->planFor(['competency_id' => 2, 'target_level' => 4]);

        $this->rate(self::PERSON, $other, 3, 'manual', 999);
        $short = $this->close(self::MANAGER, $plan);
        $this->assertSame(409, $short['status']);
        $this->assertSame('Still a gap: "Presenting" is at 3 and this plan needs 4.', $short['body']['message']);

        $this->rate(self::PERSON, $other, 5, 'manual', 999, '2026-12-05 10:00:00');
        $this->assertSame(200, $this->close(self::MANAGER, $plan)['status']);
    }

    public function test_with_no_bar_anywhere_it_is_no_target_never_met_even_though_the_engine_switches_are_off(): void
    {
        $this->closeOnlyWhenGapMet();
        [$other] = $this->competency(2, 'Presenting', [1]);
        $plan = $this->planFor(['competency_id' => 2, 'target_level' => null]);
        $this->rate(self::PERSON, $other, 5, 'manual', 999);

        $refused = $this->close(self::MANAGER, $plan);

        $this->assertSame(409, $refused['status']);
        $this->assertStringStartsWith('No target:', $refused['body']['message']);
        $this->assertSame(['no_target'], $refused['body']['errors']['capability']);

        // and a role row with no level on it is the same
        $this->needsLevel(2, null);
        $this->assertSame(['no_target'], $this->close(self::MANAGER, $plan)['body']['errors']['capability']);
    }

    public function test_a_number_that_is_an_older_skill_is_not_measured_as_somebody_elses_competency(): void
    {
        $this->closeOnlyWhenGapMet();
        // competency 2 EXISTS in this organisation and the person is rated 5 on it - but the plan's number 7 is a skill, and 7 is not a competency here
        [$other] = $this->competency(2, 'Presenting', [1]);
        $this->rate(self::PERSON, $other, 5, 'manual', 999);
        DB::table('s_users_skills')->insert(['id' => 7, 'sub_institute_id' => self::TENANT, 'title' => 'Business Continuity Management']);
        $this->competency(7, 'A different thing with the same number', [1]);   // exists as a competency too, but the plan was saved BEFORE it
        DB::table('competency')->where('id', 7)->update(['created_at' => '2026-12-03 00:00:00']);
        $plan = $this->planFor(['competency_id' => 7, 'target_level' => 3]);

        $refused = $this->close(self::MANAGER, $plan);

        $this->assertSame(409, $refused['status']);
        $this->assertStringContainsString('"Business Continuity Management"', $refused['body']['message']);
        $this->assertStringStartsWith('Not measured yet:', $refused['body']['message']);

        // a manager can still close it, with a reason
        $this->assertSame(200, $this->close(self::MANAGER, $plan, ['reason' => 'Seeded plan, closed by hand.'])['status']);
    }

    // ---- who may close ----

    public function test_the_plans_own_person_never_closes_their_own_plan_whatever_their_role(): void
    {
        $this->closeOnlyWhenGapMet();
        $this->rated(5);
        $plan = $this->planFor();

        $employee = $this->close(self::PERSON, $plan, ['reason' => 'Please.']);
        $this->assertSame(403, $employee['status']);
        $this->assertStringContainsString('cannot close your own development plan', $employee['body']['message']);
        $this->assertSame('active', $this->planRow($plan)['status']);

        // an administrator whose own plan it is: still refused, another administrator or HR closes it
        $adminsOwn = $this->planFor(['user_id' => self::ADMIN, 'competency_id' => null, 'title' => 'The administrator\'s own plan']);
        $this->assertSame(403, $this->close(self::ADMIN, $adminsOwn)['status']);
        $this->assertSame(200, $this->close(self::HR, $adminsOwn)['status']);
        $this->assertSame([], $this->planAudit($plan));
    }

    public function test_the_named_approver_closes_what_is_met_but_cannot_override_a_gap_and_a_colleague_cannot_close_at_all(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();
        $this->rated(2);

        $this->assertSame(409, $this->close(self::APPROVER, $plan)['status'], 'the approver is told the engine\'s word');
        $override = $this->close(self::APPROVER, $plan, ['reason' => 'I think it is fine.']);
        $this->assertSame(403, $override['status']);
        $this->assertSame(PlanClosing::refusalToOverride(), $override['body']['message']);
        $this->assertSame('active', $this->planRow($plan)['status']);

        $colleague = $this->close(self::COLLEAGUE, $plan, ['reason' => 'Why not.']);
        $this->assertSame(403, $colleague['status']);
        $this->assertStringContainsString('Only the approver named on this plan, a people manager or HR', $colleague['body']['message']);

        $this->rate(self::PERSON, $this->item, 5, 'manual', 999, '2026-12-05 10:00:00');
        $this->assertSame(200, $this->close(self::APPROVER, $plan)['status'], 'once the engine says met the approver may close it');
        $this->assertSame(self::APPROVER, (int) $this->planAudit($plan)[0]['user_id']);
    }

    public function test_another_organisations_plan_is_404_first_for_everybody(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();

        // the administrator of the OTHER organisation (their token carries THEIR organisation), then a manager of this one asking in the other organisation's name
        $this->assertSame(404, $this->close(self::OUTSIDER, $plan, ['reason' => 'x'], self::OTHER_TENANT)['status']);
        $this->assertSame(404, $this->close(self::MANAGER, 999999)['status']);
        $this->assertSame(404, $this->close(self::MANAGER, $plan, [], self::OTHER_TENANT)['status']);
        $this->assertSame('active', $this->planRow($plan)['status']);
        $this->assertSame([], $this->planAudit($plan));
    }

    // ---- the state of the plan ----

    public function test_a_closed_plan_a_waiting_plan_and_a_rejected_plan_cannot_be_closed(): void
    {
        $this->closeOnlyWhenGapMet();
        $this->rated(5);

        $done = $this->planFor(['status' => 'completed']);
        $this->assertSame('This plan is already closed.', $this->close(self::MANAGER, $done)['body']['message']);

        $waiting = $this->planFor(['approval_status' => 'pending_approval']);
        $this->assertSame(409, $this->close(self::MANAGER, $waiting)['status']);
        $this->assertStringContainsString('waiting for approval', $this->close(self::MANAGER, $waiting)['body']['message']);

        $rejected = $this->planFor(['approval_status' => 'rejected']);
        $this->assertStringContainsString('was not approved', $this->close(self::MANAGER, $rejected)['body']['message']);

        $this->assertSame('active', $this->planRow($waiting)['status']);
        $this->assertSame('active', $this->planRow($rejected)['status']);

        // a plan with no approver named is not blocked
        $unapproved = $this->planFor(['approver_id' => null, 'approval_status' => null]);
        $this->assertSame(200, $this->close(self::MANAGER, $unapproved)['status']);
    }

    // ---- the edit form cannot go round the close step ----

    public function test_while_the_switch_is_on_the_edit_form_cannot_set_a_plan_with_a_competency_to_completed(): void
    {
        $this->closeOnlyWhenGapMet();
        $plan = $this->planFor();

        $refused = $this->edit(self::MANAGER, $plan, ['title' => 'Renamed in the same request', 'status' => 'completed']);

        $this->assertSame(422, $refused['status']);
        $this->assertSame(PlanClosing::refusalToCompleteByEdit(), $refused['body']['message']);
        $row = $this->planRow($plan);
        $this->assertSame('active', $row['status']);
        $this->assertSame('Grow in negotiation', $row['title'], 'nothing was written, not even the title');

        // the status the plan already holds, re-sent on every form save, is not a change; other statuses are free
        $this->assertSame(200, $this->edit(self::MANAGER, $plan, ['status' => 'active', 'title' => 'Renamed'])['status']);
        $this->assertSame(200, $this->edit(self::MANAGER, $plan, ['status' => 'on_hold'])['status']);

        // a plan with no competency is edited as always
        $plain = $this->planFor(['competency_id' => null]);
        $this->assertSame(200, $this->edit(self::MANAGER, $plain, ['status' => 'completed'])['status']);
        $this->assertSame('completed', $this->planRow($plain)['status']);

        // a form that moves the plan onto a competency in the same request is judged by the new competency
        $moving = $this->planFor(['competency_id' => null, 'title' => 'Plain, then linked']);
        $this->assertSame(422, $this->edit(self::MANAGER, $moving, ['status' => 'completed', 'competency_id' => 1])['status']);
    }

    // ---- the plan's gap summary (Track N, request 3) ----

    public function test_the_gap_summary_has_its_old_keys_and_gains_unverified_and_stale_only_when_there_is_one(): void
    {
        $plan = $this->planFor();
        $this->rated(5, 'self');

        $summary = $this->reply($this->planController(self::MANAGER)->gaps(Request::create('/x', 'GET'), $plan))['body']['data']['competency_gaps']['summary'];
        // today: every switch off, the self-rating counts as met and the summary has exactly the keys it always had
        $this->assertSame(['gaps' => 0, 'measured' => 1, 'met' => 1, 'met_percent' => 100, 'no_target' => 0, 'not_assessed' => 0, 'total' => 1], $this->sorted($summary));

        $this->setSwitch('self_rating_is_unverified', true);
        $summary = $this->reply($this->planController(self::MANAGER)->gaps(Request::create('/x', 'GET'), $plan))['body']['data']['competency_gaps']['summary'];
        $this->assertSame(1, $summary['unverified'], 'the row is in the total and in its own number');
        $this->assertArrayNotHasKey('stale', $summary, 'no stale row: no stale key');
        $this->assertSame(1, $summary['total']);
        $this->assertSame(0, $summary['met'], 'it is not counted as met');
        $this->assertSame(0, $summary['gaps'], 'nor as a gap');
        $this->assertSame(0, $summary['measured']);
    }

    public function test_the_new_states_pass_through_the_competency_arm_and_the_guidance_arm_is_left_exactly_as_it_was(): void
    {
        // the guidance arm reads the older skill tables by NAME: one required skill the person holds at level 4 of 5
        DB::table('s_users_skills')->insert(['id' => 20, 'sub_institute_id' => self::TENANT, 'title' => 'Negotiation skill', 'category' => 'Sales']);
        DB::table('s_user_skill_jobrole')->insert(['sub_institute_id' => self::TENANT, 'jobrole' => 'Sales', 'skill' => 'Negotiation skill', 'proficiency_level' => '5']);
        DB::table('s_skill_matrix')->insert(['user_id' => self::PERSON, 'skill_id' => 20, 'skill_level' => 4, 'updated_at' => '2026-12-01 10:00:00']);
        $plan = $this->planFor(['jobrole' => 'Sales']);
        $this->rated(5, 'self');

        $gaps = fn () => $this->reply($this->planController(self::MANAGER)->gaps(Request::create('/x', 'GET'), $plan))['body']['data'];

        $off = $gaps();
        $this->assertSame('met', $off['competency_gaps']['items'][0]['state'], 'every switch off: a self-rating counts, as today');
        $this->assertSame('gap', $off['skill_gaps']['items'][0]['state']);

        $this->setSwitch('self_rating_is_unverified', true);
        $on = $gaps();

        $this->assertSame('unverified', $on['competency_gaps']['items'][0]['state'], 'the state passes through to the plan\'s rows');
        $this->assertNull($on['competency_gaps']['items'][0]['gap']);
        $this->assertSame($off['skill_gaps'], $on['skill_gaps'], 'the guidance arm has no source, assessor or age, so no engine state applies to it: byte for byte the same');
        $this->assertSame($off['items'], $on['items'], 'and so are the legacy keys');
    }

    private function sorted(array $summary): array
    {
        ksort($summary);

        return $summary;
    }
}
