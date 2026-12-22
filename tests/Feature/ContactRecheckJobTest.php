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

/** Durable recheck marker and reserved budget through the lookup job. In-memory sqlite; every provider request is faked (no real search is reachable). */
class ContactRecheckJobTest extends TestCase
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
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_12_28_100000_create_g2g_signal_contacts_table', '2026_12_31_100000_create_g2g_contact_research_state_table',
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


    public function test_a_duplicate_job_after_a_cache_flush_does_not_search_again(): void
    {
        config(['signals_connectors.contact_research.tenant_daily_search_budget' => 100, 'signals_connectors.contact_research.daily_search_budget' => 100]);
        $a = $this->makeSignal(self::T1, 'Alpha Public School', 'https://news.test/alpha');
        (new EnrichSignalContactsJob(self::T1, $a->id))->handle();
        $used = $this->searches();
        $this->assertGreaterThan(0, $used);
        $this->assertNotNull(SignalContactStore::lastSearch(self::T1, (int) $a->company_id));

        Cache::flush();                                                  // worker restart / cache flush
        (new EnrichSignalContactsJob(self::T1, $a->id))->handle();       // queue retry / duplicate job
        $this->assertSame($used, $this->searches(), 'the durable marker stopped a repeat paid search');
        $this->assertSame($used, SignalContactStore::searchesToday(self::T1), 'and the durable counter survived');
    }

    public function test_a_failed_search_costs_no_budget_and_stays_retry_eligible(): void
    {
        config(['signals_connectors.contact_research.tenant_daily_search_budget' => 100, 'signals_connectors.contact_research.daily_search_budget' => 100]);
        $a = $this->makeSignal(self::T1, 'Alpha Public School', 'https://news.test/alpha');
        Http::swap(new \Illuminate\Http\Client\Factory());   // drop the catch-all stub from setUp: first matching stub wins
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('boom', 500)]);
        (new EnrichSignalContactsJob(self::T1, $a->id, true))->handle();
        $this->assertSame('failed', $this->outcome($a));
        $this->assertNull(SignalContactStore::lastSearch(self::T1, (int) $a->company_id));
        $this->assertSame(0, SignalContactStore::searchesToday(self::T1), 'searches that could not run were given back');
        $this->assertSame(0, SignalContactStore::searchesToday());

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['results' => []]));
        (new EnrichSignalContactsJob(self::T1, $a->id, true))->handle();       // retried, not locked out
        $this->assertSame('none', $this->outcome($a));
        $this->assertNotNull(SignalContactStore::lastSearch(self::T1, (int) $a->company_id));
    }

    public function test_an_exhausted_durable_budget_skips_paid_search_even_after_a_cache_flush(): void
    {
        config(['signals_connectors.contact_research.tenant_daily_search_budget' => 3, 'signals_connectors.contact_research.daily_search_budget' => 100]);
        $a = $this->makeSignal(self::T1, 'Alpha Public School', 'https://news.test/alpha');
        $b = $this->makeSignal(self::T1, 'Beta Public School', 'https://news.test/beta');
        (new EnrichSignalContactsJob(self::T1, $a->id))->handle();
        $this->assertSame(3, $this->searches());
        Cache::flush();
        (new EnrichSignalContactsJob(self::T1, $b->id))->handle();
        $this->assertSame(3, $this->searches(), 'no paid search beyond the tenant budget');
        $this->assertSame('budget', $this->outcome($b));
        $this->assertNull(SignalContactStore::lastSearch(self::T1, (int) $b->company_id), 'budget-skipped is not remembered as searched');
    }

    public function test_a_claimed_organisation_is_not_looked_up_twice_at_once(): void
    {
        config(['signals_connectors.contact_research.tenant_daily_search_budget' => 100, 'signals_connectors.contact_research.daily_search_budget' => 100]);
        $a = $this->makeSignal(self::T1, 'Alpha Public School', 'https://news.test/alpha');
        $this->assertTrue(SignalContactStore::claimLookup(self::T1, (int) $a->company_id, 300));   // another worker holds it (no cache lock involved)
        (new EnrichSignalContactsJob(self::T1, $a->id))->handle();
        $this->assertSame(0, $this->searches());
        SignalContactStore::releaseLookup(self::T1, (int) $a->company_id);
        (new EnrichSignalContactsJob(self::T1, $a->id))->handle();
        $this->assertGreaterThan(0, $this->searches());
    }
}
