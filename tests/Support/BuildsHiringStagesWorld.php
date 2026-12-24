<?php

namespace Tests\Support;

use App\Domain\MasterSetup\Areas\HiringStagesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Models\auth\tbluserModel;
use App\Services\Talent\HiringStages;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the hiring stages (Master Setup > Hiring stages: `HiringStages`, `HiringStagesArea` and every reader of the words) are tested in (23 Dec 2026): two organisations, people with each
 * role the routes distinguish, real Sanctum tokens, the real migration of the policy table, in-memory sqlite, the clock frozen.
 *
 * The talent tables carry the columns SHOW COLUMNS gave on dev / live that the readers touch (a superset, hand-built: their own migrations ask information_schema). MySQL's DATEDIFF (the
 * Talent dashboard's time to hire) is not in this sqlite: it is taught here with the same behaviour. Nothing here can send a message and nothing touches a real database.
 *
 * The test class sets nothing up itself: `buildHiringStagesWorld()` in setUp, `tearDownHiringStagesWorld()` in tearDown.
 */
trait BuildsHiringStagesWorld
{
    protected const HS_T = 6;

    protected const HS_T2 = 7;

    protected const HS_NOW = '2026-12-23 10:00:00';

    /** A day long before any test run, so a saved version is in force whatever today is. */
    protected const HS_LONG_AGO = '2020-01-01';

    /** profile id => [name, role_key], the ones the routes distinguish. */
    private const HS_PROFILES = [
        17 => ['Employee', 'employee'],
        19 => ['HR Manager', 'hr_manager'],
        20 => ['Admin', 'administrator'],
        22 => ['Recruiter', 'recruiter'],
    ];

    /** @var array<int, int> tenant => its default posting */
    private array $hsJobs = [];

    protected function buildHiringStagesWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Carbon::setTestNow(Carbon::parse(self::HS_NOW, 'UTC'));
        RoleKey::flushCache();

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
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        foreach (self::HS_PROFILES as $id => [$name, $roleKey]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'name' => $name, 'role_key' => $roleKey]);
        }

        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->default('active');
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('location')->nullable();
            $t->string('priority_level')->nullable();
            $t->string('employment_type')->nullable();
            $t->string('experience')->nullable();
            $t->date('deadline')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('status', 30)->nullable();
            $t->string('experience')->nullable();
            $t->dateTime('applied_date')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_interview_schedules', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('applicant_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('round_no')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_offers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('position')->nullable();
            $t->date('start_date')->nullable();
            // the last day an offer can be accepted: the real table has it (create migration), and the candidate's tracking page now reads it (24 Dec 2026, BE-5)
            $t->date('expires_at')->nullable();
            $t->string('status')->default('draft');
            $t->timestamps();
        });
        Schema::create('talent_offer_acceptances', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('offer_id')->nullable();
            $t->string('decision')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_candidate_assessments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('status')->nullable();
            $t->dateTime('token_expires_at')->nullable();
            $t->dateTime('submitted_at')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_application_tracking', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id');
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->char('token_hash', 64);
            $t->dateTime('expires_at');
            $t->dateTime('last_viewed_at')->nullable();
            $t->unsignedInteger('view_count')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
            $t->unique('token_hash');
            $t->unique('application_id');
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('organization_name')->nullable();
            $t->string('careers_slug')->nullable();
            $t->string('organization_website')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('institute_detail')->insert([
            ['sub_institute_id' => self::HS_T, 'organization_name' => 'Acme Learning', 'careers_slug' => 'acme'],
            ['sub_institute_id' => self::HS_T2, 'organization_name' => 'Other Org', 'careers_slug' => 'other'],
        ]);

        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        // MySQL's DATEDIFF (the Talent dashboard's time to hire) is not in this sqlite: teach it the same behaviour (whole days between two dates)
        DB::connection()->getPdo()->sqliteCreateFunction('datediff', static fn (?string $a, ?string $b): ?int => $a === null || $b === null ? null : (int) floor((strtotime($a) - strtotime($b)) / 86400), 2);
    }

    protected function tearDownHiringStagesWorld(): void
    {
        RoleKey::flushCache();
        Carbon::setTestNow();
    }

    // ── saving the organisation's words ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Save an organisation's own words as its version in force (replacing any earlier one), cleaned by the area itself so only words a person could really save are ever used, and make
     * the next question go to the policy again.
     *
     * @param  array<string, string>  $labels  stage => word
     */
    protected function hsSave(array $labels, int $tenant = self::HS_T): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->delete();   // the test's own reset; the application never deletes a version

        $clean = (new HiringStagesArea())->normalise($tenant, ['labels' => $labels]);
        app(PolicyStore::class)->append($tenant, HiringStages::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::HS_LONG_AGO, self::HS_LONG_AGO, null, 1);

        app(HiringStages::class)->forget();
    }

    /** Take the organisation's words back to nothing saved. */
    protected function hsClear(int $tenant = self::HS_T): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->delete();
        app(HiringStages::class)->forget();
    }

    // ── people, applications ────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A person of an organisation with a role from HS_PROFILES (default: Recruiter). */
    protected function hsPerson(string $name, int $profile = 22, int $tenant = self::HS_T): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name) . $n, 'first_name' => $name, 'last_name' => 'Tester', 'email' => strtolower($name) . $n . '@staff.invalid',
            'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1,
        ]);
    }

    /** A real Sanctum token for a person; a request carrying it is resolved by the controller exactly as in production. */
    protected function hsToken(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    /** @param array<string, mixed> $over */
    protected function hsPosting(string $title = 'Accountant', int $tenant = self::HS_T, array $over = []): int
    {
        return (int) DB::table('talent_job_postings')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'title' => $title, 'status' => 'active', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
    }

    /**
     * An application of an organisation in a stored status (on its own default posting "Accountant" unless the test names one).
     *
     * @param  array<string, mixed>  $over
     */
    protected function hsApplication(?string $status, int $tenant = self::HS_T, array $over = []): int
    {
        static $n = 0;
        $n++;

        $this->hsJobs[$tenant] ??= $this->hsPosting('Accountant', $tenant);

        return (int) DB::table('talent_job_applications')->insertGetId($over + [
            'job_id' => $this->hsJobs[$tenant], 'first_name' => 'Cand' . $n, 'last_name' => 'Person', 'email' => 'cand' . $n . '@candidates.invalid', 'status' => $status,
            'sub_institute_id' => $tenant, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
    }

    /**
     * One application for each status in `$counts`, as many as it says: `['Pending Review' => 3, 'Hired' => 2]` is five applications.
     *
     * @param  array<string, int>  $counts
     */
    protected function hsApplications(array $counts, int $tenant = self::HS_T): void
    {
        foreach ($counts as $status => $n) {
            for ($i = 0; $i < $n; $i++) {
                $this->hsApplication((string) $status, $tenant);
            }
        }
    }
}
