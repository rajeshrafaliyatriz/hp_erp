<?php

namespace Tests\Feature\Fields;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Services\Fields\FieldSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Platform\BuildsPlatformFixWorld;
use Tests\Support\CreatesEventStore;

/**
 * The world the Field settings API tests run in, on the in-memory sqlite database: the platform fixture (tokens, users, profiles, the menu rows and the rights matrix), four
 * organisations that mirror the owner's own example, and the REAL migration files for every custom-field table.
 *
 *   A   "Org A"   the group: it has one branch
 *   A1  "Org A1"  a branch of A (`parent_sub_institute_id` = A)
 *   B   "Org B"   an unrelated organisation
 *   C   "Org C"   another one
 *
 * People are made with `person()` (the platform fixture's), so every request carries a real Sanctum token and goes through the real route stack.
 */
trait BuildsFieldsWorld
{
    use BuildsPlatformFixWorld;
    use CreatesEventStore;

    protected const A = 11;

    protected const A1 = 14;

    protected const B = 12;

    protected const C = 13;

    /** The hidden Field settings menu row (the real one is made by migration 2027_01_16_094000 with whatever id the host gives it). */
    protected const FIELDS_ROW = 900;

    protected function buildFieldsWorld(): void
    {
        $this->buildPlatformFixWorld();

        Schema::create('school_setup', function ($t) {
            $t->integer('id')->primary();
            $t->string('SchoolName')->nullable();
            $t->unsignedBigInteger('parent_sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('school_setup')->insert([
            ['id' => self::A, 'SchoolName' => 'Org A', 'parent_sub_institute_id' => null],
            ['id' => self::A1, 'SchoolName' => 'Org A1', 'parent_sub_institute_id' => self::A],
            ['id' => self::B, 'SchoolName' => 'Org B', 'parent_sub_institute_id' => null],
            ['id' => self::C, 'SchoolName' => 'Org C', 'parent_sub_institute_id' => null],
        ]);

        // The two-factor gate every api request passes reads this table; the owner list is read when a request asks "is this person a platform owner".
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

        foreach (['2025_06_03_112230_create_tblcustom_fields_table', '2026_09_28_100000_add_validation_rules_to_custom_fields', '2026_09_26_110000_create_g2g_custom_field_values_table'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        Schema::create('tblfields_data', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('field_id');
            $t->string('display_text')->nullable();
            $t->string('display_value')->nullable();
            $t->timestamp('created_on')->nullable();
        });
        foreach ([
            '2027_01_16_090000_add_scope_and_help_to_tblcustom_fields', '2027_01_16_091000_create_g2g_field_meta', '2027_01_16_092000_create_g2g_field_org_state',
            '2027_01_16_093000_add_active_flag_to_tblfields_data', '2027_01_16_095000_add_preset_to_g2g_field_meta',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        // The Audit Log's event store: a custom field's definition and answers are audited in the same transaction as the change, so every test in this world writes real audit rows.
        $this->createEventStoreTable();

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        config(['audit.seal.hmac_key' => 'test-key', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        DB::table('tblmenumaster_g2g')->insert(['id' => self::FIELDS_ROW, 'menu_name' => 'Field settings', 'access_link' => '/platform-services/fields-configuration', 'status' => 0]);
        \Illuminate\Support\Facades\Cache::flush();   // MenuRight remembers a menu id for five minutes
    }

    protected function tearDownFieldsWorld(): void
    {
        $this->tearDownPlatformFixWorld();
    }

    /** An administrator of the organisation who holds all four verbs on the hidden Field settings row (what migration 5 gives every administrator). @return array{id: int, profile: int, h: array<string, string>} */
    protected function fieldsAdmin(int $org): array
    {
        $person = $this->person('administrator', [], $org);
        $this->grantFields($person, ['view', 'add', 'edit', 'delete'], $org);

        return $person;
    }

    /** @param array{profile: int} $person  @param list<string> $verbs */
    protected function grantFields(array $person, array $verbs, int $org): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert([
            'sub_institute_id' => $org,
            'menu_id' => self::FIELDS_ROW,
            'profile_id' => $person['profile'],
        ] + array_combine(array_map(fn ($verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1)));
    }

    /** @param array{id: int} $person */
    protected function makePlatformOwner(array $person): void
    {
        DB::table('platform_owners')->insert(['user_id' => $person['id'], 'created_at' => now(), 'updated_at' => now()]);
    }

    /** An employee record (a `tbluser` row) of an organisation. @param  array<string, mixed>  $over */
    protected function employee(int $org, array $over = []): int
    {
        return (int) DB::table('tbluser')->insertGetId($over + ['user_name' => 'e' . uniqid(), 'first_name' => 'Ravi', 'last_name' => 'Shah', 'sub_institute_id' => $org, 'status' => 1]);
    }

    /** A call to the Field settings API as a person. Put a query string in `$path` for a GET (the body of a test request is JSON). @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    protected function fapi(string $method, string $path, array $as, array $body = [], array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($headers + $as['h'])->json($method, '/api/platform/field-settings' . $path, $body);
    }

    /** Makes a field through the real API as the given administrator and returns its id. @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $over */
    protected function makeField(array $as, array $over = []): int
    {
        $response = $this->fapi('POST', '/fields', $as, $over + ['entity' => 'tbluser', 'label' => 'Emergency contact number', 'type' => 'phone']);
        $response->assertStatus(201);

        return (int) $response->json('data.id');
    }

    /** A field the way an older screen or a hand edit would leave it, bypassing the API. @param  array<string, mixed>  $over */
    protected function rawField(int $org, array $over = []): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId($over + [
            'table_name' => 'tbluser', 'field_name' => 'f' . uniqid(), 'field_label' => 'Label', 'field_type' => 'text', 'status' => 1, 'is_deleted' => 'N',
            'common_to_all' => 0, 'required' => 0, 'sort_order' => 1, 'sub_institute_id' => $org, 'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function schemaIsReady(): bool
    {
        return FieldSchema::editorReady();
    }
}
