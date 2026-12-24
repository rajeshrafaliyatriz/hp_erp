<?php

namespace Tests\Support;

use App\Http\Controllers\user\tblmenumasterG2gController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The LMS menu as it is on live (S5, B1): the 31 menu rows of `Docs/lms-audit/_evidence/db-live.json` (menu_lms_rows, 9 Dec 2026, copied verbatim) and a set of profiles whose rights follow the
 * shapes `rights_by_profile_name` records there (Employee holds the learner screens, Admin and HR hold everything, one Admin holds only Learning, the two HR Executives hold different halves),
 * plus the awkward profiles the restructure has to get right: a leaf without its ancestor, a dormant leaf under Learn, an individual DENY on Learn, a profile that only holds Simulation Learning,
 * a profile that would newly see a leaf, duplicate rows for one menu, NULL organisation stamps, a deleted profile and a second organisation.
 *
 * The ORACLE for "who sees what" is the real tblmenumasterG2gController::displaySidebarMenu, called on the in-memory database, not the model the commands use: a test that compares the command's own
 * idea of the sidebar with itself would prove nothing.
 */
trait BuildsLmsSidebarWorld
{
    /** label => tbluserprofilemaster id */
    protected array $p = [];

    /** label => tbluser id (the signed-in people the real sidebar is asked as) */
    protected array $u = [];

    /** the menu rows exactly as on live, plus a stub for the Reports module (125's parent) */
    protected function liveMenuRows(): array
    {
        return [
            ['id' => 4, 'menu_name' => 'LMS', 'parent_id' => 0, 'level' => 1, 'page_type' => '', 'access_link' => '/module/lms', 'icon' => 'mdi mdi-school-outline', 'status' => 1, 'sort_order' => 4, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 6, 'menu_name' => 'Reports', 'parent_id' => 0, 'level' => 1, 'page_type' => '', 'access_link' => '/module/reports', 'icon' => 'mdi mdi-chart-bar', 'status' => 1, 'sort_order' => 6, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 74, 'menu_name' => 'Learning', 'parent_id' => 4, 'level' => 2, 'page_type' => 'blade', 'access_link' => '/module/lms/learning', 'icon' => '', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 75, 'menu_name' => 'Training & Records', 'parent_id' => 4, 'level' => 2, 'page_type' => '', 'access_link' => '/module/lms/training-and-records', 'icon' => '', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 76, 'menu_name' => 'Administration', 'parent_id' => 4, 'level' => 2, 'page_type' => '', 'access_link' => '/module/lms/administration', 'icon' => '', 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 77, 'menu_name' => 'Assesment library', 'parent_id' => 4, 'level' => 2, 'page_type' => 'blade', 'access_link' => '/module/lms/assesment-library', 'icon' => '', 'status' => 0, 'sort_order' => 4, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 78, 'menu_name' => 'Skill Assessment', 'parent_id' => 4, 'level' => 2, 'page_type' => '', 'access_link' => '/module/lms/skill-assessment', 'icon' => '', 'status' => 0, 'sort_order' => 5, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 79, 'menu_name' => 'Career Explorer', 'parent_id' => 4, 'level' => 2, 'page_type' => '', 'access_link' => '/module/lms/career-explorer', 'icon' => '', 'status' => 0, 'sort_order' => 6, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 155, 'menu_name' => 'Assessments', 'parent_id' => 4, 'level' => 2, 'page_type' => 'page', 'access_link' => '/module/lms/assessments', 'icon' => null, 'status' => 1, 'sort_order' => 7, 'sub_institute_id' => null, 'menu_type' => null],
            ['id' => 327, 'menu_name' => 'Platform Services', 'parent_id' => 4, 'level' => 2, 'page_type' => null, 'access_link' => '/platform-services/workflow?module=lms', 'icon' => '', 'status' => 0, 'sort_order' => 8, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 481, 'menu_name' => 'Simulation Learning', 'parent_id' => 4, 'level' => 2, 'page_type' => 'page', 'access_link' => '/module/lms/simulation-learning', 'icon' => 'FlaskConical', 'status' => 1, 'sort_order' => 9, 'sub_institute_id' => null, 'menu_type' => null],
            ['id' => 125, 'menu_name' => 'LMS Report', 'parent_id' => 6, 'level' => 2, 'page_type' => '', 'access_link' => '/module/reports/lms-report', 'icon' => '', 'status' => 1, 'sort_order' => 9, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 80, 'menu_name' => 'Learning Dashboard', 'parent_id' => 74, 'level' => 3, 'page_type' => 'page', 'access_link' => '/module/lms/learning/learning-dashboard', 'icon' => 'mdi mdi-alpha-s-circle', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 182, 'menu_name' => 'Learning Catalog', 'parent_id' => 74, 'level' => 3, 'page_type' => 'page', 'access_link' => '/module/lms/learning/learning-catalog', 'icon' => 'mdi mdi-alpha-s-circle', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 209, 'menu_name' => 'My Learning', 'parent_id' => 74, 'level' => 3, 'page_type' => 'page', 'access_link' => '/module/lms/learning/my-learning', 'icon' => 'mdi mdi-alpha-s-circle', 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 301, 'menu_name' => 'My Assessment', 'parent_id' => 74, 'level' => 3, 'page_type' => null, 'access_link' => '/module/lms/learning/my-assessment', 'icon' => 'ClipboardCheck', 'status' => 1, 'sort_order' => 4, 'sub_institute_id' => null, 'menu_type' => null],
            ['id' => 81, 'menu_name' => 'Assignments', 'parent_id' => 75, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/training-and-records/assignments', 'icon' => '', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 82, 'menu_name' => 'Sessions & Calendar', 'parent_id' => 75, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/training-and-records/sessions-and-calendar', 'icon' => '', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 83, 'menu_name' => 'Certifications & Records', 'parent_id' => 75, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/training-and-records/certifications-and-records', 'icon' => '', 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 475, 'menu_name' => 'Capability Gap Inbox', 'parent_id' => 75, 'level' => 3, 'page_type' => null, 'access_link' => '/module/lms/training-and-records/capability-gap-inbox', 'icon' => '', 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 84, 'menu_name' => 'Course Builder', 'parent_id' => 76, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/administration/course-builder', 'icon' => '', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 85, 'menu_name' => 'Administration & Governance', 'parent_id' => 76, 'level' => 3, 'page_type' => 'blade', 'access_link' => '/module/lms/administration/administration-and-governance', 'icon' => '', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 86, 'menu_name' => 'Assessment List', 'parent_id' => 77, 'level' => 3, 'page_type' => 'page', 'access_link' => '/module/lms/assesment-library/assessment-list', 'icon' => '', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 87, 'menu_name' => 'Search skill', 'parent_id' => 78, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/skill-assessment/search-skill', 'icon' => '', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 88, 'menu_name' => 'Self skill rating', 'parent_id' => 78, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/skill-assessment/self-skill-rating', 'icon' => '', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 89, 'menu_name' => 'Career Awareness', 'parent_id' => 79, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/career-explorer/career-awareness', 'icon' => '', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 90, 'menu_name' => 'Intrest Profiler', 'parent_id' => 79, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/career-explorer/intrest-profiler', 'icon' => '', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 91, 'menu_name' => 'Knowing Yourself', 'parent_id' => 79, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/career-explorer/knowing-yourself', 'icon' => '', 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 92, 'menu_name' => 'Career Explorer', 'parent_id' => 79, 'level' => 3, 'page_type' => '', 'access_link' => '/module/lms/career-explorer/career-explorer', 'icon' => '', 'status' => 1, 'sort_order' => 4, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 151, 'menu_name' => 'Employee Analysis Report', 'parent_id' => 125, 'level' => 3, 'page_type' => 'blade', 'access_link' => '/module/reports/lms-report/employee-analysis-report', 'icon' => '', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 152, 'menu_name' => 'Quiz Progress Report', 'parent_id' => 125, 'level' => 3, 'page_type' => 'blade', 'access_link' => '/module/reports/lms-report/quiz-progress-report', 'icon' => '', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null, 'menu_type' => ''],
            ['id' => 153, 'menu_name' => 'Question wise Report', 'parent_id' => 125, 'level' => 3, 'page_type' => 'blade', 'access_link' => '/module/reports/lms-report/question-wise-report', 'icon' => '', 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => null, 'menu_type' => ''],
        ];
    }

    protected function createSidebarSchema(): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('FIND_IN_SET', fn ($needle, $list) => in_array((string) $needle, explode(',', (string) $list), true) ? 1 : 0, 2);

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
            $t->integer('status')->default(1);
            $t->softDeletes();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('page_type')->nullable();
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->tinyInteger('status')->default(1);
            $t->integer('sort_order')->default(1);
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
            foreach (['can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile'] as $c) {
                $t->tinyInteger($c)->default(0);
            }
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            foreach (['right_view', 'right_add', 'right_edit', 'right_delete', 'right_dashboard'] as $c) {
                $t->string($c)->nullable();
            }
        });
    }

    /**
     * @param  list<int>  $menus  menu ids the profile holds VIEW on
     * @param  string|null  $stamp  the text on the rights rows (the organisation id, a list, or NULL as on 89% of live's rows)
     */
    protected function givePrivileges(int $profile, array $menus, ?string $stamp, array $viewOffMenus = []): void
    {
        foreach ($menus as $menu) {
            DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $menu, 'profile_id' => $profile, 'can_view' => 1, 'sub_institute_id' => $stamp, 'created_at' => '2026-10-01 00:00:00']);
        }
        foreach ($viewOffMenus as $menu) {
            DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $menu, 'profile_id' => $profile, 'can_view' => 0, 'sub_institute_id' => $stamp, 'created_at' => '2026-10-01 00:00:00']);
        }
    }

    /**
     * Tenant 6: the profiles below. Tenant 7: an Employee and a legacy profile with NULL stamps. Every profile gets one signed-in user (so the sidebar can be asked for it with a real token).
     * $this->p: label => profile id.
     */
    protected function buildSidebarWorld(): void
    {
        $this->createSidebarSchema();
        DB::table('tblmenumaster_g2g')->insert($this->liveMenuRows());

        $profile = function (string $label, int $id, string $name, ?string $role, int $tenant, $deleted = null): void {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'name' => $name, 'role_key' => $role, 'sub_institute_id' => $tenant, 'deleted_at' => $deleted]);
            $this->p[$label] = $id;
        };

        $learner = [4, 74, 75, 80, 81, 82, 83, 182, 209];
        $everything = [4, 74, 75, 76, 80, 81, 82, 83, 84, 85, 155, 182, 209, 475, 301, 481, 86, 87, 89];

        // the shapes recorded in rights_by_profile_name
        $profile('employee', 101, 'Employee', 'employee', 6);
        $this->givePrivileges(101, $learner, '6', [155, 475]);
        $profile('admin', 102, 'Admin', 'administrator', 6);
        $this->givePrivileges(102, $everything, '6');
        $profile('hr', 103, 'HR', 'hr_manager', 6);
        $this->givePrivileges(103, array_values(array_diff($everything, [481])), '6');
        $profile('admin_learning_only', 104, 'Admin', 'administrator', 6);
        $this->givePrivileges(104, [4, 74, 182, 209], '6');
        $profile('hrexec_a', 105, 'HR Executive', 'hr_executive', 6);
        $this->givePrivileges(105, [4, 74, 75, 155, 475, 301], '6');
        $profile('hrexec_b', 106, 'HR Executive', 'hr_executive', 6);
        $this->givePrivileges(106, [4, 75, 155, 475], '6');

        // the awkward ones
        $profile('leaf_without_learn', 107, 'Trainee', 'employee', 6);
        $this->givePrivileges(107, [4, 75, 82, 83], '6');                 // Sessions + Certificates, nothing under Learning
        $profile('dormant_leaf', 108, 'Intern', 'employee', 6);
        $this->givePrivileges(108, [4, 75, 82, 209], '6');                // My Learning is dormant (no Learning row): granting Learn would reveal it
        $profile('deny_on_learn', 109, 'Contractor', 'employee', 6);
        $this->givePrivileges(109, [4, 75, 82], '6');
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => 74, 'profile_id' => 109, 'can_view' => 0, 'right_view' => 'deny', 'sub_institute_id' => '6']);
        $profile('simulation_only', 110, 'Lab', 'hr_executive', 6);
        $this->givePrivileges(110, [4, 481], '6');
        $profile('would_gain', 111, 'Visitor', 'employee', 6);
        $this->givePrivileges(111, [4, 74, 82], '6');                     // holds Learning + Sessions but not Training & Records: Sessions is invisible today
        $profile('duplicate_rows', 112, 'Temp', 'employee', 6);
        $this->givePrivileges(112, [4, 75, 82], '6');
        DB::table('tblgroupwise_rights_g2g')->insert([
            ['menu_id' => 74, 'profile_id' => 112, 'can_view' => 1, 'sub_institute_id' => '99'],   // stamped for another organisation, first by id
            ['menu_id' => 74, 'profile_id' => 112, 'can_view' => 0, 'sub_institute_id' => '6'],    // stamped for this one: it wins (F-151)
        ]);
        $profile('manager', 113, 'Reporting Manager', 'reporting_manager', 6);
        $profile('deleted', 114, 'Old Employee', 'employee', 6, '2026-01-01 00:00:00');
        $this->givePrivileges(114, [4, 75, 82], '6');

        // the second organisation
        $profile('t7_employee', 115, 'Employee', 'employee', 7);
        $this->givePrivileges(115, $learner, '7');
        $profile('t7_legacy_null_stamp', 116, 'Employee', 'employee', 7);
        $this->givePrivileges(116, [4, 75, 82, 83], null);                // 89% of live's rows carry no stamp at all

        // The sidebar answers for ANOTHER profile than the caller's own only when the caller is an administrator and that profile is a live one of the caller's organisation
        // (tblmenumasterG2gController::sidebarProfileId, since 1d1f3dd99): so the person who asks in tenant 7 is that organisation's administrator, as u6 (profile 102) is tenant 6's.
        $profile('t7_admin', 117, 'Administrator', 'administrator', 7);

        // one user per tenant, so the real sidebar can be asked for any profile of it
        foreach (['u6' => [6, 102], 'u7' => [7, 117]] as $label => [$tenant, $profileId]) {
            $this->u[$label] = DB::table('tbluser')->insertGetId(['user_name' => $label, 'first_name' => $label, 'email' => $label . '@x.test', 'sub_institute_id' => $tenant, 'user_profile_id' => $profileId, 'status' => 1]);
        }
    }

    /**
     * What the REAL sidebar endpoint answers for a profile: the access links of every LMS leaf it renders and the nested names.
     *
     * @return array{leaves: list<string>, tree: array}
     */
    protected function sidebar(int $profileId): array
    {
        $tenant = (int) DB::table('tbluserprofilemaster')->where('id', $profileId)->value('sub_institute_id');
        $user = tbluserModel::find($this->u[$tenant === 7 ? 'u7' : 'u6']);
        $request = Request::create('/user/ajax_sidebar_menu_g2g', 'GET', ['profile_id' => $profileId], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $user->createToken('s5')->plainTextToken]);
        $response = app(tblmenumasterG2gController::class)->displaySidebarMenu($request);
        $data = $response->getData(true);

        $leaves = [];
        $tree = [];
        $walk = function (array $node) use (&$walk, &$leaves): array {
            $kids = array_merge($node['menus'] ?? [], $node['submenus'] ?? []);
            if ($kids === []) {
                $leaves[] = $node['access_link'];

                return [$node['label'] => null];
            }
            $out = [];
            foreach ($kids as $kid) {
                $out += $walk($kid);
            }

            return [$node['label'] => $out];
        };
        foreach ($data['data'] ?? [] as $module) {
            if (($module['access_link'] ?? '') === '/module/lms') {
                $tree = $walk($module);
            }
        }
        sort($leaves);

        return ['leaves' => $leaves, 'tree' => $tree];
    }

    /** @return array<string,list<string>> label => the LMS leaves the real sidebar renders for that profile */
    protected function everyonesLeaves(): array
    {
        $out = [];
        foreach ($this->p as $label => $id) {
            $out[$label] = $this->sidebar($id)['leaves'];
        }

        return $out;
    }
}
