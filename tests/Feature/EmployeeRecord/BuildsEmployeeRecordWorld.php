<?php

namespace Tests\Feature\EmployeeRecord;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Domain\EmployeeRecord\Options;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesEventStore;

/**
 * The world the Employee record (Track A) tests run in, on the in-memory sqlite database: two organisations (sentinel ids 91001 and 91002), the people of each with a profile of every kind the
 * rules tell apart, a Sanctum token per person, the three tables of the Employee record built by the REAL migrations, the levels of responsibility, and (when asked) the audit store.
 *
 * Nothing here is a real person, address or number: every name is invented and every contact detail is a made-up value on a reserved domain.
 *
 *   the people of organisation 91001 (T1):  ASHA and BHARAT are plain employees, HIRA is an HR manager, MANAV a reporting manager, ADITI an administrator, ARUN an auditor
 *   the people of organisation 91002 (T2):  CHIRAG is a plain employee, DEEPA an administrator
 *
 * The clock is frozen at Wednesday 2026-12-23 10:00:00 UTC (`NOW`); `at()` moves it.
 */
trait BuildsEmployeeRecordWorld
{
    use CreatesEventStore;

    protected const T1 = 91001;

    protected const T2 = 91002;

    protected const ASHA = 91101;

    protected const BHARAT = 91102;

    protected const HIRA = 91103;

    protected const MANAV = 91104;

    protected const ADITI = 91105;

    protected const ARUN = 91106;

    protected const CHIRAG = 91201;

    protected const DEEPA = 91202;

    protected const NOW = '2026-12-23 10:00:00';

    /** @var array<int, string> user id => plain text token */
    protected array $tokens = [];

    /** @var array<string, int> "<tenant>:<role key>" => profile id */
    private array $profiles = [];

    protected function buildRecordWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        RoleKey::flushCache();
        RecordSchema::flush();
        Options::flush();
        Cache::flush();

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('password')->nullable();
            $t->string('name_suffix')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('gender')->nullable();
            $t->string('birthdate')->nullable();
            $t->string('employee_no')->nullable();
            $t->string('joined_date')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->string('reporting_method')->nullable();
            $t->text('subject_ids')->nullable();
            $t->text('address')->nullable();
            $t->text('address_2')->nullable();
            $t->string('city')->nullable();
            $t->string('state')->nullable();
            $t->string('pincode')->nullable();
            $t->string('bank_name')->nullable();
            $t->string('branch_name')->nullable();
            $t->unsignedBigInteger('shift_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->tinyInteger('is_admin')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // The two-factor gate every request passes through asks for the organisation's setting; an absent table is waved through, but it is reported (a log line per request).
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('department');
            $t->softDeletes();
        });
        Schema::create('s_level_responsibility', function ($t) {
            $t->id();
            $t->string('level', 10);
            $t->string('guiding_phrase', 50);
            $t->text('essence_level')->nullable();
            $t->text('guidance_notes')->nullable();
            $t->string('attribute_code', 10)->nullable();
            $t->string('attribute_name', 50)->nullable();
            $t->string('attribute_type', 50)->nullable();
            $t->timestamps();
        });

        // The three tables of the Employee record, through the REAL migrations (their sqlite branch), so the files themselves are run by every test that uses them.
        foreach ([
            '2027_01_27_100000_create_employee_emergency_contacts_table',
            '2027_01_27_100100_create_employee_responsibilities_table',
            '2027_01_27_100200_add_country_code_to_tbluser',
        ] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        $this->seedLevels();

        foreach ([self::T1, self::T2] as $tenant) {
            foreach (['employee', 'reporting_manager', 'hr_manager', 'administrator', 'auditor'] as $role) {
                $this->profiles["{$tenant}:{$role}"] = (int) DB::table('tbluserprofilemaster')->insertGetId([
                    'name' => ucwords(str_replace('_', ' ', $role)), 'role_key' => $role, 'sub_institute_id' => $tenant,
                ]);
            }
        }

        $this->makePerson(self::ASHA, self::T1, 'employee', 'Asha', 'Patel');
        $this->makePerson(self::BHARAT, self::T1, 'employee', 'Bharat', 'Shah');
        $this->makePerson(self::HIRA, self::T1, 'hr_manager', 'Hira', 'Mehta');
        $this->makePerson(self::MANAV, self::T1, 'reporting_manager', 'Manav', 'Joshi');
        $this->makePerson(self::ADITI, self::T1, 'administrator', 'Aditi', 'Rao');
        $this->makePerson(self::ARUN, self::T1, 'auditor', 'Arun', 'Nair');
        $this->makePerson(self::CHIRAG, self::T2, 'employee', 'Chirag', 'Desai');
        $this->makePerson(self::DEEPA, self::T2, 'administrator', 'Deepa', 'Iyer');
    }

    /** The seven levels, sixteen rows each (as the real table has 112), so "the lowest row id of a level" is a different number from "a row of that level": level n starts at id 16 * (n - 1) + 1. */
    protected function seedLevels(): void
    {
        $phrases = [1 => 'Follow', 2 => 'Assist', 3 => 'Apply', 4 => 'Enable', 5 => 'Ensure, advise', 6 => 'Initiate, influence', 7 => 'Set strategy, inspire'];

        foreach ($phrases as $level => $phrase) {
            for ($row = 1; $row <= 16; $row++) {
                DB::table('s_level_responsibility')->insert([
                    'level' => (string) $level, 'guiding_phrase' => $phrase, 'essence_level' => "Essence of level {$level}.",
                    'attribute_code' => 'A' . $row, 'attribute_name' => "Attribute {$row}", 'attribute_type' => 'Attributes',
                ]);
            }
        }
    }

    /** The row id of the first row of a level (1, 17, 33, 49, 65, 81, 97) - the value the Directory stores. */
    protected function lowestRowOfLevel(int $level): int
    {
        return 16 * ($level - 1) + 1;
    }

    protected function makeDepartment(int $tenant, string $name): int
    {
        return (int) DB::table('hrms_departments')->insertGetId(['sub_institute_id' => $tenant, 'department' => $name]);
    }

    protected function makePerson(int $id, int $tenant, string $role, string $first, string $last, array $extra = []): int
    {
        DB::table('tbluser')->insert($extra + [
            'id' => $id, 'user_name' => strtolower($first) . $id, 'first_name' => $first, 'last_name' => $last, 'employee_no' => 'E' . $id,
            'user_profile_id' => $this->profiles["{$tenant}:{$role}"], 'sub_institute_id' => $tenant, 'status' => 1,
        ]);

        return $id;
    }

    protected function tokenOf(int $userId): string
    {
        return $this->tokens[$userId] ??= tbluserModel::query()->findOrFail($userId)->createToken('test')->plainTextToken;
    }

    /** One request as a signed-in person (or, with `$as = null`, with no token at all). */
    protected function api(string $method, string $uri, ?int $as = null, array $body = []): TestResponse
    {
        $this->flushHeaders();

        if ($as !== null) {
            $this->withHeader('Authorization', 'Bearer ' . $this->tokenOf($as));
        }

        return $this->json($method, $uri, $body);
    }

    /** Move the frozen clock. */
    protected function at(string $moment): void
    {
        Carbon::setTestNow(Carbon::parse($moment, 'UTC'));
    }

    /** The audit store (the event table with the readable facts, and the table of changes), as the real migrations make it, so the audit entries are real rows. */
    protected function buildAuditStore(): void
    {
        $this->createEventStoreTable();

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    /** @return list<object> the audit events written so far, oldest first */
    protected function auditEvents(?string $type = null): array
    {
        if (! Schema::hasTable('g2g_event')) {
            return [];
        }

        return DB::table('g2g_event')->when($type !== null, fn ($q) => $q->where('type', $type))->orderBy('id')->get()->all();
    }
}
