<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\InterviewGuestLinks;
use App\Services\Talent\InterviewNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsInterviewNoticeWorld;
use Tests\TestCase;

/**
 * HR'S "REMIND" (Talent interviewer programme, wave 3, slice S6): `POST api/interview-schedules/{id}/participants/{pid}/remind`.
 *
 * HR, an administrator and a recruiter may ask ONE person who still owes a scorecard for it, by hand. An employee gets the in-app notice, a guest gets the reminder e-mail (through InterviewGuestLinks, the
 * one place a guest's mail is built). At most one reminder to the same person every six hours; the hours of the day and the cap of seven do not apply to a person's decision; a person who owes nothing
 * is a plain 422; the answer always says in plain words what happened and never throws.
 *
 * Nothing is sent: the mail seam of InterviewGuestLinks is replaced by a copy that records, the gates stay closed unless a test opens a sentinel organisation's switch.
 */
class InterviewRemindRouteTest extends TestCase
{
    use BuildsInterviewNoticeWorld;

    private int $job;

    private int $application;

    private int $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewNoticeWorld();
        $this->job = $this->iwPosting(['title' => 'Mathematics Teacher']);
        $this->application = $this->iwApplication($this->job, ['first_name' => 'SENTINEL-CANDIDATE', 'email' => 'sentinel.candidate@example.test']);
        $this->hr = $this->ivHr();

        foreach ([12, 15, 18] as $id) {
            $this->iwUser(['id' => $id, 'first_name' => 'Person' . $id, 'last_name' => 'Interviewer']);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewNoticeWorld();
        parent::tearDown();
    }

    /** An interview that ended three hours ago with this panel. @param list<int> $panel */
    private function ended(array $panel = [12]): int
    {
        return $this->ivInterview($this->application, $panel, ['job_id' => $this->job], 3.0)->id;
    }

    private function remind(int $interview, int $participant, ?int $as = null, array $headers = []): TestResponse
    {
        $as ??= $this->hr;

        return $this->withHeaders($headers + $this->iwAs($as))->postJson('/api/interview-schedules/' . $interview . '/participants/' . $participant . '/remind');
    }

    private function recruiter(): int
    {
        $profile = (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Recruiter', 'role_key' => 'recruiter', 'sub_institute_id' => self::ORG]);

        return $this->iwUser(['user_profile_id' => $profile]);
    }

    private function pid(int $interview, int $user): int
    {
        return (int) $this->ivRow($interview, $user)->id;
    }

    // ── who may ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_hr_an_administrator_and_a_recruiter_may_remind_and_an_ordinary_employee_and_a_stranger_may_not(): void
    {
        $one = $this->ended([12]);
        $two = $this->ended([15]);
        $three = $this->ended([18]);

        $this->remind($one, $this->pid($one, 12))->assertOk()->assertJsonPath('data.sent', true);
        $this->remind($two, $this->pid($two, 15), $this->recruiter())->assertOk()->assertJsonPath('data.sent', true);

        $admin = $this->iwUser(['is_admin' => 1]);
        $this->remind($three, $this->pid($three, 18), $admin)->assertOk()->assertJsonPath('data.sent', true);

        // an ordinary employee, even one on this very panel, and a call with no token
        $this->assertSame(403, $this->remind($one, $this->pid($one, 12), 12)->getStatusCode());
        $this->flushHeaders();   // headers set with withHeaders() stay for the rest of the test
        $this->assertSame(401, $this->postJson('/api/interview-schedules/' . $one . '/participants/' . $this->pid($one, 12) . '/remind')->getStatusCode());
        $this->assertCount(3, $this->nwEvents(InterviewNotices::DUE_EVENT));
    }

    // ── an employee ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_employee_gets_the_in_app_notice_the_counters_move_and_one_typed_line_says_who_asked_whom(): void
    {
        $id = $this->ended([12]);
        $pid = $this->pid($id, 12);

        $response = $this->remind($id, $pid);

        $response->assertOk()->assertExactJson(['status' => true, 'message' => 'Reminder sent.', 'data' => ['sent' => true, 'reason' => null, 'code' => 'sent', 'channel' => 'app']]);
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));

        $event = $this->nwEvents(InterviewNotices::DUE_EVENT)->first();
        $this->assertSame($pid, $this->nwPayload($event)['participant_id']);
        $this->assertSame(1, $this->nwPayload($event)['reminder_no']);
        $this->assertStringStartsWith('talent.interview_feedback_due:p' . $pid . ':hr:', (string) $event->idempotency_key);
        $this->assertSame([1, '2027-03-10 12:00:00'], [(int) $this->nwRow($pid)->reminders_sent, $this->nwRow($pid)->last_reminded_at]);

        $line = $this->nwEvents('recruitment.interviewer_reminded')->first();
        $this->assertNotNull($line, 'one typed line');
        $this->assertSame([$this->hr, $id, self::ORG], [(int) $line->actor_id, (int) $line->entity_id, (int) $line->sub_institute_id]);
        $this->assertStringContainsString('"participant_id":' . $pid, (string) $line->payload, 'the participant travels as a fact');
        $this->assertStringContainsString('"kind":"employee"', (string) $line->payload);
        foreach (['SENTINEL', 'Person12', 'sentinel.candidate', '@'] as $never) {
            $this->assertStringNotContainsString($never, (string) $line->payload, 'no name and no address in the line');
        }

        // and the person reads it in the app, from the real dispatcher
        $this->nwDeliver(InterviewNotices::DUE_EVENT);
        $this->assertSame('Your scorecard is waiting', $this->nwInbox('inapp')->first()->subject);
    }

    public function test_the_same_person_is_not_asked_again_inside_six_hours_and_may_be_after(): void
    {
        $id = $this->ended([12]);
        $pid = $this->pid($id, 12);

        $this->remind($id, $pid)->assertOk();

        $again = $this->remind($id, $pid);
        $again->assertStatus(429)->assertExactJson(['status' => false, 'message' => 'A reminder was sent less than 6 hours ago.', 'data' => ['sent' => false, 'reason' => 'A reminder was sent less than 6 hours ago.', 'code' => 'recent', 'channel' => null]]);

        $this->ivFreezeClock('2027-03-10 17:59:00');   // five hours fifty-nine minutes later
        $this->remind($id, $pid)->assertStatus(429);
        $this->assertSame(1, (int) $this->nwRow($pid)->reminders_sent);
        $this->assertCount(1, $this->nwEvents(InterviewNotices::DUE_EVENT));
        $this->assertCount(1, $this->nwEvents('recruitment.interviewer_reminded'), 'a refusal leaves no line');

        $this->ivFreezeClock('2027-03-10 18:00:00');   // six hours later
        $this->remind($id, $pid)->assertOk()->assertJsonPath('data.sent', true);
        $this->assertSame([2, '2027-03-10 18:00:00'], [(int) $this->nwRow($pid)->reminders_sent, $this->nwRow($pid)->last_reminded_at]);
        $this->assertCount(2, $this->nwEvents(InterviewNotices::DUE_EVENT), 'a new reminder, a new notice');
    }

    public function test_the_hand_decides_not_the_hours_of_the_day_or_the_cap_but_it_moves_the_next_automatic_reminder_a_day_on(): void
    {
        $id = $this->ended([12]);
        $pid = $this->pid($id, 12);
        DB::table('talent_interview_interviewers')->where('id', $pid)->update(['reminders_sent' => 7, 'last_reminded_at' => '2027-03-08 12:00:00']);
        $this->ivFreezeClock('2027-03-10 18:00:00');   // 23:30 in India: outside the 08:00-20:00 window, and the cap of seven is reached

        $this->remind($id, $pid)->assertOk()->assertJsonPath('data.sent', true);

        $this->assertSame([8, '2027-03-10 18:00:00'], [(int) $this->nwRow($pid)->reminders_sent, $this->nwRow($pid)->last_reminded_at]);
    }

    public function test_a_manual_reminder_pushes_the_next_automatic_one_a_day_on(): void
    {
        $id = $this->ended([12]);
        $pid = $this->pid($id, 12);

        $this->remind($id, $pid)->assertOk();   // at 17:30 India time

        $this->ivFreezeClock('2027-03-11 11:59:00');
        $this->artisan('talent:interview-sweep', ['--tenant' => (string) self::ORG])->assertExitCode(0);
        $this->assertCount(1, $this->nwEvents(InterviewNotices::DUE_EVENT), 'not yet: the hand-sent one counts');

        $this->ivFreezeClock('2027-03-11 12:00:00');
        $this->artisan('talent:interview-sweep', ['--tenant' => (string) self::ORG])->assertExitCode(0);
        $this->assertCount(2, $this->nwEvents(InterviewNotices::DUE_EVENT));
        $this->assertSame(2, (int) $this->nwRow($pid)->reminders_sent);
    }

    // ── a person who owes nothing ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_who_owes_nothing_is_a_plain_422_with_the_reason_in_words(): void
    {
        $id = $this->ended([12, 15, 18]);
        $coming = $this->ivInterview($this->application, [12], ['job_id' => $this->job], -2.0)->id;
        $cancelled = $this->ended([12]);
        DB::table('talent_interview_schedules')->where('id', $cancelled)->update(['status' => 'Cancelled']);
        $removed = $this->ended([12]);
        $this->nwSubmit($this->pid($id, 12), $id, $this->application);
        DB::table('talent_interview_interviewers')->where('id', $this->pid($id, 15))->update(['state' => 'waived']);
        DB::table('talent_interview_interviewers')->where('id', $this->pid($id, 18))->update(['state' => 'did_not_attend']);
        DB::table('talent_interview_interviewers')->where('id', $this->pid($removed, 12))->update(['state' => 'removed']);

        $cases = [
            [$id, $this->pid($id, 12), 'This person has already submitted a scorecard.'],
            [$id, $this->pid($id, 15), 'This person was excused from giving feedback.'],
            [$id, $this->pid($id, 18), 'This person said they did not attend.'],
            [$removed, $this->pid($removed, 12), 'This person is no longer on the panel.'],
            [$cancelled, $this->pid($cancelled, 12), 'This interview was cancelled, so no scorecard is due.'],
            [$coming, $this->pid($coming, 12), 'This interview has not finished yet, so no scorecard is due.'],
        ];

        foreach ($cases as [$interview, $participant, $message]) {
            $this->remind($interview, $participant)->assertStatus(422)->assertJsonPath('status', false)->assertJsonPath('message', $message)->assertJsonPath('data.sent', false)->assertJsonPath('data.code', 'not_due');
        }

        $this->assertSame([], $this->nwEvents()->where('type', InterviewNotices::DUE_EVENT)->all());
        $this->assertSame(0, (int) DB::table('talent_interview_interviewers')->sum('reminders_sent'), 'not one counter moved');
    }

    public function test_another_organisations_interview_and_a_person_who_is_not_on_this_one_are_a_plain_404(): void
    {
        $id = $this->ended([12]);
        $other = $this->ended([15]);
        $app2 = $this->iwApplication($this->iwPosting([], self::OTHER_ORG), [], self::OTHER_ORG);
        $this->iwUser(['id' => 91], self::OTHER_ORG);
        $foreign = $this->ivInterview($app2, [91], [], 3.0, self::OTHER_ORG)->id;

        $this->remind($foreign, $this->pid($foreign, 91))->assertNotFound();
        $this->remind($id, $this->pid($foreign, 91))->assertNotFound();
        $this->remind($id, $this->pid($other, 15))->assertNotFound();
        $this->remind($id, 987654)->assertNotFound();
        $this->remind(987654, $this->pid($id, 12))->assertNotFound();
        $this->assertSame([], $this->nwEvents(InterviewNotices::DUE_EVENT)->all());

        // a host that has not run the roster migration has nobody to remind
        DB::statement('DROP TABLE talent_interview_interviewers');
        $this->remind($id, 1)->assertNotFound();
    }

    // ── a guest ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_guest_is_mailed_through_the_one_place_a_guests_mail_is_built_and_only_when_it_can_go(): void
    {
        $id = $this->ended([]);
        $guest = $this->nwGuest($id);
        $mail = $this->nwRecordingMail();

        // the e-mail is off for this organisation: nothing is sent, nothing moves, and HR is told what to do instead
        $closed = $this->remind($id, $guest);
        $closed->assertOk()->assertExactJson([
            'status' => true, 'message' => 'E-mail is off for this organisation, so the reminder was not sent. Copy the details instead.',
            'data' => ['sent' => false, 'reason' => 'E-mail is off for this organisation, so the reminder was not sent. Copy the details instead.', 'code' => 'mail_off', 'channel' => 'email'],
        ]);
        $this->assertSame([], $mail->sent);
        $this->assertSame([0, null], [(int) $this->nwRow($guest)->reminders_sent, $this->nwRow($guest)->last_reminded_at]);
        $this->assertSame([], $this->nwEvents('recruitment.interviewer_reminded')->all(), 'nothing happened, so no line');

        // the e-mail is on: one mail, the counters move, one typed line
        $this->nwOpenMail();
        $sent = $this->remind($id, $guest);
        $sent->assertOk()->assertExactJson(['status' => true, 'message' => 'Reminder sent.', 'data' => ['sent' => true, 'reason' => null, 'code' => 'sent', 'channel' => 'email']]);
        $this->assertCount(1, $mail->sent);
        $this->assertStringStartsWith('Reminder: your feedback for the interview', $mail->sent[0][2]);
        $this->assertSame([1, '2027-03-10 12:00:00'], [(int) $this->nwRow($guest)->reminders_sent, $this->nwRow($guest)->last_reminded_at]);
        $line = $this->nwEvents('recruitment.interviewer_reminded')->first();
        $this->assertStringContainsString('"kind":"guest"', (string) $line->payload);

        // the six-hour rule is the same for a guest
        $this->remind($id, $guest)->assertStatus(429);
        $this->assertCount(1, $mail->sent);
    }

    public function test_a_mail_server_that_says_no_and_an_access_that_has_ended_are_told_in_the_guests_own_plain_reasons(): void
    {
        $id = $this->ended([]);
        $guest = $this->nwGuest($id);
        $ended = $this->nwGuest($id, ['access_revoked_at' => '2027-03-09 10:00:00']);
        $this->nwOpenMail();
        $mail = $this->nwRecordingMail();
        $mail->refuse = true;

        $no = $this->remind($id, $guest);
        $no->assertOk()->assertJsonPath('data.sent', false)->assertJsonPath('data.code', 'not_sent')->assertJsonPath('data.reason', 'The mail server did not accept the e-mail. Copy the details and send them yourself.');
        $this->assertSame(0, (int) $this->nwRow($guest)->reminders_sent);

        $revoked = $this->remind($id, $ended);
        $revoked->assertOk()->assertJsonPath('data.sent', false)->assertJsonPath('data.code', 'not_sent');
        $this->assertStringContainsString('Make new details first', (string) $revoked->json('message'));
        $this->assertSame(0, (int) $this->nwRow($ended)->reminders_sent);

        // a refused mail left no mark, so a second try is not "less than six hours ago"
        $mail->refuse = false;
        $this->remind($id, $guest)->assertOk()->assertJsonPath('data.sent', true);
    }

    public function test_a_failure_inside_is_a_plain_503_with_the_same_shape_and_never_an_exception(): void
    {
        $id = $this->ended([]);
        $guest = $this->nwGuest($id);
        $this->app->instance(InterviewGuestLinks::class, new class extends InterviewGuestLinks {
            public function sendAccessMail(object $participant, bool $force = false, string $kind = self::KIND_INVITE): array
            {
                throw new \RuntimeException('something unforeseen');
            }
        });

        $response = $this->remind($id, $guest);

        $response->assertStatus(503)->assertExactJson([
            'status' => false, 'message' => 'The reminder could not be sent. Try again in a few minutes.',
            'data' => ['sent' => false, 'reason' => 'The reminder could not be sent. Try again in a few minutes.', 'code' => 'failed', 'channel' => null],
        ]);
        $this->assertSame(0, (int) $this->nwRow($guest)->reminders_sent);
    }

    public function test_without_the_words_of_the_notice_hr_is_told_nothing_was_written_and_nothing_moves(): void
    {
        DB::table('g2g_notification_template')->delete();
        $id = $this->ended([12]);
        $pid = $this->pid($id, 12);

        $this->remind($id, $pid)->assertOk()->assertJsonPath('data.sent', false)->assertJsonPath('data.code', 'no_template')
            ->assertJsonPath('message', 'The wording of this notice is not installed on this server yet (a database update has not been applied), so nothing was written.');

        $this->assertSame([], $this->nwEvents()->all());
        $this->assertSame([0, null], [(int) $this->nwRow($pid)->reminders_sent, $this->nwRow($pid)->last_reminded_at]);
    }

    public function test_an_employee_reminder_that_cannot_be_saved_is_told_plainly_and_moves_nothing(): void
    {
        $id = $this->ended([12]);
        $pid = $this->pid($id, 12);
        $this->app->bind(\App\Services\Events\EventRecorder::class, fn () => new class extends \App\Services\Events\EventRecorder {
            public function record(...$arguments): int
            {
                throw new \RuntimeException('the event store is down');
            }
        });

        $this->remind($id, $pid)->assertStatus(503)->assertJsonPath('data.code', 'failed')->assertJsonPath('message', 'The reminder could not be saved. Try again in a few minutes.');
        $this->assertSame([0, null], [(int) $this->nwRow($pid)->reminders_sent, $this->nwRow($pid)->last_reminded_at], 'so it can be tried again at once');
    }
}
