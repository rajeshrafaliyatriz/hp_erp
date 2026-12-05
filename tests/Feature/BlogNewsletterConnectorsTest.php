<?php

namespace Tests\Feature;

use App\Domain\Signals\Connectors\BlogFeedConnector;
use App\Domain\Signals\Connectors\ConnectorProviderCatalog;
use App\Domain\Signals\Connectors\NewsletterInboundConnector;
use App\Domain\Signals\Connectors\SocialConnectorApiException;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\DataConnectorSync;
use App\Domain\Signals\Ingestion\IngestionService;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Support\SafeUrlFetcher;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Blog (RSS / Atom / JSON Feed), Newsletter inbound (signed webhook) and the honest Google Business Profile entry. In-memory sqlite; every request is faked
 * (Http::preventStrayRequests) and DNS is injected, so nothing real is contacted.
 */
class BlogNewsletterConnectorsTest extends TestCase
{
    private const T1 = 1;
    private const T2 = 2;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Cache::flush();
        config(['signals.legacy_product_icp' => true, 'signals.ingestion.min_host_interval_ms' => 0]);
        $this->app->instance(SafeUrlFetcher::class, new SafeUrlFetcher(fn (string $host) => ['93.184.216.34']));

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

    private function fake(array $stubs): void
    {
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstance();
        Http::preventStrayRequests();
        Http::fake($stubs);
    }

    private function blog(): BlogFeedConnector
    {
        return new BlogFeedConnector(new SafeUrlFetcher(fn (string $host) => ['93.184.216.34']));
    }

    private function rss(): string
    {
        return '<?xml version="1.0"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><title>Blog</title>'
            . '<item><title>Why schools are replacing their ERP</title><link>https://blog.example.com/replacing-erp</link><guid>post-1</guid><pubDate>Tue, 02 Dec 2025 09:30:00 +0000</pubDate>'
            . '<description>Short.</description><content:encoded><![CDATA[<p>Many <b>school groups</b> are replacing their fee and attendance ERP this year.</p><script>alert(1)</script><p>Parents want one app.</p>]]></content:encoded></item>'
            . '<item><title>Older post about admissions</title><link>/admissions-guide</link><pubDate>Mon, 01 Sep 2025 08:00:00 +0000</pubDate><description>A long enough description about admission season planning for schools.</description></item>'
            . '<item><title>No link item</title><description>This item has no link at all so it cannot be stored anywhere.</description></item>'
            . '</channel></rss>';
    }

    // ── catalog / provider list ──────────────────────────────────────────────

    public function test_catalog_lists_blog_and_newsletter_as_available_and_google_business_profile_as_honestly_unavailable(): void
    {
        $list = collect($this->getJson('/api/signals/ingestion/connectors', $this->h())->assertOk()->json('available'))->keyBy('key');

        $this->assertTrue($list['blog_feed']['available']);
        $this->assertTrue($list['blog_feed']['ready']);
        $this->assertSame('public_url', $list['blog_feed']['auth']);
        $this->assertTrue($list['newsletter_inbound']['available']);
        $this->assertSame('token', $list['newsletter_inbound']['auth']);
        $this->assertStringContainsString('does not log into any mailbox', $list['newsletter_inbound']['approval']);

        $gbp = $list['google_business_profile'];
        $this->assertFalse($gbp['available']);
        $this->assertFalse($gbp['ready']);
        $this->assertSame('unavailable', $gbp['readiness_status']);
        $this->assertStringContainsString('approved applications', $gbp['unavailable_reason']);
        $this->assertFalse(ConnectorProviderCatalog::isAvailable('google_business_profile'));
        $this->assertTrue($list['youtube']['available']);   // nothing existing changed
    }

    public function test_google_business_profile_can_never_be_created_or_connected(): void
    {
        $res = $this->create('google_business_profile')->assertStatus(422);
        $this->assertSame('connector_unavailable', $res->json('code'));
        $this->assertSame(0, DataConnector::count());

        $c = $this->make('google_business_profile');
        $this->postJson("/api/signals/ingestion/connectors/{$c->id}/connect", [], $this->h())->assertStatus(422)->assertJsonPath('code', 'connector_unavailable');
        $this->postJson("/api/signals/ingestion/connectors/{$c->id}/sync", [], $this->h())->assertStatus(422)->assertJsonPath('code', 'connector_unavailable');
    }

    // ── blog feed ────────────────────────────────────────────────────────────

    public function test_blog_feed_is_created_connected_and_refuses_private_addresses_and_duplicates(): void
    {
        $res = $this->create('blog_feed', ['url' => 'https://blog.example.com/feed'])->assertCreated();
        $this->assertSame('connected', $res->json('data.connection_status'));
        $this->assertSame('blog_feed', $res->json('data.type'));

        $this->create('blog_feed', ['url' => 'https://www.blog.example.com/feed/'])->assertStatus(409)->assertJsonPath('code', 'duplicate_connector');
        $this->create('public_web_page', ['url' => 'https://blog.example.com/feed'])->assertCreated();   // a page connector on the same address is a different thing
        $this->create('blog_feed', ['url' => 'http://localhost/feed'])->assertStatus(422);
        $this->create('blog_feed', ['url' => ''])->assertStatus(422);
        $this->assertSame(2, DataConnector::count());
    }

    public function test_blog_feed_sync_is_accepted_for_a_connected_feed_and_is_tenant_scoped(): void
    {
        $c = $this->make('blog_feed', ['url' => 'https://blog.example.com/feed']);
        $this->postJson("/api/signals/ingestion/connectors/{$c->id}/sync", [], $this->h())->assertStatus(202);
        $this->assertSame(1, DataConnectorSync::count());
        $this->postJson("/api/signals/ingestion/connectors/{$c->id}/sync", [], $this->h(self::T2))->assertNotFound();
    }

    public function test_rss_items_become_content_with_real_dates_original_links_and_plain_text(): void
    {
        $this->fake([
            'blog.example.com/robots.txt' => Http::response("User-agent: *\nDisallow: /private/", 200, ['Content-Type' => 'text/plain']),
            'blog.example.com/feed' => Http::response($this->rss(), 200, ['Content-Type' => 'application/rss+xml; charset=utf-8']),
        ]);
        $c = $this->make('blog_feed', ['url' => 'https://blog.example.com/feed']);

        $items = $this->blog()->fetch($c);

        $this->assertCount(2, $items);   // the item with no link is not stored
        $this->assertSame('post-1', $items[0]->externalId);
        $this->assertSame('https://blog.example.com/replacing-erp', $items[0]->url);
        $this->assertSame('2025-12-02T09:30:00+00:00', $items[0]->publishedAt);
        $this->assertSame('own_posts', $items[0]->origin);
        $this->assertStringContainsString('Many school groups are replacing their fee and attendance ERP this year.', $items[0]->text);
        $this->assertStringNotContainsString('alert(1)', $items[0]->text);
        $this->assertStringNotContainsString('<b>', $items[0]->text);
        // A relative link is resolved against the feed address; an item with no guid uses its link; the date is the one the blog states.
        $this->assertSame('https://blog.example.com/admissions-guide', $items[1]->url);
        $this->assertSame('https://blog.example.com/admissions-guide', $items[1]->externalId);
        $this->assertSame('2025-09-01T08:00:00+00:00', $items[1]->publishedAt);
    }

    public function test_items_are_stored_through_the_common_pipeline_with_the_published_date_and_deduplicated(): void
    {
        $this->fake([
            'blog.example.com/robots.txt' => Http::response('', 404),
            'blog.example.com/feed' => Http::response($this->rss(), 200, ['Content-Type' => 'application/rss+xml']),
        ]);
        $c = $this->make('blog_feed', ['url' => 'https://blog.example.com/feed']);
        $ingestion = app(IngestionService::class);

        foreach ($this->blog()->fetch($c) as $item) {
            $this->assertNotNull($ingestion->ingestSocialContent($c, new DataConnectorSync(), $item, null));
            $this->assertNull($ingestion->ingestSocialContent($c, new DataConnectorSync(), $item, null));   // same external id again
        }

        $source = IngestionSource::where('external_content_id', 'post-1')->firstOrFail();
        $this->assertSame('blog_feed', $source->source_platform);
        $this->assertSame('https://blog.example.com/replacing-erp', $source->url);
        $this->assertSame('2025-12-02', $source->published_at->toDateString());
        $this->assertSame(self::T1, (int) $source->sub_institute_id);
    }

    public function test_atom_and_json_feeds_are_read(): void
    {
        $atom = '<?xml version="1.0" encoding="utf-8"?><feed xmlns="http://www.w3.org/2005/Atom"><title>B</title>'
            . '<entry><title>Atom entry about ERP</title><id>tag:example.com,2025:1</id><link rel="alternate" href="https://blog.example.com/atom-1"/><published>2025-11-20T10:00:00Z</published><updated>2025-11-21T10:00:00Z</updated>'
            . '<summary type="html">&lt;p&gt;An Atom summary that is long enough to be stored as a signal source.&lt;/p&gt;</summary></entry></feed>';
        $json = json_encode(['version' => 'https://jsonfeed.org/version/1.1', 'items' => [
            ['id' => 'j1', 'url' => 'https://blog.example.com/json-1', 'title' => 'JSON item', 'content_html' => '<p>A JSON Feed item whose text is long enough to be stored as a source.</p>', 'date_published' => '2025-10-05T12:00:00Z'],
        ]]);
        $this->fake([
            'blog.example.com/robots.txt' => Http::response('', 404),
            'blog.example.com/atom' => Http::response($atom, 200, ['Content-Type' => 'application/atom+xml']),
            'blog.example.com/json' => Http::response($json, 200, ['Content-Type' => 'application/feed+json']),
        ]);

        $a = $this->blog()->fetch($this->make('blog_feed', ['url' => 'https://blog.example.com/atom']));
        $this->assertCount(1, $a);
        $this->assertSame('tag:example.com,2025:1', $a[0]->externalId);
        $this->assertSame('https://blog.example.com/atom-1', $a[0]->url);
        $this->assertSame('2025-11-20T10:00:00+00:00', $a[0]->publishedAt);   // published, not updated
        $this->assertStringContainsString('An Atom summary', $a[0]->text);

        $j = $this->blog()->fetch($this->make('blog_feed', ['url' => 'https://blog.example.com/json'], self::T1));
        $this->assertCount(1, $j);
        $this->assertSame('j1', $j[0]->externalId);
        $this->assertSame('2025-10-05T12:00:00+00:00', $j[0]->publishedAt);
    }

    public function test_a_blog_address_is_resolved_to_the_feed_it_announces(): void
    {
        $this->fake([
            'blog.example.com/robots.txt' => Http::response('', 404),
            'blog.example.com/' => Http::response('<html><head><link rel="alternate" type="application/rss+xml" href="/feed.xml"></head><body>Blog</body></html>', 200, ['Content-Type' => 'text/html']),
            'blog.example.com/feed.xml' => Http::response($this->rss(), 200, ['Content-Type' => 'text/xml']),
        ]);

        $items = $this->blog()->fetch($this->make('blog_feed', ['url' => 'https://blog.example.com/']));

        $this->assertCount(2, $items);
    }

    public function test_a_page_without_a_feed_and_a_feed_missing_dates_are_handled_honestly(): void
    {
        $this->fake([
            'blog.example.com/robots.txt' => Http::response('', 404),
            'blog.example.com/nofeed' => Http::response('<html><body>No feed here</body></html>', 200, ['Content-Type' => 'text/html']),
            'blog.example.com/nodate' => Http::response('<rss version="2.0"><channel><item><title>Undated post</title><link>https://blog.example.com/u</link><description>An undated post with enough words to be stored as a source.</description></item></channel></rss>', 200, ['Content-Type' => 'application/rss+xml']),
        ]);
        try {
            $this->blog()->fetch($this->make('blog_feed', ['url' => 'https://blog.example.com/nofeed']));
            $this->fail('A page that announces no feed cannot be read as one.');
        } catch (SocialConnectorApiException $e) {
            $this->assertSame('connected', $e->connectionStatus);   // not a broken sign-in
            $this->assertStringContainsString('does not announce', $e->getMessage());
        }

        $items = $this->blog()->fetch($this->make('blog_feed', ['url' => 'https://blog.example.com/nodate']));
        $this->assertNull($items[0]->publishedAt);   // a date is never invented
    }

    public function test_robots_txt_is_respected_and_no_feed_request_is_made(): void
    {
        $this->fake(['blog.example.com/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain'])]);

        try {
            $this->blog()->fetch($this->make('blog_feed', ['url' => 'https://blog.example.com/feed']));
            $this->fail('robots.txt forbids reading.');
        } catch (SocialConnectorApiException $e) {
            $this->assertStringContainsString('robots.txt', $e->getMessage());
        }
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/feed'));
    }

    public function test_feeds_with_entities_or_wrong_content_are_refused_and_private_hosts_never_requested(): void
    {
        $bomb = '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY a "aaaa">]><rss version="2.0"><channel><item><title>&a;</title></item></channel></rss>';
        $this->fake([
            'blog.example.com/robots.txt' => Http::response('', 404),
            'blog.example.com/bomb' => Http::response($bomb, 200, ['Content-Type' => 'application/rss+xml']),
            'blog.example.com/binary' => Http::response('x', 200, ['Content-Type' => 'application/pdf']),
        ]);
        foreach (['bomb', 'binary'] as $path) {
            try {
                $this->blog()->fetch($this->make('blog_feed', ['url' => 'https://blog.example.com/' . $path]));
                $this->fail("{$path} must be refused");
            } catch (SocialConnectorApiException) {
                $this->addToAssertionCount(1);
            }
        }
        $private = new BlogFeedConnector(new SafeUrlFetcher(fn (string $host) => ['10.0.0.5']));
        try {
            $private->fetch($this->make('blog_feed', ['url' => 'https://internal.example.com/feed']));
            $this->fail('A private address is refused.');
        } catch (SocialConnectorApiException) {
            Http::assertNotSent(fn ($r) => str_contains($r->url(), 'internal.example.com'));
        }
    }

    // ── newsletter inbound ───────────────────────────────────────────────────

    /** @return array{0: int, 1: string, 2: string, 3: string} id, address path, signing secret, token */
    private function connectNewsletter(array $extra = [], int $tenant = self::T1): array
    {
        $id = $this->create('newsletter_inbound', $extra, $tenant)->assertCreated()->json('data.id');
        $res = $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", $extra, $this->h($tenant))->assertOk();
        $url = (string) $res->json('webhook.url');
        $this->assertTrue((bool) $res->json('webhook.shown_once'));

        return [(int) $id, parse_url($url, PHP_URL_PATH), (string) $res->json('webhook.signing_secret'), basename($url)];
    }

    private function postSigned(string $path, array $payload, ?string $secret, ?string $signatureOverride = null)
    {
        $body = json_encode($payload);
        $signature = $signatureOverride ?? ($secret === null ? null : 'sha256=' . hash_hmac('sha256', $body, $secret));

        return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + ($signature === null ? [] : ['HTTP_X_G2G_SIGNATURE' => $signature]), $body);
    }

    private function mail(array $override = []): array
    {
        return $override + [
            'message_id' => '<abc123@mail.vendor.com>', 'from' => 'Vendor News <news@vendor.com>', 'subject' => 'Schools are switching ERP vendors this quarter',
            'html' => '<html><head><style>p{color:red}</style></head><body><p>Hello,</p><p>Three school groups announced <b>ERP tenders</b> this month.</p><script>steal()</script></body></html>',
            'date' => 'Fri, 05 Dec 2025 07:00:00 +0000', 'web_url' => 'https://vendor.com/newsletter/42',
        ];
    }

    public function test_newsletter_connect_generates_secrets_shown_once_and_never_returns_them_again(): void
    {
        [$id, $path, $secret, $token] = $this->connectNewsletter();

        $this->assertSame("/api/signals/webhooks/newsletter/{$id}/{$token}", $path);
        $this->assertGreaterThanOrEqual(40, strlen($token));
        $this->assertStringStartsWith('g2gns_', $secret);
        $stored = (array) DataConnector::find($id)->credentials;
        $this->assertSame($token, $stored['inbound_token']);
        $this->assertSame($secret, $stored['signing_secret']);
        $raw = (string) DB::table('g2g_data_connectors')->where('id', $id)->value('credentials');
        $this->assertStringNotContainsString($secret, $raw);   // encrypted at rest

        $list = $this->getJson('/api/signals/ingestion/connectors', $this->h())->assertOk();
        $this->assertStringNotContainsString($secret, (string) $list->getContent());
        $this->assertStringNotContainsString($token, (string) $list->getContent());
    }

    public function test_newsletter_webhook_requires_the_token_and_a_valid_signature(): void
    {
        [$id, $path, $secret] = $this->connectNewsletter();
        $payload = $this->mail();

        $this->postSigned($path, $payload, null)->assertForbidden();
        $this->postSigned($path, $payload, $secret, 'sha256=' . str_repeat('0', 64))->assertForbidden();
        $this->postSigned($path, $payload, 'wrong-secret')->assertForbidden();
        $this->postSigned("/api/signals/webhooks/newsletter/{$id}/" . str_repeat('a', 48), $payload, $secret)->assertForbidden();
        $this->postSigned('/api/signals/webhooks/newsletter/99999/' . basename($path), $payload, $secret)->assertForbidden();
        $this->assertSame(0, IngestionSource::count());

        $this->postSigned($path, $payload, $secret)->assertOk();
        $this->assertSame(1, IngestionSource::count());
    }

    public function test_newsletter_message_is_stored_as_text_for_the_connectors_own_tenant_and_not_twice(): void
    {
        [$id, $path, $secret] = $this->connectNewsletter();

        $this->postSigned($path, $this->mail(), $secret)->assertOk();
        $this->postSigned($path, $this->mail(), $secret)->assertOk();

        $this->assertSame(1, IngestionSource::count());
        $source = IngestionSource::first();
        $this->assertSame($id, (int) $source->connector_id);
        $this->assertSame(self::T1, (int) $source->sub_institute_id);
        $this->assertSame('newsletter_inbound', $source->source_platform);
        $this->assertStringStartsWith('https://vendor.com/newsletter/42?m=', $source->url);
        $this->assertSame('2025-12-05', $source->published_at->toDateString());
        $text = (string) $source->segments;
        $this->assertStringContainsString('Three school groups announced ERP tenders this month.', $text);
        $this->assertStringNotContainsString('steal()', $text);
        $this->assertStringNotContainsString('color:red', $text);
        $this->assertStringNotContainsString('<b>', $text);

        $items = (new NewsletterInboundConnector())->fetch(DataConnector::find($id));
        $this->assertCount(1, $items);
        $this->assertSame('discovery', $items[0]->origin);
        $this->assertStringContainsString('Schools are switching ERP vendors', $items[0]->title);
    }

    public function test_newsletter_sender_filter_size_limit_and_junk_are_handled(): void
    {
        [$id, $path, $secret] = $this->connectNewsletter(['sender' => 'vendor.com']);
        $this->assertSame('vendor.com', DataConnector::find($id)->external_account_id);

        $this->postSigned($path, $this->mail(['from' => 'Spam <deals@other.com>', 'message_id' => 'x1']), $secret)->assertOk();
        $this->postSigned($path, $this->mail(['from' => 'a@evilvendor.com', 'message_id' => 'x2']), $secret)->assertOk();   // not a subdomain of vendor.com
        $this->postSigned($path, $this->mail(['html' => '<p>tiny</p>', 'message_id' => 'x3']), $secret)->assertOk();   // too short to be a signal
        $this->assertSame(0, IngestionSource::count());
        $this->postSigned($path, $this->mail(['from' => 'a@news.vendor.com', 'message_id' => 'x4']), $secret)->assertOk();
        $this->assertSame(1, IngestionSource::count());

        $huge = $this->mail(['html' => str_repeat('<p>school erp tender announcement</p>', 40000), 'message_id' => 'x5']);
        $this->postSigned($path, $huge, $secret)->assertForbidden();   // over 1 MB: refused before anything is read
        $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_G2G_SIGNATURE' => 'sha256=' . hash_hmac('sha256', 'not json', $secret)], 'not json')->assertStatus(422);
        $this->assertSame(1, IngestionSource::count());
    }

    public function test_newsletter_connect_rejects_a_bad_sender_and_reconnecting_invalidates_the_old_address(): void
    {
        $id = $this->create('newsletter_inbound')->assertCreated()->json('data.id');
        $this->postJson("/api/signals/ingestion/connectors/{$id}/connect", ['sender' => 'not a sender'], $this->h())->assertStatus(422);
        $this->create('newsletter_inbound', ['external_account_id' => 'bad sender!'])->assertStatus(422);

        [$id2, $path1, $secret1] = $this->connectNewsletter();
        $res = $this->postJson("/api/signals/ingestion/connectors/{$id2}/connect", [], $this->h())->assertOk();
        $this->postSigned($path1, $this->mail(), $secret1)->assertForbidden();
        $this->postSigned(parse_url((string) $res->json('webhook.url'), PHP_URL_PATH), $this->mail(), (string) $res->json('webhook.signing_secret'))->assertOk();
    }

    public function test_newsletter_webhook_is_closed_after_disconnect_is_tenant_bound_and_has_no_auth_middleware(): void
    {
        [$id, $path, $secret] = $this->connectNewsletter();
        $other = $this->make('newsletter_inbound', [], self::T2);   // another organisation's connector holds none of this one's secrets
        $this->postSigned("/api/signals/webhooks/newsletter/{$other->id}/" . basename($path), $this->mail(), $secret)->assertForbidden();

        $this->postJson("/api/signals/ingestion/connectors/{$id}/disconnect", [], $this->h())->assertOk()->assertJsonPath('revocation', 'not_attempted');
        $this->assertNull(DataConnector::find($id)->credentials);
        $this->postSigned($path, $this->mail(), $secret)->assertForbidden();
        $this->assertSame(0, IngestionSource::count());

        $route = app('router')->getRoutes()->getByName('signals.newsletter-webhook.receive');
        $this->assertContains('throttle:120,1', $route->gatherMiddleware());
        $this->assertNotContains('api.token', $route->gatherMiddleware());
    }
}
