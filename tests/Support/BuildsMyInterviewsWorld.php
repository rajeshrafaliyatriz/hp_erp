<?php

namespace Tests\Support;

use App\Domain\MasterSetup\TenantClock;
use App\Models\auth\tbluserModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * The world "My interviews" (App\Http\Controllers\Api\Me\MyTalentInterviewsController, Talent interviewer programme wave 1, 26 Dec 2026) is tested in: interviews, candidates, a role and
 * people of two organisations, with real Sanctum tokens, on in-memory sqlite.
 *
 * Hand-built, with the columns SHOW COLUMNS gave for the real tables (`talent_interview_schedules` before the wave-2 columns `mode`, `meeting_link` and `instructions`, which a test adds
 * with `iwAddWaveTwoColumns()`):
 *   - `talent_interview_schedules`: `applicant_id` is TEXT (it is text on some hosts, a number on others), `interviewer_id` is text, `time` is a time held as text.
 *   - `talent_job_applications` and `talent_job_postings`: the columns the interviewer pack and the list read, with the HR-only ones (e-mail, mobile, expected salary, recruiter, resume address).
 *   - `tbluser`: `status` is 1 / 0 (never a word), `deleted_at` soft-deletes.
 *   - `personal_access_tokens`, `tbluserprofilemaster`: the real Sanctum table, and the roles (a custom role has a NULL `role_key`).
 *
 * The organisation of the people in the test, and a second one whose rows must never be reachable, are ORG and OTHER_ORG. Dates are written relative to the organisation's own today
 * (`iwDay(+3)`), so a test never depends on the day it runs on. The clock is not frozen.
 *
 * The test class sets nothing up itself: `buildMyInterviewsWorld()` in setUp.
 */
trait BuildsMyInterviewsWorld
{
    protected const ORG = 6;

    protected const OTHER_ORG = 7;

    protected function buildMyInterviewsWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->string('title', 255);
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->unsignedBigInteger('recruiter_id')->nullable();
            $t->string('first_name', 100)->nullable();
            $t->string('middle_name', 100)->nullable();
            $t->string('last_name', 100)->nullable();
            $t->string('email', 255)->nullable();
            $t->string('mobile', 30)->nullable();
            $t->string('current_location', 255)->nullable();
            $t->string('employment_type', 100)->nullable();
            $t->string('experience', 100)->nullable();
            $t->string('education', 255)->nullable();
            $t->decimal('expected_salary', 10, 2)->nullable();
            $t->text('skills')->nullable();
            $t->text('certifications')->nullable();
            $t->string('resume_path', 500)->nullable();
            $t->dateTime('applied_date')->nullable();
            $t->string('status', 40)->nullable()->default('Pending Review');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('talent_interview_schedules', function ($t) {
            $t->id();
            $t->unsignedBigInteger('panel_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('applicant_id', 30)->nullable();
            $t->unsignedTinyInteger('round_no')->nullable();
            $t->dateTime('interview_date')->nullable();
            $t->text('interviewer_id')->nullable();
            $t->string('status', 30)->nullable()->default('Scheduled');
            $t->decimal('rating', 3, 2)->nullable();
            $t->text('feedback')->nullable();
            $t->string('time', 20)->nullable();
            $t->string('location', 50)->nullable();
            $t->integer('duration')->nullable();
            $t->longText('additional_notes')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->unsignedBigInteger('cancelled_by')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    /**
     * The tables `GET /api/me/talent/summary` reads besides the interviews (a person's onboarding journey and exit case), made by the real migrations as BuildsMyTalentWorld does, so
     * the summary can be called end to end. Only the tests of the summary need them.
     */
    protected function iwAddMyTalentTables(): void
    {
        foreach ([
            '2026_07_30_120000_create_talent_onboarding_tables',
            '2026_07_30_120001_create_talent_offboarding_tables',
            '2026_08_02_100000_add_columns_to_talent_offboarding_cases',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    /** The three columns wave 2 (slice S4) adds to the schedule; a host that has run that migration has them. */
    protected function iwAddWaveTwoColumns(): void
    {
        Schema::table('talent_interview_schedules', function ($t) {
            $t->string('mode', 16)->nullable();
            $t->string('meeting_link', 500)->nullable();
            $t->text('instructions')->nullable();
        });
    }

    /** The organisation's own today, plus `$offset` days (negative = earlier), as `Y-m-d`. */
    protected function iwDay(int $offset = 0, int $tenant = self::ORG): string
    {
        return CarbonImmutable::parse(TenantClock::today($tenant))->addDays($offset)->toDateString();
    }

    /**
     * A person of an organisation. Give an `id` to get exactly that number (12 and 112 are different people). A first and last name are made up unless given.
     *
     * @param  array<string, mixed>  $over
     */
    protected function iwUser(array $over = [], int $tenant = self::ORG): int
    {
        static $n = 0;
        $n++;

        $row = $over + ['user_name' => 'login' . $n . '@login.example.test', 'first_name' => 'Person' . $n, 'last_name' => 'Surname' . $n, 'sub_institute_id' => $tenant, 'status' => 1];

        return (int) DB::table('tbluser')->insertGetId($row);
    }

    /** The Authorization header of a person, from a real Sanctum token. @return array<string, string> */
    protected function iwAs(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken];
    }

    /** @param  array<string, mixed>  $over */
    protected function iwPosting(array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_job_postings')->insertGetId($over + ['title' => 'Mathematics Teacher', 'sub_institute_id' => $tenant, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * A candidate's application. The HR-only columns carry nothing unless a test gives them.
     *
     * @param  array<string, mixed>  $over
     */
    protected function iwApplication(int $jobId, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_job_applications')->insertGetId($over + [
            'job_id' => $jobId, 'first_name' => 'Aarav', 'last_name' => 'Shah', 'status' => 'Interview Scheduled', 'applied_date' => $this->iwDay(-10) . ' 09:00:00',
            'sub_institute_id' => $tenant, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * An interview of an application. `$panel` is the person numbers (written as a JSON list) or, for the odd shapes old rows have, the raw text exactly as it is to be stored.
     *
     * @param  list<int|string>|string|null  $panel
     * @param  array<string, mixed>  $over
     */
    protected function iwInterview(int $applicationId, array|string|null $panel, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_interview_schedules')->insertGetId($over + [
            'job_id' => null, 'applicant_id' => (string) $applicationId, 'round_no' => 1, 'interview_date' => $this->iwDay(3) . ' 00:00:00', 'time' => '10:30:00', 'duration' => 45,
            'location' => 'Room 2', 'interviewer_id' => is_array($panel) ? json_encode($panel) : $panel, 'status' => 'Scheduled', 'sub_institute_id' => $tenant,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function iwGet(string $path, ?int $asUser): TestResponse
    {
        return $this->withHeaders($asUser === null ? [] : $this->iwAs($asUser))->getJson('/api/me/talent/interviews' . $path);
    }
}
