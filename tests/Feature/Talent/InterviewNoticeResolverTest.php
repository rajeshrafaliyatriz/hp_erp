<?php

namespace Tests\Feature\Talent;

use App\Services\Notifications\RecipientResolver;
use App\Services\Talent\InterviewNotices;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsInterviewNoticeWorld;
use Tests\TestCase;

/**
 * WHO IS TOLD (Talent interviewer programme, wave 3, slice S6): RecipientResolver::interviewPanel() for the two events `talent.interview_panel_notice` and `talent.interview_feedback_due`.
 *
 * The person is the EMPLOYEE on the roster row the event's `participant_id` names, on the event's own interview, in the event's own organisation, read AT DELIVERY. Never a guest (a guest has no
 * account and is e-mailed), never somebody who is not a live and ENABLED user (`tbluser.status` is 1 / 0, never the word 'active'), never a person who was excused, said they did not attend or
 * was taken off the panel, except that a person who has just been TAKEN OFF is told exactly that. A scorecard reminder is read again against THE definition of pending feedback, so a person who
 * submitted between the sweep and the delivery is not reminded.
 *
 * The resolver is called with the event shapes InterviewNotices writes; nothing is sent.
 */
class InterviewNoticeResolverTest extends TestCase
{
    use BuildsInterviewNoticeWorld;

    private int $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewNoticeWorld();
        $this->application = $this->iwApplication($this->iwPosting());
        $this->iwUser(['id' => 12, 'first_name' => 'Meera', 'last_name' => 'Shah']);
        $this->iwUser(['id' => 15, 'first_name' => 'Dev', 'last_name' => 'Patel']);
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewNoticeWorld();
        parent::tearDown();
    }

    /** @param array<string, mixed> $payload */
    private function event(string $type, int $interview, array $payload, int $tenant = self::ORG, ?int $actor = null): object
    {
        return (object) ['id' => 1, 'type' => $type, 'sub_institute_id' => $tenant, 'entity_type' => 'interview_schedule', 'entity_id' => $interview, 'actor_id' => $actor, 'payload' => json_encode($payload)];
    }

    /** @return list<int> the people the resolver names */
    private function who(object $event): array
    {
        return array_map(fn (array $r) => (int) $r['user_id'], app(RecipientResolver::class)->forEvent($event));
    }

    private function panel(int $interview, int $participant, string $change, int $tenant = self::ORG): object
    {
        return $this->event(InterviewNotices::PANEL_EVENT, $interview, ['participant_id' => $participant, 'change' => $change], $tenant);
    }

    private function due(int $interview, int $participant, int $tenant = self::ORG): object
    {
        return $this->event(InterviewNotices::DUE_EVENT, $interview, ['participant_id' => $participant], $tenant);
    }

    public function test_an_active_live_enabled_employee_on_the_interview_is_told_assigned_rescheduled_and_cancelled_with_the_reason_why(): void
    {
        $interview = $this->ivInterview($this->application, [12, 15]);
        $row = $this->ivRow($interview->id, 12);

        foreach (['assigned', 'rescheduled', 'cancelled'] as $change) {
            $found = app(RecipientResolver::class)->forEvent($this->panel($interview->id, $row->id, $change));
            $this->assertSame([['user_id' => 12, 'reason' => 'interview_panel_member']], $found, $change);
        }

        $this->assertSame([12], $this->who($this->due($interview->id, $row->id)), 'a scorecard that is owed: the reminder reaches the person');
        $this->assertSame('interview_scorecard_owed', app(RecipientResolver::class)->forEvent($this->due($interview->id, $row->id))[0]['reason']);
    }

    public function test_the_person_comes_from_the_roster_row_and_not_from_the_event_so_a_wrong_pair_names_nobody(): void
    {
        $one = $this->ivInterview($this->application, [12]);
        $two = $this->ivInterview($this->application, [15]);
        $row12 = $this->ivRow($one->id, 12)->id;
        $row15 = $this->ivRow($two->id, 15)->id;

        // the participant of ANOTHER interview, a number that is nobody's, and a missing participant
        $this->assertSame([], $this->who($this->panel($one->id, $row15, 'assigned')));
        $this->assertSame([], $this->who($this->panel($one->id, 987654, 'assigned')));
        $this->assertSame([], $this->who($this->event(InterviewNotices::PANEL_EVENT, $one->id, ['change' => 'assigned'])));
        $this->assertSame([], $this->who($this->panel(987654, $row12, 'assigned')));
        $this->assertSame([12], $this->who($this->panel($one->id, $row12, 'assigned')));

        // a user id written into the payload is not read at all
        $this->assertSame([12], $this->who($this->event(InterviewNotices::PANEL_EVENT, $one->id, ['participant_id' => $row12, 'change' => 'assigned', 'user_id' => 15])));
    }

    public function test_never_a_guest_who_has_no_account(): void
    {
        $interview = $this->ivInterview($this->application, [12]);
        $guest = $this->nwGuest($interview->id);

        foreach (['assigned', 'rescheduled', 'cancelled', 'removed'] as $change) {
            $this->assertSame([], $this->who($this->panel($interview->id, $guest, $change)), "a guest is mailed, never given an in-app notice ({$change})");
        }

        $this->assertSame([], $this->who($this->due($interview->id, $guest)));
    }

    public function test_a_person_who_was_taken_off_is_told_so_and_nothing_else_and_one_who_is_still_on_is_not_told_they_were_removed(): void
    {
        $interview = $this->ivInterview($this->application, [12, 15]);
        $row = $this->ivRow($interview->id, 15);

        $this->assertSame([], $this->who($this->panel($interview->id, $row->id, 'removed')), 'still on the panel: "you were taken off" would be false');

        $interview->interviewer_id = [12];
        $interview->save();

        $this->assertSame('removed', $this->ivRow($interview->id, 15)->state);
        $this->assertSame([15], $this->who($this->panel($interview->id, $row->id, 'removed')), 'taken off: told exactly that');

        foreach (['assigned', 'rescheduled', 'cancelled'] as $change) {
            $this->assertSame([], $this->who($this->panel($interview->id, $row->id, $change)), "a person who is off the panel is not told {$change}");
        }

        $this->assertSame([], $this->who($this->due($interview->id, $row->id)), 'and is never asked for a scorecard');
    }

    public function test_an_excused_person_and_one_who_said_they_did_not_attend_are_told_nothing(): void
    {
        $interview = $this->ivInterview($this->application, [12, 15]);

        foreach ([12 => 'waived', 15 => 'did_not_attend'] as $user => $state) {
            DB::table('talent_interview_interviewers')->where('interview_id', $interview->id)->where('user_id', $user)->update(['state' => $state]);
            $row = $this->ivRow($interview->id, $user);

            foreach (['assigned', 'rescheduled', 'cancelled', 'removed'] as $change) {
                $this->assertSame([], $this->who($this->panel($interview->id, $row->id, $change)), "{$state}: {$change}");
            }

            $this->assertSame([], $this->who($this->due($interview->id, $row->id)), "{$state}: no reminder");
        }
    }

    public function test_a_disabled_or_deleted_user_is_never_told_and_the_status_is_a_number_not_the_word_active(): void
    {
        $interview = $this->ivInterview($this->application, [12, 15]);
        $row12 = $this->ivRow($interview->id, 12)->id;
        $row15 = $this->ivRow($interview->id, 15)->id;

        $this->assertSame([12], $this->who($this->panel($interview->id, $row12, 'assigned')));

        DB::table('tbluser')->where('id', 12)->update(['status' => 0]);
        $this->assertSame([], $this->who($this->panel($interview->id, $row12, 'assigned')), 'a disabled person (status 0)');
        $this->assertSame([], $this->who($this->due($interview->id, $row12)));

        DB::table('tbluser')->where('id', 15)->update(['deleted_at' => now()]);
        $this->assertSame([], $this->who($this->panel($interview->id, $row15, 'cancelled')), 'a deleted person');

        DB::table('tbluser')->where('id', 12)->update(['status' => 1]);
        $this->assertSame([12], $this->who($this->panel($interview->id, $row12, 'assigned')), 'enabled again: told');
    }

    public function test_another_organisations_person_is_never_told_whatever_the_event_says(): void
    {
        $interview = $this->ivInterview($this->application, [12]);
        $row = $this->ivRow($interview->id, 12)->id;

        // an event of organisation 7 that names organisation 6's interview and participant
        $this->assertSame([], $this->who($this->panel($interview->id, $row, 'assigned', self::OTHER_ORG)));
        $this->assertSame([], $this->who($this->due($interview->id, $row, self::OTHER_ORG)));

        // and a roster row whose user belongs to another organisation than the event
        $stranger = $this->iwUser(['id' => 77], self::OTHER_ORG);
        DB::table('talent_interview_interviewers')->where('id', $row)->update(['user_id' => $stranger]);
        $this->assertSame([], $this->who($this->panel($interview->id, $row, 'assigned')), 'the person must belong to the organisation of the event');
    }

    public function test_a_reminder_is_read_again_at_delivery_so_a_person_who_has_submitted_since_is_not_told(): void
    {
        $interview = $this->ivInterview($this->application, [12]);
        $row = $this->ivRow($interview->id, 12)->id;

        $this->assertSame([12], $this->who($this->due($interview->id, $row)));

        $this->nwSubmit($row, $interview->id, $this->application);
        $this->assertSame([], $this->who($this->due($interview->id, $row)), 'the scorecard is in: ONE definition of pending says nothing is owed');

        // the same for an interview that has not ended yet, and a cancelled one
        $coming = $this->ivInterview($this->application, [12], [], -2.0);
        $this->assertSame([], $this->who($this->due($coming->id, $this->ivRow($coming->id, 12)->id)), 'not over yet: nothing is owed');

        $cancelled = $this->ivInterview($this->application, [12]);
        DB::table('talent_interview_schedules')->where('id', $cancelled->id)->update(['status' => 'Cancelled']);
        $this->assertSame([], $this->who($this->due($cancelled->id, $this->ivRow($cancelled->id, 12)->id)), 'cancelled: nothing is owed');
    }

    public function test_an_unknown_change_and_an_event_with_no_interview_name_nobody(): void
    {
        $interview = $this->ivInterview($this->application, [12]);
        $row = $this->ivRow($interview->id, 12)->id;

        $this->assertSame([], $this->who($this->panel($interview->id, $row, 'promoted')));
        $this->assertSame([], $this->who($this->panel($interview->id, $row, '')));
        $this->assertSame([], $this->who((object) ['id' => 1, 'type' => InterviewNotices::PANEL_EVENT, 'sub_institute_id' => self::ORG, 'entity_id' => null, 'actor_id' => null, 'payload' => '{}']));
    }

    public function test_a_host_without_the_roster_table_names_nobody(): void
    {
        DB::statement('DROP TABLE talent_interview_interviewers');

        $this->assertSame([], $this->who($this->panel(1, 1, 'assigned')));
        $this->assertSame([], $this->who($this->due(1, 1)));
    }
}
