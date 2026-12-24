<?php

namespace Tests\Feature\SupportProjects;

use App\Models\tblmenumaster_g2gModel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * WP-A2: the three migrations of CONTRACT section 3, as the real files, on the PHPUnit database (sqlite). One test per property the migration promises: the columns and their defaults,
 * the keys, the re-run that changes nothing, the host that already has part of it, and a `down()` that takes back only what `up()` made.
 *
 * What PHPUnit cannot prove (the raw MariaDB branch of the first two files, MariaDB 10.1's refusals) is checked by the lead on dev and then on live with a zz_probe_ scratch copy first
 * (DB-RULES); this suite proves the sqlite branch and the logic that is the same on both.
 */
class SupportProjectsMigrationsTest extends TestCase
{
    use SupportProjectsWorld;

    private const COLUMNS_FILE = '2027_01_20_090000_add_support_project_columns_to_task_management_projects';

    private const TICKETS_FILE = '2027_01_20_090100_create_task_management_project_tickets_table';

    private const MENU_FILE = '2027_01_20_090200_add_support_projects_menu_row';

    /** The address of the menu row that migration 3 adds (and 2027_01_24 removes). */
    private const MENU_LINK = '/module/crm/support/projects';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'menus' => true, 'crm' => true]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function migration(string $file): object
    {
        return include base_path("database/migrations/{$file}.php");
    }

    /** @return list<string> */
    private function columnNames(string $table): array
    {
        return array_map(fn ($c) => $c['name'], Schema::getColumns($table));
    }

    /** @return array<string,array{columns:list<string>,unique:bool}> */
    private function indexes(string $table): array
    {
        $out = [];
        foreach (Schema::getIndexes($table) as $index) {
            $out[$index['name']] = ['columns' => $index['columns'], 'unique' => (bool) $index['unique']];
        }

        return $out;
    }

    // ── migration 1: the two columns ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_columns_migration_adds_kind_with_the_standard_default_and_a_nullable_parent_and_two_keys(): void
    {
        $before = $this->columnNames('task_management_projects');
        $this->assertNotContains('project_kind', $before);
        $existing = $this->project(['name' => 'A project that was there before']);

        $this->migration(self::COLUMNS_FILE)->up();

        $columns = collect(Schema::getColumns('task_management_projects'))->keyBy('name');
        $this->assertTrue($columns->has('project_kind') && $columns->has('parent_project_id'));
        $this->assertFalse($columns['project_kind']['nullable'], 'project_kind is NOT NULL');
        $this->assertTrue($columns['parent_project_id']['nullable'], 'parent_project_id may be empty');
        $this->assertSame(array_merge($before, ['project_kind', 'parent_project_id']), $this->columnNames('task_management_projects'), 'only the two columns were added, at the end');

        // The row that was there before reads STANDARD without having been touched, and has no parent.
        $row = $this->row('task_management_projects', $existing);
        $this->assertSame('STANDARD', $row->project_kind);
        $this->assertNull($row->parent_project_id);
        $this->assertSame('A project that was there before', $row->name);

        // A project inserted by code that has never heard of the column is a STANDARD one.
        $legacy = $this->project(['name' => 'Inserted by old code']);
        $this->assertSame('STANDARD', $this->row('task_management_projects', $legacy)->project_kind);

        $indexes = $this->indexes('task_management_projects');
        $this->assertSame(['sub_institute_id', 'project_kind'], $indexes['tm_projects_tenant_kind_idx']['columns']);
        $this->assertSame(['parent_project_id'], $indexes['tm_projects_parent_idx']['columns']);
        $this->assertFalse($indexes['tm_projects_tenant_kind_idx']['unique']);
        $this->assertFalse($indexes['tm_projects_parent_idx']['unique']);
        $this->assertArrayHasKey('tm_projects_tenant_code_unique', $indexes, 'the keys that were there stayed');
    }

    public function test_the_columns_migration_run_twice_changes_nothing_and_loses_no_data(): void
    {
        $migration = $this->migration(self::COLUMNS_FILE);
        $migration->up();
        $id = $this->project(['project_kind' => 'SUPPORT', 'parent_project_id' => null, 'name' => 'Kept']);
        $columns = $this->columnNames('task_management_projects');
        $indexes = $this->indexes('task_management_projects');

        $migration->up();
        $this->migration(self::COLUMNS_FILE)->up();

        $this->assertSame($columns, $this->columnNames('task_management_projects'));
        $this->assertSame($indexes, $this->indexes('task_management_projects'));
        $this->assertSame('SUPPORT', $this->row('task_management_projects', $id)->project_kind, 'the second run did not reset the kind');
    }

    public function test_a_host_that_already_has_the_columns_gets_only_the_missing_keys(): void
    {
        // A host that got the columns some other way and has neither key.
        Schema::table('task_management_projects', function ($table) {
            $table->string('project_kind', 20)->default('STANDARD');
            $table->unsignedBigInteger('parent_project_id')->nullable();
        });
        $id = $this->project(['project_kind' => 'SUPPORT']);
        $this->assertArrayNotHasKey('tm_projects_parent_idx', $this->indexes('task_management_projects'));

        $this->migration(self::COLUMNS_FILE)->up();

        $indexes = $this->indexes('task_management_projects');
        $this->assertArrayHasKey('tm_projects_tenant_kind_idx', $indexes);
        $this->assertArrayHasKey('tm_projects_parent_idx', $indexes);
        $this->assertSame(1, count(array_keys($this->columnNames('task_management_projects'), 'project_kind', true)), 'no second project_kind column');
        $this->assertSame('SUPPORT', $this->row('task_management_projects', $id)->project_kind);
    }

    public function test_the_columns_migration_down_removes_only_what_up_added(): void
    {
        $before = $this->columnNames('task_management_projects');
        $beforeIndexes = $this->indexes('task_management_projects');
        $id = $this->project(['name' => 'Survives']);
        $migration = $this->migration(self::COLUMNS_FILE);
        $migration->up();

        $migration->down();

        $this->assertSame($before, $this->columnNames('task_management_projects'), 'every original column is still there, in order');
        $this->assertSame($beforeIndexes, $this->indexes('task_management_projects'), 'the original keys are untouched and the two new ones are gone');
        $this->assertSame('Survives', $this->row('task_management_projects', $id)->name);

        // And down() on a host that never had them is quiet.
        $migration->down();
        $this->assertSame($before, $this->columnNames('task_management_projects'));
    }

    public function test_the_columns_migration_leaves_a_host_without_a_projects_table_alone(): void
    {
        Schema::dropIfExists('task_management_projects');

        $this->migration(self::COLUMNS_FILE)->up();
        $this->migration(self::COLUMNS_FILE)->down();

        $this->assertFalse(Schema::hasTable('task_management_projects'));
    }

    // ── migration 2: the ticket links ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_tickets_migration_creates_the_link_table_with_the_unique_key_and_no_foreign_keys(): void
    {
        $this->assertFalse(Schema::hasTable('task_management_project_tickets'));

        $this->migration(self::TICKETS_FILE)->up();

        $columns = collect(Schema::getColumns('task_management_project_tickets'))->keyBy('name');
        $this->assertSame(['id', 'sub_institute_id', 'project_id', 'ticket_id', 'created_by', 'created_at', 'updated_at'], $columns->keys()->all());
        $this->assertFalse($columns['sub_institute_id']['nullable'], 'the tenant is NOT NULL');
        $this->assertFalse($columns['project_id']['nullable']);
        $this->assertFalse($columns['ticket_id']['nullable']);
        $this->assertTrue($columns['created_by']['nullable']);
        $this->assertTrue($columns['created_at']['nullable'], 'NULL DEFAULT NULL timestamps (DB-RULES)');
        $this->assertTrue($columns['updated_at']['nullable']);
        $this->assertSame([], Schema::getForeignKeys('task_management_project_tickets'), 'no foreign keys on a new table (DB-RULES 5)');

        $indexes = $this->indexes('task_management_project_tickets');
        $this->assertTrue($indexes['tm_project_ticket_unique']['unique']);
        $this->assertSame(['sub_institute_id', 'ticket_id'], $indexes['tm_project_ticket_unique']['columns'], 'the tenant is in the unique key');
        $this->assertFalse($indexes['tm_project_ticket_project_idx']['unique']);
        $this->assertSame(['sub_institute_id', 'project_id'], $indexes['tm_project_ticket_project_idx']['columns']);
    }

    public function test_a_ticket_can_be_linked_to_one_project_only_within_its_organisation_and_the_database_says_so(): void
    {
        $this->migration(self::TICKETS_FILE)->up();
        $row = fn (int $tenant, int $project, int $ticket) => ['sub_institute_id' => $tenant, 'project_id' => $project, 'ticket_id' => $ticket, 'created_at' => now(), 'updated_at' => now()];

        DB::table('task_management_project_tickets')->insert($row(1, 10, 500));
        DB::table('task_management_project_tickets')->insert($row(1, 10, 501));   // another ticket, same project
        DB::table('task_management_project_tickets')->insert($row(2, 20, 500));   // the same ticket number in ANOTHER organisation is another ticket

        try {
            DB::table('task_management_project_tickets')->insert($row(1, 11, 500));   // the same ticket in a second project
            $this->fail('a ticket linked to two projects of one organisation must be refused by the unique key');
        } catch (QueryException $e) {
            $this->assertStringContainsString('UNIQUE', strtoupper($e->getMessage()));
        }

        $this->assertSame(3, DB::table('task_management_project_tickets')->count());
        $this->assertSame(10, (int) DB::table('task_management_project_tickets')->where('sub_institute_id', 1)->where('ticket_id', 500)->value('project_id'), 'the first link is the one that stands');
    }

    public function test_the_tickets_migration_run_twice_keeps_the_rows_and_down_drops_only_this_table(): void
    {
        $migration = $this->migration(self::TICKETS_FILE);
        $migration->up();
        DB::table('task_management_project_tickets')->insert(['sub_institute_id' => 1, 'project_id' => 1, 'ticket_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();
        $this->assertSame(1, DB::table('task_management_project_tickets')->count(), 'a host that has the table is left alone, rows and all');

        $migration->down();
        $this->assertFalse(Schema::hasTable('task_management_project_tickets'));
        $this->assertTrue(Schema::hasTable('task_management_projects'), 'no other table was touched');
        $this->assertTrue(Schema::hasTable('crm_tickets'));

        $migration->down();   // a second down() is quiet
        $this->assertFalse(Schema::hasTable('task_management_project_tickets'));
    }

    // ── migration 3: the menu row ────────────────────────────────────────────────────────────────────────────────────────────────────────

    private const ROOT = 456;

    private function menuRows(): array
    {
        return DB::table('tblmenumaster_g2g')->where('access_link', self::MENU_LINK)->get()->all();
    }

    private function leafId(): int
    {
        return (int) DB::table('tblmenumaster_g2g')->where('access_link', self::MENU_LINK)->value('id');
    }

    /** @return list<int> the profile ids that hold a rights row on the leaf */
    private function holders(): array
    {
        return DB::table('tblgroupwise_rights_g2g')->where('menu_id', $this->leafId())->orderBy('profile_id')->pluck('profile_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Organisation 6's profiles are tenant 1 here; the administrators are the privileged profiles of the world, plus one legacy profile whose NAME is the only thing that says administrator. */
    private function addLegacyAdministratorProfile(int $tenant): int
    {
        DB::table('tbluserprofilemaster')->insert(['id' => 97120 + $tenant, 'name' => 'Admin', 'role_key' => null, 'sub_institute_id' => $tenant]);

        return 97120 + $tenant;
    }

    public function test_the_menu_migration_adds_one_leaf_under_the_support_root_and_grants_only_the_administrators_of_the_organisations_that_see_the_root(): void
    {
        // The root as the two hosts have it: open for ONE organisation (here: 1), the others hold rights on it that nobody can use.
        DB::table('tblmenumaster_g2g')->where('id', self::ROOT)->update(['sub_institute_id' => (string) $this->T]);
        $legacy = $this->addLegacyAdministratorProfile($this->T);

        $this->migration(self::MENU_FILE)->up();

        $rows = $this->menuRows();
        $this->assertCount(1, $rows, 'exactly one leaf');
        $leaf = $rows[0];
        $this->assertSame('Support Projects', $leaf->menu_name);
        $this->assertSame(self::ROOT, (int) $leaf->parent_id, 'under the Support root');
        $this->assertSame(3, (int) $leaf->level, 'one level below the root (level 2)');
        $this->assertSame('page', $leaf->page_type);
        $this->assertSame(1, (int) $leaf->status);
        $this->assertSame('', (string) $leaf->sub_institute_id, 'the root decides who sees it, as for every Support leaf');
        $this->assertGreaterThan((int) DB::table('tblmenumaster_g2g')->where('parent_id', self::ROOT)->where('id', '<>', $leaf->id)->max('sort_order'), (int) $leaf->sort_order, 'last in the branch');

        // Granted: the administrator profile of the organisation that sees the root, and the legacy one of the same organisation. Nobody else.
        $this->assertSame([$this->P_PRIVILEGED, $legacy], $this->holders());
        $this->assertNotContains($this->P_OTHER_PRIVILEGED, $this->holders(), 'the other organisation cannot see the root, so its administrator is not granted');
        $this->assertNotContains($this->P_PLAIN, $this->holders(), 'a plain profile is granted by an administrator in Role and Permissions, never here');
        $grant = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $leaf->id)->where('profile_id', $this->P_PRIVILEGED)->first();
        $this->assertSame([1, 1, 1, 1], [(int) $grant->can_view, (int) $grant->can_add, (int) $grant->can_edit, (int) $grant->can_delete]);
        $this->assertSame((string) $this->T, (string) $grant->sub_institute_id);

        // The root and the other leaves were not touched: never grant an ancestor row.
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('menu_id', self::ROOT)->count());
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('menu_id', 457)->count());
        $this->assertSame((string) $this->T, (string) DB::table('tblmenumaster_g2g')->where('id', self::ROOT)->value('sub_institute_id'), 'the root is not rewritten');

        // The sidebar's own rule finds the leaf for the organisation that sees the root.
        $this->assertTrue(tblmenumaster_g2gModel::where('access_link', self::MENU_LINK)->visibleToTenant($this->T)->exists());
    }

    public function test_a_root_listed_for_several_organisations_grants_exactly_those_and_16_is_not_6(): void
    {
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 97131, 'name' => 'Admin', 'role_key' => $this->privilegedRoleKey(), 'sub_institute_id' => 6],
            ['id' => 97132, 'name' => 'Admin', 'role_key' => $this->privilegedRoleKey(), 'sub_institute_id' => 16],
            ['id' => 97133, 'name' => 'Admin', 'role_key' => $this->privilegedRoleKey(), 'sub_institute_id' => 7],
        ]);
        DB::table('tblmenumaster_g2g')->where('id', self::ROOT)->update(['sub_institute_id' => '6,7']);

        $this->migration(self::MENU_FILE)->up();

        $this->assertSame([97131, 97133], $this->holders(), 'organisations 6 and 7 are granted; 16 shares a prefix with 6 and is not');
    }

    public function test_a_root_open_to_everyone_grants_every_organisations_administrator(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', self::ROOT)->update(['sub_institute_id' => null]);

        $this->migration(self::MENU_FILE)->up();

        $this->assertSame([$this->P_PRIVILEGED, $this->P_OTHER_PRIVILEGED], $this->holders());
    }

    public function test_a_hidden_root_gets_the_leaf_and_nobody_is_granted_because_nobody_sees_the_branch(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', self::ROOT)->update(['status' => 0]);

        $this->migration(self::MENU_FILE)->up();

        $this->assertCount(1, $this->menuRows());
        $this->assertSame([], $this->holders());
    }

    public function test_a_host_without_the_support_branch_is_left_alone(): void
    {
        DB::table('tblmenumaster_g2g')->delete();
        $menuCount = DB::table('tblmenumaster_g2g')->count();
        $rightsCount = DB::table('tblgroupwise_rights_g2g')->count();

        $this->migration(self::MENU_FILE)->up();
        $this->migration(self::MENU_FILE)->down();

        $this->assertSame($menuCount, DB::table('tblmenumaster_g2g')->count());
        $this->assertSame($rightsCount, DB::table('tblgroupwise_rights_g2g')->count());
    }

    public function test_the_menu_migration_run_twice_makes_no_second_row_and_never_overwrites_a_right_somebody_set(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', self::ROOT)->update(['sub_institute_id' => '']);
        $this->migration(self::MENU_FILE)->up();
        // The administrator of organisation 1 narrowed their own profile's right to View only.
        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $this->leafId())->where('profile_id', $this->P_PRIVILEGED)->update(['can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $rights = DB::table('tblgroupwise_rights_g2g')->count();

        $this->migration(self::MENU_FILE)->up();

        $this->assertCount(1, $this->menuRows());
        $this->assertSame($rights, DB::table('tblgroupwise_rights_g2g')->count());
        $grant = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $this->leafId())->where('profile_id', $this->P_PRIVILEGED)->first();
        $this->assertSame([1, 0, 0, 0], [(int) $grant->can_view, (int) $grant->can_add, (int) $grant->can_edit, (int) $grant->can_delete], 'what the administrator set stands');
    }

    public function test_down_removes_the_row_and_its_administrator_grants_and_nothing_else(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', self::ROOT)->update(['sub_institute_id' => '']);
        $menuBefore = DB::table('tblmenumaster_g2g')->count();
        $this->migration(self::MENU_FILE)->up();

        $this->migration(self::MENU_FILE)->down();

        $this->assertSame([], $this->menuRows());
        $this->assertSame($menuBefore, DB::table('tblmenumaster_g2g')->count(), 'the siblings are all still there');
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->count());
    }

    public function test_down_keeps_the_row_when_a_profile_that_is_not_an_administrator_was_given_a_right_on_it(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', self::ROOT)->update(['sub_institute_id' => '']);
        $this->migration(self::MENU_FILE)->up();
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $this->leafId(), 'profile_id' => $this->P_PLAIN, 'can_view' => 1, 'sub_institute_id' => (string) $this->T]);

        $this->migration(self::MENU_FILE)->down();

        $this->assertCount(1, $this->menuRows(), 'the row stays so the grant still means something');
        $this->assertSame([$this->P_PLAIN], $this->holders(), 'the administrators\' grants are gone, the other profile\'s is not');
    }

    public function test_the_whole_set_builds_the_world_the_other_tests_stand_on(): void
    {
        // The three migrations of the episode and the one that took its objects out again (2027_01_24): the schema every host ends with.
        $this->runSupportMigrations();

        $this->assertNotContains('project_kind', $this->columnNames('task_management_projects'));
        $this->assertNotContains('parent_project_id', $this->columnNames('task_management_projects'));
        $this->assertFalse(Schema::hasTable('task_management_project_tickets'));
        $this->assertNull(DB::table('tblmenumaster_g2g')->where('access_link', self::MENU_LINK)->value('id'));
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->count(), 'and so are the rights that hung on it');
        $this->assertNotNull(DB::table('tblmenumaster_g2g')->where('access_link', '/module/crm/support/tickets')->value('id'), 'the Tickets row of the Support branch stays');
    }
}
