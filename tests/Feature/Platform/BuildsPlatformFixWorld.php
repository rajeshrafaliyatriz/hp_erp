<?php

namespace Tests\Feature\Platform;

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database and the people the tests of the EXISTING Platform Services back end run on (the WS-0nn fixes of the Workflows and Schedules review), on the in-memory sqlite
 * database: the REAL migration files for the platform tables the old Scheduler and Approvals code reads and writes, and hand-built copies of the few small tables the request
 * passes through (tokens, users, profiles, the menu rows and the rights matrix) with the columns the code asks for.
 *
 * It is the old code's twin of `BuildsAutomationWorld`, which belongs to the new engine and is deliberately not reused: that one pins the engine's own tables and clock.
 *
 * `person('hr_manager', ['hrms' => ['view', 'edit']])` is a signed-in person whose role holds exactly those rights on the Platform Services row of each named module
 * (`/platform-services/workflow?module=<module>`), which is the row the route gate and the write checks resolve.
 */
trait BuildsPlatformFixWorld
{
    protected const T = 1;

    protected const T2 = 2;

    /** The seven Platform Services module rows every host has (RequirePlatformRight::DECENTRALIZED_MODULES). */
    protected const MODULES = ['organization', 'hrms', 'talent', 'lms', 'competency', 'task', 'crm'];

    protected function buildPlatformFixWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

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
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->tinyInteger('is_admin')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
        });

        // The real tables, from the real migrations (Blueprint only, so they run on sqlite): the chains and their versions, the frozen approval steps, the run ledger and the
        // per-organisation schedule overrides.
        foreach ([
            '2026_09_25_100000_create_g2g_platform_workflows_table',
            '2026_09_28_110000_create_g2g_platform_workflow_versions_table',
            '2026_09_29_150000_create_g2g_platform_approval_steps_table',
            '2026_09_25_100100_create_g2g_platform_task_runs_table',
            '2026_09_26_120000_create_g2g_platform_scheduled_tasks_table',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        // `MenuRight::idForAccessLink()` remembers an id for five minutes: a previous test's ids must not leak into this one.
        Cache::flush();
        foreach (self::MODULES as $i => $module) {
            DB::table('tblmenumaster_g2g')->insert(['id' => 800 + $i, 'menu_name' => 'Platform Services', 'access_link' => "/platform-services/workflow?module={$module}", 'status' => 0]);
        }

        RoleKey::flushCache();
    }

    /**
     * `RoleKey` remembers a profile's role in a STATIC array, and this world's profile ids start again at 1 in every test: left behind, they would be read by whichever test
     * runs next in the same process. Called from each test's `tearDown()`.
     */
    protected function tearDownPlatformFixWorld(): void
    {
        RoleKey::flushCache();
    }

    /**
     * A person of an organisation, with a role and exactly the given rights on the Platform Services row of each module.
     *
     * @param  array<string, list<string>>  $rights  module => verbs (view, add, edit, delete)
     * @param  array<string, mixed>  $over  columns of tbluser
     * @return array{id: int, profile: int, h: array<string, string>}
     */
    protected function person(string $roleKey = 'administrator', array $rights = [], int $tenant = self::T, array $over = []): array
    {
        $profile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'P' . uniqid(), 'role_key' => $roleKey, 'sub_institute_id' => $tenant]);

        foreach ($rights as $module => $verbs) {
            DB::table('tblgroupwise_rights_g2g')->insert([
                'sub_institute_id' => $tenant,
                'menu_id' => (int) DB::table('tblmenumaster_g2g')->where('access_link', "/platform-services/workflow?module={$module}")->value('id'),
                'profile_id' => $profile,
            ] + array_combine(array_map(fn ($verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1)));
        }

        $id = DB::table('tbluser')->insertGetId($over + ['user_name' => 'u' . uniqid(), 'first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1]);

        return ['id' => $id, 'profile' => $profile, 'h' => ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken]];
    }

    /** A call to the Platform Services API as a person. @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    protected function api(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, '/api/platform' . $path, $body);
    }

    /** One stored approval step, in the shape the screen writes. @param  array<string, mixed>  $over */
    protected function step(array $over = []): array
    {
        return $over + [
            'id' => 'stp_' . uniqid(), 'order' => 1, 'name' => 'Reporting manager', 'approver_type' => 'reporting_manager', 'approver' => '',
            'sla_hours' => 24, 'on_breach' => 'remind', 'allow_delegate' => true, 'require_comment' => false,
        ];
    }

    /**
     * A chain written straight to the table (the way an older screen, a migration or a hand edit would have left it). Returns its id.
     *
     * @param  list<array<string, mixed>>|null  $steps  default: one reporting-manager step
     * @param  array<string, mixed>  $over  columns of g2g_platform_workflows
     */
    protected function chain(string $flowKey, ?array $steps = null, string $status = 'active', int $tenant = self::T, array $over = []): int
    {
        $parts = explode('.', $flowKey);

        return (int) DB::table('g2g_platform_workflows')->insertGetId($over + [
            'sub_institute_id' => $tenant,
            'flow_key' => $flowKey,
            'module' => $parts[0],
            'component' => $parts[0] . '.' . $parts[1],
            'name' => 'Chain ' . uniqid(),
            'description' => null,
            'status' => $status,
            'condition' => '',
            'steps' => json_encode($steps ?? [$this->step()]),
            'on_reject' => 'return_to_requester',
            'notify_requester' => 1,
            'created_by' => 'Test (1)',
            'updated_by' => 'Test (1)',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
