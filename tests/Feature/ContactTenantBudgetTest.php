<?php

namespace Tests\Feature;

use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Opportunities\SignalContactStore;
use App\Jobs\EnrichSignalContactsJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Per-tenant and global daily contact-search budgets. In-memory sqlite; every provider request is faked (no real search is reachable). */
class ContactTenantBudgetTest extends TestCase
{
    private const T1 = 1;
    private const T2 = 2;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-11-20 10:00:00');
        Cache::flush();
        config(['signals.legacy_product_icp' => true, 'signals.web_search.driver' => 'tavily', 'signals.web_search.tavily_key' => 'tvly-test-key',
            'signals.web_search.tavily_keys' => '', 'signals_connectors.contact_research.allow_in_tests' => true, 'signals_connectors.contact_research.enabled' => true,
            // Budgets are tested on AUTOMATIC lookups, which are free-only by default now: restore the paid automatic behaviour here.
            'signals_connectors.contact_research.auto_paid_searches' => true]);
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        foreach ([
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_200000_add_research_sources_and_signal_kind', '2026_09_30_220000_create_g2g_portfolio_and_partners_tables',
            '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_10_14_100000_create_g2g_icp_profiles_tables', '2026_12_01_090000_add_product_key_to_signals_runs_and_sources',
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_12_28_100000_create_g2g_signal_contacts_table',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        foreach ([self::T1, self::T2] as $tenant) {
            ProductProfile::create([
                'sub_institute_id' => $tenant, 'product_name' => 'ScholarClone', 'description' => 'School ERP system', 'problems_solved' => 'Manual school operations',
                'features' => 'Fee collection', 'target_industries' => ['Education'], 'target_markets' => ['India'], 'keywords' => ['school erp'],
                'excluded' => [], 'research_enabled' => true, 'research_frequency' => 'daily', 'recency_days' => 30,
            ]);
        }
        Http::fake(fn () => Http::response(['results' => []]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeSignal(int $tenant, string $name, string $url): CompanyOpportunity
    {
        config(['signals_connectors.contact_research.allow_in_tests' => false]);
        app(MarketImporter::class)->import($tenant, [[
            'buyer' => ['name' => $name, 'type' => 'school', 'state' => 'Gujarat'], 'trigger_type' => 'expansion', 'trigger_summary' => "{$name} is opening a new campus.",
            'what_happened' => "{$name} is opening a new campus in Vadodara.", 'event_date' => '2026-11-10', 'source_url' => $url, 'source_title' => "{$name} campus",
            'claim_level' => 'hypothesis', 'fetch_level' => 'search_snippet',
        ]], ['source_label' => 'budget']);
        config(['signals_connectors.contact_research.allow_in_tests' => true]);

        return CompanyOpportunity::where('sub_institute_id', $tenant)->where('source_url', $url)->firstOrFail();
    }

    private function searches(): int
    {
        return Http::recorded(fn ($req) => str_contains($req->url(), 'tavily'))->count();
    }

    private function outcome(CompanyOpportunity $s): ?string
    {
        return SignalContactStore::lastAttempt((int) $s->sub_institute_id, (int) $s->company_id)['outcome'] ?? null;
    }

    public function test_tenant_a_exhausting_its_budget_does_not_block_tenant_b(): void
    {
        config(['signals_connectors.contact_research.daily_search_budget' => 100, 'signals_connectors.contact_research.tenant_daily_search_budget' => 3]);
        $a = $this->makeSignal(self::T1, 'Alpha Public School', 'https://news.test/alpha');
        $a2 = $this->makeSignal(self::T1, 'Alpha Two School', 'https://news.test/alpha2');
        $b = $this->makeSignal(self::T2, 'Beta Public School', 'https://news.test/beta');

        (new EnrichSignalContactsJob(self::T1, $a->id))->handle();
        $this->assertSame(3, $this->searches(), 'the lookup was clamped to the tenant allowance');
        $this->assertSame(3, SignalContactStore::searchesToday(self::T1));
        $this->assertSame(0, SignalContactStore::searchesToday(self::T2));

        (new EnrichSignalContactsJob(self::T1, $a2->id))->handle();
        $this->assertSame(3, $this->searches(), 'tenant 1 is out of searches');
        $this->assertSame('budget', $this->outcome($a2));

        (new EnrichSignalContactsJob(self::T2, $b->id))->handle();
        $this->assertGreaterThan(3, $this->searches(), 'tenant 2 still searches');
        $this->assertNotSame('budget', $this->outcome($b));
    }

    public function test_the_global_cap_blocks_every_tenant(): void
    {
        config(['signals_connectors.contact_research.daily_search_budget' => 4, 'signals_connectors.contact_research.tenant_daily_search_budget' => 100]);
        $a = $this->makeSignal(self::T1, 'Alpha Public School', 'https://news.test/alpha');
        $b = $this->makeSignal(self::T2, 'Beta Public School', 'https://news.test/beta');

        (new EnrichSignalContactsJob(self::T1, $a->id))->handle();
        $this->assertSame(4, $this->searches(), 'clamped to the global cap');
        (new EnrichSignalContactsJob(self::T2, $b->id))->handle();
        $this->assertSame(4, $this->searches(), 'tenant 2 has allowance left but the provider cap is used up');
        $this->assertSame('budget', $this->outcome($b));
        $this->assertSame(0, SignalContactStore::searchesRemaining(self::T2));
    }

    public function test_a_forced_search_respects_both_limits_but_still_skips_the_recheck_marker(): void
    {
        config(['signals_connectors.contact_research.daily_search_budget' => 100, 'signals_connectors.contact_research.tenant_daily_search_budget' => 8]);
        $a = $this->makeSignal(self::T1, 'Alpha Public School', 'https://news.test/alpha');
        SignalContactStore::markSearched(self::T1, (int) $a->company_id, 'none');

        (new EnrichSignalContactsJob(self::T1, $a->id))->handle();          // automatic: searched recently, skipped
        $this->assertSame(0, $this->searches());
        (new EnrichSignalContactsJob(self::T1, $a->id, true))->handle();    // forced: bypasses the marker
        $this->assertGreaterThan(0, $this->searches());
        (new EnrichSignalContactsJob(self::T1, $a->id, true))->handle();
        $this->assertSame(8, $this->searches(), 'forced searches stop at the tenant allowance');
        (new EnrichSignalContactsJob(self::T1, $a->id, true))->handle();
        $this->assertSame(8, $this->searches());
        $this->assertSame('budget', $this->outcome($a));

        config(['signals_connectors.contact_research.tenant_daily_search_budget' => 100, 'signals_connectors.contact_research.daily_search_budget' => 8]);
        (new EnrichSignalContactsJob(self::T1, $a->id, true))->handle();
        $this->assertSame(8, $this->searches(), 'and at the global cap');
    }

    public function test_the_tenant_allowance_defaults_to_the_existing_daily_budget_and_zero_means_unlimited(): void
    {
        $this->assertSame((int) config('signals_connectors.contact_research.daily_search_budget'), (int) config('signals_connectors.contact_research.tenant_daily_search_budget'));
        config(['signals_connectors.contact_research.daily_search_budget' => 0, 'signals_connectors.contact_research.tenant_daily_search_budget' => 0]);
        $this->assertNull(SignalContactStore::searchesRemaining(self::T1));
    }

    public function test_counters_reset_the_next_day(): void
    {
        config(['signals_connectors.contact_research.daily_search_budget' => 5, 'signals_connectors.contact_research.tenant_daily_search_budget' => 5]);
        SignalContactStore::countSearches(5, self::T1);
        $this->assertSame(0, SignalContactStore::searchesRemaining(self::T1));
        Carbon::setTestNow('2026-11-21 10:00:00');
        $this->assertSame(5, SignalContactStore::searchesRemaining(self::T1));
    }
}
