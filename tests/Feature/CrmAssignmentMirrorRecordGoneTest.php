<?php

namespace Tests\Feature;

use App\Http\Middleware\MirrorCrmAssignments;
use App\Models\auth\tbluserModel;
use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use App\Services\TaskManagement\TaskStatusWriter;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Records that are gone, and an organisation with no school year (audit AU3 F5 and F9; Track C2 items 6 and 7).
 *
 * A record that is deleted, deleted for good (no row at all) or an event that is deleted / cancelled while its ACTION task is still open has nothing left to do: the task is
 * completed through the service and the link marked "ended by the record", and counted. A person who DELETED an action task keeps their decision. A task a person finished is
 * not touched. An organisation with no academic year gets nothing written (a wrong year would hide the task) but the number left undone is said out loud.
 */
class CrmAssignmentMirrorRecordGoneTest extends TestCase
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

    private function lead(array $over = []): int
    {
        return $this->record('crm_leads', $over + ['lead_no' => 'LD1', 'first_name' => 'Asha', 'last_name' => 'Rao', 'lead_status' => 'Contacted', 'converted' => 0, 'created_by' => 29]);
    }

    private function event(array $over = []): int
    {
        return $this->record('task_management_calendar_events', $over + [
            'syear' => '2025', 'title' => 'Demo call', 'start_at' => '2026-12-10 10:00:00', 'end_at' => '2026-12-10 11:00:00', 'all_day' => 0, 'status' => 'Planned',
            'visibility' => 'PUBLIC', 'linked_type' => 'LEAD', 'linked_id' => 1, 'created_by' => 29,
        ], 'sub_institute_id', 'owner_id');
    }

    // ── a record that is gone ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_soft_deleted_record_ends_its_open_task_and_marks_the_link(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $before = [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()];

        $dry = $this->sweep(['lead'], apply: false);
        $this->assertSame(1, $dry['ended_record_gone']);
        $this->assertEquals($before, [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()], 'a dry run wrote nothing');

        $applied = $this->sweep(['lead']);

        $this->assertSame($dry['types'], $applied['types']);
        $this->assertSame(1, $applied['ended_record_gone']);
        $task = DB::table('task')->where('id', $taskId)->first();
        $this->assertSame('COMPLETED', $task->status);
        $this->assertSame(28, (int) $task->task_allocated_to, 'it keeps its holder');
        $this->assertSame('2026-12-08 10:00:00', substr((string) $this->linkFor('lead', $lead)->source_completed_at, 0, 19), 'ended by the record: marked on the link');
        $this->assertSame(28, (int) $task->updated_by, 'attributed to its holder: a real, active person of the organisation (the record is gone, so it cannot name its creator)');
        $this->assertSame(0, $this->sweep(['lead'])['ended_record_gone'], 'once: a completed task leaves the set');
    }

    public function test_a_record_deleted_for_good_is_found_by_the_anti_join_even_in_a_window_that_cannot_see_it(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        DB::table('crm_leads')->where('id', $lead)->delete();      // no row, so no updated_at to put in any window

        $dry = $this->sweep(['lead'], apply: false, since: Carbon::parse('2026-12-08 08:59:00'));
        $applied = $this->sweep(['lead'], since: Carbon::parse('2026-12-08 08:59:00'));

        $this->assertSame(1, $dry['ended_record_gone']);
        $this->assertSame($dry['types'], $applied['types']);
        $this->assertSame('COMPLETED', $this->taskFor('lead', $lead)->status);
        $this->assertNotNull($this->linkFor('lead', $lead)->source_completed_at);
        $this->assertSame(0, $this->sweep(['lead'])['ended_record_gone'], 'the full run finds nothing more');
    }

    public function test_the_scheduled_command_ends_the_task_of_a_record_deleted_for_good_without_being_told_the_organisation(): void
    {
        $lead = $this->lead();
        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true, '--apply' => true])->assertExitCode(0);
        DB::table('crm_leads')->where('id', $lead)->delete();     // nothing assigned is left to look at: the only work is the task that outlived its record

        $this->artisan('tasks:sync-crm-assignments', ['--apply' => true])
            ->expectsOutputToContain('Records gone: 1 open task(s) ended because')
            ->assertExitCode(0);

        $this->assertSame('COMPLETED', $this->taskFor('lead', $lead)->status);
    }

    public function test_the_full_run_finds_them_too(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        DB::table('crm_leads')->where('id', $lead)->delete();

        $result = $this->sweep(['lead'], since: null);

        $this->assertSame(1, $result['ended_record_gone']);
    }

    public function test_a_deletion_that_never_touched_updated_at_is_still_found(): void
    {
        $lead = $this->lead(['updated_at' => '2026-12-01 09:00:00']);
        $this->sweep(['lead']);
        DB::table('crm_leads')->where('id', $lead)->update(['deleted_at' => '2026-12-08 08:00:00']);   // a raw delete: updated_at is old

        $result = $this->sweep(['lead'], since: Carbon::parse('2026-12-08 00:00:00'));

        $this->assertSame(1, $result['ended_record_gone']);
    }

    public function test_a_task_a_person_finished_is_not_touched_when_the_record_goes(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;
        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->assertTrue(app(TaskStatusWriter::class)->moveTo($taskId, 'COMPLETED', $this->T, 28)['ok']);
        $before = [$this->taskFor('lead', $lead), $this->linkFor('lead', $lead)];
        DB::table('crm_leads')->where('id', $lead)->delete();

        $result = $this->sweep(['lead']);

        $this->assertSame(0, $result['ended_record_gone']);
        $this->assertEquals($before, [$this->taskFor('lead', $lead), $this->linkFor('lead', $lead)], 'the person finished it: that is their record of the work');
    }

    public function test_a_person_who_deleted_the_task_keeps_their_decision_and_nothing_is_recreated(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        DB::table('task')->where('id', $this->taskFor('lead', $lead)->id)->update(['deleted_at' => now()]);

        $result = $this->sweep(['lead']);

        $this->assertSame(1, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_TASK_GONE], 'reported, in the dry run too');
        $this->assertSame(0, $result['ended_record_gone']);
        $this->assertSame(1, DB::table('task')->count(), 'no second task for the same record');
        $this->assertSame(1, $this->sweep(['lead'], apply: false)['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_TASK_GONE]);

        // The record then goes as well: nothing to end (its task is already gone) and nothing fails.
        DB::table('crm_leads')->where('id', $lead)->delete();
        $this->assertSame(0, $this->sweep(['lead'])['ended_record_gone']);
    }

    public function test_a_restored_record_reopens_the_task_the_mirror_ended(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $this->sweep(['lead']);
        $this->assertSame('COMPLETED', $this->taskFor('lead', $lead)->status);

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['deleted_at' => null, 'updated_at' => now()]);
        $this->sweep(['lead']);

        $this->assertSame($taskId, $this->taskFor('lead', $lead)->id);
        $this->assertSame('PENDING', $this->taskFor('lead', $lead)->status, 'the record is back, so is the work');
        $this->assertNull($this->linkFor('lead', $lead)->source_completed_at);
    }

    public function test_a_deleted_or_removed_event_ends_its_task_and_a_cancelled_one_too(): void
    {
        $soft = $this->event(['title' => 'Soft']);
        $hard = $this->event(['title' => 'Hard']);
        $cancelled = $this->event(['title' => 'Cancelled']);
        $fine = $this->event(['title' => 'Fine']);
        $this->sweep(['calendar_event']);
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('task_management_calendar_events')->where('id', $soft)->update(['deleted_at' => now(), 'updated_at' => now()]);
        DB::table('task_management_calendar_events')->where('id', $hard)->delete();
        DB::table('task_management_calendar_events')->where('id', $cancelled)->update(['status' => 'Cancelled', 'updated_at' => now()]);

        $dry = $this->sweep(['calendar_event'], apply: false);
        $applied = $this->sweep(['calendar_event']);

        $this->assertSame(3, $dry['ended_record_gone']);
        $this->assertSame($dry['types'], $applied['types']);
        foreach ([$soft, $hard, $cancelled] as $event) {
            $this->assertSame('COMPLETED', $this->taskFor('calendar_event', $event)->status);
            $this->assertNotNull($this->linkFor('calendar_event', $event)->source_completed_at);
        }
        $this->assertSame('PENDING', $this->taskFor('calendar_event', $fine)->status);
        $this->assertSame(0, $this->sweep(['calendar_event'])['ended_record_gone']);
    }

    public function test_every_kind_of_record_with_a_table_is_covered_not_only_leads(): void
    {
        $ticket = $this->record('crm_tickets', ['ticket_no' => 'T', 'title' => 'x', 'status' => 'Open', 'created_by' => 29]);
        $invoice = $this->record('crm_invoices', ['invoice_no' => 'I', 'subject' => 's', 'invoice_stage' => 'Sent', 'due_date' => '2026-12-30', 'created_by' => 29]);
        $email = $this->record('crm_emails', ['subject' => 'Draft', 'direction' => 'outbound', 'status' => 'Draft', 'created_by' => 29]);   // a table with no soft-delete column
        $deal = $this->record('gtm_deals', ['name' => 'D', 'stage' => 'proposal', 'created_by' => 29], 'sub_institute_id', 'owner_user_id');
        $this->sweep();
        DB::table('crm_tickets')->where('id', $ticket)->update(['deleted_at' => now()]);
        DB::table('crm_invoices')->where('id', $invoice)->update(['deleted_at' => now()]);
        DB::table('crm_emails')->where('id', $email)->delete();
        DB::table('gtm_deals')->where('id', $deal)->update(['deleted_at' => now()]);

        $result = $this->sweep();

        $this->assertSame(4, $result['ended_record_gone']);
        foreach ([['ticket', $ticket], ['invoice', $invoice], ['email', $email], ['gtm_deal', $deal]] as [$type, $id]) {
            $this->assertSame('COMPLETED', $this->taskFor($type, $id)->status, $type);
        }
        $this->assertSame('Open', DB::table('crm_tickets')->where('id', $ticket)->value('status'), 'a deleted ticket is never written back');
    }

    public function test_a_task_nobody_active_can_be_credited_with_is_left_alone_and_said_so(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        DB::table('tbluser')->whereIn('id', [28, 29])->update(['status' => 0]);   // the holder, the giver and the creator are all disabled now
        DB::table('crm_leads')->where('id', $lead)->delete();
        $before = $this->taskFor('lead', $lead);

        $result = $this->sweep(['lead']);

        $this->assertSame(0, $result['ended_record_gone']);
        $this->assertSame(1, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_NO_ACTOR]);
        $this->assertEquals($before, $this->taskFor('lead', $lead), 'a write attributed to nobody is not made up');
    }

    public function test_another_organisations_gone_records_are_never_touched(): void
    {
        $mine = $this->lead(['lead_no' => 'MINE']);
        $theirs = $this->lead(['lead_no' => 'THEIRS', 'sub_institute_id' => $this->OTHER, 'assigned_to' => 90, 'created_by' => 90]);
        $this->sweep(['lead']);
        $this->sweep(['lead'], tenant: $this->OTHER);
        DB::table('crm_leads')->whereIn('id', [$mine, $theirs])->delete();

        $result = $this->sweep(['lead']);

        $this->assertSame(1, $result['ended_record_gone']);
        $this->assertSame('COMPLETED', $this->taskFor('lead', $mine)->status);
        $this->assertSame('PENDING', $this->taskFor('lead', $theirs, $this->OTHER)->status, 'tenant 7 was not swept by a run for tenant 6');
    }

    public function test_an_unassigned_record_still_leaves_its_task_where_it_is_and_says_so(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['assigned_to' => null, 'updated_at' => now()]);

        $result = $this->sweep(['lead']);

        $this->assertSame(1, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_UNASSIGNED], 'a task is never silently taken from a person');
        $this->assertSame('PENDING', $this->taskFor('lead', $lead)->status);
        $this->assertSame(0, $result['ended_record_gone']);
    }

    // ── an organisation with no academic year ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_organisation_with_no_academic_year_is_counted_loudly_and_nothing_is_written(): void
    {
        DB::table('academic_year')->where('sub_institute_id', $this->T)->delete();
        $this->lead(['lead_no' => 'A']);
        $this->lead(['lead_no' => 'B']);
        $this->record('crm_organizations', ['name' => 'Acme', 'created_by' => 29]);
        $this->record('crm_tickets', ['ticket_no' => 'T', 'title' => 'x', 'status' => 'Open']);
        $this->lead(['lead_no' => 'DELETED', 'deleted_at' => now()]);

        $result = $this->sweep();

        $this->assertSame(4, $result['skipped_no_academic_year'], 'two leads, an organization and a ticket: the assigned, live records that got nothing');
        $this->assertSame([CrmAssignmentMirror::NOTE_NO_YEAR], $result['notes']);
        $this->assertSame(0, DB::table('task')->count(), 'a calendar year is never guessed: it would make the task invisible');
        $this->assertSame(4, $this->sweep(apply: false)['skipped_no_academic_year'], 'the dry run says the same');
        $this->assertSame(0, $this->sweep(tenant: $this->OTHER)['skipped_no_academic_year'], 'an organisation with a year skips nothing');
    }

    public function test_the_count_respects_the_window_and_the_type_filter(): void
    {
        DB::table('academic_year')->where('sub_institute_id', $this->T)->delete();
        $this->lead(['lead_no' => 'OLD', 'updated_at' => '2026-12-01 09:00:00']);
        $this->lead(['lead_no' => 'NEW', 'updated_at' => '2026-12-08 08:30:00']);
        $this->record('crm_organizations', ['name' => 'Acme']);

        $this->assertSame(1, $this->sweep(['lead'], since: Carbon::parse('2026-12-08 08:00:00'))['skipped_no_academic_year']);
        $this->assertSame(2, $this->sweep(['lead'])['skipped_no_academic_year']);
    }

    public function test_the_command_prints_the_number_per_organisation(): void
    {
        DB::table('academic_year')->where('sub_institute_id', $this->T)->delete();
        $this->lead(['lead_no' => 'A']);
        $this->lead(['lead_no' => 'B']);

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true])
            ->expectsOutputToContain('no academic year, so no task can be given a school year')
            ->expectsOutputToContain('Skipped: no academic year for this organisation x2')
            ->expectsOutputToContain('Skipped, no academic year for this organisation: 2 (skipped_no_academic_year).')
            ->assertExitCode(0);
        $this->assertSame(0, DB::table('task')->count());
    }

    public function test_the_immediate_path_reports_it_once_per_run_and_never_when_there_is_a_year(): void
    {
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        $token = tbluserModel::find(28)->createToken('t')->plainTextToken;
        $through = function () use ($token) {
            $request = Request::create('/api/crm/leads', 'POST');
            $request->headers->set('Authorization', 'Bearer ' . $token);
            $response = (new MirrorCrmAssignments())->handle($request, fn () => new Response('', 201));
            (new MirrorCrmAssignments())->terminate($request, $response);

            return $response;
        };
        $this->lead(['lead_no' => 'A']);
        $this->lead(['lead_no' => 'B']);
        $this->record('crm_organizations', ['name' => 'Acme']);

        Exceptions::fake();
        $through();
        Exceptions::assertNotReported(\RuntimeException::class);

        DB::table('academic_year')->where('sub_institute_id', $this->T)->delete();
        DB::table('task')->delete();
        DB::table('task_links')->delete();
        Exceptions::fake();
        $response = $through();

        $this->assertSame(201, $response->getStatusCode(), 'the user\'s own request is untouched');
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), '3 assigned record(s) of organisation 6 got no task')
            && str_contains($e->getMessage(), CrmAssignmentMirror::SKIP_NO_YEAR));
    }
}
