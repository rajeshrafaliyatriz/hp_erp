<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidatePack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsInterviewWorld;
use Tests\TestCase;

/**
 * THE HR PACK COUNTS THE SCORECARDS THAT ARE IN (Talent interviewer programme, wave 2, 26 Dec 2026).
 *
 * Slice S4 wrote `InterviewScorecardStats` and could not call it (CandidatePack was slice S3's file in that wave); the lead wired the two call sites, `CandidatePack::scorecardsBlock()` and
 * `CandidatePack::feedbackCounts()`. This proves the WIRING through the pack itself: a draft, a hiring-decision row and an old row with no author are not scorecards, and a scorecard belongs to the
 * interview it was written for. A host that has not run the two scorecard migrations keeps the count the pack always had. (The class's own rules are in InterviewScorecardStatsTest.)
 */
class CandidatePackScorecardCountTest extends TestCase
{
    use BuildsInterviewWorld;

    private int $appId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewWorld();
        foreach ([12, 15] as $id) {
            $this->iwUser(['id' => $id]);
        }
        $this->appId = $this->iwApplication($this->iwPosting());
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewWorld();
        parent::tearDown();
    }

    /** The REAL pack: the interview world binds a stand-in into the container for the tests of the brief, and a stand-in would answer for the real class here. */
    private function realPack(): CandidatePack
    {
        return new CandidatePack();
    }

    /** @param  array<string, mixed>  $over */
    private function card(int $interviewId, ?int $participantId, array $over = []): void
    {
        DB::table('talent_evaluation_form')->insert($over + [
            'candidate_id' => $this->appId, 'interview_id' => $interviewId, 'participant_id' => $participantId, 'sub_institute_id' => self::ORG, 'status' => 'submitted',
            'submitted_at' => '2027-03-10 12:00:00', 'evaluation_criteria' => '[]', 'recommendation' => 'yes',
        ]);
    }

    public function test_the_hr_pack_counts_the_scorecards_that_are_in_and_gives_each_to_its_own_interview(): void
    {
        $first = $this->ivInterview($this->appId, [12, 15], [], 30.0)->id;   // ended 30 hours ago: the earlier interview
        $second = $this->ivInterview($this->appId, [12], [], 3.0)->id;        // ended 3 hours ago

        $this->card($first, $this->ivRow($first, 12)->id);
        $this->card($first, $this->ivRow($first, 15)->id);
        $this->card($second, $this->ivRow($second, 12)->id);
        $this->card($second, null, ['recommendation' => 'decision:completed']);                                       // a hiring decision
        $this->card($first, null);                                                                                     // an old row with no author
        $this->card($second, $this->ivRow($second, 12)->id + 100, ['submitted_at' => null, 'status' => 'draft']);     // a draft

        $pack = $this->realPack()->for($this->appId, self::ORG, CandidatePack::HR, null);

        $this->assertSame(['available' => true, 'count' => 3, 'old' => 1], $pack['scorecards']);
        $this->assertSame([2, 1], array_column($pack['interviews'], 'feedback_count'), 'the earlier interview has two scorecards in, the later one has one: each goes to its own interview');

        $interviewer = $this->realPack()->for($this->appId, self::ORG, CandidatePack::INTERVIEWER, 12);
        $this->assertArrayNotHasKey('scorecards', $interviewer, 'an interviewer is never told how many scorecards there are');
        foreach ($interviewer['interviews'] as $row) {
            $this->assertArrayNotHasKey('feedback_count', $row);
        }
    }

    public function test_a_host_that_has_not_run_the_scorecard_migrations_keeps_the_count_of_every_row(): void
    {
        $first = $this->ivInterview($this->appId, [12], [], 30.0)->id;
        $this->card($first, $this->ivRow($first, 12)->id);
        $this->card($first, null);

        Schema::drop('talent_interview_interviewers');

        $pack = $this->realPack()->for($this->appId, self::ORG, CandidatePack::HR, null);

        $this->assertSame(['available' => true, 'count' => 2, 'old' => 0], $pack['scorecards'], 'what the pack has always counted: every feedback row');
    }
}
