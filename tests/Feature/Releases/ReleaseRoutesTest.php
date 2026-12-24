<?php

namespace Tests\Feature\Releases;

use App\Domain\Audit\Floor\ChangeFloor;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BuildsReleasesWorld;
use Tests\TestCase;

/**
 * THE DOORS (CONTRACT.md section 6), through the real router, middleware and token: every route needs a token, the writing routes answer 404 to anybody who is not a platform owner,
 * the static paths are never read as a version, and who a person is comes from their token and from nothing they send.
 */
class ReleaseRoutesTest extends TestCase
{
    use BuildsReleasesWorld;

    /** @var array{id: int, profile: int, tenant: int, h: array<string, string>} */
    private array $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReleasesWorld();
        $this->owner = $this->owner();
    }

    protected function tearDown(): void
    {
        $this->tearDownReleasesWorld();
        parent::tearDown();
    }

    /** @return list<array{0: string, 1: string}> every route of the contract, as method and path under /api/platform/releases */
    private function everyRoute(): array
    {
        return [
            ['GET', '/summary'], ['GET', ''], ['GET', '/1.0.0'], ['GET', '/1.0.0/docs/a-page'], ['GET', '/search?q=ab'],
            ['GET', '/modules'], ['POST', ''], ['PUT', '/1'], ['POST', '/1/status'], ['DELETE', '/1'],
        ];
    }

    /** @return list<array{0: string, 1: string}> the routes only a platform owner may use */
    private function ownerRoutes(): array
    {
        return [['GET', '/modules'], ['POST', ''], ['PUT', '/1'], ['POST', '/1/status'], ['DELETE', '/1']];
    }

    // ─── the token ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_route_needs_a_token_and_says_so_in_the_usual_envelope(): void
    {
        $this->release('1.0.0', 'published');

        foreach ($this->everyRoute() as [$method, $path]) {
            $none = $this->releases($method, $path, null);
            $bad = $this->releases($method, $path, ['h' => ['Authorization' => 'Bearer not-a-token']]);

            foreach ([$none, $bad] as $response) {
                $response->assertStatus(401);
                $this->assertFalse($response->json('success'), "{$method} {$path}");
                $this->assertArrayHasKey('message', $response->json());
            }
        }
    }

    public function test_an_expired_token_is_refused_like_no_token(): void
    {
        DB::table('personal_access_tokens')->update(['expires_at' => '2026-12-01 00:00:00']);

        $this->releases('GET', '/summary', $this->owner)->assertStatus(401);
    }

    // ─── who may write ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_anybody_who_is_not_a_platform_owner_gets_404_on_every_writing_route_and_nothing_is_written(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $reader = $this->person();
        $before = $this->row($id);

        foreach ($this->ownerRoutes() as [$method, $path]) {
            $response = $this->releases($method, $path, $reader, ['version' => '9.9.9', 'title' => 'x', 'rev' => 1, 'to' => 'published']);

            $response->assertNotFound();
            $this->assertSame(['status' => 0, 'message' => 'Not found.'], $response->json(), "{$method} {$path}: the same answer as for a door that is not there");
        }

        $this->assertSame($before, $this->row($id));
        $this->assertSame(1, DB::table('g2g_releases')->count());
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_the_same_person_may_read_what_they_may_not_write(): void
    {
        $this->release('1.0.0', 'published');
        $reader = $this->person();

        foreach ([['GET', '/summary'], ['GET', ''], ['GET', '/1.0.0'], ['GET', '/search?q=Release']] as [$method, $path]) {
            $this->releases($method, $path, $reader)->assertOk();
        }
    }

    public function test_a_revoked_platform_owner_is_a_reader_from_the_next_request(): void
    {
        $this->release('1.0.0', 'draft');
        $this->releases('GET', '/modules', $this->owner)->assertOk();
        $this->assertTrue($this->releases('GET', '/summary', $this->owner)->json('data.viewer.can_manage'));
        $this->releases('GET', '/1.0.0', $this->owner)->assertOk();

        $this->revokeOwner($this->owner);

        $this->releases('GET', '/modules', $this->owner)->assertNotFound();
        $this->releases('POST', '', $this->owner, ['version' => '2.0.0', 'title' => 'x'])->assertNotFound();
        $this->assertFalse($this->releases('GET', '/summary', $this->owner)->json('data.viewer.can_manage'));
        $this->releases('GET', '/1.0.0', $this->owner)->assertNotFound();      // a draft is no longer theirs to see
    }

    public function test_a_platform_owner_can_use_every_writing_route(): void
    {
        $this->module('/module/crm', 'Sales & Marketing Intelligence');

        $modules = $this->releases('GET', '/modules', $this->owner)->assertOk()->json('data.modules');
        $this->assertSame([['link' => '/module/crm', 'label' => 'Sales & Marketing Intelligence'], ['link' => '/platform-services', 'label' => 'Platform services']], $modules);

        $id = $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => 'First'])->assertStatus(201)->json('data.id');
        $this->releases('PUT', "/{$id}", $this->owner, ['rev' => 1, 'title' => 'First, saved'])->assertOk();
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk();
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => 'Test'])->assertOk();
        $other = $this->releases('POST', '', $this->owner, ['version' => '1.1.0', 'title' => 'Second'])->json('data.id');
        $this->releases('DELETE', "/{$other}", $this->owner)->assertOk();
    }

    public function test_the_list_of_modules_for_the_editor_is_the_menus_level_one_rows_that_are_on_each_link_once_in_menu_order_and_platform_services_last(): void
    {
        $this->module('/module/b', 'Second', ['sort_order' => 2]);
        $this->module('/module/a', 'First', ['sort_order' => 1]);
        $this->module('/module/off', 'Switched off', ['status' => 0]);
        $this->module('/module/gone', 'Deleted', ['deleted_at' => self::NOW]);
        $this->module('/module/b', 'Second again', ['sort_order' => 3]);                                  // the same link: once
        $this->module('', 'No link');
        $this->module('/module/inside', 'A screen, not a module', ['parent_id' => 5, 'level' => 2]);
        $this->module('/module/for-six', 'Only organisation 6', ['sub_institute_id' => '6', 'sort_order' => 4]);

        $modules = $this->releases('GET', '/modules', $this->owner)->assertOk()->json('data.modules');

        $this->assertSame([
            ['link' => '/module/a', 'label' => 'First'], ['link' => '/module/b', 'label' => 'Second'], ['link' => '/module/for-six', 'label' => 'Only organisation 6'],
            ['link' => '/platform-services', 'label' => 'Platform services'],
        ], $modules, 'an owner is above the organisations: a module open to one organisation is still offered');
    }

    // ─── the router ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_router_has_exactly_the_routes_of_the_contract_with_the_middleware_each_one_needs(): void
    {
        $found = [];
        $order = [];

        foreach (app('router')->getRoutes()->getRoutes() as $position => $route) {
            if (! str_starts_with($route->uri(), 'api/platform/releases')) {
                continue;
            }

            $key = $route->methods()[0] . ' ' . substr($route->uri(), strlen('api/platform/'));
            $found[$key] = $route->gatherMiddleware();
            $order[$key] = $position;

            $this->assertContains(AiAuth::class, $route->gatherMiddleware(), $key);
            $this->assertContains(AiContextHydrator::class, $route->gatherMiddleware(), $key);
            $this->assertContains('api', $route->gatherMiddleware(), $key);
        }

        $owner = ['GET releases/modules', 'POST releases', 'PUT releases/{id}', 'POST releases/{id}/status', 'DELETE releases/{id}'];
        $reader = ['GET releases/summary', 'GET releases/search', 'GET releases', 'GET releases/{version}', 'GET releases/{version}/docs/{slug}'];

        $keys = array_keys($found);
        sort($keys);
        $all = array_merge($owner, $reader);
        sort($all);
        $this->assertSame($all, $keys, 'ten routes and no other');

        foreach ($owner as $key) {
            $this->assertContains('platform.owner', $found[$key], "{$key} is for platform owners");
        }
        foreach ($reader as $key) {
            $this->assertNotContains('platform.owner', $found[$key], "{$key} needs only the token");
            $this->assertEmpty(array_filter($found[$key], fn ($m) => is_string($m) && str_starts_with($m, 'platformright')), "{$key} carries no route right: what a person sees is decided line by line");
        }

        // the static paths are declared before the version routes
        foreach (['GET releases/summary', 'GET releases/search', 'GET releases/modules'] as $static) {
            $this->assertLessThan($order['GET releases/{version}'], $order[$static], "{$static} is declared before the version route");
        }
    }

    public function test_the_static_paths_are_never_read_as_a_version_and_a_version_is_never_read_as_a_static_path(): void
    {
        $match = fn (string $method, string $uri) => app('router')->getRoutes()->match(Request::create($uri, $method));
        $base = '/api/platform/releases';

        $this->assertSame('summary', $match('GET', "{$base}/summary")->getActionMethod());
        $this->assertSame('search', $match('GET', "{$base}/search")->getActionMethod());
        $this->assertSame('modules', $match('GET', "{$base}/modules")->getActionMethod());
        $this->assertSame('index', $match('GET', $base)->getActionMethod());
        $this->assertSame('show', $match('GET', "{$base}/1.0.0")->getActionMethod());
        $this->assertSame('show', $match('GET', "{$base}/12.345.6789")->getActionMethod());
        $this->assertSame('doc', $match('GET', "{$base}/1.0.0/docs/how-releases-work")->getActionMethod());
        $this->assertSame('store', $match('POST', $base)->getActionMethod());
        $this->assertSame('update', $match('PUT', "{$base}/12")->getActionMethod());
        $this->assertSame('status', $match('POST', "{$base}/12/status")->getActionMethod());
        $this->assertSame('destroy', $match('DELETE', "{$base}/12")->getActionMethod());

        // what no route answers
        foreach ([['GET', "{$base}/1.0"], ['GET', "{$base}/1.0.0.0"], ['GET', "{$base}/v1.0.0"], ['GET', "{$base}/1.0.0/docs/Not_A_Slug"], ['GET', "{$base}/1.0.0/docs/"], ['GET', "{$base}/nonsense"]] as [$method, $uri]) {
            try {
                $match($method, $uri);
                $this->fail("{$method} {$uri} was answered");
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }

        // a path that exists for another method
        foreach ([['PUT', "{$base}/summary"], ['DELETE', "{$base}/1.0.0"], ['POST', "{$base}/search"], ['PUT', "{$base}/1.0.0"]] as [$method, $uri]) {
            try {
                $match($method, $uri);
                $this->fail("{$method} {$uri} was answered");
            } catch (MethodNotAllowedHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_id_no_whole_number_could_hold_is_no_route_at_all_and_never_a_type_error(): void
    {
        $match = fn (string $method, string $uri) => app('router')->getRoutes()->match(Request::create($uri, $method));
        $base = '/api/platform/releases';
        $biggest = str_repeat('9', 18);

        // eighteen digits are still a route (the biggest, 999999999999999999, is far below PHP_INT_MAX), nineteen are not
        $this->assertSame('update', $match('PUT', "{$base}/{$biggest}")->getActionMethod());
        $this->assertSame('status', $match('POST', "{$base}/{$biggest}/status")->getActionMethod());
        $this->assertSame('destroy', $match('DELETE', "{$base}/{$biggest}")->getActionMethod());
        $this->assertSame('update', $match('PUT', "{$base}/007")->getActionMethod(), 'a number with leading zeros is the number');

        foreach (['1' . str_repeat('0', 18), '99999999999999999999', (string) PHP_INT_MAX, PHP_INT_MAX . '0', '0000000000000000001'] as $id) {
            foreach ([['PUT', ''], ['POST', '/status'], ['DELETE', '']] as [$method, $tail]) {
                try {
                    $match($method, "{$base}/{$id}{$tail}");
                    $this->fail("{$method} {$base}/{$id}{$tail} was answered by a route");
                } catch (NotFoundHttpException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        // and through the whole stack, as a platform owner: the person who passes the gate and would reach the controller. The answer is "not found", not a server error.
        $draft = $this->release('1.0.0', 'draft');
        $before = $this->row($draft);

        foreach ([['PUT', '', ['rev' => 1, 'title' => 'x']], ['POST', '/status', ['to' => 'published']], ['DELETE', '', []]] as [$method, $tail, $body]) {
            $response = $this->releases($method, "/99999999999999999999{$tail}", $this->owner, $body)->assertNotFound();

            $this->assertNotSame(500, $response->getStatusCode(), "{$method} {$tail}");
        }

        $this->assertSame($before, $this->row($draft));
        $this->assertSame(0, DB::table('g2g_event')->count());

        // eighteen digits that are no release are the ordinary "not found" of the service, with the usual envelope
        $unknown = $this->releases('PUT', "/{$biggest}", $this->owner, ['rev' => 1, 'title' => 'x'])->assertNotFound();
        $this->assertFalse($unknown->json('success'));
    }

    public function test_the_audit_floor_leaves_the_release_routes_to_the_events_the_writer_writes_and_a_save_that_changes_nothing_leaves_no_line_at_all(): void
    {
        // The floor is told which route a request used as the route was DECLARED (`api/platform/releases/{id}`), not as it was called (`.../12`): both are checked.
        $checked = 0;

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/platform/releases') && array_intersect($route->methods(), ['POST', 'PUT', 'DELETE']) !== []) {
                $this->assertTrue(ChangeFloor::skippedPath(ltrim($route->uri(), '/')), $route->methods()[0] . ' ' . $route->uri());
                $checked++;
            }
        }

        $this->assertSame(4, $checked, 'create, save, change the status, delete');

        foreach (['api/platform/releases', 'api/platform/releases/12', 'api/platform/releases/12/status'] as $called) {
            $this->assertTrue(ChangeFloor::skippedPath($called), $called);
        }

        foreach (['api/platform/onboarding/steps/{key}', 'api/platform/automations/{id}', 'api/platform/events/replay'] as $neighbour) {
            $this->assertFalse(ChangeFloor::skippedPath($neighbour), "{$neighbour} is still the floor's");
        }

        // The floor is switched off under PHPUnit; here it is on. A save that changes nothing writes no event of its own (nothing was recorded), and the floor must not write a
        // generic "made a change" line in its place.
        config(['audit.floor.mode' => 'on']);
        $id = $this->release('1.0.0', 'draft', ['title' => 'Same']);

        $this->releases('PUT', "/{$id}", $this->owner, ['rev' => 1, 'title' => 'Same'])->assertOk()->assertJsonPath('data.rev', 1);
        $this->assertSame([], DB::table('g2g_event')->pluck('type')->all(), 'a save that changes nothing leaves no trace');

        // the same request when the floor is not told to leave the release routes alone: the line it would write (what the entry in config/audit.php prevents)
        $skipped = (array) config('audit.floor.skip_paths');
        config(['audit.floor.skip_paths' => array_values(array_diff($skipped, ['api/platform/releases*']))]);

        $this->releases('PUT', "/{$id}", $this->owner, ['rev' => 1, 'title' => 'Same'])->assertOk();
        $this->assertSame(['http.change'], DB::table('g2g_event')->pluck('type')->all(), 'without the entry the floor writes its generic line');

        // a save that does change something: one event, the writer's own
        DB::table('g2g_event')->delete();
        config(['audit.floor.skip_paths' => $skipped]);

        $this->releases('PUT', "/{$id}", $this->owner, ['rev' => 1, 'title' => 'Changed'])->assertOk()->assertJsonPath('data.rev', 2);
        $this->assertSame(['releases.updated'], DB::table('g2g_event')->pluck('type')->all());
    }

    public function test_the_summary_through_the_whole_stack_is_the_summary_and_not_a_version(): void
    {
        $this->release('1.0.0', 'published');

        $summary = $this->releases('GET', '/summary', $this->person())->assertOk()->json('data');

        $this->assertSame(['viewer', 'current', 'upcoming', 'total_published', 'modules'], array_keys($summary));
        $this->releases('GET', '/search?q=Release', $this->person())->assertOk()->assertJsonStructure(['data' => ['query', 'results', 'truncated']]);
        $this->releases('GET', '/01.0.0', $this->person())->assertNotFound();
        $this->releases('GET', '/1.0.0.0', $this->person())->assertNotFound();
    }

    // ─── who a person is ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_who_a_person_is_and_which_organisation_they_are_in_come_from_the_token_and_from_nothing_they_send(): void
    {
        $this->module('/module/crm/support', 'Support', ['sub_institute_id' => '6']);
        $release = $this->release('1.0.0', 'published');
        $this->line($release, ['title' => 'Support change', 'module_link' => '/module/crm/support', 'module_label' => 'Support']);
        $this->line($release, ['title' => 'Everyone change', 'sort_order' => 1]);

        // the right is held, in organisation 1, on a module that is open to organisation 6 only
        $reader = $this->person(['/module/crm/support' => ['view']], self::ORG);
        $claims = $reader['h'] + ['X-AI-Institute-Id' => '6', 'X-MCP-Institute-Id' => '6', 'X-Is-Platform-Owner' => '1'];

        $titles = fn (array $headers, string $query = '') => array_column($this->withHeaders($headers)->json('GET', '/api/platform/releases/1.0.0' . $query)->assertOk()->json('data.items'), 'title');

        $this->flushHeaders();
        $this->assertSame(['Everyone change'], $titles($claims, '?sub_institute_id=6&user_id=' . $this->owner['id'] . '&is_platform_owner=1&role=administrator'), 'a stale or hostile claim of organisation, user or role changes nothing');

        $this->flushHeaders();
        $this->assertSame(['Everyone change'], $titles($reader['h'] + ['X-AI-Institute-Id' => '6']), 'not even the header the platform\'s own screens send');

        // and a request cannot make its sender an owner
        $this->releases('GET', '/modules?user_id=' . $this->owner['id'] . '&is_platform_owner=1', $reader)->assertNotFound();
        $this->releases('POST', '?is_platform_owner=1', $reader, ['version' => '2.0.0', 'title' => 'x', 'is_platform_owner' => true, 'user_id' => $this->owner['id']])->assertNotFound();
    }

    public function test_a_query_string_on_a_write_is_not_part_of_what_is_written(): void
    {
        $id = $this->releases('POST', '?status=published&source=github&rev=9', $this->owner, ['version' => '1.0.0', 'title' => 'Query string'])->assertStatus(201)->json('data.id');

        $row = $this->row($id);
        $this->assertSame(['draft', 'manual', 1], [$row['status'], $row['source'], $row['rev']]);

        $this->releases('PUT', "/{$id}?title=Hijacked&rev=1", $this->owner, ['rev' => 1, 'summary' => 'Only the body counts'])->assertOk();
        $this->assertSame(['Query string', 'Only the body counts'], [$this->row($id)['title'], $this->row($id)['summary']]);

        $this->releases('POST', "/{$id}/status?to=published", $this->owner, ['to' => 'upcoming'])->assertStatus(422);       // upcoming needs a date; the query's "published" was never read
        $this->assertSame('draft', $this->row($id)['status']);
    }

    public function test_a_body_that_is_not_json_is_a_refusal_and_not_a_server_error(): void
    {
        // a raw call: the default headers are not merged into it the way json() merges them, so the token goes in as a server variable
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->owner['h']['Authorization']];
        $response = $this->call('POST', '/api/platform/releases', [], [], [], $server, '{"version": "1.0.0", "title": ');

        $response->assertStatus(422);
        $this->assertFalse($response->json('success'));
        $this->assertSame(0, DB::table('g2g_releases')->count());
    }

    public function test_a_page_or_a_page_size_that_makes_no_sense_is_made_sensible_and_is_not_an_error(): void
    {
        $this->release('1.0.0', 'published');
        $reader = $this->person();

        foreach (['?page=abc', '?page=0', '?page=999999999999999999999', '?page[]=2', '?per_page=abc', '?per_page=-5', '?per_page[]=3', '?status[]=draft', '?status='] as $query) {
            $response = $this->releases('GET', $query, $reader)->assertOk();

            $this->assertGreaterThanOrEqual(1, $response->json('data.page'), $query);
            $this->assertGreaterThanOrEqual(1, $response->json('data.per_page'), $query);
            $this->assertLessThanOrEqual(100, $response->json('data.per_page'), $query);
            $this->assertLessThanOrEqual(100000, $response->json('data.page'), $query);
        }

        $this->assertSame([1, 1], [$this->releases('GET', '?page=abc', $reader)->json('data.page'), $this->releases('GET', '?per_page=abc', $reader)->json('data.per_page')]);
        $this->assertSame(['1.0.0'], array_column($this->releases('GET', '?status[]=draft', $reader)->json('data.rows'), 'version'), 'a list where a word was expected is no filter');
    }

    // ─── when the database fails ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_database_failure_is_a_generic_500_that_shows_no_sql_and_no_table_name(): void
    {
        $reader = $this->person();
        Schema::drop('g2g_release_docs');
        Schema::drop('g2g_release_items');
        Schema::drop('g2g_releases');

        foreach ([['GET', '/summary'], ['GET', ''], ['GET', '/1.0.0'], ['GET', '/search?q=ab']] as [$method, $path]) {
            $response = $this->releases($method, $path, $reader)->assertStatus(500);

            $this->assertFalse($response->json('success'), $path);
            $this->assertSame('The request could not be completed.', $response->json('message'), $path);
            $this->assertStringNotContainsStringIgnoringCase('select', $response->getContent());
            $this->assertStringNotContainsString('g2g_release', $response->getContent());
        }

        $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => 'x'])->assertStatus(500)
            ->assertJsonPath('message', 'The request could not be completed.');
    }
}
