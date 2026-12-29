<?php

namespace Tests\Feature;

use App\Domain\Signals\Connectors\ConnectorProviderSetting;
use App\Domain\Signals\Opportunities\SearchProviderFactory;
use App\Domain\Signals\Opportunities\SearXNGSearchProvider;
use App\Domain\Signals\Opportunities\TavilySearchProvider;
use App\Domain\Signals\Search\SearXNGEndpoint;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Choosing Tavily or SearXNG per organisation: persistence, isolation, permissions, SSRF, no silent fallback, real connection tests (mocked HTTP). */
class SearchProviderSelectionTest extends TestCase
{
    private const T1 = 1;

    private const T2 = 2;

    private const URL = 'https://searx.example.com';

    protected function setUp(): void
    {
        parent::setUp();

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
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
        });
        (require base_path('database/migrations/2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables.php'))->up();
        (require base_path('database/migrations/2026_12_10_100000_create_g2g_connector_provider_settings_tables.php'))->up();

        RoleKey::flushCache();
        Cache::flush();
        config([
            'signals.web_search.driver' => 'tavily', 'signals.web_search.tavily_key' => 'tvly-test-key', 'signals.web_search.tavily_keys' => '',
            'signals.web_search.searxng.url' => null, 'signals.web_search.searxng.token' => null, 'signals.web_search.searxng.allowed_internal' => '',
            'signals.web_search.searxng.retry_delay_ms' => 0,
        ]);
        // Fixed DNS: the network is never touched.
        $this->app->instance(SearXNGEndpoint::class, new SearXNGEndpoint(fn (string $host) => match (true) {
            str_ends_with($host, 'internal.example') => ['10.0.0.5'],
            $host === 'localhost' => ['127.0.0.1'],
            str_starts_with($host, 'metadata') => ['169.254.169.254'],
            default => ['93.184.216.34'],
        }));

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator'],
            ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 3, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager'],
        ]);
    }

    private function h(int $tenant = self::T1, int $profile = 1): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];
    }

    private function choose(array $body, ?array $headers = null)
    {
        return $this->putJson('/api/signals/providers/search', $body, $headers ?? $this->h());
    }

    private function chooseSearXNG(array $searxng = [], int $tenant = self::T1)
    {
        return $this->choose(['provider' => 'searxng', 'searxng' => $searxng + ['base_url' => self::URL]], $this->h($tenant));
    }

    private function results(): array
    {
        return ['results' => [['url' => 'https://news.example.org/a', 'title' => 'Technology industry news today', 'content' => 'x', 'engine' => 'bing']]];
    }

    public function test_the_choice_is_saved_per_organisation_and_encrypted(): void
    {
        $this->chooseSearXNG(['token' => 'secret-token-value'])->assertOk()->assertJsonPath('data.driver', 'searxng');

        $this->assertInstanceOf(SearXNGSearchProvider::class, SearchProviderFactory::make(self::T1));
        $this->assertInstanceOf(TavilySearchProvider::class, SearchProviderFactory::make(self::T2));
        $this->assertInstanceOf(TavilySearchProvider::class, SearchProviderFactory::make());

        $raw = DB::table('g2g_connector_provider_settings')->where('provider', 'web_search')->sole();
        $this->assertStringNotContainsString('secret-token-value', (string) $raw->client_secret);
        $this->assertStringNotContainsString('searx.example.com', (string) $raw->client_secret);
        $audit = DB::table('g2g_connector_setting_audits')->sole();
        $this->assertStringContainsString('token', $audit->fields);
        $this->assertStringNotContainsString('secret-token-value', json_encode($audit));

        $mine = $this->getJson('/api/signals/providers', $this->h())->assertOk();
        $mine->assertJsonPath('data.search.label', 'SearXNG')->assertJsonPath('data.search.searxng_settings.token_saved', true);
        $this->assertStringNotContainsString('secret-token-value', $mine->getContent());

        $other = $this->getJson('/api/signals/providers', $this->h(self::T2))->assertOk();
        $other->assertJsonPath('data.search.driver', 'tavily')->assertJsonPath('data.search.searxng_settings.base_url', '');
        $this->assertStringNotContainsString('searx.example.com', $other->getContent());
    }

    public function test_only_an_administrator_may_change_the_provider(): void
    {
        foreach ([2, 3] as $profile) {
            $this->choose(['provider' => 'searxng', 'searxng' => ['base_url' => self::URL]], $this->h(self::T1, $profile))->assertStatus(403);
        }
        $this->assertSame(0, ConnectorProviderSetting::count());
    }

    public function test_switching_back_to_tavily_keeps_the_searxng_settings_and_needs_no_address(): void
    {
        $this->chooseSearXNG(['results' => 7])->assertOk();
        $this->choose(['provider' => 'tavily'])->assertOk()->assertJsonPath('data.driver', 'tavily')
            ->assertJsonPath('data.searxng_settings.base_url', self::URL)->assertJsonPath('data.searxng_settings.results', 7);
        $this->choose(['provider' => 'tavily'], $this->h(self::T2))->assertOk();
    }

    public function test_searxng_without_any_address_is_not_saved(): void
    {
        $this->choose(['provider' => 'searxng'])->assertStatus(422)->assertJsonPath('code', 'incomplete');
        config(['signals.web_search.searxng.url' => 'http://searx.internal.example:8080']);
        $this->choose(['provider' => 'searxng'])->assertOk();
        $body = $this->getJson('/api/signals/providers', $this->h())->assertJsonPath('data.search.searxng_settings.server_default_available', true);
        $this->assertStringNotContainsString('internal.example', $body->getContent());
    }

    public function test_internal_and_malformed_addresses_are_refused(): void
    {
        foreach (['http://localhost:8080', 'http://127.0.0.1', 'http://searx.internal.example', 'http://10.1.2.3:8080', 'http://[::1]:8080',
            'http://metadata.example', 'http://169.254.169.254/latest', 'ftp://searx.example.com', 'https://user:pw@searx.example.com',
            'https://searx.example.com/?x=1', 'https://searx.example.com:22'] as $url) {
            $this->chooseSearXNG(['base_url' => $url])->assertStatus(422);
        }
        $this->assertSame(0, ConnectorProviderSetting::count());

        config(['signals.web_search.searxng.allowed_internal' => 'searx.internal.example:80,metadata.example:80']);
        $this->chooseSearXNG(['base_url' => 'http://searx.internal.example'])->assertOk();
        $this->chooseSearXNG(['base_url' => 'http://metadata.example'])->assertStatus(422);   // link-local is never allowed
    }

    public function test_a_saved_token_does_not_follow_a_changed_address(): void
    {
        $this->chooseSearXNG(['token' => 'first-token'])->assertOk();
        $this->chooseSearXNG()->assertJsonPath('data.searxng_settings.token_saved', true);
        $this->chooseSearXNG(['base_url' => 'https://other.example.com'])->assertJsonPath('data.searxng_settings.token_saved', false);
    }

    public function test_the_connection_test_makes_a_real_request_to_the_chosen_provider(): void
    {
        $this->chooseSearXNG(['token' => 'tok-123'])->assertOk()->assertJsonPath('data.last_test', null);
        Http::fake(['searx.example.com/*' => Http::response($this->results())]);

        $this->postJson('/api/signals/providers/search/test', [], $this->h())->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.driver', 'searxng')->assertJsonPath('data.sample_domain', 'news.example.org');
        Http::assertSent(fn ($r) => str_starts_with($r->url(), self::URL . '/search?') && str_contains($r->url(), 'format=json') && $r->hasHeader('Authorization', 'Bearer tok-123'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'tavily'));
        $this->getJson('/api/signals/providers', $this->h())->assertJsonPath('data.search.last_test.ok', true);

        // New settings: the earlier success no longer vouches for them.
        $this->chooseSearXNG(['base_url' => 'https://other.example.com'])->assertOk()->assertJsonPath('data.last_test', null);
    }

    public function test_each_provider_can_be_tested_without_becoming_active(): void
    {
        $this->chooseSearXNG()->assertOk();
        Http::fake(['api.tavily.com/*' => Http::response(['results' => [['url' => 'https://a.example.org', 'title' => 'A', 'content' => 'x']]])]);
        $this->postJson('/api/signals/providers/search/test', ['provider' => 'tavily'], $this->h())->assertJsonPath('data.ok', true)->assertJsonPath('data.driver', 'tavily');
        $this->getJson('/api/signals/providers', $this->h())->assertJsonPath('data.search.driver', 'searxng')->assertJsonPath('data.search.last_test', null);
        $this->postJson('/api/signals/providers/search/test', ['provider' => 'google'], $this->h())->assertStatus(422);
    }

    public function test_a_failing_searxng_reports_why_and_never_falls_back_to_tavily(): void
    {
        $this->chooseSearXNG()->assertOk();
        foreach ([
            [Http::response('<html>Forbidden</html>', 403), 'json'],
            [Http::response('<html>results</html>', 200), 'did not return JSON'],
            [Http::response('', 503), 'temporary failure'],
            [Http::response(['results' => [], 'unresponsive_engines' => [['google', 'timeout']]]), 'google'],
        ] as [$response, $words]) {
            $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
            Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
            Http::fake(['searx.example.com/*' => $response, 'api.tavily.com/*' => Http::response(['results' => []])]);

            $r = $this->postJson('/api/signals/providers/search/test', [], $this->h())->assertOk()->assertJsonPath('data.ok', false);
            $this->assertStringContainsStringIgnoringCase($words, (string) $r->json('data.message'));
            $this->assertStringNotContainsString('searx.example.com', (string) $r->json('data.message'));
            Http::assertNotSent(fn ($req) => str_contains($req->url(), 'tavily'));
        }
    }

    public function test_an_unreadable_saved_choice_disables_search_instead_of_switching_provider(): void
    {
        $this->chooseSearXNG()->assertOk();
        DB::table('g2g_connector_provider_settings')->update(['client_secret' => 'not-encrypted']);

        $this->assertNull(SearchProviderFactory::make(self::T1));
        $this->getJson('/api/signals/providers', $this->h())->assertJsonPath('data.search.source', 'unreadable')->assertJsonPath('data.search.configured', false);
    }
}
