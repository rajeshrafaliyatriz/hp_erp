<?php

namespace Tests\Feature;

use App\Domain\Signals\Opportunities\SignalContactStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Durable recheck marker, attempt record and daily search budgets (g2g_contact_research_state). In-memory sqlite; no provider is reachable. */
class ContactBudgetPersistenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-11-20 10:00:00');
        Cache::flush();
        config(['signals.timezone' => 'Asia/Kolkata', 'signals_connectors.contact_research.daily_search_budget' => 10,
            'signals_connectors.contact_research.tenant_daily_search_budget' => 6, 'signals_connectors.contact_research.recheck_days' => 7]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function migrate(): void
    {
        (require base_path('database/migrations/2026_12_31_100000_create_g2g_contact_research_state_table.php'))->up();
    }

    public function test_the_recheck_marker_and_attempt_survive_a_cache_flush(): void
    {
        $this->migrate();
        SignalContactStore::markSearched(1, 50, 'none');
        SignalContactStore::recordAttempt(1, 50, ['outcome' => 'none', 'searches' => 2, 'failed' => 0, 'found' => 0]);
        Cache::flush();
        $this->assertSame('none', SignalContactStore::lastSearch(1, 50)['outcome']);
        $this->assertSame(2, SignalContactStore::lastAttempt(1, 50)['searches']);
        $this->assertNull(SignalContactStore::lastSearch(2, 50), 'tenant isolation');
        $this->assertNull(SignalContactStore::lastSearch(1, 51));
        Carbon::setTestNow('2026-11-28 10:00:00');
        $this->assertNull(SignalContactStore::lastSearch(1, 50), 'the marker expires after recheck_days');
    }

    public function test_the_daily_counters_survive_a_cache_flush_and_are_tenant_specific(): void
    {
        $this->migrate();
        $r = SignalContactStore::reserveSearches(1, 4);
        $this->assertSame(4, $r['granted']);
        Cache::flush();
        $this->assertSame(4, SignalContactStore::searchesToday(1));
        $this->assertSame(0, SignalContactStore::searchesToday(2));
        $this->assertSame(4, SignalContactStore::searchesToday());
        $this->assertSame(2, SignalContactStore::searchesRemaining(1));
        $this->assertSame(6, SignalContactStore::searchesRemaining(2));
    }

    public function test_interleaved_reservations_never_exceed_the_budget(): void
    {
        $this->migrate();
        $a = SignalContactStore::reserveSearches(1, 4);    // job A reserved, still searching
        $b = SignalContactStore::reserveSearches(1, 4);    // job B starts before A settles
        $c = SignalContactStore::reserveSearches(1, 4);
        $this->assertSame(4, $a['granted']);
        $this->assertSame(2, $b['granted'], 'only what is left of the tenant allowance');
        $this->assertSame(0, $c['granted']);
        $this->assertSame(6, SignalContactStore::searchesToday(1));
        // the global cap is shared: tenant 2 may only take what the global cap still holds (10 - 6)
        $d = SignalContactStore::reserveSearches(2, 6);
        $this->assertSame(4, $d['granted']);
        $this->assertSame(0, SignalContactStore::reserveSearches(3, 1)['granted']);
    }

    public function test_settling_gives_back_what_was_not_spent(): void
    {
        $this->migrate();
        $a = SignalContactStore::reserveSearches(1, 5);
        SignalContactStore::settleSearches(1, $a, 2);      // 3 searches failed or were not needed
        $this->assertSame(2, SignalContactStore::searchesToday(1));
        $this->assertSame(2, SignalContactStore::searchesToday());
        SignalContactStore::settleSearches(1, $a, 0);      // over-release is clamped: the counter never goes below what remains
        $this->assertGreaterThanOrEqual(0, SignalContactStore::searchesToday(1));
    }

    public function test_the_day_rolls_over_in_the_signals_timezone(): void
    {
        $this->migrate();
        Carbon::setTestNow('2026-11-20 18:00:00');          // 23:30 in Kolkata (UTC+5:30)
        SignalContactStore::reserveSearches(1, 6);
        $this->assertSame(0, SignalContactStore::searchesRemaining(1));
        Carbon::setTestNow('2026-11-20 18:45:00');          // 00:15 on the 21st in Kolkata, still the 20th in UTC
        $this->assertSame(6, SignalContactStore::searchesRemaining(1), 'a new day began in the configured timezone');
        config(['signals.timezone' => 'UTC']);
        $this->assertSame(0, SignalContactStore::searchesRemaining(1), 'the same instant is still the 20th in UTC');
    }

    public function test_a_claim_is_exclusive_until_released_or_expired(): void
    {
        $this->migrate();
        $this->assertTrue(SignalContactStore::claimLookup(1, 50, 300));
        $this->assertFalse(SignalContactStore::claimLookup(1, 50, 300));
        $this->assertTrue(SignalContactStore::claimLookup(2, 50, 300), 'another tenant is independent');
        SignalContactStore::releaseLookup(1, 50);
        $this->assertTrue(SignalContactStore::claimLookup(1, 50, 300));
        Carbon::setTestNow('2026-11-20 10:10:00');
        $this->assertTrue(SignalContactStore::claimLookup(1, 50, 300), 'a dead worker\'s claim expires');
    }

    public function test_without_the_table_everything_falls_back_to_the_cache(): void
    {
        $this->assertFalse(Schema::hasTable('g2g_contact_research_state'));
        SignalContactStore::markSearched(1, 50, 'found');
        $this->assertSame('found', SignalContactStore::lastSearch(1, 50)['outcome']);
        $r = SignalContactStore::reserveSearches(1, 9);
        $this->assertSame(6, $r['granted']);
        $this->assertFalse($r['persisted']);
        $this->assertSame(0, SignalContactStore::searchesRemaining(1));
        SignalContactStore::settleSearches(1, $r, 1);
        $this->assertSame(1, SignalContactStore::searchesToday(1));
        $this->assertNull(SignalContactStore::claimLookup(1, 50), 'no table: the caller relies on its cache lock');
        Cache::flush();
        $this->assertNull(SignalContactStore::lastSearch(1, 50), 'cache-only behaviour is unchanged until the migration runs');
    }

    public function test_unlimited_budgets_still_grant_and_count(): void
    {
        $this->migrate();
        config(['signals_connectors.contact_research.daily_search_budget' => 0, 'signals_connectors.contact_research.tenant_daily_search_budget' => 0]);
        $this->assertSame(5, SignalContactStore::reserveSearches(1, 5)['granted']);
        $this->assertNull(SignalContactStore::searchesRemaining(1));
        $this->assertSame(5, SignalContactStore::searchesToday(1));
    }
}
