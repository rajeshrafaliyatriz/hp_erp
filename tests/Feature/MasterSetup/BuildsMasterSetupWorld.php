<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Platform\BuildsPlatformFixWorld;
use Tests\Support\CreatesEventStore;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\Support\MasterSetup\UnfinishedArea;

/**
 * The world the Master Setup API tests run in (in-memory sqlite): the platform fixture (real Sanctum tokens, users, profiles, the module menu rows, the rights matrix), two
 * organisations, departments, the REAL migration of the policy table, the audit event store, and the two test areas (one finished, one not).
 *
 *   T  = 1 "Org One"      T2 = 2 "Org Two"
 *
 * The leave area is NOT used here: the spine is proved on `test.policy`, so these tests do not depend on the leave engine.
 */
trait BuildsMasterSetupWorld
{
    use BuildsPlatformFixWorld;
    use CreatesEventStore;

    /** The hidden Master setup menu row (the real one is made by migration 2027_01_22_100100 with whatever id the host gives it). */
    protected const MS_ROW = 950;

    protected function buildMasterSetupWorld(): void
    {
        $this->buildPlatformFixWorld();

        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('department_id')->nullable();
        });
        Schema::create('school_setup', function ($t) {
            $t->integer('id')->primary();
            $t->string('SchoolName')->nullable();
            $t->unsignedBigInteger('parent_sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('school_setup')->insert([['id' => self::T, 'SchoolName' => 'Org One'], ['id' => self::T2, 'SchoolName' => 'Org Two']]);

        Schema::create('tenant_setting', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('platform_owners', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->string('department');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        config(['audit.seal.hmac_key' => 'test-key', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        DB::table('tblmenumaster_g2g')->insert(['id' => self::MS_ROW, 'menu_name' => 'Master setup', 'access_link' => '/platform-services/master-setup', 'status' => 0]);
        Cache::flush();   // MenuRight remembers a menu id for five minutes

        config(['master_setup.areas' => [TestPolicyArea::class, UnfinishedArea::class]]);
    }

    protected function tearDownMasterSetupWorld(): void
    {
        $this->tearDownPlatformFixWorld();
    }

    /** An administrator of the organisation who holds all four verbs on the hidden Master setup row (what the migration gives every administrator). @return array{id: int, profile: int, h: array<string, string>} */
    protected function msAdmin(int $org = self::T): array
    {
        $person = $this->person('administrator', [], $org);
        $this->grantMs($person, ['view', 'add', 'edit', 'delete'], $org);

        return $person;
    }

    /** @param array{profile: int} $person  @param list<string> $verbs */
    protected function grantMs(array $person, array $verbs, int $org): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert([
            'sub_institute_id' => $org,
            'menu_id' => self::MS_ROW,
            'profile_id' => $person['profile'],
        ] + array_combine(array_map(fn ($verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1)));
    }

    protected function department(int $org, string $name): int
    {
        return (int) DB::table('hrms_departments')->insertGetId(['department' => $name, 'sub_institute_id' => $org, 'status' => 1]);
    }

    /** An employee record of an organisation. @param array<string, mixed> $over */
    protected function employee(int $org, array $over = []): int
    {
        return (int) DB::table('tbluser')->insertGetId($over + ['user_name' => 'e' . uniqid(), 'first_name' => 'Ravi', 'last_name' => 'Shah', 'sub_institute_id' => $org, 'status' => 1]);
    }

    /** A call to the Master Setup API. Put the query string in `$path` for a GET. @param array{h: array<string, string>} $as  @param array<string, mixed> $body */
    protected function ms(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, '/api/platform/master-setup' . $path, $body);
    }
}
