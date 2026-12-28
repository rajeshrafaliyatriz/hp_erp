<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\InterviewScorecardService;
use App\Services\Talent\ScorecardCriteria;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsInterviewWorld;
use Tests\Support\StandInInterviewerPack;
use Tests\TestCase;

/**
 * THE SCORECARD (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4): one per interviewer per interview, with an author, drafted, submitted, amended for 24 hours, locked, sent back.
 *
 * Everything goes through the real routes of the employee door (`api/me/talent/interviews/{id}/scorecard...`) with real tokens, the real service and the real feedback table (the live column
 * types, the stray `Column 11`, the status ENUM, the two wave 2 migrations run), on a clock frozen at 2027-03-10 12:00 UTC.
 */
class InterviewScorecardTest extends TestCase
{
    use BuildsInterviewWorld;

    private int $job;

    private int $appId;

    private int $interview;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewWorld();
        $this->iwUser(['id' => 12, 'first_name' => 'Meera', 'last_name' => 'Shah']);
        $this->iwUser(['id' => 15, 'first_name' => 'Dev', 'last_name' => 'Patel']);
        $this->job = $this->iwPosting();
        $this->appId = $this->iwApplication($this->job);
        $this->ivPack->use(StandInInterviewerPack::pack($this->appId));
        $this->interview = $this->ivInterview($this->appId, [12, 15])->id;
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewWorld();
        parent::tearDown();
    }

    private function mine(int $user = 12): object
    {
        return $this->ivRow($this->interview, $user);
    }

    private function cardCount(): int
    {
        return DB::table('talent_evaluation_form')->count();
    }

    public function test_the_form_is_the_default_five_in_the_organisations_five_words_and_the_four_recommendations(): void
    {
        $form = $this->ivBrief($this->interview, 12)->assertOk()->json('data.my_scorecard');

        $this->assertTrue($form['available']);
        $this->assertSame('none', $form['status']);
        $this->assertSame(['role_knowledge', 'problem_solving', 'communication', 'ownership', 'team_fit'], array_column($form['criteria'], 'key'));
        $this->assertSame(['Role knowledge', 'Problem solving', 'Communication', 'Ownership and attitude', 'Team and values fit'], array_column($form['criteria'], 'name'));
        $this->assertSame([null, null, null, null, null], array_column($form['criteria'], 'level'));
        $this->assertSame(['Awareness', 'Working Knowledge', 'Applied Expertise', 'Advanced Practice', 'Strategic Leadership'], array_column($form['scale'], 'word'));
        $this->assertSame(['strong_no', 'no', 'yes', 'strong_yes'], array_column($form['recommendations'], 'value'));
        $this->assertSame(['Strong no', 'No', 'Yes', 'Strong yes'], array_column($form['recommendations'], 'label'));
        $this->assertSame(10, $form['min_comment']);
        $this->assertFalse($form['locked']);
        $this->assertSame(0, $this->cardCount(), 'looking at the form writes nothing');
    }

    public function test_the_criteria_come_from_the_packs_competencies_the_biggest_gap_first_then_mandatory_at_most_five(): void
    {
        $competency = fn (int $id, string $name, ?int $required, ?int $level, bool $mandatory) => ['competency_id' => $id, 'name' => $name, 'required_level' => $required, 'level' => $level, 'gap' => ($required === null || $level === null) ? null : max(0, $required - $level), 'mandatory' => $mandatory];
        $this->ivPack->use(StandInInterviewerPack::pack($this->appId, [
            $competency(1, 'Alpha', 3, 3, false),   // met
            $competency(2, 'Bravo', 4, 1, false),   // gap 3
            $competency(3, 'Charlie', 3, 2, true),  // gap 1, mandatory
            $competency(4, 'Delta', 3, 2, false),   // gap 1
            $competency(5, 'Echo', 5, 5, true),     // met, mandatory
            $competency(6, 'Foxtrot', 2, null, false),
            $competency(7, 'Golf', 4, 4, false),
        ]));

        $form = $this->ivBrief($this->interview, 12)->json('data.my_scorecard');

        $this->assertSame(['c2', 'c3', 'c4', 'c5', 'c7'], array_column($form['criteria'], 'key'), 'below the requirement first (the biggest gap), then mandatory, then the higher requirement, at most five');
        $this->assertSame(['Bravo', 'Charlie', 'Delta', 'Echo', 'Golf'], array_column($form['criteria'], 'name'));
        $this->assertSame([4, 3, 3, 5, 4], array_column($form['criteria'], 'required_level'));
        $this->assertSame(ScorecardCriteria::MAX, count($form['criteria']));
    }

    public function test_one_competency_measured_by_two_tests_is_one_criterion_and_the_worse_gap_counts(): void
    {
        $rounds = [
            ['competencies' => [['competency_id' => 9, 'name' => 'Planning', 'required_level' => 4, 'level' => 3, 'gap' => 1, 'mandatory' => false]]],
            ['competencies' => [['competency_id' => 9, 'name' => 'Planning', 'required_level' => 4, 'level' => 1, 'gap' => 3, 'mandatory' => false], ['competency_id' => 8, 'name' => 'Ethics', 'required_level' => 3, 'level' => 1, 'gap' => 2, 'mandatory' => false]]],
        ];

        $this->assertSame(['c9', 'c8'], array_column(ScorecardCriteria::fromCompetencies($rounds), 'key'));
        $this->assertSame([], ScorecardCriteria::fromCompetencies([['competencies' => []]]));
        $this->assertCount(5, ScorecardCriteria::defaults());
    }

    public function test_a_draft_is_one_row_with_an_author_and_an_interview_and_it_keeps_the_criteria_it_started_with(): void
    {
        $response = $this->ivPut($this->interview, 12, ['ratings' => [['key' => 'communication', 'level' => 3]], 'comments' => 'Starting notes'])->assertOk();

        $this->assertTrue($response->json('status'));
        $this->assertSame('draft', $response->json('data.scorecard.status'));
        $row = $this->ivCardRow($this->mine()->id);
        $this->assertSame([$this->interview, $this->mine()->id, $this->appId, 'draft', null, null], [(int) $row->interview_id, (int) $row->participant_id, (int) $row->candidate_id, $row->status, $row->submitted_at, $row->edited_at]);
        $this->assertNull($row->entered_by, 'the author wrote it');
        $this->assertSame(self::ORG, (int) $row->sub_institute_id);
        $this->assertSame(['role_knowledge', 'problem_solving', 'communication', 'ownership', 'team_fit'], array_column(json_decode($row->evaluation_criteria, true), 'key'));

        // autosave: the same row, the other fields untouched
        $this->ivPut($this->interview, 12, ['ratings' => [['key' => 'role_knowledge', 'level' => 5, 'note' => 'Strong']], 'recommendation' => 'strong_yes'])->assertOk();
        $this->assertSame(1, $this->cardCount());
        $saved = json_decode($this->ivCardRow($this->mine()->id)->evaluation_criteria, true);
        $this->assertSame([5, null, 3], [$saved[0]['level'], $saved[1]['level'], $saved[2]['level']], 'a rating that was not sent keeps what was saved');
        $this->assertSame('Strong', $saved[0]['note']);
        $this->assertSame('Starting notes', $this->ivCardRow($this->mine()->id)->additional_comments);
        $this->assertSame('strong_yes', $this->ivCardRow($this->mine()->id)->recommendation);

        // the role's map changes under a half-written scorecard: the snapshot does not
        $this->ivPack->use(StandInInterviewerPack::pack($this->appId, [['competency_id' => 3, 'name' => 'Brand new', 'required_level' => 4, 'level' => 1, 'gap' => 3, 'mandatory' => true]]));
        $this->assertSame(['role_knowledge', 'problem_solving', 'communication', 'ownership', 'team_fit'], array_column($this->ivBrief($this->interview, 12)->json('data.my_scorecard.criteria'), 'key'));
        $this->assertSame(['c3'], array_column($this->ivBrief($this->interview, 15)->json('data.my_scorecard.criteria'), 'key'), 'a person who has not started gets the proposal as it is today');
    }

    public function test_the_name_and_the_requirement_of_a_criterion_never_come_from_the_request(): void
    {
        $this->ivPut($this->interview, 12, ['ratings' => [['key' => 'communication', 'level' => 2, 'name' => 'HIJACKED', 'required_level' => 1], ['key' => 'not_a_criterion', 'level' => 5]]])->assertOk();

        $saved = json_decode($this->ivCardRow($this->mine()->id)->evaluation_criteria, true);
        $this->assertSame('Communication', $saved[2]['name']);
        $this->assertNull($saved[2]['required_level']);
        $this->assertCount(5, $saved);
        $this->assertStringNotContainsString('not_a_criterion', $this->ivCardRow($this->mine()->id)->evaluation_criteria);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badSubmissions(): array
    {
        $good = ['ratings' => [['key' => 'role_knowledge', 'level' => 4]], 'recommendation' => 'yes', 'comments' => 'A clear and structured interview.'];

        return [
            'no criterion rated' => [['ratings' => [['key' => 'role_knowledge', 'level' => null]]] + $good, 'Rate at least one criterion before you submit.'],
            'no ratings at all' => [['ratings' => []] + $good, 'Rate at least one criterion before you submit.'],
            'no overall recommendation' => [['recommendation' => null] + $good, 'Choose your overall recommendation before you submit.'],
            'a comment of nine characters' => [['comments' => '123456789'] + $good, 'Write a comment of at least 10 characters before you submit.'],
            'a comment of spaces' => [['comments' => '            '] + $good, 'Write a comment of at least 10 characters before you submit.'],
            'a level of 6' => [['ratings' => [['key' => 'role_knowledge', 'level' => 6]]] + $good, 'A rating must be a level from 1 to 5, or left as Not assessed.'],
            'a level of 0' => [['ratings' => [['key' => 'role_knowledge', 'level' => 0]]] + $good, 'A rating must be a level from 1 to 5, or left as Not assessed.'],
            'a level that is a word' => [['ratings' => [['key' => 'role_knowledge', 'level' => 'high']]] + $good, 'A rating must be a level from 1 to 5, or left as Not assessed.'],
            'a level of 2.5' => [['ratings' => [['key' => 'role_knowledge', 'level' => 2.5]]] + $good, 'A rating must be a level from 1 to 5, or left as Not assessed.'],
            'a note of 301 characters' => [['ratings' => [['key' => 'role_knowledge', 'level' => 3, 'note' => str_repeat('n', 301)]]] + $good, 'A note can be at most 300 characters.'],
            'an old recommendation word' => [['recommendation' => 'hire'] + $good, 'Choose one of: Strong no, No, Yes, Strong yes.'],
            'a comment of 4001 characters' => [['comments' => str_repeat('c', 4001)] + $good, 'A text can be at most 4000 characters.'],
        ];
    }

    /** @dataProvider badSubmissions */
    #[\PHPUnit\Framework\Attributes\DataProvider('badSubmissions')]
    public function test_a_submission_that_is_not_complete_or_not_valid_is_refused_in_plain_words_and_writes_nothing(array $body, string $sentence): void
    {
        $response = $this->ivSubmit($this->interview, 12, $body);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertFalse($response->json('status'));
        $this->assertSame($sentence, $response->json('message'));
        $this->assertSame(0, $this->cardCount());
    }

    public function test_a_draft_needs_nothing_and_an_empty_draft_is_allowed(): void
    {
        $this->ivPut($this->interview, 12, [])->assertOk();
        $this->assertSame(1, $this->cardCount());
        $this->assertNull($this->ivCardRow($this->mine()->id)->submitted_at);
    }

    public function test_a_submission_sets_the_truth_and_a_double_press_is_one_scorecard(): void
    {
        $first = $this->ivSubmit($this->interview, 12, $this->ivCard())->assertOk();

        $this->assertSame('Scorecard submitted.', $first->json('message'));
        $row = $this->ivCardRow($this->mine()->id);
        $this->assertSame(['submitted', '2027-03-10 12:00:00', null], [$row->status, (string) $row->submitted_at, $row->edited_at]);
        $this->assertSame('yes', $row->recommendation);
        $this->assertSame('A clear, structured interview with good examples.', $row->additional_comments);
        $this->assertSame([4, null, 3, null, null], array_column(json_decode($row->evaluation_criteria, true), 'level'), 'role knowledge 4, problem solving not assessed, communication 3');

        $this->ivFreezeClock('2027-03-10 12:05:00');
        $second = $this->ivSubmit($this->interview, 12, $this->ivCard())->assertOk();

        $this->assertFalse($second->json('data.changed'), 'the same scorecard again changes nothing');
        $this->assertSame(1, $this->cardCount());
        $again = $this->ivCardRow($this->mine()->id);
        $this->assertSame(['2027-03-10 12:00:00', null], [(string) $again->submitted_at, $again->edited_at], 'not "Edited", and the submission time is the first one');
    }

    public function test_the_database_itself_refuses_a_second_scorecard_of_the_same_person(): void
    {
        $this->ivPut($this->interview, 12, $this->ivCard())->assertOk();

        $this->expectException(QueryException::class);
        DB::table('talent_evaluation_form')->insert(['candidate_id' => $this->appId, 'interview_id' => $this->interview, 'participant_id' => $this->mine()->id, 'sub_institute_id' => self::ORG, 'status' => 'draft']);
    }

    public function test_a_first_save_that_loses_the_race_becomes_an_update_of_the_winners_row(): void
    {
        $service = app(InterviewScorecardService::class);
        $schedule = \App\Services\Talent\InterviewRoster::scheduleRow($this->interview, self::ORG);
        $participant = $this->mine();

        // the other request's row appears just after this request looked and found nothing: the insert is refused by the unique key and the save carries on as an update
        $racing = new class($schedule, $participant, $this) extends InterviewScorecardService {
            public function __construct(private object $s, private object $p, private TestCase $case)
            {
                parent::__construct(null);
            }

            public function rowFor(int $participantId, int $tenant): ?object
            {
                static $calls = 0;
                $calls++;

                if ($calls === 1) {
                    return null;   // the first look: nothing there yet
                }

                return parent::rowFor($participantId, $tenant);
            }
        };
        DB::table('talent_evaluation_form')->insert(['candidate_id' => $this->appId, 'interview_id' => $this->interview, 'participant_id' => $participant->id, 'sub_institute_id' => self::ORG, 'status' => 'draft', 'evaluation_criteria' => '[]', 'additional_comments' => 'The winner']);

        $result = $racing->save(self::ORG, $schedule, $participant, ['comments' => 'The loser, saved over the draft'], 12, false);

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(1, $this->cardCount(), 'one row, never two');
        $this->assertSame('The loser, saved over the draft', $this->ivCardRow($participant->id)->additional_comments);
    }

    public function test_of_two_presses_of_submit_that_overlap_only_one_makes_the_submission(): void
    {
        $schedule = \App\Services\Talent\InterviewRoster::scheduleRow($this->interview, self::ORG);
        $participant = $this->mine();
        $this->ivSubmit($this->interview, 12, $this->ivCard())->assertOk();
        $winner = (string) $this->ivCardRow($participant->id)->submitted_at;

        // the slower request looked BEFORE the faster one submitted: its view of the row is a draft
        $stale = new class(null) extends InterviewScorecardService {
            public function rowFor(int $participantId, int $tenant): ?object
            {
                static $calls = 0;
                $row = parent::rowFor($participantId, $tenant);

                return ++$calls === 1 && $row !== null ? (object) (array_merge((array) $row, ['submitted_at' => null, 'status' => 'draft'])) : $row;
            }
        };
        $this->ivFreezeClock('2027-03-10 12:00:30');

        $result = $stale->save(self::ORG, $schedule, $participant, $this->ivCard(), 12, true);

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame('Saved.', $result['message'], 'it did not make a second submission');
        $this->assertFalse($result['changed']);
        $this->assertSame($winner, (string) $this->ivCardRow($participant->id)->submitted_at, 'the first submission time stands');
        $this->assertSame(1, $this->cardCount());
    }

    public function test_the_author_may_amend_for_24_hours_and_the_screen_says_edited_then_it_is_locked(): void
    {
        $this->ivSubmit($this->interview, 12, $this->ivCard())->assertOk();

        $this->ivFreezeClock('2027-03-11 11:00:00');   // 23 hours later
        $form = $this->ivBrief($this->interview, 12)->json('data.my_scorecard');
        $this->assertTrue($form['can_amend']);
        $this->assertFalse($form['locked']);
        $this->assertSame('2027-03-11T12:00:00+00:00', $form['amend_until']);

        $amended = $this->ivPut($this->interview, 12, ['comments' => 'Corrected after a second look at my notes.'])->assertOk();
        $this->assertSame('Scorecard updated.', $amended->json('message'));
        $this->assertTrue($amended->json('data.scorecard.edited'));
        $row = $this->ivCardRow($this->mine()->id);
        $this->assertSame(['2027-03-10 12:00:00', '2027-03-11 11:00:00'], [(string) $row->submitted_at, (string) $row->edited_at]);
        $this->assertSame('submitted', $row->status);

        // an amend is still a submission: it cannot blank what is required
        $this->assertSame(422, $this->ivPut($this->interview, 12, ['comments' => 'short'])->getStatusCode());
        $this->assertSame('Corrected after a second look at my notes.', $this->ivCardRow($this->mine()->id)->additional_comments);

        $this->ivFreezeClock('2027-03-11 12:00:01');   // 24 hours and a second
        $locked = $this->ivPut($this->interview, 12, ['comments' => 'Too late to change this one now.']);
        $this->assertSame(422, $locked->getStatusCode());
        $this->assertStringContainsString('locked', $locked->json('message'));
        $this->assertSame('locked', $locked->json('code'));
        $this->assertSame(422, $this->ivSubmit($this->interview, 12, $this->ivCard())->getStatusCode());
        $this->assertTrue($this->ivBrief($this->interview, 12)->json('data.my_scorecard.locked'));
    }

    public function test_the_amend_window_is_the_policys_and_a_bad_value_never_switches_it_off(): void
    {
        config(['talent_interviews.edit_window_hours' => 2]);
        $this->ivSubmit($this->interview, 12, $this->ivCard())->assertOk();
        $this->ivFreezeClock('2027-03-10 14:01:00');
        $this->assertSame(422, $this->ivPut($this->interview, 12, ['comments' => 'Two hours is all there is.'])->getStatusCode());

        config(['talent_interviews.edit_window_hours' => 0]);   // nonsense: the default (24) applies
        $this->assertSame(24, \App\Services\Talent\InterviewPolicy::editWindowHours());
        config(['talent_interviews.edit_window_hours' => 'forever']);
        $this->assertSame(24, \App\Services\Talent\InterviewPolicy::editWindowHours());
    }

    public function test_the_form_opens_when_the_interview_starts_and_not_for_a_cancelled_one(): void
    {
        $this->ivFreezeClock('2027-03-10 12:00:00');
        $later = $this->ivInterview($this->appId, [12], ['time' => '23:00:00', 'duration' => 30, 'interview_date' => '2027-03-10 00:00:00'])->id;   // 23:00 in India = 17:30 UTC

        $refused = $this->ivPut($later, 12, $this->ivCard());
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame('The scorecard opens when the interview starts.', $refused->json('message'));
        $this->assertSame('not_started', $this->ivBrief($later, 12)->json('data.my_scorecard.reason'));
        $this->assertFalse($this->ivBrief($later, 12)->json('data.my_scorecard.available'));

        $this->ivFreezeClock('2027-03-10 17:30:00');
        $this->assertSame(200, $this->ivPut($later, 12, $this->ivCard())->getStatusCode(), 'at 23:00 in India it opens');

        // an interview with no date has no start
        $undated = $this->ivInterview($this->appId, [12], ['interview_date' => null, 'time' => null])->id;
        $this->assertSame('no_date', $this->ivBrief($undated, 12)->json('data.my_scorecard.reason'));

        // one with no time opens when its day begins
        $dayOnly = $this->ivInterview($this->appId, [12], ['interview_date' => '2027-03-10 00:00:00', 'time' => null])->id;
        $this->assertSame(200, $this->ivPut($dayOnly, 12, [])->getStatusCode());

        DB::table('talent_interview_schedules')->where('id', $this->interview)->update(['status' => 'Cancelled']);
        $cancelled = $this->ivPut($this->interview, 15, $this->ivCard());
        $this->assertSame(422, $cancelled->getStatusCode());
        $this->assertSame('This interview was cancelled, so there is nothing to rate.', $cancelled->json('message'));
    }

    public function test_a_person_who_did_not_attend_or_was_excused_or_taken_off_cannot_file_and_is_told_why(): void
    {
        $this->iwUser(['id' => 18]);
        $this->iwUser(['id' => 19]);
        $interview = $this->ivInterview($this->appId, [12, 15, 18, 19])->id;
        DB::table('talent_interview_interviewers')->where('interview_id', $interview)->where('user_id', 15)->update(['state' => 'did_not_attend']);
        DB::table('talent_interview_interviewers')->where('interview_id', $interview)->where('user_id', 18)->update(['state' => 'waived']);
        DB::table('talent_interview_schedules')->where('id', $interview)->update(['interviewer_id' => json_encode([12, 15, 18])]);   // 19 is taken off by a raw query...
        \App\Services\Talent\InterviewRoster::sync($interview);                                                                         // ...and the roster is told

        $this->assertSame('You said you did not attend this interview. Say that you did attend if you want to give feedback.', $this->ivPut($interview, 15, $this->ivCard())->json('message'));
        $this->assertSame('HR has excused you from giving feedback on this interview. Ask HR if you would still like to.', $this->ivSubmit($interview, 18, $this->ivCard())->json('message'));
        // taken off the list: the interview is not theirs any more, so it is the same 404 as any interview that is not theirs... unless the list still names them (it does not)
        $this->assertSame(404, $this->ivPut($interview, 19, $this->ivCard())->getStatusCode());
        $this->assertSame(0, $this->cardCount());
    }

    public function test_did_not_attend_is_a_state_that_can_be_taken_back_and_is_refused_once_a_scorecard_is_in(): void
    {
        $said = $this->ivAttendance($this->interview, 15, ['attended' => false])->assertOk();
        $this->assertSame('Noted. You will not be asked for a scorecard.', $said->json('message'));
        $this->assertSame('did_not_attend', $this->mine(15)->state);
        $this->assertSame('did_not_attend', $this->ivBrief($this->interview, 15)->json('data.feedback_state'));
        $this->assertFalse($this->ivBrief($this->interview, 15)->json('data.my_scorecard.available'));

        // saying it again is not an error and not a second change
        $this->assertFalse($this->ivAttendance($this->interview, 15)->assertOk()->json('data.changed'));

        $back = $this->ivAttendance($this->interview, 15, ['attended' => true])->assertOk();
        $this->assertTrue($back->json('data.changed'));
        $this->assertSame('active', $this->mine(15)->state);
        $this->assertSame(200, $this->ivSubmit($this->interview, 15, $this->ivCard())->getStatusCode());

        $refused = $this->ivAttendance($this->interview, 15, ['attended' => false]);
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame('You have already submitted a scorecard for this interview, so you cannot say you did not attend.', $refused->json('message'));
        $this->assertSame('active', $this->mine(15)->state);
    }

    public function test_the_same_404_for_an_interview_that_is_not_yours_and_one_that_is_not_there_on_all_three_writes(): void
    {
        $this->iwUser(['id' => 30]);
        $theirs = $this->ivInterview($this->iwApplication($this->job), [30])->id;

        foreach ([
            fn (int $id) => $this->ivPut($id, 12, $this->ivCard()),
            fn (int $id) => $this->ivSubmit($id, 12, $this->ivCard()),
            fn (int $id) => $this->ivAttendance($id, 12),
        ] as $call) {
            $notYours = $call($theirs);
            $missing = $call(987654);

            $this->assertSame(404, $notYours->getStatusCode());
            $this->assertSame($missing->getContent(), $notYours->getContent());
        }

        $this->assertSame(0, $this->cardCount());
        $this->assertNull($this->ivRow($theirs, 12));
        $this->flushHeaders();   // withHeaders() above stays on the client for the rest of the test
        $this->assertSame(401, $this->putJson('/api/me/talent/interviews/' . $this->interview . '/scorecard', $this->ivCard())->getStatusCode(), 'no token, no scorecard');
    }

    public function test_another_organisations_person_cannot_reach_it_either(): void
    {
        $outsider = $this->iwUser(['id' => 60], self::OTHER_ORG);

        $this->assertSame(404, $this->ivPut($this->interview, $outsider, $this->ivCard())->getStatusCode());
        $this->assertSame(0, $this->cardCount());
    }

    public function test_the_old_feedback_rows_are_never_touched_and_the_old_routes_cannot_change_a_scorecard_that_has_an_author(): void
    {
        $legacy = DB::table('talent_evaluation_form')->insertGetId([
            'job_id' => $this->job, 'candidate_id' => $this->appId, 'panel_id' => 1, 'evaluation_criteria' => json_encode([['name' => 'Skills', 'score' => 7]]), 'recommendation' => 'hire', 'status' => 'submitted',
            'sub_institute_id' => self::ORG, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
        $before = (array) DB::table('talent_evaluation_form')->where('id', $legacy)->first();

        $this->ivSubmit($this->interview, 12, $this->ivCard())->assertOk();

        $this->assertSame($before, (array) DB::table('talent_evaluation_form')->where('id', $legacy)->first(), 'the old row is byte for byte what it was');
        $this->assertSame(2, $this->cardCount());

        // the old routes (HR): a row with an author is refused; the old row works as before
        $hr = $this->ivHr();
        $authored = (int) $this->ivCardRow($this->mine()->id)->id;
        $payload = ['job_id' => $this->job, 'candidate_id' => $this->appId, 'panel_id' => 1, 'evaluation_criteria' => [['name' => 'Skills', 'score' => 5]]];

        $put = $this->withHeaders($this->iwAs($hr))->putJson('/api/feedback/' . $authored, $payload);
        $this->assertSame(422, $put->getStatusCode());
        $this->assertStringContainsString('Send back', $put->json('message'));
        $delete = $this->withHeaders($this->iwAs($hr))->deleteJson('/api/feedback/' . $authored);
        $this->assertSame(422, $delete->getStatusCode());
        $this->assertSame('has_author', $delete->json('code'));
        $this->assertNull(DB::table('talent_evaluation_form')->where('id', $authored)->value('deleted_at'));

        $this->assertSame(200, $this->withHeaders($this->iwAs($hr))->putJson('/api/feedback/' . $legacy, $payload + ['recommendation' => 'maybe'])->getStatusCode());
        $this->assertSame(200, $this->withHeaders($this->iwAs($hr))->deleteJson('/api/feedback/' . $legacy)->getStatusCode());
    }

    public function test_a_host_without_the_two_migrations_answers_with_one_plain_sentence_and_the_brief_is_as_in_wave_one(): void
    {
        $this->tearDownInterviewWorld();
        \Illuminate\Support\Facades\Schema::drop('talent_evaluation_form');
        \Illuminate\Support\Facades\Schema::drop('talent_interview_interviewers');

        $put = $this->ivPut($this->interview, 12, $this->ivCard());
        $this->assertSame(409, $put->getStatusCode());
        $this->assertSame('This needs a database update that has not been applied yet.', $put->json('message'));
        $this->assertSame(409, $this->ivSubmit($this->interview, 12, $this->ivCard())->getStatusCode());
        $this->assertSame(409, $this->ivAttendance($this->interview, 12)->getStatusCode());

        $brief = $this->ivBrief($this->interview, 12)->assertOk()->json('data');
        $this->assertSame([null, null, 'not_available_yet'], [$brief['my_scorecard'], $brief['others'], $brief['feedback_state']]);
    }

    public function test_an_hr_person_can_enter_a_scorecard_for_somebody_on_the_panel_and_that_somebody_stays_the_author(): void
    {
        $hr = $this->ivHr();
        $participant = $this->mine(15)->id;

        $saved = $this->withHeaders($this->iwAs($hr))->postJson('/api/evaluation', ['interview_id' => $this->interview, 'participant_id' => $participant, 'status' => 'submitted'] + $this->ivCard());

        $this->assertSame(200, $saved->getStatusCode(), $saved->getContent());
        $row = $this->ivCardRow($participant);
        $this->assertSame([$participant, $hr, 'submitted'], [(int) $row->participant_id, (int) $row->entered_by, $row->status], 'Dev is the author and HR is the typist');
        $this->assertTrue($this->ivBrief($this->interview, 15)->json('data.my_scorecard.entered_by_hr'));

        // an ordinary employee may not enter one for somebody else; a person who is not on the panel gets the one 404
        $this->assertSame(403, $this->withHeaders($this->iwAs(12))->postJson('/api/evaluation', ['interview_id' => $this->interview, 'participant_id' => $participant] + $this->ivCard())->getStatusCode());
        $this->iwUser(['id' => 30]);
        $this->assertSame(404, $this->withHeaders($this->iwAs(30))->postJson('/api/evaluation', ['interview_id' => $this->interview, 'status' => 'draft'] + $this->ivCard())->getStatusCode());
        $this->assertSame(422, $this->withHeaders($this->iwAs(12))->postJson('/api/evaluation', ['interview_id' => $this->interview, 'status' => 'approved'] + $this->ivCard())->getStatusCode());

        // with no participant it is the caller's own, as a draft or a submission
        $own = $this->withHeaders($this->iwAs(12))->postJson('/api/evaluation', ['interview_id' => $this->interview, 'status' => 'submitted', 'additional_comments' => 'Written through the old route by me.', 'evaluation_criteria' => [['key' => 'communication', 'level' => 4]], 'recommendation' => 'no']);
        $this->assertSame(200, $own->getStatusCode(), $own->getContent());
        $this->assertSame('no', $this->ivCardRow($this->mine()->id)->recommendation);
    }
}
