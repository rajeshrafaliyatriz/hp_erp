<?php

namespace Tests\Support;

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * A small group of institutes in the in-memory database, with SENTINEL tenant ids so a sibling's or the parent's id is easy to spot in a SQL binding.
 *
 *   7001  PARENT       "HQ"        client 8001
 *   7002  BRANCH_A     "Branch A"  client 8002   parent 7001   (valid term)
 *   7003  BRANCH_B     "Branch B"  client 8003   parent 7001   (valid term)
 *   7004  BRANCH_OLD   "Branch Old" client 8004  parent 7001   (academic term ended in 2020)
 *   7099  OUTSIDER     "Outsider"  client 8099   no parent     (another customer entirely)
 *
 * Users (password `secret-pass`):
 *   1  GROUP_ADMIN      administrator of 7001, holds a group_admins grant for 7001
 *   2  PARENT_ADMIN     administrator of 7001, NO grant (an ordinary admin of the parent must not be able to enter branches)
 *   3  BRANCH_A_ADMIN   administrator of 7002
 *   4  BRANCH_A_STAFF   employee of 7002
 *   5  OUTSIDER_ADMIN   administrator of 7099, and ALSO holds a grant row naming parent 7001 although they do not live there (must be worthless)
 *
 * The five group migrations are RUN here (their sqlite branch), so the schema under test is the schema that ships.
 */
trait BuildsGroupWorld
{
    protected const PARENT = 7001;

    protected const BRANCH_A = 7002;

    protected const BRANCH_B = 7003;

    protected const BRANCH_OLD = 7004;

    protected const OUTSIDER = 7099;

    protected const GROUP_ADMIN = 1;

    protected const PARENT_ADMIN = 2;

    protected const BRANCH_A_ADMIN = 3;

    protected const BRANCH_A_STAFF = 4;

    protected const OUTSIDER_ADMIN = 5;

    protected function buildGroupWorld(): void
    {
        \App\Support\RoleKey::flushCache();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Mail::fake();

        Schema::create('school_setup', function ($t) {
            $t->increments('id');
            $t->string('SchoolName')->nullable();
            $t->string('ShortCode')->nullable();
            $t->string('Logo')->nullable();
            $t->string('institute_type')->nullable();
            $t->string('syear')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblclient', function ($t) {
            $t->increments('id');
            $t->string('client_name')->nullable();
            $t->string('short_code')->nullable();
            $t->string('logo')->nullable();
            $t->string('multischool')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('academic_year', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->string('syear')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->integer('sort_order')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable()->unique();
            $t->string('password')->nullable();
            $t->string('mobile')->nullable();
            $t->string('image')->nullable();
            $t->string('birthdate')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->string('last_login')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });
        Schema::create('user_two_factor', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('user_id');
            $t->text('secret')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tenant_setting', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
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

        // The migrations that ship, run against the fixture tables (their non-MariaDB branch).
        foreach ([
            '2026_12_31_090000_add_parent_sub_institute_to_school_setup',
            '2026_12_31_090100_add_group_home_user_id_to_tbluser',
            '2026_12_31_090200_create_group_admins_table',
            '2026_12_31_090300_create_group_delegates_table',
            '2026_12_31_090400_create_group_switch_audit_table',
        ] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        $tenants = [
            [self::PARENT, 'HQ', 'HQ', 8001, null],
            [self::BRANCH_A, 'Branch A', 'BRA', 8002, self::PARENT],
            [self::BRANCH_B, 'Branch B', 'BRB', 8003, self::PARENT],
            [self::BRANCH_OLD, 'Branch Old', 'BRO', 8004, self::PARENT],
            [self::OUTSIDER, 'Outsider', 'OUT', 8099, null],
        ];

        foreach ($tenants as [$id, $name, $code, $client, $parent]) {
            DB::table('tblclient')->insert(['id' => $client, 'client_name' => $name, 'short_code' => $code, 'logo' => null, 'multischool' => null]);
            DB::table('school_setup')->insert([
                'id' => $id, 'SchoolName' => $name, 'ShortCode' => $code, 'Logo' => null, 'institute_type' => 'school', 'syear' => '2026',
                'client_id' => $client, 'parent_sub_institute_id' => $parent, 'deleted_at' => null,
            ]);
            DB::table('academic_year')->insert([
                'sub_institute_id' => $id, 'title' => $id === self::BRANCH_OLD ? 'Ended' : 'Current', 'syear' => '2026',
                'start_date' => '2020-01-01', 'end_date' => $id === self::BRANCH_OLD ? '2020-12-31' : '2099-12-31', 'sort_order' => 1,
            ]);
            DB::table('tbluserprofilemaster')->insert([
                ['id' => $id * 10 + 1, 'sub_institute_id' => $id, 'name' => 'Administrator', 'role_key' => 'administrator'],
                ['id' => $id * 10 + 2, 'sub_institute_id' => $id, 'name' => 'Employee', 'role_key' => 'employee'],
            ]);
        }

        DB::table('tbluser')->insert([
            $this->worldUser(self::GROUP_ADMIN, self::PARENT, true),
            $this->worldUser(self::PARENT_ADMIN, self::PARENT, true),
            $this->worldUser(self::BRANCH_A_ADMIN, self::BRANCH_A, true),
            $this->worldUser(self::BRANCH_A_STAFF, self::BRANCH_A, false),
            $this->worldUser(self::OUTSIDER_ADMIN, self::OUTSIDER, true),
        ]);

        DB::table('group_admins')->insert([
            ['user_id' => self::GROUP_ADMIN, 'parent_sub_institute_id' => self::PARENT, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            // A grant that names the parent but belongs to somebody who lives elsewhere: must be worthless.
            ['user_id' => self::OUTSIDER_ADMIN, 'parent_sub_institute_id' => self::PARENT, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function worldUser(int $id, int $tenant, bool $admin): array
    {
        return [
            'id' => $id, 'user_name' => "user{$id}", 'first_name' => "First{$id}", 'last_name' => "Last{$id}", 'email' => "user{$id}@example.test",
            'password' => Hash::make('secret-pass'), 'sub_institute_id' => $tenant, 'client_id' => 8000 + ($tenant % 100),
            'user_profile_id' => $tenant * 10 + ($admin ? 1 : 2), 'is_admin' => $admin ? 1 : 0, 'status' => 1, 'deleted_at' => null,
            'employee_no' => "E{$id}", 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /** A token the way sign-in issues one (a device-label name, 30-day expiry). */
    protected function homeToken(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('Chrome on Windows', ['*'], now()->addDays(30))->plainTextToken;
    }

    /** @return array<string, string> */
    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    /** POST /group/switch exactly as the frontend sends it (a web route; passes CSRF only with a live token and type=API). */
    protected function postSwitch(string $token, int $subInstituteId)
    {
        return $this->postJson('/group/switch', ['sub_institute_id' => $subInstituteId, 'type' => 'API'], $this->bearer($token));
    }

    protected function postReturn(string $token)
    {
        return $this->postJson('/group/return', ['type' => 'API'], $this->bearer($token));
    }
}
