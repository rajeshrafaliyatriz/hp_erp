<?php

namespace Tests\Security\DirectCallers;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * S1 (30 Dec 2026): the five AI routes and `getSupervisor` of routes/web.php sat outside every auth group. They now carry `api.token` (the gate routes/api.php uses) with the 30-day hit counter in
 * front, and what they do inside no longer believes the request about WHO is asking or WHICH organisation.
 *
 * Run with the isolated bootstrap, like every test under tests/Security:
 *   php vendor/bin/phpunit --no-configuration --bootstrap tests/Intelligence/bootstrap.php tests/Security/DirectCallers/GroupSAiRoutesTest.php
 *
 * HONEST LIMIT: PHPUnit skips CSRF, so the 419 that `POST /gemini_chat` answered on a server whose APP_ENV is not local (bootstrap/app.php exempts it now) cannot be seen here; it was measured with `curl`
 * against a real server (Docs/week-2026-12-28/_evidence/S1/probe-before.txt and probe-after.txt).
 */
class GroupSAiRoutesTest extends GroupYTestCase
{
    /** route key => [method, a minimal URI, the counter's short name] */
    public const ROUTES = [
        'gemini_chat' => ['POST', '/gemini_chat', 'gemini-chat'],
        'AIassignTask' => ['GET', '/AIassignTask?user_id=1&sub_institute_id=1', 'ai-assign-task'],
        'AICourseGeneration' => ['GET', '/AICourseGeneration', 'ai-course-generation'],
        'gammaContent' => ['GET', '/gammaContent', 'gamma-content'],
        'DeepSeekChat' => ['GET', '/DeepSeekChat?message=hi', 'deepseek-chat'],
        'getSupervisor' => ['GET', '/getSupervisor?user_id=1&sub_institute_id=1', 'get-supervisor'],
    ];

    private string $hitLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSiteTables();

        Schema::table('tbluser', function (Blueprint $t) {
            $t->string('supervisor_opt')->nullable();
            $t->string('name_suffix')->nullable();
        });
        // the shared Gemini keys: none, so a call that gets past the gate stops at "no key" and no external service is touched
        Schema::create('gemini_api', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('key')->nullable();
            $t->integer('status')->nullable();
            $t->integer('limit')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('ai_daily_used_api', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('api_name')->nullable();
            $t->string('key')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('date')->nullable();
            $t->integer('count')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });

        $this->hitLog = sys_get_temp_dir() . '/s1-hits-' . bin2hex(random_bytes(4)) . '.log';
        config(['logging.channels.legacy_route_hits' => ['driver' => 'single', 'path' => $this->hitLog, 'level' => 'debug']]);
    }

    protected function tearDown(): void
    {
        @unlink($this->hitLog);
        parent::tearDown();
    }

    /** @return list<string> the counter's lines */
    private function hits(): array
    {
        return is_file($this->hitLog) ? array_values(array_filter(array_map('trim', file($this->hitLog) ?: []))) : [];
    }

    private function callRoute(string $key, ?string $token, ?string $uri = null): \Illuminate\Testing\TestResponse
    {
        [$method, $defaultUri] = self::ROUTES[$key];
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $uri ??= $defaultUri;

        return $method === 'POST' ? $this->postJson($uri, ['prompt' => 'ping'], $headers) : $this->getJson($uri, $headers);
    }

    /** @return array<string, array{0: string, 1: string}> route x kind of bad token */
    public static function routeByBadToken(): array
    {
        $rows = [];
        foreach (array_keys(self::ROUTES) as $route) {
            foreach (self::BAD_KINDS as $kind) {
                $rows["{$route} / {$kind}"] = [$route, $kind];
            }
        }

        return $rows;
    }

    /** @return array<string, array{0: string}> */
    public static function routes(): array
    {
        $rows = [];
        foreach (array_keys(self::ROUTES) as $route) {
            $rows[$route] = [$route];
        }

        return $rows;
    }

    #[DataProvider('routeByBadToken')]
    public function test_a_token_that_is_not_a_real_login_is_refused_and_nothing_is_written(string $route, string $kind): void
    {
        $token = $this->badToken($kind);   // first: building the bad tokens inserts their fixture rows
        $before = $this->snapshotAll();

        $response = $this->callRoute($route, $token);

        $response->assertStatus(401);
        $this->assertSame('Invalid token', $response->json('message'), "{$route} / {$kind}");
        $this->assertSame($before, $this->snapshotAll(), "{$route} / {$kind}: nothing written");
    }

    #[DataProvider('routes')]
    public function test_a_signed_out_call_is_401_and_the_counter_says_anonymous(string $route): void
    {
        $response = $this->callRoute($route, null);

        $response->assertStatus(401);
        $this->assertSame('Token not provided', $response->json('message'), $route);

        $lines = $this->hits();
        $this->assertCount(1, $lines, 'one counter line per call');
        $this->assertMatchesRegularExpression('/route=' . preg_quote(self::ROUTES[$route][2], '/') . ' org=anonymous status=401( \[\] \[\])?$/', $lines[0]);
    }

    public function test_a_real_login_gets_past_the_gate_and_is_counted_with_its_organisation(): void
    {
        // Each answer is what the method says once the gate has let the caller in, with nothing external reachable.
        $expected = [
            'gemini_chat' => [503, 'error'],          // "No available Gemini API keys": no key row, so no external call
            'AICourseGeneration' => [400, 'message'], // the method's own validation
            'gammaContent' => [422, 'errors'],        // the method's own validation
            'DeepSeekChat' => [503, 'message'],       // "AI chat is not configured": no key in the isolated environment
        ];
        foreach ($expected as $route => [$status, $field]) {
            $response = $this->callRoute($route, $this->adminToken);
            $response->assertStatus($status);
            $this->assertNotNull($response->json($field), "{$route} answers its own {$field}");
        }

        $hits = implode("\n", $this->hits());
        $this->assertMatchesRegularExpression('/route=gemini-chat org=1 status=503/', $hits);
        $this->assertStringNotContainsString($this->adminToken, $hits, 'the counter never holds a token');
    }

    public function test_get_supervisor_uses_the_token_owners_organisation_and_never_the_requests(): void
    {
        $this->insertUser(11, 1, ['first_name' => 'Mia', 'last_name' => 'Manager', 'email' => 'mia@example.test', 'mobile' => '9000000011']);
        $this->insertUser(12, 1, ['first_name' => 'Eli', 'last_name' => 'Employee', 'supervisor_opt' => '11']);
        $this->insertUser(14, 2, ['first_name' => 'Zed', 'last_name' => 'Boss', 'email' => 'zed@example.test', 'mobile' => '9000000014']);
        $this->insertUser(13, 2, ['first_name' => 'Ann', 'last_name' => 'Other', 'supervisor_opt' => '14']);

        // a person of the caller's own organisation: answered, whatever organisation the query string names
        $own = $this->callRoute('getSupervisor', $this->adminToken, '/getSupervisor?user_id=12&sub_institute_id=1');
        $own->assertOk();
        $this->assertSame(11, (int) $own->json('data.id'));
        $this->assertSame('Mia Manager', $own->json('data.name'));

        $forged = $this->callRoute('getSupervisor', $this->adminToken, '/getSupervisor?user_id=12&sub_institute_id=2');
        $forged->assertOk();
        $this->assertSame(11, (int) $forged->json('data.id'), 'a forged organisation in the request is not believed');

        // a person of another organisation: not found, even when the request names that organisation
        $foreign = $this->callRoute('getSupervisor', $this->adminToken, '/getSupervisor?user_id=13&sub_institute_id=2');
        $foreign->assertStatus(404);
        $this->assertStringNotContainsString('Zed', (string) $foreign->getContent());
        $this->assertStringNotContainsString('zed@example.test', (string) $foreign->getContent());
    }

    public function test_ai_assign_task_cannot_be_pointed_at_another_organisation_or_at_somebody_else_without_the_right(): void
    {
        $this->insertUser(20, 2, []);

        // tenant-1 administrator names a tenant-2 person: not found (before anything is read or sent)
        $this->callRoute('AIassignTask', $this->adminToken, '/AIassignTask?user_id=2&sub_institute_id=2')->assertStatus(404);

        // a tenant-2 employee names another tenant-2 person: refused (no task right), and the same for a person of another organisation
        $this->callRoute('AIassignTask', $this->otherToken, '/AIassignTask?user_id=20&sub_institute_id=2')->assertStatus(403);
        $this->callRoute('AIassignTask', $this->otherToken, '/AIassignTask?user_id=1&sub_institute_id=1')->assertStatus(403);
    }

    /* ── source guards (comments stripped with the tokenizer, like GroupYSourceGuardTest) ───────────────────────────────────────────── */

    private static function code(string $relative): string
    {
        $out = '';
        foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 3) . '/' . $relative)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    public function test_the_controller_runs_no_model_text_as_code_holds_no_literal_key_and_returns_no_key_fragment(): void
    {
        $code = self::code('app/Http/Controllers/AJAXController.php');

        $this->assertDoesNotMatchRegularExpression('/\beval\s*\(/', $code, 'a model reply is data, never code');
        $this->assertDoesNotMatchRegularExpression('/X-API-KEY\'\s*=>\s*["\'][A-Za-z0-9_\-.]{16,}["\']/', $code, 'a Gamma key written into the file');
        $this->assertStringNotContainsString('key_prefix', $code, 'the error body returns no part of a shared key');
        $this->assertStringContainsString('AiTaskReply::parse', $code);
        $this->assertSame(3, substr_count($code, "'X-API-KEY' => (string) config('gamma.api_key')"));
    }

    public function test_gamma_content_takes_organisation_and_user_from_the_token_owner(): void
    {
        $code = self::code('app/Http/Controllers/AJAXController.php');
        $start = strpos($code, 'function GammaContentGeneration(');
        $this->assertNotFalse($start);
        $body = substr($code, $start, 6000);

        $this->assertStringContainsString('$sub_institute_id = $ownerOrganisation;', $body);
        $this->assertStringContainsString('$user_id = $tokenOwner->id;', $body);
        $this->assertLessThan(
            (int) strpos($body, 'FETCH SKILL_ID') ?: PHP_INT_MAX,
            (int) strpos($body, '$sub_institute_id = $ownerOrganisation;'),
            'the owner pin comes before the first read'
        );
    }

    public function test_the_error_log_of_the_course_generator_does_not_hold_the_login_token(): void
    {
        $code = self::code('app/Http/Controllers/AJAXController.php');

        $this->assertStringContainsString("'request_data' => \$request->except(['token'])", $code);
        $this->assertStringNotContainsString("'request_data' => \$request->all()", $code);
    }

    public function test_the_old_task_edit_route_no_longer_holds_an_address_and_is_off_by_default(): void
    {
        $code = self::code('app/Http/Controllers/front_desk/taskController.php');

        $this->assertStringNotContainsString('triz.co.in', $code, 'no webhook address in the controller');
        $this->assertStringContainsString("config('services.n8n.task_update_webhook', '')", $code);
        $this->assertSame('', (string) config('services.n8n.task_update_webhook'), 'off unless a server setting turns it on');
    }
}
