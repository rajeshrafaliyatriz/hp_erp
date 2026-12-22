<?php

namespace Tests\Feature;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `tasks:sync-crm-assignments`: the safety net and the backfill. A DRY RUN unless told to apply, per record type and per person, with the largest single-person load; `--apply`
 * writes, one transaction per organisation, and a second run changes nothing; `--all` is the deliberate full backfill; and it is scheduled every ten minutes WITHOUT --all.
 */
class CrmAssignmentMirrorCommandTest extends TestCase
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
        return $this->record('crm_leads', $over + ['lead_no' => 'LD', 'first_name' => 'Asha', 'last_name' => 'Rao', 'lead_status' => 'New', 'converted' => 0, 'created_by' => 28]);
    }

    private function counts(): array
    {
        return [DB::table('task')->count(), DB::table('task_links')->count()];
    }

    public function test_it_is_a_dry_run_unless_told_to_apply(): void
    {
        foreach (['A', 'B', 'C'] as $no) {
            $this->lead(['lead_no' => $no]);
        }
        $this->lead(['lead_no' => 'D', 'assigned_to' => 29]);

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true])
            ->expectsOutputToContain('DRY RUN (nothing was written')
            ->expectsOutputToContain('Would create')
            ->expectsOutputToContain('Organisation 6 (school year 2025)')
            ->expectsOutputToContain('user 28: 3')
            ->expectsOutputToContain('Largest single-person load: user 28, 3 task(s).')
            ->assertExitCode(0);

        $this->assertSame([0, 0], $this->counts(), 'nothing was written');
    }

    public function test_apply_writes_once_and_a_second_run_changes_nothing(): void
    {
        $this->lead(['lead_no' => 'A']);
        $this->lead(['lead_no' => 'B']);
        $this->record('crm_organizations', ['name' => 'Acme']);

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true, '--apply' => true])
            ->expectsOutputToContain('APPLIED')
            ->expectsOutputToContain('Tasks created, per person')
            ->assertExitCode(0);
        $this->assertSame([3, 3], $this->counts());
        $snapshot = [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()];

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true, '--apply' => true])
            ->expectsOutputToContain('Total: 0 created, 0 updated, 3 unchanged, 0 skipped.')
            ->assertExitCode(0);
        $this->assertEquals($snapshot, [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()]);
    }

    public function test_the_default_window_is_the_last_day_and_all_ignores_it(): void
    {
        $this->lead(['lead_no' => 'FRESH', 'updated_at' => '2026-12-08 06:00:00']);
        $this->lead(['lead_no' => 'OLD', 'updated_at' => '2026-12-05 06:00:00']);

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--apply' => true])->assertExitCode(0);
        $this->assertSame(1, DB::table('task')->count(), 'records changed in the last day only');

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--apply' => true, '--since' => '-30 days'])->assertExitCode(0);
        $this->assertSame(2, DB::table('task')->count());

        DB::table('task')->delete();
        DB::table('task_links')->delete();
        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--apply' => true, '--all' => true])->assertExitCode(0);
        $this->assertSame(2, DB::table('task')->count());
    }

    public function test_every_organisation_with_work_is_covered_unless_one_is_named(): void
    {
        $this->lead(['lead_no' => 'MINE']);
        $this->lead(['lead_no' => 'THEIRS', 'sub_institute_id' => $this->OTHER, 'assigned_to' => 90, 'created_by' => 90]);

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->OTHER, '--apply' => true])->assertExitCode(0);
        $this->assertSame([1, 1], $this->counts());
        $this->assertSame($this->OTHER, (int) DB::table('task')->value('sub_institute_id'));

        $this->artisan('tasks:sync-crm-assignments', ['--apply' => true])
            ->expectsOutputToContain('Organisation 6')
            ->expectsOutputToContain('Organisation 7')
            ->assertExitCode(0);
        $this->assertSame([2, 2], $this->counts());
    }

    public function test_types_can_be_chosen_and_a_wrong_one_is_refused_before_anything_is_written(): void
    {
        $this->lead();
        $this->record('crm_organizations', ['name' => 'Acme']);

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--apply' => true, '--types' => 'organization'])->assertExitCode(0);
        $this->assertSame(1, DB::table('task')->count());

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--apply' => true, '--types' => 'lead,leed'])
            ->expectsOutputToContain("Unknown record type 'leed'")
            ->assertExitCode(2);
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_a_window_it_cannot_read_and_a_bad_organisation_are_refused(): void
    {
        $this->artisan('tasks:sync-crm-assignments', ['--since' => 'not a time at all'])->expectsOutputToContain('not a time I can read')->assertExitCode(2);
        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => 'six'])->expectsOutputToContain('--tenant must be an organisation id')->assertExitCode(2);
    }

    public function test_it_exits_quietly_while_the_switch_is_off(): void
    {
        $this->lead();
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $code = Artisan::call('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--apply' => true, '--all' => true]);

        $this->assertSame(0, $code);
        $this->assertSame('', Artisan::output(), 'not one line: a scheduled run on a switched-off installation leaves nothing in the log');
        $this->assertSame([0, 0], $this->counts());

        Artisan::call('tasks:sync-crm-assignments', ['--tenant' => $this->T, '-v' => true]);
        $this->assertStringContainsString('switched off', Artisan::output(), 'a person who asks for detail is told why nothing happened');
    }

    public function test_a_failure_rolls_the_organisation_back_and_says_so(): void
    {
        $this->lead(['lead_no' => 'A']);
        $this->lead(['lead_no' => 'B']);
        Schema::drop('gtm_campaigns'); // a table that goes missing part-way through the run: the leads are done by then

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--apply' => true, '--all' => true])
            ->expectsOutputToContain('Organisation 6: failed and rolled back')
            ->assertExitCode(1);

        $this->assertSame([0, 0], $this->counts(), 'one transaction per organisation: the leads made before the failure were taken back');
    }

    public function test_a_task_whose_record_was_deleted_is_counted_in_the_dry_run_and_ended_only_on_apply(): void
    {
        $lead = $this->lead(['lead_no' => 'GONE']);
        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true, '--apply' => true])->assertExitCode(0);
        DB::table('crm_leads')->where('id', $lead)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $task = DB::table('task')->first();

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true])
            ->expectsOutputToContain('Records gone: 1 open task(s) would be ended because their record was deleted or the event cancelled (ended_record_gone).')
            ->expectsOutputToContain('Total: 0 would be created, 0 would be updated, 0 unchanged, 0 skipped.')
            ->assertExitCode(0);
        $this->assertEquals($task, DB::table('task')->first(), 'a dry run changed nothing');

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true, '--apply' => true])
            ->expectsOutputToContain('Records gone: 1 open task(s) ended because')
            ->assertExitCode(0);
        $this->assertSame('COMPLETED', DB::table('task')->first()->status);
    }

    public function test_the_dry_run_always_prints_the_same_summary_lines_so_a_zero_is_visible(): void
    {
        $this->lead();

        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T, '--all' => true])
            ->expectsOutputToContain('Ongoing responsibilities: 0 would be created, 0 would be moved to a new owner, 0 would be ended (nobody owns the organization), 0 would be reopened, 0 old org_account link(s) would be re-pointed.')
            ->expectsOutputToContain('Records gone: 0 open task(s) would be ended')
            ->expectsOutputToContain('Events brought in by the next-7-days window: 0 (event_window).')
            ->expectsOutputToContain('Skipped, no academic year for this organisation: 0 (skipped_no_academic_year).')
            ->assertExitCode(0);
    }

    public function test_the_nothing_to_do_case_says_so(): void
    {
        $this->artisan('tasks:sync-crm-assignments', ['--tenant' => $this->T])
            ->expectsOutputToContain('Nothing assigned to look at.')
            ->expectsOutputToContain('Largest single-person load: none.')
            ->assertExitCode(0);
    }

    public function test_it_is_scheduled_every_ten_minutes_with_the_window_and_never_with_all(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'tasks:sync-crm-assignments'));

        $this->assertCount(1, $events, 'scheduled exactly once');
        $event = $events->first();
        $this->assertSame('*/10 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(30, $event->expiresAt, 'an explicit lock expiry, like every other overlap lock here');
        $this->assertTrue($event->onOneServer);
        $this->assertStringContainsString('--apply', $event->command);
        $this->assertStringContainsString('--since="-1 day"', $event->command);
        $this->assertStringNotContainsString('--all', $event->command, 'the full backfill is never scheduled: it runs on the owner\'s word');
    }
}
