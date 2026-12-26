<?php

namespace Tests\Feature\Talent;

use App\Models\talent\talent_interviewschedules;
use App\Services\Talent\InterviewRoster;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsInterviewWorld;
use Tests\TestCase;

/**
 * THE PER-INTERVIEW TABLE (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4): `talent_interview_interviewers` kept in step with the schedule's own list, read behind the same
 * methods as before, and given to the interviews that pre-date it by a hand-run command.
 *
 * What these pin: the write-through (store and update both go through the model), `removed` and the way back, guests are never touched, a stray number is nobody, the read is the union of
 * the rows and the old text match (12 is never 112), a host WITHOUT the table behaves exactly as wave 1 did, a failing write-through never fails the save, and the backfill (dry run, apply, the
 * grace period, twice, one organisation at a time).
 */
class InterviewRosterTest extends TestCase
{
    use BuildsInterviewWorld;

    /** What sync() answers when it changed nothing: the four counts at 0 and the four lists of people empty. */
    private const NOTHING_DONE = ['added' => 0, 'restored' => 0, 'removed' => 0, 'waived' => 0, 'added_users' => [], 'restored_users' => [], 'removed_users' => [], 'waived_users' => []];

    private int $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewWorld();
        $this->job = $this->iwPosting();
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewWorld();
        parent::tearDown();
    }

    /** @return list<array{user_id: int, state: string}> */
    private function rows(int $interviewId): array
    {
        return DB::table('talent_interview_interviewers')->where('interview_id', $interviewId)->whereNotNull('user_id')->orderBy('user_id')->get(['user_id', 'state'])
            ->map(fn ($row): array => ['user_id' => (int) $row->user_id, 'state' => (string) $row->state])->all();
    }

    public function test_saving_a_schedule_gives_every_employee_on_it_one_active_row(): void
    {
        foreach ([12, 15, 18] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $interview = $this->ivInterview($this->iwApplication($this->job), [12, 15, 18]);

        $this->assertSame([['user_id' => 12, 'state' => 'active'], ['user_id' => 15, 'state' => 'active'], ['user_id' => 18, 'state' => 'active']], $this->rows($interview->id));
        $row = $this->ivRow($interview->id, 12);
        $this->assertSame(self::ORG, (int) $row->sub_institute_id);
        $this->assertNull($row->guest_email);
        $this->assertSame(0, (int) $row->reminders_sent);
    }

    public function test_a_second_save_with_the_same_list_changes_nothing(): void
    {
        $this->iwUser(['id' => 12]);
        $interview = $this->ivInterview($this->iwApplication($this->job), [12]);
        $before = DB::table('talent_interview_interviewers')->get()->all();

        $interview->location = 'Room 9';
        $interview->save();

        $this->assertEquals($before, DB::table('talent_interview_interviewers')->get()->all(), 'idempotent: the same list, the same rows');
        $this->assertSame(self::NOTHING_DONE, InterviewRoster::sync($interview->id));
    }

    public function test_sync_says_who_was_added_who_came_back_and_who_was_taken_off_so_a_notice_can_be_sent_to_them(): void
    {
        foreach ([12, 15, 18] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $interview = $this->ivInterview($this->iwApplication($this->job), [12, 15]);

        // the list changes behind the model's back (no hook runs), so the explicit call is the one that sees the difference
        DB::table('talent_interview_schedules')->where('id', $interview->id)->update(['interviewer_id' => json_encode([12, 18])]);
        $this->assertSame(['added' => 1, 'restored' => 0, 'removed' => 1, 'waived' => 0, 'added_users' => [18], 'restored_users' => [], 'removed_users' => [15], 'waived_users' => []], InterviewRoster::sync($interview->id));

        DB::table('talent_interview_schedules')->where('id', $interview->id)->update(['interviewer_id' => json_encode([12, 15, 18])]);
        $this->assertSame(['added' => 0, 'restored' => 1, 'removed' => 0, 'waived' => 0, 'added_users' => [], 'restored_users' => [15], 'removed_users' => [], 'waived_users' => []], InterviewRoster::sync($interview->id), 'a person who stayed (12, 18) is in no list');
        $this->assertSame(self::NOTHING_DONE, InterviewRoster::sync($interview->id), 'and a second call tells nobody anything twice');

        $old = $this->iwInterview($this->iwApplication($this->job), [12, 15], ['interview_date' => $this->iwDay(-30) . ' 00:00:00', 'time' => '09:00:00']);   // an old interview with no row yet
        $this->assertSame(['added' => 0, 'restored' => 0, 'removed' => 0, 'waived' => 2, 'added_users' => [], 'restored_users' => [], 'removed_users' => [], 'waived_users' => [12, 15]], InterviewRoster::sync($old), 'an old interview is waived, and the lists say who: nobody is told "you have been added" about last month');
    }

    public function test_a_person_taken_off_the_list_is_marked_removed_and_never_deleted_and_can_come_back(): void
    {
        foreach ([12, 15] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $interview = $this->ivInterview($this->iwApplication($this->job), [12, 15]);

        $interview->interviewer_id = [12];
        $interview->save();

        $this->assertSame([['user_id' => 12, 'state' => 'active'], ['user_id' => 15, 'state' => 'removed']], $this->rows($interview->id), 'the row stays: a scorecard may hang on it');
        $this->assertSame('Taken off the panel', $this->ivRow($interview->id, 15)->state_note);

        $interview->interviewer_id = [12, 15];
        $interview->save();

        $this->assertSame([['user_id' => 12, 'state' => 'active'], ['user_id' => 15, 'state' => 'active']], $this->rows($interview->id));
        $this->assertSame(2, DB::table('talent_interview_interviewers')->count(), 'one row per person per interview, ever');
    }

    public function test_a_person_who_said_they_did_not_attend_or_was_excused_keeps_that_while_still_on_the_list(): void
    {
        foreach ([12, 15] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $interview = $this->ivInterview($this->iwApplication($this->job), [12, 15]);
        DB::table('talent_interview_interviewers')->where('interview_id', $interview->id)->where('user_id', 12)->update(['state' => 'did_not_attend']);
        DB::table('talent_interview_interviewers')->where('interview_id', $interview->id)->where('user_id', 15)->update(['state' => 'waived']);

        $interview->duration = 45;
        $interview->save();

        $this->assertSame([['user_id' => 12, 'state' => 'did_not_attend'], ['user_id' => 15, 'state' => 'waived']], $this->rows($interview->id));
    }

    public function test_a_guest_is_never_touched_and_never_removed_by_the_list(): void
    {
        $this->iwUser(['id' => 12]);
        $interview = $this->ivInterview($this->iwApplication($this->job), [12]);
        $guest = DB::table('talent_interview_interviewers')->insertGetId([
            'sub_institute_id' => self::ORG, 'interview_id' => $interview->id, 'user_id' => null, 'guest_name' => 'Dr Rao', 'guest_email' => 'rao@guest.example.test', 'access_id' => 'IV-8KQ27MZ4', 'state' => 'active',
        ]);
        $before = (array) DB::table('talent_interview_interviewers')->where('id', $guest)->first();

        $interview->interviewer_id = [];
        $interview->save();

        $this->assertSame($before, (array) DB::table('talent_interview_interviewers')->where('id', $guest)->first(), 'the guest row is exactly as it was');
        $this->assertSame('removed', $this->ivRow($interview->id, 12)->state);
        $this->assertSame('guest', InterviewRoster::participantsOf($interview->id, self::ORG)->firstWhere('id', $guest)->kind);
    }

    public function test_a_number_that_is_nobody_of_this_organisation_gets_no_row(): void
    {
        $this->iwUser(['id' => 12]);
        $this->iwUser(['id' => 30], self::OTHER_ORG);
        $this->iwUser(['id' => 31, 'deleted_at' => now()]);
        $interview = $this->ivInterview($this->iwApplication($this->job), [12, 30, 31, 999]);

        $this->assertSame([['user_id' => 12, 'state' => 'active']], $this->rows($interview->id), 'another organisation\'s person, a deleted one and an id that is nobody have no row');
    }

    public function test_the_person_the_list_names_in_any_old_shape_is_found_and_12_is_never_112(): void
    {
        foreach ([12, 112, 15] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $app = $this->iwApplication($this->job);
        // made the old way: no model, no row, and the odd shapes old forms wrote
        $strings = $this->iwInterview($app, ['12', '15']);
        $csv = $this->iwInterview($app, '12,15');
        $jsonString = $this->iwInterview($app, json_encode('12,15'));
        $other = $this->iwInterview($app, [112]);

        $this->assertSame([$strings, $csv, $jsonString], InterviewRoster::interviewsFor(self::ORG, 12)->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all());
        $this->assertSame([$other], InterviewRoster::interviewsFor(self::ORG, 112)->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(0, DB::table('talent_interview_interviewers')->count(), 'no row was made by a read');
    }

    public function test_the_read_is_the_union_of_the_rows_and_the_old_text_match(): void
    {
        foreach ([12, 15] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $app = $this->iwApplication($this->job);
        $tracked = $this->ivInterview($app, [12, 15], [], -48.0);   // made through the model: it has rows
        $legacy = $this->iwInterview($app, [12], ['interview_date' => $this->iwDay(5) . ' 00:00:00']);   // made before the table: no row

        $this->assertSame([$tracked->id, $legacy], InterviewRoster::interviewsFor(self::ORG, 12)->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all());

        // taken off the list: the interview is no longer theirs, even though the stale text of a row nobody re-saved might still say so
        $tracked->interviewer_id = [15];
        $tracked->save();
        $this->assertSame([$legacy], InterviewRoster::interviewsFor(self::ORG, 12)->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([$tracked->id], InterviewRoster::interviewsFor(self::ORG, 15)->pluck('id')->map(fn ($id): int => (int) $id)->all());

        // an interview of another organisation is nobody's here
        $this->assertSame([], InterviewRoster::interviewsFor(self::OTHER_ORG, 12)->all());
    }

    public function test_ensureParticipant_makes_the_row_of_a_person_on_an_old_interview_and_waives_the_others_as_the_backfill_would(): void
    {
        foreach ([12, 15] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $old = $this->iwInterview($this->iwApplication($this->job), [12, 15], ['interview_date' => $this->iwDay(-30) . ' 00:00:00', 'time' => '09:00:00']);
        $schedule = InterviewRoster::scheduleRow($old, self::ORG);

        $mine = InterviewRoster::ensureParticipant($schedule, 12);

        $this->assertSame('active', $mine->state, 'filing a scorecard now is plain intent: they are asked');
        $this->assertSame('waived', $this->ivRow($old, 15)->state);
        $this->assertSame('before scorecards were tracked', $this->ivRow($old, 15)->state_note);
        $this->assertNull(InterviewRoster::ensureParticipant($schedule, 99), 'a person who is not on the list gets no row');
    }

    public function test_a_host_without_the_table_does_exactly_what_wave_one_did(): void
    {
        $this->iwUser(['id' => 12]);
        Schema::drop('talent_interview_interviewers');

        $interview = $this->ivInterview($this->iwApplication($this->job), [12]);   // the model's hook finds no table and does nothing

        $this->assertFalse(InterviewRoster::tracked());
        $this->assertSame(self::NOTHING_DONE, InterviewRoster::sync($interview->id));
        $this->assertSame([$interview->id], InterviewRoster::interviewsFor(self::ORG, 12)->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->assertTrue(InterviewRoster::userIsOn(InterviewRoster::scheduleRow($interview->id, self::ORG), 12));
        $this->assertNull(InterviewRoster::participantFor($interview->id, self::ORG, 12));
        $this->assertNull(InterviewRoster::ensureParticipant(InterviewRoster::scheduleRow($interview->id, self::ORG), 12));
        $this->assertTrue(InterviewRoster::participantsOf($interview->id, self::ORG)->isEmpty());
    }

    public function test_a_write_through_that_fails_never_fails_the_save(): void
    {
        $this->iwUser(['id' => 12]);
        // a table the hook finds but cannot use: the schedule must still be saved
        Schema::drop('talent_interview_interviewers');
        Schema::create('talent_interview_interviewers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('interview_id');
        });

        $interview = $this->ivInterview($this->iwApplication($this->job), [12]);

        $this->assertNotNull(talent_interviewschedules::find($interview->id), 'the schedule is saved');
        $this->assertSame(0, DB::table('talent_interview_interviewers')->count());
    }

    public function test_the_participants_are_listed_by_name_only(): void
    {
        $this->iwUser(['id' => 12, 'first_name' => 'Meera', 'last_name' => 'Shah', 'email' => 'meera.leak@leak.example.test', 'mobile' => '99999 11111']);
        $interview = $this->ivInterview($this->iwApplication($this->job), [12]);

        $people = InterviewRoster::participantsOf($interview->id, self::ORG);

        $this->assertSame('Meera Shah', $people->first()->name);
        $this->assertSame(['id', 'interview_id', 'user_id', 'kind', 'name', 'state', 'state_note', 'state_at'], array_keys((array) $people->first()));
        $this->assertTrue(InterviewRoster::participantsOf($interview->id, self::OTHER_ORG)->isEmpty(), 'another organisation reads nothing');
    }

    // ---- the backfill ------------------------------------------------------------------------------------------------------------------------------------------------------

    /** An interview made the old way (no row), `$daysAgo` days ago (negative: ahead) in the organisation's own calendar. */
    private function oldInterview(array $panel, int $daysAgo, int $tenant = self::ORG): int
    {
        return $this->iwInterview($this->iwApplication($this->job, [], $tenant), $panel, ['interview_date' => $this->iwDay(-$daysAgo, $tenant) . ' 00:00:00', 'time' => '09:00:00', 'duration' => 30], $tenant);
    }

    public function test_the_backfill_waives_the_past_and_keeps_the_future_active_and_a_dry_run_writes_nothing(): void
    {
        foreach ([12, 15] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $this->iwUser(['id' => 40], self::OTHER_ORG);
        $past = $this->oldInterview([12, 15], 30);
        $yesterdayMorning = $this->oldInterview([12], 1);   // ended 33 hours ago: older than a one-day grace
        $future = $this->oldInterview([12, 15], -4);
        $elsewhere = $this->oldInterview([40], 30, self::OTHER_ORG);

        $this->artisan('talent:interviewers-backfill', ['--tenant' => self::ORG, '--dry-run' => true])->expectsOutputToContain('Would add 5 row(s) on 3 interview(s)')->assertExitCode(0);
        $this->assertSame(0, DB::table('talent_interview_interviewers')->count(), 'a dry run writes nothing');

        $this->artisan('talent:interviewers-backfill', ['--tenant' => self::ORG])->expectsOutputToContain('Added 5 row(s) on 3 interview(s)')->assertExitCode(0);

        $this->assertSame([['user_id' => 12, 'state' => 'waived'], ['user_id' => 15, 'state' => 'waived']], $this->rows($past));
        $this->assertSame([['user_id' => 12, 'state' => 'waived']], $this->rows($yesterdayMorning));
        $this->assertSame([['user_id' => 12, 'state' => 'active'], ['user_id' => 15, 'state' => 'active']], $this->rows($future));
        $this->assertSame('before scorecards were tracked', $this->ivRow($past, 12)->state_note);
        $this->assertSame([], $this->rows($elsewhere), 'another organisation was not named, so it was not touched');
    }

    public function test_a_second_run_and_a_run_that_names_a_longer_grace_change_nothing_or_only_what_the_grace_says(): void
    {
        $this->iwUser(['id' => 12]);
        $recent = $this->oldInterview([12], 1);
        $past = $this->oldInterview([12], 30);

        $this->artisan('talent:interviewers-backfill', ['--tenant' => self::ORG, '--grace-days' => 3])->assertExitCode(0);
        $this->assertSame([['user_id' => 12, 'state' => 'active']], $this->rows($recent), 'it ended 33 hours ago: inside a three-day grace it is still asked for');
        $this->assertSame([['user_id' => 12, 'state' => 'waived']], $this->rows($past));

        $before = DB::table('talent_interview_interviewers')->get()->all();
        $this->artisan('talent:interviewers-backfill', ['--tenant' => self::ORG])->expectsOutputToContain('Added 0 row(s) on 0 interview(s)')->assertExitCode(0);
        $this->assertEquals($before, DB::table('talent_interview_interviewers')->get()->all(), 'an interview that has rows is not looked at again');
    }

    public function test_the_backfill_never_touches_a_guest_or_a_stray_number_and_needs_an_organisation_named(): void
    {
        $this->iwUser(['id' => 12]);
        $past = $this->oldInterview([12, 999], 30);   // 999 is nobody
        $guest = DB::table('talent_interview_interviewers')->insertGetId(['sub_institute_id' => self::ORG, 'interview_id' => $this->oldInterview([12], 30), 'user_id' => null, 'guest_name' => 'Dr Rao', 'guest_email' => 'rao@guest.example.test', 'state' => 'active']);

        $this->artisan('talent:interviewers-backfill', ['--tenant' => self::ORG])->assertExitCode(0);

        $this->assertSame([['user_id' => 12, 'state' => 'waived']], $this->rows($past));
        $this->assertSame('active', DB::table('talent_interview_interviewers')->where('id', $guest)->value('state'), 'the guest is as they were');

        $this->artisan('talent:interviewers-backfill')->expectsOutputToContain('Name the organisation')->assertExitCode(2);
        $this->artisan('talent:interviewers-backfill', ['--tenant' => 'six'])->assertExitCode(2);
        $this->artisan('talent:interviewers-backfill', ['--tenant' => self::ORG, '--grace-days' => 'lots'])->assertExitCode(2);
    }

    public function test_the_backfill_says_so_when_the_table_is_not_there(): void
    {
        Schema::drop('talent_interview_interviewers');

        $this->artisan('talent:interviewers-backfill', ['--tenant' => self::ORG])->expectsOutputToContain('is not on this database yet')->assertExitCode(1);
        $this->assertSame(1, Artisan::call('talent:interviewers-backfill', ['--tenant' => self::ORG]));
    }
}
