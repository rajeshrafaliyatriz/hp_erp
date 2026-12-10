<?php

namespace Tests\Feature;

use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskStatusWriter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * THE ORGANIZATION OWNER IS ONE ONGOING RESPONSIBILITY (owner decision, 8 Dec 2026; Docs/task-integration/CONTRACT.md C9; Track C2).
 *
 * "Look after ABC Industries" is not a task that gets finished. It has no date, a person cannot complete it, it moves to the new owner, and it ends only when nobody owns the
 * organization. Two screens set an owner for the same customer, the CRM organization's "Assigned to" and the Organization 360 "Owner": they are ONE responsibility, held by the
 * 360 owner when there is one, else by the CRM assignee; a change to EITHER moves the SAME task, clearing BOTH ends it, and an owner appearing again reopens that task.
 * Run through the REAL mirror, service and status writer against the in-memory database (tables: CrmAssignmentMirrorFixtures; foreign keys on).
 */
class CrmAssignmentMirrorOngoingTest extends TestCase
{
    use CrmAssignmentMirrorFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMirrorWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownMirrorWorld();
        parent::tearDown();
    }

    /** A CRM organization assigned to user 28 unless said otherwise. */
    private function org(array $over = []): int
    {
        return $this->record('crm_organizations', $over + ['name' => 'Acme Schools', 'account_type' => 'Customer', 'industry' => 'Education', 'rating' => 'Hot', 'created_by' => 29]);
    }

    /** The Organization 360 account of a CRM organization; no owner unless said. */
    private function account(?int $org, array $over = []): int
    {
        return $this->record('g2g_org_accounts', $over + [
            'name' => 'Acme Schools', 'normalized_name' => 'acme schools', 'domain' => 'acme.test', 'lifecycle' => 'engaged', 'crm_organization_id' => $org, 'created_by' => 29, 'owner_user_id' => null,
        ], 'sub_institute_id', 'owner_user_id');
    }

    private function later(string $time): void
    {
        Carbon::setTestNow("2026-12-08 {$time}");
    }

    private function task(int $org): ?object
    {
        return $this->taskFor('organization', $org);
    }

    private function liveTasks(): int
    {
        return DB::table('task')->whereNull('deleted_at')->count();
    }

    // ── one responsibility, from either owner field ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_organization_given_an_owner_in_the_crm_becomes_one_responsibility_with_no_date(): void
    {
        $org = $this->org();

        $result = $this->sweep(['organization']);

        $this->assertSame(1, $result['ongoing_created']);
        $this->assertSame(1, $result['types']['organization']['created']);
        $task = $this->task($org);
        $this->assertSame('Look after organization: Acme Schools', $task->task_title);
        $this->assertSame(28, (int) $task->task_allocated_to);
        $this->assertNull($task->task_date, 'an ongoing responsibility has no date, not even the assignment day');
        $this->assertNull($task->planned_start_date);
        $this->assertSame('2025', $task->SYEAR, 'the organisation\'s own school year');
        $this->assertSame('PENDING', $task->status);
        $this->assertSame('High', $task->task_type, 'the rating is its priority');
        $this->assertStringContainsString('Ongoing responsibility', $task->task_description);
        $this->assertSame($org, (int) $this->linkFor('organization', $org)->source_id, 'keyed by the CRM organization id');
        $this->assertSame('ongoing', LinkedTaskService::nature('organization'));
        $this->assertTrue(app(LinkedTaskService::class)->isOngoing($this->T, (int) $task->id));
        $this->assertSame('ongoing', app(LinkedTaskService::class)->describe($this->T, (int) $task->id)['kind']);
        $this->assertSame("/module/crm/marketing/organizations/{$org}", app(LinkedTaskService::class)->describe($this->T, (int) $task->id)['url']);
    }

    public function test_an_owner_set_only_on_the_360_account_is_enough(): void
    {
        $org = $this->org(['assigned_to' => null]);
        $this->account($org, ['owner_user_id' => 35]);

        $this->sweep(['organization']);

        $this->assertSame(35, (int) $this->task($org)->task_allocated_to);
        $this->assertNull($this->task($org)->task_date);
    }

    public function test_when_both_owners_are_set_the_360_owner_holds_it(): void
    {
        $org = $this->org();                                  // CRM: user 28
        $this->account($org, ['owner_user_id' => 35]);        // 360: user 35

        $this->sweep(['organization']);

        $this->assertSame(35, (int) $this->task($org)->task_allocated_to);
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_changing_the_crm_assignee_moves_the_same_task(): void
    {
        $org = $this->org();
        $this->sweep(['organization']);
        $taskId = $this->task($org)->id;
        $this->later('10:00:00');
        DB::table('crm_organizations')->where('id', $org)->update(['assigned_to' => 29, 'updated_at' => now()]);

        $result = $this->sweep(['organization']);

        $this->assertSame(1, $result['ongoing_moved']);
        $this->assertSame($taskId, $this->task($org)->id, 'the SAME task');
        $this->assertSame(29, (int) $this->task($org)->task_allocated_to);
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_changing_the_360_owner_moves_the_same_task_even_when_only_the_account_row_changed(): void
    {
        $org = $this->org(['updated_at' => '2026-12-01 09:00:00']);
        $account = $this->account($org, ['owner_user_id' => 28, 'updated_at' => '2026-12-01 09:00:00']);
        $this->sweep(['organization']);
        $taskId = $this->task($org)->id;
        $this->later('10:00:00');
        // The Organizations screen's Owner edit writes the ACCOUNT row only; the CRM organization is not touched.
        DB::table('g2g_org_accounts')->where('id', $account)->update(['owner_user_id' => 35, 'updated_at' => now()]);

        $result = $this->sweep(['organization'], since: Carbon::parse('2026-12-08 09:30:00'));

        $this->assertSame(1, $result['ongoing_moved'], 'the window looks at the CRM organization when its 360 account changed');
        $this->assertSame($taskId, $this->task($org)->id);
        $this->assertSame(35, (int) $this->task($org)->task_allocated_to);
    }

    public function test_clearing_the_360_owner_hands_it_to_the_crm_assignee_on_the_same_task(): void
    {
        $org = $this->org();
        $account = $this->account($org, ['owner_user_id' => 35]);
        $this->sweep(['organization']);
        $taskId = $this->task($org)->id;
        $this->later('10:00:00');
        DB::table('g2g_org_accounts')->where('id', $account)->update(['owner_user_id' => null, 'updated_at' => now()]);

        $this->sweep(['organization']);

        $this->assertSame($taskId, $this->task($org)->id);
        $this->assertSame(28, (int) $this->task($org)->task_allocated_to, 'the CRM "Assigned to" is the answer again');
        $this->assertSame('PENDING', $this->task($org)->status, 'one owner left: nothing ended');
    }

    // ── ending, and the same task coming back ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_clearing_both_owners_ends_it_and_an_owner_appearing_again_reopens_the_same_task(): void
    {
        $org = $this->org();
        $account = $this->account($org, ['owner_user_id' => 35]);
        $this->sweep(['organization']);
        $taskId = $this->task($org)->id;

        $this->later('10:00:00');
        DB::table('crm_organizations')->where('id', $org)->update(['assigned_to' => null, 'updated_at' => now()]);
        DB::table('g2g_org_accounts')->where('id', $account)->update(['owner_user_id' => null, 'updated_at' => now()]);
        $ended = $this->sweep(['organization']);

        $this->assertSame(1, $ended['ongoing_ended']);
        $task = $this->task($org);
        $this->assertSame($taskId, $task->id);
        $this->assertSame('COMPLETED', $task->status, 'ended by the mirror, through the service');
        $this->assertSame(35, (int) $task->task_allocated_to, 'the task keeps its last holder');
        $this->assertNull($task->task_date);
        $this->assertSame('2026-12-08 10:00:00', substr((string) $this->linkFor('organization', $org)->source_completed_at, 0, 19), 'marked on the link: ended by the mirror');
        $this->assertSame(0, $this->sweep(['organization'])['ongoing_ended'], 'once');

        $this->later('11:00:00');
        DB::table('g2g_org_accounts')->where('id', $account)->update(['owner_user_id' => 29, 'updated_at' => now()]);
        $back = $this->sweep(['organization']);

        $this->assertSame(1, $back['ongoing_reopened']);
        $this->assertSame(1, $back['ongoing_moved'], 'and it moved to the new person');
        $this->assertSame(1, DB::table('task')->count(), 'the SAME task, never a second one');
        $task = $this->task($org);
        $this->assertSame($taskId, $task->id);
        $this->assertSame('PENDING', $task->status);
        $this->assertSame(29, (int) $task->task_allocated_to);
        $this->assertNull($this->linkFor('organization', $org)->source_completed_at, 'no longer ended');
    }

    public function test_a_person_cannot_complete_it_and_only_the_mirror_ends_it(): void
    {
        $org = $this->org();
        $this->sweep(['organization']);
        $taskId = $this->task($org)->id;

        $byPerson = app(TaskStatusWriter::class)->moveTo($taskId, 'COMPLETED', $this->T, 28);

        $this->assertFalse($byPerson['ok']);
        $this->assertSame('This is an ongoing responsibility. It ends when the organization has a different owner, or none.', $byPerson['reason']);
        $this->assertSame('PENDING', $this->task($org)->status);
        $this->assertTrue(app(TaskStatusWriter::class)->moveTo($taskId, 'ON HOLD', $this->T, 28)['ok'], 'putting it on hold stays allowed');
    }

    public function test_a_task_completed_by_a_route_that_bypasses_the_refusal_is_put_back_while_there_is_an_owner(): void
    {
        $org = $this->org();
        $this->sweep(['organization']);
        DB::table('task')->where('id', $this->task($org)->id)->update(['status' => 'COMPLETED']);

        $result = $this->sweep(['organization']);

        $this->assertSame(1, $result['ongoing_reopened']);
        $this->assertSame('PENDING', $this->task($org)->status);
    }

    public function test_an_organization_that_is_deleted_or_gone_ends_its_responsibility(): void
    {
        $soft = $this->org(['name' => 'Soft']);
        $hard = $this->org(['name' => 'Hard']);
        $this->sweep(['organization']);

        $this->later('10:00:00');
        DB::table('crm_organizations')->where('id', $soft)->update(['deleted_at' => now(), 'updated_at' => now()]);
        DB::table('crm_organizations')->where('id', $hard)->delete();
        $dry = $this->sweep(['organization'], apply: false);
        $applied = $this->sweep(['organization']);

        $this->assertSame(2, $dry['ongoing_ended']);
        $this->assertSame($dry['types'], $applied['types']);
        $this->assertSame('COMPLETED', $this->task($soft)->status);
        $this->assertSame('COMPLETED', $this->task($hard)->status);
        $this->assertNotNull($this->linkFor('organization', $hard)->source_completed_at);
        $this->assertSame(0, $applied['ended_record_gone'], 'an ongoing responsibility is counted as ended, not as a record gone');
        $this->assertSame(0, $this->sweep(['organization'])['ongoing_ended'], 'once');
    }

    public function test_an_archived_360_account_ends_it_and_unarchiving_brings_the_same_task_back(): void
    {
        $org = $this->org();
        $account = $this->account($org);
        $this->sweep(['organization']);
        $taskId = $this->task($org)->id;

        $this->later('10:00:00');
        DB::table('g2g_org_accounts')->where('id', $account)->update(['lifecycle' => 'archived', 'updated_at' => now()]);
        $ended = $this->sweep(['organization']);
        $this->assertSame(1, $ended['ongoing_ended'], 'the customer was archived: nobody looks after it even though the CRM still names a person');
        $this->assertSame('COMPLETED', $this->task($org)->status);

        $this->later('11:00:00');
        DB::table('g2g_org_accounts')->where('id', $account)->update(['lifecycle' => 'engaged', 'updated_at' => now()]);
        $this->sweep(['organization']);

        $this->assertSame($taskId, $this->task($org)->id);
        $this->assertSame('PENDING', $this->task($org)->status);
    }

    public function test_an_archived_organization_that_never_had_a_task_is_told_why_not(): void
    {
        $org = $this->org();
        $this->account($org, ['lifecycle' => 'archived']);

        $result = $this->sweep(['organization']);

        $this->assertNull($this->task($org));
        $this->assertSame(1, $result['types']['organization']['skipped'][CrmAssignmentMirror::SKIP_ARCHIVED]);
    }

    // ── never two responsibilities for one customer ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_two_360_accounts_for_one_crm_organization_never_make_two_tasks(): void
    {
        $org = $this->org();
        $this->account($org, ['owner_user_id' => 35]);
        $this->account($org, ['name' => 'Acme Schools (duplicate)', 'owner_user_id' => 29]);

        $this->sweep(['organization']);
        $this->sweep(['organization']);

        $this->assertSame(1, DB::table('task')->count());
        $this->assertSame(1, DB::table('task_links')->count());
        $this->assertSame(35, (int) $this->task($org)->task_allocated_to, 'the first account decides, the same every run');
    }

    public function test_a_360_account_with_no_crm_organization_is_not_a_customer_yet_and_has_no_task(): void
    {
        $this->account(null, ['name' => 'Prospect', 'lifecycle' => 'discovered', 'owner_user_id' => 28]);
        $this->account(null, ['name' => 'Target', 'lifecycle' => 'target', 'owner_user_id' => 29]);

        $result = $this->sweep(['organization']);

        $this->assertSame(0, DB::table('task')->count());
        $this->assertSame(0, $result['ongoing_created']);
        $this->assertSame(0, $result['types']['organization']['examined']);
    }

    public function test_the_wording_follows_the_account_lifecycle_and_the_same_task_is_renamed(): void
    {
        $org = $this->org();
        $account = $this->account($org, ['lifecycle' => 'engaged']);
        $this->sweep(['organization']);
        $taskId = $this->task($org)->id;
        $this->assertSame('Look after organization: Acme Schools', $this->task($org)->task_title);

        $this->later('10:00:00');
        DB::table('g2g_org_accounts')->where('id', $account)->update(['lifecycle' => 'customer', 'updated_at' => now()]);
        $this->sweep(['organization']);
        $this->assertSame('Look after customer: Acme Schools', $this->task($org)->task_title);
        $this->assertSame($taskId, $this->task($org)->id);
        $this->assertStringContainsString('Lifecycle: customer', $this->task($org)->task_description);

        $this->later('11:00:00');
        DB::table('crm_organizations')->where('id', $org)->update(['name' => 'Acme Group', 'updated_at' => now()]);
        $this->sweep(['organization']);
        $this->assertSame('Look after customer: Acme Group', $this->task($org)->task_title, 'the name follows the CRM organization');
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_a_soft_deleted_360_account_is_treated_as_not_there(): void
    {
        $org = $this->org();
        $this->account($org, ['owner_user_id' => 35, 'lifecycle' => 'customer', 'deleted_at' => now()]);

        $this->sweep(['organization']);

        $this->assertSame(28, (int) $this->task($org)->task_allocated_to, 'its owner is not an owner');
        $this->assertSame('Look after organization: Acme Schools', $this->task($org)->task_title, 'and its lifecycle is not the organization\'s');
    }

    // ── what the mirror keeps true on every pass ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_responsibility_is_re_stamped_with_the_new_school_year_at_the_rollover_without_the_organization_changing(): void
    {
        $org = $this->org(['updated_at' => '2026-12-01 09:00:00']);
        $this->sweep(['organization']);
        $this->assertSame('2025', $this->task($org)->SYEAR);

        // The school year turns over: today is now inside year 2026, and nobody touched the organization.
        DB::table('academic_year')->where('sub_institute_id', $this->T)->where('syear', '2025')->update(['end_date' => '2026-12-01']);
        DB::table('academic_year')->insert(['syear' => '2026', 'sub_institute_id' => $this->T, 'start_date' => '2026-12-02', 'end_date' => '2027-12-01']);

        $dry = $this->sweep(['organization'], apply: false, since: Carbon::parse('2026-12-08 08:00:00'));
        $this->assertSame(1, $dry['types']['organization']['updated'], 'the dry run says so');
        $this->assertSame('2025', $this->task($org)->SYEAR, 'and wrote nothing');

        $this->sweep(['organization'], since: Carbon::parse('2026-12-08 08:00:00'));

        $this->assertSame('2026', $this->task($org)->SYEAR, 'it does not vanish from My Tasks when the year turns');
        $this->assertSame(1, DB::table('task')->count());
        $this->assertSame(0, $this->sweep(['organization'], since: Carbon::parse('2026-12-08 08:00:00'))['types']['organization']['updated']);
    }

    public function test_a_responsibility_nobody_edited_but_whose_task_was_deleted_is_revived_in_the_window_sweep(): void
    {
        $org = $this->org(['updated_at' => '2026-12-01 09:00:00']);
        $this->sweep(['organization']);
        $oldTask = $this->task($org)->id;
        DB::table('task')->where('id', $oldTask)->update(['deleted_at' => now()]);

        $result = $this->sweep(['organization'], since: Carbon::parse('2026-12-08 08:00:00'));

        $this->assertSame(1, $result['ongoing_reopened']);
        $this->assertSame(1, $this->liveTasks(), 'one live responsibility');
        $new = $this->task($org);
        $this->assertNotSame($oldTask, $new->id, 'a new row: the deleted one stays deleted');
        $this->assertNull($new->deleted_at);
        $this->assertSame(28, (int) $new->task_allocated_to);
        $this->assertNull($new->task_date);
        $this->assertSame(1, DB::table('task_links')->where('source_type', 'organization')->where('source_id', $org)->count(), 'one link');
        $this->assertSame(0, $this->sweep(['organization'], since: Carbon::parse('2026-12-08 08:00:00'))['ongoing_reopened'], 'once');
    }

    public function test_an_action_task_a_person_deleted_stays_deleted_while_a_responsibility_does_not(): void
    {
        $org = $this->org();
        $lead = $this->record('crm_leads', ['lead_no' => 'L', 'first_name' => 'Asha', 'lead_status' => 'New', 'converted' => 0, 'created_by' => 29]);
        $this->sweep(['organization', 'lead']);
        DB::table('task')->where('id', $this->taskFor('lead', $lead)->id)->update(['deleted_at' => now()]);
        DB::table('task')->where('id', $this->task($org)->id)->update(['deleted_at' => now()]);

        $result = $this->sweep(['organization', 'lead']);

        $this->assertSame(1, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_TASK_GONE], 'a person\'s decision about an action is kept');
        $this->assertSame(1, $result['types']['organization']['ongoing_reopened']);
        $this->assertSame(1, $this->liveTasks());
    }

    public function test_a_date_left_on_it_by_the_first_version_is_taken_off(): void
    {
        $org = $this->org();
        $this->sweep(['organization']);
        DB::table('task')->where('id', $this->task($org)->id)->update(['task_date' => '2026-12-08', 'planned_start_date' => '2026-12-08']);

        $dry = $this->sweep(['organization'], apply: false);
        $this->assertSame(1, $dry['types']['organization']['updated']);
        $this->assertSame('2026-12-08', $this->task($org)->task_date, 'a dry run wrote nothing');

        $this->sweep(['organization']);

        $this->assertNull($this->task($org)->task_date);
        $this->assertNull($this->task($org)->planned_start_date);
    }

    public function test_it_never_writes_a_date_whatever_the_organization_carries(): void
    {
        $org = $this->org(['updated_at' => '2026-12-08 08:00:00']);
        for ($i = 1; $i <= 3; $i++) {
            $this->later("0{$i}:00:00");
            DB::table('crm_organizations')->where('id', $org)->update(['name' => "Acme {$i}", 'updated_at' => now()]);
            $this->sweep(['organization']);
            $this->assertNull($this->task($org)->task_date, "pass {$i}");
        }
    }

    // ── who can hold it ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_holder_who_is_not_an_active_person_of_the_organisation_gets_nothing_and_nothing_is_ended(): void
    {
        $foreign = $this->org(['name' => 'Foreign holder', 'assigned_to' => 90]);
        $this->user(60, $this->T, 0);
        $disabled = $this->org(['name' => 'Disabled holder', 'assigned_to' => 60]);
        $ownerOnly = $this->org(['name' => 'Disabled 360 owner', 'assigned_to' => 28]);
        $this->account($ownerOnly, ['owner_user_id' => 60]);

        $result = $this->sweep(['organization']);

        $this->assertSame(0, DB::table('task')->count());
        $this->assertSame(1, $result['types']['organization']['skipped'][CrmAssignmentMirror::SKIP_NOT_A_USER]);
        $this->assertSame(2, $result['types']['organization']['skipped'][CrmAssignmentMirror::SKIP_DISABLED], 'the explicit 360 owner is not silently replaced by the CRM assignee');
        unset($foreign, $disabled);
    }

    public function test_another_organisations_organizations_are_never_touched(): void
    {
        $mine = $this->org();
        $theirs = $this->org(['name' => 'Theirs', 'sub_institute_id' => $this->OTHER, 'assigned_to' => 90, 'created_by' => 90]);
        $leak = $this->org(['name' => 'Leak', 'sub_institute_id' => $this->OTHER, 'assigned_to' => 28, 'created_by' => 28]);
        $this->account($theirs, ['sub_institute_id' => $this->OTHER, 'owner_user_id' => 90]);

        $this->sweep(['organization']);

        $this->assertNotNull($this->task($mine));
        $this->assertNull($this->taskFor('organization', $theirs, $this->OTHER), 'tenant 7 was not swept by a run for tenant 6');
        $this->assertNull($this->taskFor('organization', $leak, $this->T), 'a tenant-7 organization that names a tenant-6 person is not a tenant-6 task');
        $this->assertSame(1, DB::table('task')->count());

        $result = $this->sweep(['organization'], tenant: $this->OTHER);
        $this->assertSame('2026', $this->taskFor('organization', $theirs, $this->OTHER)->SYEAR, 'their own school year');
        $this->assertSame(90, (int) $this->taskFor('organization', $theirs, $this->OTHER)->task_allocated_to);
        $this->assertNull($this->taskFor('organization', $leak, $this->OTHER), 'and the leak is refused there: its holder is not their user');
        $this->assertSame(1, $result['types']['organization']['skipped'][CrmAssignmentMirror::SKIP_NOT_A_USER]);
    }

    // ── an action about the customer is a separate task ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_follow_up_meeting_on_the_organization_is_an_action_and_is_completed_without_touching_the_responsibility(): void
    {
        $org = $this->org();
        $event = $this->record('task_management_calendar_events', [
            'syear' => '2025', 'title' => 'Friendly call', 'start_at' => '2026-12-10 10:00:00', 'end_at' => '2026-12-10 10:30:00', 'all_day' => 0, 'status' => 'Planned',
            'visibility' => 'PUBLIC', 'linked_type' => 'ORGANIZATION', 'linked_id' => $org, 'created_by' => 29,
        ], 'sub_institute_id', 'owner_id');
        $this->sweep();
        $call = $this->taskFor('calendar_event', $event);
        $this->assertSame('action', app(LinkedTaskService::class)->describe($this->T, (int) $call->id)['kind'], 'a call to a customer opens the customer and is still an action');
        $this->assertSame("/module/crm/marketing/organizations/{$org}", app(LinkedTaskService::class)->describe($this->T, (int) $call->id)['url']);

        $this->assertTrue(app(TaskStatusWriter::class)->moveTo($call->id, 'COMPLETED', $this->T, 28)['ok'], 'an action is completable');
        $this->sweep();

        $this->assertSame('COMPLETED', $this->taskFor('calendar_event', $event)->status);
        $this->assertSame('PENDING', $this->task($org)->status, 'the standing responsibility is untouched');
        $this->assertNull($this->task($org)->task_date);
    }

    // ── dry run, idempotence, the load ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_dry_run_writes_nothing_and_says_what_an_apply_then_does_and_a_second_apply_changes_nothing(): void
    {
        $moved = $this->org(['name' => 'Moved']);
        $ending = $this->org(['name' => 'Ending']);
        $coming = $this->org(['name' => 'Coming back']);
        $revived = $this->org(['name' => 'Revived']);
        $this->sweep(['organization']);
        $this->later('10:00:00');
        DB::table('crm_organizations')->where('id', $coming)->update(['assigned_to' => null, 'updated_at' => now()]);
        $this->sweep(['organization']);                                // "Coming back" ends, so that it can come back below

        // The world a sweep walks into: one moved, one ending, one coming back, one whose task a person deleted, one brand new.
        $this->later('11:00:00');
        DB::table('crm_organizations')->where('id', $moved)->update(['assigned_to' => 29, 'updated_at' => now()]);
        DB::table('crm_organizations')->where('id', $ending)->update(['assigned_to' => null, 'updated_at' => now()]);
        DB::table('crm_organizations')->where('id', $coming)->update(['assigned_to' => 35, 'updated_at' => now()]);
        DB::table('task')->where('id', $this->task($revived)->id)->update(['deleted_at' => now()]);
        $fresh = $this->org(['name' => 'Fresh']);
        $tables = ['task', 'task_links', 'crm_organizations'];
        $snapshot = fn () => array_map(fn ($t) => DB::table($t)->get()->all(), $tables);

        $before = $snapshot();
        $dry = $this->sweep(['organization'], apply: false);
        $this->assertEquals($before, $snapshot(), 'a dry run changed nothing at all');

        $applied = $this->sweep(['organization']);

        $this->assertSame($dry['types'], $applied['types'], 'the dry run said exactly what the apply then did');
        $this->assertSame($dry['load'], $applied['load']);
        $this->assertSame(1, $applied['ongoing_created'], 'Fresh');
        $this->assertSame(2, $applied['ongoing_moved'], 'Moved, and Coming back');
        $this->assertSame(1, $applied['ongoing_ended'], 'Ending');
        $this->assertSame(2, $applied['ongoing_reopened'], 'Coming back, and Revived');
        $this->assertSame('PENDING', $this->task($coming)->status);
        $this->assertNotNull($this->task($fresh));

        $after = $snapshot();
        $rerun = $this->sweep(['organization']);
        $this->assertSame(0, $rerun['types']['organization']['created'] + $rerun['types']['organization']['updated'], 'and a second apply changes nothing');
        $this->assertSame(0, $rerun['ongoing_created'] + $rerun['ongoing_moved'] + $rerun['ongoing_ended'] + $rerun['ongoing_reopened']);
        $this->assertEquals($after, $snapshot(), 'not one column of a task or a link changed');
    }

    public function test_the_load_counts_the_responsibilities_each_holder_was_given(): void
    {
        $this->org(['name' => 'A']);
        $this->org(['name' => 'B']);
        $this->org(['name' => 'C', 'assigned_to' => 29]);

        $this->assertSame([28 => 2, 29 => 1], $this->sweep(['organization'], apply: false)['load']);
    }

    public function test_nothing_is_done_while_the_switch_is_off(): void
    {
        $this->org();
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $result = $this->sweep(['organization']);

        $this->assertFalse($result['enabled']);
        $this->assertSame(0, DB::table('task')->count());
        $this->assertSame(0, $result['ongoing_created']);
    }
}
