<?php

namespace Tests\Feature\ProjectManagement;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\SupportProjects\SupportProjectsWorld;
use Tests\TestCase;

/**
 * 2027_01_24_090000_drop_support_projects_objects, as the real file, on the PHPUnit database (sqlite): the columns `project_kind` and `parent_project_id` of task_management_projects with
 * their two keys, the table task_management_project_tickets, and the menu row `/module/crm/support/projects` with its rights. One test per property the file promises: what it takes out,
 * what it keeps (every other column and row, every other menu row, every other table), the second run that changes nothing, the host that never had the objects, the row that still has
 * children, and a `down()` that puts back the columns, the keys and the empty ticket table and never the menu row.
 *
 * What PHPUnit cannot prove (the raw MariaDB branch: the one ALTER statement, the SHOW COLUMNS / SHOW INDEX guards, MariaDB 10.1's refusals) is checked by the lead on dev and then on live with
 * a zz_probe_ copy first (DB-RULES); this suite proves the sqlite branch and the logic that is the same on both.
 */
class DropSupportProjectsObjectsMigrationTest extends TestCase
{
    use SupportProjectsWorld;

    private const COLUMNS_FILE = '2027_01_20_090000_add_support_project_columns_to_task_management_projects';

    private const TICKETS_FILE = '2027_01_20_090100_create_task_management_project_tickets_table';

    private const MENU_FILE = '2027_01_20_090200_add_support_projects_menu_row';

    private const DROP_FILE = '2027_01_24_090000_drop_support_projects_objects';

    private const LINK = '/module/crm/support/projects';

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

    /** The host as the first release left it: the three migrations of the episode have run. */
    private function runTheThreeOldMigrations(): void
    {
        foreach ([self::COLUMNS_FILE, self::TICKETS_FILE, self::MENU_FILE] as $file) {
            $this->migration($file)->up();
        }
    }

    /** @return list<string> */
    private function columnNames(string $table): array
    {
        return array_map(fn ($c) => $c['name'], Schema::getColumns($table));
    }

    /** @return array<string,list<string>> index name => columns */
    private function indexes(string $table): array
    {
        $out = [];
        foreach (Schema::getIndexes($table) as $index) {
            $out[$index['name']] = $index['columns'];
        }

        return $out;
    }

    /** @return list<object> */
    private function menuRows(): array
    {
        return DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->get()->all();
    }

    private function rowsOf(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** A host as the first release left it, with the data the objects held and an unrelated menu row that has rights of its own. */
    private function populatedHost(): array
    {
        $this->runTheThreeOldMigrations();
        $main = $this->project(['name' => 'Main project']);
        $support = $this->project(['name' => 'A customer implementation', 'project_kind' => 'SUPPORT', 'parent_project_id' => $main, 'crm_organization_id' => $this->org()]);
        $ticket = $this->ticket();
        DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $support, 'ticket_id' => $ticket, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);

        // Another menu row and its rights, whose address is only look-alike of the one to delete.
        $other = DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Project look-alike', 'parent_id' => 456, 'level' => 3, 'page_type' => 'page', 'access_link' => self::LINK . '-archive', 'status' => 1, 'sort_order' => 9, 'sub_institute_id' => '']);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $other, 'profile_id' => $this->P_PLAIN, 'can_view' => 1, 'sub_institute_id' => (string) $this->T]);
        $this->grantMenu($this->P_PLAIN, '/module/crm/support/faq', ['view']);

        return ['main' => $main, 'support' => $support, 'ticket' => $ticket, 'other' => $other];
    }

    // ── up ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_up_drops_the_two_columns_their_keys_the_ticket_table_and_the_menu_row_with_its_rights_and_nothing_else(): void
    {
        $ids = $this->populatedHost();
        $this->assertContains('project_kind', $this->columnNames('task_management_projects'));
        $this->assertCount(1, $this->menuRows());
        $this->assertGreaterThan(0, DB::table('tblgroupwise_rights_g2g')->where('menu_id', (int) $this->menuRows()[0]->id)->count(), 'the old migration granted the administrators');

        $columnsBefore = array_values(array_diff($this->columnNames('task_management_projects'), ['project_kind', 'parent_project_id']));
        $projectsBefore = array_map(fn ($r) => array_diff_key($r, ['project_kind' => 1, 'parent_project_id' => 1]), $this->rowsOf('task_management_projects'));
        $menuBefore = DB::table('tblmenumaster_g2g')->where('access_link', '<>', self::LINK)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $leaf = (int) $this->menuRows()[0]->id;
        $rightsOfOthersBefore = DB::table('tblgroupwise_rights_g2g')->where('menu_id', '<>', $leaf)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $untouched = ['task' => $this->rowsOf('task'), 'crm_tickets' => $this->rowsOf('crm_tickets'), 'tbluser' => $this->rowsOf('tbluser'), 'task_management_project_tasks' => $this->rowsOf('task_management_project_tasks')];

        $this->migration(self::DROP_FILE)->up();

        // The columns and their keys.
        $this->assertSame($columnsBefore, $this->columnNames('task_management_projects'), 'every other column is there, in the same order');
        $indexes = $this->indexes('task_management_projects');
        $this->assertArrayNotHasKey('tm_projects_tenant_kind_idx', $indexes);
        $this->assertArrayNotHasKey('tm_projects_parent_idx', $indexes);
        $this->assertArrayHasKey('tm_projects_tenant_code_unique', $indexes, 'the keys that were there before the episode stay');
        // The rows: every project, every other value.
        $this->assertSame($projectsBefore, $this->rowsOf('task_management_projects'), 'every project row survives with every other column unchanged');
        $this->assertSame(['Main project', 'A customer implementation'], DB::table('task_management_projects')->orderBy('id')->pluck('name')->all());
        // The ticket table.
        $this->assertFalse(Schema::hasTable('task_management_project_tickets'));
        // The menu row and its rights; the rest of the menu is as it was.
        $this->assertSame([], $this->menuRows());
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $leaf)->count());
        $this->assertSame($menuBefore, DB::table('tblmenumaster_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'every other menu row, the Support root, Tickets and FAQ included, as it was');
        $this->assertSame($rightsOfOthersBefore, DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'every other right as it was');
        $this->assertNotNull($this->row('tblmenumaster_g2g', $ids['other']), 'a row with a look-alike address is not matched');
        // No other table.
        foreach ($untouched as $table => $rows) {
            $this->assertSame($rows, $this->rowsOf($table), $table);
        }
    }

    public function test_up_twice_changes_nothing(): void
    {
        $this->populatedHost();
        $migration = $this->migration(self::DROP_FILE);
        $migration->up();
        $columns = $this->columnNames('task_management_projects');
        $indexes = $this->indexes('task_management_projects');
        $projects = $this->rowsOf('task_management_projects');
        $menu = $this->rowsOf('tblmenumaster_g2g');
        $rights = $this->rowsOf('tblgroupwise_rights_g2g');

        $migration->up();
        $this->migration(self::DROP_FILE)->up();

        $this->assertSame($columns, $this->columnNames('task_management_projects'));
        $this->assertSame($indexes, $this->indexes('task_management_projects'));
        $this->assertSame($projects, $this->rowsOf('task_management_projects'));
        $this->assertSame($menu, $this->rowsOf('tblmenumaster_g2g'));
        $this->assertSame($rights, $this->rowsOf('tblgroupwise_rights_g2g'));
        $this->assertFalse(Schema::hasTable('task_management_project_tickets'));
    }

    public function test_a_host_that_never_had_the_objects_is_left_alone_without_an_error(): void
    {
        $this->project(['name' => 'Plain project']);
        $columns = $this->columnNames('task_management_projects');
        $projects = $this->rowsOf('task_management_projects');
        $menu = $this->rowsOf('tblmenumaster_g2g');

        $this->migration(self::DROP_FILE)->up();

        $this->assertSame($columns, $this->columnNames('task_management_projects'));
        $this->assertSame($projects, $this->rowsOf('task_management_projects'));
        $this->assertSame($menu, $this->rowsOf('tblmenumaster_g2g'));
    }

    public function test_a_host_that_has_only_part_of_the_objects_loses_only_those(): void
    {
        // The columns and the key of the kind, no parent column, no ticket table, no menu row.
        Schema::table('task_management_projects', function ($table) {
            $table->string('project_kind', 20)->default('STANDARD');
        });
        Schema::table('task_management_projects', function ($table) {
            $table->index(['sub_institute_id', 'project_kind'], 'tm_projects_tenant_kind_idx');
        });
        $id = $this->project(['name' => 'Kept', 'project_kind' => 'SUPPORT']);

        $this->migration(self::DROP_FILE)->up();

        $this->assertNotContains('project_kind', $this->columnNames('task_management_projects'));
        $this->assertArrayNotHasKey('tm_projects_tenant_kind_idx', $this->indexes('task_management_projects'));
        $this->assertSame('Kept', $this->row('task_management_projects', $id)->name);
    }

    public function test_a_menu_row_that_still_has_a_child_is_left_alone_and_the_rest_is_still_dropped(): void
    {
        $this->populatedHost();
        $leaf = (int) $this->menuRows()[0]->id;
        DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'A child', 'parent_id' => $leaf, 'level' => 4, 'page_type' => 'page', 'access_link' => '/module/crm/support/projects/child', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => '']);
        $rights = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $leaf)->count();

        $this->migration(self::DROP_FILE)->up();

        $this->assertCount(1, $this->menuRows(), 'deleting it would orphan the child');
        $this->assertSame($rights, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $leaf)->count(), 'and its rights stay with it');
        $this->assertNotContains('project_kind', $this->columnNames('task_management_projects'));
        $this->assertFalse(Schema::hasTable('task_management_project_tickets'));
    }

    // ── down ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_down_puts_the_columns_the_keys_and_the_empty_ticket_table_back_and_never_the_menu_row(): void
    {
        $this->populatedHost();
        $migration = $this->migration(self::DROP_FILE);
        $migration->up();
        $projectsBefore = $this->rowsOf('task_management_projects');
        $columnsBefore = $this->columnNames('task_management_projects');

        $migration->down();

        $columns = collect(Schema::getColumns('task_management_projects'))->keyBy('name');
        $this->assertSame(array_merge($columnsBefore, ['project_kind', 'parent_project_id']), $this->columnNames('task_management_projects'), 'only the two columns come back, at the end');
        $this->assertFalse($columns['project_kind']['nullable'], 'project_kind is NOT NULL');
        $this->assertSame('STANDARD', trim((string) $columns['project_kind']['default'], "'"), 'with the STANDARD default');
        $this->assertTrue($columns['parent_project_id']['nullable']);
        $indexes = $this->indexes('task_management_projects');
        $this->assertSame(['sub_institute_id', 'project_kind'], $indexes['tm_projects_tenant_kind_idx']);
        $this->assertSame(['parent_project_id'], $indexes['tm_projects_parent_idx']);
        // Every project is back as an ordinary one: the old values are not recoverable.
        foreach (DB::table('task_management_projects')->get() as $row) {
            $this->assertSame('STANDARD', $row->project_kind);
            $this->assertNull($row->parent_project_id);
        }
        $this->assertSame($projectsBefore, array_map(fn ($r) => array_diff_key($r, ['project_kind' => 1, 'parent_project_id' => 1]), $this->rowsOf('task_management_projects')));

        // The ticket table, empty, with the shape (and the unique key) the first release gave it.
        $this->assertTrue(Schema::hasTable('task_management_project_tickets'));
        $this->assertSame(['id', 'sub_institute_id', 'project_id', 'ticket_id', 'created_by', 'created_at', 'updated_at'], $this->columnNames('task_management_project_tickets'));
        $this->assertSame(0, DB::table('task_management_project_tickets')->count());
        $ticketIndexes = $this->indexes('task_management_project_tickets');
        $this->assertSame(['sub_institute_id', 'ticket_id'], $ticketIndexes['tm_project_ticket_unique']);
        $this->assertSame(['sub_institute_id', 'project_id'], $ticketIndexes['tm_project_ticket_project_idx']);

        // The menu row is NOT back (its way back is the before-image of support-projects:retire-menu).
        $this->assertSame([], $this->menuRows());
    }

    public function test_down_twice_and_down_on_a_host_that_has_some_of_it_adds_only_what_is_missing(): void
    {
        $migration = $this->migration(self::DROP_FILE);
        Schema::table('task_management_projects', function ($table) {
            $table->unsignedBigInteger('parent_project_id')->nullable();
        });
        $id = $this->project(['name' => 'Survives', 'parent_project_id' => 5]);

        $migration->down();
        $migration->down();

        $names = $this->columnNames('task_management_projects');
        $this->assertSame(1, count(array_keys($names, 'parent_project_id', true)), 'no second parent column');
        $this->assertSame(1, count(array_keys($names, 'project_kind', true)));
        $this->assertSame(5, (int) $this->row('task_management_projects', $id)->parent_project_id, 'what was there is not reset');
        $this->assertTrue(Schema::hasTable('task_management_project_tickets'));
    }

    // ── the file itself ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_file_sorts_after_the_three_it_undoes_and_does_not_use_the_guards_mariadb_10_1_refuses(): void
    {
        $files = array_map('basename', glob(base_path('database/migrations/*.php')));
        sort($files);
        $position = fn (string $file) => array_search($file . '.php', $files, true);

        foreach ([self::COLUMNS_FILE, self::TICKETS_FILE, self::MENU_FILE] as $undone) {
            $this->assertLessThan($position(self::DROP_FILE), $position($undone), "{$undone} runs first");
        }
        $this->assertGreaterThan('2027_01_23_100300_create_hrms_department_shift_defaults.php', self::DROP_FILE . '.php', 'and after the newest migration of the real repository when it was written (the shift tables, 22 Dec 2026)');

        // The code, comments removed (the docblock says what the file does NOT use).
        $code = '';
        foreach (token_get_all((string) file_get_contents(base_path('database/migrations/' . self::DROP_FILE . '.php'))) as $token) {
            if (is_array($token)) {
                if (! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $code .= $token[1];
                }
            } else {
                $code .= $token;
            }
        }
        $this->assertStringNotContainsString('ColumnExists', $code);
        $this->assertStringNotContainsString('->json(', $code);
        $this->assertSame(0, preg_match('/LIKE\s*\?/i', $code), 'no bound parameter in SHOW ... LIKE');
        $this->assertStringContainsString("SHOW COLUMNS FROM", $code);
    }
}
