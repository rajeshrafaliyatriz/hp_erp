<?php

namespace Tests\Feature\Onboarding;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;
use App\Domain\Onboarding\Viewer;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the Onboarding (Track B) tests run in, on the in-memory sqlite database: the REAL migration of `g2g_onboarding_state`, the tables a request passes through (tokens,
 * users, profiles, the menu rows and the rights matrix, with the columns the code reads, including `deleted_at` on the menu and a TEXT `sub_institute_id` list on it), a few
 * small fixture tables the fixture catalogue counts, and a fixture catalogue that is NOT the real one (the real journeys belong to another track and change).
 *
 * `person('hr_manager', rights: ['/fx/departments' => ['view','edit']])` is a signed-in person of an organisation whose profile holds exactly those rights on the menu rows of
 * those links (a stamped row). `grant()` writes any single row, stamped or not, for the precedence and lifecycle cases.
 */
trait BuildsGettingStartedWorld
{
    protected const T = 1;

    protected const T2 = 2;

    /** @var list<array{id:int, profile:int, h:array<string,string>, tenant:int}> */
    protected array $people = [];

    protected function buildGettingStartedWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        // visibleToTenant() asks MySQL's FIND_IN_SET: 1-based place of the WHOLE item in a comma list, 0 when absent, NULL for a NULL list.
        DB::connection()->getPdo()->sqliteCreateFunction(
            'FIND_IN_SET',
            fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1),
            2
        );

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
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->tinyInteger('is_admin')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->nullable()->default(0);
            $t->integer('level')->default(1);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->text('sub_institute_id')->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestamp('deleted_at')->nullable();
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

        // The event store the audit writer needs, and the real state table.
        Schema::create('g2g_event', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_uuid');
            $t->string('type');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('payload');
            $t->text('metadata')->nullable();
            $t->string('correlation_id')->nullable();
            $t->string('causation_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('occurred_at');
            $t->string('recorded_at');
            $t->unique(['sub_institute_id', 'idempotency_key'], 'uq_event_idem');
        });
        (require base_path('database/migrations/2027_01_20_100000_create_g2g_onboarding_state.php'))->up();

        // The fixture tables the fixture catalogue counts.
        Schema::create('fx_departments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('fx_org', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('legal_name')->nullable();
            $t->string('industry')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('fx_shifts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->integer('active')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('fx_leaves', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('fx_leads', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id');
            $t->timestamp('deleted_at')->nullable();
        });

        // `MenuRight::idForAccessLink()` remembers an id for five minutes, and `RoleKey` remembers a profile's role in a static array whose ids start again at 1 in every test.
        Cache::flush();
        RoleKey::flushCache();
        $this->people = [];

        CatalogueRegistry::using($this->fixtureCatalogue());
    }

    protected function tearDownGettingStartedWorld(): void
    {
        CatalogueRegistry::reset();
        RoleKey::flushCache();
        Cache::flush();
    }

    /**
     * The fixture catalogue: three journeys that between them use every kind of step (derived by rows, fields and people; manual; per person; skippable; with a prerequisite;
     * a different right per step; an audience of one role and of everyone).
     *
     * @return list<Journey>
     */
    protected function fixtureCatalogue(): array
    {
        return [
            new Journey('hrms', 'HRMS', 'Leave, attendance, payroll', [
                new Step('hrms.org_profile', 'setup', 'org', 'Fill in your organisation details', 'Reports and letters carry these.', 'Name and industry are filled in',
                    Gate::edit('/fx/org'), 'Open organisation details', '/fx/org', ['administrator'], Proof::fields('fx_org', ['legal_name', 'industry'])),
                new Step('hrms.departments', 'setup', 'org', 'Add your departments', 'Leave and reporting hang off departments.', 'At least one department exists',
                    Gate::edit('/fx/departments'), 'Open departments', '/fx/departments', ['administrator', 'hr_manager'], Proof::rows('fx_departments', 1, noun: 'department')),
                new Step('hrms.people', 'setup', 'org', 'Add your people', 'Nothing else works with one person.', 'At least two people are active',
                    Gate::add('/fx/people'), 'Open people', '/fx/people', ['administrator', 'hr_manager'], Proof::people(2), ['hrms.departments']),
                new Step('hrms.shifts', 'setup', 'org', 'Set up shifts', 'Attendance counts against a shift.', 'At least one shift exists',
                    Gate::edit('/fx/shifts'), 'Open shifts', '/fx/shifts', ['administrator'], Proof::rows('fx_shifts', 1, where: [['active', '=', 1]], noun: 'shift'), [], true),
                new Step('hrms.attendance_rules', 'setup', 'org', 'Check your attendance rules', 'Late marks follow these.', 'You have read and confirmed them',
                    Gate::edit('/fx/attendance'), 'Open attendance', '/fx/attendance', ['administrator'], Proof::manual(), ['hrms.shifts'], true),
                new Step('hrms.read_policy', 'use', 'user', 'Read how leave works', 'So you know who approves.', 'You have marked it as read',
                    Gate::view('/fx/policy'), 'Open the leave guide', '/fx/policy', ['*'], Proof::manual(), [], true),
                new Step('hrms.first_leave', 'use', 'user', 'Apply for your first leave', 'Try it once while it is quiet.', 'You have applied for leave once',
                    Gate::view('/fx/leave'), 'Open leave', '/fx/leave', ['*'], Proof::rows('fx_leaves', 1, userColumn: 'user_id', noun: 'application')),
            ]),
            new Journey('crm', 'Sales', 'Leads and deals', [
                new Step('crm.pipeline', 'setup', 'org', 'Check your pipeline stages', 'Deals move through these.', 'At least one stage is set up',
                    Gate::edit('/fx/crm/pipeline'), 'Open pipeline', '/fx/crm/pipeline', ['administrator'], Proof::manual()),
                new Step('crm.first_lead', 'use', 'user', 'Add your first lead', 'Everything in sales starts here.', 'You own at least one lead',
                    Gate::add('/fx/crm/leads'), 'Open leads', '/fx/crm/leads', ['*'], Proof::rows('fx_leads', 1, userColumn: 'owner_id', noun: 'lead')),
            ]),
            new Journey('platform', 'Platform', 'Settings for the whole organisation', [
                new Step('platform.comms', 'setup', 'org', 'Choose how messages leave', 'People hear from you by e-mail first.', 'A sending account exists',
                    Gate::view('/fx/platform/comms'), 'Open communication', '/fx/platform/comms', ['administrator'], Proof::manual()),
            ]),
        ];
    }

    /** One menu row. Returns its id. @param  array<string, mixed>  $over */
    protected function menu(string $link, array $over = []): int
    {
        return (int) DB::table('tblmenumaster_g2g')->insertGetId($over + ['menu_name' => 'Row ' . $link, 'access_link' => $link, 'status' => 1]);
    }

    /** A menu row for every link the fixture catalogue points at, switched on and open to every organisation. */
    protected function seedFixtureMenus(): void
    {
        foreach (CatalogueRegistry::current()->gateLinks() as $link) {
            $this->menu($link);
        }
    }

    /** The menu id of a link (the first row that carries it). */
    protected function menuId(string $link): int
    {
        return (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id');
    }

    /**
     * One row of the rights matrix. `$stamp` is the organisation the row is stamped with (null = a legacy, unstamped row).
     *
     * @param  list<string>  $verbs  view, add, edit, delete
     * @param  array<string, mixed>  $over  right_view / right_add ... ('allow' | 'deny') and anything else
     */
    protected function grant(int $profile, string $link, array $verbs, ?int $stamp = self::T, array $over = []): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert([
            'sub_institute_id' => $stamp,
            'menu_id' => $this->menuId($link),
            'profile_id' => $profile,
        ] + array_combine(array_map(fn ($verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1)) + $over);
    }

    /**
     * A signed-in person with a role and exactly the given rights.
     *
     * @param  array<string, list<string>>  $rights  link => verbs (stamped with the person's organisation)
     * @param  array<string, mixed>  $over  columns of tbluser
     * @return array{id: int, profile: int, h: array<string, string>, tenant: int}
     */
    protected function person(?string $roleKey = 'administrator', array $rights = [], int $tenant = self::T, array $over = []): array
    {
        $profile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'P' . uniqid(), 'role_key' => $roleKey, 'sub_institute_id' => $tenant]);

        foreach ($rights as $link => $verbs) {
            $this->grant($profile, $link, $verbs, $tenant);
        }

        $id = DB::table('tbluser')->insertGetId($over + ['user_name' => 'u' . uniqid(), 'first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1]);

        return $this->people[] = ['id' => $id, 'profile' => $profile, 'tenant' => $tenant, 'h' => ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken]];
    }

    /** Every right the fixture catalogue's steps need, for a person who should see everything their role is for. @return array<string, list<string>> */
    protected function allFixtureRights(): array
    {
        $rights = [];

        foreach (CatalogueRegistry::current()->steps() as $step) {
            // the verb of the step and view with it: a screen is only in somebody's menu when they can view it, which the Roles and Permissions screen ticks together with add and edit
            $rights[$step->gate->link] = array_values(array_unique([...($rights[$step->gate->link] ?? []), 'view', $step->gate->right]));
        }

        return $rights;
    }

    protected function viewerOf(array $person): Viewer
    {
        return new Viewer($person['tenant'], $person['id'], $person['profile'], RoleKey::forProfileId($person['profile']));
    }

    /** A call to the Onboarding API as a person. @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    protected function onboarding(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, '/api/platform/onboarding' . $path, $body);
    }

    /** The right to see everyone's progress, on the hidden management row. */
    protected function giveManageRight(array $person, bool $makeRow = true): void
    {
        if ($makeRow && ! DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/onboarding')->exists()) {
            $this->menu('/platform-services/onboarding', ['status' => 0, 'menu_name' => 'Onboarding progress of everyone']);
        }

        $this->grant($person['profile'], '/platform-services/onboarding', ['view'], $person['tenant']);
        Cache::flush();
    }
}
