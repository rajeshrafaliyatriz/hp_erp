<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\InterviewBrief;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsInterviewWorld;
use Tests\Support\StandInInterviewerPack;
use Tests\TestCase;

/**
 * THE BLIND RULE, ON THE SERVER (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4; plan "Blind rule, server-side"): a person on a panel sees the OTHER interviewers' scorecards only
 * once their OWN is submitted, and until then only a COUNT. A person who did not attend, was excused or was taken off the panel unlocks nothing. HR, the administrator and the recruiter read
 * everything, through a different door; an HR person who is on the panel is as blind as anyone in their own "My interviews".
 *
 * The proof is a SENTINEL: the others' comments carry unique marker strings, and the test looks for them in the raw JSON the server sent, not in a field it expected.
 */
class InterviewBlindRuleTest extends TestCase
{
    use BuildsInterviewWorld;

    private int $job;

    private int $appId;

    private int $interview;

    private int $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewWorld();
        foreach ([[12, 'Meera', 'Shah'], [15, 'Dev', 'Patel'], [18, 'Isha', 'Rao']] as [$id, $first, $last]) {
            $this->iwUser(['id' => $id, 'first_name' => $first, 'last_name' => $last, 'email' => "leak.$id@leak.example.test"]);
        }
        $this->hr = $this->ivHr(self::ORG, ['id' => 20, 'first_name' => 'Hema', 'last_name' => 'Joshi']);
        $this->job = $this->iwPosting();
        $this->appId = $this->iwApplication($this->job);
        $this->ivPack->use(StandInInterviewerPack::pack($this->appId));
        $this->interview = $this->ivInterview($this->appId, [12, 15, 18, $this->hr])->id;
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewWorld();
        parent::tearDown();
    }

    private function submitAs(int $user, string $comment, string $recommendation = 'yes'): void
    {
        $this->ivSubmit($this->interview, $user, $this->ivCard(['comments' => $comment, 'recommendation' => $recommendation]))->assertOk();
    }

    /** @return array<string, mixed> */
    private function others(int $user): array
    {
        return $this->ivBrief($this->interview, $user)->assertOk()->json('data.others');
    }

    public function test_before_their_own_is_submitted_a_person_sees_a_count_and_not_one_name_or_word_of_the_others(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');
        $this->submitAs(18, 'SENTINEL-COMMENT-OF-ISHA', 'strong_no');
        $this->ivPut($this->interview, $this->hr, ['comments' => 'SENTINEL-DRAFT-OF-HEMA'])->assertOk();

        $response = $this->ivBrief($this->interview, 12)->assertOk();

        $this->assertSame(['visible' => false, 'submitted' => 2, 'total' => 4], $response->json('data.others'), 'a count: two of four have submitted, the draft is not a submission');
        foreach (['SENTINEL-COMMENT-OF-DEV', 'SENTINEL-COMMENT-OF-ISHA', 'SENTINEL-DRAFT-OF-HEMA', 'strong_no', 'Strong no', 'scorecards', 'Dev Patel', 'Isha Rao', 'Hema Joshi'] as $needle) {
            $this->assertStringNotContainsString($needle, json_encode($response->json('data.others')), $needle);
        }
        // the panel's names are in the brief (the facts of the interview) but no scorecard text is anywhere in it
        foreach (['SENTINEL-COMMENT-OF-DEV', 'SENTINEL-COMMENT-OF-ISHA', 'SENTINEL-DRAFT-OF-HEMA'] as $needle) {
            $this->assertStringNotContainsString($needle, $response->getContent(), $needle);
        }
        $this->assertSame('pending', $response->json('data.feedback_state'));
    }

    public function test_once_their_own_is_submitted_they_read_the_others_submitted_scorecards_and_never_a_draft(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');
        $this->submitAs(18, 'SENTINEL-COMMENT-OF-ISHA', 'strong_no');
        $this->ivPut($this->interview, $this->hr, ['comments' => 'SENTINEL-DRAFT-OF-HEMA', 'recommendation' => 'yes'])->assertOk();

        $this->submitAs(12, 'SENTINEL-COMMENT-OF-MEERA');
        $response = $this->ivBrief($this->interview, 12)->assertOk();
        $others = $response->json('data.others');

        $this->assertTrue($others['visible']);
        $this->assertSame([3, 4], [$others['submitted'], $others['total']]);
        $this->assertSame(['Dev Patel', 'Isha Rao'], array_column($others['scorecards'], 'name'));
        $this->assertSame(['yes', 'strong_no'], array_column($others['scorecards'], 'recommendation'));
        $this->assertSame(['Yes', 'Strong no'], array_column($others['scorecards'], 'recommendation_label'));
        $this->assertSame('SENTINEL-COMMENT-OF-DEV', $others['scorecards'][0]['comments']);
        $this->assertSame(['key', 'name', 'level', 'required_level', 'note', 'level_word'], array_keys($others['scorecards'][0]['criteria'][0]));
        $this->assertSame('Advanced Practice', $others['scorecards'][0]['criteria'][0]['level_word'], 'level 4, in the organisation\'s own words');
        $this->assertSame(['name', 'kind', 'status', 'recommendation', 'recommendation_label', 'criteria', 'comments', 'strengths', 'concerns', 'submitted_at', 'edited', 'edited_at'], array_keys($others['scorecards'][0]), 'no participant id, no typist, no e-mail');
        $this->assertStringNotContainsString('SENTINEL-DRAFT-OF-HEMA', $response->getContent(), 'a draft is private to its author');
        $this->assertStringNotContainsString('SENTINEL-COMMENT-OF-MEERA', json_encode($others), 'their own is theirs, not "another interviewer\'s"');
        $this->assertStringNotContainsString('leak.', $response->getContent());
        $this->assertSame('submitted', $response->json('data.feedback_state'));
    }

    public function test_when_hr_sends_a_scorecard_back_its_author_is_blind_again_until_they_submit_again(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');
        $this->submitAs(12, 'SENTINEL-COMMENT-OF-MEERA');
        $this->assertTrue($this->others(12)['visible']);

        $sent = $this->withHeaders($this->iwAs($this->hr))->postJson('/api/interview-schedules/' . $this->interview . '/participants/' . $this->ivRow($this->interview, 12)->id . '/send-back')->assertOk();
        $this->assertSame('Sent back. The interviewer can change it and submit it again.', $sent->json('message'));

        $blind = $this->ivBrief($this->interview, 12)->assertOk();
        $this->assertFalse($blind->json('data.others.visible'));
        $this->assertStringNotContainsString('SENTINEL-COMMENT-OF-DEV', $blind->getContent());
        $this->assertSame('draft', $blind->json('data.my_scorecard.status'), 'what they wrote is theirs and is still there');
        $this->assertSame('pending', $blind->json('data.feedback_state'));

        $this->ivSubmit($this->interview, 12, [])->assertOk();
        $this->assertTrue($this->others(12)['visible']);
    }

    public function test_a_person_who_did_not_attend_was_excused_or_taken_off_unlocks_nothing(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');
        // even with a submitted scorecard in the table (a row written some other way), these states never open the door
        foreach (['did_not_attend', 'waived', 'removed'] as $state) {
            $row = $this->ivRow($this->interview, 12);
            DB::table('talent_interview_interviewers')->where('id', $row->id)->update(['state' => $state]);
            DB::table('talent_evaluation_form')->updateOrInsert(['participant_id' => $row->id], [
                'candidate_id' => $this->appId, 'interview_id' => $this->interview, 'status' => 'submitted', 'submitted_at' => now(), 'sub_institute_id' => self::ORG, 'evaluation_criteria' => '[]', 'additional_comments' => 'x',
            ]);

            $response = $this->ivBrief($this->interview, 12);

            if ($state === 'removed') {
                // taken off the list by hand-editing the row only: the list still names them, so the brief opens, and it still says nothing
                $this->assertFalse($response->json('data.others.visible'), $state);
            } else {
                $this->assertFalse($response->json('data.others.visible'), $state);
            }
            $this->assertStringNotContainsString('SENTINEL-COMMENT-OF-DEV', $response->getContent(), $state);
        }
    }

    public function test_the_count_is_of_the_people_who_are_asked_and_not_of_the_people_who_are_not(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');
        DB::table('talent_interview_interviewers')->where('interview_id', $this->interview)->where('user_id', 18)->update(['state' => 'did_not_attend']);
        DB::table('talent_interview_interviewers')->where('interview_id', $this->interview)->where('user_id', $this->hr)->update(['state' => 'waived']);

        $this->assertSame(['visible' => false, 'submitted' => 1, 'total' => 2], $this->others(12));
    }

    public function test_the_policy_decides_and_an_unknown_word_never_opens_the_door(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');

        config(['talent_interviews.scorecard_visibility' => 'always']);
        $this->assertTrue($this->others(12)['visible'], 'always: nobody is blind');

        config(['talent_interviews.scorecard_visibility' => 'never']);
        $this->submitAs(12, 'SENTINEL-COMMENT-OF-MEERA');
        $never = $this->ivBrief($this->interview, 12)->assertOk();
        $this->assertFalse($never->json('data.others.visible'), 'never: not even after their own');
        $this->assertStringNotContainsString('SENTINEL-COMMENT-OF-DEV', $never->getContent());

        // a person who has NOT submitted theirs (Isha): only the word "always" (however it is written) opens the door; nonsense is the default, which keeps it shut
        foreach (['sometimes', '', 'ALWAYS ', null, 7] as $nonsense) {
            config(['talent_interviews.scorecard_visibility' => $nonsense]);
            $expected = is_string($nonsense) && strtolower(trim($nonsense)) === 'always';
            $this->assertSame($expected, $this->others(18)['visible'], var_export($nonsense, true));
        }
        config(['talent_interviews.scorecard_visibility' => 'sometimes']);
        $this->assertSame('after_own', \App\Services\Talent\InterviewPolicy::scorecardVisibility());
    }

    public function test_an_outside_guest_never_sees_the_others_whatever_they_have_submitted(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');
        $brief = app(InterviewBrief::class);

        $asGuest = $brief->others($this->interview, self::ORG, null, true, true);

        $this->assertSame(['visible' => false, 'submitted' => 1, 'total' => 4], $asGuest);
    }

    public function test_hr_reads_every_scorecard_and_a_draft_only_as_a_fact_and_an_hr_person_on_the_panel_stays_blind_in_their_own_brief(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');
        $this->submitAs(18, 'SENTINEL-COMMENT-OF-ISHA', 'strong_no');
        $this->ivPut($this->interview, 12, ['comments' => 'SENTINEL-DRAFT-OF-MEERA'])->assertOk();

        // the HR person is also on the panel: their OWN brief, the employee door, is blind
        $own = $this->ivBrief($this->interview, $this->hr)->assertOk();
        $this->assertFalse($own->json('data.others.visible'));
        $this->assertStringNotContainsString('SENTINEL-COMMENT-OF-DEV', $own->getContent());
        $this->assertStringNotContainsString('SENTINEL-COMMENT-OF-ISHA', $own->getContent());

        // the HR door shows everything, the same person
        $debrief = $this->withHeaders($this->iwAs($this->hr))->getJson('/api/interview-schedules/' . $this->interview . '/brief')->assertOk();
        $data = $debrief->json('data');

        $this->assertTrue($data['ready']);
        $this->assertSame('hr', $data['candidate_pack']['audience']);
        $this->assertSame(['Meera Shah', 'Dev Patel', 'Isha Rao', 'Hema Joshi'], array_column($data['participants'], 'name'));
        $this->assertSame(['draft', 'submitted', 'submitted', 'none'], array_column($data['participants'], 'scorecard'));
        $this->assertSame(['pending', 'submitted', 'submitted', 'pending'], array_column($data['participants'], 'feedback_state'));
        $this->assertSame(['expected' => 4, 'submitted' => 2, 'pending' => 2, 'overdue' => 0], $data['counts']);
        $this->assertSame(['Dev Patel', 'Isha Rao'], array_column(array_filter($data['scorecards'], fn (array $card): bool => $card['status'] === 'submitted'), 'name'));
        $this->assertStringContainsString('SENTINEL-COMMENT-OF-DEV', $debrief->getContent());
        $this->assertStringContainsString('SENTINEL-COMMENT-OF-ISHA', $debrief->getContent());
        $this->assertStringNotContainsString('SENTINEL-DRAFT-OF-MEERA', $debrief->getContent(), 'a draft is its author\'s: HR sees that one exists, not what it says');
        $draft = array_values(array_filter($data['scorecards'], fn (array $card): bool => $card['status'] === 'draft'))[0];
        $this->assertSame(['name', 'kind', 'status', 'participant_id'], array_keys($draft));
        $this->assertSame(['role_knowledge', 'problem_solving', 'communication', 'ownership', 'team_fit'], array_column($data['criteria'], 'key'), 'the matrix rows: the criteria of the scorecards, in the order first seen');
        $this->assertSame(['Awareness', 'Working Knowledge', 'Applied Expertise', 'Advanced Practice', 'Strategic Leadership'], array_column($data['scale'], 'word'));
        $this->assertSame(['strong_no', 'no', 'yes', 'strong_yes'], array_column($data['recommendations'], 'value'));
    }

    public function test_the_debrief_is_an_hr_route_in_this_organisation_only_and_a_removed_persons_scorecard_stays_with_hr(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');
        $this->submitAs(12, 'SENTINEL-COMMENT-OF-MEERA');
        DB::table('talent_interview_schedules')->where('id', $this->interview)->update(['interviewer_id' => json_encode([12, 18, $this->hr])]);
        \App\Services\Talent\InterviewRoster::sync($this->interview);   // Dev (15) is taken off

        // the panel no longer shows Dev's scorecard, HR still does
        $this->assertStringNotContainsString('SENTINEL-COMMENT-OF-DEV', json_encode($this->others(12)));
        $debrief = $this->withHeaders($this->iwAs($this->hr))->getJson('/api/interview-schedules/' . $this->interview . '/brief')->assertOk();
        $this->assertStringContainsString('SENTINEL-COMMENT-OF-DEV', $debrief->getContent());
        $this->assertSame('removed', collect($debrief->json('data.participants'))->firstWhere('name', 'Dev Patel')['state']);

        // an ordinary employee is refused by the gate, another organisation's HR gets the one not-found
        $this->assertSame(403, $this->withHeaders($this->iwAs(12))->getJson('/api/interview-schedules/' . $this->interview . '/brief')->getStatusCode());
        $strangerHr = $this->ivHr(self::OTHER_ORG);
        $this->assertSame(404, $this->withHeaders($this->iwAs($strangerHr))->getJson('/api/interview-schedules/' . $this->interview . '/brief')->getStatusCode());
        $this->flushHeaders();
        $this->assertSame(401, $this->getJson('/api/interview-schedules/' . $this->interview . '/brief')->getStatusCode());
    }

    public function test_hr_can_excuse_a_person_and_ask_them_again_and_cannot_excuse_somebody_who_has_submitted(): void
    {
        $this->submitAs(15, 'SENTINEL-COMMENT-OF-DEV');
        $asHr = fn (string $action, int $user) => $this->withHeaders($this->iwAs($this->hr))->postJson('/api/interview-schedules/' . $this->interview . '/participants/' . $this->ivRow($this->interview, $user)->id . '/' . $action, ['note' => 'On leave that week']);

        $this->assertSame('Excused. They will not be asked for a scorecard.', $asHr('waive', 18)->assertOk()->json('message'));
        $this->assertSame(['waived', 'On leave that week'], [$this->ivRow($this->interview, 18)->state, $this->ivRow($this->interview, 18)->state_note]);
        $this->assertSame('waived', $this->ivBrief($this->interview, 18)->json('data.feedback_state'));
        $this->assertFalse($asHr('waive', 18)->assertOk()->json('data.changed'), 'again is not an error');

        $this->assertSame('Done. They will be asked for a scorecard again.', $asHr('resolve', 18)->assertOk()->json('message'));
        $this->assertSame('active', $this->ivRow($this->interview, 18)->state);
        $this->assertFalse($asHr('resolve', 18)->assertOk()->json('data.changed'));

        $this->assertSame('This person has already submitted a scorecard.', $asHr('waive', 15)->assertStatus(422)->json('message'));
        $this->assertSame('There is no submitted scorecard to send back.', $asHr('send-back', 18)->assertStatus(422)->json('message'));
        $this->assertSame(404, $this->withHeaders($this->iwAs($this->hr))->postJson('/api/interview-schedules/' . $this->interview . '/participants/987654/waive')->getStatusCode());
        $this->assertSame(403, $this->withHeaders($this->iwAs(12))->postJson('/api/interview-schedules/' . $this->interview . '/participants/' . $this->ivRow($this->interview, 18)->id . '/waive')->getStatusCode());
    }

    public function test_the_decisions_reason_and_who_decided_it_come_after_the_viewers_own_scorecard_and_not_before(): void
    {
        Schema::table('talent_job_applications', function ($t) {
            $t->string('shortlist_verdict', 16)->nullable();
            $t->string('shortlist_source', 8)->nullable();
            $t->unsignedBigInteger('shortlist_by')->nullable();
            $t->dateTime('shortlist_at')->nullable();
            $t->string('shortlist_reason', 500)->nullable();
        });
        DB::table('talent_job_applications')->where('id', $this->appId)->update(['shortlist_verdict' => 'advance', 'shortlist_source' => 'person', 'shortlist_by' => 20, 'shortlist_at' => '2027-03-02 10:00:00', 'shortlist_reason' => 'REASON-OF-THE-DECISION']);
        $this->ivPack->use(StandInInterviewerPack::pack($this->appId, [], ['value' => 'advance', 'label' => 'Move to interview', 'reason' => 'REASON-OF-THE-DECISION']));

        $before = $this->ivBrief($this->interview, 12)->assertOk();
        $this->assertSame(['value' => 'advance', 'label' => 'Move to interview'], $before->json('data.candidate_pack.verdict'));
        foreach (['REASON-OF-THE-DECISION', 'decided_by', 'decided_on'] as $needle) {
            $this->assertStringNotContainsString($needle, $before->getContent(), $needle);
        }

        $this->submitAs(12, 'My own comment on this candidate.');
        $after = $this->ivBrief($this->interview, 12)->assertOk()->json('data.candidate_pack.verdict');
        $this->assertSame(['value' => 'advance', 'label' => 'Move to interview', 'reason' => 'REASON-OF-THE-DECISION', 'decided_by' => 'Hema Joshi', 'decided_on' => '2027-03-02'], $after);

        // the rule decided it: say so, and name nobody
        DB::table('talent_job_applications')->where('id', $this->appId)->update(['shortlist_source' => 'rule', 'shortlist_by' => null]);
        $this->assertSame("The tests' own rule", $this->ivBrief($this->interview, 12)->json('data.candidate_pack.verdict.decided_by'));
    }

    public function test_the_list_says_where_the_person_stands_on_each_interview_and_what_is_late(): void
    {
        $late = $this->ivInterview($this->appId, [12], [], 30.0)->id;   // ended 30 hours ago
        $this->ivInterview($this->appId, [15], [], -5.0);               // somebody else's, still to come
        $done = $this->ivInterview($this->appId, [12], [], 6.0)->id;
        $this->ivSubmit($done, 12, $this->ivCard())->assertOk();

        $list = $this->iwGet('', 12)->assertOk();
        $byId = collect($list->json('data.interviews'))->keyBy('interview_id');

        $this->assertSame(['pending', true, true], [$byId[$late]['feedback_state'], $byId[$late]['feedback_due'], $byId[$late]['overdue']]);
        $this->assertSame(['submitted', false, false], [$byId[$done]['feedback_state'], $byId[$done]['feedback_due'], $byId[$done]['overdue']]);
        $this->assertSame(['pending', true, false], [$byId[$this->interview]['feedback_state'], $byId[$this->interview]['feedback_due'], $byId[$this->interview]['overdue']], 'ended three hours ago: due, not late');
        $this->assertSame(2, $list->json('data.counts.feedback_due'));

        $this->iwAddMyTalentTables();
        $summary = $this->withHeaders($this->iwAs(12))->getJson('/api/me/talent/summary');
        $this->assertSame(2, $summary->json('data.interviews.feedback_due'));
    }
}
