<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\InterviewNotices;
use App\Services\Talent\InterviewReminders;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsInterviewNoticeWorld;
use Tests\TestCase;

/**
 * THE SWEEP: `php artisan talent:interview-sweep` (Talent interviewer programme, wave 3, slice S6). It reminds the people who still owe an interview scorecard, and nobody else.
 *
 * WHO owes one is S4's definition (InterviewFeedbackState), so the tests here prove the ENDS of that definition from the sweep's side (a scorecard that is in, "did not attend", excused, taken off,
 * disabled, a cancelled interview) and then the TIMES: the first reminder 60 minutes after the interview ended, the next ones 24 hours apart, never more than 7, and only between 08:00 and 20:00 on
 * the organisation's OWN clock (also in another timezone). The counters move only after a notice was really written or a mail really accepted: a closed mail gate moves nothing.
 *
 * NOTHING IS SENT. The employee's reminder is an event row (the in-app notice is written by the dispatcher, delivered here through the real one); a guest's mail goes through InterviewGuestLinks, whose one
 * seam is replaced by a copy that records and sends nothing; the mail gates stay closed unless a test opens a sentinel organisation's switch (and the mailer is `array` anyway). The clock is frozen at
 * 2027-03-10 12:00 UTC = 17:30 in India.
 */
class InterviewSweepTest extends TestCase
{
    use BuildsInterviewNoticeWorld;

    private int $job;

    private int $application;

    private int $exit = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewNoticeWorld();
        $this->job = $this->iwPosting(['title' => 'Mathematics Teacher']);
        $this->application = $this->iwApplication($this->job, ['first_name' => 'SENTINEL-CANDIDATE', 'last_name' => 'SENTINEL-SURNAME', 'email' => 'sentinel.candidate@example.test', 'mobile' => '9000000001']);

        foreach ([12, 15, 18, 21, 24, 27, 30, 33] as $id) {
            $this->iwUser(['id' => $id, 'first_name' => 'Person' . $id, 'last_name' => 'Interviewer']);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewNoticeWorld();
        parent::tearDown();
    }

    /** Run the command for one organisation and return what it printed. @param array<string, mixed> $options */
    private function sweep(array $options = []): string
    {
        $this->exit = Artisan::call('talent:interview-sweep', $options + ['--tenant' => (string) self::ORG]);

        return Artisan::output();
    }

    /** An interview that ended `$hoursAgo` hours before NOW (30 minutes long), with this panel, saved through the model. @param list<int> $panel @param array<string, mixed> $over */
    private function ended(array $panel, float $hoursAgo = 3.0, array $over = []): int
    {
        return $this->ivInterview($this->application, $panel, $over + ['job_id' => $this->job], $hoursAgo)->id;
    }

    private function counters(int $interviewId, int $userId): array
    {
        $row = $this->ivRow($interviewId, $userId);

        return [(int) $row->reminders_sent, $row->last_reminded_at];
    }

    /** @return list<int> the people who were sent a scorecard reminder, in order */
    private function reminded(): array
    {
        return $this->nwEvents(InterviewNotices::DUE_EVENT)->map(fn ($e) => (int) DB::table('talent_interview_interviewers')->where('id', $this->nwPayload($e)['participant_id'])->value('user_id'))->all();
    }

    // ── the times ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_first_reminder_is_due_sixty_minutes_after_the_interview_ended_not_a_minute_before(): void
    {
        $id = $this->ended([12], 59 / 60);   // ended 59 minutes ago

        $out = $this->sweep();
        $this->assertSame(0, $this->exit);
        $this->assertSame([], $this->reminded());
        $this->assertSame([0, null], $this->counters($id, 12));
        $this->assertStringContainsString('1 owe a scorecard', $out);
        $this->assertStringContainsString('1 not due yet', $out);

        $this->ivFreezeClock('2027-03-10 12:01:00');   // 60 minutes after the end
        $this->sweep();
        $this->assertSame([12], $this->reminded());
        $this->assertSame([1, '2027-03-10 12:01:00'], $this->counters($id, 12));
    }

    public function test_later_reminders_are_twenty_four_hours_apart_and_never_more_than_seven(): void
    {
        $id = $this->ended([12]);

        $this->sweep();
        $this->assertSame([1, '2027-03-10 12:00:00'], $this->counters($id, 12));

        $this->ivFreezeClock('2027-03-11 11:59:00');   // 23 hours 59 minutes later
        $this->sweep();
        $this->assertSame([12], $this->reminded(), 'not yet');

        $this->ivFreezeClock('2027-03-11 12:00:00');   // 24 hours later
        $this->sweep();
        $this->assertSame([12, 12], $this->reminded());
        $this->assertSame([2, '2027-03-11 12:00:00'], $this->counters($id, 12));

        // the sixth is sent, the seventh is the last, and nothing is sent after the cap
        DB::table('talent_interview_interviewers')->where('interview_id', $id)->where('user_id', 12)->update(['reminders_sent' => 6, 'last_reminded_at' => '2027-03-10 12:00:00']);
        $this->ivFreezeClock('2027-03-12 12:00:00');
        $this->sweep();
        $this->assertSame([7, '2027-03-12 12:00:00'], $this->counters($id, 12), 'the seventh and last');
        $this->assertCount(3, $this->nwEvents(InterviewNotices::DUE_EVENT));

        $this->ivFreezeClock('2027-03-20 12:00:00');
        $out = $this->sweep();
        $this->assertCount(3, $this->nwEvents(InterviewNotices::DUE_EVENT), 'seven is the cap: a week later nothing more is sent');
        $this->assertSame(7, $this->counters($id, 12)[0]);
        $this->assertStringContainsString('1 at the limit of reminders', $out);
    }

    public function test_a_reminder_only_goes_out_between_eight_and_twenty_on_the_organisations_own_clock(): void
    {
        $id = $this->ended([12], 3.0, ['interview_date' => '2027-03-09 00:00:00', 'time' => '10:00:00', 'duration' => 30]);   // over since 10:30 India time on the 9th

        $at = function (string $utc): string {
            $this->ivFreezeClock($utc);

            return $this->sweep(['--dry-run' => true]);
        };

        $this->assertStringContainsString('1 waiting for the morning', $at('2027-03-10 02:29:00'), '07:59 India time: outside');
        $this->assertStringContainsString('would remind: interview ' . $id . ',', $at('2027-03-10 02:30:00'), '08:00 India time: inside');
        $this->assertStringContainsString('would remind: interview ' . $id . ',', $at('2027-03-10 14:29:00'), '19:59 India time: inside');
        $this->assertStringContainsString('1 waiting for the morning', $at('2027-03-10 14:30:00'), '20:00 India time: outside');
        $this->assertStringContainsString('1 waiting for the morning', $at('2027-03-09 21:00:00'), 'the middle of the night: outside');

        // it is not lost: the first sweep of the morning sends it
        $this->ivFreezeClock('2027-03-10 02:30:00');
        $this->sweep();
        $this->assertSame([12], $this->reminded());
    }

    public function test_the_window_is_read_on_the_organisations_own_clock_in_another_timezone(): void
    {
        $this->nwTimezone(self::ORG, 'America/New_York');   // 5 hours behind UTC in March (summer time starts on the 14th)
        $id = $this->ended([12], 3.0, ['interview_date' => '2027-03-09 00:00:00', 'time' => '10:00:00', 'duration' => 30]);   // 10:00 New York time on the 9th

        $at = function (string $utc): string {
            $this->ivFreezeClock($utc);

            return $this->sweep(['--dry-run' => true]);
        };

        $this->assertStringContainsString('1 waiting for the morning', $at('2027-03-10 12:00:00'), '07:00 in New York: outside, although it is 17:30 in India');
        $this->assertStringContainsString('would remind: interview ' . $id . ',', $at('2027-03-10 13:00:00'), '08:00 in New York');
        $this->assertStringContainsString('would remind: interview ' . $id . ',', $at('2027-03-11 00:59:00'), '19:59 in New York');
        $this->assertStringContainsString('1 waiting for the morning', $at('2027-03-11 01:00:00'), '20:00 in New York');

        // and the END of the interview is read on that clock too: 09:00 to 09:30 in New York is 14:00 to 14:30 UTC, so its first reminder is due at 10:30 in New York = 15:30 UTC
        $later = $this->ended([15], 3.0, ['interview_date' => '2027-03-10 00:00:00', 'time' => '09:00:00', 'duration' => 30]);
        $this->ivFreezeClock('2027-03-10 15:29:00');
        $this->assertStringNotContainsString('would remind: interview ' . $later . ',', $this->sweep(['--dry-run' => true]), '59 minutes after the end');
        $this->ivFreezeClock('2027-03-10 15:30:00');
        $this->assertStringContainsString('would remind: interview ' . $later . ',', $this->sweep(['--dry-run' => true]), '60 minutes after the end, 10:30 in New York');
    }

    // ── who is no longer reminded ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nobody_is_reminded_after_their_scorecard_is_in_they_said_they_did_not_attend_they_are_excused_or_taken_off_or_disabled(): void
    {
        $id = $this->ended([12, 15, 18, 21, 24, 27, 30]);

        $this->nwSubmit($this->ivRow($id, 15)->id, $id, $this->application);
        DB::table('talent_interview_interviewers')->where('interview_id', $id)->where('user_id', 18)->update(['state' => 'did_not_attend']);
        DB::table('talent_interview_interviewers')->where('interview_id', $id)->where('user_id', 21)->update(['state' => 'waived']);
        DB::table('talent_interview_interviewers')->where('interview_id', $id)->where('user_id', 24)->update(['state' => 'removed']);
        DB::table('tbluser')->where('id', 27)->update(['status' => 0]);
        DB::table('tbluser')->where('id', 30)->update(['deleted_at' => now()]);

        $out = $this->sweep();

        $this->assertSame([12], $this->reminded(), 'only the one person who still owes a scorecard');
        $this->assertStringContainsString('1 owe a scorecard', $out);
        $this->assertSame([[0, null], [0, null], [0, null], [0, null], [0, null], [0, null]], array_map(fn (int $u) => $this->counters($id, $u), [15, 18, 21, 24, 27, 30]));
    }

    public function test_a_cancelled_interview_asks_for_nothing_and_a_draft_is_not_a_submission(): void
    {
        $cancelled = $this->ended([12]);
        DB::table('talent_interview_schedules')->where('id', $cancelled)->update(['status' => 'Cancelled']);
        $drafted = $this->ended([15]);
        DB::table('talent_evaluation_form')->insert(['candidate_id' => $this->application, 'interview_id' => $drafted, 'participant_id' => $this->ivRow($drafted, 15)->id, 'status' => 'draft', 'submitted_at' => null, 'sub_institute_id' => self::ORG, 'evaluation_criteria' => '[]']);
        $coming = $this->ended([18], -2.0);   // ends in two hours

        $this->sweep();

        $this->assertSame([15], $this->reminded(), 'a draft does not stop the reminders; a cancelled interview and one that has not ended asks nobody');
    }

    public function test_the_moment_a_scorecard_is_submitted_the_reminders_stop(): void
    {
        $id = $this->ended([12]);
        $this->sweep();
        $this->assertSame([12], $this->reminded());

        $this->nwSubmit($this->ivRow($id, 12)->id, $id, $this->application);
        $this->ivFreezeClock('2027-03-11 12:00:00');
        $this->sweep();

        $this->assertSame([12], $this->reminded(), 'the 24-hour reminder is not sent: the scorecard is in');
    }

    // ── one definition, no settling, nothing written twice ──────────────────────────────────────────────────────────────────────────

    public function test_two_runs_in_one_quarter_hour_send_once(): void
    {
        $id = $this->ended([12, 15]);

        $this->sweep();
        $this->ivFreezeClock('2027-03-10 12:14:00');
        $this->sweep();
        $this->sweep();

        $this->assertSame([12, 15], $this->reminded());
        $this->assertSame([1, '2027-03-10 12:00:00'], $this->counters($id, 12));
    }

    public function test_a_reminder_that_was_written_before_a_crash_is_not_written_again_and_the_counters_catch_up(): void
    {
        $id = $this->ended([12]);
        $row = $this->ivRow($id, 12);
        $schedule = DB::table('talent_interview_schedules')->where('id', $id)->first();

        // the sweep wrote reminder number 1 and died before it moved the counters
        $this->assertSame(InterviewNotices::RECORDED, InterviewNotices::feedbackDue($schedule, $row, self::ORG, 'p' . $row->id . ':auto:1'));
        $this->assertSame([0, null], $this->counters($id, 12));

        $this->sweep();

        $this->assertCount(1, $this->nwEvents(InterviewNotices::DUE_EVENT), 'the person is not told twice');
        $this->assertSame([1, '2027-03-10 12:00:00'], $this->counters($id, 12), 'and the counters caught up');
    }

    public function test_without_the_words_of_the_notice_nothing_is_written_no_counter_moves_and_the_reminder_is_written_once_they_are_installed(): void
    {
        // the database update with the in-app words has not been applied: an event recorded now would be marked delivered by the dispatcher with nothing written, for good
        DB::table('g2g_notification_template')->delete();
        $id = $this->ended([12]);

        $out = $this->sweep();

        $this->assertSame(0, $this->exit, 'a deployment that is not finished is not a failure of the sweep');
        $this->assertSame([], $this->nwEvents()->all(), 'no event');
        $this->assertSame([0, null], $this->counters($id, 12), 'no counter');
        $this->assertStringContainsString('held back 1', $out);

        // the words arrive: the very next sweep writes the reminder, which was not lost
        (require base_path('database/migrations/2027_02_04_140000_add_interview_notice_templates.php'))->up();
        $this->ivFreezeClock('2027-03-10 12:15:00');
        $this->sweep();

        $this->assertSame([12], $this->reminded());
        $this->assertSame([1, '2027-03-10 12:15:00'], $this->counters($id, 12));
        $this->assertSame(1, $this->nwDeliver(InterviewNotices::DUE_EVENT));
        $this->assertSame('Your scorecard is waiting', $this->nwInbox('inapp')->first()->subject);
    }

    public function test_the_sweep_never_settles_an_interview(): void
    {
        $id = $this->ended([12, 15]);
        $this->nwSubmit($this->ivRow($id, 12)->id, $id, $this->application);
        $this->nwSubmit($this->ivRow($id, 15)->id, $id, $this->application);
        $before = (array) DB::table('talent_interview_schedules')->where('id', $id)->first();
        $application = (string) DB::table('talent_job_applications')->where('id', $this->application)->value('status');

        $this->sweep();
        $this->ivFreezeClock('2027-03-20 12:00:00');
        $this->sweep();

        $this->assertSame($before, (array) DB::table('talent_interview_schedules')->where('id', $id)->first(), 'every scorecard is in, and the interview is exactly as it was');
        $this->assertSame($application, (string) DB::table('talent_job_applications')->where('id', $this->application)->value('status'), 'and so is the candidate');
    }

    public function test_a_dry_run_says_what_it_would_do_and_writes_and_sends_nothing(): void
    {
        $id = $this->ended([12, 15]);
        $guest = $this->nwGuest($id);
        $this->nwOpenMail();
        $mail = $this->nwRecordingMail();
        DB::table('talent_interview_interviewers')->where('id', $guest)->update(['access_expires_at' => '2027-01-01 00:00:00']);   // long gone: its access would be cleared
        $this->nwGuest($id, ['access_expires_at' => '2027-04-01 00:00:00']);
        $rowsBefore = DB::table('talent_interview_interviewers')->orderBy('id')->get()->all();

        $out = $this->sweep(['--dry-run' => true]);

        $this->assertSame(0, $this->exit);
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('would remind: interview ' . $id . ', participant ' . $this->ivRow($id, 12)->id . ' (employee), reminder 1', $out);
        $this->assertStringContainsString('would remind: interview ' . $id . ', participant ' . $this->ivRow($id, 15)->id . ' (employee), reminder 1', $out);
        $this->assertStringContainsString('1 would be cleared', $out);
        $this->assertSame([], $this->nwEvents()->all(), 'no event');
        $this->assertSame([], $mail->sent, 'no mail');
        $this->assertEquals($rowsBefore, DB::table('talent_interview_interviewers')->orderBy('id')->get()->all(), 'not one column of one row changed');

        // and the output names numbers, never a person
        foreach (['Person12', 'Interviewer', 'Guest 1', 'guest1', '@', 'SENTINEL'] as $never) {
            $this->assertStringNotContainsString($never, $out);
        }
    }

    public function test_the_limit_caps_one_run_and_the_rest_wait_for_the_next(): void
    {
        $this->ended([12, 15, 18]);

        $out = $this->sweep(['--limit' => '2']);
        $this->assertSame([12, 15], $this->reminded());
        $this->assertStringContainsString('1 over this run\'s limit', $out);

        $this->sweep(['--limit' => '2']);
        $this->assertSame([12, 15, 18], $this->reminded(), 'the next run finishes the job');

        $this->sweep(['--limit' => '0']);
        $this->assertCount(3, $this->nwEvents(InterviewNotices::DUE_EVENT));
    }

    public function test_wrong_options_are_refused_before_anything_is_done(): void
    {
        $this->ended([12]);

        foreach ([['--tenant' => 'abc'], ['--tenant' => '0'], ['--limit' => 'many'], ['--limit' => '9999'], ['--limit' => '-1']] as $options) {
            $this->exit = Artisan::call('talent:interview-sweep', $options);
            $this->assertSame(2, $this->exit, json_encode($options));
        }

        $this->assertSame([], $this->nwEvents()->all());
    }

    public function test_a_host_that_has_not_run_the_migrations_has_nothing_to_do_and_says_so(): void
    {
        DB::statement('DROP TABLE talent_interview_interviewers');

        $out = $this->sweep();

        $this->assertSame(0, $this->exit);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame([], $this->nwEvents()->all());
    }

    public function test_every_organisation_is_swept_with_its_own_people_and_a_named_one_alone(): void
    {
        $mine = $this->ended([12]);
        $app2 = $this->iwApplication($this->iwPosting([], self::OTHER_ORG), [], self::OTHER_ORG);
        $this->iwUser(['id' => 91], self::OTHER_ORG);
        $theirs = $this->ivInterview($app2, [91], [], 3.0, self::OTHER_ORG)->id;

        // naming the organisation touches that organisation only
        $this->sweep(['--tenant' => (string) self::OTHER_ORG]);
        $this->assertSame([91], $this->reminded());
        $this->assertSame([0, null], $this->counters($mine, 12));

        // naming none does them all (what the scheduler does)
        $this->exit = Artisan::call('talent:interview-sweep');
        $this->assertSame([91, 12], $this->reminded(), 'organisation 7 had its reminder already; organisation 6 gets its first');
        $this->assertSame([1, 1], [$this->counters($mine, 12)[0], $this->counters($theirs, 91)[0]]);
    }

    // ── what is in a reminder, and what the person reads ────────────────────────────────────────────────────────────────────────────

    public function test_the_reminder_event_holds_no_candidate_name_address_or_score_and_the_notice_reads_plainly(): void
    {
        $id = $this->ended([12]);
        $this->sweep();

        $event = $this->nwEvents(InterviewNotices::DUE_EVENT)->first();
        $payload = $this->nwPayload($event);

        $this->assertSame([
            'interview_id' => $id, 'application_id' => $this->application, 'job_title' => 'Mathematics Teacher', 'date' => '2027-03-10', 'time' => '14:00', 'date_label' => '10 Mar 2027', 'time_label' => '2:00 pm',
            'participant_id' => $this->ivRow($id, 12)->id, 'late_hours' => 3, 'ended_label' => '3 hours ago', 'reminder_no' => 1,
        ], $payload);
        $this->assertSame('talent.interview_feedback_due:p' . $this->ivRow($id, 12)->id . ':auto:1', $event->idempotency_key);
        $this->assertSame(['interview_schedule', $id, self::ORG], [$event->entity_type, (int) $event->entity_id, (int) $event->sub_institute_id]);

        foreach (['SENTINEL', 'sentinel.candidate', '9000000001', 'Aarav', 'Person12', '@'] as $never) {
            $this->assertStringNotContainsString($never, (string) json_encode($event), $never);
        }

        // delivered through the real dispatcher: one in-app notice, in plain words, with the link to My interviews
        $this->assertSame(1, $this->nwDeliver(InterviewNotices::DUE_EVENT));
        $notice = $this->nwInbox('inapp')->first();
        $this->assertSame(12, (int) $notice->user_id);
        $this->assertSame('Your scorecard is waiting', $notice->subject);
        $this->assertSame("Your scorecard for the interview for Mathematics Teacher on 10 Mar 2027 is waiting. The interview ended 3 hours ago.\n\nOpen My interviews to fill it in.", $notice->body);
        $this->assertSame('/module/talent-management/my-interviews', $notice->action_url);
        $this->assertSame('interview_scorecard_owed', $notice->recipient_reason);
        $this->assertStringNotContainsString('!', $notice->subject . $notice->body);
        $this->assertSame([], $this->nwInbox('email')->all());
    }

    public function test_a_reminder_for_a_person_who_submitted_before_the_delivery_is_dropped_by_the_dispatcher(): void
    {
        $id = $this->ended([12]);
        $this->sweep();
        $this->nwSubmit($this->ivRow($id, 12)->id, $id, $this->application);

        $this->nwDeliver(InterviewNotices::DUE_EVENT);

        $this->assertSame([], $this->nwInbox()->all(), 'ten minutes between the sweep and events:react: the person has submitted, so the notice is not written');
    }

    // ── guests: the mail, and what a closed gate does ───────────────────────────────────────────────────────────────────────────────

    public function test_a_closed_mail_gate_moves_no_counter_and_the_reminder_is_tried_again_next_time_and_never_lost(): void
    {
        $id = $this->ended([12]);
        $guest = $this->nwGuest($id);
        $mail = $this->nwRecordingMail();

        $out = $this->sweep();

        $this->assertSame([12], $this->reminded(), 'the employee does not depend on the mail gate');
        $this->assertSame([], $mail->sent, 'the gate is closed: nothing reaches the mail seam');
        $this->assertSame([0, null], [(int) $this->nwRow($guest)->reminders_sent, $this->nwRow($guest)->last_reminded_at], 'not a counter moved');
        $this->assertStringContainsString('held back 1', $out);

        // it is tried again at every sweep while the gate is closed
        $this->ivFreezeClock('2027-03-10 12:15:00');
        $this->sweep();
        $this->assertSame(0, (int) $this->nwRow($guest)->reminders_sent);

        // the gate opens: the next sweep sends it, once, and the counters move
        $this->nwOpenMail();
        $this->ivFreezeClock('2027-03-10 12:30:00');
        $this->sweep();

        $this->assertCount(1, $mail->sent);
        [$tenant, $to, $subject, $body] = $mail->sent[0];
        $this->assertSame(self::ORG, $tenant);
        $this->assertStringStartsWith('Reminder: your feedback for the interview', $subject);
        $this->assertStringContainsString('IV-TESTGST', $body, 'the details come with it');
        foreach (['SENTINEL', 'Mathematics Teacher', 'sentinel.candidate'] as $never) {
            $this->assertStringNotContainsString($never, $subject . $body, 'never the candidate, a score or the job');
        }
        $this->assertSame([1, '2027-03-10 12:30:00'], [(int) $this->nwRow($guest)->reminders_sent, $this->nwRow($guest)->last_reminded_at]);

        // and not again in the same day
        $this->ivFreezeClock('2027-03-10 12:45:00');
        $this->sweep();
        $this->assertCount(1, $mail->sent);
    }

    public function test_a_mail_server_that_says_no_moves_no_counter_either(): void
    {
        $id = $this->ended([]);
        $guest = $this->nwGuest($id);
        $this->nwOpenMail();
        $mail = $this->nwRecordingMail();
        $mail->refuse = true;

        $out = $this->sweep();

        $this->assertSame([], $mail->sent);
        $this->assertSame([0, null], [(int) $this->nwRow($guest)->reminders_sent, $this->nwRow($guest)->last_reminded_at]);
        $this->assertStringContainsString('held back 1', $out);
        $this->assertSame(0, $this->exit, 'a mail that was not accepted is not a failure of the sweep: it is tried again');

        $mail->refuse = false;
        $this->ivFreezeClock('2027-03-10 12:15:00');
        $this->sweep();
        $this->assertCount(1, $mail->sent);
        $this->assertSame(1, (int) $this->nwRow($guest)->reminders_sent);
    }

    public function test_a_guest_whose_access_has_ended_or_been_switched_off_is_not_mailed_a_link_that_would_not_open(): void
    {
        $id = $this->ended([]);
        $revoked = $this->nwGuest($id, ['access_revoked_at' => '2027-03-09 10:00:00']);
        $expired = $this->nwGuest($id, ['access_expires_at' => '2027-03-09 10:00:00']);
        $cleared = $this->nwGuest($id, ['access_id' => null, 'passcode_nonce' => null]);
        $locked = $this->nwGuest($id, ['locked_until' => '2027-03-10 12:10:00', 'failed_attempts' => 5]);
        $this->nwOpenMail();
        $mail = $this->nwRecordingMail();

        $out = $this->sweep();

        $this->assertCount(1, $mail->sent, 'only the guest whose access still stands, locked or not: the person can ask HR to unlock, and the reminder still has the details');
        $this->assertStringContainsString('3 guests whose access has ended', $out);
        $this->assertSame(1, (int) $this->nwRow($locked)->reminders_sent);

        foreach ([$revoked, $expired, $cleared] as $guest) {
            $this->assertSame([0, null], [(int) $this->nwRow($guest)->reminders_sent, $this->nwRow($guest)->last_reminded_at]);
        }
    }

    // ── old guest access ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_guest_access_is_cleared_thirty_days_after_it_ended_and_nothing_else_on_the_row_changes(): void
    {
        $id = $this->ended([12]);
        $old = $this->nwGuest($id, ['access_expires_at' => '2027-02-08 11:59:00', 'last_opened_at' => '2027-02-01 10:00:00', 'reminders_sent' => 3, 'notified_at' => '2027-02-01 09:00:00', 'updated_at' => '2027-02-01 09:00:00']);
        $nearly = $this->nwGuest($id, ['access_expires_at' => '2027-02-08 12:01:00']);   // 29 days 23 hours 59 minutes ago
        $other = $this->nwGuest($id, ['access_expires_at' => '2027-01-01 00:00:00'], self::OTHER_ORG);
        $before = (array) $this->nwRow($old);

        $out = $this->sweep(['--dry-run' => true]);
        $this->assertStringContainsString('1 would be cleared', $out);
        $this->assertSame($before, (array) $this->nwRow($old), 'a dry run changes nothing');

        $out = $this->sweep();

        $this->assertStringContainsString('1 cleared', $out);
        $after = (array) $this->nwRow($old);
        $this->assertNull($after['access_id']);
        $this->assertNull($after['passcode_nonce']);
        $this->assertSame(array_diff_key($before, ['access_id' => 1, 'passcode_nonce' => 1]), array_diff_key($after, ['access_id' => 1, 'passcode_nonce' => 1]), 'nothing else on the row: name, address, state, expiry, counters, even updated_at');
        $this->assertNotNull($this->nwRow($nearly)->access_id, 'only a few minutes short of thirty days');
        $this->assertNotNull($this->nwRow($other)->access_id, 'another organisation is outside a sweep that names this one');

        // an employee's row has no access to clear, and the second run finds nothing
        $this->assertSame(0, InterviewReminders::clearOldGuestAccess(self::ORG, false));
        $this->exit = Artisan::call('talent:interview-sweep');
        $this->assertNull($this->nwRow($other)->access_id, 'no organisation named: every organisation is cleared');
    }
}
