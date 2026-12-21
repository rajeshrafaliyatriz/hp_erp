<?php

namespace Tests\Feature\Onboarding;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The five Onboarding routes through the real routes, middleware and rights matrix on the in-memory database: who may call, what each answers, what each writes and what it
 * refuses (CONTRACT.md section 6).
 */
class OnboardingApiTest extends TestCase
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

    private function events(string $type): array
    {
        return DB::table('g2g_event')->where('type', $type)->orderBy('id')->get()->all();
    }

    // ─── who may call ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nobody_is_answered_with_401_in_the_usual_envelope_on_every_route(): void
    {
        foreach ([['GET', '/overview'], ['GET', '/journeys/hrms'], ['POST', '/steps/hrms.shifts'], ['POST', '/seen'], ['GET', '/people']] as [$method, $path]) {
            $none = $this->json($method, '/api/platform/onboarding' . $path, []);
            $bad = $this->withHeaders(['Authorization' => 'Bearer not-a-token'])->json($method, '/api/platform/onboarding' . $path, []);

            foreach ([$none, $bad] as $response) {
                $response->assertStatus(401);
                $this->assertFalse($response->json('success'), "{$method} {$path}");
                $this->assertArrayHasKey('message', $response->json());
            }
        }
    }

    public function test_every_route_asks_for_what_it_should_and_only_people_asks_for_a_right(): void
    {
        $found = [];

        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/platform/onboarding')) {
                continue;
            }

            $found[$route->methods()[0] . ' ' . substr($route->uri(), strlen('api/platform/onboarding/'))] = array_values(array_filter(
                $route->gatherMiddleware(),
                fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'platformright'),
            ));
        }
        ksort($found);

        $this->assertSame([
            'GET journeys/{module}' => [],
            'GET overview' => [],
            'GET people' => ['platformright:/platform-services/onboarding,view'],
            'POST seen' => [],
            'POST steps/{key}' => [],
        ], $found);

        // and every one sits behind the token, the rate limit and the context
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/platform/onboarding')) {
                $this->assertContains(\App\Http\Middleware\AiAuth::class, $route->gatherMiddleware());
                $this->assertContains(\App\Http\Middleware\AiContextHydrator::class, $route->gatherMiddleware());
            }
        }
    }

    public function test_the_organisation_and_the_person_come_from_the_token_never_from_the_request(): void
    {
        $theirs = $this->person('administrator', $this->allFixtureRights(), self::T2);
        DB::table('fx_departments')->insert(['sub_institute_id' => 2, 'name' => 'Theirs']);
        $mine = $this->person('administrator', $this->allFixtureRights());

        $headers = $mine['h'] + ['X-AI-Institute-Id' => '2', 'X-MCP-Institute-Id' => '2'];
        $response = $this->withHeaders($headers)->json('GET', '/api/platform/onboarding/journeys/hrms?sub_institute_id=2&user_id=' . $theirs['id'] . '&role=employee');

        $steps = array_column($response->assertOk()->json('data.steps'), 'status', 'key');
        $this->assertSame('todo', $steps['hrms.departments'], 'organisation 2 has a department; the caller is organisation 1');
    }

    // ─── overview and journey ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_overview_has_the_contracts_shape(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());

        $response = $this->onboarding('GET', '/overview', $admin)->assertOk();

        $this->assertTrue($response->json('success'));
        $this->assertNull($response->json('errors'));
        $this->assertSame(['role' => 'administrator', 'roleLabel' => 'Administrator', 'canManage' => false, 'notice' => null], $response->json('data.viewer'));

        $card = $response->json('data.journeys.0');
        $this->assertSame(['module', 'title', 'blurb', 'isNew', 'setup', 'mine', 'next'], array_keys($card));
        $this->assertSame(['hrms', 'HRMS', 'Leave, attendance, payroll', true], [$card['module'], $card['title'], $card['blurb'], $card['isNew']]);
        $this->assertSame(['done', 'total', 'skipped'], array_keys($card['setup']));
        $this->assertSame(['key', 'title', 'scope'], array_keys($card['next']));
        $this->assertSame(['hrms', 'crm', 'platform'], array_column($response->json('data.journeys'), 'module'));
    }

    public function test_overview_can_be_narrowed_to_one_module_and_a_hidden_or_unknown_one_just_gives_none(): void
    {
        $employee = $this->person('employee', $this->allFixtureRights());

        $this->assertSame(['crm'], array_column($this->onboarding('GET', '/overview?module=crm', $employee)->assertOk()->json('data.journeys'), 'module'));
        $this->assertSame([], $this->onboarding('GET', '/overview?module=platform', $employee)->assertOk()->json('data.journeys'));
        $this->assertSame([], $this->onboarding('GET', '/overview?module=nonsense', $employee)->assertOk()->json('data.journeys'));
    }

    public function test_a_journey_has_the_contracts_step_shape(): void
    {
        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'Sales']);
        $admin = $this->person('administrator', $this->allFixtureRights());

        $data = $this->onboarding('GET', '/journeys/hrms', $admin)->assertOk()->json('data');
        $this->assertSame(['module' => 'hrms', 'title' => 'HRMS', 'blurb' => 'Leave, attendance, payroll'], array_diff_key($data, ['steps' => 1]));

        $departments = array_column($data['steps'], null, 'key')['hrms.departments'];
        $this->assertSame([
            'key', 'kind', 'scope', 'title', 'why', 'doneWhen', 'status', 'detail', 'progress', 'action', 'waitingOn', 'canSkip', 'canAcknowledge', 'state',
        ], array_keys($departments));
        $this->assertSame(['setup', 'org', 'done', '1 department', ['have' => 1, 'need' => 1]], [$departments['kind'], $departments['scope'], $departments['status'], $departments['detail'], $departments['progress']]);
        $this->assertSame(['label' => 'Open departments', 'link' => '/fx/departments'], $departments['action']);
        $this->assertSame([false, false, null, null], [$departments['canSkip'], $departments['canAcknowledge'], $departments['waitingOn'], $departments['state']]);
    }

    public function test_a_journey_with_nothing_visible_and_one_nobody_defined_are_both_404_with_the_same_body(): void
    {
        $employee = $this->person('employee', $this->allFixtureRights());

        $hidden = $this->onboarding('GET', '/journeys/platform', $employee)->assertNotFound();
        $unknown = $this->onboarding('GET', '/journeys/nonsense', $employee)->assertNotFound();

        $this->assertSame($hidden->json(), $unknown->json());
        $this->assertFalse($hidden->json('success'));
    }

    public function test_a_person_with_no_role_is_told_so_in_the_overview_and_gets_404_everywhere_else(): void
    {
        $nobody = $this->person(null, $this->allFixtureRights());

        $this->assertSame('no_role', $this->onboarding('GET', '/overview', $nobody)->assertOk()->json('data.viewer.notice'));
        $this->assertSame([], $this->onboarding('GET', '/overview', $nobody)->json('data.journeys'));
        $this->onboarding('GET', '/journeys/hrms', $nobody)->assertNotFound();
        $this->onboarding('POST', '/steps/hrms.shifts', $nobody, ['action' => 'skip'])->assertNotFound();
        $this->onboarding('GET', '/people', $nobody)->assertForbidden();
    }

    // ─── steps ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_skip_then_reopen_persists_in_the_state_table_and_in_what_the_next_request_says(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());

        $skipped = $this->onboarding('POST', '/steps/hrms.shifts', $admin, ['action' => 'skip', 'note' => 'We have no night shift'])->assertOk();
        $this->assertSame('skipped', $skipped->json('data.status'));
        $this->assertSame('We have no night shift', $skipped->json('data.state.note'));

        $row = DB::table('g2g_onboarding_state')->first();
        $this->assertSame([1, 0, 'hrms.shifts', 'skipped', 'We have no night shift', $admin['id']], [$row->sub_institute_id, $row->user_id, $row->step_key, $row->status, $row->note, $row->actor_id]);

        // a later request, even from another administrator, sees it
        $other = $this->person('administrator', $this->allFixtureRights());
        $this->assertSame('skipped', array_column($this->onboarding('GET', '/journeys/hrms', $other)->json('data.steps'), 'status', 'key')['hrms.shifts']);

        $reopened = $this->onboarding('POST', '/steps/hrms.shifts', $other, ['action' => 'reopen'])->assertOk();
        $this->assertSame(['todo', null], [$reopened->json('data.status'), $reopened->json('data.state')]);
        $this->assertSame(0, DB::table('g2g_onboarding_state')->count());
    }

    public function test_the_state_table_cannot_hold_two_rows_for_one_person_and_step(): void
    {
        $row = ['sub_institute_id' => 1, 'user_id' => 0, 'step_key' => 'hrms.shifts', 'status' => 'skipped', 'actor_id' => 5];
        DB::table('g2g_onboarding_state')->insert($row);

        $this->expectException(QueryException::class);
        DB::table('g2g_onboarding_state')->insert($row);
    }

    public function test_the_same_step_for_another_person_or_another_organisation_is_a_different_row(): void
    {
        $row = ['sub_institute_id' => 1, 'user_id' => 0, 'step_key' => 'hrms.shifts', 'status' => 'skipped', 'actor_id' => 5];
        DB::table('g2g_onboarding_state')->insert($row);
        DB::table('g2g_onboarding_state')->insert(['user_id' => 9] + $row);
        DB::table('g2g_onboarding_state')->insert(['sub_institute_id' => 2] + $row);

        $this->assertSame(3, DB::table('g2g_onboarding_state')->count());
    }

    public function test_a_derived_step_cannot_be_ticked_by_hand_and_a_step_that_cannot_be_skipped_cannot_be_skipped(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());

        $acknowledge = $this->onboarding('POST', '/steps/hrms.departments', $admin, ['action' => 'acknowledge'])->assertStatus(422);
        $this->assertFalse($acknowledge->json('success'));
        $this->assertNotEmpty($acknowledge->json('message'));

        $this->onboarding('POST', '/steps/hrms.departments', $admin, ['action' => 'skip'])->assertStatus(422);
        $this->onboarding('POST', '/steps/hrms.people', $admin, ['action' => 'skip'])->assertStatus(422);
        $this->onboarding('POST', '/steps/hrms.departments', $admin, ['action' => 'dance'])->assertStatus(422);
        $this->onboarding('POST', '/steps/hrms.departments', $admin, [])->assertStatus(422);
        $this->onboarding('POST', '/steps/hrms.shifts', $admin, ['action' => 'skip', 'note' => str_repeat('x', 256)])->assertStatus(422);
        $this->onboarding('POST', '/steps/hrms.shifts', $admin, ['action' => 'skip', 'note' => ['a']])->assertStatus(422);

        $this->assertSame(0, DB::table('g2g_onboarding_state')->count(), 'not one refusal wrote anything');
        $this->assertSame([], $this->events('getting_started.step_skipped'));
    }

    public function test_a_step_that_is_already_done_cannot_be_skipped(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        DB::table('fx_shifts')->insert(['sub_institute_id' => 1, 'active' => 1]);

        $this->onboarding('POST', '/steps/hrms.shifts', $admin, ['action' => 'skip'])->assertStatus(422);
        $this->assertSame(0, DB::table('g2g_onboarding_state')->count());
    }

    public function test_an_unknown_step_and_a_step_the_person_cannot_see_are_both_404_with_the_same_body_whatever_the_action(): void
    {
        $employee = $this->person('employee', $this->allFixtureRights());

        foreach (['skip', 'acknowledge', 'reopen', 'dance'] as $action) {
            $hidden = $this->onboarding('POST', '/steps/hrms.shifts', $employee, ['action' => $action])->assertNotFound();      // an administrator's step
            $unknown = $this->onboarding('POST', '/steps/hrms.nonsense', $employee, ['action' => $action])->assertNotFound();

            $this->assertSame($hidden->json(), $unknown->json(), $action);
        }

        $this->onboarding('POST', '/steps/hrms.shifts', $employee, [])->assertNotFound();
        $this->assertSame(0, DB::table('g2g_onboarding_state')->count());
    }

    public function test_a_step_cannot_be_acted_on_by_somebody_without_the_right_its_own_screen_asks_for(): void
    {
        $hr = $this->person('hr_manager', ['/fx/departments' => ['view'], '/fx/policy' => ['view']]);   // departments needs edit

        $this->onboarding('POST', '/steps/hrms.departments', $hr, ['action' => 'acknowledge'])->assertNotFound();
        $this->onboarding('POST', '/steps/hrms.read_policy', $hr, ['action' => 'acknowledge'])->assertOk();
    }

    public function test_skip_acknowledge_and_reopen_each_write_one_audit_event_and_saying_it_twice_writes_no_second(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());

        $this->onboarding('POST', '/steps/hrms.shifts', $admin, ['action' => 'skip', 'note' => 'No night shift'])->assertOk();
        $this->onboarding('POST', '/steps/hrms.shifts', $admin, ['action' => 'skip', 'note' => 'No night shift'])->assertOk();

        $skipped = $this->events('getting_started.step_skipped');
        $this->assertCount(1, $skipped, 'the same skip twice is one action');
        $this->assertSame([1, 'onboarding_step'], [(int) $skipped[0]->sub_institute_id, $skipped[0]->entity_type]);
        $this->assertSame($admin['id'], (int) $skipped[0]->actor_id);
        $payload = json_decode($skipped[0]->payload, true);
        $this->assertSame(['hrms.shifts', 'No night shift', 'org'], [$payload['with']['step'], $payload['with']['note'], $payload['with']['scope']]);

        $this->onboarding('POST', '/steps/crm.pipeline', $admin, ['action' => 'acknowledge'])->assertOk();
        $this->onboarding('POST', '/steps/crm.pipeline', $admin, ['action' => 'acknowledge'])->assertOk();
        $this->assertCount(1, $this->events('getting_started.step_acknowledged'));

        $this->onboarding('POST', '/steps/crm.pipeline', $admin, ['action' => 'reopen'])->assertOk();
        $this->onboarding('POST', '/steps/crm.pipeline', $admin, ['action' => 'reopen'])->assertOk();
        $this->assertCount(1, $this->events('getting_started.step_reopened'));

        // skip, reopen and skip again are two real skips: the second must not be lost to the first one's key
        $this->onboarding('POST', '/steps/hrms.shifts', $admin, ['action' => 'reopen'])->assertOk();
        $this->onboarding('POST', '/steps/hrms.shifts', $admin, ['action' => 'skip'])->assertOk();
        $this->assertCount(2, $this->events('getting_started.step_skipped'), 'two real skips of the same step');
    }

    public function test_the_audit_module_key_is_getting_started_and_not_onboarding(): void
    {
        foreach (['step_skipped', 'step_acknowledged', 'step_reopened'] as $name) {
            $this->assertSame('getting_started', \App\Domain\Audit\AuditCatalogue::moduleFor("getting_started.{$name}"));
            $this->assertTrue(\App\Domain\Audit\AuditCatalogue::has("getting_started.{$name}"));
        }

        $this->assertSame('Getting started', \App\Domain\Audit\AuditCatalogue::moduleName('getting_started'));
        $this->assertArrayHasKey('getting_started', (array) config('audit.modules'));
        $this->assertArrayHasKey('onboarding', (array) config('audit.modules'), 'the Talent module key is untouched');
    }

    // ─── seen ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_seen_marks_only_the_journeys_the_person_can_see_and_refuses_a_malformed_list(): void
    {
        $employee = $this->person('employee', $this->allFixtureRights());

        $this->assertSame(['hrms'], $this->onboarding('POST', '/seen', $employee, ['modules' => ['hrms', 'platform', 'nonsense']])->assertOk()->json('data.modules'));
        $this->onboarding('POST', '/seen', $employee, [])->assertStatus(422);
        $this->onboarding('POST', '/seen', $employee, ['modules' => 'hrms'])->assertStatus(422);
        $this->onboarding('POST', '/seen', $employee, ['modules' => [['hrms']]])->assertStatus(422);

        $this->assertSame(['journey:hrms'], DB::table('g2g_onboarding_state')->pluck('step_key')->all());
    }

    // ─── people ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_people_is_403_without_the_right_and_200_with_it(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $this->onboarding('GET', '/people', $admin)->assertForbidden();

        $this->giveManageRight($admin);
        $response = $this->onboarding('GET', '/people', $admin)->assertOk();

        $this->assertSame(['people', 'page', 'pages', 'total'], array_keys($response->json('data')));
        $this->assertTrue($this->onboarding('GET', '/overview', $admin)->json('data.viewer.canManage'));
    }

    public function test_the_service_refuses_people_on_its_own_even_when_the_route_is_not_in_the_way(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $noRole = new \App\Domain\Onboarding\Viewer(self::T, $admin['id'], null, null);
        $service = new \App\Domain\Onboarding\OnboardingService();

        foreach ([$this->viewerOf($admin), $noRole] as $viewer) {
            try {
                $service->people($viewer);
                $this->fail('people were listed to somebody without the right');
            } catch (\App\Domain\Onboarding\Errors\OnboardingForbidden) {
                $this->addToAssertionCount(1);
            }
        }

        $this->giveManageRight($admin);
        $this->assertSame(1, $service->people($this->viewerOf($admin))['total']);
    }

    public function test_the_management_right_is_its_own_row_and_other_rights_do_not_open_people(): void
    {
        $hr = $this->person('hr_manager', $this->allFixtureRights());
        $this->menu('/platform-services/onboarding', ['status' => 0, 'menu_name' => 'Onboarding progress of everyone']);
        $this->grant($hr['profile'], '/platform-services/onboarding', [], self::T);                      // a row, with no right on it

        $this->onboarding('GET', '/people', $hr)->assertForbidden();
        $this->assertFalse($this->onboarding('GET', '/overview', $hr)->json('data.viewer.canManage'));

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', $hr['profile'])->where('menu_id', $this->menuId('/platform-services/onboarding'))->update(['can_view' => 1]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->onboarding('GET', '/people', $hr)->assertOk();
    }

    public function test_people_lists_only_real_people_of_the_callers_organisation(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights(), self::T, ['first_name' => 'Zed']);
        $this->giveManageRight($admin);
        $asha = $this->person('employee', ['/fx/leave' => ['view']], self::T, ['first_name' => 'Asha']);
        $this->person('employee', [], self::T, ['first_name' => 'Suspended', 'status' => 0]);
        $this->person('employee', [], self::T, ['first_name' => 'Deleted', 'deleted_at' => '2026-12-01 10:00:00']);
        $this->person('administrator', [], self::T, ['first_name' => 'Delegate', 'group_home_user_id' => 99]);
        $this->person('employee', ['/fx/leave' => ['view']], self::T2, ['first_name' => 'Othertenant']);

        $data = $this->onboarding('GET', '/people', $admin)->assertOk()->json('data');

        $this->assertSame(['Asha Rao', 'Zed Rao'], array_column($data['people'], 'name'));
        $this->assertSame(2, $data['total']);
        $this->assertSame([1, 1], [$data['page'], $data['pages']]);
        $this->assertStringNotContainsString('Othertenant', json_encode($data));
        $this->assertStringNotContainsString('Delegate', json_encode($data));
        $this->assertStringNotContainsString('Suspended', json_encode($data));

        $person = $data['people'][0];
        $this->assertSame(['id', 'name', 'roleLabel', 'done', 'total', 'next'], array_keys($person));
        $this->assertSame([$asha['id'], 'Employee', 0, 1, 'Apply for your first leave'], [$person['id'], $person['roleLabel'], $person['done'], $person['total'], $person['next']]);

        // she applies for leave: her line moves, nobody else's does
        DB::table('fx_leaves')->insert(['sub_institute_id' => 1, 'user_id' => $asha['id']]);
        $person = $this->onboarding('GET', '/people', $admin)->json('data.people.0');
        $this->assertSame([1, 1, null], [$person['done'], $person['total'], $person['next']]);
    }

    public function test_people_counts_each_persons_own_view_and_can_be_narrowed_to_a_module(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights(), self::T, ['first_name' => 'Admin']);
        $this->giveManageRight($admin);
        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'Sales']);

        $all = array_column($this->onboarding('GET', '/people', $admin)->json('data.people'), null, 'name');
        $hrms = array_column($this->onboarding('GET', '/people?module=hrms', $admin)->json('data.people'), null, 'name');
        $crm = array_column($this->onboarding('GET', '/people?module=crm', $admin)->json('data.people'), null, 'name');

        $this->assertSame([10, 1], [$all['Admin Rao']['total'], $all['Admin Rao']['done']], '7 hrms + 2 crm + 1 platform steps, departments done');
        $this->assertSame([7, 1], [$hrms['Admin Rao']['total'], $hrms['Admin Rao']['done']]);
        $this->assertSame([2, 0], [$crm['Admin Rao']['total'], $crm['Admin Rao']['done']]);
        $this->onboarding('GET', '/people?module=nonsense', $admin)->assertNotFound();
    }

    public function test_people_is_paged_by_fifty_and_a_page_past_the_end_is_empty(): void
    {
        $admin = $this->person('administrator', [], self::T, ['first_name' => 'A']);
        $this->giveManageRight($admin);
        $profile = $admin['profile'];
        for ($i = 1; $i <= 59; $i++) {
            DB::table('tbluser')->insert(['user_name' => "p{$i}", 'first_name' => sprintf('B%02d', $i), 'last_name' => 'X', 'sub_institute_id' => 1, 'user_profile_id' => $profile, 'status' => 1]);
        }

        $one = $this->onboarding('GET', '/people?page=1', $admin)->json('data');
        $two = $this->onboarding('GET', '/people?page=2', $admin)->json('data');
        $past = $this->onboarding('GET', '/people?page=9', $admin)->json('data');

        $this->assertSame([50, 10, 0], [count($one['people']), count($two['people']), count($past['people'])]);
        $this->assertSame([60, 2, 60, 2], [$one['total'], $one['pages'], $two['total'], $two['pages']]);
        $this->assertSame([], array_intersect(array_column($one['people'], 'id'), array_column($two['people'], 'id')), 'no person on both pages');
        $this->assertSame(['A Rao', 'B01 X'], array_slice(array_column($one['people'], 'name'), 0, 2), 'ordered by name');
    }

    public function test_the_queries_people_makes_do_not_grow_with_the_number_of_people(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $this->giveManageRight($admin);
        $employee = $this->person('employee', $this->allFixtureRights());
        $service = new \App\Domain\Onboarding\OnboardingService();
        $count = function () use ($service, $admin) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = $service->people($this->viewerOf($admin));
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$queries, $result['total']];
        };

        $count();                      // warm the one cached lookup (the id of the management row) so it is not counted
        [$few, $fewTotal] = $count();

        foreach (range(1, 48) as $i) {
            DB::table('tbluser')->insert(['user_name' => "e{$i}", 'first_name' => "E{$i}", 'sub_institute_id' => 1, 'user_profile_id' => $employee['profile'], 'status' => 1]);
        }
        foreach (range(1, 10) as $i) {
            DB::table('fx_leaves')->insert(['sub_institute_id' => 1, 'user_id' => $i]);
        }
        [$many, $manyTotal] = $count();

        $this->assertSame([2, 50], [$fewTotal, $manyTotal]);
        $this->assertSame($few, $many, "the page of 2 people took {$few} queries, the page of 50 took {$many}");
        $this->assertLessThanOrEqual(30, $many, 'and it is a small number');
    }

    // ─── failure ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_database_failure_is_a_generic_500_that_shows_no_sql(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        Schema::drop('g2g_onboarding_state');

        $response = $this->onboarding('GET', '/overview', $admin)->assertStatus(500);

        $this->assertFalse($response->json('success'));
        $this->assertSame('The request could not be completed.', $response->json('message'));
        $this->assertStringNotContainsStringIgnoringCase('select', $response->getContent());
        $this->assertStringNotContainsString('g2g_onboarding_state', $response->getContent());
    }
}
