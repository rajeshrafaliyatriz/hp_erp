<?php

namespace Tests\Support;

use App\Models\auth\tbluserModel;
use App\Services\Events\EventRecorder;
use App\Support\RoleKey;
use App\Support\RolePolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A small world for the Roles and Permissions tests (14 Dec 2026): two organisations, nine roles, ten people, a menu tree with a hidden row, and real Sanctum tokens, on
 * PHPUnit's in-memory SQLite. The REAL routes, middleware and controllers answer; only the event store is replaced by a recorder that keeps what it was told.
 *
 * Organisations: T (9701, the caller's) and OTHER (9702).
 *
 * Roles of T (id => name, role_key, is_system): 801 Admin administrator 1, 802 HR hr_manager 1, 803 HR Executive hr_executive 1, 804 Employee employee 1, 805 Team Lead NULL 0
 * (a custom role), 806 Interns NULL 0 (custom, with a person on it), 807 "Administrator" NULL 0 (a legacy role that is privileged by its NAME only).
 * Roles of OTHER: 811 Admin administrator, 812 Employee employee.
 *
 * People (key: tbluser id, role): a1 1 (801), h1 2 (802), x1 3 (803), e1 4 (804), e2 5 (804), t1 6 (805), i1 7 (806) of T; a2 11 (811), e3 12 (812) of OTHER; p1 20 (804, a
 * platform owner).
 *
 * Menus: 1 Organizational Management (level 1), 2 User Management (2, under 1), 3 Role & Permissions (3, under 2, the screen's own row), 4 Employee Directory (3, under 2),
 * 5 a HIDDEN row (status 0) under 1, 6 Platform Administration (hidden, but on the matrix's allow-list), 7 a row visible to OTHER only, 8 an ACTIVE row under the hidden row 5
 * (it is in the catalogue and active, yet no tree built from the roots can reach it, so the screen can neither show nor send it).
 *
 * The using class declares `private array $tokens = []; private array $events = [];` and calls buildRolePermissionsWorld() from setUp().
 */
trait BuildsRolePermissionsWorld
{
    private const T = 9701;

    private const OTHER = 9702;

    private const SCREEN = 3;

    protected function buildRolePermissionsWorld(): void
    {
        RoleKey::flushCache();
        Cache::flush();

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('FIND_IN_SET', function ($needle, $list) {
            if ($list === null) {
                return 0;
            }

            $index = array_search((string) $needle, array_map('trim', explode(',', (string) $list)), true);

            return $index === false ? 0 : $index + 1;
        }, 2);

        // two MySQL functions the employee directory's own SQL uses
        $pdo->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$parts) => implode($separator, array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
        $pdo->sqliteCreateFunction('TIME_FORMAT', fn ($time, $format) => $time === null ? null : substr((string) $time, 0, 5), 2);

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name')->nullable();
            $t->string('description')->nullable();
            $t->integer('sort_order')->nullable();
            $t->integer('status')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->string('role_key')->nullable();
            $t->string('data_scope')->nullable();
            $t->tinyInteger('is_system')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('user_name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('mobile')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('allocated_standard')->nullable();
            $t->string('employee_id')->nullable();
            // columns the employee directory loads (EmployeeDirectoryController::LIST_COLUMNS)
            foreach (['middle_name', 'image', 'employee_no', 'allocated_standards', 'joined_date', 'city', 'state', 'supervisor_opt', 'name_suffix', 'gender', 'birthdate', 'subject_ids', 'address', 'address_2', 'pincode', 'reporting_method', 'bank_name', 'branch_name', 'qualification', 'total_experience', 'last_login'] as $column) {
                $t->string($column)->nullable();
            }
            foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
                $t->string($day)->nullable();
                $t->string($day . '_in_date')->nullable();
                $t->string($day . '_out_date')->nullable();
            }
            foreach (['jobtitle_id', 'reporting_manager_id', 'shift_id'] as $column) {
                $t->unsignedBigInteger($column)->nullable();
            }
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('academic_year', function ($t) {
            $t->increments('id');
            $t->string('syear')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });
        Schema::create('hrms_shifts', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('start_time')->nullable();
            $t->string('end_time')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // read by the two-factor enrolment middleware that every /api request passes through
        Schema::create('tenant_setting', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('platform_owners', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('revoked_at')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->integer('level')->nullable();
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
            $t->increments('id');
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            foreach (['can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile'] as $flag) {
                $t->tinyInteger($flag)->default(0);
            }
            foreach (['right_view', 'right_add', 'right_edit', 'right_delete', 'right_dashboard'] as $flag) {
                $t->string($flag)->nullable();
            }
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        // the audit projection the Settings > Audit endpoint reads (the columns it selects), and the MariaDB CONCAT it names the actor with
        $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts), -1);
        Schema::create('g2g_audit_log', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('event_id')->unique();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('type', 64);
            $t->string('entity_type', 64)->nullable();
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('detail')->nullable();
            $t->timestamp('occurred_at')->nullable();
        });

        // the tables the employee form's reference data reads (empty: only its role list matters here)
        Schema::create('hrms_departments', function ($t) {
            $t->increments('id');
            $t->string('department')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->tinyInteger('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->increments('id');
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('jobrole_category')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_level_responsibility', function ($t) {
            $t->increments('id');
            $t->integer('level')->nullable();
            $t->string('guiding_phrase')->nullable();
        });

        $this->events = [];
        $test = $this;
        $this->app->instance(EventRecorder::class, new class($test) extends EventRecorder {
            public function __construct(private $test) {}

            public function record(string $type, int $subInstituteId, string $entityType, ?int $entityId, ?int $actorId, array $payload, ?array $metadata = null, ?string $idempotencyKey = null, ?string $correlationId = null, ?string $causationId = null, ?int $actingForId = null, ?string $occurredAt = null): int
            {
                return $this->test->noteEvent($type, $subInstituteId, $entityType, $entityId, $actorId, $payload);
            }
        });

        $this->rolePermissionsMenus();
        $this->rolePermissionsPeople();
        $this->rolePermissionsRights();
    }

    /** Called by the recorder. */
    public function noteEvent(string $type, int $tenant, string $entityType, ?int $entityId, ?int $actorId, array $payload): int
    {
        $this->events[] = compact('type', 'tenant', 'entityType', 'entityId', 'actorId', 'payload');

        return count($this->events);
    }

    private function rolePermissionsMenus(): void
    {
        $menus = [
            [1, 'Organizational Management', 0, 1, '/module/organizational-management', 1, null],
            [2, 'User Management', 1, 2, '/module/organizational-management/user-management', 1, null],
            [self::SCREEN, 'Role & Permissions', 2, 3, RolePolicy::ROLE_PERMISSIONS_LINK, 1, null],
            [4, 'Employee Directory', 2, 3, '/module/organizational-management/user-management/employee-directory', 1, null],
            [5, 'Hidden CRM row', 1, 2, '/module/crm/hidden', 0, null],
            [6, 'Platform Administration', 0, 1, '/platform-services', 0, null],
            [7, 'Only for the other organisation', 0, 1, '/module/other', 1, (string) self::OTHER],
            [8, 'Screen under a hidden parent', 5, 3, '/module/crm/hidden/screen', 1, null],   // ACTIVE, but its parent (5) is hidden, so the matrix has no place for it
            [10, 'Main Dashboard', 0, 1, '/dashboard', 1, null],   // ACTIVE, but not a content-map address: the shell never judges it (everyone lands there)
            [9, 'Audit', 0, 1, '/settings?s=audit', 0, null],   // hidden, on the matrix's allow-list: the right the Settings > Audit endpoint asks for
        ];

        foreach ($menus as [$id, $name, $parent, $level, $link, $status, $tenant]) {
            DB::table('tblmenumaster_g2g')->insert(['id' => $id, 'menu_name' => $name, 'parent_id' => $parent, 'level' => $level, 'access_link' => $link, 'status' => $status, 'sort_order' => $id, 'sub_institute_id' => $tenant]);
        }
    }

    private function rolePermissionsPeople(): void
    {
        $profiles = [
            [801, self::T, 'Admin', 'administrator', 1],
            [802, self::T, 'HR', 'hr_manager', 1],
            [803, self::T, 'HR Executive', 'hr_executive', 1],
            [804, self::T, 'Employee', 'employee', 1],
            [805, self::T, 'Team Lead', null, 0],
            [806, self::T, 'Interns', null, 0],
            [807, self::T, 'Administrator', null, 0],
            [811, self::OTHER, 'Admin', 'administrator', 1],
            [812, self::OTHER, 'Employee', 'employee', 1],
        ];

        foreach ($profiles as [$id, $tenant, $name, $roleKey, $system]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'client_id' => $tenant, 'name' => $name, 'role_key' => $roleKey, 'is_system' => $system, 'status' => 1, 'sort_order' => $id]);
        }

        $people = ['a1' => [1, 801, self::T], 'h1' => [2, 802, self::T], 'x1' => [3, 803, self::T], 'e1' => [4, 804, self::T], 'e2' => [5, 804, self::T], 't1' => [6, 805, self::T], 'i1' => [7, 806, self::T], 'a2' => [11, 811, self::OTHER], 'e3' => [12, 812, self::OTHER], 'p1' => [20, 804, self::T]];

        foreach ($people as $key => [$id, $profile, $tenant]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => $key, 'email' => $key . '@example.test', 'password' => 'original-hash-' . $key, 'first_name' => ucfirst($key), 'last_name' => 'Tester', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1]);
            $this->tokens[$key] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }

        DB::table('platform_owners')->insert(['user_id' => 20]);
        DB::table('academic_year')->insert([['syear' => '2026', 'sub_institute_id' => self::T], ['syear' => '2026', 'sub_institute_id' => self::OTHER]]);
    }

    private function rolePermissionsRights(): void
    {
        // the administrator holds everything, the hidden row included
        foreach ([1, 2, self::SCREEN, 4, 5, 6, 9] as $menu) {
            $this->right(801, $menu, 1, 1, 1, 1);
        }
        foreach ([1, 2, 3, 4] as $menu) {
            $this->right(811, $menu, 1, 1, 1, 1, self::OTHER);
        }

        $this->right(802, 1, 1, 0, 0, 0);
        $this->right(802, 2, 1, 0, 0, 0);
        $this->right(802, 4, 1, 0, 0, 0);
        $this->right(803, 1, 1, 0, 0, 0);
        $this->right(803, 2, 1, 0, 0, 0);
        $this->right(804, 1, 1, 0, 0, 0);
        $this->right(804, 2, 1, 0, 0, 0);
        $this->right(804, 4, 1, 0, 0, 0);          // so the employee's sidebar has a screen to show
        $this->right(804, 5, 1, 0, 0, 0);          // a right on a menu the matrix does not list
        $this->right(804, 8, 1, 0, 0, 0);          // a right on an ACTIVE menu the matrix cannot place (its parent is hidden): 58 such rows on dev, 1,061 grants on 26 roles
        $this->right(806, 1, 1, 0, 0, 0);
        $this->right(806, 2, 1, 0, 0, 0);
    }

    private function right(int $profile, int $menu, int $view, int $add, int $edit, int $delete, int $tenant = self::T): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => $profile, 'menu_id' => $menu, 'can_view' => $view, 'can_add' => $add, 'can_edit' => $edit, 'can_delete' => $delete, 'sub_institute_id' => (string) $tenant]);
    }

    /** A JSON request as one of the people, through the real routes and middleware. */
    private function asPerson(string $who, string $method, string $uri, array $data = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokens[$who], 'Accept' => 'application/json'])->json($method, $uri, $data);
    }

    /** What the profile holds on one menu, as [view, add, edit, delete] (or null when there is no row). */
    private function held(int $profile, int $menu): ?array
    {
        $rows = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menu)->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $row = $rows->first();

        return [(int) $row->can_view, (int) $row->can_add, (int) $row->can_edit, (int) $row->can_delete];
    }

    /** The events of one type, newest last. */
    private function eventsOf(string $type): array
    {
        return array_values(array_filter($this->events, fn ($e) => $e['type'] === $type));
    }

    /** A save payload: each entry [menu_id, view, add, edit, delete]. */
    private function matrix(array $rows): array
    {
        return array_map(fn ($r) => ['menu_id' => $r[0], 'can_view' => $r[1], 'can_add' => $r[2] ?? 0, 'can_edit' => $r[3] ?? 0, 'can_delete' => $r[4] ?? 0, 'dashboard_right' => 0, 'is_mobile' => 0], $rows);
    }
}
