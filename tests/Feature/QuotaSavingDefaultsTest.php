<?php

namespace Tests\Feature;

use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Opportunities\Company;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ContactResearcher;
use App\Domain\Signals\Opportunities\KnownContacts;
use App\Domain\Signals\Opportunities\OwnPageReader;
use App\Domain\Signals\Opportunities\SignalContactStore;
use App\Domain\Signals\Opportunities\WebSearchProvider;
use App\Domain\Signals\Support\SafeUrlFetcher;
use App\Jobs\EnrichSignalContactsJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The contact agent's improvements: own-website reading, reuse before searching, roles from the signal, verification tiers, one primary contact.
 * In-memory sqlite. NO real network: Http::preventStrayRequests, every page is an Http::fake response, the DNS resolver is injected, the search provider is a fake.
 */
class QuotaSavingDefaultsTest extends TestCase
{
    private const T1 = 1;
    private const T2 = 2;
    private const SITE = 'https://www.sunriseschool.in';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['signals.legacy_product_icp' => true, 'signals.web_search.driver' => 'tavily', 'signals.web_search.tavily_key' => 'tvly-test-key', 'signals.web_search.tavily_keys' => '',
            'signals_connectors.contact_research.allow_in_tests' => true, 'signals_connectors.contact_research.enabled' => true,
            'signals_connectors.contact_research.own_pages_allow_in_tests' => true, 'signals.ingestion.min_host_interval_ms' => 0,
            'signals_connectors.contact_research.daily_search_budget' => 100, 'signals_connectors.contact_research.tenant_daily_search_budget' => 100]);
        // Every host resolves to a PUBLIC address, so nothing touches DNS; the SSRF test injects a private one.
        app()->instance(SafeUrlFetcher::class, new SafeUrlFetcher(fn (string $host) => ['93.184.216.34']));

        foreach ([
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_200000_add_research_sources_and_signal_kind', '2026_09_30_220000_create_g2g_portfolio_and_partners_tables',
            '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_10_14_100000_create_g2g_icp_profiles_tables', '2026_12_01_090000_add_product_key_to_signals_runs_and_sources',
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_12_28_100000_create_g2g_signal_contacts_table',
            '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('crm_organizations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('website')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->softDeletes();
        });
        Schema::create('crm_contacts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name');
            $t->string('title')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('mobile')->nullable();
            $t->softDeletes();
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param array<string, string> $pages path => html; every other path is a 404. robots.txt is a 404 (allowed). */
    private function fakeSite(array $pages, string $host = 'www.sunriseschool.in', array $tavily = []): void
    {
        Http::fake(function ($request) use ($pages, $host, $tavily) {
            $url = $request->url();
            if (str_contains($url, 'api.tavily.com')) {
                $q = (string) ($request->data()['query'] ?? '');
                foreach ($tavily as $needle => $results) {
                    if (str_contains($q, (string) $needle)) {
                        return Http::response(['results' => array_map(fn ($r) => ['url' => $r[0], 'title' => $r[1], 'content' => $r[2] ?? ''], $results)]);
                    }
                }

                return Http::response(['results' => []]);
            }
            $parts = parse_url($url);
            if (strtolower((string) ($parts['host'] ?? '')) !== $host && ! str_ends_with((string) ($parts['host'] ?? ''), '.sunriseschool.in')) {
                return Http::response('not faked', 599);
            }
            $path = (string) ($parts['path'] ?? '/');
            if ($path === '/robots.txt') {
                return Http::response('', 404);
            }
            $html = $pages[$path === '' ? '/' : $path] ?? null;

            return $html === null ? Http::response('not found', 404) : Http::response($html, 200, ['Content-Type' => 'text/html']);
        });
    }

    private function sitePages(): array
    {
        return [
            '/' => '<html><body><nav><a href="/about-us">About</a><a href="/contact-us">Contact Us</a><a href="/gallery">Gallery</a><a href="https://other-agency.example/contact">Agency</a></nav><h1>Sunrise Public School</h1></body></html>',
            '/contact-us' => '<html><body><h2>Contact Sunrise Public School</h2><p>Write to <a href="mailto:info@sunriseschool.in">info@sunriseschool.in</a></p><p>Call <a href="tel:+919822011223">+91 98220 11223</a></p></body></html>',
            '/about-us' => '<html><body><div class="card"><h3>Dr. Asha Rao</h3><p>Principal</p><p>principal@sunriseschool.in</p></div><div class="card"><h3>Vikram Shah</h3><p>Director</p></div></body></html>',
        ];
    }

    private function makeSignal(int $tenant, string $name, string $url, array $over = []): CompanyOpportunity
    {
        config(['signals_connectors.contact_research.allow_in_tests' => false]);
        app(MarketImporter::class)->import($tenant, [[
            'buyer' => ['name' => $name, 'type' => 'school', 'state' => 'Gujarat'], 'trigger_type' => 'expansion', 'trigger_summary' => "{$name} is opening a new campus.",
            'what_happened' => "{$name} is opening a new campus in Vadodara.", 'event_date' => '2026-11-10', 'source_url' => $url, 'source_title' => "{$name} campus",
            'claim_level' => 'hypothesis', 'fetch_level' => 'search_snippet',
        ] + $over], ['source_label' => 'agent']);
        config(['signals_connectors.contact_research.allow_in_tests' => true]);

        return CompanyOpportunity::where('sub_institute_id', $tenant)->where('source_url', $url)->firstOrFail();
    }

    private function sunrise(int $tenant = self::T1, ?string $website = self::SITE): CompanyOpportunity
    {
        $s = $this->makeSignal($tenant, 'Sunrise Public School', 'https://news.test/sunrise-' . $tenant);
        Company::whereKey($s->company_id)->update(['website' => $website]);

        return $s;
    }

    private function tavilyCalls(): int
    {
        return Http::recorded(fn ($req) => str_contains($req->url(), 'api.tavily.com'))->count();
    }

    private function pageCalls(): array
    {
        return Http::recorded(fn ($req) => ! str_contains($req->url(), 'api.tavily.com') && ! str_ends_with($req->url(), '/robots.txt'))->map(fn ($p) => $p[0]->url())->values()->all();
    }

    private function provider(array $answers = []): object
    {
        return new class($answers) implements WebSearchProvider {
            public array $asked = [];

            public function __construct(private array $answers)
            {
            }

            public function name(): string
            {
                return 'fake';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function search(string $query, int $recencyDays, int $limit, array $options = []): array
            {
                $this->asked[] = $query;
                foreach ($this->answers as $needle => $results) {
                    if (str_contains($query, (string) $needle)) {
                        return $results;
                    }
                }

                return [];
            }
        };
    }

    private function r(string $url, string $title, string $excerpt = ''): array
    {
        return ['url' => $url, 'title' => $title, 'excerpt' => $excerpt, 'published_at' => null];
    }

    private function rows(int $tenant = self::T1)
    {
        return DB::table('g2g_signal_contacts')->where('sub_institute_id', $tenant)->orderBy('id')->get();
    }

    private function partialSite(): array
    {
        return [
            '/' => '<html><body><nav><a href="/about-us">About</a></nav><h1>Sunrise Public School</h1></body></html>',
            '/about-us' => '<html><body><div class="card"><h3>Dr. Asha Rao</h3><p>Principal</p></div></body></html>',
        ];
    }

    public function test_an_automatic_run_reads_own_pages_and_saves_what_it_finds_but_makes_no_search(): void
    {
        $this->assertFalse(config('signals_connectors.contact_research.auto_paid_searches'), 'default saves quota');
        $this->fakeSite($this->partialSite());
        $s = $this->sunrise();

        (new EnrichSignalContactsJob(self::T1, $s->id))->handle();

        $this->assertSame(0, $this->tavilyCalls());
        $this->assertSame(0, SignalContactStore::searchesToday());
        $this->assertNotEmpty($this->pageCalls(), 'own pages were read');
        $this->assertSame('Principal', $this->rows()->firstWhere('full_name', 'Asha Rao')->designation);
        $a = SignalContactStore::lastAttempt(self::T1, (int) $s->company_id);
        $this->assertSame('found', $a['outcome']);
        $this->assertSame(0, $a['searches']);
        $this->assertSame(ContactResearcher::AUTO_NOTE, $a['note']);
    }

    public function test_an_automatic_run_still_reuses_known_contacts(): void
    {
        $this->fakeSite([]);   // the website gives nothing: whatever is reused must come from what is already saved
        $s = $this->sunrise();
        SignalContactStore::save(self::T1, (int) $s->company_id, (int) $s->id, [
            ['full_name' => 'Asha Rao', 'designation' => 'Principal', 'email' => 'principal@sunriseschool.in', 'website' => self::SITE, 'verification_status' => 'verified'],
            ['full_name' => 'Vikram Shah', 'designation' => 'Director', 'phone' => '+919822011223', 'website' => self::SITE, 'verification_status' => 'unverified'],
            ['email' => 'info@sunriseschool.in', 'designation' => 'Company contact', 'website' => self::SITE, 'verification_status' => 'generic'],
        ]);
        $before = $this->rows()->count();

        (new EnrichSignalContactsJob(self::T1, $s->id))->handle();

        $this->assertSame(0, $this->tavilyCalls());
        $this->assertSame($before, $this->rows()->count(), 'nothing duplicated');
    }

    public function test_an_automatic_run_with_no_website_makes_no_search_to_find_one(): void
    {
        $this->fakeSite([], tavily: ['official website' => [['https://www.sunriseschool.in/', 'Sunrise Public School']]]);
        $s = $this->sunrise(self::T1, null);

        (new EnrichSignalContactsJob(self::T1, $s->id))->handle();

        $this->assertSame(0, $this->tavilyCalls());
        $this->assertSame('none', SignalContactStore::lastAttempt(self::T1, (int) $s->company_id)['outcome']);
    }

    public function test_an_automatic_none_run_does_not_block_a_manual_find_contacts(): void
    {
        $this->fakeSite([]);   // the website answers 404 everywhere: nothing free to find
        $s = $this->sunrise();

        (new EnrichSignalContactsJob(self::T1, $s->id))->handle();

        $a = SignalContactStore::lastAttempt(self::T1, (int) $s->company_id);
        $this->assertSame('none', $a['outcome']);
        $this->assertSame(ContactResearcher::AUTO_NOTE, $a['note']);
        $this->assertSame(0, $this->tavilyCalls());
        $this->assertNull(SignalContactStore::lastSearch(self::T1, (int) $s->company_id), 'no recheck marker was set');

        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();   // the person presses Find contacts
        $this->assertGreaterThan(0, $this->tavilyCalls(), 'the manual search ran');
        $this->assertNotNull(SignalContactStore::lastSearch(self::T1, (int) $s->company_id));
    }

    public function test_a_forced_run_still_searches_within_its_budgets(): void
    {
        config(['signals_connectors.contact_research.max_searches' => 2]);
        $this->fakeSite([]);
        $s = $this->sunrise();

        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();

        $this->assertGreaterThan(0, $this->tavilyCalls());
        $this->assertLessThanOrEqual(2, $this->tavilyCalls());
        $this->assertSame($this->tavilyCalls(), SignalContactStore::searchesToday());

        config(['signals_connectors.contact_research.tenant_daily_search_budget' => $this->tavilyCalls()]);
        $used = $this->tavilyCalls();
        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();
        $this->assertSame($used, $this->tavilyCalls(), 'the daily budget still stops a forced run');
    }

    public function test_the_config_flag_restores_paid_automatic_searches(): void
    {
        config(['signals_connectors.contact_research.auto_paid_searches' => true]);
        $this->fakeSite([]);
        $s = $this->sunrise();

        (new EnrichSignalContactsJob(self::T1, $s->id))->handle();

        $this->assertGreaterThan(0, $this->tavilyCalls(), 'old automatic behaviour');
        $this->assertNotNull(SignalContactStore::lastSearch(self::T1, (int) $s->company_id), 'and the recheck marker is set as before');
    }
}
