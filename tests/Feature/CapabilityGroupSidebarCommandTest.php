<?php

namespace Tests\Feature;

use App\Services\Lms\LmsSidebar;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `php artisan capability:group-sidebar` (14 Dec 2026): every capability screen goes under Capability Intelligence, in working order, without any profile losing a screen.
 *
 * Proved here: a dry run writes nothing; --apply moves each listed row under the root (parent, level, order) and nothing else about it (address and status stay); a profile that
 * could view a moved screen but not the root gets that one view right, stamped with its own organisation text; a profile that would be shown MORE than before, or that holds an
 * individual deny on the root, is BLOCKED and --apply refuses until --accept-blocked; the check runs inside the transaction on the measured sidebar; a second run changes nothing;
 * --rollback puts the menu rows back and removes exactly the rights it added.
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

        $m = fn (int $id, string $name, int $parent, int $level, string $link, int $sort, int $status = 1) => ['id' => $id, 'menu_name' => $name, 'parent_id' => $parent, 'level' => $level, 'access_link' => $link, 'status' => $status, 'sort_order' => $sort];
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
            $m(401, 'My Certifications', 3, 2, '/module/talent-management/my-certifications', 8),
            $m(404, 'My Capability', 3, 2, '/module/talent-management/my-capability', 9),
            $m(303, 'Capability Progress', 3, 2, '/module/talent-management/capability-progress', 10),
            $m(4, 'LMS', 0, 1, '/module/lms', 4),
            $m(74, 'Learn', 4, 2, '/module/lms/learning', 1),
            $m(80, 'Overview', 74, 3, '/module/lms/learning/learning-dashboard', 1),
            $m(301, 'My Competency Assessment', 74, 3, '/module/lms/learning/my-assessment', 7),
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
        // 13 holds the Capability Library and My Competency Assessment but no root: the root right would reveal the Library
        foreach ([223, 4, 74, 301] as $id) {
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
        $this->assertStringContainsString('BLOCKED profile 13', $out);
        $this->assertStringContainsString('would also reveal Capability Library', $out);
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

    public function test_apply_moves_the_rows_in_order_changes_only_parent_level_and_order_and_keeps_every_profile_whole(): void
    {
        $before = $this->menu();
        $screens = [];
        foreach ([10, 11, 12, 15] as $p) {
            $screens[$p] = $this->screens($p);
        }

        [$code, $out] = $this->sidebar(['--apply' => true, '--accept-blocked' => true]);

        $this->assertSame(0, $code, $out);
        $after = $this->menu();

        // the order under the root: administrators' screens first, the "My ..." screens last
        $under = collect($after)->where('parent_id', 2)->where('status', 1)->sortBy('sort_order')->pluck('access_link')->values()->all();
        $this->assertSame([
            '/module/capability-intelligence/dashboard', '/module/capability-intelligence/capability-library', '/module/capability-intelligence/competency-library',
            '/module/capability-intelligence/competency-framework', '/module/capability-intelligence/capability-explorer', '/module/talent-management/employee-profiles',
            '/module/lms/assessments', '/module/lms/training-and-records/capability-gap-inbox', '/module/talent-management/development-and-career-paths',
            '/module/talent-management/capability-progress', '/module/talent-management/certifications', '/module/capability-intelligence/audit',
            '/module/talent-management/my-capability', '/module/lms/learning/my-assessment', '/module/talent-management/my-certifications',
        ], $under);
        foreach ($under as $i => $link) {
            $row = collect($after)->firstWhere('access_link', $link);
            $this->assertSame(2, (int) $row['level'], $link);
            $this->assertSame($i + 1, (int) $row['sort_order'], $link);
        }

        // nothing else about a row changed: address, name and status stay, and a row the command does not list is untouched
        foreach ($before as $id => $row) {
            $this->assertSame($row['access_link'], $after[$id]['access_link'], "address of {$id}");
            $this->assertSame($row['status'], $after[$id]['status'], "status of {$id}");
            $this->assertSame($row['menu_name'], $after[$id]['menu_name'], "name of {$id}");
        }
        $this->assertSame($before[332], $after[332], 'the hidden Platform Services row is never touched');
        $this->assertSame($before[46], $after[46], 'Talent Dashboard stays in Talent Management');
        $this->assertSame($before[81], $after[81], 'Assignments stays in the LMS');

        // the rights: 11 gets one view-only row stamped with its own text, 15's switched-off row is switched on, 12 and 10 need nothing, 13 and 14 are not touched
        $rights = collect($this->rights());
        $added = $rights->where('profile_id', 11)->where('menu_id', 2)->all();
        $this->assertCount(1, $added);
        $row = array_values($added)[0];
        $this->assertSame([1, 0, 0, 0, 0], [(int) $row['can_view'], (int) $row['can_add'], (int) $row['can_edit'], (int) $row['can_delete'], (int) $row['dashboard_right']]);
        $this->assertSame('6', (string) $row['sub_institute_id']);
        $this->assertSame(1, (int) $rights->where('profile_id', 15)->where('menu_id', 2)->first()['can_view']);
        $this->assertCount(0, $rights->where('profile_id', 13)->where('menu_id', 2));
        $this->assertSame(0, (int) $rights->where('profile_id', 14)->where('menu_id', 2)->first()['can_view']);
        $this->assertSame('deny', $rights->where('profile_id', 14)->where('menu_id', 2)->first()['right_view'], 'an individual deny is never touched');

        // measured on the real rows: nobody who was not accepted lost a screen
        foreach ($screens as $p => $was) {
            $this->assertSame([], array_values(array_diff($was, $this->screens($p))), "profile {$p} lost a screen");
        }
        $this->assertTrue(is_file(glob($this->storage . '/app/capability-sidebar/*.json')[0]), 'the before-image was saved');
    }

    public function test_accept_reveals_gives_the_root_right_where_the_only_obstacle_is_a_screen_the_profile_already_holds(): void
    {
        $was13 = $this->screens(13);

        [$code, $out] = $this->sidebar(['--accept-reveals' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ALSO SHOWS Capability Library', $out);
        $this->assertStringNotContainsString('BLOCKED profile 13', $out);
        $this->assertStringContainsString('BLOCKED profile 14', $out, 'an individual deny always blocks');

        // blocked profile 14 still stops --apply; with its loss accepted the run goes through and 13 now sees the Library AND keeps My Competency Assessment
        [$refused] = $this->sidebar(['--apply' => true, '--accept-reveals' => true]);
        $this->assertSame(1, $refused);
        [$done, $out2] = $this->sidebar(['--apply' => true, '--accept-reveals' => true, '--accept-blocked' => true]);
        $this->assertSame(0, $done, $out2);

        $now13 = $this->screens(13);
        $this->assertSame([], array_values(array_diff($was13, $now13)), 'profile 13 lost nothing');
        $this->assertContains(223, $now13, 'and it now shows the Capability Library it holds a view right on');
        $this->assertContains(301, $now13);
        $row = collect($this->rights())->where('profile_id', 13)->where('menu_id', 2)->first();
        $this->assertSame('13', (string) $row['sub_institute_id'], 'stamped with the organisation text of the profile itself');
        $this->assertSame([1, 0, 0, 0], [(int) $row['can_view'], (int) $row['can_add'], (int) $row['can_edit'], (int) $row['can_delete']]);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->sidebar(['--apply' => true, '--accept-blocked' => true]);
        $menu = $this->menu();
        $rights = $this->rights();

        [$code, $out] = $this->sidebar(['--apply' => true, '--accept-blocked' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame($menu, $this->menu());
        $this->assertSame($rights, $this->rights());
    }

    public function test_rollback_puts_the_menu_and_the_rights_back_exactly(): void
    {
        $menu = $this->menu();
        $rights = $this->rights();
        $this->sidebar(['--apply' => true, '--accept-blocked' => true]);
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
        $this->sidebar(['--apply' => true, '--accept-blocked' => true]);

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
