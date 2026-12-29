<?php

namespace Tests\Feature\Talent;

use App\Models\talent\talent_interviewschedules;
use App\Services\Events\EventRecorder;
use App\Services\Talent\InterviewNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Support\BuildsInterviewNoticeWorld;
use Tests\TestCase;

/**
 * THE PANEL IS TOLD (Talent interviewer programme, wave 3, slice S6): an employee gets an in-app notice when they are put on an interview, when it moves, when it is cancelled and when they are
 * taken off it (`talent.interview_panel_notice`, one event per person), written AFTER the response, once, and never able to fail the save or the cancel.
 *
 * Driven the way the application is: schedules are saved through the MODEL (so S4's write-through and this slice's hook run), an interview is cancelled through its real route with a real HR token,
 * and the events are delivered through the REAL dispatcher, resolver, composer and sender into the in-app inbox. Nothing is sent anywhere; the clock is frozen at 2027-03-10 12:00 UTC.
 */
class InterviewPanelNoticeTest extends TestCase
{
    use BuildsInterviewNoticeWorld;

    private int $job;

    private int $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewNoticeWorld();
        $this->job = $this->iwPosting(['title' => 'Mathematics Teacher']);
        $this->application = $this->iwApplication($this->job, ['first_name' => 'SENTINEL-CANDIDATE', 'last_name' => 'SENTINEL-SURNAME', 'email' => 'sentinel.candidate@example.test', 'mobile' => '9000000001', 'expected_salary' => 99999]);

        foreach ([12 => ['Meera', 'Shah'], 15 => ['Dev', 'Patel'], 18 => ['Asha', 'Rao']] as $id => [$first, $last]) {
            $this->iwUser(['id' => $id, 'first_name' => $first, 'last_name' => $last]);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewNoticeWorld();
        parent::tearDown();
    }

    /** An interview that is still to come: it starts at 17:30 India on the 12th and lasts 45 minutes. @param array<string, mixed> $over */
    private function upcoming(array $panel, array $over = []): talent_interviewschedules
    {
        return $this->ivInterview($this->application, $panel, $over + ['job_id' => $this->job, 'interview_date' => '2027-03-12 00:00:00', 'time' => '10:30:00', 'duration' => 45], -50.0);
    }

    /** @return array<int, string> user id => change, for the events written so far */
    private function told(): array
    {
        $out = [];

        foreach ($this->nwEvents(InterviewNotices::PANEL_EVENT) as $event) {
            $payload = $this->nwPayload($event);
            $userId = (int) DB::table('talent_interview_interviewers')->where('id', $payload['participant_id'])->value('user_id');
            $out[$userId] = ($out[$userId] ?? '') . ($out[$userId] ?? '' ? ',' : '') . $payload['change'];
        }

        ksort($out);

        return $out;
    }

    private function moveTo(int $interviewId, array $changes): void
    {
        $model = talent_interviewschedules::findOrFail($interviewId);
        $model->forceFill($changes);
        $model->save();
    }

    // ── put on the interview ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_person_put_on_a_new_interview_is_told_once_after_the_save_and_not_before(): void
    {
        $interview = $this->upcoming([12, 15]);

        $this->assertSame([], $this->nwEvents()->all(), 'nothing is written inside the save: the notice waits for the application to terminate');
        $this->assertSame(1, InterviewNotices::queued());

        InterviewNotices::flush();

        $this->assertSame([12 => 'assigned', 15 => 'assigned'], $this->told());
        $this->assertSame(0, InterviewNotices::queued());

        $events = $this->nwEvents(InterviewNotices::PANEL_EVENT);
        $first = $this->nwPayload($events[0]);
        $this->assertSame(['interview_schedule', $interview->id, self::ORG], [$events[0]->entity_type, (int) $events[0]->entity_id, (int) $events[0]->sub_institute_id]);
        $this->assertSame([
            'interview_id' => $interview->id, 'application_id' => $this->application, 'job_title' => 'Mathematics Teacher', 'date' => '2027-03-12', 'time' => '10:30',
            'date_label' => '12 Mar 2027', 'time_label' => '10:30 am', 'participant_id' => $this->ivRow($interview->id, 12)->id, 'change' => 'assigned',
            'headline' => 'You have been added to an interview',
            'message' => 'You have been added to an interview for Mathematics Teacher on 12 Mar 2027 at 10:30 am. Open My interviews.',
        ], $first);
        $this->assertStringStartsWith('talent.interview_panel_notice:' . $interview->id . ':' . $first['participant_id'] . ':assigned:', (string) $events[0]->idempotency_key);

        // a second flush has nothing to write
        InterviewNotices::flush();
        $this->assertCount(2, $this->nwEvents());
    }

    public function test_saving_the_same_interview_again_tells_nobody_again_and_one_notice_can_never_be_written_twice(): void
    {
        $interview = $this->upcoming([12, 15]);
        InterviewNotices::flush();

        $again = talent_interviewschedules::findOrFail($interview->id);
        $again->save();
        $again->forceFill(['location' => 'Room 2'])->save();   // the same value
        $again->forceFill(['interview_date' => '2027-03-12', 'time' => '10:30', 'duration' => '45'])->save();   // the same moment, written the way a form writes it

        $this->assertSame(0, InterviewNotices::queued(), 'no change of the panel, and a date written in another shape is not a move');
        InterviewNotices::flush();
        $this->assertCount(2, $this->nwEvents(), 'two people, told once each');

        // and the very same notice cannot be written twice (the event store's unique key): a retry is absorbed
        $participant = $this->ivRow($interview->id, 12);
        $this->assertSame(InterviewNotices::RECORDED, InterviewNotices::feedbackDue($interview->toArray() + ['id' => $interview->id], $participant, self::ORG, 'p' . $participant->id . ':auto:1'));
        $this->assertSame(InterviewNotices::DUPLICATE, InterviewNotices::feedbackDue($interview->toArray() + ['id' => $interview->id], $participant, self::ORG, 'p' . $participant->id . ':auto:1'));
        $this->assertCount(1, $this->nwEvents(InterviewNotices::DUE_EVENT));
    }

    public function test_the_same_notice_asked_for_twice_in_the_same_moment_is_written_once_for_each_person(): void
    {
        $interview = $this->upcoming([12, 15]);
        InterviewNotices::flush();
        $row = DB::table('talent_interview_schedules')->where('id', $interview->id)->first();

        // a retry: two requests that both found the interview and both said "cancelled" in the same moment (the key holds the interview, the person, the change, the interview's time and the moment)
        $this->ivFreezeClock('2027-03-10 12:05:00');
        InterviewNotices::cancelled($row, self::ORG, null);
        InterviewNotices::cancelled($row, self::ORG, null);
        $this->assertSame(2, InterviewNotices::queued());
        InterviewNotices::flush();

        $changes = $this->nwEvents(InterviewNotices::PANEL_EVENT)->map(fn ($e) => $this->nwPayload($e)['change'])->all();
        $this->assertSame(['assigned', 'assigned', 'cancelled', 'cancelled'], $changes, 'one "cancelled" for each of the two people, not two');

        // a later cancel of the same interview (a new moment) would be a new notice: the key is not "once for ever"
        $this->ivFreezeClock('2027-03-10 12:06:00');
        InterviewNotices::cancelled($row, self::ORG, null);
        InterviewNotices::flush();
        $this->assertCount(6, $this->nwEvents(InterviewNotices::PANEL_EVENT));
    }

    public function test_an_old_interview_that_gets_its_rows_for_the_first_time_tells_nobody_you_have_been_added(): void
    {
        // an interview from before the roster table: made by a raw insert (no hook), five days ago
        $old = $this->iwInterview($this->application, [12, 15], ['interview_date' => '2027-03-05 00:00:00', 'time' => '10:00:00', 'duration' => 30]);
        $this->assertSame(0, DB::table('talent_interview_interviewers')->where('interview_id', $old)->count());

        $this->moveTo($old, ['location' => 'Room 9']);   // an edit: the roster makes the rows, and an old interview's rows start `waived`
        InterviewNotices::flush();

        $this->assertSame(['waived', 'waived'], DB::table('talent_interview_interviewers')->where('interview_id', $old)->orderBy('id')->pluck('state')->all());
        $this->assertSame([], $this->nwEvents()->all(), 'nobody is told "you have been added" for an interview that is long over');
    }

    public function test_nobody_is_told_about_their_own_click(): void
    {
        $this->upcoming([12, 15], ['created_by' => 12]);
        InterviewNotices::flush();

        $this->assertSame([15 => 'assigned'], $this->told(), 'the person who made the interview and put themselves on it is not told');
    }

    // ── taken off, put back, moved ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_taken_off_is_told_and_one_put_back_is_told_again_while_the_one_who_stayed_is_told_neither(): void
    {
        $interview = $this->upcoming([12, 15]);
        InterviewNotices::flush();

        $this->ivFreezeClock('2027-03-10 12:05:00');
        $this->moveTo($interview->id, ['interviewer_id' => [12]]);
        InterviewNotices::flush();
        $this->assertSame([12 => 'assigned', 15 => 'assigned,removed'], $this->told());

        $this->ivFreezeClock('2027-03-10 12:10:00');
        $this->moveTo($interview->id, ['interviewer_id' => [12, 15]]);
        InterviewNotices::flush();
        $this->assertSame([12 => 'assigned', 15 => 'assigned,removed,assigned'], $this->told(), 'put back on the panel: told again (the notice of a new episode is a new notice)');

        $removed = $this->nwEvents(InterviewNotices::PANEL_EVENT)[2];
        $this->assertSame('You were taken off an interview', $this->nwPayload($removed)['headline']);
        $this->assertSame('You have been taken off the interview for Mathematics Teacher on 12 Mar 2027 at 10:30 am.', $this->nwPayload($removed)['message']);
    }

    public function test_the_people_who_stayed_are_told_when_the_interview_really_moves_and_the_newcomer_is_told_they_were_added_not_that_it_moved(): void
    {
        $interview = $this->upcoming([12, 15]);
        InterviewNotices::flush();

        $this->ivFreezeClock('2027-03-10 12:05:00');
        $this->moveTo($interview->id, ['time' => '15:00:00', 'interviewer_id' => [12, 15, 18]]);
        InterviewNotices::flush();

        $this->assertSame([12 => 'assigned,rescheduled', 15 => 'assigned,rescheduled', 18 => 'assigned'], $this->told());

        $moved = collect($this->nwEvents(InterviewNotices::PANEL_EVENT))->first(fn ($e) => $this->nwPayload($e)['change'] === 'rescheduled');
        $this->assertSame('Your interview for Mathematics Teacher has moved to 12 Mar 2027 at 3:00 pm.', $this->nwPayload($moved)['message']);
        $this->assertSame('An interview has moved', $this->nwPayload($moved)['headline']);
        $this->assertSame('15:00', $this->nwPayload($moved)['time'], 'the notice says the NEW time');
    }

    public function test_a_change_of_the_length_is_a_move_and_a_change_of_the_place_is_not(): void
    {
        $interview = $this->upcoming([12]);
        InterviewNotices::flush();

        $this->ivFreezeClock('2027-03-10 12:05:00');
        $this->moveTo($interview->id, ['location' => 'Room 9', 'additional_notes' => 'Bring the file']);
        $this->assertSame(0, InterviewNotices::queued(), 'the place and a note are not a move');

        $this->moveTo($interview->id, ['duration' => 90]);
        InterviewNotices::flush();
        $this->assertSame([12 => 'assigned,rescheduled'], $this->told(), 'the length changed: the end moved');
    }

    public function test_an_interview_that_moves_there_and_back_and_there_again_tells_each_move(): void
    {
        $interview = $this->upcoming([12]);
        InterviewNotices::flush();

        foreach (['2027-03-10 12:05:00' => '15:00:00', '2027-03-10 12:10:00' => '10:30:00', '2027-03-10 12:15:00' => '15:00:00'] as $clock => $time) {
            $this->ivFreezeClock($clock);
            $this->moveTo($interview->id, ['time' => $time]);
            InterviewNotices::flush();
        }

        $this->assertSame([12 => 'assigned,rescheduled,rescheduled,rescheduled'], $this->told(), 'the third move is to the same time as the first and is still told');
    }

    public function test_an_edit_of_an_interview_that_is_already_cancelled_tells_nobody_and_a_status_changed_to_cancelled_through_the_model_tells_everybody(): void
    {
        $interview = $this->upcoming([12, 15]);
        InterviewNotices::flush();

        $this->ivFreezeClock('2027-03-10 12:05:00');
        $this->moveTo($interview->id, ['status' => 'Cancelled']);
        InterviewNotices::flush();
        $this->assertSame([12 => 'assigned,cancelled', 15 => 'assigned,cancelled'], $this->told());

        $this->ivFreezeClock('2027-03-10 12:10:00');
        $this->moveTo($interview->id, ['time' => '16:00:00', 'interviewer_id' => [12]]);
        InterviewNotices::flush();
        $this->assertCount(4, $this->nwEvents(), 'a cancelled interview is not announced again, moved or edited');
    }

    // ── cancelled through the real route ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_cancelling_through_the_route_tells_the_active_employees_after_the_response_and_leaves_the_answer_alone(): void
    {
        $hr = $this->ivHr();
        $interview = $this->upcoming([12, 15, 18]);
        InterviewNotices::flush();

        // 18 was excused and 15 said they will not be there: neither is told about a cancellation. A guest is never an in-app person.
        DB::table('talent_interview_interviewers')->where('interview_id', $interview->id)->where('user_id', 18)->update(['state' => 'waived']);
        DB::table('talent_interview_interviewers')->where('interview_id', $interview->id)->where('user_id', 15)->update(['state' => 'did_not_attend']);
        $this->nwGuest($interview->id);

        $this->ivFreezeClock('2027-03-10 12:05:00');
        $response = $this->withHeaders($this->iwAs($hr))->postJson('/api/interview-schedules/' . $interview->id . '/cancel', ['reason' => 'The candidate withdrew']);

        $response->assertOk()->assertJsonPath('data.status', 'Cancelled')->assertJsonPath('message', 'Interview cancelled.');
        $this->assertSame('Cancelled', DB::table('talent_interview_schedules')->where('id', $interview->id)->value('status'));
        $this->assertSame([12 => 'assigned,cancelled', 15 => 'assigned', 18 => 'assigned'], $this->told());

        $cancelled = $this->nwEvents(InterviewNotices::PANEL_EVENT)->last();
        $this->assertSame($hr, (int) $cancelled->actor_id, 'who cancelled it is on the event');
        $this->assertSame('Your interview for Mathematics Teacher on 12 Mar 2027 at 10:30 am was cancelled.', $this->nwPayload($cancelled)['message']);
        $this->assertSame('An interview was cancelled', $this->nwPayload($cancelled)['headline']);

        // a second press is refused by the route and tells nobody again
        $this->withHeaders($this->iwAs($hr))->postJson('/api/interview-schedules/' . $interview->id . '/cancel', ['reason' => 'Again'])->assertStatus(422);
        $this->assertCount(4, $this->nwEvents(InterviewNotices::PANEL_EVENT));
        $this->assertCount(1, $this->nwEvents('recruitment.interview_cancelled'), 'the workflow event of the cancel is the one it always was, and is not a notice');
    }

    // ── it can never fail the save or the cancel ────────────────────────────────────────────────────────────────────────────────────

    public function test_a_failing_event_store_is_logged_and_never_changes_the_save_or_the_cancel(): void
    {
        Log::spy();
        $hr = $this->ivHr();
        $this->app->bind(EventRecorder::class, fn () => new class extends EventRecorder {
            public function record(...$arguments): int
            {
                throw new \RuntimeException('the event store is down');
            }
        });

        $interview = $this->upcoming([12, 15]);
        $this->assertGreaterThan(0, $interview->id, 'the schedule was saved');
        InterviewNotices::flush();

        $this->ivFreezeClock('2027-03-10 12:05:00');
        $this->withHeaders($this->iwAs($hr))->postJson('/api/interview-schedules/' . $interview->id . '/cancel', ['reason' => 'The candidate withdrew'])->assertOk()->assertJsonPath('data.status', 'Cancelled');

        $this->assertSame([], $this->nwEvents()->all(), 'nothing was written');
        Log::shouldHaveReceived('warning')->with('interview.notice_not_recorded', Mockery::type('array'))->atLeast()->once();
    }

    public function test_without_the_words_of_the_notice_nothing_is_written_and_the_deployment_problem_is_logged_once_for_the_whole_job(): void
    {
        Log::spy();
        DB::table('g2g_notification_template')->delete();

        $this->upcoming([12, 15]);
        InterviewNotices::flush();

        $this->assertSame([], $this->nwEvents()->all(), 'a notice that nobody could be told is not recorded as if they had been');
        Log::shouldHaveReceived('warning')->with('interview.notice_not_recorded', Mockery::type('array'))->once();
        $this->assertFalse(InterviewNotices::templateReady(InterviewNotices::PANEL_EVENT));

        // an inactive row is no row either
        (require base_path('database/migrations/2027_02_04_140000_add_interview_notice_templates.php'))->up();
        $this->assertTrue(InterviewNotices::templateReady(InterviewNotices::PANEL_EVENT));
        DB::table('g2g_notification_template')->where('event_type', InterviewNotices::PANEL_EVENT)->update(['is_active' => 0]);
        $this->assertFalse(InterviewNotices::templateReady(InterviewNotices::PANEL_EVENT));
        $this->assertTrue(InterviewNotices::templateReady(InterviewNotices::DUE_EVENT), 'the other event keeps its own row');
    }

    public function test_a_failure_while_queueing_is_swallowed_too(): void
    {
        Log::spy();
        $model = new talent_interviewschedules();

        // an object the hook cannot read at all: no id, no organisation
        InterviewNotices::afterSave($model, ['added_users' => [12]]);
        InterviewNotices::afterSave((object) ['id' => 5], ['added_users' => [12]]);
        InterviewNotices::cancelled((object) [], self::ORG, null);
        InterviewNotices::flush();

        $this->assertSame(0, InterviewNotices::queued());
        $this->assertSame([], $this->nwEvents()->all());
    }

    public function test_a_host_without_the_roster_table_or_without_the_event_store_does_nothing_at_all(): void
    {
        // no event store
        DB::statement('DROP TABLE g2g_event');
        $this->upcoming([12]);
        $this->assertSame(0, InterviewNotices::queued());
        InterviewNotices::flush();
        $this->assertFalse(InterviewNotices::ready());

        // no roster table (a host that has not run the migration): the schedule is saved, nobody is told, nothing is thrown
        $this->createEventStoreTable();
        DB::statement('DROP TABLE talent_interview_interviewers');
        $interview = $this->upcoming([12, 15]);
        $this->assertGreaterThan(0, $interview->id);
        $this->assertSame(0, InterviewNotices::queued());
        $this->assertFalse(InterviewNotices::ready());
        $this->assertSame([], $this->nwEvents()->all());
    }

    // ── what is in them, and what it says ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_no_event_carries_a_candidates_name_address_phone_or_salary(): void
    {
        $interview = $this->upcoming([12, 15]);
        InterviewNotices::flush();
        $this->moveTo($interview->id, ['time' => '15:00:00']);
        InterviewNotices::flush();

        $everything = (string) json_encode($this->nwEvents()->all());
        $this->assertStringContainsString('Mathematics Teacher', $everything, 'the vacancy is named');

        foreach (['SENTINEL-CANDIDATE', 'SENTINEL-SURNAME', 'sentinel.candidate', '9000000001', '99999', 'Aarav', 'Shah', 'login'] as $never) {
            $this->assertStringNotContainsString($never, $everything, $never);
        }

        foreach ($this->nwEvents() as $event) {
            $this->assertSame([
                'interview_id', 'application_id', 'job_title', 'date', 'time', 'date_label', 'time_label', 'participant_id', 'change', 'headline', 'message',
            ], array_keys($this->nwPayload($event)), 'the keys, in order: nothing else is added by accident');
        }
    }

    public function test_the_words_of_the_four_notices_are_plain_and_never_shout(): void
    {
        $facts = ['job_title' => 'Accountant', 'date_label' => '9 Apr 2027', 'time_label' => '2:05 pm'];
        $undated = ['job_title' => '', 'date_label' => null, 'time_label' => null];

        $this->assertSame(['headline' => 'You have been added to an interview', 'message' => 'You have been added to an interview for Accountant on 9 Apr 2027 at 2:05 pm. Open My interviews.'], InterviewNotices::words('assigned', $facts));
        $this->assertSame(['headline' => 'An interview has moved', 'message' => 'Your interview for Accountant has moved to 9 Apr 2027 at 2:05 pm.'], InterviewNotices::words('rescheduled', $facts));
        $this->assertSame(['headline' => 'An interview was cancelled', 'message' => 'Your interview for Accountant on 9 Apr 2027 at 2:05 pm was cancelled.'], InterviewNotices::words('cancelled', $facts));
        $this->assertSame(['headline' => 'You were taken off an interview', 'message' => 'You have been taken off the interview for Accountant on 9 Apr 2027 at 2:05 pm.'], InterviewNotices::words('removed', $facts));

        // a day with no clock time, and no day at all: the sentence still reads, and never says "for —"
        $this->assertSame('Your interview for Accountant has moved to 9 Apr 2027.', InterviewNotices::words('rescheduled', ['time_label' => null] + $facts)['message']);
        $this->assertSame('You have been added to an interview for a vacancy (no date is set yet). Open My interviews.', InterviewNotices::words('assigned', $undated)['message']);
        $this->assertSame('Your interview for a vacancy has moved. It has no date yet.', InterviewNotices::words('rescheduled', $undated)['message']);

        foreach (['assigned', 'rescheduled', 'cancelled', 'removed', 'anything-else'] as $change) {
            foreach (InterviewNotices::words($change, $facts) as $text) {
                $this->assertStringNotContainsString('!', $text);
                $this->assertDoesNotMatchRegularExpression('/^[A-Z ]{6,}$/', $text, 'no shouting');
            }
        }

        $this->assertSame('10:30 am', InterviewNotices::clockWords('10:30'));
        $this->assertSame('12:00 pm', InterviewNotices::clockWords('12:00'));
        $this->assertSame('12:05 am', InterviewNotices::clockWords('00:05'));
        $this->assertSame('11:59 pm', InterviewNotices::clockWords('23:59'));
        $this->assertSame(['less than an hour ago', '1 hour ago', '47 hours ago', '2 days ago'], [InterviewNotices::agoWords(0), InterviewNotices::agoWords(1), InterviewNotices::agoWords(47), InterviewNotices::agoWords(50)]);
    }

    public function test_delivered_through_the_real_dispatcher_each_person_gets_one_in_app_notice_with_a_link_to_my_interviews(): void
    {
        $interview = $this->upcoming([12, 15]);
        $this->nwGuest($interview->id);
        InterviewNotices::flush();

        $this->assertSame(2, $this->nwDeliver(InterviewNotices::PANEL_EVENT));

        $inbox = $this->nwInbox('inapp');
        $this->assertSame([12, 15], $inbox->pluck('user_id')->map(fn ($id) => (int) $id)->all(), 'the two employees; the guest has no inbox');
        $this->assertSame([], $this->nwInbox('email')->all(), 'in the app only');

        foreach ($inbox as $row) {
            $this->assertSame('You have been added to an interview', $row->subject);
            $this->assertSame('You have been added to an interview for Mathematics Teacher on 12 Mar 2027 at 10:30 am. Open My interviews.', $row->body);
            $this->assertSame('/module/talent-management/my-interviews', $row->action_url);
            $this->assertSame('interview_panel_member', $row->recipient_reason);
            $this->assertSame(InterviewNotices::PANEL_EVENT, $row->event_type);
        }

        // delivering again writes nothing more
        $this->nwDeliver(InterviewNotices::PANEL_EVENT);
        $this->assertCount(2, $this->nwInbox());
    }

    public function test_a_person_who_was_taken_off_before_the_notice_was_delivered_is_not_told_they_were_added(): void
    {
        $interview = $this->upcoming([12, 15]);
        InterviewNotices::flush();
        $this->moveTo($interview->id, ['interviewer_id' => [12]]);   // 15 is taken off before events:react ran
        InterviewNotices::flush();

        $this->nwDeliver(InterviewNotices::PANEL_EVENT);

        $byUser = $this->nwInbox()->groupBy('user_id')->map(fn ($rows) => $rows->pluck('subject')->all())->all();
        $this->assertSame(['You have been added to an interview'], $byUser[12]);
        $this->assertSame(['You were taken off an interview'], $byUser[15], 'only the notice that is still true reaches them');
    }
}
