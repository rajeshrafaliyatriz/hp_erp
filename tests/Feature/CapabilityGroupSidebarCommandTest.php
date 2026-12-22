<?php

namespace Tests\Feature;

use App\Services\Lms\LmsSidebar;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `php artisan capability:group-sidebar` (14 Dec 2026): every capability screen goes under Capability Intelligence, in four folders and in plain words, without any profile losing a screen.
 *
 * Proved here: a dry run writes nothing; --apply creates the four folders, moves each listed row under its folder (parent, level, order), renames only the six listed rows, clears the icons
 * that were drawn as misplaced padding, and changes nothing else about a row (address and status stay); a profile that could view a moved screen gets the view-only right on the root and on
 * each folder that holds a screen it can view, stamped with its own organisation text; a profile that would be shown MORE than before, or that holds an individual deny, is BLOCKED and --apply
 * refuses until --accept-blocked; the check runs inside the transaction on the measured sidebar; it reaches the same shape from the flat list of the first version; a second run changes nothing;
 * --rollback puts the menu rows back and removes exactly the folders and rights it added; the LMS restructure no longer pulls the moved screens back.
 */
class CapabilityGroupSidebarCommandTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cap-sb-' . bin2hex(random_bytes(4));
        File::makeDirectory($this->storage . '/app', 0775, true);
        $this->app->useStoragePath($this->storage);

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('page_type')->nullable();
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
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
            $t->integer('can_view')->default(0);
            $t->integer('can_add')->default(0);
            $t->integer('can_edit')->default(0);
            $t->integer('can_delete')->default(0);
            $t->integer('dashboard_right')->default(0);
            $t->integer('is_mobile')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->string('created_at')->nullable();
            $t->string('right_view')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $m = fn (int $id, string $name, int $parent, int $level, string $link, int $sort, int $status = 1, ?string $icon = null) => ['id' => $id, 'menu_name' => $name, 'parent_id' => $parent, 'level' => $level, 'access_link' => $link, 'status' => $status, 'sort_order' => $sort, 'icon' => $icon];
        DB::table('tblmenumaster_g2g')->insert([
            $m(2, 'Capability Intelligence', 0, 1, '/module/capability-intelligence', 2),
            $m(37, 'Dashboard', 2, 2, '/module/capability-intelligence/dashboard', 1),
            $m(223, 'Capability Library', 2, 2, '/module/capability-intelligence/capability-library', 2),
            $m(34, 'Competency Library', 2, 2, '/module/capability-intelligence/competency-library', 3),
            $m(154, 'Competency Framework', 2, 2, '/module/capability-intelligence/competency-framework', 4),
            $m(43, 'Capability Explorer', 2, 2, '/module/capability-intelligence/capability-explorer', 5),
            $m(208, 'Audit & Activity Center', 2, 2, '/module/capability-intelligence/audit', 6),
            $m(332, 'Platform Services', 2, 2, '/platform-services/workflow?module=competency', 7, 0),
            $m(3, 'Talent Management', 0, 1, '/module/talent-management', 3),
            $m(46, 'Talent Dashboard', 3, 2, '/module/talent-management/talent-dashboard', 1),
            $m(156, 'Employee Profiles', 3, 2, '/module/talent-management/employee-profiles', 4),
            $m(157, 'Development & Career Paths', 3, 2, '/module/talent-management/development-and-career-paths', 6),
            $m(158, 'Certifications', 3, 2, '/module/talent-management/certifications', 7),
            $m(401, 'My Certifications', 3, 2, '/module/talent-management/my-certifications', 8, 1, 'BadgeCheck'),
            $m(404, 'My Capability', 3, 2, '/module/talent-management/my-capability', 9, 1, 'Target'),
            $m(303, 'Capability Progress', 3, 2, '/module/talent-management/capability-progress', 10),
            $m(4, 'LMS', 0, 1, '/module/lms', 4),
            $m(74, 'Learn', 4, 2, '/module/lms/learning', 1),
            $m(80, 'Overview', 74, 3, '/module/lms/learning/learning-dashboard', 1),
            $m(301, 'My Competency Assessment', 74, 3, '/module/lms/learning/my-assessment', 7, 1, 'ClipboardCheck'),
            $m(75, 'Training Operations', 4, 2, '/module/lms/training-and-records', 3),
            $m(81, 'Assignments', 75, 3, '/module/lms/training-and-records/assignments', 1),
            $m(475, 'Capability Gap Inbox', 75, 3, '/module/lms/training-and-records/capability-gap-inbox', 2),
            $m(155, 'Competency Assessments', 4, 2, '/module/lms/assessments', 9),
        ]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 10, 'name' => 'Admin', 'sub_institute_id' => '6'],
            ['id' => 11, 'name' => 'Executive', 'sub_institute_id' => '6'],
            ['id' => 12, 'name' => 'Reporting Manager', 'sub_institute_id' => '6'],
            ['id' => 13, 'name' => 'Admin of another organisation', 'sub_institute_id' => '13'],
            ['id' => 14, 'name' => 'Auditor', 'sub_institute_id' => '6'],
            ['id' => 15, 'name' => 'Recruiter', 'sub_institute_id' => '6'],
            ['id' => 16, 'name' => 'Nothing here', 'sub_institute_id' => '6'],
        ]);

        $allMenus = [2, 37, 223, 34, 154, 43, 208, 3, 46, 156, 157, 158, 401, 404, 303, 4, 74, 80, 301, 75, 81, 475, 155];
        $rights = [];
        $next = 1;
        $add = function (int $profile, int $menu, int $view = 1, ?string $deny = null, string $stamp = '6') use (&$rights, &$next) {
            $rights[] = ['id' => $next++, 'menu_id' => $menu, 'profile_id' => $profile, 'can_view' => $view, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => $stamp, 'right_view' => $deny];
        };
        foreach ($allMenus as $id) {
            $add(10, $id);
        }
        // 11 "Executive": the Talent module and two self-service screens, NO right on the Capability Intelligence root
        foreach ([3, 401, 404] as $id) {
            $add(11, $id);
        }
        // 12 already holds the root and My Capability
        foreach ([2, 3, 404] as $id) {
            $add(12, $id);
        }
        // 13 holds the Dashboard (a screen directly under the root) and My Competency Assessment but no root: the root right it needs for the second would also reveal the Dashboard
        foreach ([37, 4, 74, 301] as $id) {
            $add(13, $id, 1, null, '13');
        }
        // 14 holds My Capability, and an individual DENY on the root
        foreach ([3, 404] as $id) {
            $add(14, $id);
        }
        $add(14, 2, 0, 'deny');
        // 15 holds My Capability and a root row that is switched off (no deny)
        foreach ([3, 404] as $id) {
            $add(15, $id);
        }
        $add(15, 2, 0);
        DB::table('tblgroupwise_rights_g2g')->insert($rights);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function sidebar(array $options = []): array
    {
        $code = Artisan::call('capability:group-sidebar', $options);

        return [$code, Artisan::output()];
    }

    private function menu(): array
    {
        return DB::table('tblmenumaster_g2g')->orderBy('id')->get()->map(fn ($x) => (array) $x)->keyBy('id')->all();
    }

    private function rights(): array
    {
        return DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($x) => (array) $x)->all();
    }

    /** The screens a profile's sidebar shows, by the sidebar's own rule, on the rows as they are now. */
    private function screens(int $profile): array
    {
        $rows = LmsSidebar::rows(DB::connection());
        $tenant = (int) DB::table('tbluserprofilemaster')->where('id', $profile)->value('sub_institute_id');
        $held = LmsSidebar::held(DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->orderBy('id')->get()->map(fn ($x) => (array) $x)->all(), $tenant);
        $leaves = [];
        foreach ($rows as $row) {
            if ((int) $row['parent_id'] === 0) {
                $leaves += LmsSidebar::visible($rows, $held, $tenant, (int) $row['id'])['leaves'];
            }
        }
        $ids = array_keys($leaves);
        sort($ids);

        return $ids;
    }

    private function folderId(string $link): int
    {
        return (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id');
    }

    /** The shape the sidebar must have in the end: label per level, in display order. */
    private function tree(): array
    {
        $rows = collect($this->menu())->where('status', 1);
        $walk = function (int $parent) use (&$walk, $rows): array {
            $out = [];
            foreach ($rows->where('parent_id', $parent)->sortBy('sort_order') as $row) {
                $kids = $walk((int) $row['id']);
                $out[(string) $row['menu_name']] = $kids === [] ? null : $kids;
            }

            return $out;
        };

        return $walk(2);
    }

    private const FINAL = [
        'Dashboard' => null,
        'Capability Model' => ['Roles, Tasks & Skills' => null, 'Competencies' => null, 'Frameworks & Requirements' => null, 'Role Explorer' => null],
        'Assess & Review' => ['Competency Assessments' => null, 'Employee Profiles' => null, 'Capability Progress' => null],
        'Gaps & Development' => ['Gap Inbox' => null, 'Development & Career Paths' => null, 'Certifications' => null],
        'Approvals & Audit Trail' => null,
        'My Growth' => ['My Capability' => null, 'My Competency Assessment' => null, 'My Certifications' => null],
    ];

    public function test_a_dry_run_writes_nothing_and_says_who_is_blocked(): void
    {
        $menu = $this->menu();
        $rights = $this->rights();

        [$code, $out] = $this->sidebar();

        $this->assertSame(0, $code, $out);
        $this->assertSame($menu, $this->menu());
        $this->assertSame($rights, $this->rights());
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertStringContainsString('new folder "Capability Model"', $out);
        $this->assertStringContainsString('BLOCKED profile 13', $out);
        $this->assertStringContainsString('would also reveal Dashboard', $out);
        $this->assertStringContainsString('BLOCKED profile 14', $out);
        $this->assertStringContainsString('individual deny', $out);
        $this->assertSame([], glob($this->storage . '/app/capability-sidebar/*') ?: [], 'a dry run saves no before-image');
    }

    public function test_apply_is_refused_while_a_profile_would_lose_a_screen(): void
    {
        $menu = $this->menu();
        $rights = $this->rights();

        [$code, $out] = $this->sidebar(['--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Refusing to apply', $out);
        $this->assertSame($menu, $this->menu());
        $this->assertSame($rights, $this->rights());
    }

    public function test_apply_builds_the_four_folders_in_order_and_changes_nothing_else_about_a_row(): void
    {
        $before = $this->menu();
        $screens = [];
        foreach ([10, 11, 12, 15] as $p) {
            $screens[$p] = $this->screens($p);
        }

        [$code, $out] = $this->sidebar(['--apply' => true, '--accept-blocked' => true, '--accept-reveals' => true]);

        $this->assertSame(0, $code, $out);
        $after = $this->menu();
        $this->assertSame(self::FINAL, $this->tree());

        // levels: the root is 1, a folder and a direct screen are 2, a screen inside a folder is 3
        foreach (['/module/capability-intelligence/dashboard' => 2, '/module/capability-intelligence/audit' => 2, '/module/talent-management/my-capability' => 3, '/module/lms/assessments' => 3] as $link => $level) {
            $this->assertSame($level, (int) collect($after)->firstWhere('access_link', $link)['level'], $link);
        }
        foreach (['capability-model', 'assess-and-review', 'gaps-and-development', 'my-growth'] as $slug) {
            $folder = collect($after)->firstWhere('access_link', '/module/capability-intelligence/' . $slug);
            $this->assertSame([2, 2, 1, null, null], [(int) $folder['parent_id'], (int) $folder['level'], (int) $folder['status'], $folder['page_type'], $folder['sub_institute_id']], $slug);
        }

        // nothing else about an existing row changed: address and status stay; the icons that were drawn as padding are gone; only the six listed rows were renamed
        foreach ($before as $id => $row) {
            $this->assertSame($row['access_link'], $after[$id]['access_link'], "address of {$id}");
            $this->assertSame($row['status'], $after[$id]['status'], "status of {$id}");
            if (! in_array($id, [223, 34, 154, 43, 208, 475], true)) {
                $this->assertSame($row['menu_name'], $after[$id]['menu_name'], "name of {$id}");
            }
        }
        foreach ([401, 404, 301] as $id) {
            $this->assertContains($after[$id]['icon'], [null, ''], "icon of {$id}");
        }
        $this->assertSame($before[332], $after[332], 'the hidden Platform Services row is never touched');
        $this->assertSame($before[46], $after[46], 'Talent Dashboard stays in Talent Management');
        $this->assertSame($before[81], $after[81], 'Assignments stays in the LMS');

        // the rights: 11 gets the root and My Growth, 12 only My Growth, 15's switched-off root row is switched on, a deny is never touched
        $rights = collect($this->rights());
        $mine = fn (int $profile, int $menu) => $rights->where('profile_id', $profile)->where('menu_id', $menu)->all();
        $myGrowth = $this->folderId('/module/capability-intelligence/my-growth');
        $this->assertCount(1, $mine(11, 2));
        $this->assertCount(1, $mine(11, $myGrowth));
        $this->assertCount(0, $mine(11, $this->folderId('/module/capability-intelligence/capability-model')), 'a profile gets a folder only if it can view a screen inside');
        $this->assertCount(1, $mine(12, $myGrowth));
        $row = array_values($mine(11, $myGrowth))[0];
        $this->assertSame([1, 0, 0, 0, 0], [(int) $row['can_view'], (int) $row['can_add'], (int) $row['can_edit'], (int) $row['can_delete'], (int) $row['dashboard_right']]);
        $this->assertSame('6', (string) $row['sub_institute_id']);
        $this->assertSame(1, (int) array_values($mine(15, 2))[0]['can_view']);
        $this->assertSame('deny', array_values($mine(14, 2))[0]['right_view'], 'an individual deny is never touched');

        // measured on the real rows: nobody who was not accepted lost a screen
        foreach ($screens as $p => $was) {
            $this->assertSame([], array_values(array_diff($was, $this->screens($p))), "profile {$p} lost a screen");
        }
        $this->assertTrue(is_file(glob($this->storage . '/app/capability-sidebar/*.json')[0]), 'the before-image was saved');
    }

    public function test_it_reaches_the_same_shape_from_the_flat_list_of_the_first_version(): void
    {
        // the state the first version of this command left on both databases: fifteen rows directly under the root, the three "My" rows still carrying an icon
        $order = ['dashboard', 'capability-library', 'competency-library', 'competency-framework', 'capability-explorer'];
        foreach (DB::table('tblmenumaster_g2g')->whereIn('id', [156, 155, 475, 157, 303, 158, 404, 301, 401])->get() as $row) {
            DB::table('tblmenumaster_g2g')->where('id', $row->id)->update(['parent_id' => 2, 'level' => 2, 'sort_order' => 20 + (int) $row->id]);
        }
        $this->assertNotEmpty($order);

        [$code, $out] = $this->sidebar(['--apply' => true, '--accept-blocked' => true, '--accept-reveals' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(self::FINAL, $this->tree());
    }

    public function test_accept_reveals_gives_the_right_where_the_only_obstacle_is_a_screen_the_profile_already_holds(): void
    {
        $was13 = $this->screens(13);

        [$code, $out] = $this->sidebar(['--accept-reveals' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ALSO SHOWS Dashboard', $out);
        $this->assertStringNotContainsString('BLOCKED profile 13', $out);
        $this->assertStringContainsString('BLOCKED profile 14', $out, 'an individual deny always blocks');

        [$refused] = $this->sidebar(['--apply' => true, '--accept-reveals' => true]);
        $this->assertSame(1, $refused);
        [$done, $out2] = $this->sidebar(['--apply' => true, '--accept-reveals' => true, '--accept-blocked' => true]);
        $this->assertSame(0, $done, $out2);

        $now13 = $this->screens(13);
        $this->assertSame([], array_values(array_diff($was13, $now13)), 'profile 13 lost nothing');
        $this->assertContains(37, $now13, 'and it now shows the Dashboard it holds a view right on');
        $this->assertContains(301, $now13);
        $root = collect($this->rights())->where('profile_id', 13)->where('menu_id', 2)->first();
        $this->assertSame('13', (string) $root['sub_institute_id'], 'stamped with the organisation text of the profile itself');
        $this->assertSame([1, 0, 0, 0], [(int) $root['can_view'], (int) $root['can_add'], (int) $root['can_edit'], (int) $root['can_delete']]);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->sidebar(['--apply' => true, '--accept-blocked' => true, '--accept-reveals' => true]);
        $menu = $this->menu();
        $rights = $this->rights();

        [$code, $out] = $this->sidebar(['--apply' => true, '--accept-blocked' => true, '--accept-reveals' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($menu, $this->menu());
        $this->assertSame($rights, $this->rights());
    }

    public function test_rollback_puts_the_menu_and_the_rights_back_exactly_and_removes_the_folders(): void
    {
        $menu = $this->menu();
        $rights = $this->rights();
        $this->sidebar(['--apply' => true, '--accept-blocked' => true, '--accept-reveals' => true]);
        $this->assertNotSame($menu, $this->menu());
        $file = glob($this->storage . '/app/capability-sidebar/*.json')[0];

        [$code, $out] = $this->sidebar(['--rollback' => $file]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('UNDONE', $out);
        $this->assertSame($menu, $this->menu());
        $this->assertSame($rights, $this->rights());
    }

    public function test_the_lms_restructure_does_not_pull_the_moved_screens_back_into_the_lms(): void
    {
        $this->sidebar(['--apply' => true, '--accept-blocked' => true, '--accept-reveals' => true]);

        $plan = LmsSidebar::plan(LmsSidebar::rows(DB::connection()));

        $this->assertNull($plan['error']);
        foreach (['/module/lms/assessments', '/module/lms/learning/my-assessment', '/module/lms/training-and-records/capability-gap-inbox'] as $link) {
            $this->assertSame('moved to Capability Intelligence', $plan['skipped'][$link] ?? null, $link);
            foreach ($plan['updates'] as $update) {
                $this->assertNotSame($link, $update['link'], 'the LMS plan must not move ' . $link . ' back');
            }
        }
    }

    public function test_a_rollback_of_a_file_this_command_did_not_write_is_refused(): void
    {
        $file = $this->storage . '/not-mine.json';
        file_put_contents($file, json_encode(['format' => 'something-else', 'menu' => []]));

        [$code] = $this->sidebar(['--rollback' => $file]);

        $this->assertSame(2, $code);
    }

    public function test_a_connection_that_does_not_exist_is_refused(): void
    {
        [$code] = $this->sidebar(['--connection' => 'no-such-connection']);

        $this->assertSame(2, $code);
    }
}
