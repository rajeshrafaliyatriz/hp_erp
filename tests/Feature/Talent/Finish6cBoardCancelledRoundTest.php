<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\candidate\candidateController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * D2 (finish run of 24 Dec 2026, a follow-up of track BE-6): the candidate board names a candidate's stage and next interview after the latest interview ROUND. A round that was cancelled did
 * not take place, so it is neither: the board reads the latest round that is not cancelled, and a candidate whose only interview was cancelled has no stage and no next interview.
 */
class Finish6cBoardCancelledRoundTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    private int $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBulkRecruitingWorld();

        // sqlite has no CONCAT, which the candidate board names people with (MariaDB's behaviour is what the endpoint is written for)
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)));

        Schema::table('talent_job_applications', function ($t) {
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->dateTime('applied_date')->nullable();
        });
        Schema::create('talent_interview_schedules', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('applicant_id')->nullable();
            $t->unsignedInteger('round_no')->nullable();
            $t->string('interview_date')->nullable();
            $t->string('time')->nullable();
            $t->string('rating')->nullable();
            $t->unsignedBigInteger('panel_id')->nullable();
            $t->string('status')->nullable();
        });
        Schema::create('talent_interview_panel', function ($t) {
            $t->bigIncrements('id');
            $t->string('panel_name')->nullable();
        });

        $this->hr = $this->bwPerson('Hema', 19);
    }

    protected function tearDown(): void
    {
        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    private function round(int $application, int $round, string $status, string $date): void
    {
        DB::table('talent_interview_schedules')->insert(['applicant_id' => $application, 'round_no' => $round, 'interview_date' => $date, 'time' => '10:00:00', 'status' => $status]);
    }

    /** The board's row of one application. @return array<string, mixed> */
    private function row(int $application): array
    {
        $request = Request::create('/api/candidate', 'GET', ['type' => 'API', 'token' => $this->bwToken($this->hr)]);
        $request->headers->set('Accept', 'application/json');
        $response = app(candidateController::class)->getCandidate($request);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $rows = array_values(array_filter(json_decode($response->getContent(), true)['data'], fn (array $row) => (int) $row['candidate_id'] === $application));
        $this->assertCount(1, $rows, 'one row for the application');

        return $rows[0];
    }

    public function test_a_cancelled_last_round_is_not_the_candidates_stage_or_next_interview(): void
    {
        $application = $this->bwApplication();
        $this->round($application, 1, 'Completed', '2026-12-10');
        $this->round($application, 2, 'Cancelled', '2027-01-20');

        $row = $this->row($application);

        $this->assertSame('Completed', $row['stage'], 'the latest round that took place');
        $this->assertSame('2026-12-10 10:00:00', $row['next_interview']);
    }

    public function test_a_candidate_whose_only_interview_was_cancelled_has_no_stage_and_no_next_interview(): void
    {
        $application = $this->bwApplication();
        $this->round($application, 1, 'Cancelled', '2027-01-20');

        $row = $this->row($application);

        $this->assertNull($row['stage']);
        $this->assertSame(' ', $row['next_interview'], 'nothing but the separator that sqlite\'s CONCAT stand-in makes of two NULLs (MariaDB answers NULL)');
    }

    public function test_a_live_last_round_still_wins_as_before(): void
    {
        $application = $this->bwApplication();
        $this->round($application, 1, 'Completed', '2026-12-10');
        $this->round($application, 2, 'Scheduled', '2027-01-20');

        $row = $this->row($application);

        $this->assertSame('Scheduled', $row['stage']);
        $this->assertSame('2027-01-20 10:00:00', $row['next_interview']);
    }

    public function test_a_cancelled_round_in_the_middle_does_not_hide_the_later_one(): void
    {
        $application = $this->bwApplication();
        $this->round($application, 1, 'Cancelled', '2026-12-10');
        $this->round($application, 2, 'Scheduled', '2027-01-20');

        $this->assertSame('Scheduled', $this->row($application)['stage']);
    }
}
