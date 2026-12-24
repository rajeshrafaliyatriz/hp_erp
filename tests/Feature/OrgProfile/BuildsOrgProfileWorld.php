<?php

namespace Tests\Feature\OrgProfile;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoImporter;
use App\Domain\OrgProfile\OrgSchema;
use App\Domain\Signals\Locations\LocationCatalog;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * The world the Organisation Profile (Track C) tests run in, on the in-memory sqlite database: the tables a request passes through (tokens, users and their profiles, the
 * organisation's own row, its sister companies, `school_setup`), the REAL event store (so audit rows are real rows) and, on request, the REAL geography tables loaded from the small
 * hand-made catalogue in tests/Fixtures/geo (12 states and territories, 18 cities: Gujarat with Ahmedabad, Surat and Vadodara among them).
 *
 * Sentinel tenants only (91001 and 91002); invented names; no real e-mail, phone or token.
 *
 *   admin() / hr() / employee()     a signed-in person of TENANT; the first two may write, the third may not
 *   organisation()                  the organisation's row for a tenant, with a name
 *   sister()                        a sister company row
 *   api()                           one call to the API as a person (or with no token)
 */
trait BuildsOrgProfileWorld
{
    protected const TENANT = 91001;

    protected const OTHER_TENANT = 91002;

    /** @var list<string> the six columns of CONTRACT 2.4, to add with the real migration */
    protected const ADDRESS_MIGRATION = '2027_01_27_100300_add_structured_registered_address_to_org_details.php';

    protected function buildOrgProfileWorld(bool $withAddressColumns = false, bool $withGeo = false): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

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
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->tinyInteger('is_admin')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('SchoolName')->nullable();
            $t->string('ShortCode')->nullable();
            $t->string('Logo')->nullable();
            $t->string('ContactPerson')->nullable();
            $t->string('Mobile')->nullable();
            $t->string('Email')->nullable();
            $t->string('institute_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('careers_slug')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('org_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->unique();
            $t->string('legal_name')->nullable();
            $t->string('organization_type')->nullable();
            $t->string('udyam_registration_no', 32)->nullable();
            $t->string('cin')->nullable();
            $t->string('gstin')->nullable();
            $t->string('pan')->nullable();
            $t->text('registered_address')->nullable();
            $t->string('industry')->nullable();
            $t->string('employee_count')->nullable();
            $t->string('work_week')->nullable();
            $t->string('mobile_no', 20)->nullable();
            $t->string('country_code', 5)->nullable()->default('+91');
            $t->string('email')->nullable();
            $t->string('website', 500)->nullable();
            $t->string('logo')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('org_sister_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('org_id')->nullable();
            $t->string('legal_name')->nullable();
            $t->string('cin')->nullable();
            $t->string('gstin')->nullable();
            $t->string('pan')->nullable();
            $t->text('registered_address')->nullable();
            $t->string('industry')->nullable();
            $t->string('employee_count')->nullable();
            $t->string('work_week')->nullable();
            $t->string('logo')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->string('mobile_no', 20)->nullable();
            $t->string('country_code', 5)->nullable()->default('+91');
            $t->string('email', 255)->nullable();
            $t->string('website', 500)->nullable();
        });

        // The real event store, with the columns that let a person read it (module, subject label, one sentence): the audit rows these tests read are real rows.
        (require base_path('database/migrations/2026_08_10_140000_create_g2g_event_store.php'))->up();
        (require base_path('database/migrations/2027_01_15_090000_extend_g2g_event_for_audit.php'))->up();
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();

        if ($withAddressColumns) {
            (require base_path('database/migrations/'.self::ADDRESS_MIGRATION))->up();
        }

        GeoCatalog::flush();
        if ($withGeo) {
            (require base_path('database/migrations/2027_01_01_090000_create_geo_reference_tables.php'))->up();
            (new GeoImporter(new LocationCatalog(base_path('tests/Fixtures/geo'))))->run(['IN', 'US'], true, true);
            GeoCatalog::flush();
        }

        OrgSchema::flush();
        Cache::flush();
        RoleKey::flushCache();
    }

    protected function tearDownOrgProfileWorld(): void
    {
        OrgSchema::flush();
        GeoCatalog::flush();
        Cache::flush();
        RoleKey::flushCache();
    }

    // ─── people ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A signed-in person of a tenant whose profile has the given role key. Their `h` is the header that carries their token.
     *
     * @return array{id: int, tenant: int, h: array<string, string>}
     */
    protected function person(string $roleKey, int $tenant = self::TENANT): array
    {
        $profile = (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Profile '.uniqid(), 'role_key' => $roleKey, 'sub_institute_id' => $tenant]);
        $id = (int) DB::table('tbluser')->insertGetId([
            'user_name' => 'user'.uniqid(), 'first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1,
        ]);

        return ['id' => $id, 'tenant' => $tenant, 'h' => ['Authorization' => 'Bearer '.tbluserModel::find($id)->createToken('t')->plainTextToken]];
    }

    /** @return array{id: int, tenant: int, h: array<string, string>} */
    protected function admin(int $tenant = self::TENANT): array
    {
        return $this->person('administrator', $tenant);
    }

    /** @return array{id: int, tenant: int, h: array<string, string>} */
    protected function hr(int $tenant = self::TENANT): array
    {
        return $this->person('hr_manager', $tenant);
    }

    /** @return array{id: int, tenant: int, h: array<string, string>} */
    protected function employee(int $tenant = self::TENANT): array
    {
        return $this->person('employee', $tenant);
    }

    // ─── rows ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The organisation's own row. Returns its id.
     *
     * @param  array<string, mixed>  $over
     */
    protected function organisation(int $tenant = self::TENANT, array $over = []): int
    {
        DB::table('school_setup')->updateOrInsert(['id' => $tenant], ['SchoolName' => 'Test Organisation '.$tenant]);

        return (int) DB::table('org_details')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'legal_name' => 'Test Organisation '.$tenant, 'country_code' => '+91', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
        ]);
    }

    /**
     * A sister company row. Returns its id.
     *
     * @param  array<string, mixed>  $over
     */
    protected function sister(int $orgId, int $tenant = self::TENANT, array $over = []): int
    {
        return (int) DB::table('org_sister_details')->insertGetId($over + [
            'org_id' => $orgId, 'sub_institute_id' => $tenant, 'legal_name' => 'RK Infratel', 'cin' => 'U00000XX0000TST000001', 'gstin' => '00TESTX0000X0Z0', 'pan' => 'TESTX0000X',
            'registered_address' => '12 Test Road, Surat, Gujarat', 'industry' => 'Telecom', 'employee_count' => '25', 'work_week' => 'Mon-Sat', 'mobile_no' => '9000000000', 'country_code' => '+91',
            'email' => 'office@sister.example', 'website' => 'https://sister.example', 'logo' => '1700000000_rk.png', 'created_by' => 1, 'updated_by' => 1,
            'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
        ]);
    }

    /** @return array<string, mixed> */
    protected function sisterRow(int $id): array
    {
        return (array) DB::table('org_sister_details')->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    protected function orgRow(int $tenant = self::TENANT): array
    {
        return (array) DB::table('org_details')->where('sub_institute_id', $tenant)->first();
    }

    /** @return list<object> the audit events of one type, oldest first */
    protected function events(string $type): array
    {
        return DB::table('g2g_event')->where('type', $type)->orderBy('id')->get()->all();
    }

    // ─── the API ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One call to the API as a person (or with no token at all when `$as` is null). A body with a file goes as multipart, as the screen sends it.
     *
     * @param  array{h: array<string, string>}|null  $as
     * @param  array<string, mixed>  $body
     */
    protected function api(string $method, string $path, ?array $as, array $body = []): TestResponse
    {
        // `withHeaders` is remembered for the rest of the test: every call starts from none, so a call "with no token" really has none.
        $this->flushHeaders();
        // The screen's client asks for JSON, so a refusal comes back as JSON and not as a redirect.
        $this->withHeaders(($as['h'] ?? []) + ['Accept' => 'application/json']);

        return $method === 'DELETE'
            ? $this->delete($path, $body)
            : $this->post($path, $body);
    }
}
