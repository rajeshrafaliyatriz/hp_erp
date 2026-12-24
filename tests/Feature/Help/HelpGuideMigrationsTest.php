<?php

namespace Tests\Feature\Help;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The three migrations of Help Guide / Support (contract 2), run on sqlite (the PHPUnit database). What sqlite cannot show (the raw MySQL / MariaDB 10.1 DDL) is pinned by reading
 * the migration's own text: engine, charset, no JSON, no foreign key, every indexed varchar within the 767-byte prefix of the Compact row format (191 characters).
 *
 * EXPECTED, written before the assertions:
 *   tables      `up()` makes the table with the contract's columns; a second `up()` changes nothing; `down()` drops exactly that table
 *   menu row    a hidden leaf (status 0, level 2, parent 1) named "Help Guide" at /platform-services/help-guide, found by link
 *   rights      every profile that exists gets VIEW; administrator profiles also get ADD, EDIT and DELETE; a deleted profile gets nothing; a profile that already has a row on this menu is left
 *               exactly as it is; a second `up()` adds nothing and a profile made since is picked up
 *   down()      removes exactly the rights `up()` wrote, only while they still have the flags that were written (an administrator's later change is theirs), and the row only when `up()`
 *               made it and nothing else grants on it; with no snapshot it removes the administrators' full grant only
 */
class HelpGuideMigrationsTest extends TestCase
{
    use BuildsHelpGuideWorld;

    private const ENTRIES = '2027_01_21_090000_create_help_guide_entries_table';

    private const EVENTS = '2027_01_21_090100_create_help_guide_events_table';

    private const MENU = '2027_01_21_090200_add_help_guide_menu_row';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHelpGuideWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownHelpGuideWorld();
        parent::tearDown();
    }

    private function migration(string $name): Migration
    {
        return require base_path("database/migrations/{$name}.php");
    }

    private function source(string $name): string
    {
        return (string) file_get_contents(base_path("database/migrations/{$name}.php"));
    }

    public function test_the_entries_table_has_the_contracts_columns_and_indexes_and_up_is_repeatable_and_down_removes_it(): void
    {
        $this->assertSame(
            ['id', 'document_id', 'scope', 'sub_institute_id', 'module_link', 'place_link', 'content_type', 'required_link', 'sort_order', 'status', 'summary', 'verified_commit', 'verified_at',
                'created_by', 'updated_by', 'created_at', 'updated_at', 'deleted_at'],
            Schema::getColumnListing('help_guide_entries')
        );

        $indexes = collect(Schema::getIndexes('help_guide_entries'))->mapWithKeys(fn ($i) => [$i['name'] => ['columns' => $i['columns'], 'unique' => $i['unique']]])->all();
        $this->assertSame(['columns' => ['status', 'scope', 'module_link'], 'unique' => false], $indexes['hg_entries_status_scope_module_idx']);
        $this->assertSame(['columns' => ['document_id'], 'unique' => false], $indexes['hg_entries_document_idx']);
        $this->assertSame(['columns' => ['sub_institute_id'], 'unique' => false], $indexes['hg_entries_org_idx']);
        $this->assertSame(['columns' => ['document_id', 'module_link', 'place_link'], 'unique' => true], $indexes['hg_entries_placement_unique']);
        $this->assertSame([], Schema::getForeignKeys('help_guide_entries'), 'no foreign key (DB-RULES 5)');

        DB::table('help_guide_entries')->insert(['document_id' => 1, 'scope' => 'tenant', 'sub_institute_id' => 1, 'module_link' => '/m', 'place_link' => '/m/p', 'content_type' => 'task']);
        $this->assertSame('draft', DB::table('help_guide_entries')->value('status'), 'the default status is draft');
        $this->assertSame(0, (int) DB::table('help_guide_entries')->value('sort_order'));
    }

    /** the unique key refuses the same document, module and place twice (two NULL places are a database's blind spot; the writer covers it, see HelpGuideWriteTest) */
    public function test_the_placement_key_is_unique_for_a_named_place(): void
    {
        $row = ['document_id' => 1, 'scope' => 'tenant', 'sub_institute_id' => 1, 'module_link' => '/m', 'place_link' => '/m/p', 'content_type' => 'task'];
        DB::table('help_guide_entries')->insert($row);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('help_guide_entries')->insert($row);
    }

    public function test_running_a_table_migration_twice_changes_nothing_and_down_drops_only_its_own_table(): void
    {
        DB::table('help_guide_entries')->insert(['document_id' => 1, 'scope' => 'tenant', 'sub_institute_id' => 1, 'module_link' => '/m', 'content_type' => 'task']);
        DB::table('help_guide_events')->insert(['kind' => 'open', 'sub_institute_id' => 1, 'user_id' => 1]);

        $this->migration(self::ENTRIES)->up();
        $this->migration(self::EVENTS)->up();
        $this->assertSame([1, 1], [DB::table('help_guide_entries')->count(), DB::table('help_guide_events')->count()], 'a host that has the tables is left alone');

        $this->migration(self::EVENTS)->down();
        $this->assertFalse(Schema::hasTable('help_guide_events'));
        $this->assertTrue(Schema::hasTable('help_guide_entries'));
        $this->assertTrue(Schema::hasTable('document_library'), 'nothing of the Document Library is touched');

        $this->migration(self::ENTRIES)->down();
        $this->assertFalse(Schema::hasTable('help_guide_entries'));

        $this->migration(self::ENTRIES)->up();
        $this->migration(self::EVENTS)->up();
        $this->assertTrue(Schema::hasTable('help_guide_entries') && Schema::hasTable('help_guide_events'));
    }

    public function test_the_events_table_has_the_contracts_columns_and_indexes(): void
    {
        $this->assertSame(['id', 'entry_id', 'kind', 'query', 'module_link', 'sub_institute_id', 'user_id', 'created_at'], Schema::getColumnListing('help_guide_events'));

        $indexes = collect(Schema::getIndexes('help_guide_events'))->mapWithKeys(fn ($i) => [$i['name'] => $i['columns']])->all();
        $this->assertSame(['kind', 'created_at'], $indexes['hg_events_kind_created_idx']);
        $this->assertSame(['entry_id'], $indexes['hg_events_entry_idx']);
        $this->assertSame([], Schema::getForeignKeys('help_guide_events'));
    }

    /** The raw DDL a MariaDB 10.1 host runs cannot be run here, so what matters about it is read from the text. */
    public function test_the_raw_ddl_is_what_the_old_server_and_db_rules_ask_for(): void
    {
        foreach ([self::ENTRIES, self::EVENTS] as $name) {
            $source = $this->source($name);
            preg_match('/CREATE TABLE `(\w+)` \((.*?)\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci\nSQL/s', $source, $match);
            $this->assertNotEmpty($match, "{$name}: the CREATE TABLE states engine, charset and collation");
            $ddl = $match[2];

            $this->assertDoesNotMatchRegularExpression('/\bJSON\b/i', $ddl, "{$name}: no JSON column on MariaDB 10.1");
            $this->assertStringNotContainsString('FOREIGN KEY', $ddl, "{$name}: no foreign keys (DB-RULES 5)");
            $this->assertStringNotContainsString('DEFAULT CURRENT_TIMESTAMP', $ddl, "{$name}: no implicit ON UPDATE on a host with explicit_defaults_for_timestamp OFF");
            $this->assertMatchesRegularExpression('/`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT/', $ddl);
            $this->assertMatchesRegularExpression('/`sub_institute_id` BIGINT UNSIGNED NOT NULL/', $ddl, "{$name}: the tenant column is BIGINT UNSIGNED NOT NULL");

            foreach (['created_at', 'updated_at', 'deleted_at', 'verified_at'] as $timestamp) {
                if (str_contains($ddl, "`{$timestamp}`")) {
                    $this->assertMatchesRegularExpression("/`{$timestamp}` TIMESTAMP NULL DEFAULT NULL/", $ddl, "{$name}: {$timestamp} is declared NULL DEFAULT NULL");
                }
            }

            // every varchar that is part of a key is at most 191 characters (767 bytes per column on the Compact row format)
            preg_match_all('/KEY `\w+` \(([^)]*)\)/', $ddl, $keys);
            $indexed = array_unique(array_merge(...array_map(fn ($list) => array_map(fn ($c) => trim($c, ' `'), explode(',', $list)), $keys[1])));
            foreach ($indexed as $column) {
                if (preg_match("/`{$column}` VARCHAR\((\d+)\)/", $ddl, $width)) {
                    $this->assertLessThanOrEqual(191, (int) $width[1], "{$name}: the indexed column {$column} is at most 191 characters");
                }
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------ the menu row

    /** Starts from a world where the Help row does not exist (the world ran the migration once, with nobody to grant). */
    private function withoutRow(): void
    {
        DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->delete();
        DB::table('tblgroupwise_rights_g2g')->delete();
        @unlink(rtrim((string) config('help_guides.work_dir'), '/\\') . DIRECTORY_SEPARATOR . 'menu-grant-sqlite.json');
    }

    /** @return array<string, int> the profiles by name */
    private function profiles(): array
    {
        $make = fn (string $name, string $role, int $org = 1, $deleted = null) => (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => $name, 'role_key' => $role, 'sub_institute_id' => $org, 'deleted_at' => $deleted]);

        return [
            'admin' => $make('Admin', 'administrator'), 'adminB' => $make('Admin', 'administrator', 2), 'hr' => $make('HR', 'hr_manager'), 'employee' => $make('Employee', 'employee'),
            'old' => $make('Old role', 'employee', 1, now()), 'set' => $make('Set by hand', 'employee'),
        ];
    }

    /** @return array{view: int, add: int, edit: int, delete: int}|null */
    private function rights(int $profile): ?array
    {
        $row = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $this->helpMenuId())->where('profile_id', $profile)->first();

        return $row === null ? null : ['view' => (int) $row->can_view, 'add' => (int) $row->can_add, 'edit' => (int) $row->can_edit, 'delete' => (int) $row->can_delete];
    }

    public function test_up_makes_a_hidden_leaf_and_gives_view_to_everybody_and_the_rest_to_administrators_only(): void
    {
        $this->withoutRow();
        $p = $this->profiles();

        $this->migration(self::MENU)->up();

        $row = DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->get();
        $this->assertCount(1, $row);
        $this->assertSame(['Help Guide', 1, 2, 0, null], [$row[0]->menu_name, (int) $row[0]->parent_id, (int) $row[0]->level, (int) $row[0]->status, $row[0]->sub_institute_id]);
        $menu = (int) $row[0]->id;

        $all = ['view' => 1, 'add' => 1, 'edit' => 1, 'delete' => 1];
        $viewOnly = ['view' => 1, 'add' => 0, 'edit' => 0, 'delete' => 0];
        $this->assertSame($all, $this->rights($p['admin']));
        $this->assertSame($all, $this->rights($p['adminB']), 'administrators of every organisation');
        $this->assertSame($viewOnly, $this->rights($p['hr']), 'HR is not an administrator: it opts in through Role and Permissions');
        $this->assertSame($viewOnly, $this->rights($p['employee']));
        $this->assertSame($viewOnly, $this->rights($p['set']));
        $this->assertNull($this->rights($p['old']), 'a deleted profile gets nothing');
        $this->assertSame(5, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->count());

        // a second run writes nothing more
        $this->migration(self::MENU)->up();
        $this->assertSame(5, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->count());
        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->count());

        // a profile made since is picked up by the next run, and nobody else is changed
        $late = (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Late', 'role_key' => 'employee', 'sub_institute_id' => 1]);
        $this->migration(self::MENU)->up();
        $this->assertSame($viewOnly, $this->rights($late));
        $this->assertSame($all, $this->rights($p['admin']));
    }

    public function test_a_row_somebody_already_set_is_never_overwritten_and_a_menu_row_that_was_there_is_used(): void
    {
        $this->withoutRow();
        $p = $this->profiles();
        $menu = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Help Guide', 'parent_id' => 1, 'level' => 2, 'access_link' => self::HELP, 'status' => 0]);
        // view denied on purpose, add given: a combination up() would never write
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $menu, 'profile_id' => $p['set'], 'can_view' => 0, 'can_add' => 1, 'sub_institute_id' => '1']);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $menu, 'profile_id' => $p['admin'], 'can_view' => 1, 'sub_institute_id' => '1']);

        $this->migration(self::MENU)->up();

        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->count(), 'the row that was there is used, not duplicated');
        $this->assertSame(['view' => 0, 'add' => 1, 'edit' => 0, 'delete' => 0], $this->rights($p['set']));
        $this->assertSame(['view' => 1, 'add' => 0, 'edit' => 0, 'delete' => 0], $this->rights($p['admin']), 'even the row an administrator already had is not widened');
        $this->assertSame(['view' => 1, 'add' => 1, 'edit' => 1, 'delete' => 1], $this->rights($p['adminB']));
    }

    public function test_the_snapshot_says_exactly_what_up_wrote(): void
    {
        $this->withoutRow();
        $p = $this->profiles();

        $this->migration(self::MENU)->up();

        $path = rtrim((string) config('help_guides.work_dir'), '/\\') . DIRECTORY_SEPARATOR . 'menu-grant-sqlite.json';
        $this->assertFileExists($path);
        $snapshot = json_decode((string) file_get_contents($path), true);
        $this->assertSame(['help-guide-menu-grant/1', 'sqlite', $this->helpMenuId(), true], [$snapshot['format'], $snapshot['connection'], $snapshot['menu_id'], $snapshot['menu_created']]);
        $this->assertEqualsCanonicalizing([$p['admin'], $p['adminB'], $p['hr'], $p['employee'], $p['set']], array_column($snapshot['rights'], 'profile_id'));
        $this->assertSame(['profile_id' => $p['admin'], 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1], collect($snapshot['rights'])->firstWhere('profile_id', $p['admin']));
    }

    public function test_down_removes_exactly_what_up_wrote_and_leaves_what_somebody_changed_since(): void
    {
        $this->withoutRow();
        $p = $this->profiles();
        $this->migration(self::MENU)->up();
        $menu = $this->helpMenuId();

        // an administrator gave the HR role edit afterwards, and a role of their own a row of its own
        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->where('profile_id', $p['hr'])->update(['can_edit' => 1]);
        $own = (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Made later', 'role_key' => 'employee', 'sub_institute_id' => 1]);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $menu, 'profile_id' => $own, 'can_view' => 1, 'sub_institute_id' => '1']);

        $this->migration(self::MENU)->down();

        $this->assertNull($this->rights($p['admin']));
        $this->assertNull($this->rights($p['adminB']));
        $this->assertNull($this->rights($p['employee']));
        $this->assertSame(['view' => 1, 'add' => 0, 'edit' => 1, 'delete' => 0], $this->rights($p['hr']), 'changed since: it is theirs now');
        $this->assertSame(['view' => 1, 'add' => 0, 'edit' => 0, 'delete' => 0], $this->rights($own), 'written by somebody else: not ours');
        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->count(), 'the row stays while anything else grants on it');
        $this->assertFileDoesNotExist(rtrim((string) config('help_guides.work_dir'), '/\\') . DIRECTORY_SEPARATOR . 'menu-grant-sqlite.json');

        // the snapshot is forgotten once used; with nothing granted on the row any more, a later down() (no snapshot to read) takes the row away
        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->delete();
        $this->migration(self::MENU)->down();
        $this->assertSame(0, DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->count());
    }

    public function test_down_with_nothing_changed_leaves_the_menu_as_it_was_and_a_row_that_was_there_before_stays(): void
    {
        $this->withoutRow();
        $this->profiles();
        $this->migration(self::MENU)->up();
        $this->migration(self::MENU)->down();

        $this->assertSame(0, DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->count());
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->count());

        // the row existed already (made by hand, say): up() uses it and down() does not delete it
        DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'Help Guide', 'parent_id' => 1, 'level' => 2, 'access_link' => self::HELP, 'status' => 0]);
        $this->migration(self::MENU)->up();
        $this->migration(self::MENU)->down();
        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->count());
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->count());
    }

    public function test_down_without_a_snapshot_removes_only_the_administrators_full_grant(): void
    {
        $this->withoutRow();
        $p = $this->profiles();
        $this->migration(self::MENU)->up();
        unlink(rtrim((string) config('help_guides.work_dir'), '/\\') . DIRECTORY_SEPARATOR . 'menu-grant-sqlite.json');

        $this->migration(self::MENU)->down();

        $this->assertNull($this->rights($p['admin']));
        $this->assertSame(['view' => 1, 'add' => 0, 'edit' => 0, 'delete' => 0], $this->rights($p['employee']), 'without a snapshot a view-only row cannot be told from one somebody made: left');
        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->count(), 'and so the row stays');
    }

    public function test_a_host_without_the_menu_table_is_left_alone(): void
    {
        Schema::drop('tblgroupwise_rights_g2g');
        Schema::drop('tblmenumaster_g2g');

        $this->migration(self::MENU)->up();
        $this->migration(self::MENU)->down();

        $this->assertFalse(Schema::hasTable('tblmenumaster_g2g'));
    }
}
