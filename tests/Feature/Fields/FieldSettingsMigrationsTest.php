<?php

namespace Tests\Feature\Fields;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The five Field Settings migrations (Docs/platform-services/field-settings/CONTRACT.md section 6), on the in-memory database: they add only what the contract names, can be run twice
 * without a second change, keep every existing row exactly as it was, tolerate a missing table, and `down()` removes only what `up()` made.
 *
 * The starting tables are the REAL migration files for the definition table (the same two the characterisation test runs) and hand-built shapes for the rest. Not covered here, on purpose:
 * the MariaDB branch (raw DDL). That is proved on the real dev database and then on a `zz_probe_` copy on db3 (DB-RULES.md), and `FieldsMariaDb101SafetyTest` scans the SQL for what 10.1 cannot run.
 */
class FieldSettingsMigrationsTest extends TestCase
{
    private const SCOPE = '2027_01_16_090000_add_scope_and_help_to_tblcustom_fields';

    private const META = '2027_01_16_091000_create_g2g_field_meta';

    private const ORG_STATE = '2027_01_16_092000_create_g2g_field_org_state';

    private const ACTIVE = '2027_01_16_093000_add_active_flag_to_tblfields_data';

    private const MENU = '2027_01_16_094000_add_field_settings_menu_row';

    private const PRESET = '2027_01_16_095000_add_preset_to_g2g_field_meta';

    private const TABLES = [
        'g2g_field_meta', 'g2g_field_org_state', 'tblgroupwise_rights_g2g', 'tbluserprofilemaster', 'tblmenumaster_g2g',
        'tblfields_data', 'g2g_custom_field_values', 'tblcustom_fields', 'school_setup', 'tbluser',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->dropAll();
    }

    protected function tearDown(): void
    {
        $this->dropAll();
        parent::tearDown();
    }

    private function dropAll(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function migration(string $name): object
    {
        return require base_path("database/migrations/{$name}.php");
    }

    /** The definition table as the platform built it (the real migrations: they carry foreign keys to `school_setup` and `tbluser`), with organisation 6 in `school_setup`. */
    private function legacyDefinitionTable(): void
    {
        Schema::create('school_setup', function ($t) {
            $t->integer('id')->primary();
            $t->string('SchoolName')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
        });
        DB::table('school_setup')->insert(['id' => 6, 'SchoolName' => 'Org six']);

        foreach (['2025_06_03_112230_create_tblcustom_fields_table', '2026_09_28_100000_add_validation_rules_to_custom_fields'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    /** @param array<string, mixed> $over */
    private function definition(array $over = []): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId($over + [
            'table_name' => 'tbluser', 'field_name' => 'f' . uniqid(), 'field_label' => 'Emergency contact', 'field_type' => 'text', 'status' => 1, 'is_deleted' => 'N',
            'common_to_all' => 0, 'required' => 0, 'sort_order' => 1, 'sub_institute_id' => 6, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::select("SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ? LIMIT 1", [$table, $index]) !== [];
    }

    // --- 1. scope, help_text, live_key on the definition table -----------------------------------------------------------------------------

    public function test_the_definition_table_gains_three_columns_and_every_existing_row_stays_an_organisation_field_with_its_own_words(): void
    {
        $this->legacyDefinitionTable();
        $id = $this->definition(['field_message' => 'Who to call']);
        $before = Schema::getColumnListing('tblcustom_fields');

        $this->migration(self::SCOPE)->up();

        $added = array_values(array_diff(Schema::getColumnListing('tblcustom_fields'), $before));
        sort($added);
        $this->assertSame(['help_text', 'live_key', 'scope'], $added, 'exactly the three columns the contract names');

        $row = DB::table('tblcustom_fields')->where('id', $id)->first();
        $this->assertSame('org', $row->scope, 'an old row keeps meaning what it meant: this organisation\'s own field');
        $this->assertNull($row->help_text);
        $this->assertNull($row->live_key, 'the backfill command fills it; until then several NULLs are allowed');
        $this->assertSame('Emergency contact', $row->field_label);
        $this->assertSame('Who to call', $row->field_message, 'nothing existing is touched');
        $this->assertSame(0, (int) $row->common_to_all, 'the legacy flag is never set by this file');
    }

    public function test_live_key_is_unique_when_it_has_a_value_and_free_when_it_does_not(): void
    {
        $this->legacyDefinitionTable();
        $this->migration(self::SCOPE)->up();

        $this->definition();
        $this->definition();                                                   // two NULL keys: fine (the three old rows before the backfill)
        $this->definition(['live_key' => '6|tbluser|emergency_contact']);
        $this->definition(['live_key' => '6|tbluser|blood_group']);            // a different name: fine
        $this->assertSame(4, DB::table('tblcustom_fields')->count());
        $this->assertTrue($this->indexExists('tblcustom_fields', 'uq_custom_fields_live_key'));

        try {
            $this->definition(['live_key' => '6|tbluser|emergency_contact']);
            $this->fail('two active fields with the same organisation, record and name must be impossible');
        } catch (QueryException $e) {
            $this->assertSame(4, DB::table('tblcustom_fields')->count(), 'the second one was refused, nothing was written');
        }
    }

    public function test_running_the_scope_migration_twice_changes_nothing_the_second_time(): void
    {
        $this->legacyDefinitionTable();
        $migration = $this->migration(self::SCOPE);

        $migration->up();
        $afterFirst = Schema::getColumnListing('tblcustom_fields');
        $migration->up();

        $this->assertSame($afterFirst, Schema::getColumnListing('tblcustom_fields'));
    }

    public function test_the_scope_migration_down_removes_only_what_up_made(): void
    {
        $this->legacyDefinitionTable();
        $id = $this->definition();
        $before = Schema::getColumnListing('tblcustom_fields');
        $migration = $this->migration(self::SCOPE);

        $migration->up();
        $migration->down();

        $this->assertSame($before, Schema::getColumnListing('tblcustom_fields'), 'the table is back to its own columns');
        $this->assertFalse($this->indexExists('tblcustom_fields', 'uq_custom_fields_live_key'));
        $this->assertSame('Emergency contact', DB::table('tblcustom_fields')->where('id', $id)->value('field_label'), 'the row survived the round trip');

        $migration->down();                                                    // a second undo is a no-op, not an error
        $this->assertSame($before, Schema::getColumnListing('tblcustom_fields'));
    }

    public function test_the_scope_migration_is_a_no_op_on_a_database_without_the_table(): void
    {
        $migration = $this->migration(self::SCOPE);

        $migration->up();
        $migration->down();

        $this->assertFalse(Schema::hasTable('tblcustom_fields'), 'it never creates the old table');
    }

    // --- 2. g2g_field_meta ------------------------------------------------------------------------------------------------------------------

    public function test_the_meta_table_has_one_row_per_field_and_its_own_down_drops_it(): void
    {
        $migration = $this->migration(self::META);

        $migration->up();
        $migration->up();                                                       // twice: still one table, no error

        $this->assertSame(
            ['field_id', 'view_roles', 'edit_roles', 'sensitive', 'section_key', 'origin_sub_institute_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('g2g_field_meta'),
        );

        DB::table('g2g_field_meta')->insert(['field_id' => 7]);
        $row = DB::table('g2g_field_meta')->where('field_id', 7)->first();
        $this->assertSame(0, (int) $row->sensitive, 'not sensitive unless somebody says so');
        $this->assertNull($row->view_roles, 'empty means whoever may view the record');

        try {
            DB::table('g2g_field_meta')->insert(['field_id' => 7]);
            $this->fail('a field has one meta row');
        } catch (QueryException $e) {
            $this->assertSame(1, DB::table('g2g_field_meta')->count());
        }

        $migration->down();
        $this->assertFalse(Schema::hasTable('g2g_field_meta'));
        $migration->down();                                                     // a second undo is a no-op
    }

    public function test_the_preset_column_is_added_to_the_meta_table_once_and_removed_by_its_own_down(): void
    {
        $this->migration(self::META)->up();
        $before = Schema::getColumnListing('g2g_field_meta');
        DB::table('g2g_field_meta')->insert(['field_id' => 5, 'sensitive' => 1, 'section_key' => 'personal']);
        $migration = $this->migration(self::PRESET);

        $migration->up();
        $migration->up();

        $this->assertSame([...$before, 'preset'], Schema::getColumnListing('g2g_field_meta'));
        $row = DB::table('g2g_field_meta')->where('field_id', 5)->first();
        $this->assertNull($row->preset, 'no preset unless one is chosen');
        $this->assertSame(1, (int) $row->sensitive, 'the existing row is untouched');

        $migration->down();
        $this->assertSame($before, Schema::getColumnListing('g2g_field_meta'));
        $this->assertSame('personal', DB::table('g2g_field_meta')->where('field_id', 5)->value('section_key'), 'the row survived the round trip');
        $migration->down();                                                     // a second undo is a no-op
    }

    public function test_the_preset_migration_is_a_no_op_without_the_meta_table(): void
    {
        $migration = $this->migration(self::PRESET);

        $migration->up();
        $migration->down();

        $this->assertFalse(Schema::hasTable('g2g_field_meta'), 'it never creates the table it extends');
    }

    // --- 3. g2g_field_org_state -------------------------------------------------------------------------------------------------------------

    public function test_an_organisation_has_one_switch_per_offered_field_and_the_default_is_on(): void
    {
        $migration = $this->migration(self::ORG_STATE);

        $migration->up();
        $migration->up();

        $this->assertSame(
            ['id', 'field_id', 'sub_institute_id', 'enabled', 'updated_by', 'created_at', 'updated_at'],
            Schema::getColumnListing('g2g_field_org_state'),
        );

        DB::table('g2g_field_org_state')->insert(['field_id' => 7, 'sub_institute_id' => 6]);
        DB::table('g2g_field_org_state')->insert(['field_id' => 7, 'sub_institute_id' => 8, 'enabled' => 0]);   // another organisation, its own switch
        DB::table('g2g_field_org_state')->insert(['field_id' => 9, 'sub_institute_id' => 6]);                    // another field, same organisation
        $this->assertSame(1, (int) DB::table('g2g_field_org_state')->where('sub_institute_id', 6)->where('field_id', 7)->value('enabled'));

        try {
            DB::table('g2g_field_org_state')->insert(['field_id' => 7, 'sub_institute_id' => 6]);
            $this->fail('one organisation, one field: one switch');
        } catch (QueryException $e) {
            $this->assertSame(3, DB::table('g2g_field_org_state')->count());
        }

        $migration->down();
        $this->assertFalse(Schema::hasTable('g2g_field_org_state'));
    }

    // --- 4. tblfields_data.is_active --------------------------------------------------------------------------------------------------------

    public function test_every_existing_choice_becomes_active_and_down_removes_only_the_flag(): void
    {
        Schema::create('tblfields_data', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('field_id');
            $t->string('display_text')->nullable();
            $t->string('display_value')->nullable();
            $t->timestamp('created_on')->nullable();
        });
        DB::table('tblfields_data')->insert([['field_id' => 3, 'display_text' => 'A+', 'display_value' => 'a_pos'], ['field_id' => 3, 'display_text' => 'B+', 'display_value' => 'b_pos']]);
        $before = Schema::getColumnListing('tblfields_data');
        $migration = $this->migration(self::ACTIVE);

        $migration->up();
        $migration->up();

        $this->assertSame([...$before, 'is_active'], Schema::getColumnListing('tblfields_data'));
        $this->assertSame([1, 1], DB::table('tblfields_data')->orderBy('id')->pluck('is_active')->map(fn ($v) => (int) $v)->all(), 'nothing is hidden by the migration');
        $this->assertSame(['A+', 'B+'], DB::table('tblfields_data')->orderBy('id')->pluck('display_text')->all());

        $migration->down();
        $this->assertSame($before, Schema::getColumnListing('tblfields_data'));
        $this->assertSame(2, DB::table('tblfields_data')->count(), 'the choices survived the round trip');
    }

    public function test_the_active_flag_migration_is_a_no_op_without_the_options_table(): void
    {
        $migration = $this->migration(self::ACTIVE);

        $migration->up();
        $migration->down();

        $this->assertFalse(Schema::hasTable('tblfields_data'));
    }

    // --- 5. the hidden menu row and the administrators' rights ------------------------------------------------------------------------------

    private function menuWorld(): void
    {
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->bigIncrements('id');
            $t->string('menu_name')->nullable();
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->default(0);
            $t->string('page_type')->nullable();
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('menu_type')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->integer('can_view')->default(0);
            $t->integer('can_add')->default(0);
            $t->integer('can_edit')->default(0);
            $t->integer('can_delete')->default(0);
            $t->integer('dashboard_right')->default(0);
            $t->integer('is_mobile')->default(0);
            $t->timestamp('created_at')->nullable();
        });

        DB::table('tblmenumaster_g2g')->insert([['id' => 1, 'menu_name' => 'Organizational Management', 'parent_id' => 0, 'level' => 1, 'status' => 1, 'sort_order' => 1]]);
        DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'Communication', 'parent_id' => 1, 'level' => 2, 'access_link' => '/platform-services/communication', 'status' => 0, 'sort_order' => 4]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 10, 'sub_institute_id' => 6, 'name' => 'Administrator', 'role_key' => 'administrator'],
            ['id' => 11, 'sub_institute_id' => 7, 'name' => 'Admin', 'role_key' => null],            // an older profile with no role_key: the legacy name decides
            ['id' => 12, 'sub_institute_id' => 6, 'name' => 'HR Manager', 'role_key' => 'hr_manager'],
            ['id' => 13, 'sub_institute_id' => 6, 'name' => 'Employee', 'role_key' => 'employee'],
        ]);
    }

    private function menuId(): ?int
    {
        $id = DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/fields-configuration')->value('id');

        return $id === null ? null : (int) $id;
    }

    public function test_the_menu_row_is_a_hidden_leaf_under_the_central_root_granted_to_administrators_only(): void
    {
        $this->menuWorld();

        $this->migration(self::MENU)->up();

        $menu = DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/fields-configuration')->get();
        $this->assertCount(1, $menu);
        $this->assertSame('Field settings', $menu[0]->menu_name);
        $this->assertSame(1, (int) $menu[0]->parent_id);
        $this->assertSame(0, (int) $menu[0]->status, 'hidden: it is a right, not a sidebar entry');
        $this->assertSame(5, (int) $menu[0]->sort_order, 'after the last sibling under the root');

        $grants = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu[0]->id)->orderBy('profile_id')->get();
        $this->assertSame([10, 11], $grants->pluck('profile_id')->map(fn ($v) => (int) $v)->all(), 'both administrators (by role_key and by legacy name), nobody else');
        foreach ($grants as $grant) {
            $this->assertSame([1, 1, 1, 1], [(int) $grant->can_view, (int) $grant->can_add, (int) $grant->can_edit, (int) $grant->can_delete]);
        }
        $this->assertSame([6, 7], $grants->pluck('sub_institute_id')->map(fn ($v) => (int) $v)->all(), 'each grant is in its own profile\'s organisation');
    }

    public function test_the_menu_migration_never_overwrites_a_grant_somebody_already_set_and_is_safe_to_run_twice(): void
    {
        $this->menuWorld();
        $menuId = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Field settings', 'parent_id' => 1, 'level' => 2, 'access_link' => '/platform-services/fields-configuration', 'status' => 0, 'sort_order' => 9]);
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => 6, 'menu_id' => $menuId, 'profile_id' => 10, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $migration = $this->migration(self::MENU);

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/fields-configuration')->count(), 'found by access_link, never a second row');
        $this->assertSame($menuId, $this->menuId());
        $own = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', 10)->get();
        $this->assertCount(1, $own);
        $this->assertSame([1, 0, 0, 0], [(int) $own[0]->can_view, (int) $own[0]->can_add, (int) $own[0]->can_edit, (int) $own[0]->can_delete], 'a deliberate view-only grant is left alone');
        $this->assertSame(2, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->count(), 'the other administrator was topped up once');
    }

    public function test_the_menu_down_removes_the_row_and_the_administrators_grants_but_keeps_a_grant_somebody_else_added(): void
    {
        $this->menuWorld();
        $migration = $this->migration(self::MENU);
        $migration->up();
        $menuId = $this->menuId();

        $migration->down();
        $this->assertNull($this->menuId(), 'the row is gone');
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->count(), 'so are its grants');
        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/communication')->count(), 'a sibling row is untouched');

        // The same again, but an administrator of the organisation has since given the HR manager the right.
        $migration->up();
        $menuId = $this->menuId();
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => 6, 'menu_id' => $menuId, 'profile_id' => 12, 'can_view' => 1]);

        $migration->down();
        $this->assertSame($menuId, $this->menuId(), 'the row stays while somebody else holds a grant on it');
        $this->assertSame([12], DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->pluck('profile_id')->map(fn ($v) => (int) $v)->all(), 'only that grant is left');
    }

    public function test_the_menu_migration_is_a_no_op_without_the_menu_tables(): void
    {
        $migration = $this->migration(self::MENU);

        $migration->up();
        $migration->down();

        $this->assertFalse(Schema::hasTable('tblmenumaster_g2g'));
    }
}
