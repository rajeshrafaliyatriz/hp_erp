<?php

namespace Tests\Feature\OrgProfile;

use App\Http\Controllers\user\tblmenumasterG2gController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * 2027_01_27_110000_reorder_organisation_sidebar_rows: the eight Organization pages become one flat list. The migration itself runs here on in-memory sqlite; nothing touches a real host.
 *
 * The ids below are invented on purpose (the real ones differ between hosts, and the file must never use one). The replay the file uses to check who would lose or newly see an entry is proved
 * against the REAL controller: for every role and organisation of the world, before and after, what the controller serves equals what the replay builds.
 */
class SidebarReorderMigrationTest extends TestCase
{
    private const FILE = 'database/migrations/2027_01_27_110000_reorder_organisation_sidebar_rows.php';

    private const MODULE = '/module/organizational-management';

    private const ORDER = [
        '/module/organizational-management/organization-setup/organization-profile',
        '/module/organizational-management/organization-setup/department-management',
        '/module/organizational-management/organization-setup/centers',
        '/module/organizational-management/organization-setup/my-department-documents',
        '/module/organizational-management/user-management/employee-directory',
        '/module/organizational-management/user-management/role-and-permissions',
        '/module/organizational-management/compliance-and-discipline/compliance-library',
        '/module/organizational-management/compliance-and-discipline/disciplinary-library',
    ];

    private const FOLDERS = [
        '/module/organizational-management/organization-setup',
        '/module/organizational-management/user-management',
        '/module/organizational-management/compliance-and-discipline',
    ];

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();

        // visibleToTenant() uses MySQL's FIND_IN_SET: 1-based position of the whole item in a comma list, 0 when absent, NULL for a NULL list.
        DB::connection()->getPdo()->sqliteCreateFunction(
            'FIND_IN_SET',
            fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1),
            2
        );

        $this->imageDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'org-sidebar-test-'.bin2hex(random_bytes(4));
        putenv('ORG_SIDEBAR_IMAGE_DIR='.$this->imageDir);
        putenv('ORG_SIDEBAR_ACCEPT_REVEALS');

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->nullable();
            $t->string('page_type')->nullable();
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->tinyInteger('status')->default(1);
            $t->integer('sort_order')->nullable();
            $t->text('sub_institute_id')->nullable();
            $t->string('menu_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->tinyInteger('dashboard_right')->default(0);
            $t->tinyInteger('is_mobile')->default(0);
            $t->string('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->tinyInteger('right_view')->nullable();
            $t->tinyInteger('right_add')->nullable();
            $t->tinyInteger('right_edit')->nullable();
            $t->tinyInteger('right_delete')->nullable();
            $t->tinyInteger('right_dashboard')->nullable();
        });

        $this->seedMenu();
        $this->seedRights();
    }

    protected function tearDown(): void
    {
        putenv('ORG_SIDEBAR_IMAGE_DIR');
        putenv('ORG_SIDEBAR_ACCEPT_REVEALS');
        if (is_dir($this->imageDir)) {
            foreach (glob($this->imageDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->imageDir);
        }

        parent::tearDown();
    }

    // ── the move ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_eight_pages_become_one_flat_list_under_the_module_in_the_owners_order(): void
    {
        $this->migration()->up();

        $module = $this->row(701);
        foreach (self::ORDER as $i => $link) {
            $row = $this->byLink($link);
            $this->assertSame(701, (int) $row['parent_id'], "$link sits directly under the module row");
            $this->assertSame((int) $module['level'] + 1, (int) $row['level'], "$link is one level below the module row");
            $this->assertNull($row['icon'], "$link has no icon (the shell draws one only for a row directly under the module)");
            $this->assertSame(($i + 1) * 10, (int) $row['sort_order'], "$link is at its place in the order");
        }

        // What the Administrator is served: the eight pages in order, then what was not in the list, then the three folders.
        $served = $this->served(1, '6');
        $organisation = $this->organisation($served);
        $this->assertSame(
            [...self::ORDER, '/module/organizational-management/org-chart', ...self::FOLDERS],
            array_column($organisation['menus'], 'access_link')
        );
        $this->assertSame([], array_values(array_filter(array_column($organisation['menus'], 'icon'))), 'no entry of the list draws an icon');
    }

    public function test_it_writes_four_columns_and_nothing_else_and_never_an_id_or_a_status(): void
    {
        $before = $this->allMenu();
        $rightsBefore = $this->allRights();

        $this->migration()->up();

        $after = $this->allMenu();
        $this->assertCount(count($before), $after, 'no row added or removed');
        foreach ($before as $i => $row) {
            $now = $after[$i];
            foreach (['id', 'menu_name', 'page_type', 'access_link', 'status', 'sub_institute_id', 'menu_type', 'deleted_at', 'created_at', 'updated_at'] as $column) {
                $this->assertSame($row[$column], $now[$column], "{$row['access_link']}: $column is not this file's to change");
            }
        }
        $this->assertSame($rightsBefore, $this->allRights(), 'no right was added, removed or edited');

        $source = (string) file_get_contents(base_path(self::FILE));
        $this->assertDoesNotMatchRegularExpression('/->update\(\s*\[[^\]]*\bstatus\b/', $source, 'it never writes a status');
        $this->assertDoesNotMatchRegularExpression("/'(parent_id|id)'\s*=>\s*\d{2,}/", $source, 'no id is written into the file');
    }

    public function test_the_employee_directory_address_is_not_changed(): void
    {
        $this->migration()->up();

        $this->assertSame(
            '/module/organizational-management/user-management/employee-directory',
            $this->row(721)['access_link']
        );
        $this->assertSame(['/module/organizational-management/user-management/employee-directory'], array_column(
            array_filter($this->allMenu(), fn ($r) => $r['menu_name'] === 'Employee Directory'),
            'access_link'
        ));
    }

    public function test_the_three_folders_stay_with_their_status_and_rights_and_trail_the_list(): void
    {
        $this->migration()->up();

        foreach ([[710, 900], [720, 910], [730, 920]] as [$id, $order]) {
            $row = $this->row($id);
            $this->assertSame(701, (int) $row['parent_id'], 'still directly under the module row');
            $this->assertSame(1, (int) $row['status'], 'still active: a hidden row loses its rights at the next Role and Permissions save');
            $this->assertSame($order, (int) $row['sort_order']);
            $this->assertNull($row['icon']);
            $this->assertGreaterThan(0, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $id)->count(), 'the rights on the folder are still there');
        }
    }

    public function test_a_row_that_is_not_in_the_list_is_left_alone(): void
    {
        $before = $this->row(740);

        $this->migration()->up();

        $this->assertSame($before, $this->row(740));
        $this->assertSame($this->row(811), $this->row(811));
        $this->assertSame(801, (int) $this->row(811)['parent_id']);
    }

    // ── before-image and undo ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_saves_a_before_image_of_every_row_it_touches_before_changing_any(): void
    {
        $original = $this->allMenu();

        $this->migration()->up();

        $path = $this->imageDir.DIRECTORY_SEPARATOR.'organisation-sidebar-before-image.json';
        $this->assertFileExists($path);
        $image = json_decode((string) file_get_contents($path), true);

        $this->assertSame(['format', 'host', 'taken_at', 'links', 'menu_rows', 'rights_rows', 'others_fingerprint'], array_keys($image));
        $this->assertSame('organisation-sidebar-reorder-before-image/1', $image['format']);
        $this->assertSame(config('database.default'), $image['host']);
        $this->assertCount(11, $image['menu_rows'], 'the eight pages and the three folders');

        $touched = array_column($image['menu_rows'], 'id');
        sort($touched);
        $this->assertSame([710, 711, 712, 713, 714, 720, 721, 722, 730, 731, 732], $touched);
        foreach ($image['menu_rows'] as $imaged) {
            $row = current(array_filter($original, fn ($r) => (int) $r['id'] === (int) $imaged['id']));
            $this->assertEquals($row, $imaged, 'all columns of the row as it was');
        }
        $this->assertSame(array_keys($image['rights_rows'][0]), array_keys($this->allRights()[0]), 'the rights held on those rows, with all their columns');
        $this->assertSame(['menu', 'rights'], array_keys($image['others_fingerprint']));
        $this->assertSame(['n', 'crc'], array_keys($image['others_fingerprint']['menu']));
        $this->assertSame(count($original) - 11, $image['others_fingerprint']['menu']['n']);
        $this->assertSame(DB::table('tblgroupwise_rights_g2g')->count(), $image['others_fingerprint']['rights']['n']);
    }

    public function test_down_puts_every_row_back_exactly_and_files_the_image_away(): void
    {
        $original = $this->allMenu();
        $rights = $this->allRights();

        $this->migration()->up();
        $this->assertNotEquals($original, $this->allMenu());
        $this->migration()->down();

        $this->assertSame($original, $this->allMenu(), 'every column of every row is as it was');
        $this->assertSame($rights, $this->allRights());
        $this->assertFileDoesNotExist($this->imageDir.DIRECTORY_SEPARATOR.'organisation-sidebar-before-image.json');
        $this->assertCount(1, glob($this->imageDir.DIRECTORY_SEPARATOR.'*.restored-*.json'), 'the image is kept, filed as restored');

        $this->migration()->down();
        $this->assertSame($original, $this->allMenu(), 'a second down has nothing to do and does no harm');
    }

    public function test_down_without_an_image_refuses_plainly_when_the_rows_are_in_the_new_order(): void
    {
        $this->migration()->up();
        unlink($this->imageDir.DIRECTORY_SEPARATOR.'organisation-sidebar-before-image.json');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('before-image is not at');

        $this->migration()->down();
    }

    public function test_down_on_a_host_it_never_ran_on_does_nothing(): void
    {
        $original = $this->allMenu();

        $this->migration()->down();

        $this->assertSame($original, $this->allMenu());
    }

    public function test_an_image_taken_on_another_host_is_not_used(): void
    {
        $this->migration()->up();
        $path = $this->imageDir.DIRECTORY_SEPARATOR.'organisation-sidebar-before-image.json';
        $image = json_decode((string) file_get_contents($path), true);
        $image['host'] = 'some-other-host';
        file_put_contents($path, json_encode($image));
        $moved = $this->allMenu();

        try {
            $this->migration()->down();
            $this->fail('expected a refusal');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("not on '", $e->getMessage());
        }
        $this->assertSame($moved, $this->allMenu(), 'nothing was put back from a foreign image');
    }

    public function test_a_second_up_changes_nothing_and_keeps_the_first_image(): void
    {
        $this->migration()->up();
        $path = $this->imageDir.DIRECTORY_SEPARATOR.'organisation-sidebar-before-image.json';
        $image = file_get_contents($path);
        $moved = $this->allMenu();

        $this->migration()->up();

        $this->assertSame($moved, $this->allMenu());
        $this->assertSame($image, file_get_contents($path), 'the image of the original rows is not overwritten by a run that had nothing to do');
        $this->assertCount(1, glob($this->imageDir.DIRECTORY_SEPARATOR.'*'));
    }

    public function test_an_earlier_image_of_a_run_that_changed_nothing_does_not_block_a_retry(): void
    {
        $this->migration()->up();
        $path = $this->imageDir.DIRECTORY_SEPARATOR.'organisation-sidebar-before-image.json';
        $image = json_decode((string) file_get_contents($path), true);
        // put the rows back by hand, as if the earlier run had failed after saving its image
        foreach ($image['menu_rows'] as $row) {
            DB::table('tblmenumaster_g2g')->where('id', $row['id'])->update(array_intersect_key($row, array_flip(['sort_order', 'parent_id', 'level', 'icon'])));
        }

        $this->migration()->up();

        $this->assertSame(701, (int) $this->row(711)['parent_id']);
        $this->assertCount(1, glob($this->imageDir.DIRECTORY_SEPARATOR.'*.unused-*.json'));
        $this->assertFileExists($path);
    }

    public function test_an_image_of_an_applied_run_blocks_a_second_run_that_still_has_changes(): void
    {
        $this->migration()->up();
        DB::table('tblmenumaster_g2g')->where('id', 713)->update(['sort_order' => 35]);

        try {
            $this->migration()->up();
            $this->fail('expected a refusal');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('before-image from an earlier run', $e->getMessage());
        }
        $this->assertSame(35, (int) $this->row(713)['sort_order'], 'nothing was changed by the refused run');
    }

    public function test_when_the_image_cannot_be_written_nothing_changes(): void
    {
        $original = $this->allMenu();
        putenv('ORG_SIDEBAR_IMAGE_DIR='.base_path('composer.json').DIRECTORY_SEPARATOR.'not-a-folder');

        try {
            $this->migration()->up();
            $this->fail('expected a refusal');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Nothing was changed', $e->getMessage());
        }

        $this->assertSame($original, $this->allMenu());
    }

    // ── a host that differs from dev ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_link_that_is_not_on_the_host_is_skipped_and_the_rest_still_moves(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', 714)->delete();   // My Department Documents is not on this host

        $this->migration()->up();

        $this->assertSame(701, (int) $this->row(713)['parent_id']);
        $this->assertSame(701, (int) $this->row(722)['parent_id']);
        $this->assertNull(DB::table('tblmenumaster_g2g')->where('id', 714)->first());
    }

    public function test_a_host_without_the_module_row_is_left_alone(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', 701)->update(['access_link' => '/module/somewhere-else']);
        $original = $this->allMenu();

        $this->migration()->up();

        $this->assertSame($original, $this->allMenu());
        $this->assertDirectoryDoesNotExist($this->imageDir);
    }

    public function test_two_module_rows_with_the_same_address_stop_the_run(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => 702, 'menu_name' => 'Organization (copy)', 'parent_id' => 0, 'level' => 1, 'access_link' => self::MODULE, 'status' => 1, 'sort_order' => 9]);
        $original = $this->allMenu();

        try {
            $this->migration()->up();
            $this->fail('expected a refusal');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('more than one live row', $e->getMessage());
        }
        $this->assertSame($original, $this->allMenu());
    }

    public function test_a_soft_deleted_row_is_not_moved(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', 712)->update(['deleted_at' => '2026-12-01 10:00:00']);
        $before = $this->row(712);

        $this->migration()->up();

        $this->assertSame($before, $this->row(712));
        $this->assertSame(701, (int) $this->row(711)['parent_id']);
    }

    public function test_a_retired_row_that_is_still_there_is_not_touched(): void
    {
        DB::table('tblmenumaster_g2g')->insert([
            'id' => 760, 'menu_name' => 'Shift Master', 'parent_id' => 710, 'level' => 3, 'access_link' => '/module/organizational-management/organization-setup/shift-master',
            'icon' => 'mdi mdi-clock', 'status' => 1, 'sort_order' => 5,
        ]);
        $before = $this->row(760);

        $this->migration()->up();

        $this->assertSame($before, $this->row(760), 'the retired row is only looked for');
    }

    public function test_pretend_reads_and_writes_nothing(): void
    {
        $original = $this->allMenu();

        DB::pretend(fn () => $this->migration()->up());

        $this->assertSame($original, $this->allMenu());
        $this->assertDirectoryDoesNotExist($this->imageDir);
    }

    public function test_a_host_without_the_menu_tables_is_left_alone(): void
    {
        Schema::drop('tblgroupwise_rights_g2g');

        $this->migration()->up();
        $this->migration()->down();

        $this->assertDirectoryDoesNotExist($this->imageDir);
    }

    // ── who sees what ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nobody_loses_an_entry_and_the_replay_says_so(): void
    {
        $this->addRevealProfile();
        $migration = $this->migration();
        $menu = $this->allMenu();
        $plan = $migration->plan($menu);

        $check = $migration->preflight($menu, $migration->applyChanges($menu, $plan['changes']), $this->allRights());

        $this->assertSame([], $check['lost']);
        $this->assertGreaterThan(5, $check['pairs']);
    }

    public function test_a_role_that_would_newly_see_a_page_stops_the_run_unless_it_is_accepted(): void
    {
        $this->addRevealProfile();
        $original = $this->allMenu();

        try {
            $this->migration()->up();
            $this->fail('expected a refusal');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('would newly see', $e->getMessage());
            $this->assertStringContainsString('profile 4 of organisation 7', $e->getMessage());
            $this->assertStringContainsString('ORG_SIDEBAR_ACCEPT_REVEALS=1', $e->getMessage());
        }
        $this->assertSame($original, $this->allMenu(), 'a refusal changes nothing');
        $this->assertDirectoryDoesNotExist($this->imageDir, 'and writes no image');

        putenv('ORG_SIDEBAR_ACCEPT_REVEALS=1');
        $this->migration()->up();

        $this->assertSame(701, (int) $this->row(713)['parent_id']);
        $this->assertSame(
            [self::MODULE, '/module/organizational-management/organization-setup/centers'],
            $this->migration()->moduleLinks($this->served(4, '7')),
            'the role that holds View on Centers and on the module now sees Centers'
        );
    }

    public function test_a_role_that_would_lose_an_entry_stops_the_run_even_when_accepting_reveals(): void
    {
        // Employee Directory sits under another module on this host; a role that holds View on that module and on the page, but not on the Organization module, would lose it.
        DB::table('tblmenumaster_g2g')->where('id', 721)->update(['parent_id' => 801, 'level' => 2]);
        $this->grant(8, [801, 811, 721], '6');
        putenv('ORG_SIDEBAR_ACCEPT_REVEALS=1');
        $original = $this->allMenu();

        try {
            $this->migration()->up();
            $this->fail('expected a refusal');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('would lose a menu entry', $e->getMessage());
            $this->assertStringContainsString('profile 8 of organisation 6', $e->getMessage());
        }

        $this->assertSame($original, $this->allMenu(), 'a refusal changes nothing');
        $this->assertDirectoryDoesNotExist($this->imageDir);
    }

    public function test_the_replay_equals_what_the_real_controller_serves_before_and_after(): void
    {
        $this->addRevealProfile();
        putenv('ORG_SIDEBAR_ACCEPT_REVEALS=1');
        $migration = $this->migration();

        $pairs = [[1, '6'], [2, '6'], [2, '9'], [3, '6'], [3, '7'], [4, '7'], [4, '6'], [5, '6'], [6, '6'], [7, '6'], [7, ''], [99, '6']];

        foreach (['before', 'after'] as $moment) {
            foreach ($pairs as [$profile, $tenant]) {
                $real = $this->served($profile, $tenant);
                $rights = array_values(array_filter($this->allRights(), fn ($r) => (int) $r['profile_id'] === $profile));
                $replay = $migration->served($this->allMenu(), $rights, $tenant);

                $this->assertEquals($real, $replay, "profile $profile in organisation '$tenant' $moment the move");
            }
            if ($moment === 'before') {
                $this->migration()->up();
            }
        }

        // The world is not trivial: somebody is served the module, somebody is served nothing of it, somebody is served the folders as pages.
        $this->assertNotSame([], $this->organisation($this->served(1, '6')));
        $this->assertSame([], $this->organisation($this->served(5, '6')));
    }

    public function test_a_page_restricted_to_some_organisations_stays_restricted(): void
    {
        $this->migration()->up();

        $documents = '/module/organizational-management/organization-setup/my-department-documents';
        $this->assertContains($documents, array_column($this->organisation($this->served(2, '6'))['menus'], 'access_link'));
        $this->assertContains($documents, array_column($this->organisation($this->served(2, '9'))['menus'], 'access_link'));
        $this->assertNotContains($documents, array_column($this->organisation($this->served(2, '7'))['menus'], 'access_link'), 'organisation 7 is not on the list of the row');
        $this->assertSame('6,9', DB::table('tblmenumaster_g2g')->where('id', 714)->value('sub_institute_id'));
    }

    // ── the world ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Ids are invented: the real ones differ from host to host and the file must not depend on them. */
    private function seedMenu(): void
    {
        $o = '/module/organizational-management';
        $rows = [
            [701, 'Organization', 0, 1, $o, 'mdi mdi-domain', 3, null],
            [710, 'Organization Setup', 701, 2, "$o/organization-setup", 'mdi mdi-cog-outline', 1, null],
            [711, 'Organization Profile', 710, 3, "$o/organization-setup/organization-profile", 'mdi mdi-domain', 1, null],
            [712, 'Department Management', 710, 3, "$o/organization-setup/department-management", 'mdi mdi-sitemap', 2, null],
            [713, 'Centers', 710, 3, "$o/organization-setup/centers", null, 3, null],
            [714, 'My Department Documents', 710, 3, "$o/organization-setup/my-department-documents", 'mdi mdi-file', 4, '6,9'],
            [720, 'User Management', 701, 2, "$o/user-management", 'mdi mdi-account-group', 2, null],
            [721, 'Employee Directory', 720, 3, "$o/user-management/employee-directory", 'mdi mdi-account-box', 1, null],
            [722, 'Role and Permissions', 720, 3, "$o/user-management/role-and-permissions", 'mdi mdi-shield', 2, null],
            [730, 'Compliance and Discipline', 701, 2, "$o/compliance-and-discipline", 'mdi mdi-scale-balance', 3, null],
            [731, 'Compliance Library', 730, 3, "$o/compliance-and-discipline/compliance-library", 'mdi mdi-book', 1, null],
            [732, 'Disciplinary Library', 730, 3, "$o/compliance-and-discipline/disciplinary-library", 'mdi mdi-gavel', 2, null],
            [740, 'Org Chart', 701, 2, "$o/org-chart", null, 95, null],
            [801, 'Sales', 0, 1, '/module/crm', 'mdi mdi-cash', 4, null],
            [811, 'Leads', 801, 2, '/module/crm/leads', null, 1, null],
        ];
        foreach ($rows as [$id, $name, $parent, $level, $link, $icon, $order, $tenants]) {
            DB::table('tblmenumaster_g2g')->insert([
                'id' => $id, 'menu_name' => $name, 'parent_id' => $parent, 'level' => $level, 'page_type' => 'page', 'access_link' => $link, 'icon' => $icon,
                'status' => 1, 'sort_order' => $order, 'sub_institute_id' => $tenants, 'menu_type' => null,
                'created_at' => '2026-09-07 13:35:22', 'updated_at' => '2026-09-07 13:35:22',
            ]);
        }
    }

    /** Roles of the world. 1 sees everything; 2 (HR) sees all but Role and Permissions; 3 only the profile page; 5 holds View on pages but not on the module; 6 has duplicate rows. */
    private function seedRights(): void
    {
        $all = [701, 710, 711, 712, 713, 714, 720, 721, 722, 730, 731, 732, 740, 801, 811];
        $this->grant(1, $all, '6', full: true);
        $this->grant(2, [701, 710, 711, 712, 713, 714, 720, 721, 730, 731, 732], null);
        $this->grant(2, [701, 710, 713], '6');
        $this->grant(3, [701, 710, 711, 801, 811], '6');
        $this->grant(5, [720, 721], '6');

        // Two rows for one page: the one stamped with the organisation wins, whichever came first.
        $this->grant(6, [701, 720], '6');
        DB::table('tblgroupwise_rights_g2g')->insert([
            ['menu_id' => 721, 'profile_id' => 6, 'can_view' => 0, 'sub_institute_id' => null],
            ['menu_id' => 721, 'profile_id' => 6, 'can_view' => 1, 'sub_institute_id' => '6'],
            ['menu_id' => 722, 'profile_id' => 6, 'can_view' => 1, 'sub_institute_id' => '6'],
            ['menu_id' => 722, 'profile_id' => 6, 'can_view' => 0, 'sub_institute_id' => null],
        ]);

    }

    /**
     * Roles that would newly see a page. 4: View on the module and on Centers, none on the folder that holds Centers. 7: View on the module and on three pages of two folders (the module
     * row and one page through rows with no organisation stamp), none on those folders.
     */
    private function addRevealProfile(): void
    {
        $this->grant(4, [701, 713], '7');
        $this->grant(7, [701, 711, 712, 731], null);
        $this->grant(7, [720, 721], '6');
    }

    private function grant(int $profile, array $menuIds, ?string $stamp, bool $full = false): void
    {
        foreach ($menuIds as $menuId) {
            DB::table('tblgroupwise_rights_g2g')->insert([
                'menu_id' => $menuId, 'profile_id' => $profile, 'can_view' => 1, 'can_add' => $full ? 1 : 0, 'can_edit' => $full ? 1 : 0, 'can_delete' => $full ? 1 : 0,
                'sub_institute_id' => $stamp, 'created_at' => '2026-09-07 13:35:22',
            ]);
        }
    }

    // ── reading ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function migration(): object
    {
        return require base_path(self::FILE);
    }

    private function row(int $id): array
    {
        return (array) DB::table('tblmenumaster_g2g')->where('id', $id)->first();
    }

    private function byLink(string $link): array
    {
        return (array) DB::table('tblmenumaster_g2g')->where('access_link', $link)->first();
    }

    private function allMenu(): array
    {
        return DB::table('tblmenumaster_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function allRights(): array
    {
        return DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** What the real controller serves a profile of an organisation: the same call the shell makes, with the token step stood in for. */
    private function served(int $profile, string $tenant): array
    {
        $controller = new class($profile, $tenant) extends tblmenumasterG2gController
        {
            public function __construct(private int $profileId, private string $tenant) {}

            protected function resolveApiIdentity(Request $request)
            {
                return ['user' => (object) ['user_profile_id' => $this->profileId], 'user_id' => 1, 'sub_institute_id' => $this->tenant];
            }
        };

        return json_decode($controller->displaySidebarMenu(new Request)->getContent(), true)['data'];
    }

    /** The Organization module's node of a served tree, or [] when the profile is not served the module. */
    private function organisation(array $served): array
    {
        foreach ($served as $module) {
            if ($module['access_link'] === self::MODULE) {
                return $module;
            }
        }

        return [];
    }
}
