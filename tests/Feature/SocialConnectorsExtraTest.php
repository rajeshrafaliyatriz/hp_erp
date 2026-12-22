<?php

namespace Tests\Feature;

use App\Domain\Signals\Connectors\PinterestConnector;
use App\Domain\Signals\Connectors\RedditConnector;
use App\Domain\Signals\Connectors\SocialConnectorApiException;
use App\Domain\Signals\Connectors\TelegramChannelConnector;
use App\Domain\Signals\Connectors\WhatsAppBusinessConnector;
use App\Domain\Signals\Connectors\XAccountConnector;
use App\Domain\Signals\Context\SignalSource;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * X, Reddit, Pinterest, Telegram, WhatsApp Business and the unavailable Quora entry in the existing connector framework. In-memory sqlite, every
 * request to a platform is faked (and any other request fails): nothing real is ever contacted.
 */
class SocialConnectorsExtraTest extends TestCase
{
    private const T1 = 1;
    private const T2 = 2;
    private const BOT_TOKEN = '123456789:AAFakeTelegramTokenForTestsOnly_0123456789';
    private const WA_TOKEN = 'EAAFakeWhatsAppSystemUserTokenForTestsOnly1234567890';
    private const APP_SECRET = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Cache::flush();
        config([
            'signals.legacy_product_icp' => true,
            'signals_connectors.x.client_id' => 'xclientid123456', 'signals_connectors.x.client_secret' => 'xclientsecret-1234567890',
            'signals_connectors.reddit.client_id' => 'redditclient01', 'signals_connectors.reddit.client_secret' => 'redditsecret-abcdef',
            'signals_connectors.pinterest.client_id' => '1234567', 'signals_connectors.pinterest.client_secret' => 'pinterestsecret-abcdef',
            'signals_connectors.reddit.user_agent' => 'g2g-tests/1.0 (by /u/g2g_tests)',
        ]);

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
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
        });
        foreach ([
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_200000_add_research_sources_and_signal_kind', '2026_09_30_230000_add_claude_feed_and_linking_fields',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_12_01_090000_add_product_key_to_signals_runs_and_sources', '2026_10_14_100000_create_g2g_icp_profiles_tables',
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_11_04_120000_create_g2g_data_connector_tables',
            '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync', '2026_12_10_100000_create_g2g_connector_provider_settings_tables',
            '2026_12_20_100000_add_sync_report_and_monitoring_columns',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator'], ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee']]);
        foreach ([self::T1, self::T2] as $tenant) {
            ProductProfile::create([
                'sub_institute_id' => $tenant, 'product_name' => 'ScholarClone', 'description' => 'School ERP system', 'problems_solved' => 'Manual school operations',
                'features' => 'Fee collection', 'target_industries' => ['Education'], 'target_markets' => ['India'], 'keywords' => ['school erp'],
                'excluded' => [], 'research_enabled' => true, 'research_frequency' => 'daily', 'recency_days' => 30,
            ]);
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function h(int $tenant = self::T1): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => 1]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function make(string $type, array $attributes = [], int $tenant = self::T1): DataConnector
    {
        return DataConnector::create($attributes + [
            'sub_institute_id' => $tenant, 'type' => $type, 'name' => $type . ' connector', 'product_key' => 'scholarclone',
            'connection_status' => 'connected', 'sync_enabled' => true,
        ]);
    }

    private function create(string $type, array $extra = [], int $tenant = self::T1)
    {
        return $this->postJson('/api/signals/ingestion/connectors', $extra + ['type' => $type, 'name' => $type . ' c', 'product_key' => 'scholarclone'], $this->h($tenant));
    }

    /** @param list<string> $secrets */
    private function assertNoSecrets($response, array $secrets): void
    {
        $body = (string) $response->getContent();
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        foreach (['access_token', 'refresh_token', 'bot_token', 'app_secret', 'client_secret'] as $key) {
            $this->assertStringNotContainsString('"' . $key . '"', $body);
        }
    }

    /** Replaces (not adds to) the platform answers: Laravel keeps earlier stubs, which would win over the new ones. */
    private function fake(array $stubs): void
    {
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstance();
        Http::preventStrayRequests();
        Http::fake($stubs);
    }

    private function stateFrom(string $authorizationUrl): string
    {
        parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $q);

        return (string) $q['state'];
    }

    // ── catalog / provider list / readiness ──────────────────────────────────

    public function test_provider_list_describes_all_six_new_types(): void
    {
        $list = collect($this->getJson('/api/signals/ingestion/connectors', $this->h())->assertOk()->json('available'))->keyBy('key');

        foreach (['x_account' => ['X (Twitter)', 'x'], 'reddit' => ['Reddit', 'reddit'], 'pinterest' => ['Pinterest', 'pinterest']] as $key => [$label, $provider]) {
            $this->assertSame($label, $list[$key]['label']);
            $this->assertSame('oauth', $list[$key]['auth']);
            $this->assertSame($provider, $list[$key]['oauth_provider']);
            $this->assertSame('account', $list[$key]['account_type']);
            $this->assertTrue($list[$key]['available']);
            $this->assertNotEmpty($list[$key]['approval']);
            $this->assertStringNotContainsString('xclientsecret', json_encode($list[$key]));
        }
        $this->assertSame('token', $list['telegram_channel']['auth']);
        $this->assertSame('channel', $list['telegram_channel']['account_type']);
        $this->assertNull($list['telegram_channel']['oauth_provider']);
        $this->assertSame('token', $list['whatsapp_business']['auth']);
        $this->assertTrue($list['telegram_channel']['ready'] && $list['whatsapp_business']['ready']);
        $this->assertSame('unavailable', $list['quora']['auth']);
        $this->assertFalse($list['quora']['available']);
        $this->assertFalse($list['quora']['ready']);
        $this->assertStringContainsString('Page or document', $list['quora']['unavailable_reason']);
        $this->assertTrue($list['youtube']['available']);   // existing entries gain the flag, unchanged otherwise
    }

    public function test_oauth_providers_are_not_ready_without_app_credentials_and_ready_once_an_administrator_saves_them(): void
    {
        config(['signals_connectors.x.client_id' => null, 'signals_connectors.x.client_secret' => null]);
        $before = collect($this->getJson('/api/signals/ingestion/connectors', $this->h())->json('available'))->firstWhere('key', 'x_account');
        $this->assertFalse($before['ready']);
        $this->assertSame(['X_CLIENT_ID', 'X_CLIENT_SECRET'], $before['missing_config']);

        $save = $this->putJson('/api/signals/ingestion/connector-settings/x', ['client_id' => 'savedclientid-123', 'client_secret' => 'saved-secret-value-12345'], $this->h())->assertOk();
        $this->assertNoSecrets($save, ['saved-secret-value-12345']);
        $this->assertSame('savedclientid-123', $save->json('data.client_id'));
        $after = collect($this->getJson('/api/signals/ingestion/connectors', $this->h())->json('available'))->firstWhere('key', 'x_account');
        $this->assertTrue($after['ready']);
        // Another organisation does not see this organisation's saved credentials.
        $other = collect($this->getJson('/api/signals/ingestion/connectors', $this->h(self::T2))->json('available'))->firstWhere('key', 'x_account');
        $this->assertFalse($other['ready']);

        foreach (['reddit', 'pinterest'] as $provider) {
            $this->putJson("/api/signals/ingestion/connector-settings/{$provider}", ['client_id' => 'abcdefgh123', 'client_secret' => 'secretvalue123456'], $this->h())->assertOk();
        }
        $this->getJson('/api/signals/ingestion/connector-settings', $this->h())->assertOk()
            ->assertJsonFragment(['provider' => 'x'])->assertJsonFragment(['provider' => 'reddit'])->assertJsonFragment(['provider' => 'pinterest']);
        $this->putJson('/api/signals/ingestion/connector-settings/x', ['client_id' => 'bad id', 'client_secret' => 'short'], $this->h())->assertStatus(422);
    }

    // ── OAuth start ──────────────────────────────────────────────────────────

    public function test_x_oauth_start_uses_pkce_and_never_leaks_the_secret(): void
    {
        $id = $this->create('x_account')->assertCreated()->json('data.id');
        $res = $this->postJson("/api/signals/ingestion/connectors/{$id}/oauth", [], $this->h())->assertOk();
        $url = $res->json('data.authorization_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->assertSame('x.com', parse_url($url, PHP_URL_HOST));
        $this->assertSame('/i/oauth2/authorize', parse_url($url, PHP_URL_PATH));
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('xclientid123456', $q['client_id']);
        $this->assertSame('tweet.read users.read offline.access', $q['scope']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame(43, strlen($q['code_challenge']));
        $this->assertArrayNotHasKey('code_verifier', $q);
        $this->assertNoSecrets($res, ['xclientsecret-1234567890']);
        // The verifier stays server side, and its SHA-256 is the challenge.
        $context = Cache::get('signals:connector-oauth:' . hash('sha256', $q['state']));
        $this->assertSame($q['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $context['code_verifier'], true)), '+/', '-_'), '='));
    }

    public function test_reddit_and_pinterest_oauth_start_urls(): void
    {
        $reddit = $this->create('reddit')->assertCreated()->json('data.id');
        $url = $this->postJson("/api/signals/ingestion/connectors/{$reddit}/oauth", [], $this->h())->assertOk()->json('data.authorization_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('www.reddit.com', parse_url($url, PHP_URL_HOST));
        $this->assertSame('permanent', $q['duration']);
        $this->assertSame('identity read history', $q['scope']);
        $this->assertArrayNotHasKey('code_challenge', $q);
        $this->assertStringNotContainsString('redditsecret', $url);

        $pin = $this->create('pinterest')->assertCreated()->json('data.id');
        $url = $this->postJson("/api/signals/ingestion/connectors/{$pin}/oauth", [], $this->h())->assertOk()->json('data.authorization_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('www.pinterest.com', parse_url($url, PHP_URL_HOST));
        $this->assertSame('/oauth/', parse_url($url, PHP_URL_PATH));
        $this->assertSame('boards:read,pins:read,user_accounts:read', $q['scope']);
        $this->assertStringNotContainsString('pinterestsecret', $url);
    }

    public function test_oauth_start_is_refused_without_app_credentials(): void
    {
        config(['signals_connectors.reddit.client_id' => null, 'signals_connectors.reddit.client_secret' => null]);
        $id = $this->create('reddit')->assertCreated()->json('data.id');
        $this->postJson("/api/signals/ingestion/connectors/{$id}/oauth", [], $this->h())->assertStatus(503)->assertJson(['code' => 'provider_not_configured']);
    }

    // ── OAuth callback ───────────────────────────────────────────────────────

    public function test_x_callback_exchanges_the_code_with_basic_auth_and_pkce_and_stores_a_connected_connector(): void
    {
        $id = $this->create('x_account')->assertCreated()->json('data.id');
        $state = $this->stateFrom($this->postJson("/api/signals/ingestion/connectors/{$id}/oauth", [], $this->h())->json('data.authorization_url'));
        $this->fake([
            'api.x.com/2/oauth2/token' => Http::response(['access_token' => 'x-access-secret', 'refresh_token' => 'x-refresh-secret', 'expires_in' => 7200, 'scope' => 'tweet.read users.read offline.access', 'token_type' => 'bearer']),
            'api.x.com/2/users/me*' => Http::response(['data' => ['id' => '2244994945', 'username' => 'schoolco', 'name' => 'School Co']]),
        ]);

        $this->get("/api/signals/ingestion/connectors/oauth/x/callback?state={$state}&code=auth-code")->assertRedirect();

        Http::assertSent(fn ($r) => str_contains($r->url(), '/2/oauth2/token')
            && $r->hasHeader('Authorization', 'Basic ' . base64_encode('xclientid123456:xclientsecret-1234567890'))
            && ($r->data()['grant_type'] ?? null) === 'authorization_code' && ! empty($r->data()['code_verifier']) && ($r->data()['code'] ?? null) === 'auth-code');
        $c = DataConnector::find($id);
        $this->assertSame('connected', $c->connection_status);
        $this->assertSame('2244994945', $c->external_account_id);
        $this->assertSame('@schoolco', $c->account_name);
        $this->assertSame('https://x.com/schoolco', $c->url);
        $this->assertSame('x-access-secret', ((array) $c->credentials)['access_token']);
        $this->assertStringNotContainsString('x-access-secret', (string) DB::table('g2g_data_connectors')->where('id', $id)->value('credentials'), 'stored encrypted');
        $list = $this->getJson('/api/signals/ingestion/connectors', $this->h());
        $this->assertNoSecrets($list, ['x-access-secret', 'x-refresh-secret']);
        // The same state cannot be replayed.
        $this->get("/api/signals/ingestion/connectors/oauth/x/callback?state={$state}&code=auth-code")->assertRedirectContains('invalid_state');
    }

    public function test_x_callback_refuses_a_duplicate_account_and_a_missing_scope(): void
    {
        $this->make('x_account', ['external_account_id' => '2244994945', 'name' => 'Existing X']);
        $id = $this->create('x_account')->assertCreated()->json('data.id');
        $state = $this->stateFrom($this->postJson("/api/signals/ingestion/connectors/{$id}/oauth", [], $this->h())->json('data.authorization_url'));
        $this->fake([
            'api.x.com/2/oauth2/token' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 7200, 'scope' => 'tweet.read users.read offline.access']),
            'api.x.com/2/users/me*' => Http::response(['data' => ['id' => '2244994945', 'username' => 'schoolco']]),
        ]);
        $this->get("/api/signals/ingestion/connectors/oauth/x/callback?state={$state}&code=c")->assertRedirect();
        $this->assertNotSame('connected', DataConnector::find($id)->connection_status);
        $this->assertStringContainsString('already connected', (string) DataConnector::find($id)->last_error);

        $id2 = $this->create('x_account')->assertCreated()->json('data.id');
        $state2 = $this->stateFrom($this->postJson("/api/signals/ingestion/connectors/{$id2}/oauth", [], $this->h())->json('data.authorization_url'));
        $this->fake(['api.x.com/2/oauth2/token' => Http::response(['access_token' => 'a', 'scope' => 'tweet.read'])]);
        $this->get("/api/signals/ingestion/connectors/oauth/x/callback?state={$state2}&code=c")->assertRedirect();
        $this->assertSame('permission_required', DataConnector::find($id2)->connection_status);
    }

    public function test_reddit_callback_uses_basic_auth_user_agent_and_requires_a_refresh_token(): void
    {
        $id = $this->create('reddit', ['external_account_id' => 'r/education'])->assertCreated()->json('data.id');
        $this->assertSame('education', DataConnector::find($id)->external_account_id);
        $state = $this->stateFrom($this->postJson("/api/signals/ingestion/connectors/{$id}/oauth", [], $this->h())->json('data.authorization_url'));
        $this->fake([
            'www.reddit.com/api/v1/access_token' => Http::response(['access_token' => 'rd-access', 'refresh_token' => 'rd-refresh', 'expires_in' => 3600, 'scope' => 'identity read history', 'token_type' => 'bearer']),
            'oauth.reddit.com/api/v1/me*' => Http::response(['name' => 'school_buyer']),
        ]);
        $this->get("/api/signals/ingestion/connectors/oauth/reddit/callback?state={$state}&code=rcode")->assertRedirect();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'access_token')
            && $r->hasHeader('Authorization', 'Basic ' . base64_encode('redditclient01:redditsecret-abcdef'))
            && $r->hasHeader('User-Agent', 'g2g-tests/1.0 (by /u/g2g_tests)'));
        $c = DataConnector::find($id);
        $this->assertSame('connected', $c->connection_status);
        $this->assertSame('education', $c->external_account_id);
        $this->assertSame('school_buyer', $c->account_name);
        $this->assertSame('https://www.reddit.com/r/education/', $c->url);

        $id2 = $this->create('reddit')->assertCreated()->json('data.id');
        $state2 = $this->stateFrom($this->postJson("/api/signals/ingestion/connectors/{$id2}/oauth", [], $this->h())->json('data.authorization_url'));
        $this->fake(['www.reddit.com/api/v1/access_token' => Http::response(['access_token' => 'rd-access', 'scope' => 'identity read history'])]);
        $this->get("/api/signals/ingestion/connectors/oauth/reddit/callback?state={$state2}&code=rcode")->assertRedirect();
        $this->assertSame('permission_required', DataConnector::find($id2)->connection_status);
    }

    public function test_pinterest_callback_stores_a_connected_connector(): void
    {
        $id = $this->create('pinterest')->assertCreated()->json('data.id');
        $state = $this->stateFrom($this->postJson("/api/signals/ingestion/connectors/{$id}/oauth", [], $this->h())->json('data.authorization_url'));
        $this->fake([
            'api.pinterest.com/v5/oauth/token' => Http::response(['access_token' => 'pn-access', 'refresh_token' => 'pn-refresh', 'expires_in' => 2592000, 'scope' => 'boards:read,pins:read,user_accounts:read']),
            'api.pinterest.com/v5/user_account' => Http::response(['username' => 'schoolco', 'account_type' => 'BUSINESS']),
        ]);
        $this->get("/api/signals/ingestion/connectors/oauth/pinterest/callback?state={$state}&code=pcode")->assertRedirect();

        Http::assertSent(fn ($r) => str_contains($r->url(), '/v5/oauth/token') && $r->hasHeader('Authorization', 'Basic ' . base64_encode('1234567:pinterestsecret-abcdef')));
        $c = DataConnector::find($id);
        $this->assertSame('connected', $c->connection_status);
        $this->assertSame('schoolco', $c->external_account_id);
        $this->assertSame('https://www.pinterest.com/schoolco/', $c->url);
        $this->assertNoSecrets($this->getJson('/api/signals/ingestion/connectors', $this->h()), ['pn-access', 'pn-refresh']);
    }

    // ── fetch mapping ────────────────────────────────────────────────────────

    public function test_x_fetch_maps_posts_and_mentions_and_skips_unusable_ones(): void
    {
        $c = $this->make('x_account', ['external_account_id' => '2244994945', 'url' => 'https://x.com/schoolco', 'credentials' => ['access_token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]]);
        $this->fake([
            'api.x.com/2/users/2244994945/tweets*' => Http::response(['data' => [
                ['id' => '111', 'text' => 'We are looking for a school ERP for our new campus', 'created_at' => '2026-12-01T10:00:00.000Z'],
                ['id' => 'not-a-number', 'text' => 'ignored'],
            ], 'meta' => ['result_count' => 2]]),
            'api.x.com/2/users/2244994945/mentions*' => Http::response([
                'data' => [['id' => '222', 'text' => '@schoolco do you support fee collection online?', 'author_id' => '9', 'created_at' => '2026-12-02T10:00:00.000Z']],
                'includes' => ['users' => [['id' => '9', 'username' => 'principal_raj']]],
            ]),
        ]);

        $items = app(XAccountConnector::class)->fetch($c);

        $this->assertCount(2, $items);
        $this->assertSame('111', $items[0]->externalId);
        $this->assertSame('https://x.com/schoolco/status/111', $items[0]->url);
        $this->assertSame('own_posts', $items[0]->origin);
        $this->assertSame('2026-12-01T10:00:00.000Z', $items[0]->publishedAt);
        $this->assertSame('https://x.com/principal_raj/status/222', $items[1]->url);
        $this->assertSame('comments', $items[1]->origin);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/tweets') && $r->hasHeader('Authorization', 'Bearer tok') && $r['exclude'] === 'retweets,replies');
    }

    public function test_x_mentions_forbidden_does_not_hide_the_posts_but_forbidden_posts_fail(): void
    {
        $c = $this->make('x_account', ['external_account_id' => '2244994945', 'credentials' => ['access_token' => 'tok']]);
        $this->fake([
            'api.x.com/2/users/2244994945/tweets*' => Http::response(['data' => [['id' => '1', 'text' => 'A post about our school ERP tender']]]),
            'api.x.com/2/users/2244994945/mentions*' => Http::response(['title' => 'Forbidden'], 403),
        ]);
        $this->assertCount(1, app(XAccountConnector::class)->fetch($c));

        $this->fake(['api.x.com/2/users/2244994945/tweets*' => Http::response(['title' => 'Forbidden'], 403)]);
        try {
            app(XAccountConnector::class)->fetch($c);
            $this->fail('A tier without read access must be reported.');
        } catch (SocialConnectorApiException $e) {
            $this->assertSame('permission_required', $e->connectionStatus);
        }
    }

    public function test_reddit_reads_a_configured_subreddit_with_the_user_agent(): void
    {
        $c = $this->make('reddit', ['external_account_id' => 'education', 'account_name' => 'school_buyer', 'credentials' => ['access_token' => 'tok']]);
        $this->fake(['oauth.reddit.com/r/education/new*' => Http::response(['data' => ['after' => null, 'children' => [
            ['data' => ['name' => 't3_aaa', 'title' => 'Which school ERP do you use?', 'selftext' => 'Our trust runs six schools and needs fee software.', 'permalink' => '/r/education/comments/aaa/x/', 'created_utc' => 1764583200]],
            ['data' => ['name' => 't3_bbb', 'title' => 'Removed one', 'selftext' => '[removed]', 'permalink' => '/r/education/comments/bbb/y/', 'created_utc' => 1764583300]],
            ['data' => ['name' => 't3_ccc', 'title' => 'No link', 'selftext' => 'x']],
        ]]])]);

        $items = app(RedditConnector::class)->fetch($c);

        $this->assertCount(2, $items);
        $this->assertSame('t3_aaa', $items[0]->externalId);
        $this->assertSame('https://www.reddit.com/r/education/comments/aaa/x/', $items[0]->url);
        $this->assertStringContainsString('six schools', $items[0]->text);
        $this->assertSame('discovery', $items[0]->origin);
        $this->assertSame('Removed one', $items[1]->text);
        Http::assertSent(fn ($r) => $r->hasHeader('User-Agent', 'g2g-tests/1.0 (by /u/g2g_tests)') && $r->hasHeader('Authorization', 'Bearer tok'));
    }

    public function test_reddit_without_a_subreddit_reads_the_accounts_own_submissions(): void
    {
        $c = $this->make('reddit', ['external_account_id' => 'u_school_buyer', 'account_name' => 'school_buyer', 'credentials' => ['access_token' => 'tok']]);
        $this->fake(['oauth.reddit.com/user/school_buyer/submitted*' => Http::response(['data' => ['children' => [
            ['data' => ['name' => 't3_zzz', 'title' => 'Our own announcement', 'selftext' => 'We are hiring a school ERP lead.', 'permalink' => '/r/u_school_buyer/comments/zzz/a/', 'created_utc' => 1764583200]],
        ]]])]);
        $items = app(RedditConnector::class)->fetch($c);
        $this->assertCount(1, $items);
        $this->assertSame('own_posts', $items[0]->origin);
    }

    public function test_pinterest_fetch_pages_with_the_bookmark_and_maps_pins(): void
    {
        $c = $this->make('pinterest', ['external_account_id' => 'schoolco', 'credentials' => ['access_token' => 'tok']]);
        $page = 0;
        $this->fake(['api.pinterest.com/v5/pins*' => function () use (&$page) {
            $page++;

            return $page === 1
                ? Http::response(['items' => [['id' => '1001', 'title' => 'Digital classroom ideas', 'description' => 'How schools can run fees and attendance in one app', 'created_at' => '2026-12-01T10:00:00']], 'bookmark' => 'next-page'])
                : Http::response(['items' => [['id' => '1002', 'title' => '', 'description' => '', 'alt_text' => ''], ['id' => '1003', 'description' => 'Second pin about a school ERP rollout', 'created_at' => '2026-12-02T10:00:00']], 'bookmark' => null]);
        }]);

        $items = app(PinterestConnector::class)->fetch($c);

        $this->assertCount(2, $items);
        $this->assertSame('https://www.pinterest.com/pin/1001/', $items[0]->url);
        $this->assertSame('Digital classroom ideas', $items[0]->title);
        $this->assertSame('1003', $items[1]->externalId);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'bookmark=next-page'));
    }

    // ── refresh / expiry ─────────────────────────────────────────────────────

    public function test_an_expired_x_token_is_refreshed_with_basic_auth_and_the_rotated_refresh_token_is_kept(): void
    {
        $c = $this->make('x_account', ['external_account_id' => '2244994945', 'credentials' => ['access_token' => 'old', 'refresh_token' => 'old-refresh', 'expires_at' => now()->subMinute()->toIso8601String()]]);
        $this->fake([
            'api.x.com/2/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 7200]),
            'api.x.com/2/users/2244994945/tweets*' => Http::response(['data' => []]),
            'api.x.com/2/users/2244994945/mentions*' => Http::response(['data' => []]),
        ]);

        app(XAccountConnector::class)->fetch($c);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/oauth2/token') && ($r['grant_type'] ?? null) === 'refresh_token'
            && $r->hasHeader('Authorization', 'Basic ' . base64_encode('xclientid123456:xclientsecret-1234567890')));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/tweets') && $r->hasHeader('Authorization', 'Bearer new-access'));
        $this->assertSame('new-refresh', ((array) DataConnector::find($c->id)->credentials)['refresh_token']);
    }

    public function test_reddit_and_pinterest_refresh_and_an_unrefreshable_token_reports_token_expired(): void
    {
        $r = $this->make('reddit', ['external_account_id' => 'education', 'credentials' => ['access_token' => 'old', 'refresh_token' => 'rr', 'expires_at' => now()->subMinute()->toIso8601String()]]);
        $this->fake([
            'www.reddit.com/api/v1/access_token' => Http::response(['access_token' => 'rd-new', 'expires_in' => 3600]),
            'oauth.reddit.com/*' => Http::response(['data' => ['children' => []]]),
        ]);
        app(RedditConnector::class)->fetch($r);
        Http::assertSent(fn ($q) => str_contains($q->url(), 'access_token') && $q->hasHeader('User-Agent', 'g2g-tests/1.0 (by /u/g2g_tests)'));
        $this->assertSame('rd-new', ((array) DataConnector::find($r->id)->credentials)['access_token']);
        $this->assertSame('rr', ((array) DataConnector::find($r->id)->credentials)['refresh_token']);

        $p = $this->make('pinterest', ['credentials' => ['access_token' => 'old', 'refresh_token' => 'pr', 'expires_at' => now()->subMinute()->toIso8601String()]]);
        $this->fake(['api.pinterest.com/v5/oauth/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        try {
            app(PinterestConnector::class)->fetch($p);
            $this->fail('A refresh the provider refuses must stop the sync.');
        } catch (SocialConnectorApiException $e) {
            $this->assertSame('token_expired', $e->connectionStatus);
        }

        $none = $this->make('pinterest', ['credentials' => ['access_token' => 'old', 'expires_at' => now()->subMinute()->toIso8601String()]]);
        $this->expectException(SocialConnectorApiException::class);
        app(PinterestConnector::class)->fetch($none);
    }

    public function test_disconnecting_x_revokes_at_the_provider_and_pinterest_reports_not_supported(): void
    {
        $x = $this->make('x_account', ['credentials' => ['access_token' => 'a', 'refresh_token' => 'r']]);
        $this->fake(['api.x.com/2/oauth2/revoke' => Http::response(['revoked' => true])]);
        $this->postJson("/api/signals/ingestion/connectors/{$x->id}/disconnect", [], $this->h())->assertOk()->assertJson(['revocation' => 'revoked']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/oauth2/revoke') && $r['token'] === 'r');
        $this->assertEmpty((array) DataConnector::find($x->id)->credentials);

        $p = $this->make('pinterest', ['credentials' => ['access_token' => 'a', 'refresh_token' => 'r']]);
        $this->postJson("/api/signals/ingestion/connectors/{$p->id}/disconnect", [], $this->h())->assertOk()->assertJson(['revocation' => 'not_supported']);
    }

    // ── Telegram ─────────────────────────────────────────────────────────────

    private function fakeTelegramConnect(array $overrides = []): void
    {
        $this->fake($overrides + [
            'api.telegram.org/bot*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 123456789, 'is_bot' => true, 'username' => 'g2g_signals_bot']]),
            'api.telegram.org/bot*/getChatMember*' => Http::response(['ok' => true, 'result' => ['status' => 'administrator']]),
            'api.telegram.org/bot*/getChat?*' => Http::response(['ok' => true, 'result' => ['id' => -1001234567890, 'type' => 'channel', 'title' => 'School Leaders', 'username' => 'schoolleaders']]),
        ]);
    }

    public function test_telegram_connect_validates_get_me_and_get_chat_and_stores_the_token_encrypted(): void
    {
        $created = $this->create('telegram_channel', ['external_account_id' => '@schoolleaders'])->assertCreated();
        $id = $created->json('data.id');
        $this->assertSame('not_configured', $created->json('data.connection_status'));
        $this->fakeTelegramConnect();

        $res = $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", ['bot_token' => self::BOT_TOKEN], $this->h())->assertOk();

        $this->assertSame('connected', $res->json('data.connection_status'));
        $this->assertSame('School Leaders', $res->json('data.account_name'));
        $this->assertSame('-1001234567890', $res->json('data.external_account_id'));
        $this->assertSame('https://t.me/schoolleaders', $res->json('data.url'));
        $this->assertNoSecrets($res, [self::BOT_TOKEN]);
        $this->assertSame(self::BOT_TOKEN, ((array) DataConnector::find($id)->credentials)['bot_token']);
        $this->assertStringNotContainsString(self::BOT_TOKEN, (string) DB::table('g2g_data_connectors')->where('id', $id)->value('credentials'));
        $this->assertNoSecrets($this->getJson('/api/signals/ingestion/connectors', $this->h()), [self::BOT_TOKEN]);
    }

    public function test_telegram_connect_rejects_a_bad_token_and_a_bot_that_is_not_an_admin_and_stores_nothing(): void
    {
        $id = $this->create('telegram_channel', ['external_account_id' => '@schoolleaders'])->assertCreated()->json('data.id');

        $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", ['bot_token' => 'not-a-token'], $this->h())->assertStatus(422);

        $this->fake(['api.telegram.org/bot*/getMe' => Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401)]);
        $res = $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", ['bot_token' => self::BOT_TOKEN], $this->h())->assertStatus(422)->assertJson(['code' => 'token_expired']);
        $this->assertNoSecrets($res, [self::BOT_TOKEN]);

        $this->fakeTelegramConnect(['api.telegram.org/bot*/getChatMember*' => Http::response(['ok' => true, 'result' => ['status' => 'left']])]);
        $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", ['bot_token' => self::BOT_TOKEN], $this->h())->assertStatus(422)->assertJson(['code' => 'permission_required']);

        $c = DataConnector::find($id);
        $this->assertSame('not_configured', $c->connection_status);
        $this->assertEmpty((array) $c->credentials);
    }

    public function test_telegram_one_bot_cannot_serve_two_connectors(): void
    {
        $this->make('telegram_channel', ['external_account_id' => '-1009999999999', 'credentials' => ['bot_token' => self::BOT_TOKEN, 'bot_id' => 123456789]]);
        $id = $this->create('telegram_channel', ['external_account_id' => '@schoolleaders'])->assertCreated()->json('data.id');
        $this->fakeTelegramConnect();
        $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", ['bot_token' => self::BOT_TOKEN], $this->h())->assertStatus(409);
    }

    public function test_telegram_fetch_reads_only_its_chat_and_commits_the_offset_on_the_next_fetch(): void
    {
        $c = $this->make('telegram_channel', ['external_account_id' => '-1001234567890', 'url' => 'https://t.me/schoolleaders', 'credentials' => ['bot_token' => self::BOT_TOKEN, 'bot_id' => 123456789]]);
        $this->fake(['api.telegram.org/bot*/getUpdates*' => Http::response(['ok' => true, 'result' => [
            ['update_id' => 500, 'channel_post' => ['message_id' => 7, 'chat' => ['id' => -1001234567890], 'date' => 1764583200, 'text' => 'Our trust is evaluating school ERP vendors this quarter']],
            ['update_id' => 501, 'channel_post' => ['message_id' => 8, 'chat' => ['id' => -1005555555555], 'date' => 1764583200, 'text' => 'Another channel the bot is in']],
            ['update_id' => 502, 'channel_post' => ['message_id' => 9, 'chat' => ['id' => -1001234567890], 'date' => 1764583200, 'photo' => []]],
        ]])]);

        $items = app(TelegramChannelConnector::class)->fetch($c);

        $this->assertCount(1, $items);
        $this->assertSame('-1001234567890:7', $items[0]->externalId);
        $this->assertSame('https://t.me/schoolleaders/7', $items[0]->url);
        $this->assertSame('own_posts', $items[0]->origin);
        $credentials = (array) DataConnector::find($c->id)->credentials;
        $this->assertSame(503, $credentials['next_update_offset']);
        $this->assertArrayNotHasKey('update_offset', $credentials);

        $this->fake(['api.telegram.org/bot*/getUpdates*' => Http::response(['ok' => true, 'result' => []])]);
        app(TelegramChannelConnector::class)->fetch(DataConnector::find($c->id));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'getUpdates') && ($r->data()['offset'] ?? null) == 503);
        $credentials = (array) DataConnector::find($c->id)->credentials;
        $this->assertSame(503, $credentials['update_offset']);
        $this->assertSame(self::BOT_TOKEN, $credentials['bot_token']);
    }

    public function test_telegram_webhook_conflict_and_private_group_links(): void
    {
        $c = $this->make('telegram_channel', ['external_account_id' => '-1001234567890', 'credentials' => ['bot_token' => self::BOT_TOKEN]]);
        $this->fake(['api.telegram.org/bot*/getUpdates*' => Http::response(['ok' => false, 'error_code' => 409, 'description' => 'Conflict: webhook is active'], 409)]);
        try {
            app(TelegramChannelConnector::class)->fetch($c);
            $this->fail('A bot with a webhook cannot be read with getUpdates.');
        } catch (SocialConnectorApiException $e) {
            $this->assertStringContainsString('webhook', $e->getMessage());
            $this->assertStringNotContainsString(self::BOT_TOKEN, $e->getMessage());
        }
        $this->assertSame('https://t.me/c/1234567890/5', TelegramChannelConnector::messageUrl('-1001234567890', '', 5));
        $this->assertNull(TelegramChannelConnector::messageUrl('-123456', '', 5));
    }

    // ── WhatsApp Business ────────────────────────────────────────────────────

    private function connectWhatsApp(int $tenant = self::T1): array
    {
        $id = $this->create('whatsapp_business', [], $tenant)->assertCreated()->json('data.id');
        $this->fake(['graph.facebook.com/*/555000111*' => Http::response(['id' => '555000111', 'display_phone_number' => '+91 98765 43210', 'verified_name' => 'ScholarClone Support'])]);
        $res = $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", [
            'phone_number_id' => '555000111', 'access_token' => self::WA_TOKEN, 'app_secret' => self::APP_SECRET,
        ], $this->h($tenant))->assertOk();

        return [$id, $res];
    }

    public function test_whatsapp_connect_validates_the_phone_number_and_shows_the_verify_token_once(): void
    {
        [$id, $res] = $this->connectWhatsApp();

        $this->assertSame('connected', $res->json('data.connection_status'));
        $this->assertSame('ScholarClone Support', $res->json('data.account_name'));
        $this->assertSame('555000111', $res->json('data.external_account_id'));
        $this->assertSame(url("/api/signals/webhooks/whatsapp/{$id}"), $res->json('data.webhook_url'));
        $this->assertSame($res->json('data.webhook_url'), $res->json('webhook.url'));
        $verifyToken = $res->json('webhook.verify_token');
        $this->assertStringStartsWith('g2g_', $verifyToken);
        $this->assertNoSecrets($res, [self::WA_TOKEN, self::APP_SECRET]);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/555000111') && $r->hasHeader('Authorization', 'Bearer ' . self::WA_TOKEN));

        $list = $this->getJson('/api/signals/ingestion/connectors', $this->h());
        $this->assertNoSecrets($list, [self::WA_TOKEN, self::APP_SECRET, $verifyToken]);
        $this->assertSame(url("/api/signals/webhooks/whatsapp/{$id}"), collect($list->json('data'))->firstWhere('id', $id)['webhook_url']);
    }

    public function test_whatsapp_connect_rejects_a_bad_token_without_storing_anything(): void
    {
        $id = $this->create('whatsapp_business')->assertCreated()->json('data.id');
        $this->fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.', 'code' => 190]], 401)]);
        $res = $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", ['phone_number_id' => '555000111', 'access_token' => self::WA_TOKEN, 'app_secret' => self::APP_SECRET], $this->h())->assertStatus(422);
        $this->assertNoSecrets($res, [self::WA_TOKEN, self::APP_SECRET]);
        $this->assertSame('not_configured', DataConnector::find($id)->connection_status);
        $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", ['phone_number_id' => '555000111', 'access_token' => self::WA_TOKEN, 'app_secret' => 'short'], $this->h())->assertStatus(422);
    }

    public function test_whatsapp_webhook_handshake_checks_the_verify_token(): void
    {
        [$id, $res] = $this->connectWhatsApp();
        $token = $res->json('webhook.verify_token');
        $path = "/api/signals/webhooks/whatsapp/{$id}";

        $this->get($path . '?hub.mode=subscribe&hub.verify_token=' . $token . '&hub.challenge=1158201444')->assertOk()->assertSee('1158201444', false);
        $this->get($path . '?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1158201444')->assertForbidden();
        $this->get($path . '?hub.mode=subscribe&hub.challenge=1158201444')->assertForbidden();
        $this->get($path . '?hub.mode=unsubscribe&hub.verify_token=' . $token . '&hub.challenge=1')->assertForbidden();
        $this->get('/api/signals/webhooks/whatsapp/99999?hub.mode=subscribe&hub.verify_token=' . $token . '&hub.challenge=1')->assertForbidden();
    }

    private function waPayload(string $text, string $phoneNumberId = '555000111', string $id = 'wamid.HBgLAAA1'): string
    {
        return (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '919876543210', 'phone_number_id' => $phoneNumberId],
            'contacts' => [['profile' => ['name' => 'Principal'], 'wa_id' => '919800000000']],
            'messages' => [['from' => '919800000000', 'id' => $id, 'timestamp' => '1764583200', 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
    }

    private function postSigned(string $path, string $body, ?string $secret = self::APP_SECRET)
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) {
            $server['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', $body, $secret);
        }

        return $this->call('POST', $path, [], [], [], $server, $body);
    }

    public function test_whatsapp_webhook_rejects_bad_or_missing_signatures_and_accepts_a_valid_one(): void
    {
        [$id] = $this->connectWhatsApp();
        $path = "/api/signals/webhooks/whatsapp/{$id}";
        $text = 'We are a group of five schools and need an ERP with fee collection and parent app.';
        $body = $this->waPayload($text);

        $this->postSigned($path, $body, 'f' . substr(self::APP_SECRET, 1))->assertForbidden();
        $this->postSigned($path, $body, null)->assertForbidden();
        $this->assertSame(0, IngestionSource::count());

        $this->postSigned($path, $body)->assertOk();
        $source = IngestionSource::first();
        $this->assertSame($id, (int) $source->connector_id);
        $this->assertSame(self::T1, (int) $source->sub_institute_id);
        $this->assertSame('whatsapp_business', $source->source_platform);
        $this->assertSame('wamid.HBgLAAA1', $source->external_content_id);
        $this->assertStringStartsWith('https://wa.me/919876543210?m=', $source->url);
        $this->assertSame('scholarclone', $source->product_key);
        $this->assertStringNotContainsString('919800000000', (string) $source->url);   // the customer's number is not put in the address

        // The same message again is not stored twice; a short reply and another number's message are not stored.
        $this->postSigned($path, $body)->assertOk();
        $this->postSigned($path, $this->waPayload('ok thanks', '555000111', 'wamid.short'))->assertOk();
        $this->postSigned($path, $this->waPayload($text, '999', 'wamid.other'))->assertOk();
        $this->assertSame(1, IngestionSource::count());

        // The sync reads the stored message and hands it on for analysis.
        $items = app(WhatsAppBusinessConnector::class)->fetch(DataConnector::find($id));
        $this->assertCount(1, $items);
        $this->assertSame('wamid.HBgLAAA1', $items[0]->externalId);
        $this->assertSame($text, $items[0]->text);
        $this->assertSame('comments', $items[0]->origin);
    }

    public function test_whatsapp_webhook_is_closed_for_a_disconnected_connector_and_is_throttled_without_auth_middleware(): void
    {
        [$id] = $this->connectWhatsApp();
        $path = "/api/signals/webhooks/whatsapp/{$id}";
        $this->postJson("/api/signals/ingestion/connectors/{$id}/disconnect", [], $this->h())->assertOk();
        $this->postSigned($path, $this->waPayload('We need a school ERP for our twelve campuses across the state.'))->assertForbidden();
        $this->assertSame(0, IngestionSource::count());

        $route = app('router')->getRoutes()->getByName('signals.whatsapp-webhook.receive');
        $this->assertContains('throttle:600,1', $route->gatherMiddleware());
        $this->assertNotContains('api.token', $route->gatherMiddleware());
    }

    // ── Quora ────────────────────────────────────────────────────────────────

    public function test_quora_can_never_be_created_connected_or_synced(): void
    {
        $res = $this->create('quora', ['url' => 'https://www.quora.com/Some-question'])->assertStatus(422);
        $this->assertSame('connector_unavailable', $res->json('code'));
        $this->assertStringContainsString('Page or document', $res->json('message'));
        $this->assertStringContainsString('forbid scraping', $res->json('message'));
        $this->assertSame(0, DataConnector::count());

        // Even a row that somehow exists cannot be connected or synced.
        $row = $this->make('quora', ['connection_status' => 'not_configured']);
        $this->postJson("/api/signals/ingestion/connectors/{$row->id}/connect", [], $this->h())->assertStatus(422)->assertJson(['code' => 'connector_unavailable']);
        $this->postJson("/api/signals/ingestion/connectors/{$row->id}/oauth", [], $this->h())->assertStatus(422);
        $this->postJson("/api/signals/ingestion/connectors/{$row->id}/sync", [], $this->h())->assertStatus(422)->assertJson(['code' => 'connector_unavailable']);
    }

    // ── tenant isolation and source identity ─────────────────────────────────

    public function test_another_organisation_cannot_see_connect_or_use_a_connector(): void
    {
        [$id] = $this->connectWhatsApp();
        $other = $this->h(self::T2);

        $this->assertSame([], $this->getJson('/api/signals/ingestion/connectors', $other)->json('data'));
        $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", ['phone_number_id' => '555000111', 'access_token' => self::WA_TOKEN, 'app_secret' => self::APP_SECRET], $other)->assertNotFound();
        $this->postJson("/api/signals/ingestion/connectors/{$id}/oauth", [], $other)->assertNotFound();
        $this->postJson("/api/signals/ingestion/connectors/{$id}/disconnect", [], $other)->assertNotFound();
        $this->deleteJson("/api/signals/ingestion/connectors/{$id}", [], $other)->assertNotFound();
        $this->assertSame('connected', DataConnector::find($id)->connection_status);

        $tg = $this->create('telegram_channel', ['external_account_id' => '@schoolleaders'])->assertCreated()->json('data.id');
        $this->fakeTelegramConnect();
        $this->postJson("/api/signals/ingestion/connectors/{$tg}/connect", ['bot_token' => self::BOT_TOKEN], $other)->assertNotFound();
    }

    public function test_source_identity_labels_and_filters_know_the_new_platforms(): void
    {
        foreach (['x_account' => ['x', 'Connector · X'], 'reddit' => ['reddit', 'Connector · Reddit'], 'pinterest' => ['pinterest', 'Connector · Pinterest'],
            'telegram_channel' => ['telegram', 'Connector · Telegram'], 'whatsapp_business' => ['whatsapp', 'Connector · WhatsApp']] as $platform => [$provider, $label]) {
            $source = new IngestionSource(['connector_id' => 1, 'source_platform' => $platform, 'type' => 'url']);
            $source->id = 5;
            $identity = SignalSource::ingestion($source);
            $this->assertSame('connector', $identity['source_type']);
            $this->assertSame($provider, $identity['source_provider']);
            $this->assertSame($label, SignalSource::label($identity['source_type'], $identity['source_provider']));
        }
        $this->assertSame('facebook', SignalSource::ingestion(new IngestionSource(['connector_id' => 1, 'source_platform' => 'facebook_page', 'type' => 'url']))['source_provider']);

        foreach (['x', 'reddit', 'pinterest', 'telegram', 'whatsapp'] as $filter) {
            $this->getJson("/api/signals/ingestion/received/social?provider={$filter}", $this->h())->assertOk();
        }
        $this->getJson('/api/signals/ingestion/received/social?provider=quora', $this->h())->assertStatus(422);
    }
}
