<?php

namespace Tests\Support;

use App\Models\talent\talent_interviewschedules;
use App\Services\Talent\CandidatePack;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * The world the interviewer programme's wave 2 (slice S4: the per-interview roster, the one definition of pending feedback, the scorecard, the blind rule, the HR debrief) is tested in.
 *
 * It is S2's world (BuildsMyInterviewsWorld: people of two organisations with real Sanctum tokens, postings, applications, schedules, all on in-memory sqlite) PLUS the feedback table with the
 * types SHOW COLUMNS gave on the live host on 26 Dec 2026, so a test cannot pass on a column the real table does not have:
 *   - `talent_evaluation_form`: `id` int(11) unsigned, `job_id` / `candidate_id` / `panel_id` int(11), the text columns are mediumtext, `status` is the ENUM('draft','submitted','approved','rejected',
 *     'Hired') (so a word outside it, which the old hiring decision wrote, is REFUSED here as strict dev refuses it), `deleted_at`, and the STRAY column literally called `Column 11` that sits on the real
 *     table: a query that selects `*` into a typed model, or depends on the order of the columns, fails here as it would there.
 *   - the two wave 2 migrations are the REAL files, run on top (`ivMigrate()`): so they are exercised by every test, the unique keys are real, and a test that wants a host WITHOUT them builds the
 *     world with `buildInterviewWorld(false)`.
 *
 * TIME. The clock is frozen at NOW (a Wednesday, 12:00 UTC = 17:30 in the organisation's own clock, India when it sets none) for Carbon AND CarbonImmutable, and released in
 * `tearDownInterviewWorld()`. Interviews are written relative to it (`ivEndedHoursAgo`), so no test depends on the hour it runs at.
 */
trait BuildsInterviewWorld
{
    use BuildsMyInterviewsWorld;

    /** 2027-03-10 12:00 UTC is 17:30 in Asia/Kolkata, the same day. */
    protected const NOW = '2027-03-10 12:00:00';

    protected ?StandInInterviewerPack $ivPack = null;

    protected function buildInterviewWorld(bool $migrated = true): void
    {
        $this->ivFreezeClock(self::NOW);
        $this->buildMyInterviewsWorld();

        Schema::create('talent_evaluation_form', function ($t) {
            $t->integerIncrements('id');
            $t->integer('job_id')->nullable();
            $t->integer('candidate_id')->nullable();
            $t->integer('panel_id')->nullable();
            $t->mediumText('evaluation_criteria')->nullable();
            $t->mediumText('recommendation')->nullable();
            $t->mediumText('key_strengths')->nullable();
            $t->mediumText('areas_of_concern')->nullable();
            $t->mediumText('additional_comments')->nullable();
            $t->mediumText('notes')->nullable();
            $t->enum('status', ['draft', 'submitted', 'approved', 'rejected', 'Hired'])->default('draft');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('Column 11')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });

        if ($migrated) {
            $this->ivMigrate();
        }

        $this->ivPack = new StandInInterviewerPack(StandInInterviewerPack::pack(1));
        $this->app->instance(CandidatePack::class, $this->ivPack);
    }

    protected function tearDownInterviewWorld(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    /** Run the two wave 2 migrations (the REAL files). */
    protected function ivMigrate(): void
    {
        foreach (['2027_02_04_110000_create_talent_interview_interviewers', '2027_02_04_120000_add_scorecard_and_meeting_columns'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    protected function ivFreezeClock(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
    }

    /**
     * An interview, saved through the MODEL (so the write-through runs, as it does for every real save). `$panel` is the person numbers. Dates are the organisation's own (India): by default it
     * ended `$endedHoursAgo` hours before NOW, lasted 30 minutes, and its day is today or an earlier day.
     *
     * @param  list<int>  $panel
     * @param  array<string, mixed>  $over
     */
    protected function ivInterview(int $applicationId, array $panel, array $over = [], float $endedHoursAgo = 3.0, int $tenant = self::ORG): talent_interviewschedules
    {
        $endLocal = CarbonImmutable::parse(self::NOW, 'UTC')->setTimezone('Asia/Kolkata')->subMinutes((int) round($endedHoursAgo * 60));
        $startLocal = $endLocal->subMinutes(30);

        $schedule = new talent_interviewschedules();
        $schedule->forceFill($over + [
            'job_id' => null, 'applicant_id' => (string) $applicationId, 'round_no' => 1,
            'interview_date' => $startLocal->toDateString() . ' 00:00:00', 'time' => $startLocal->format('H:i:s'), 'duration' => 30,
            'location' => 'Room 2', 'interviewer_id' => $panel, 'status' => 'Scheduled', 'sub_institute_id' => $tenant,
        ]);
        $schedule->save();

        return $schedule;
    }

    /** The valid body of a scorecard that can be submitted, with the default five criteria. @param  array<string, mixed>  $over @return array<string, mixed> */
    protected function ivCard(array $over = []): array
    {
        return $over + [
            'ratings' => [
                ['key' => 'role_knowledge', 'level' => 4, 'note' => 'Knows the syllabus well'],
                ['key' => 'communication', 'level' => 3],
                ['key' => 'problem_solving', 'level' => null],
            ],
            'recommendation' => 'yes',
            'comments' => 'A clear, structured interview with good examples.',
            'strengths' => 'Plans lessons well',
            'concerns' => 'Little ICT use',
        ];
    }

    protected function ivPut(int $interviewId, int $asUser, array $body = []): TestResponse
    {
        return $this->withHeaders($this->iwAs($asUser))->putJson('/api/me/talent/interviews/' . $interviewId . '/scorecard', $body);
    }

    protected function ivSubmit(int $interviewId, int $asUser, array $body = []): TestResponse
    {
        return $this->withHeaders($this->iwAs($asUser))->postJson('/api/me/talent/interviews/' . $interviewId . '/scorecard/submit', $body);
    }

    protected function ivAttendance(int $interviewId, int $asUser, array $body = []): TestResponse
    {
        return $this->withHeaders($this->iwAs($asUser))->postJson('/api/me/talent/interviews/' . $interviewId . '/attendance', $body);
    }

    /** The brief of an interview as an employee reads it. */
    protected function ivBrief(int $interviewId, int $asUser): TestResponse
    {
        return $this->iwGet('/' . $interviewId, $asUser);
    }

    /** An HR person (the `hr_manager` profile) with a token. */
    protected function ivHr(int $tenant = self::ORG, array $over = []): int
    {
        $profile = (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => 'HR Manager', 'role_key' => 'hr_manager', 'sub_institute_id' => $tenant]);

        return $this->iwUser($over + ['user_profile_id' => $profile], $tenant);
    }

    /** The participant row (any state) of an employee on an interview. */
    protected function ivRow(int $interviewId, int $userId): ?object
    {
        return DB::table('talent_interview_interviewers')->where('interview_id', $interviewId)->where('user_id', $userId)->first() ?: null;
    }

    /** The scorecard row of a participant, every column. */
    protected function ivCardRow(int $participantId): ?object
    {
        return DB::table('talent_evaluation_form')->where('participant_id', $participantId)->first() ?: null;
    }
}
