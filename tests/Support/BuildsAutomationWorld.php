<?php

namespace Tests\Support;

use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database and the people the workflow engine's tests run on, on the in-memory sqlite database: the REAL migration files for the event store and for the
 * engine's own six tables, and hand-built copies of the few small tables the engine reads (tbluser, profiles, departments, rights, notices, tenant settings)
 * with the same unique keys production has.
 *
 * `$this->now` is a fixed UTC instant (Monday 2026-12-14 10:00:00) and `Carbon::setTestNow()` holds the clock there; `tick('+5 minutes')` moves it.
 */
trait BuildsAutomationWorld
{
    protected const T = 1;

    protected const T2 = 2;

    protected CarbonImmutable $now;

    protected function buildAutomationWorld(): void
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
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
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
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('head_user_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tenant_setting', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->index();
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
            $t->unique(['sub_institute_id', 'setting_key'], 'uq_tenant_setting');
        });
        // The real table's shape and, above all, its idempotency key: a retried notice must not be written twice.
        Schema::create('g2g_notification', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('event_id')->nullable();
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_url', 255)->nullable();
            $t->string('recipient_reason', 64);
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['event_id', 'user_id', 'channel'], 'g2g_notif_once');
        });

        foreach (['2026_08_10_140000_create_g2g_event_store', '2027_01_12_140000_create_g2g_automation_core_tables'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        Cache::flush();
        $menus = [['Platform Services', '/platform-services/workflow?module=lms'], ['Platform Services', '/platform-services/workflow?module=hrms'],
            ['Platform Services', '/platform-services/workflow?module=crm'], ['My workflows', '/platform-services/my-workflows'], ['My approvals', '/platform-services/my-approvals']];
        foreach ($menus as $i => [$name, $link]) {
            DB::table('tblmenumaster_g2g')->insert(['id' => 700 + $i, 'menu_name' => $name, 'access_link' => $link, 'status' => 0]);
        }

        RoleKey::flushCache();
        AutomationFakeProvider::reset();
        ProviderRegistry::useProviders([new CoreProvider(), new AutomationFakeProvider()]);
        config(['automation.providers' => [CoreProvider::class, AutomationFakeProvider::class]]);

        $this->now = CarbonImmutable::parse('2026-12-14 10:00:00', 'UTC');
        $this->freezeClock();
    }

    protected function tearDownAutomationWorld(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        ProviderRegistry::flush();
        AutomationFakeProvider::reset();
    }

    /** Both Carbon classes: `now()` (mutable) and the engine's `Utc::now()` (immutable) must read the same frozen instant. */
    private function freezeClock(): void
    {
        Carbon::setTestNow($this->now);
        CarbonImmutable::setTestNow($this->now);
    }

    /** Move the clock. @return CarbonImmutable the new "now" */
    protected function tick(string $modifier): CarbonImmutable
    {
        $this->now = $this->now->modify($modifier);
        $this->freezeClock();

        return $this->now;
    }

    /**
     * A person of an organisation with a role and exactly the given rights (access_link => actions).
     *
     * @param  array<string, list<string>>  $rights
     * @param  array<string, mixed>  $over  columns of tbluser (department_id, reporting_manager_id, status, first_name ...)
     * @return array{id: int, profile: int, h: array<string, string>}
     */
    protected function person(string $roleKey, array $rights = [], int $tenant = self::T, array $over = []): array
    {
        $profile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'P' . uniqid(), 'role_key' => $roleKey, 'sub_institute_id' => $tenant]);
        foreach ($rights as $link => $actions) {
            DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => $tenant, 'menu_id' => (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id'), 'profile_id' => $profile]
                + array_combine(array_map(fn ($a) => "can_{$a}", $actions), array_fill(0, count($actions), 1)));
        }
        $id = DB::table('tbluser')->insertGetId($over + ['user_name' => 'u' . uniqid(), 'first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1]);

        return ['id' => $id, 'profile' => $profile, 'h' => ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken]];
    }

    protected function department(int $tenant = self::T, ?int $head = null): int
    {
        return (int) DB::table('hrms_departments')->insertGetId(['department' => 'Dept ' . uniqid(), 'sub_institute_id' => $tenant, 'head_user_id' => $head]);
    }

    /**
     * An active workflow written straight to the tables (the engine's tests are about the engine, not the service). Returns the automation id.
     *
     * @param  array<string, mixed>  $definition  trigger, conditions, steps, settings (defaults fill the rest)
     * @param  array<string, mixed>  $over  columns of g2g_automation
     */
    protected function workflow(array $definition, array $over = [], ?array $schedule = null): int
    {
        $tenant = (int) ($over['sub_institute_id'] ?? self::T);
        $owner = (int) ($over['owner_user_id'] ?? $this->person('administrator', [], $tenant)['id']);
        $definition += ['trigger' => ['kind' => 'manual'], 'conditions' => [], 'settings' => ['retries' => 3, 'overlap' => 'skip', 'misfire' => 'fire_once', 'misfire_grace_min' => 60, 'pause_after_failures' => 5]];
        $definition['meta'] = ['modules' => $over['_modules'] ?? []];
        unset($over['_modules']);

        $id = (int) DB::table(Tables::AUTOMATION)->insertGetId($over + [
            'sub_institute_id' => $tenant, 'name' => 'Workflow ' . uniqid(), 'module' => 'platform', 'scope_type' => 'tenant', 'scope_ref' => 0, 'owner_user_id' => $owner,
            'status' => Status::ACTIVE, 'trigger_kind' => $definition['trigger']['kind'], 'trigger_event' => $definition['trigger']['event'] ?? null,
            'activated_at' => Utc::ms($this->now->subDay()), 'created_at' => Utc::str($this->now), 'updated_at' => Utc::str($this->now),
        ]);
        $version = (int) DB::table(Tables::VERSION)->insertGetId([
            'sub_institute_id' => $tenant, 'automation_id' => $id, 'version_no' => 1, 'definition' => json_encode($definition), 'summary' => 'test', 'published_by' => $owner, 'published_at' => Utc::ms($this->now),
        ]);
        DB::table(Tables::AUTOMATION)->where('id', $id)->update(['current_version_id' => $version]);

        if ($schedule !== null) {
            DB::table(Tables::SCHEDULE)->insert($schedule + [
                'sub_institute_id' => $tenant, 'automation_id' => $id, 'rule' => json_encode($definition['trigger']['rule'] ?? []), 'timezone' => 'Asia/Kolkata', 'overlap_policy' => 'skip',
                'misfire_policy' => 'fire_once', 'misfire_grace_min' => 60, 'active' => 1, 'created_at' => Utc::str($this->now), 'updated_at' => Utc::str($this->now),
            ]);
        }

        return $id;
    }

    /** A queued run for a workflow, as the clock would have created it. @param  array<string, mixed>  $over */
    protected function queueRun(int $automationId, array $over = []): int
    {
        $automation = DB::table(Tables::AUTOMATION)->where('id', $automationId)->first();

        return (int) DB::table(Tables::RUN)->insertGetId($over + [
            'sub_institute_id' => $automation->sub_institute_id, 'automation_id' => $automationId, 'version_id' => $automation->current_version_id, 'trigger_kind' => 'manual',
            'dedupe_key' => 'm:' . uniqid(), 'run_as_user_id' => $automation->owner_user_id, 'status' => Status::RUN_QUEUED, 'context' => json_encode(['facts' => []]),
            'created_at' => Utc::str($this->now), 'updated_at' => Utc::str($this->now),
        ]);
    }

    /**
     * The two tables `create_task` writes through TaskPublisher, with the real unique key of the second one (a task raised twice for the same key must be one
     * task). Opt-in: most of the engine's tests never create a task.
     */
    protected function buildTaskTables(): void
    {
        Schema::create('task', function ($t) {
            $t->id();
            $t->string('task_title', 191);
            $t->text('task_description')->nullable();
            $t->date('task_date')->nullable();
            $t->string('kra', 50)->nullable();
            $t->string('kpa', 50)->nullable();
            $t->string('task_type', 50)->nullable();
            $t->string('status', 50)->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->string('SYEAR', 50)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('task_management_idempotency_keys', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('idempotency_key', 100);
            $t->unsignedBigInteger('task_id');
            $t->timestamp('created_at');
            $t->unique(['sub_institute_id', 'idempotency_key'], 'tm_idem_tenant_key_unique');
        });
    }

    /**
     * The OLD approval engine's table, through its real migration file (the approval step writes its rows there, so the real unique key and column widths are
     * what the tests run against). Opt-in: most of the engine's tests never ask anybody to approve.
     */
    protected function buildApprovalTables(): void
    {
        (require base_path('database/migrations/2026_09_29_150000_create_g2g_platform_approval_steps_table.php'))->up();
        // ApprovalEngine::recordDecision builds the approver's name with MySQL's CONCAT_WS, which sqlite does not have.
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$parts) => implode($separator, array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
    }

    /** A step definition for workflow(). @param  array<string, mixed>  $params */
    protected function step(string $key, string $type = 'test.record', array $params = ['to' => 'owner'], array $when = []): array
    {
        return ['key' => $key, 'type' => $type, 'when' => $when, 'params' => $params];
    }
}
