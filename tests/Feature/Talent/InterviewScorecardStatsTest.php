<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\InterviewScorecardStats;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsInterviewWorld;
use Tests\TestCase;

/**
 * THE COUNTS THE HR PACK SHOULD SHOW (Talent interviewer programme, wave 2, slice S4): scorecards that are IN, per interview, by the one definition (an author, submitted, not deleted); a draft,
 * a hiring decision row and an old row with no author are not scorecards. Nothing calls this class yet (CandidatePack is slice S3's file in this wave); the lead wires the two call sites it names.
 */
class InterviewScorecardStatsTest extends TestCase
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

    /** @param  array<string, mixed>  $over */
    private function card(int $interviewId, ?int $participantId, array $over = []): void
    {
        DB::table('talent_evaluation_form')->insert($over + [
            'candidate_id' => $this->appId, 'interview_id' => $interviewId, 'participant_id' => $participantId, 'sub_institute_id' => self::ORG, 'status' => 'submitted',
            'submitted_at' => '2027-03-10 12:00:00', 'evaluation_criteria' => '[]', 'recommendation' => 'yes',
        ]);
    }

    public function test_only_scorecards_that_are_in_are_counted_and_each_goes_to_its_own_interview(): void
    {
        $first = $this->ivInterview($this->appId, [12, 15], [], 30.0)->id;
        $second = $this->ivInterview($this->appId, [12], [], 3.0)->id;

        $this->card($first, $this->ivRow($first, 12)->id);
        $this->card($first, $this->ivRow($first, 15)->id);
        $this->card($second, $this->ivRow($second, 12)->id);
        $this->card($second, null, ['recommendation' => 'decision:completed']);                      // a hiring decision
        $this->card($first, null);                                                                    // an old row with no author
        $this->card($second, $this->ivRow($second, 12)->id + 100, ['submitted_at' => null, 'status' => 'draft']);   // a draft
        $this->card($first, $this->ivRow($first, 12)->id + 200, ['deleted_at' => '2027-03-01 10:00:00']);           // deleted

        $this->assertSame([$first => 2, $second => 1], InterviewScorecardStats::submittedByInterview($this->appId, self::ORG));
        $this->assertSame(['available' => true, 'count' => 3, 'old' => 1], InterviewScorecardStats::block($this->appId, self::ORG));
        $this->assertSame([], InterviewScorecardStats::submittedByInterview($this->appId + 99, self::ORG));
        $this->assertSame(['available' => true, 'count' => 0, 'old' => 0], InterviewScorecardStats::block($this->appId, self::OTHER_ORG), 'another organisation\'s numbers are its own');
    }

    public function test_a_host_that_cannot_say_keeps_the_old_count_of_every_row(): void
    {
        $first = $this->ivInterview($this->appId, [12], [], 30.0)->id;
        $this->card($first, $this->ivRow($first, 12)->id);
        $this->card($first, null);

        Schema::drop('talent_interview_interviewers');

        $this->assertNull(InterviewScorecardStats::submittedByInterview($this->appId, self::ORG));
        $this->assertSame(['available' => true, 'count' => 2, 'old' => 0], InterviewScorecardStats::block($this->appId, self::ORG));

        Schema::drop('talent_evaluation_form');
        $this->assertSame(['available' => false, 'count' => 0, 'old' => 0], InterviewScorecardStats::block($this->appId, self::ORG));
    }
}
