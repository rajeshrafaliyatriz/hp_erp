<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\InterviewClock;
use App\Services\Talent\InterviewFeedbackState;
use App\Services\Talent\InterviewRoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsInterviewWorld;
use Tests\TestCase;

/**
 * THE ONE DEFINITION OF "FEEDBACK IS PENDING" (Talent interviewer programme, wave 2, slice S4): a person's row is active and, for an employee, they are a live ENABLED user; the interview is not
 * cancelled; it has ENDED in the organisation's own clock; and no SUBMITTED scorecard of theirs exists. "Overdue" is the same thing more than 24 hours late.
 *
 * The clock is frozen at 2027-03-10 12:00 UTC = 17:30 in India, and the time edges are proved on both sides of the 5.5-hour difference that made the old compare wrong.
 */
class InterviewFeedbackStateTest extends TestCase
{
    use BuildsInterviewWorld;

    private int $job;

    private int $appId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewWorld();
        $this->job = $this->iwPosting();
        $this->appId = $this->iwApplication($this->job);
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewWorld();
        parent::tearDown();
    }

    private function pendingFor(int $user): bool
    {
        $id = (int) DB::table('talent_interview_schedules')->orderByDesc('id')->value('id');

        return InterviewFeedbackState::forUser(self::ORG, $user, [$id])[$id]['pending'];
    }

    /** @param  array<string, mixed>  $card */
    private function submittedCard(int $participantId, int $interviewId, array $card = []): int
    {
        return (int) DB::table('talent_evaluation_form')->insertGetId($card + [
            'candidate_id' => $this->appId, 'interview_id' => $interviewId, 'participant_id' => $participantId, 'status' => 'submitted', 'submitted_at' => now(), 'sub_institute_id' => self::ORG,
            'evaluation_criteria' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_an_interview_that_has_ended_with_no_scorecard_is_pending_and_one_that_has_not_ended_is_not(): void
    {
        $this->iwUser(['id' => 12]);
        $over = $this->ivInterview($this->appId, [12], [], 3.0);
        $this->assertTrue(InterviewFeedbackState::forUser(self::ORG, 12, [$over->id])[$over->id]['pending']);
        $this->assertSame('pending', InterviewFeedbackState::forUser(self::ORG, 12, [$over->id])[$over->id]['state']);

        // it ends in two hours: still asked for ("pending" as a state) but not late and not due
        $coming = $this->ivInterview($this->appId, [12], [], -2.0);
        $row = InterviewFeedbackState::forUser(self::ORG, 12, [$coming->id])[$coming->id];
        $this->assertSame(['pending', false, false, true], [$row['state'], $row['pending'], $row['overdue'], $row['tracked']]);
    }

    public function test_the_end_is_read_in_the_organisations_own_clock_on_both_sides_of_the_5_5_hour_difference(): void
    {
        $this->iwUser(['id' => 12]);
        // 09:00 India for 60 minutes: it ends at 10:00 India = 04:30 UTC
        $interview = $this->ivInterview($this->appId, [12], ['interview_date' => '2027-03-10 00:00:00', 'time' => '09:00:00', 'duration' => 60]);

        $this->ivFreezeClock('2027-03-10 04:29:59');
        $this->assertFalse($this->pendingFor(12), 'one second before 10:00 in India it is not over (the old compare against UTC said it was over at 10:00 UTC, five and a half hours late)');

        $this->ivFreezeClock('2027-03-10 04:30:00');
        $this->assertTrue($this->pendingFor(12), 'at 10:00 in India it is over');

        // and the start: nothing is "started" before 09:00 India = 03:30 UTC
        $this->assertFalse(InterviewClock::hasStarted(['interview_date' => '2027-03-10 00:00:00', 'time' => '09:00:00', 'duration' => 60], self::ORG, \Carbon\CarbonImmutable::parse('2027-03-10 03:29:00', 'UTC')));
        $this->assertTrue(InterviewClock::hasStarted(['interview_date' => '2027-03-10 00:00:00', 'time' => '09:00:00', 'duration' => 60], self::ORG, \Carbon\CarbonImmutable::parse('2027-03-10 03:30:00', 'UTC')));
        $this->assertSame($interview->id, (int) DB::table('talent_interview_schedules')->value('id'));
    }

    public function test_overdue_is_pending_and_over_twenty_four_hours_late(): void
    {
        $this->iwUser(['id' => 12]);
        $late = $this->ivInterview($this->appId, [12], [], 25.0);
        $fresh = $this->ivInterview($this->appId, [12], [], 23.0);

        $this->assertSame([true, true], [InterviewFeedbackState::forUser(self::ORG, 12, [$late->id])[$late->id]['pending'], InterviewFeedbackState::forUser(self::ORG, 12, [$late->id])[$late->id]['overdue']]);
        $this->assertSame([true, false], [InterviewFeedbackState::forUser(self::ORG, 12, [$fresh->id])[$fresh->id]['pending'], InterviewFeedbackState::forUser(self::ORG, 12, [$fresh->id])[$fresh->id]['overdue']]);
    }

    public function test_a_submitted_scorecard_ends_it_and_a_draft_and_an_old_row_with_no_author_do_not(): void
    {
        $this->iwUser(['id' => 12]);
        $this->iwUser(['id' => 15]);
        $interview = $this->ivInterview($this->appId, [12, 15]);
        $mine = $this->ivRow($interview->id, 12)->id;

        // a draft: not submitted
        $this->submittedCard($mine, $interview->id, ['status' => 'draft', 'submitted_at' => null]);
        $this->assertTrue(InterviewFeedbackState::forUser(self::ORG, 12, [$interview->id])[$interview->id]['pending']);

        // an old feedback row of the same candidate and role, with no author: never counts as submitted
        DB::table('talent_evaluation_form')->insert(['job_id' => $this->job, 'candidate_id' => $this->appId, 'status' => 'submitted', 'sub_institute_id' => self::ORG, 'evaluation_criteria' => '[]']);
        $this->assertTrue(InterviewFeedbackState::forUser(self::ORG, 15, [$interview->id])[$interview->id]['pending']);

        DB::table('talent_evaluation_form')->where('participant_id', $mine)->update(['status' => 'submitted', 'submitted_at' => now()]);

        $row = InterviewFeedbackState::forUser(self::ORG, 12, [$interview->id])[$interview->id];
        $this->assertSame(['submitted', false, false], [$row['state'], $row['pending'], $row['overdue']]);
        $this->assertTrue(InterviewFeedbackState::forUser(self::ORG, 15, [$interview->id])[$interview->id]['pending'], 'one person\'s scorecard does not settle another\'s (the old dashboard test did)');

        // a soft-deleted scorecard is not a submission
        DB::table('talent_evaluation_form')->where('participant_id', $mine)->update(['deleted_at' => now()]);
        $this->assertTrue(InterviewFeedbackState::forUser(self::ORG, 12, [$interview->id])[$interview->id]['pending']);
    }

    public function test_a_person_who_did_not_attend_was_excused_or_was_taken_off_is_not_pending(): void
    {
        foreach ([12, 15, 18, 19] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $interview = $this->ivInterview($this->appId, [12, 15, 18, 19]);
        DB::table('talent_interview_interviewers')->where('interview_id', $interview->id)->where('user_id', 12)->update(['state' => 'did_not_attend']);
        DB::table('talent_interview_interviewers')->where('interview_id', $interview->id)->where('user_id', 15)->update(['state' => 'waived']);
        DB::table('talent_interview_interviewers')->where('interview_id', $interview->id)->where('user_id', 18)->update(['state' => 'removed']);

        $states = [];
        foreach ([12, 15, 18, 19] as $user) {
            $row = InterviewFeedbackState::forUser(self::ORG, $user, [$interview->id])[$interview->id];
            $states[$user] = [$row['state'], $row['pending']];
        }

        $this->assertSame([12 => ['did_not_attend', false], 15 => ['waived', false], 18 => ['removed', false], 19 => ['pending', true]], $states);
        $this->assertSame([19], array_column(InterviewFeedbackState::pendingByInterview(self::ORG)[$interview->id]['pending'], 'user_id'));
    }

    public function test_a_disabled_or_deleted_person_is_not_asked_and_neither_is_a_cancelled_interview(): void
    {
        $this->iwUser(['id' => 12]);
        $this->iwUser(['id' => 15]);
        $interview = $this->ivInterview($this->appId, [12, 15]);
        DB::table('tbluser')->where('id', 12)->update(['status' => 0]);
        DB::table('tbluser')->where('id', 15)->update(['deleted_at' => now()]);

        $this->assertFalse(InterviewFeedbackState::forUser(self::ORG, 12, [$interview->id])[$interview->id]['pending'], 'a disabled login (status 0) is not asked');
        $this->assertFalse(InterviewFeedbackState::forUser(self::ORG, 15, [$interview->id])[$interview->id]['pending'], 'a person who left is not asked');
        $this->assertSame([], InterviewFeedbackState::pendingByInterview(self::ORG));

        DB::table('tbluser')->where('id', 12)->update(['status' => 1]);
        $this->assertCount(1, InterviewFeedbackState::pendingByInterview(self::ORG));

        DB::table('talent_interview_schedules')->where('id', $interview->id)->update(['status' => 'Cancelled']);
        $this->assertSame([], InterviewFeedbackState::pendingByInterview(self::ORG), 'a cancelled interview asks nobody');
        $this->assertFalse(InterviewFeedbackState::forUser(self::ORG, 12, [$interview->id])[$interview->id]['pending']);
    }

    public function test_the_list_and_the_tile_count_interviews_and_say_who_owes_a_scorecard_and_who_is_late(): void
    {
        foreach ([12, 15, 18] as $id) {
            $this->iwUser(['id' => $id, 'first_name' => 'P' . $id, 'last_name' => 'Name']);
        }
        $other = $this->iwApplication($this->job);
        $first = $this->ivInterview($this->appId, [12, 15], [], 30.0);
        $second = $this->ivInterview($other, [18], [], 2.0);
        $this->submittedCard($this->ivRow($first->id, 15)->id, $first->id);
        $this->ivInterview($this->iwApplication($this->job), [12], [], -3.0);   // not over yet
        $this->iwUser(['id' => 40], self::OTHER_ORG);
        $this->ivInterview($this->iwApplication($this->job, [], self::OTHER_ORG), [40], [], 30.0, self::OTHER_ORG);   // somebody else's organisation

        $pending = InterviewFeedbackState::pendingByInterview(self::ORG);

        $this->assertSame([$first->id, $second->id], array_keys($pending));
        $this->assertSame([['participant_id' => $this->ivRow($first->id, 12)->id, 'user_id' => 12, 'name' => 'P12 Name', 'kind' => 'employee', 'overdue' => true]], $pending[$first->id]['pending']);
        $this->assertFalse($pending[$second->id]['pending'][0]['overdue']);
        $this->assertSame(2, InterviewFeedbackState::pendingInterviewCount(self::ORG), 'the tile counts INTERVIEWS with somebody owing a scorecard');
        $this->assertSame(1, InterviewFeedbackState::pendingInterviewCount(self::OTHER_ORG));
        $this->assertSame(1, InterviewFeedbackState::feedbackDueCount(self::ORG, 12));
        $this->assertSame(0, InterviewFeedbackState::feedbackDueCount(self::ORG, 15));

        $standing = InterviewFeedbackState::participantsByInterview(self::ORG, [$first->id])[$first->id];
        $this->assertSame([['P12 Name', 'pending', true], ['P15 Name', 'submitted', false]], array_map(fn (array $one): array => [$one['name'], $one['feedback_state'], $one['overdue']], $standing));
    }

    public function test_a_guest_who_is_active_owes_a_scorecard_too(): void
    {
        $interview = $this->ivInterview($this->appId, []);
        DB::table('talent_interview_interviewers')->insert(['sub_institute_id' => self::ORG, 'interview_id' => $interview->id, 'user_id' => null, 'guest_name' => 'Dr Rao', 'guest_email' => 'rao@guest.example.test', 'state' => 'active']);

        $pending = InterviewFeedbackState::pendingByInterview(self::ORG);

        $this->assertSame([['guest', 'Dr Rao']], array_map(fn (array $one): array => [$one['kind'], $one['name']], $pending[$interview->id]['pending']));
    }

    public function test_an_interview_with_no_day_is_never_over_and_one_with_no_time_is_over_when_its_day_is(): void
    {
        $this->iwUser(['id' => 12]);
        $undated = $this->ivInterview($this->appId, [12], ['interview_date' => null, 'time' => null]);
        $this->assertFalse($this->pendingFor(12));

        // no time: the whole day is still ahead until it is over (23:59:59 India = 18:29:59 UTC)
        $today = $this->ivInterview($this->appId, [12], ['interview_date' => '2027-03-10 00:00:00', 'time' => null]);
        $this->assertFalse(InterviewFeedbackState::forUser(self::ORG, 12, [$today->id])[$today->id]['pending']);
        $this->ivFreezeClock('2027-03-10 18:30:00');
        $this->assertTrue(InterviewFeedbackState::forUser(self::ORG, 12, [$today->id])[$today->id]['pending']);
        $this->assertSame(0, (int) DB::table('talent_interview_interviewers')->where('interview_id', $undated->id)->where('state', '!=', 'active')->count());
    }

    public function test_an_interview_with_no_row_is_nobody_s_pending_and_a_host_that_cannot_say_answers_null(): void
    {
        $this->iwUser(['id' => 12]);
        $old = $this->iwInterview($this->appId, [12], ['interview_date' => $this->iwDay(-3) . ' 00:00:00', 'time' => '09:00:00']);   // no row: made before the table

        $row = InterviewFeedbackState::forUser(self::ORG, 12, [$old])[$old];
        $this->assertSame(['pending', false, false, false], [$row['state'], $row['pending'], $row['overdue'], $row['tracked']], 'nothing is tracked, so nothing can be late');
        $this->assertSame([], InterviewFeedbackState::pendingByInterview(self::ORG));

        Schema::drop('talent_interview_interviewers');
        $this->assertFalse(InterviewFeedbackState::ready());
        $this->assertNull(InterviewFeedbackState::pendingByInterview(self::ORG));
        $this->assertNull(InterviewFeedbackState::pendingInterviewCount(self::ORG));
        $this->assertSame(0, InterviewFeedbackState::feedbackDueCount(self::ORG, 12));
        $this->assertFalse(InterviewFeedbackState::forUser(self::ORG, 12, [$old])[$old]['tracked']);
    }

    public function test_it_is_not_ready_with_the_rows_but_without_the_scorecard_columns(): void
    {
        $this->assertTrue(InterviewFeedbackState::ready());
        Schema::table('talent_evaluation_form', function ($t) {
            $t->dropIndex('tef_interview_idx');
            $t->dropUnique('tef_participant_uq');
        });
        Schema::table('talent_evaluation_form', function ($t) {
            $t->dropColumn(['participant_id', 'submitted_at']);
        });

        $this->assertFalse(InterviewFeedbackState::ready(), 'both wave 2 migrations are needed to say who owes what: otherwise every active person would owe a scorecard forever');
        $this->assertTrue(InterviewRoster::tracked());
    }

    public function test_the_clock_reads_every_shape_a_time_has_been_written_in(): void
    {
        foreach (['10:30:00' => '10:30', '10:30' => '10:30', '9:05' => '09:05', '2027-01-12 10:30:00' => '10:30', '10:30 PM' => '22:30', '12:15 am' => '00:15', '12:15 PM' => '12:15', '11:59PM' => '23:59'] as $given => $expected) {
            $this->assertSame($expected, InterviewClock::time($given), $given);
        }

        foreach (['', 'soon', '25:00', '13:00 PM', '2027-01-12', null] as $given) {
            $this->assertNull(InterviewClock::time($given), (string) $given);
        }
    }
}
