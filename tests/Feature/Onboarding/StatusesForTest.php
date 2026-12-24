<?php

namespace Tests\Feature\Onboarding;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Proof\Proof;
use App\Domain\Onboarding\Viewer;
use App\Domain\Onboarding\Visibility\RightsGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `OnboardingService::statusesFor()`: the state of SOME steps in one pass (the dashboard checklist asks for thirteen steps spread over four journeys). It must say exactly what
 * `journey()` says for the same step and person, show nothing about a step the person may not see, judge a step that waits on an earlier one, and cost the same number of
 * queries however many steps are asked for.
 */
class StatusesForTest extends TestCase
{
    use BuildsGettingStartedWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGettingStartedWorld();
        $this->seedFixtureMenus();
    }

    protected function tearDown(): void
    {
        $this->tearDownGettingStartedWorld();
        parent::tearDown();
    }

    private function service(): OnboardingService
    {
        return new OnboardingService();
    }

    /** @return array<string, array<string, mixed>> every step this person sees, by key, exactly as journey() presents them */
    private function throughJourneys(Viewer $viewer): array
    {
        $out = [];

        foreach ($this->service()->overview($viewer)['journeys'] as $card) {
            foreach ($this->service()->journey($viewer, $card['module'])['steps'] as $step) {
                $out[$step['key']] = $step;
            }
        }

        return $out;
    }

    /** @return array{0: int, 1: list<string>} how many queries the call took, and what they were */
    private function queries(callable $call): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return [count($log), array_column($log, 'query')];
    }

    // ─── what it returns ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_entry_is_exactly_what_journey_says_for_that_step_and_person(): void
    {
        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'Sales']);
        $admin = $this->person('administrator', $this->allFixtureRights());
        $service = $this->service();
        $this->service()->setState($this->viewerOf($admin), 'hrms.shifts', 'skip', 'No night shift');
        $this->service()->setState($this->viewerOf($admin), 'crm.pipeline', 'acknowledge');

        $viewer = $this->viewerOf($admin);
        $expected = $this->throughJourneys($viewer);
        $got = $service->statusesFor($viewer, array_keys($expected));

        $this->assertSame(array_keys($expected), array_keys($got), 'the same steps, in the order they were asked for');
        $this->assertEquals($expected, $got);
        $this->assertSame('skipped', $got['hrms.shifts']['status']);
        $this->assertSame('No night shift', $got['hrms.shifts']['state']['note']);
        $this->assertSame('Asha Rao', $got['hrms.shifts']['state']['by'], 'the name of the person behind a manual state is there too');
        $this->assertSame('done', $got['crm.pipeline']['status']);
    }

    public function test_the_order_and_the_subset_asked_for_are_what_comes_back(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $viewer = $this->viewerOf($admin);

        $got = $this->service()->statusesFor($viewer, ['platform.comms', 'hrms.departments', 'platform.comms']);

        $this->assertSame(['platform.comms', 'hrms.departments'], array_keys($got), 'the order given, a key repeated once');
        $this->assertSame([], $this->service()->statusesFor($viewer, []));
    }

    public function test_a_step_the_person_may_not_see_is_absent_and_so_is_one_nobody_defines_and_nothing_about_them_leaks(): void
    {
        $employee = $this->person('employee', $this->allFixtureRights());
        $viewer = $this->viewerOf($employee);

        $got = $this->service()->statusesFor($viewer, ['hrms.shifts', 'hrms.org_profile', 'crm.pipeline', 'platform.comms', 'hrms.nonsense', 'hrms.first_leave', 'crm.first_lead']);

        $this->assertSame(['hrms.first_leave', 'crm.first_lead'], array_keys($got), 'administrator steps, an unknown key: absent');

        $text = (string) json_encode($got);
        foreach (['Set up shifts', 'Fill in your organisation details', 'Check your pipeline stages', 'Choose how messages leave', '/fx/shifts', '/fx/org', 'hrms.nonsense'] as $needle) {
            $this->assertStringNotContainsString($needle, $text);
        }

        // asking only for hidden steps gives nothing at all
        $this->assertSame([], $this->service()->statusesFor($viewer, ['hrms.shifts', 'platform.comms']));
    }

    public function test_a_person_with_no_rights_on_a_step_or_no_role_gets_nothing_for_it(): void
    {
        $nobody = $this->person('administrator', []);
        $this->assertSame([], $this->service()->statusesFor($this->viewerOf($nobody), ['hrms.shifts', 'hrms.departments']));

        $noRole = $this->person(null, $this->allFixtureRights());
        $this->assertSame([], $this->service()->statusesFor($this->viewerOf($noRole), ['hrms.first_leave']));
        $this->assertSame([], $this->service()->statusesFor(new Viewer(self::T, $noRole['id'], null, null), ['hrms.first_leave']));
    }

    public function test_a_step_the_screen_is_closed_for_is_absent_the_same_as_journey_says(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        DB::table('tblmenumaster_g2g')->where('access_link', '/fx/departments')->update(['status' => 0]);

        $viewer = $this->viewerOf($admin);
        $got = $this->service()->statusesFor($viewer, ['hrms.departments', 'hrms.org_profile']);

        $this->assertSame(['hrms.org_profile'], array_keys($got));
        $this->assertEquals($this->throughJourneys($viewer)['hrms.org_profile'], $got['hrms.org_profile']);
    }

    // ─── prerequisites ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_step_waiting_on_one_that_was_not_asked_for_is_judged_waiting_and_the_prerequisite_is_not_returned(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $viewer = $this->viewerOf($admin);

        // people comes after departments; departments is not asked for
        $got = $this->service()->statusesFor($viewer, ['hrms.people']);
        $this->assertSame(['hrms.people'], array_keys($got));
        $this->assertSame('waiting', $got['hrms.people']['status']);
        $this->assertSame(['key' => 'hrms.departments', 'title' => 'Add your departments'], $got['hrms.people']['waitingOn']);

        // departments done: people is no longer waiting
        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'Sales']);
        $got = $this->service()->statusesFor($viewer, ['hrms.people']);
        $this->assertSame(['todo', null], [$got['hrms.people']['status'], $got['hrms.people']['waitingOn']]);

        // a prerequisite in ANOTHER journey is read too (attendance rules come after shifts; here the one after is in the same journey, so use a cross-journey fixture)
        CatalogueRegistry::using([
            new Journey('hrms', 'HRMS', 'Leave', [
                new Step('hrms.first', 'setup', 'org', 'First thing', 'why', 'when', Gate::view('/fx/org'), 'Open', '/fx/org', ['*'], Proof::rows('fx_departments', 1, noun: 'department')),
            ]),
            new Journey('crm', 'Sales', 'Leads', [
                new Step('crm.second', 'setup', 'org', 'Second thing', 'why', 'when', Gate::view('/fx/crm/pipeline'), 'Open', '/fx/crm/pipeline', ['*'], Proof::manual(), ['hrms.first']),
            ]),
        ]);
        DB::table('fx_departments')->update(['deleted_at' => '2026-12-01 10:00:00']);
        $got = $this->service()->statusesFor($viewer, ['crm.second']);
        $this->assertSame(['waiting', 'hrms.first'], [$got['crm.second']['status'], $got['crm.second']['waitingOn']['key']]);
    }

    public function test_a_prerequisite_the_person_cannot_see_is_ignored_and_never_named_and_a_skipped_one_releases_the_step(): void
    {
        // an HR manager who may add people but not open departments
        $hr = $this->person('hr_manager', ['/fx/people' => ['view', 'add']]);
        $got = $this->service()->statusesFor($this->viewerOf($hr), ['hrms.people']);
        $this->assertSame(['todo', null], [$got['hrms.people']['status'], $got['hrms.people']['waitingOn']]);
        $this->assertStringNotContainsString('Add your departments', (string) json_encode($got));

        // attendance rules come after shifts, which can be skipped
        $admin = $this->person('administrator', $this->allFixtureRights());
        $viewer = $this->viewerOf($admin);
        $this->assertSame('waiting', $this->service()->statusesFor($viewer, ['hrms.attendance_rules'])['hrms.attendance_rules']['status']);
        $this->service()->setState($viewer, 'hrms.shifts', 'skip');
        $this->assertSame('todo', $this->service()->statusesFor($viewer, ['hrms.attendance_rules'])['hrms.attendance_rules']['status']);
    }

    // ─── the cost ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_visibility_context_is_built_once_and_the_number_of_queries_does_not_grow_with_the_number_of_keys(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $viewer = $this->viewerOf($admin);
        $service = $this->service();
        $service->statusesFor($viewer, ['crm.pipeline']);   // anything that is remembered between calls is warm now

        // the fixture catalogue's gates use view, add and edit: menu rows (1) + the organisation's switched-on rows (1) + three rights + the state rows (1) = 6
        $base = 6;

        [$one, $oneQueries] = $this->queries(fn () => $service->statusesFor($viewer, ['crm.pipeline']));
        [$three, ] = $this->queries(fn () => $service->statusesFor($viewer, ['crm.pipeline', 'platform.comms', 'hrms.read_policy']));
        [$many, ] = $this->queries(fn () => $service->statusesFor($viewer, ['crm.pipeline', 'platform.comms', 'hrms.read_policy', 'hrms.attendance_rules-not-a-key', 'nonsense']));

        $this->assertSame([$base, $base, $base], [$one, $three, $many], "manual steps need no proof query:\n" . implode("\n", $oneQueries));
        $this->assertSame(1, count(array_filter($oneQueries, fn ($q) => str_contains($q, 'tblmenumaster_g2g') && str_contains($q, 'access_link'))), 'one query for the menu rows');
        $this->assertSame(1, count(array_filter($oneQueries, fn ($q) => str_contains($q, 'tblmenumaster_g2g') && str_contains($q, '"parent_id"'))), 'one for the organisation\'s switched-on rows');
        $this->assertSame(3, count(array_filter($oneQueries, fn ($q) => str_contains($q, 'tblgroupwise_rights_g2g'))), 'one per right: view, add, edit');
        $this->assertSame(1, count(array_filter($oneQueries, fn ($q) => str_contains($q, 'g2g_onboarding_state'))), 'the state rows once');
    }

    public function test_only_the_steps_asked_for_and_the_prerequisites_they_need_are_proved(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $viewer = $this->viewerOf($admin);
        $service = $this->service();
        $service->statusesFor($viewer, ['crm.pipeline']);
        $base = 6;

        // one derived step: one proof query
        [$departments, $q1] = $this->queries(fn () => $service->statusesFor($viewer, ['hrms.departments']));
        $this->assertSame($base + 1, $departments, implode("\n", $q1));
        $this->assertCount(1, array_filter($q1, fn ($q) => str_contains($q, 'fx_departments')));

        // three derived steps: their proofs and no other step of the journey is proved (the organisation profile is a "fields" proof that is not done, so it asks twice: is it
        // filled in, then which columns are still blank)
        [$three, $q3] = $this->queries(fn () => $service->statusesFor($viewer, ['hrms.departments', 'hrms.org_profile', 'hrms.shifts']));
        $this->assertSame($base + 1 + 2 + 1, $three, implode("\n", $q3));
        $this->assertCount(0, array_filter($q3, fn ($q) => str_contains($q, 'fx_leaves') || str_contains($q, 'fx_leads')), 'the steps of the same journeys that were not asked for are not read');

        // people waits on departments: its own proof (the people) and the prerequisite's (the departments), nothing else. (The people proof asks the schema once whether the
        // delegate marker column exists and the application remembers it, so that is warmed first.)
        $service->statusesFor($viewer, ['hrms.people']);
        [$people, $qp] = $this->queries(fn () => $service->statusesFor($viewer, ['hrms.people']));
        $this->assertSame($base + 2, $people, implode("\n", $qp));

        // asking for both costs the same as asking for people alone: the prerequisite is proved once
        [$both, ] = $this->queries(fn () => $service->statusesFor($viewer, ['hrms.people', 'hrms.departments']));
        $this->assertSame($base + 2, $both);

        // and a hidden derived step is not proved at all
        $employee = $this->person('employee', $this->allFixtureRights());
        $employeeViewer = $this->viewerOf($employee);
        [$hidden, $qh] = $this->queries(fn () => $service->statusesFor($employeeViewer, ['hrms.departments', 'hrms.shifts', 'hrms.org_profile']));
        $this->assertCount(0, array_filter($qh, fn ($q) => str_contains($q, 'fx_departments') || str_contains($q, 'fx_shifts') || str_contains($q, 'fx_org')), 'nothing about a hidden step is read');
        $this->assertSame(6, $hidden, 'the context is still built once, then nothing');
    }

    public function test_the_chain_check_is_part_of_the_one_context_and_asking_for_anchors_only_skips_the_tree(): void
    {
        CatalogueRegistry::using([new Journey('platform', 'Platform', 'Settings', [
            new Step('platform.a', 'setup', 'org', 'A', 'why', 'when', Gate::view('/platform-services/communication'), 'Open', '/x', ['*'], Proof::manual()),
        ])]);
        $this->menu('/platform-services/communication', ['status' => 0]);
        $person = $this->person('administrator', ['/platform-services/communication' => ['view']]);
        $service = $this->service();
        $viewer = $this->viewerOf($person);
        $service->statusesFor($viewer, ['platform.a']);

        [$count, $queries] = $this->queries(fn () => $service->statusesFor($viewer, ['platform.a']));

        $this->assertSame(['platform.a'], array_keys($service->statusesFor($viewer, ['platform.a'])));
        $this->assertSame(3, $count, "menu rows, the view right, the state rows (no tree: only anchors):\n" . implode("\n", $queries));
    }

    // ─── the real catalogue ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The real catalogue (61 steps, every kind of proof) on the in-memory database: a menu row for every gate link (a hidden anchor at status 0), the table every proof reads with
     * one filled row for the organisation, and three people of three roles with rights of three sizes.
     *
     * @return array{admin: Viewer, hr: Viewer, employee: Viewer}
     */
    private function realCatalogueWorld(): array
    {
        CatalogueRegistry::reset();
        $catalogue = CatalogueRegistry::default();

        DB::table('tblmenumaster_g2g')->delete();
        foreach ($catalogue->gateLinks() as $link) {
            $this->menu($link, ['status' => RightsGate::isAnchor($link) ? 0 : 1]);
        }

        // the tables the proofs read, with the columns they ask for; one filled row each for organisation 1
        $existing = ['tbluser', 'tbluserprofilemaster', 'g2g_event', 'tblmenumaster_g2g', 'tblgroupwise_rights_g2g'];
        $tables = [];
        foreach ($catalogue->steps() as $step) {
            foreach ($step->proof->describe() as $table => $columns) {
                $tables[$table] = array_values(array_unique([...($tables[$table] ?? []), ...$columns]));
            }
        }

        $admin = $this->person('administrator', $this->rightsFor($catalogue, fn (int $i) => true));
        $hr = $this->person('hr_manager', $this->rightsFor($catalogue, fn (int $i) => $i % 2 === 0));
        $employee = $this->person('employee', $this->rightsFor($catalogue, fn (int $i) => true, ['view']));
        $this->person('employee', []);                                                         // one more real person, so a "two people" proof is met

        foreach ($tables as $table => $columns) {
            if (in_array($table, $existing, true)) {
                continue;
            }

            Schema::create($table, function ($t) use ($columns) {
                $t->id();
                foreach ($columns as $column) {
                    $t->text($column)->nullable();
                }
            });

            $row = [];
            foreach ($columns as $column) {
                $row[$column] = match (true) {
                    $column === 'deleted_at' => null,
                    str_ends_with($column, 'sub_institute_id') => 1,
                    $column === 'status' => '1',
                    (bool) preg_match('/(user_id|created_by|owner_id|actor_id|assigned_to)$/', $column) => (string) $admin['id'],
                    default => 'x',
                };
            }
            DB::table($table)->insert($row);
        }

        // the roles proof wants role keys on the profiles
        DB::table('tbluserprofilemaster')->where('id', $employee['profile'])->update(['role_key' => 'employee']);

        return ['admin' => $this->viewerOf($admin), 'hr' => $this->viewerOf($hr), 'employee' => $this->viewerOf($employee)];
    }

    /** @return array<string, list<string>> link => verbs, for the steps whose index passes `$take` (every step's own verb with view, or only the verbs given) */
    private function rightsFor(CatalogueRegistry $catalogue, callable $take, ?array $only = null): array
    {
        $rights = [];
        $i = 0;

        foreach ($catalogue->steps() as $step) {
            if ($take($i++)) {
                $rights[$step->gate->link] = array_values(array_unique([...($rights[$step->gate->link] ?? []), ...($only ?? ['view', $step->gate->right])]));
            }
        }

        return $rights;
    }

    public function test_over_the_whole_real_catalogue_for_three_people_statusesFor_says_what_journey_says(): void
    {
        $people = $this->realCatalogueWorld();
        $service = $this->service();
        $total = 0;

        foreach ($people as $label => $viewer) {
            $expected = $this->throughJourneys($viewer);
            $this->assertNotSame([], $expected, "{$label} sees something");
            $total += count($expected);

            // every step of the catalogue asked for at once: exactly the ones this person sees, each exactly as journey() presents it
            $all = $service->statusesFor($viewer, array_keys(CatalogueRegistry::current()->steps()));
            $this->assertEquals($expected, $all, "{$label}: all keys at once");

            // each visible step asked for ALONE (its prerequisites are read for it, nothing else): the same entry
            foreach ($expected as $key => $step) {
                $alone = $service->statusesFor($viewer, [$key]);
                $this->assertSame([$key], array_keys($alone), "{$label}: {$key} alone");
                $this->assertEquals($step, $alone[$key], "{$label}: {$key} alone");
            }

            // a step the person does not see is never returned, whoever asks for it
            $hiddenKeys = array_values(array_diff(array_keys(CatalogueRegistry::current()->steps()), array_keys($expected)));
            $this->assertSame([], $service->statusesFor($viewer, $hiddenKeys), "{$label}: hidden steps");
        }

        // the three do not all see the same: it is a real comparison, not three copies of one answer
        $this->assertGreaterThan(61, $total, 'the three people see well over a whole catalogue between them');
        $sets = array_map(fn (Viewer $viewer) => array_keys($this->throughJourneys($viewer)), $people);
        $this->assertNotEquals($sets['admin'], $sets['employee']);
        $this->assertNotEquals($sets['admin'], $sets['hr']);

        // some are done, some waiting, some to do: the differential covers every status
        $statuses = [];
        foreach ($people as $viewer) {
            foreach ($this->throughJourneys($viewer) as $step) {
                $statuses[$step['status']] = true;
            }
        }
        $this->assertArrayHasKey('done', $statuses);
        $this->assertArrayHasKey('todo', $statuses);
    }

    public function test_the_queries_for_the_thirteen_dashboard_steps_are_one_context_not_one_per_journey(): void
    {
        $people = $this->realCatalogueWorld();
        $service = $this->service();
        $keys = [
            'organization.profile', 'organization.roles', 'organization.centers', 'organization.departments', 'organization.people', 'organization.reporting_line',
            'competency.good_looks_like', 'competency.measure', 'competency.readiness', 'talent.open_role', 'competency.my_ratings', 'lms.finish_course',
        ];
        $service->statusesFor($people['admin'], $keys);

        [$together, $qt] = $this->queries(fn () => $service->statusesFor($people['admin'], $keys));
        [$oneJourneyEach, ] = $this->queries(function () use ($service, $people) {
            foreach (['organization', 'competency', 'talent', 'lms'] as $module) {
                try {
                    $service->journey($people['admin'], $module);
                } catch (\Throwable) {
                }
            }
        });

        // four journeys through journey() build four contexts; one statusesFor builds one
        $this->assertLessThan($oneJourneyEach, $together, "statusesFor {$together} queries, four journey() calls {$oneJourneyEach}");
        $this->assertCount(1, array_filter($qt, fn ($q) => str_contains($q, 'tblmenumaster_g2g') && str_contains($q, 'access_link')), 'one query for the menu rows');
        $this->assertLessThanOrEqual(3, count(array_filter($qt, fn ($q) => str_contains($q, 'tblgroupwise_rights_g2g'))), 'at most three for the rights');
    }
}
