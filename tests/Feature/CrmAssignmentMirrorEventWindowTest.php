<?php

namespace Tests\Feature;

use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A recurring CRM follow-up keeps its link on EVERY occurrence (lead's decision, 8 Dec 2026), so a daily series can hold ninety future events. The mirror must not make a task for
 * each: only for the events that start within the next 7 days (today .. today + 7), or that are already past and still open. A later one gets its task when it comes into that
 * window, and because the sweep looks at records by `updated_at`, a SECOND selection finds the unlinked, open, assigned events whose day has come, with no edit to announce them.
 */
class CrmAssignmentMirrorEventWindowTest extends TestCase
{
    use CrmAssignmentMirrorFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMirrorWorld();   // today is 2026-12-08 09:00
    }

    protected function tearDown(): void
    {
        $this->tearDownMirrorWorld();
        parent::tearDown();
    }

    private function event(string $start, array $over = []): int
    {
        return $this->record('task_management_calendar_events', $over + [
            'syear' => '2025', 'title' => 'Daily check-in', 'start_at' => $start, 'end_at' => substr($start, 0, 10) . ' 10:30:00', 'all_day' => 0, 'status' => 'Planned',
            'visibility' => 'PUBLIC', 'linked_type' => 'LEAD', 'linked_id' => 1, 'created_by' => 29,
        ], 'sub_institute_id', 'owner_id');
    }

    /** A daily series: $n occurrences from tomorrow, each at 10:00, last touched on $touched. @return list<int> */
    private function series(int $n, string $touched = '2026-11-01 09:00:00'): array
    {
        $ids = [];
        for ($day = 1; $day <= $n; $day++) {
            $ids[] = $this->event(Carbon::parse('2026-12-08')->addDays($day)->format('Y-m-d') . ' 10:00:00', ['updated_at' => $touched]);
        }

        return $ids;
    }

    private function made(array $ids): int
    {
        return count(array_filter($ids, fn ($id) => $this->taskFor('calendar_event', $id) !== null));
    }

    private function skipLater(): string
    {
        return CrmAssignmentMirror::skipLater(7);
    }

    public function test_a_daily_series_of_ten_future_occurrences_makes_tasks_only_for_the_next_seven_days(): void
    {
        $ids = $this->series(10);

        $result = $this->sweep(['calendar_event']);

        $this->assertSame(7, $result['types']['calendar_event']['created'], 'tomorrow .. today + 7');
        $this->assertSame(7, $this->made($ids));
        $this->assertNotNull($this->taskFor('calendar_event', $ids[6]), 'the seventh day is the last one in');
        $this->assertNull($this->taskFor('calendar_event', $ids[7]), 'the eighth day waits');
        $this->assertSame(3, $result['types']['calendar_event']['skipped'][$this->skipLater()]);
        $this->assertSame(7, DB::table('task')->count());
    }

    public function test_the_window_includes_the_whole_of_the_last_day_and_nothing_after_it(): void
    {
        $lastMinute = $this->event('2026-12-15 23:59:00');
        $nextMidnight = $this->event('2026-12-16 00:00:00');

        $this->sweep(['calendar_event']);

        $this->assertNotNull($this->taskFor('calendar_event', $lastMinute));
        $this->assertNull($this->taskFor('calendar_event', $nextMidnight));
    }

    public function test_an_event_that_is_already_past_and_still_open_gets_its_task(): void
    {
        $past = $this->event('2026-12-01 10:00:00');
        $today = $this->event('2026-12-08 08:00:00');

        $this->sweep(['calendar_event']);

        $this->assertNotNull($this->taskFor('calendar_event', $past), 'a missed follow-up is still work');
        $this->assertSame('2026-12-01', $this->taskFor('calendar_event', $past)->task_date);
        $this->assertNotNull($this->taskFor('calendar_event', $today));
    }

    public function test_a_second_run_changes_nothing_and_a_later_day_makes_the_next_tasks(): void
    {
        $ids = $this->series(10);
        $this->sweep(['calendar_event']);
        $snapshot = [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()];

        $again = $this->sweep(['calendar_event']);
        $this->assertSame(0, $again['types']['calendar_event']['created']);
        $this->assertSame(0, $again['types']['calendar_event']['updated']);
        $this->assertEquals($snapshot, [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()], 'idempotent');

        Carbon::setTestNow('2026-12-12 09:00:00');
        $later = $this->sweep(['calendar_event']);

        $this->assertSame(3, $later['types']['calendar_event']['created'], 'the clock moved four days: the last three come into the window');
        $this->assertSame(10, $this->made($ids));
        $this->assertSame(0, $this->sweep(['calendar_event'])['types']['calendar_event']['created'], 'and then it settles');
    }

    // ── the second selection: nobody edited the occurrence ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_far_occurrence_nobody_edited_is_picked_up_when_its_day_approaches(): void
    {
        $ids = $this->series(10);                              // all last touched a month ago
        $since = Carbon::parse('2026-12-07 09:00:00');         // the scheduled run: "changed in the last day"

        $first = $this->sweep(['calendar_event'], since: $since);

        $this->assertSame(7, $first['types']['calendar_event']['created'], 'none was edited, yet the seven in the window got their tasks');
        $this->assertSame(7, $first['event_window'], 'and the dry-run output says how many came in through the window');
        $this->assertSame(7, $first['types']['calendar_event']['examined'], 'the selection itself is the window: the three further out were never read');
        $this->assertSame(7, $first['types']['calendar_event']['event_window']);
        $this->assertSame(7, $this->made($ids));

        Carbon::setTestNow('2026-12-11 09:00:00');
        $later = $this->sweep(['calendar_event'], since: Carbon::parse('2026-12-10 09:00:00'));

        $this->assertSame(3, $later['types']['calendar_event']['created'], 'three days on, the last three come into the window');
        $this->assertSame(3, $later['event_window']);
        $this->assertSame(10, $this->made($ids));

        $again = $this->sweep(['calendar_event'], since: Carbon::parse('2026-12-10 09:00:00'));
        $this->assertSame(0, $again['types']['calendar_event']['created']);
        $this->assertSame(0, $again['event_window'], 'a linked event is not "brought in" again');
    }

    public function test_the_dry_run_counts_the_window_events_and_writes_nothing(): void
    {
        $this->series(10);
        $since = Carbon::parse('2026-12-07 09:00:00');
        $before = [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()];

        $dry = $this->sweep(['calendar_event'], apply: false, since: $since);

        $this->assertEquals($before, [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()], 'nothing written');
        $this->assertSame(7, $dry['event_window']);
        $this->assertSame(7, $dry['types']['calendar_event']['created']);
        $this->assertSame($dry['types'], $this->sweep(['calendar_event'], since: $since)['types'], 'the dry run said exactly what the apply then did');
    }

    public function test_an_event_that_was_edited_is_not_counted_as_brought_in_by_the_window(): void
    {
        $edited = $this->event('2026-12-10 10:00:00', ['updated_at' => '2026-12-08 08:30:00']);
        $untouched = $this->event('2026-12-11 10:00:00', ['updated_at' => '2026-11-01 09:00:00']);

        $result = $this->sweep(['calendar_event'], since: Carbon::parse('2026-12-08 08:00:00'));

        $this->assertSame(2, $result['types']['calendar_event']['created']);
        $this->assertSame(1, $result['event_window'], 'only the one nobody edited');
        $this->assertNotNull($this->taskFor('calendar_event', $edited));
        $this->assertNotNull($this->taskFor('calendar_event', $untouched));
    }

    public function test_the_second_selection_only_takes_unlinked_open_assigned_crm_events_in_the_window(): void
    {
        $this->event('2026-12-10 10:00:00', ['title' => 'Held', 'status' => 'Held', 'updated_at' => '2026-11-01 09:00:00']);
        $this->event('2026-12-10 10:00:00', ['title' => 'Cancelled', 'status' => 'Cancelled', 'updated_at' => '2026-11-01 09:00:00']);
        $this->event('2026-12-10 10:00:00', ['title' => 'Project', 'linked_type' => 'PROJECT', 'updated_at' => '2026-11-01 09:00:00']);
        $this->event('2026-12-10 10:00:00', ['title' => 'Nobody', 'owner_id' => null, 'updated_at' => '2026-11-01 09:00:00']);
        $this->event('2026-12-10 10:00:00', ['title' => 'Deleted', 'deleted_at' => now(), 'updated_at' => '2026-11-01 09:00:00']);
        $this->event('2026-12-10 10:00:00', ['title' => 'Other tenant', 'sub_institute_id' => $this->OTHER, 'owner_id' => 90, 'updated_at' => '2026-11-01 09:00:00']);
        $yesterday = $this->event('2026-12-07 10:00:00', ['title' => 'Yesterday, untouched', 'updated_at' => '2026-11-01 09:00:00']);
        $qualifies = $this->event('2026-12-10 10:00:00', ['title' => 'Qualifies', 'updated_at' => '2026-11-01 09:00:00']);

        $result = $this->sweep(['calendar_event'], since: Carbon::parse('2026-12-08 08:00:00'));

        $this->assertSame(1, $result['event_window'], 'one event qualifies: unlinked, open, assigned, CRM-linked, in the organisation, starting today .. today + 7');
        $this->assertSame(1, $result['types']['calendar_event']['created']);
        $this->assertNotNull($this->taskFor('calendar_event', $qualifies));
        $this->assertSame(1, DB::table('task')->count(), 'not held, cancelled, project, nobody-owned, deleted or another organisation\'s');
        $this->assertNull($this->taskFor('calendar_event', $yesterday), 'the window selection starts today: a missed event that nobody edited is for the full run');

        $this->sweep(['calendar_event']);
        $this->assertNotNull($this->taskFor('calendar_event', $yesterday), 'the full run takes it: already past and still open');
    }

    public function test_an_event_further_out_keeps_its_task_in_step_once_it_has_one(): void
    {
        $event = $this->event('2026-12-10 10:00:00');
        $this->sweep(['calendar_event']);
        Carbon::setTestNow('2026-12-08 10:00:00');
        // Rescheduled to next month and renamed: it already has its task, which follows (the window only decides whether a task is MADE).
        DB::table('task_management_calendar_events')->where('id', $event)->update(['title' => 'Moved', 'start_at' => '2027-01-20 10:00:00', 'end_at' => '2027-01-20 11:00:00', 'updated_at' => now()]);

        $result = $this->sweep(['calendar_event']);

        $this->assertSame(1, $result['types']['calendar_event']['updated']);
        $this->assertSame('Moved', $this->taskFor('calendar_event', $event)->task_title);
        $this->assertSame('2027-01-20', $this->taskFor('calendar_event', $event)->task_date);
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_an_event_beyond_the_window_with_a_disabled_owner_is_told_about_the_owner_first(): void
    {
        $this->user(60, $this->T, 0);
        $this->event('2026-12-30 10:00:00', ['owner_id' => 60]);

        $result = $this->sweep(['calendar_event']);

        $this->assertSame(1, $result['types']['calendar_event']['skipped'][CrmAssignmentMirror::SKIP_DISABLED]);
        $this->assertArrayNotHasKey($this->skipLater(), $result['types']['calendar_event']['skipped']);
    }

    public function test_the_window_is_the_registrys_and_only_the_events_have_one(): void
    {
        $lead = $this->record('crm_leads', ['lead_no' => 'L', 'first_name' => 'A', 'lead_status' => 'New', 'converted' => 0, 'created_by' => 29, 'follow_up_due_date' => '2027-06-01 00:00:00']);

        $this->sweep(['lead']);

        $this->assertNotNull($this->taskFor('lead', $lead), 'a lead with a far follow-up date still has its task: only a recurring series needs the window');
    }

    // ── the scheduled command finds the organisation ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_scheduled_command_finds_an_organisation_whose_only_work_is_an_event_coming_into_the_window(): void
    {
        $ids = $this->series(3);

        $this->artisan('tasks:sync-crm-assignments', ['--apply' => true])
            ->expectsOutputToContain('Organisation 6')
            ->expectsOutputToContain('Events brought in by the next-7-days window: 3 (event_window).')
            ->assertExitCode(0);

        $this->assertSame(3, $this->made($ids), 'nothing was edited in the last day, yet the occurrences got their tasks');
        $this->artisan('tasks:sync-crm-assignments', ['--apply' => true])->expectsOutputToContain('Events brought in by the next-7-days window: 0 (event_window).')->assertExitCode(0);
    }

    public function test_the_all_option_applies_the_same_window(): void
    {
        $ids = $this->series(10);

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true, '--apply' => true])->assertExitCode(0);

        $this->assertSame(7, $this->made($ids), 'the full backfill does not make ninety tasks either');
    }
}
