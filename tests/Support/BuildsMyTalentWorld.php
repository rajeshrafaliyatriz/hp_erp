<?php

namespace Tests\Support;

use App\Http\Controllers\Api\Me\MyTalentController;
use App\Models\auth\tbluserModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world "My Talent" (App\Http\Controllers\Api\Me\MyTalentController) is tested in (21 Dec 2026): an Employee's own onboarding journey, tasks, documents and exit case, in two
 * organisations, with real Sanctum tokens, on in-memory sqlite. The clock is frozen at Monday 2026-12-21 10:00:00 UTC so every date a test states is the date the code sees.
 *
 * Real migration files, where they run on sqlite: the journey, task and document tables (`2026_07_30_120000_create_talent_onboarding_tables`), the exit case and clearance tables
 * (`2026_07_30_120001_create_talent_offboarding_tables`) and the four long-text columns the HR centre keeps on a case (`2026_08_02_100000_add_columns_to_talent_offboarding_cases`:
 * the migration file for the first table does not have them, the real database does - checked with SHOW COLUMNS on the local clone of dev on 21 Dec).
 *
 * Hand-built, with the column names SHOW COLUMNS gave on the same clone, and why:
 *   - `talent_onboarding_journey_stages`, `talent_onboarding_activity_log`: their migration asks `SHOW COLUMNS`, which only MariaDB answers.
 *   - `tbluser`: only the columns the controller and the HR directory it reuses (`onboardingDirectory`) read, plus `reporting_manager_id`.
 *   - `org_designation`, `document_type`, `hrms_departments`, `s_mobility_jobs`: read for a position, a document type's name, a department's name and the open internal jobs.
 *   - `personal_access_tokens`: the real Sanctum table, so a request carries a real token and the controller resolves its owner the way production does.
 *
 * The test class sets nothing up itself: `buildMyTalentWorld()` in setUp, `tearDownMyTalentWorld()` in tearDown.
 */
trait BuildsMyTalentWorld
{
    /** The organisation of the people in the test, and a second one whose rows must never be reachable. */
    protected const ORG = 6;

    protected const OTHER_ORG = 7;

    protected const NOW = '2026-12-21 10:00:00';

    protected function buildMyTalentWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));

        foreach ([
            '2026_07_30_120000_create_talent_onboarding_tables',
            '2026_07_30_120001_create_talent_offboarding_tables',
            '2026_08_02_100000_add_columns_to_talent_offboarding_cases',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        Schema::create('talent_onboarding_journey_stages', function ($t) {
            $t->id();
            $t->unsignedBigInteger('journey_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('stage_key', 50);
            $t->string('title', 191);
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->string('status', 20)->default('pending');
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamp('completed_at')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('talent_onboarding_activity_log', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name', 191)->nullable();
            $t->string('action', 191);
            $t->text('description')->nullable();
            $t->string('subject_type', 100)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name', 191)->nullable();
            $t->longText('changes')->nullable();
            $t->unsignedBigInteger('journey_id')->nullable();
            $t->timestamps();
        });

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('employee_no')->nullable();
            $t->string('mobile')->nullable();
            $t->string('city')->nullable();
            $t->string('image')->nullable();
            $t->date('joined_date')->nullable();
            $t->date('probation_period_from')->nullable();
            $t->date('probation_period_to')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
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

        Schema::create('org_designation', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('designation')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('document_type', function ($t) {
            $t->id();
            $t->string('document_type', 50)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('s_mobility_jobs', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('job_id', 100)->default('J');
            $t->string('title', 191)->default('Role');
            $t->string('status', 30)->default('Open');
            $t->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDownMyTalentWorld(): void
    {
        Carbon::setTestNow();
    }

    /** The organisation's work centres, installed the way the centres feature installs them (OrgLocations::ready() asks for exactly these). */
    protected function installCentres(): void
    {
        Schema::create('org_locations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name', 191);
            $t->unsignedTinyInteger('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::table('tbluser', fn ($t) => $t->unsignedBigInteger('location_id')->nullable());
        Schema::table('hrms_departments', fn ($t) => $t->unsignedBigInteger('location_id')->nullable());
        Schema::create('s_mobility_transfers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('to_location_id')->nullable();
        });
        \App\Support\OrgLocations::forget();
    }

    /** A person of an organisation. @param array<string, mixed> $over */
    protected function mtUser(array $over = [], int $tenant = self::ORG): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('tbluser')->insertGetId($over + [
            'user_name' => 'user' . $n, 'first_name' => 'Person' . $n, 'last_name' => 'Surname' . $n, 'sub_institute_id' => $tenant, 'status' => 1,
        ]);
    }

    /** A real Sanctum token for a person; a request carrying it is resolved by the controller exactly as in production. */
    protected function mtToken(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    /**
     * Calls one controller method as a person (or with no token at all when $userId is null) and returns [http status, decoded body].
     *
     * @param  array<string, mixed>  $body
     * @return array{0:int, 1:array<string, mixed>}
     */
    protected function mtCall(string $method, ?int $userId, string $verb = 'GET', array $body = [], mixed ...$arguments): array
    {
        $request = Request::create('/api/me/talent', $verb, $body);
        $request->headers->set('Accept', 'application/json');

        if ($userId !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $this->mtToken($userId));
        }

        $response = app(MyTalentController::class)->{$method}($request, ...$arguments);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    /** An onboarding journey of a person. @param array<string, mixed> $over */
    protected function mtJourney(?int $employeeId, array $over = [], int $tenant = self::ORG): int
    {
        static $code = 0;
        $code++;

        return (int) DB::table('talent_onboarding_journeys')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'employee_id' => $employeeId, 'journey_code' => 'OHB-2026-' . str_pad((string) $code, 4, '0', STR_PAD_LEFT),
            'stage' => 'preboarding', 'status' => 'in-progress', 'confirmation_status' => 'pending', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** A task of a journey. @param array<string, mixed> $over */
    protected function mtTask(int $journeyId, ?int $ownerId, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_onboarding_tasks')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'journey_id' => $journeyId, 'owner_id' => $ownerId, 'title' => 'A task', 'status' => 'pending',
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** A step on a journey's timeline. @param array<string, mixed> $over */
    protected function mtStage(int $journeyId, string $key, string $title, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_onboarding_journey_stages')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'journey_id' => $journeyId, 'stage_key' => $key, 'title' => $title, 'status' => 'pending',
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** A document of a journey. @param array<string, mixed> $over */
    protected function mtDocument(int $journeyId, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_onboarding_documents')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'journey_id' => $journeyId, 'title' => 'Offer Letter', 'status' => 'pending', 'is_mandatory' => 1,
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** An exit case, as the HR centre writes one unless the test says otherwise. @param array<string, mixed> $over */
    protected function mtCase(int $employeeId, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_offboarding_cases')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'employee_id' => $employeeId, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'exit_reason' => 'Relocation',
            'notice_date' => '2026-12-01', 'last_working_day' => '2026-12-31', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    protected function mtCount(string $table, ?int $tenant = null): int
    {
        $query = DB::table($table);

        return $tenant === null ? $query->count() : $query->where('sub_institute_id', $tenant)->count();
    }
}
