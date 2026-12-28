<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the hiring team (the roster, the hiring roles and the screens' rights) is tested in (25 Dec 2026, Talent round 2): BuildsBulkRecruitingWorld, which already holds two
 * organisations, real Sanctum tokens, `talent_team_members` and (applied from the real migration) `talent_team_roles` and `talent_team_members.role_id`, plus what the roster reads:
 *
 *   - `tbluser` with the REAL employee number (`employee_no`) next to `employee_id`, which on the databases is the link to the person's supervisor and never a number;
 *   - `tbluserprofilemaster` with its organisation, status and soft delete, and one role made on the Roles & Permissions screen (no `role_key`);
 *   - `hrms_departments`, and the menu and rights tables with the two screens the hiring team is judged by.
 *
 * The profiles of the base world are all stamped with organisation 6; profile 37 is organisation 7's own HR role. No mail can be sent here (see the base trait).
 */
trait BuildsHiringTeamWorld
{
    use BuildsBulkRecruitingWorld;

    protected const ADMIN_SCREEN = '/module/talent-management/administration';

    protected const RECRUITMENT_SCREEN = '/module/talent-management/recruitment';

    /** Profile ids of the base world: 17 Employee, 19 HR Manager, 20 Admin, 22 Recruiter. A role made on the Roles & Permissions screen (no role_key): */
    protected const CUSTOM_ROLE = 31;

    /** Organisation 7's own HR role. */
    protected const OTHER_HR_ROLE = 37;

    protected function buildHiringTeamWorld(): void
    {
        $this->buildBulkRecruitingWorld();

        Schema::table('tbluser', function ($t) {
            $t->string('employee_no')->nullable();
            $t->string('employee_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
        });

        Schema::table('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('tbluserprofilemaster')->update(['sub_institute_id' => self::ORG, 'status' => 1]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => self::CUSTOM_ROLE, 'name' => 'Panel Coordinator', 'role_key' => null, 'sub_institute_id' => self::ORG, 'status' => 1],
            ['id' => self::OTHER_HR_ROLE, 'name' => 'HR Manager', 'role_key' => 'hr_manager', 'sub_institute_id' => self::OTHER_ORG, 'status' => 1],
        ]);

        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('department');
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            foreach (['view', 'add', 'edit', 'delete'] as $verb) {
                $t->tinyInteger('can_' . $verb)->default(0);
                $t->string('right_' . $verb)->nullable();
            }
        });
        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 178, 'menu_name' => 'Administration', 'access_link' => self::ADMIN_SCREEN],
            ['id' => 150, 'menu_name' => 'Recruitment', 'access_link' => self::RECRUITMENT_SCREEN],
        ]);

        Cache::flush();   // MenuRight remembers a menu id for five minutes
    }

    protected function tearDownHiringTeamWorld(): void
    {
        $this->tearDownBulkRecruitingWorld();
    }

    /** Gives a role (profile) rights on one of the two screens. @param list<string> $verbs view, add, edit, delete */
    protected function htGrant(int $profile, string $screen, array $verbs, int $tenant = self::ORG): void
    {
        $menu = (int) DB::table('tblmenumaster_g2g')->where('access_link', $screen)->value('id');

        DB::table('tblgroupwise_rights_g2g')->insert(
            ['sub_institute_id' => $tenant, 'menu_id' => $menu, 'profile_id' => $profile]
            + array_combine(array_map(fn ($verb) => 'can_' . $verb, $verbs), array_fill(0, count($verbs), 1))
        );
    }

    /** A role made on the Roles & Permissions screen (no role_key) with the given rights on the Administration screen. @param list<string> $verbs */
    protected function htCustomRole(int $id, string $name, array $verbs = []): int
    {
        DB::table('tbluserprofilemaster')->insert(['id' => $id, 'name' => $name, 'role_key' => null, 'sub_institute_id' => self::ORG, 'status' => 1]);

        if ($verbs !== []) {
            $this->htGrant($id, self::ADMIN_SCREEN, $verbs);
        }

        return $id;
    }

    /** The real request, through the real middleware, with a real token (or none). @param array<string, mixed> $body */
    protected function htCall(?int $userId, string $method, string $uri, array $body = []): \Illuminate\Testing\TestResponse
    {
        $headers = $userId === null ? [] : ['Authorization' => 'Bearer ' . $this->bwToken($userId)];

        return $this->json($method, $uri, $body, $headers);
    }

    /** A person with an employee number and, when named, a department. @param array<string, mixed> $over */
    protected function htPerson(string $name, int $profile = 17, int $tenant = self::ORG, array $over = []): int
    {
        $id = $this->bwPerson($name, $profile, $tenant);

        if ($over !== []) {
            DB::table('tbluser')->where('id', $id)->update($over);
        }

        return $id;
    }

    protected function htDepartment(string $name, int $tenant = self::ORG): int
    {
        return (int) DB::table('hrms_departments')->insertGetId(['sub_institute_id' => $tenant, 'department' => $name]);
    }
}
