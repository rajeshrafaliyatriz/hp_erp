<?php

namespace Tests\Support;

use App\Http\Controllers\talent\BulkApplicationController;
use App\Models\auth\tbluserModel;
use App\Services\Talent\BulkApplicationService;
use App\Services\Talent\BulkRecruitingSchema;
use App\Support\MailGate;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the bulk actions on candidates (App\Http\Controllers\talent\BulkApplicationController, BulkApplicationService, the application list's extra fields) are tested in
 * (22 Dec 2026): two organisations, people with each role the routes distinguish, real Sanctum tokens, in-memory sqlite, the clock frozen.
 *
 * ── NO TEST HERE CAN SEND A REAL MAIL ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Three independent locks, all taken in `buildBulkRecruitingWorld()`:
 *   1. the service in the container is a RECORDING subclass whose `deliver()` (the only place the service can send) appends to a list and returns, so no mailer is built at all;
 *   2. `G2G_NOTIFY_EMAIL` is forced to false for the test, so the gate is closed unless a test opens it for ONE organisation on purpose (`bwOpenGate()`);
 *   3. the default mailer is `array` (it keeps messages in memory), so even the one test that uses the real `deliver()` cannot reach a server.
 * Every address is a `.invalid` one (reserved by RFC 2606: it can never resolve).
 *
 * ── THE SCHEMA ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `talent_job_applications` is built WITHOUT `recruiter_id`, the way both hosts have it today; the REAL migration (2026_12_22_120000_add_bulk_recruiting_tables) then adds the
 * column and creates the two new tables, so the tests run on exactly the schema the migration produces. A test of the "migration not applied yet" case builds the world with
 * `$applyMigration = false`. The other tables carry the columns SHOW COLUMNS gave on dev / live (hand-built: their own migrations ask information_schema).
 *
 * The test class sets nothing up itself: `buildBulkRecruitingWorld()` in setUp, `tearDownBulkRecruitingWorld()` in tearDown.
 */
trait BuildsBulkRecruitingWorld
{
    protected const ORG = 6;

    protected const OTHER_ORG = 7;

    protected const NOW = '2026-12-22 10:00:00';

    /** profile id => [name, role_key], the ones the tests need. */
    private const BW_PROFILES = [
        17 => ['Employee', 'employee'],
        19 => ['HR Manager', 'hr_manager'],
        20 => ['Admin', 'administrator'],
        22 => ['Recruiter', 'recruiter'],
    ];

    /** @var array<string, string|false> what G2G_NOTIFY_EMAIL was before the test */
    private array $bwSavedEnv = [];

    /** The recording service the container hands out; its `sent` list is what "sent" means in these tests. */
    protected object $mail;

    /** @var array<int, int> tenant => its default posting */
    private array $bwJobs = [];

    /** The request of the last `asPerson()` call: what the controller put on it for the Audit floor is read from here. */
    private ?Request $bwLastRequest = null;

    protected function buildBulkRecruitingWorld(bool $applyMigration = true, bool $applyHiringRoles = true): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        BulkRecruitingSchema::forget();
        RoleKey::flushCache();

        // lock 2: the master e-mail switch is off whatever this machine's environment says
        foreach (['G2G_NOTIFY_EMAIL'] as $name) {
            $this->bwSavedEnv[$name] = getenv($name);
            putenv($name . '=false');
            $_ENV[$name] = 'false';
            $_SERVER[$name] = 'false';
        }
        $this->assertFalse(MailGate::allowed(), 'the master e-mail switch must be off in this test');

        // lock 3: the default mailer keeps messages in memory
        config(['mail.default' => 'array']);
        \Illuminate\Support\Facades\Mail::purge();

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
        foreach (self::BW_PROFILES as $id => [$name, $roleKey]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'name' => $name, 'role_key' => $roleKey]);
        }

        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->timestamps();
        });

        // as on dev and live today: NO recruiter_id (the migration adds it) and no tag or message table
        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('talent_team_members', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('role', 30)->nullable()->default('Recruiter');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('org_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('legal_name')->nullable();
        });

        // the organisation's own e-mail switch (MailGate::allowedForTenant): closed for both organisations until a test opens one
        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedTinyInteger('outbound_email_enabled')->default(0);
        });
        DB::table('school_setup')->insert([['id' => self::ORG, 'outbound_email_enabled' => 0], ['id' => self::OTHER_ORG, 'outbound_email_enabled' => 0]]);

        // read by MailSender when the real deliver() runs (one test); empty, so the platform's mailer (array) is used
        Schema::create('smtp_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('module_key')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        DB::table('org_details')->insert([
            ['sub_institute_id' => self::ORG, 'legal_name' => 'Acme Learning Pvt Ltd'],
            ['sub_institute_id' => self::OTHER_ORG, 'legal_name' => 'Other Org Ltd'],
        ]);

        if ($applyMigration) {
            $this->bwApplyMigration();
        }

        // The hiring roles (2027_02_03_100000): the table of roles and `talent_team_members.role_id`, added on top of the table above. A test of "this host has not had that update
        // yet" (members found by their label, the three built-in roles) passes false.
        if ($applyHiringRoles) {
            $this->bwApplyHiringRolesMigration();
        }

        // lock 1: the service that every controller in this test gets cannot send
        $this->mail = $this->bwRecordMail();
    }

    protected function tearDownBulkRecruitingWorld(): void
    {
        foreach ($this->bwSavedEnv as $name => $before) {
            if ($before === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv($name . '=' . $before);
                $_ENV[$name] = $_SERVER[$name] = $before;
            }
        }
        $this->bwSavedEnv = [];

        BulkRecruitingSchema::forget();
        RoleKey::flushCache();
        Carbon::setTestNow();
    }

    /** The real migration, loaded from its file. */
    protected function bwMigration(): object
    {
        return require base_path('database/migrations/2026_12_22_120000_add_bulk_recruiting_tables.php');
    }

    protected function bwApplyMigration(): void
    {
        $this->bwMigration()->up();
        BulkRecruitingSchema::forget();
    }

    /** The hiring roles migration (Talent round 2, 25 Dec 2026), loaded from its file. */
    protected function bwHiringRolesMigration(): object
    {
        return require base_path('database/migrations/2027_02_03_100000_create_talent_team_roles_and_member_role_id.php');
    }

    protected function bwApplyHiringRolesMigration(): void
    {
        $this->bwHiringRolesMigration()->up();
    }

    /**
     * Replaces the service in the container with one whose deliver() records instead of sending. A test gives the addresses to fail on (the "server" throws) or to hold back
     * (the safety listener cancels the send).
     */
    protected function bwRecordMail(): object
    {
        $recorder = new class extends BulkApplicationService
        {
            /** @var list<array{tenant:int, address:string, subject:string, body:string}> */
            public array $sent = [];

            /** @var list<string> addresses whose send throws */
            public array $failFor = [];

            /** @var list<string> addresses whose send is cancelled by the safety listener */
            public array $holdFor = [];

            protected function deliver(int $tenant, string $address, string $subject, string $body): bool
            {
                if (in_array($address, $this->failFor, true)) {
                    throw new \RuntimeException('SMTP refused ' . $address . ' at secret-mail-host.internal:587');
                }

                if (in_array($address, $this->holdFor, true)) {
                    return false;
                }

                $this->sent[] = ['tenant' => $tenant, 'address' => $address, 'subject' => $subject, 'body' => $body];

                return true;
            }
        };

        $this->app->instance(BulkApplicationService::class, $recorder);

        return $recorder;
    }

    /** Opens the e-mail gate for ONE organisation, the way the platform owner does (school_setup.outbound_email_enabled). */
    protected function bwOpenGate(int $tenant = self::ORG): void
    {
        DB::table('school_setup')->where('id', $tenant)->update(['outbound_email_enabled' => 1]);
    }

    /** A person of an organisation with a role from BW_PROFILES (default: Recruiter). */
    protected function bwPerson(string $name, int $profile = 22, int $tenant = self::ORG): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name) . $n, 'first_name' => $name, 'last_name' => 'Tester', 'email' => strtolower($name) . $n . '@staff.invalid',
            'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1,
        ]);
    }

    /** A real Sanctum token for a person; a request carrying it is resolved by the controller exactly as in production. */
    protected function bwToken(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    /** A hiring-team row. @param array<string, mixed> $over */
    protected function bwMember(int $userId, string $role = 'Recruiter', array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_team_members')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'user_id' => $userId, 'role' => $role, 'active' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    protected function bwPosting(string $title, int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_job_postings')->insertGetId(['sub_institute_id' => $tenant, 'title' => $title, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
    }

    /** An application of an organisation (its own default posting "Accountant" unless the test names one). @param array<string, mixed> $over */
    protected function bwApplication(array $over = [], int $tenant = self::ORG): int
    {
        static $n = 0;
        $n++;

        $this->bwJobs[$tenant] ??= $this->bwPosting('Accountant', $tenant);

        return (int) DB::table('talent_job_applications')->insertGetId($over + [
            'job_id' => $this->bwJobs[$tenant], 'first_name' => 'Cand' . $n, 'last_name' => 'Person', 'email' => 'cand' . $n . '@candidates.invalid', 'status' => 'Pending Review',
            'sub_institute_id' => $tenant, 'created_by' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** A tag row, written directly. */
    protected function bwTag(int $applicationId, string $tag, int $tenant = self::ORG): void
    {
        DB::table('talent_application_tags')->insert([
            'sub_institute_id' => $tenant, 'application_id' => $applicationId, 'tag' => $tag, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** @return list<string> the tags of an application, in the order they were added */
    protected function bwTagsOf(int $applicationId): array
    {
        return DB::table('talent_application_tags')->where('application_id', $applicationId)->orderBy('id')->pluck('tag')->all();
    }

    protected function bwRecruiterOf(int $applicationId): ?int
    {
        $value = DB::table('talent_job_applications')->where('id', $applicationId)->value('recruiter_id');

        return $value === null ? null : (int) $value;
    }

    protected function bwCount(string $table, ?int $tenant = null): int
    {
        $query = DB::table($table);

        return $tenant === null ? $query->count() : $query->where('sub_institute_id', $tenant)->count();
    }

    /**
     * Calls one BulkApplicationController method as a person (or with no token at all when $userId is null) and returns [http status, decoded body]. The route's own
     * middleware (`profile:`, `throttle:`) is NOT run here (BulkRoutesTest runs it); this is the controller's behaviour.
     *
     * @param  array<string, mixed>  $body
     * @return array{0:int, 1:array<string, mixed>}
     */
    protected function asPerson(?int $userId, string $method, array $body = []): array
    {
        $request = Request::create('/api/talent/bulk', in_array($method, ['recruiters', 'tags'], true) ? 'GET' : 'POST', $body);
        $request->headers->set('Accept', 'application/json');

        if ($userId !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $this->bwToken($userId));
        }

        $this->bwLastRequest = $request;
        $response = app(BulkApplicationController::class)->{$method}($request);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    /** The facts the controller handed the Audit floor on the last request (`audit.floor.with`), as the floor would read them. @return array<string, mixed> */
    protected function bwHandedToAudit(): array
    {
        return (array) $this->bwLastRequest?->attributes->get('audit.floor.with', []);
    }
}
