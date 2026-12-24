<?php

namespace Tests\Feature\Onboarding;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;
use App\Services\Onboarding\NextStepsService;
use App\Support\RoleKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/**
 * THE DASHBOARD CHECKLIST IS AN ADAPTER OVER THE ONBOARDING ENGINE (App\Services\Onboarding\NextStepsService).
 *
 * What is pinned, from what a person SEES: the old keys, the old response shape, the old order, "only what is still to do", "never a step the person may not see", "a hidden step
 * stays hidden", and the one rule the catalogue cannot hold (`enable_modules`, an administrator who can open no screen at all).
 *
 * The engine runs for real (rights gate, sidebar chain, audience, proofs, waiting, skipped) over a FIXTURE catalogue that uses the twelve real step keys but small fixture tables
 * and fixture screens, so these tests stay about the adapter and do not move when the real catalogue's copy is edited. A last group reads the REAL catalogue and checks that the
 * adapter's mapping still points at steps that exist, with a link the dashboard can resolve through the menu.
 */
class NextStepsAdapterTest extends TestCase
{
    private const T = 1;

    private const T2 = 2;

    /** Old key => the fixture step it stands for. The adapter's own table is checked against this one by `test_the_mapping_is_the_one_in_the_catalogue_document`. */
    private const MAP = [
        'org_profile' => 'organization.profile',
        'standard_roles' => 'organization.roles',
        'centers' => 'organization.centers',
        'departments' => 'organization.departments',
        'people' => 'organization.people',
        'reporting_line' => 'organization.reporting_line',
        'capability_framework' => 'competency.good_looks_like',
        'measure_capability' => 'competency.measure',
        'readiness' => 'competency.readiness',
        'open_roles' => 'talent.open_role',
        'my_capability' => 'competency.my_ratings',
        'my_learning' => 'lms.finish_course',
    ];

    /** The people a test created, so a rights row can be added later. @var list<array{id:int, profile:int, tenant:int}> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        // visibleToTenant() asks MySQL's FIND_IN_SET
        DB::connection()->getPdo()->sqliteCreateFunction(
            'FIND_IN_SET',
            fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1),
            2
        );

        Schema::create('tbluserprofilemaster', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function (Blueprint $t) {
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
        Schema::create('tblgroupwise_rights_g2g', function (Blueprint $t) {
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
        Schema::create('user_onboarding_status', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('feature');
            $t->timestamp('completed_at')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // one fixture table all the fixture proofs count: a row = "this was done"; `kind` says which step, `user_id` whose it is (0 = the organisation's)
        Schema::create('fx_marks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->default(0);
            $t->string('kind');
            $t->timestamp('deleted_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_20_100000_create_g2g_onboarding_state.php'))->up();

        app()->instance('group.marker_column', true);
        Cache::flush();
        RoleKey::flushCache();
        $this->people = [];

        CatalogueRegistry::using($this->fixtureCatalogue());
    }

    protected function tearDown(): void
    {
        CatalogueRegistry::reset();
        RoleKey::flushCache();
        Cache::flush();
        parent::tearDown();
    }

    // ─── the world ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<Journey> */
    private function fixtureCatalogue(): array
    {
        $everyone = ['*'];
        $setup = ['administrator', 'hr_manager', 'hr_executive'];
        $mark = fn (string $kind, bool $own = false) => Proof::rows('fx_marks', 1, where: [['kind', '=', $kind]], userColumn: $own ? 'user_id' : null, noun: $kind);

        $step = fn (string $key, string $kind, string $scope, string $title, string $link, array $audience, Gate $gate, Proof $proof, array $after = [], bool $skippable = false) => new Step(
            key: $key, kind: $kind, scope: $scope, title: $title, why: "Why: {$title}.", doneWhen: "Done when {$title}",
            gate: $gate, actionLabel: "Open {$link}", actionLink: $link, audience: $audience, proof: $proof, after: $after, skippable: $skippable,
        );

        return [
            new Journey('organization', 'Organisation', 'The company', [
                $step('organization.profile', 'setup', 'org', 'Fill in the organisation details', '/fx/profile', ['administrator', 'hr_manager'], Gate::edit('/fx/profile'), $mark('profile')),
                $step('organization.roles', 'setup', 'org', 'Check the standard roles', '/fx/roles', ['administrator'], Gate::view('/fx/roles'), $mark('roles')),
                $step('organization.centers', 'setup', 'org', 'Add your centers', '/fx/centers', $setup, Gate::add('/fx/centers'), $mark('centers'), [], true),
                $step('organization.departments', 'setup', 'org', 'Set up your departments', '/fx/departments', $setup, Gate::add('/fx/departments'), $mark('departments')),
                $step('organization.people', 'setup', 'org', 'Add your people', '/fx/people', $setup, Gate::add('/fx/people'), $mark('people')),
                $step('organization.reporting_line', 'setup', 'org', 'Record who reports to whom', '/fx/people', ['administrator', 'hr_manager'], Gate::edit('/fx/people'), $mark('reporting'), ['organization.people']),
            ]),
            new Journey('competency', 'Capability', 'Competencies and ratings', [
                $step('competency.good_looks_like', 'setup', 'org', 'Describe what good looks like', '/fx/library', ['administrator', 'hr_manager'], Gate::edit('/fx/library'), $mark('library')),
                $step('competency.measure', 'setup', 'org', 'Measure your people', '/fx/progress', [...$setup, 'department_head'], Gate::view('/fx/progress'), $mark('measure'), ['organization.people', 'competency.good_looks_like']),
                $step('competency.readiness', 'setup', 'org', 'Check what is switched on', '/fx/readiness', ['administrator', 'hr_manager'], Gate::view('/fx/readiness'), $mark('readiness'), ['competency.measure']),
                $step('competency.my_ratings', 'use', 'user', 'Rate your own capabilities', '/fx/my-capability', $everyone, Gate::view('/fx/my-capability'), $mark('rating', true)),
            ]),
            new Journey('talent', 'Talent', 'Hiring', [
                $step('talent.open_role', 'setup', 'org', 'Post your first opening', '/fx/recruitment', [...$setup, 'recruiter'], Gate::add('/fx/recruitment'), $mark('opening')),
            ]),
            new Journey('lms', 'Learning', 'Courses', [
                $step('lms.start_learning', 'use', 'user', 'Open your first lesson', '/fx/learning', $everyone, Gate::view('/fx/learning'), $mark('lesson', true)),
                $step('lms.finish_course', 'use', 'user', 'Finish your first course', '/fx/learning', $everyone, Gate::view('/fx/learning'), $mark('course', true), ['lms.start_learning']),
            ]),
        ];
    }

    /** A menu row for a link (one per link), a root row so the sidebar chain holds. */
    private function menuFor(string $link): int
    {
        $existing = DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id');

        return (int) ($existing ?: DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => "Row {$link}", 'access_link' => $link, 'parent_id' => 0, 'status' => 1]));
    }

    /**
     * A person with a role and the given rights (link => verbs), the rights stamped with their organisation.
     *
     * @param  array<string, list<string>>  $rights
     * @return array{id:int, profile:int, tenant:int}
     */
    private function person(?string $role, array $rights = [], int $tenant = self::T): array
    {
        // an id gap, so a profile id is never equal to a user id by accident
        DB::table('tbluserprofilemaster')->insert(['id' => 500 + count($this->people), 'name' => 'P' . count($this->people), 'role_key' => $role, 'sub_institute_id' => $tenant]);
        $profile = 500 + count($this->people);

        foreach ($rights as $link => $verbs) {
            $this->grant($profile, $link, $verbs, $tenant);
        }

        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . count($this->people), 'first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1]);

        return $this->people[] = ['id' => $id, 'profile' => $profile, 'tenant' => $tenant];
    }

    /** @param  list<string>  $verbs */
    private function grant(int $profile, string $link, array $verbs, ?int $stamp = self::T): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(
            ['sub_institute_id' => $stamp, 'menu_id' => $this->menuFor($link), 'profile_id' => $profile]
            + array_combine(array_map(fn ($verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1))
        );
    }

    /** Every right every fixture step needs (and view with it), for a person who should see all they are for. @return array<string, list<string>> */
    private function everything(): array
    {
        $rights = [];
        foreach (CatalogueRegistry::current()->steps() as $step) {
            $rights[$step->gate->link] = array_values(array_unique([...($rights[$step->gate->link] ?? []), 'view', $step->gate->right]));
        }

        return $rights;
    }

    private function done(string $kind, int $tenant = self::T, int $user = 0): void
    {
        DB::table('fx_marks')->insert(['sub_institute_id' => $tenant, 'user_id' => $user, 'kind' => $kind]);
    }

    /** @return array{role:?string, steps:list<array<string,mixed>>, dismissed:int} */
    private function ask(array $person): array
    {
        return app(NextStepsService::class)->forUser($person['tenant'], $person['id']);
    }

    /** @return list<string> the old keys the person is shown, in order */
    private function keys(array $person): array
    {
        return array_column($this->ask($person)['steps'], 'key');
    }

    // ─── what a person is shown ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_answer_has_the_old_shape_and_the_words_come_from_the_engine(): void
    {
        $admin = $this->person('administrator', $this->everything());

        $answer = $this->ask($admin);

        $this->assertSame(['role', 'steps', 'dismissed'], array_keys($answer));
        $this->assertSame('administrator', $answer['role']);
        $this->assertSame(0, $answer['dismissed']);

        foreach ($answer['steps'] as $shown) {
            $this->assertSame(['key', 'title', 'detail', 'action', 'link', 'menu_id'], array_keys($shown), $shown['key']);
            $this->assertIsString($shown['detail']);
            $this->assertIsInt($shown['menu_id'], 'a step the engine offers is routed through a menu row');
        }

        $profile = collect($answer['steps'])->firstWhere('key', 'org_profile');
        $this->assertSame('Fill in the organisation details', $profile['title'], 'the engine\'s title');
        $this->assertSame('Open /fx/profile', $profile['action'], 'the engine\'s button');
        $this->assertSame('/fx/profile', $profile['link'], 'the engine\'s destination');
        $this->assertSame($this->menuFor('/fx/profile'), $profile['menu_id'], 'the id of the menu row that carries the link, read from the link');
        $this->assertSame('Why: Fill in the organisation details.', $profile['detail'], 'the engine\'s own sentence');
    }

    public function test_only_what_is_still_to_do_is_shown_in_the_order_the_panel_has_always_used(): void
    {
        $admin = $this->person('administrator', $this->everything());

        // nothing is done. `reporting_line`, `measure_capability`, `readiness` and `my_learning` WAIT on an earlier step, so they are not offered yet.
        $this->assertSame(
            ['org_profile', 'standard_roles', 'centers', 'departments', 'people', 'capability_framework', 'open_roles', 'my_capability'],
            $this->keys($admin)
        );

        // doing a step removes it, and what waited on it appears
        $this->done('people');
        $this->done('library');
        $this->assertSame(
            ['org_profile', 'standard_roles', 'centers', 'departments', 'reporting_line', 'measure_capability', 'open_roles', 'my_capability'],
            $this->keys($admin),
            'people and the library are done; the reporting line and the measuring are next, in the panel\'s order'
        );

        $this->done('measure');
        $this->assertContains('readiness', $this->keys($admin));
        $this->assertNotContains('measure_capability', $this->keys($admin));
    }

    public function test_my_learning_stands_for_finishing_the_first_course(): void
    {
        // DECISION (Track A): the old step showed while a course was still OPEN; `lms.finish_course` is done when the first course is FINISHED and waits for a first lesson.
        $employee = $this->person('employee', $this->everything());

        $this->assertNotContains('my_learning', $this->keys($employee), 'no lesson opened yet: it waits');

        $this->done('lesson', self::T, $employee['id']);
        $shown = collect($this->ask($employee)['steps'])->firstWhere('key', 'my_learning');
        $this->assertNotNull($shown, 'a lesson is open and no course is finished');
        $this->assertSame('Finish your first course', $shown['title']);

        $this->done('course', self::T, $employee['id']);
        $this->assertNotContains('my_learning', $this->keys($employee), 'the first course is finished');
    }

    public function test_the_role_decides_whom_a_step_is_for_and_a_right_decides_whether_they_may_open_it(): void
    {
        $employee = $this->person('employee', $this->everything());
        $recruiter = $this->person('recruiter', $this->everything());
        $hr = $this->person('hr_executive', $this->everything());

        // an employee is shown the steps for everyone, never the setup steps (their audience is not the employee)
        $this->assertSame(['my_capability'], $this->keys($employee));
        $this->assertSame(['open_roles', 'my_capability'], $this->keys($recruiter));
        $this->assertSame(['centers', 'departments', 'people', 'open_roles', 'my_capability'], $this->keys($hr));
    }

    public function test_a_step_the_person_cannot_see_is_never_returned_or_named(): void
    {
        // Every screen exists and is switched on (as in a real organisation); this person simply holds no right on most of them. A leak would otherwise be hidden by a missing row.
        foreach (CatalogueRegistry::current()->gateLinks() as $link) {
            $this->menuFor($link);
        }

        // the right the step needs is more than the right the person holds: view is not add
        $admin = $this->person('administrator', ['/fx/people' => ['view'], '/fx/departments' => ['view', 'add'], '/fx/profile' => ['view', 'edit']]);

        $answer = $this->ask($admin);

        $this->assertSame(['org_profile', 'departments'], array_column($answer['steps'], 'key'));
        $everything = json_encode($answer);
        foreach (['Add your people', 'Add your centers', 'Open your first lesson', 'Post your first opening', 'Check the standard roles'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $everything, "the answer must say nothing about '{$hidden}'");
        }
    }

    public function test_a_screen_the_sidebar_does_not_reach_is_not_offered(): void
    {
        // the leaf may be opened, but its parent is switched off: the menu never shows it, so the dashboard must not send the person there
        $parent = DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Setup', 'access_link' => null, 'parent_id' => 0, 'status' => 0]);
        DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'Profile', 'access_link' => '/fx/profile', 'parent_id' => $parent, 'status' => 1]);
        $admin = $this->person('administrator', ['/fx/profile' => ['view', 'edit'], '/fx/departments' => ['view', 'add']]);

        $this->assertSame(['departments'], $this->keys($admin));
    }

    public function test_a_person_is_shown_only_the_work_of_their_own_organisation(): void
    {
        $other = $this->person('administrator', $this->everything(), self::T2);
        $mine = $this->person('administrator', $this->everything(), self::T);

        // the other organisation did everything; nothing of it counts for this one
        foreach (['profile', 'roles', 'centers', 'departments', 'people'] as $kind) {
            $this->done($kind, self::T2);
        }

        $this->assertSame(['org_profile', 'standard_roles', 'centers', 'departments', 'people', 'capability_framework', 'open_roles', 'my_capability'], $this->keys($mine));
        $this->assertSame(['reporting_line', 'capability_framework', 'open_roles', 'my_capability'], $this->keys($other), 'their own setup is done, and only theirs: the reporting line no longer waits');
    }

    public function test_a_step_skipped_on_the_setup_page_is_not_repeated_on_the_dashboard(): void
    {
        $admin = $this->person('administrator', $this->everything());
        $this->assertContains('centers', $this->keys($admin));

        // "we have one site": skipped for the whole organisation by an administrator, on the Onboarding page
        DB::table('g2g_onboarding_state')->insert(['sub_institute_id' => self::T, 'user_id' => 0, 'step_key' => 'organization.centers', 'status' => 'skipped', 'note' => 'One site', 'actor_id' => $admin['id'], 'created_at' => now(), 'updated_at' => now()]);

        $this->assertNotContains('centers', $this->keys($admin));
        $this->assertContains('departments', $this->keys($admin), 'the other steps are untouched');
    }

    // ─── a person's own dismissal ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_dismissed_step_stays_hidden_even_when_the_work_is_still_undone_or_comes_back(): void
    {
        $service = app(NextStepsService::class);
        $admin = $this->person('administrator', $this->everything());
        $other = $this->person('administrator', $this->everything());

        $this->assertTrue($service->dismiss(self::T, $admin['id'], 'departments'));

        $answer = $this->ask($admin);
        $this->assertNotContains('departments', array_column($answer['steps'], 'key'));
        $this->assertSame(1, $answer['dismissed']);
        $this->assertContains('departments', $this->keys($other), 'a dismissal is the person\'s own');

        // it was recorded the way it always was: per person, under the old key, with the organisation
        $row = DB::table('user_onboarding_status')->where('user_id', $admin['id'])->first();
        $this->assertSame('departments', $row->feature);
        $this->assertSame(self::T, (int) $row->sub_institute_id);
        $this->assertNotNull($row->completed_at);

        // done, then undone again (a department is removed): still hidden, which is the point of hiding it
        $this->done('departments');
        DB::table('fx_marks')->delete();
        $this->assertNotContains('departments', $this->keys($admin));
    }

    public function test_a_dismissal_made_before_this_change_still_counts_and_restoring_brings_the_step_back(): void
    {
        $service = app(NextStepsService::class);
        $admin = $this->person('administrator', $this->everything());

        // a row the old code wrote, under the old key
        DB::table('user_onboarding_status')->insert(['user_id' => $admin['id'], 'feature' => 'org_profile', 'completed_at' => now(), 'sub_institute_id' => self::T, 'created_by' => $admin['id'], 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotContains('org_profile', $this->keys($admin));

        $this->assertTrue($service->restore($admin['id'], 'org_profile'));
        $this->assertContains('org_profile', $this->keys($admin));
        $this->assertSame(0, $this->ask($admin)['dismissed']);

        // hiding it again revives the same row instead of adding another
        $this->assertTrue($service->dismiss(self::T, $admin['id'], 'org_profile'));
        $this->assertSame(1, DB::table('user_onboarding_status')->where('user_id', $admin['id'])->count());
        $this->assertNotContains('org_profile', $this->keys($admin));
    }

    public function test_only_the_thirteen_old_keys_can_be_dismissed(): void
    {
        $service = app(NextStepsService::class);
        $admin = $this->person('administrator', $this->everything());

        $this->assertFalse($service->dismiss(self::T, $admin['id'], 'organization.profile'), 'the engine\'s keys are not the dashboard\'s keys');
        $this->assertFalse($service->dismiss(self::T, $admin['id'], 'anything'));
        $this->assertSame(0, DB::table('user_onboarding_status')->count(), 'nothing is written for a key nobody reads');

        foreach ([...array_keys(self::MAP), 'enable_modules'] as $old) {
            $this->assertTrue($service->dismiss(self::T, $admin['id'], $old), $old);
        }
        $this->assertSame(13, $this->ask($admin)['dismissed']);
    }

    // ─── no role ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_whose_role_cannot_be_resolved_gets_nothing_and_no_guess(): void
    {
        $nobody = $this->person(null, $this->everything());   // a profile with no role key and an unknown name
        DB::table('user_onboarding_status')->insert(['user_id' => $nobody['id'], 'feature' => 'org_profile', 'completed_at' => now(), 'sub_institute_id' => self::T, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(['role' => null, 'steps' => [], 'dismissed' => 0], $this->ask($nobody));

        $noProfile = DB::table('tbluser')->insertGetId(['user_name' => 'x', 'sub_institute_id' => self::T, 'user_profile_id' => 0, 'status' => 1]);
        $this->assertSame(['role' => null, 'steps' => [], 'dismissed' => 0], app(NextStepsService::class)->forUser(self::T, $noProfile));
    }

    // ─── the one rule the catalogue cannot hold ────────────────────────────────────────────────────────────────────────────────────────

    public function test_enable_modules_fires_only_for_an_administrator_who_can_open_no_screen_at_all(): void
    {
        $locked = $this->person('administrator');   // no rights row at all: an empty sidebar

        $answer = $this->ask($locked);

        $this->assertSame(['enable_modules'], array_column($answer['steps'], 'key'));
        $this->assertSame([
            'key' => 'enable_modules',
            'title' => 'Switch on the modules your organisation uses',
            'detail' => 'Your account can reach no screens yet, so your sidebar is empty. Start here.',
            'action' => 'Open module configuration',
            'link' => '/settings/module-configuration',
            'menu_id' => null,
        ], $answer['steps'][0], 'the same words, the same application route, and no menu row (the panel pushes the route as it is)');

        // one screen they can open (any screen) and the rule is silent
        $this->grant($locked['profile'], '/fx/somewhere-else', ['view']);
        $this->assertNotContains('enable_modules', $this->keys($locked));
    }

    public function test_enable_modules_is_not_for_anyone_else_and_a_refusal_is_not_a_screen(): void
    {
        $hr = $this->person('hr_manager');
        $employee = $this->person('employee');
        $this->assertSame([], $this->keys($hr), 'only an administrator can open module configuration');
        $this->assertSame([], $this->keys($employee));

        // a rights row with can_view = 0 is a refusal: it is not a screen they can open
        $refused = $this->person('administrator');
        $this->grant($refused['profile'], '/fx/refused', ['add']);
        $this->assertSame(['enable_modules'], $this->keys($refused));

        // the organisation's own row wins over a legacy one for the same screen: a stamped refusal over an unstamped grant is still no screen
        $stamped = $this->person('administrator');
        $this->grant($stamped['profile'], '/fx/legacy', ['view'], null);
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => self::T, 'menu_id' => $this->menuFor('/fx/legacy'), 'profile_id' => $stamped['profile'], 'can_view' => 0]);
        $this->assertSame(['enable_modules'], $this->keys($stamped));

        // and the reverse: an unstamped grant alone is a screen
        $legacy = $this->person('administrator');
        $this->grant($legacy['profile'], '/fx/legacy', ['view'], null);
        $this->assertSame([], $this->keys($legacy));
    }

    public function test_enable_modules_can_be_dismissed_like_any_other_step(): void
    {
        $locked = $this->person('administrator');
        $this->assertTrue(app(NextStepsService::class)->dismiss(self::T, $locked['id'], 'enable_modules'));

        $this->assertSame([], $this->keys($locked));
        $this->assertSame(1, $this->ask($locked)['dismissed']);
    }

    // ─── nothing is typed into the adapter ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_adapter_resolves_nothing_by_numeric_menu_id_and_names_no_role_but_the_one_rule(): void
    {
        $source = (string) file_get_contents((new ReflectionClass(NextStepsService::class))->getFileName());

        $this->assertDoesNotMatchRegularExpression('/\bMENU_[A-Z_]+\b/', $source, 'no menu id constants');
        $this->assertDoesNotMatchRegularExpression("/'menu'\s*=>/", $source, 'no per-step menu id');
        $this->assertDoesNotMatchRegularExpression('/->where\(\s*[\'"]id[\'"]\s*,\s*\d+/', $source, 'no query by a typed id');
        $this->assertDoesNotMatchRegularExpression("/'roles'\s*=>/", $source, 'no per-step role list: the catalogue\'s audience decides');
        $this->assertSame(1, preg_match_all("/'administrator'/", $source), 'the administrator is named once: in the enable_modules rule');
    }

    // ─── the mapping ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_mapping_is_the_one_in_the_catalogue_document(): void
    {
        $steps = (new ReflectionClass(NextStepsService::class))->getReflectionConstant('STEPS')->getValue();
        $mapped = [];
        foreach ($steps as $row) {
            $mapped[$row['key']] = $row['step'];
        }

        $this->assertSame(['enable_modules', ...array_keys(self::MAP)], array_keys($mapped), 'the thirteen keys, in the panel\'s order');
        $this->assertSame(['enable_modules' => null] + self::MAP, $mapped);
    }

    public function test_every_mapped_step_exists_in_the_real_catalogue_and_opens_the_screen_it_is_gated_on(): void
    {
        CatalogueRegistry::reset();   // the real one
        $real = CatalogueRegistry::default();

        foreach (self::MAP as $old => $key) {
            $step = $real->step($key);
            $this->assertNotNull($step, "{$old} is carried by {$key}");
            // the dashboard resolves the destination through the sidebar by the menu row's link, so the button must open the screen the right is checked on
            $this->assertSame($step->gate->link, $step->actionLink, "{$old}: the button opens the screen the right was checked on");
            $this->assertNotSame('', trim($step->title));
            $this->assertNotSame('', trim($step->why));
        }
    }
}
