<?php

namespace Tests\Feature;

use App\Support\MenuRightsEnforcement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * D1 (14 Dec 2026): the menu rights on the write routes, in SHADOW (count what would be refused, refuse nothing) and ENFORCE (refuse with 403), through the REAL middleware, tokens and
 * rights rows of the Roles and Permissions world (see BuildsRolePermissionsWorld).
 *
 * Two test rules over test-only routes under api/zz-d1/. `directory` is judged by the Employee Directory menu row (4), whose rights in the world are: Admin (801) everything,
 * HR (802), HR Executive (803) and Employee (804) View only. `team` is judged by a menu row that exists on no host (the "a missing row never refuses" case).
 */
class MenuRightsEnforcementTest extends TestCase
{
    use BuildsRolePermissionsWorld;

    /** @var array<string,string> */
    private array $tokens = [];

    /** @var array<int,array<string,mixed>> */
    private array $events = [];

    /** How many times a controller closure ran, per route: the proof that a refused request never reached it. */
    private static array $reached = [];

    private const DIRECTORY = '/module/organizational-management/user-management/employee-directory';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRolePermissionsWorld();

        (require database_path('migrations/2027_01_13_090000_create_menu_right_shadow_log_table.php'))->up();

        MenuRightsEnforcement::flushReported();
        self::$reached = [];

        config(['menu_rights_enforcement' => [
            'mode' => 'shadow',
            'enforce_rules' => [],
            'hold_rules' => [],
            'administrator_bypass' => true,
            'rules' => [
                'directory' => [
                    'menu' => self::DIRECTORY,
                    'paths' => ['api/zz-d1/directory', 'api/zz-d1/directory/*'],
                    'except' => ['api/zz-d1/directory/me'],
                    'action_paths' => ['api/zz-d1/directory/create' => 'add'],
                ],
                'team' => [
                    'menu' => '/module/no/such/screen',
                    'paths' => ['api/zz-d1/team'],
                ],
            ],
        ]]);

        $reply = function (int $status = 200) {
            return function (Request $request) use ($status) {
                self::$reached[$request->path()] = (self::$reached[$request->path()] ?? 0) + 1;

                return response()->json(['ok' => $status < 400], $status);
            };
        };

        foreach (['post', 'put', 'patch', 'delete', 'get'] as $verb) {
            Route::$verb('api/zz-d1/directory', $reply());
            Route::$verb('api/zz-d1/directory/{id}', $reply());
            Route::$verb('api/zz-d1/team', $reply());
        }
        Route::post('api/zz-d1/directory/me', $reply());
        Route::post('api/zz-d1/directory/create', $reply());
        Route::post('api/zz-d1/failing', $reply(422));
        Route::post('api/zz-d1/directory-failing', $reply(422));
        Route::post('api/zz-d1/other', $reply());
    }

    /** Give a role rights on the directory menu row: [view, add, edit, delete]. */
    private function grant(int $profile, array $rights): void
    {
        DB::table('tblgroupwise_rights_g2g')->updateOrInsert(['profile_id' => $profile, 'menu_id' => 4], [
            'can_view' => $rights[0], 'can_add' => $rights[1], 'can_edit' => $rights[2], 'can_delete' => $rights[3], 'sub_institute_id' => (string) self::T,
        ]);
    }

    /** @return array<int,object> the refusal rows (not the evaluated counters) */
    private function refusals(?string $mode = null): array
    {
        return DB::table('menu_right_shadow_log')->where('mode', '<>', 'seen')->when($mode, fn ($q) => $q->where('mode', $mode))->orderBy('id')->get()->all();
    }

    private function seen(string $rule = 'directory'): int
    {
        return (int) DB::table('menu_right_shadow_log')->where('mode', 'seen')->where('rule', $rule)->sum('hits');
    }

    // ---- SHADOW ----------------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_in_shadow_a_role_without_the_right_is_not_refused_and_the_refusal_is_counted_once_per_route(): void
    {
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory', ['x' => 1])->assertOk()->assertJsonPath('ok', true);
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory', ['x' => 2])->assertOk();

        $rows = $this->refusals();
        $this->assertCount(1, $rows, 'one row per day, organisation, role, route and right, with a counter');
        $this->assertSame('shadow', $rows[0]->mode);
        $this->assertSame('directory', $rows[0]->rule);
        $this->assertSame(804, (int) $rows[0]->profile_id, 'the ROLE of the caller');
        $this->assertSame(self::T, (int) $rows[0]->sub_institute_id);
        $this->assertSame('add|edit', $rows[0]->action, 'a POST needs add OR edit');
        $this->assertSame('POST', $rows[0]->method);
        $this->assertSame('api/zz-d1/directory', $rows[0]->route);
        $this->assertSame(4, (int) $rows[0]->menu_id);
        $this->assertSame(2, (int) $rows[0]->hits);
        $this->assertSame(200, (int) $rows[0]->last_status);
        $this->assertSame(2, self::$reached['api/zz-d1/directory'], 'nothing was refused: the controller ran both times');
        $this->assertSame(2, $this->seen(), 'both writes were evaluated');
    }

    public function test_a_role_that_holds_the_right_is_evaluated_but_never_counted_as_refused(): void
    {
        $this->grant(803, [1, 0, 1, 0]);   // HR Executive may edit

        $this->asPerson('x1', 'POST', 'api/zz-d1/directory')->assertOk();
        $this->asPerson('x1', 'PUT', 'api/zz-d1/directory/7')->assertOk();

        $this->assertSame([], $this->refusals());
        $this->assertSame(2, $this->seen(), 'seen, so "nobody would be refused" is evidence and not silence');
    }

    public function test_each_method_asks_for_its_own_right(): void
    {
        $this->grant(803, [1, 1, 0, 0]);   // add only

        $this->asPerson('x1', 'POST', 'api/zz-d1/directory')->assertOk();            // add or edit: holds add
        $this->asPerson('x1', 'PUT', 'api/zz-d1/directory/7')->assertOk();           // needs edit
        $this->asPerson('x1', 'PATCH', 'api/zz-d1/directory/7')->assertOk();         // needs edit
        $this->asPerson('x1', 'DELETE', 'api/zz-d1/directory/7')->assertOk();        // needs delete

        $actions = collect($this->refusals())->mapWithKeys(fn ($r) => [$r->method => $r->action])->all();

        $this->assertSame(['PUT' => 'edit', 'PATCH' => 'edit', 'DELETE' => 'delete'], $actions, 'POST was allowed by the Add right; the other three were not');
    }

    public function test_action_paths_fix_the_right_for_one_path_whatever_the_method(): void
    {
        $this->grant(803, [1, 0, 1, 0]);   // edit but not add

        $this->asPerson('x1', 'POST', 'api/zz-d1/directory/create')->assertOk();   // this path only CREATES: needs add

        $rows = $this->refusals();
        $this->assertCount(1, $rows);
        $this->assertSame('add', $rows[0]->action);
    }

    public function test_self_service_paths_reads_other_paths_and_safe_methods_are_never_judged(): void
    {
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory/me')->assertOk();   // an `except` path: a person's own record
        $this->asPerson('e1', 'GET', 'api/zz-d1/directory')->assertOk();       // a read
        $this->asPerson('e1', 'GET', 'api/zz-d1/directory/7')->assertOk();
        $this->asPerson('e1', 'POST', 'api/zz-d1/other')->assertOk();          // no rule names it

        $this->assertSame(0, DB::table('menu_right_shadow_log')->count(), 'not even an evaluated counter');
    }

    public function test_an_administrator_is_never_judged_while_the_bypass_is_on_and_is_when_it_is_off(): void
    {
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 801)->where('menu_id', 4)->delete();   // the Administrator role loses its row

        $this->asPerson('a1', 'POST', 'api/zz-d1/directory')->assertOk();
        $this->assertSame(0, DB::table('menu_right_shadow_log')->where('mode', '<>', 'seen')->count());

        config(['menu_rights_enforcement.administrator_bypass' => false]);
        $this->asPerson('a1', 'POST', 'api/zz-d1/directory')->assertOk();

        $rows = $this->refusals();
        $this->assertCount(1, $rows, 'with the bypass off the administrator is a role like any other: this is how a missing administrator row is found');
        $this->assertSame(801, (int) $rows[0]->profile_id);
    }

    public function test_a_request_that_did_not_succeed_is_evaluated_but_not_counted_as_a_refusal(): void
    {
        config(['menu_rights_enforcement.rules.directory.paths' => ['api/zz-d1/directory-failing']]);

        $this->asPerson('e1', 'POST', 'api/zz-d1/directory-failing')->assertStatus(422);

        $this->assertSame([], $this->refusals(), 'enforcing would not have changed what the person saw');
        $this->assertSame(1, $this->seen());
    }

    public function test_the_route_is_stored_with_record_ids_made_generic(): void
    {
        $this->asPerson('e1', 'PUT', 'api/zz-d1/directory/123')->assertOk();
        $this->asPerson('e1', 'PUT', 'api/zz-d1/directory/9d9c2f3e-1b2a-4c5d-8e9f-0a1b2c3d4e5f')->assertOk();
        $this->asPerson('e1', 'PUT', 'api/zz-d1/directory/456')->assertOk();

        $routes = collect($this->refusals())->pluck('route', 'route')->keys()->sort()->values()->all();

        $this->assertSame(['api/zz-d1/directory/{id}', 'api/zz-d1/directory/{uuid}'], $routes, 'two ids of one route are ONE row, and no record id is kept');
        $this->assertSame(2, (int) DB::table('menu_right_shadow_log')->where('route', 'api/zz-d1/directory/{id}')->value('hits'));
    }

    public function test_no_token_a_bad_token_and_an_unknown_account_are_not_judged_here(): void
    {
        $this->json('POST', 'api/zz-d1/directory', [], ['Accept' => 'application/json'])->assertOk();
        $this->withHeaders(['Authorization' => 'Bearer not-a-token', 'Accept' => 'application/json'])->json('POST', 'api/zz-d1/directory')->assertOk();

        DB::table('tbluser')->where('id', 4)->update(['sub_institute_id' => null]);   // an account with no organisation
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory')->assertOk();

        $this->assertSame(0, DB::table('menu_right_shadow_log')->count(), 'the route\'s own gate answers these, as before');
    }

    public function test_a_rule_whose_menu_row_does_not_exist_never_refuses(): void
    {
        config(['menu_rights_enforcement.mode' => 'enforce']);

        $this->asPerson('e1', 'POST', 'api/zz-d1/team')->assertOk();

        $this->assertSame([], $this->refusals());
        $this->assertSame(1, $this->seen('team'));
    }

    public function test_a_log_that_cannot_be_written_never_hurts_the_request(): void
    {
        Schema::drop('menu_right_shadow_log');

        $this->asPerson('e1', 'POST', 'api/zz-d1/directory')->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(1, self::$reached['api/zz-d1/directory']);
    }

    // ---- ENFORCE ---------------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_in_enforce_a_role_without_the_right_gets_403_and_the_controller_is_not_reached(): void
    {
        config(['menu_rights_enforcement.mode' => 'enforce']);

        $response = $this->asPerson('e1', 'POST', 'api/zz-d1/directory')->assertStatus(403);

        $response->assertJsonPath('code', 'menu_right_denied');
        $response->assertJsonPath('status', false);
        $response->assertJsonPath('status_code', 0);
        $response->assertJsonPath('rule', 'directory');
        $this->assertStringContainsString('add or edit', (string) $response->json('message'));
        $this->assertArrayNotHasKey('api/zz-d1/directory', self::$reached, 'refused before the controller');

        $rows = $this->refusals('enforced');
        $this->assertCount(1, $rows, 'an enforced refusal is counted too, so a wrong one is seen the same day');
        $this->assertSame(403, (int) $rows[0]->last_status);
    }

    public function test_in_enforce_a_role_that_holds_the_right_and_an_administrator_pass(): void
    {
        config(['menu_rights_enforcement.mode' => 'enforce']);
        $this->grant(803, [1, 0, 1, 0]);

        $this->asPerson('x1', 'PUT', 'api/zz-d1/directory/7')->assertOk();
        $this->asPerson('a1', 'DELETE', 'api/zz-d1/directory/7')->assertOk();
        $this->asPerson('x1', 'DELETE', 'api/zz-d1/directory/7')->assertStatus(403);   // edit is not delete

        $this->assertSame(2, self::$reached['api/zz-d1/directory/7']);
    }

    public function test_the_individual_deny_beats_the_group_grant_as_everywhere_else(): void
    {
        config(['menu_rights_enforcement.mode' => 'enforce']);
        $this->grant(803, [1, 1, 1, 1]);
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 803)->where('menu_id', 4)->update(['right_edit' => 'deny']);

        $this->asPerson('x1', 'PUT', 'api/zz-d1/directory/7')->assertStatus(403);
        $this->asPerson('x1', 'DELETE', 'api/zz-d1/directory/7')->assertOk();
    }

    public function test_an_internal_error_in_enforce_lets_the_request_through(): void
    {
        config(['menu_rights_enforcement.mode' => 'enforce']);
        Schema::drop('tblgroupwise_rights_g2g');   // the rights cannot be read

        $this->asPerson('e1', 'POST', 'api/zz-d1/directory')->assertOk();
        $this->assertSame(1, self::$reached['api/zz-d1/directory'], 'an error is not a refusal: only "this role holds no such right" refuses');
    }

    // ---- THE MODES -------------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_phased_flip_one_rule_at_a_time_and_the_brake(): void
    {
        // shadow globally, one rule enforced
        config(['menu_rights_enforcement.enforce_rules' => ['directory']]);
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory')->assertStatus(403);

        // enforce globally, the same rule held in shadow
        config(['menu_rights_enforcement.mode' => 'enforce', 'menu_rights_enforcement.enforce_rules' => [], 'menu_rights_enforcement.hold_rules' => ['directory']]);
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory')->assertOk();
        $this->assertCount(1, $this->refusals('shadow'));

        // the hold beats the enforce list
        config(['menu_rights_enforcement.enforce_rules' => ['directory']]);
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory')->assertOk();

        // a rule's own pin, under the shadow default
        config(['menu_rights_enforcement.mode' => 'shadow', 'menu_rights_enforcement.enforce_rules' => [], 'menu_rights_enforcement.hold_rules' => [], 'menu_rights_enforcement.rules.directory.mode' => 'enforce']);
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory')->assertStatus(403);
    }

    public function test_off_is_a_kill_switch_nothing_is_read_written_or_refused(): void
    {
        config(['menu_rights_enforcement.mode' => 'off', 'menu_rights_enforcement.enforce_rules' => ['directory'], 'menu_rights_enforcement.rules.directory.mode' => 'enforce']);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory')->assertOk();
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        $this->assertSame(0, DB::table('menu_right_shadow_log')->count());
        $this->assertStringNotContainsString('menu_right_shadow_log', $queries);
        $this->assertStringNotContainsString('tblgroupwise_rights_g2g', $queries, 'no rights were read for the check');
    }

    public function test_an_unknown_mode_is_shadow_never_enforce(): void
    {
        foreach (['enforced', 'ENFORCE ', 'on', '', 'true'] as $typed) {
            config(['menu_rights_enforcement.mode' => $typed]);
            $expected = trim(strtolower($typed)) === 'enforce' ? 'enforce' : 'shadow';
            $this->assertSame($expected, MenuRightsEnforcement::globalMode(), "typed: '{$typed}'");
        }
    }

    // ---- THE REPORT ------------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_report_tells_who_would_be_refused_and_how_much_was_evaluated(): void
    {
        $this->grant(803, [1, 0, 1, 0]);

        $this->asPerson('e1', 'POST', 'api/zz-d1/directory');       // Employee: would be refused
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory');
        $this->asPerson('e1', 'DELETE', 'api/zz-d1/directory/5');
        $this->asPerson('x1', 'PUT', 'api/zz-d1/directory/5');       // allowed
        $this->asPerson('e1', 'POST', 'api/zz-d1/team');             // a rule with no menu row: evaluated, never refused

        Artisan::call('rights:shadow-report', ['--json' => true, '--days' => 7]);
        $report = json_decode(Artisan::output(), true);

        $directory = collect($report['summary'])->firstWhere('rule', 'directory');
        $this->assertSame(4, $directory['evaluated_writes']);
        $this->assertSame(3, $directory['would_refuse']);
        $this->assertSame(1, $directory['would_refuse_roles']);
        $this->assertSame(1, $directory['would_refuse_organisations']);
        $this->assertSame(0, $directory['refused_in_enforce']);
        $this->assertStringStartsWith('review', $directory['verdict']);

        $team = collect($report['summary'])->firstWhere('rule', 'team');
        $this->assertSame(1, $team['evaluated_writes']);
        $this->assertSame('clean so far (1 days of data)', $team['verdict']);

        $who = collect($report['detail']['directory']);
        $this->assertSame(['804 Employee'], $who->pluck('role')->unique()->values()->all());
        $this->assertSame(2, $who->firstWhere('request', 'POST /api/zz-d1/directory')['hits']);
        $this->assertSame('add or edit', $who->firstWhere('request', 'POST /api/zz-d1/directory')['needs']);
        $this->assertArrayNotHasKey('team', $report['detail']);
    }

    public function test_the_report_filters_by_rule_and_window_and_says_when_the_table_is_missing(): void
    {
        $this->asPerson('e1', 'POST', 'api/zz-d1/directory');
        DB::table('menu_right_shadow_log')->update(['day' => now()->subDays(30)->toDateString()]);

        Artisan::call('rights:shadow-report', ['--json' => true, '--days' => 7]);
        $this->assertSame([], json_decode(Artisan::output(), true)['detail'], 'last month is outside a seven-day window');

        Artisan::call('rights:shadow-report', ['--json' => true, '--days' => 60, '--rule' => 'team']);
        $summary = json_decode(Artisan::output(), true)['summary'];
        $this->assertSame(['team'], array_column($summary, 'rule'));
        $this->assertSame('no data (nothing evaluated)', $summary[0]['verdict'], 'a rule nobody wrote to is not "clean": silence is not evidence');

        Schema::drop('menu_right_shadow_log');
        $this->assertSame(1, Artisan::call('rights:shadow-report'));
    }

    // ---- THE PIECES ------------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_first_matching_rule_wins_and_a_narrower_rule_can_come_first(): void
    {
        config(['menu_rights_enforcement.rules' => [
            'narrow' => ['menu' => self::DIRECTORY, 'paths' => ['api/zz-d1/directory/special']],
            'broad' => ['menu' => self::DIRECTORY, 'paths' => ['api/zz-d1/directory/*']],
        ]]);

        $special = Request::create('/api/zz-d1/directory/special', 'POST');
        $other = Request::create('/api/zz-d1/directory/12', 'POST');

        $this->assertSame('narrow', MenuRightsEnforcement::match($special)[0]);
        $this->assertSame('broad', MenuRightsEnforcement::match($other)[0]);
        $this->assertNull(MenuRightsEnforcement::match(Request::create('/api/zz-d1/directory/12', 'GET')));
        $this->assertNull(MenuRightsEnforcement::match(Request::create('/api/zz-d1/directory/12', 'OPTIONS')));
    }

    public function test_a_pattern_led_by_methods_judges_only_those_methods(): void
    {
        // PUT on a record is the person's own self-rating (never judged); DELETE on the same address is an administrator's (judged)
        config(['menu_rights_enforcement.rules.directory.except' => ['PUT api/zz-d1/directory/*']]);

        $this->asPerson('e1', 'PUT', 'api/zz-d1/directory/7')->assertOk();
        $this->asPerson('e1', 'PATCH', 'api/zz-d1/directory/7')->assertOk();
        $this->asPerson('e1', 'DELETE', 'api/zz-d1/directory/7')->assertOk();

        $methods = collect($this->refusals())->pluck('method')->sort()->values()->all();
        $this->assertSame(['DELETE', 'PATCH'], $methods, 'the excepted verb was not counted, the others were');
        $this->assertSame(2, $this->seen(), 'and the excepted one was not even evaluated');

        $put = Request::create('/api/zz-d1/directory/7', 'PUT');
        $this->assertTrue(MenuRightsEnforcement::matchesAny($put, ['PUT|PATCH api/zz-d1/directory/*']));
        $this->assertFalse(MenuRightsEnforcement::matchesAny($put, ['DELETE api/zz-d1/directory/*']));
        $this->assertTrue(MenuRightsEnforcement::matchesAny($put, ['api/zz-d1/directory/*']), 'no method named = every write method');
        $this->assertFalse(MenuRightsEnforcement::matchesAny($put, ['']), 'an empty pattern matches nothing');
    }

    public function test_a_rule_may_name_several_screens_and_the_right_on_any_one_of_them_is_enough(): void
    {
        // the same write is sent from two screens: the Employee Directory (4) and Role and Permissions (3)
        config(['menu_rights_enforcement.rules.directory.menu' => [self::DIRECTORY, \App\Support\RolePolicy::ROLE_PERMISSIONS_LINK]]);

        // HR Executive holds Edit on the Role and Permissions row only
        DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => 803, 'menu_id' => 3, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 1, 'can_delete' => 0, 'sub_institute_id' => (string) self::T]);

        $this->asPerson('x1', 'PUT', 'api/zz-d1/directory/7')->assertOk();
        $this->assertSame([], $this->refusals(), 'Edit on the second screen is enough');

        $this->asPerson('x1', 'DELETE', 'api/zz-d1/directory/7')->assertOk();   // holds no Delete on either

        $rows = $this->refusals();
        $this->assertCount(1, $rows);
        $this->assertSame('delete', $rows[0]->action);
        $this->assertSame(4, (int) $rows[0]->menu_id, 'the log names the rule\'s first screen');
    }

    public function test_the_methods_default_rights_and_a_rules_own_override(): void
    {
        $rule = ['actions' => ['PUT' => ['edit', 'add']]];

        $this->assertSame(['add', 'edit'], MenuRightsEnforcement::requiredActions(Request::create('/x', 'POST'), []));
        $this->assertSame(['edit'], MenuRightsEnforcement::requiredActions(Request::create('/x', 'PATCH'), []));
        $this->assertSame(['delete'], MenuRightsEnforcement::requiredActions(Request::create('/x', 'DELETE'), []));
        $this->assertSame(['edit', 'add'], MenuRightsEnforcement::requiredActions(Request::create('/x', 'PUT'), $rule));
    }
}
