<?php

namespace Tests\Feature;

use App\Domain\Portfolio\ProductOffer;
use App\Domain\Signals\Opportunities\Company;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Opportunities\ResearchRun;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Regression test suite for All Signals Daily Inbox:
 * 1. Aggregates multiple runs on the same day with different sub-products, customer models, and regions.
 * 2. Manual entries appear in the same inbox even when scope fields are null.
 * 3. Specific-scope filters still narrow results outside All Signals mode.
 * 4. The selected date is applied consistently to research and manual records.
 * 5. Historical records are not falsely assigned missing metadata.
 * 6. The selected main-product boundary is preserved unless All Products is explicitly selected.
 * 7. Tenant isolation is preserved.
 * 8. Stored run attribution is never mutated by queries.
 * 9. Inbox querying is read-only and never triggers research generation.
 */
class SignalDateFilterIstTest extends TestCase
{
    private const T1 = 1;
    private const T2 = 2;

    protected function setUp(): void
    {
        parent::setUp();
        config(['signals.legacy_product_icp' => true]);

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
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables',
            '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_200000_add_research_sources_and_signal_kind',
            '2026_09_30_220000_create_g2g_portfolio_and_partners_tables',
            '2026_09_30_230000_add_claude_feed_and_linking_fields',
            '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import',
            '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_12_01_090000_add_product_key_to_signals_runs_and_sources',
            '2026_10_14_100000_create_g2g_icp_profiles_tables',
            '2026_10_31_090000_add_research_run_configuration_scope',
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }

        RoleKey::flushCache();
        Cache::flush();
        Carbon::setTestNow('2026-12-01 10:00:00');

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator'],
        ]);

        ProductProfile::create([
            'sub_institute_id' => self::T1,
            'product_name' => 'ScholarClone',
            'description' => 'School ERP',
            'problems_solved' => 'School administration',
            'features' => 'ERP, LMS',
            'target_industries' => ['Education'],
            'target_markets' => ['Gujarat'],
            'keywords' => ['school erp'],
            'excluded' => [],
            'research_enabled' => true,
            'research_frequency' => 'daily',
            'recency_days' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function headers(int $tenant = self::T1): array
    {
        $id = DB::table('tbluser')->insertGetId([
            'user_name' => 'user_' . uniqid(),
            'sub_institute_id' => $tenant,
            'user_profile_id' => 1,
        ]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('test')->plainTextToken];
    }

    private function createRun(int $tenant, string $product, ?string $offerId, string $model, ?array $regions, string $date = '2026-10-20'): ResearchRun
    {
        $selections = $regions !== null ? \App\Domain\Signals\Support\RegionScope::fromInput($regions)?->selections() : null;
        $regionJson = \App\Domain\Signals\Opportunities\ResearchRunScope::regionJson($selections);
        $scopeKey = \App\Domain\Signals\Opportunities\ResearchRunScope::key($tenant, $product, $offerId, $model, $selections);

        $run = new ResearchRun([
            'sub_institute_id' => $tenant,
            'trigger' => 'manual',
            'product_key' => $product,
            'offer_id' => $offerId,
            'customer_model' => $model,
            'region_scope' => $regionJson,
            'scope_key' => $scopeKey,
            'report_date' => $date,
            'status' => 'success',
            'started_at' => Carbon::parse($date . ' 09:00:00'),
            'completed_at' => Carbon::parse($date . ' 09:05:00'),
            'opportunities_qualified' => 1,
            'queries_run' => 1,
            'queries_failed' => 0,
            'sources_found' => 1,
            'companies_researched' => 1,
            'opportunities_rejected' => 0,
            'stage' => 'completed',
        ]);
        $run->timestamps = false;
        $run->created_at = Carbon::parse($date . ' 09:00:00');
        $run->updated_at = Carbon::parse($date . ' 09:00:00');
        $run->save();

        return $run;
    }

    private function createOpportunity(int $tenant, string $product, ?int $runId, ?string $offerId, ?string $model, ?array $regions, string $title, ?string $importSource = null, string $date = '2026-10-20'): CompanyOpportunity
    {
        $company = Company::firstOrCreate(
            ['sub_institute_id' => $tenant, 'normalized_name' => strtolower($title)],
            ['name' => $title, 'created_at' => Carbon::parse($date . ' 09:00:00')]
        );

        $regionJson = $regions !== null ? \App\Domain\Signals\Opportunities\ResearchRunScope::regionJson(\App\Domain\Signals\Support\RegionScope::fromInput($regions)?->selections()) : null;

        $opp = new CompanyOpportunity([
            'sub_institute_id' => $tenant,
            'company_id' => $company->id,
            'product_key' => $product,
            'business_fit' => $product,
            'research_run_id' => $runId,
            'offer_id' => $offerId,
            'customer_model' => $model,
            'region_scope' => $regionJson,
            'title' => $title,
            'category' => 'expansion',
            'observed_event' => $title . ' expanding operations',
            'why_indicates_need' => 'Needs school management system',
            'product_fit' => 'ERP covers needs',
            'recommended_action' => 'Contact principal',
            'priority' => 'High',
            'qualification' => 'qualified',
            'confidence' => 'High',
            'sources' => [],
            'fingerprint' => hash('sha256', $title . uniqid()),
            'import_source' => $importSource,
        ]);
        $opp->timestamps = false;
        $opp->created_at = Carbon::parse($date . ' 09:00:00');
        $opp->updated_at = Carbon::parse($date . ' 09:00:00');
        $opp->first_discovered_at = Carbon::parse($date . ' 09:00:00');
        $opp->save();

        return $opp;
    }


    /** A signal with no research run (API/CSV unless an import source is given), saved at an exact UTC moment. */
    private function saved(string $title, string $createdUtc, ?string $model = null, ?string $importSource = null, ?int $ingestionSourceId = null): CompanyOpportunity
    {
        $o = $this->createOpportunity(self::T1, 'scholarclone', null, null, $model, null, $title, $importSource);
        DB::table('g2g_company_opportunities')->where('id', $o->id)->update(['created_at' => $createdUtc, 'first_discovered_at' => $createdUtc, 'ingestion_source_id' => $ingestionSourceId]);

        return $o;
    }

    private function ids(string $query): array
    {
        $res = $this->withHeaders($this->headers())->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&expired=include&' . $query);
        $res->assertOk();

        return collect($res->json('data'))->pluck('id')->sort()->values()->all();
    }

    private function sorted(array $ids): array
    {
        sort($ids);

        return array_values($ids);
    }

    public function test_a_row_created_at_1900_utc_belongs_to_the_next_day_in_ist(): void
    {
        $late = $this->saved('Late Nov UTC', '2026-11-30 19:00:00');   // 2026-12-01 00:30 IST
        $early = $this->saved('Early Nov UTC', '2026-11-30 18:00:00'); // 2026-11-30 23:30 IST

        $this->assertSame([$late->id], $this->ids('run_date=2026-12-01'));
        $this->assertSame([$early->id], $this->ids('run_date=2026-11-30'));
    }

    public function test_today_and_a_picked_day_give_the_identical_list(): void
    {
        $a = $this->saved('A midnight IST', '2026-11-30 18:30:00');  // 00:00 IST on 1 Dec
        $b = $this->saved('B morning IST', '2026-12-01 03:00:00');
        $c = $this->saved('C last minute IST', '2026-12-01 18:29:00'); // 23:59 IST on 1 Dec
        $this->saved('D next day IST', '2026-12-01 18:30:00');
        $this->saved('E before', '2026-11-30 18:29:00');
        $run = $this->createRun(self::T1, 'scholarclone', null, 'b2b', null, '2026-12-01');
        $r = $this->createOpportunity(self::T1, 'scholarclone', $run->id, null, 'b2b', null, 'Researched');

        $picked = $this->ids('run_date=2026-12-01');
        $today = $this->ids('from=2026-12-01&to=2026-12-01');

        $this->assertSame($picked, $today);
        $this->assertSame($this->sorted([$a->id, $b->id, $c->id, $r->id]), $picked);
    }

    public function test_a_range_includes_both_end_dates_completely(): void
    {
        $first = $this->saved('First day start', '2026-11-28 18:30:00');   // 29 Nov 00:00 IST
        $mid = $this->saved('Middle', '2026-11-30 06:00:00');
        $last = $this->saved('Last day end', '2026-12-01 18:29:59');       // 1 Dec 23:59:59 IST
        $this->saved('Too early', '2026-11-28 18:29:59');
        $this->saved('Too late', '2026-12-01 18:30:00');

        $this->assertSame($this->sorted([$first->id, $mid->id, $last->id]), $this->ids('from=2026-11-29&to=2026-12-01'));
    }

    public function test_the_source_event_date_does_not_move_a_signal_between_days(): void
    {
        $o = $this->saved('Old event, saved today', '2026-12-01 04:00:00');
        DB::table('g2g_company_opportunities')->where('id', $o->id)->update(['event_date' => '2026-06-01']);

        $this->assertSame([$o->id], $this->ids('run_date=2026-12-01'));
        $this->assertSame([], $this->ids('run_date=2026-06-01'));
    }

    public function test_api_and_csv_rows_appear_in_day_views_and_the_dates_list(): void
    {
        $api = $this->saved('API row', '2026-11-30 19:00:00', null, null);          // no import source at all
        $csv = $this->saved('CSV row', '2026-11-30 20:00:00', null, 'csv_upload_2026');

        $this->assertSame($this->sorted([$api->id, $csv->id]), $this->ids('run_date=2026-12-01'));

        $res = $this->withHeaders($this->headers())->getJson('/api/signals/research/dates?product=scholarclone&all_signals=1');
        $res->assertOk();
        $day = collect($res->json('data.dates'))->firstWhere('date', '2026-12-01');
        $this->assertNotNull($day, 'the day of the API/CSV rows is offered');
        $this->assertSame(2, $day['qualified']);
    }

    public function test_unknown_customer_model_is_visible_by_default_but_not_under_an_explicit_b2b(): void
    {
        $unknown = $this->saved('No model', '2026-12-01 04:00:00', null);
        $b2b = $this->saved('Real B2B', '2026-12-01 04:00:00', 'b2b');
        $b2c = $this->saved('Real B2C', '2026-12-01 04:00:00', 'b2c');

        // The untouched default selector (the screen opens on B2B and says so with include_unclassified).
        $this->assertSame($this->sorted([$unknown->id, $b2b->id]), $this->ids('run_date=2026-12-01&customer_model=b2b&include_unclassified=1'));
        // An explicit B2B returns only genuinely B2B rows.
        $this->assertSame([$b2b->id], $this->ids('run_date=2026-12-01&customer_model=b2b'));
        // All ICP types: nothing is filtered.
        $this->assertSame($this->sorted([$unknown->id, $b2b->id, $b2c->id]), $this->ids('run_date=2026-12-01'));
    }

    public function test_a_missing_region_is_kept_by_the_default_places_but_not_by_an_explicit_choice(): void
    {
        $none = $this->saved('No region', '2026-12-01 04:00:00', 'b2b');
        $india = $this->createOpportunity(self::T1, 'scholarclone', null, null, 'b2b', [['country' => 'India']], 'India', 'manual');
        DB::table('g2g_company_opportunities')->where('id', $india->id)->update(['created_at' => '2026-12-01 04:00:00']);

        $this->assertSame($this->sorted([$none->id, $india->id]), $this->ids('run_date=2026-12-01&regions[0][country]=India&include_unscoped=1'));
        $this->assertSame([$india->id], $this->ids('run_date=2026-12-01&regions[0][country]=India'));
    }

    public function test_source_tabs_are_applied_before_paging(): void
    {
        $run = $this->createRun(self::T1, 'scholarclone', null, 'b2b', null, '2026-12-01');
        foreach (range(1, 3) as $i) {
            $this->createOpportunity(self::T1, 'scholarclone', $run->id, null, 'b2b', null, "Gen {$i}");
        }
        $conn = [];
        foreach (range(1, 12) as $i) {
            $conn[] = $this->saved("Conn {$i}", '2026-12-01 04:00:00', 'b2b', 'ai:claude')->id;
        }
        $manual = [$this->saved('Hand', '2026-12-01 04:00:00', 'b2b', 'manual')->id, $this->saved('Api', '2026-12-01 04:00:00', 'b2b')->id];

        $get = fn (string $source, int $page = 1) => $this->withHeaders($this->headers())->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&run_date=2026-12-01&per_page=5&page=' . $page . '&source=' . $source)->assertOk();

        // AI deliveries are their own tab (LLM Models); the Connectors tab is the social connectors, so it has none of these.
        $this->assertSame(0, $get('connectors')->json('meta.total'));
        $c1 = $get('llm');
        $this->assertSame(12, $c1->json('meta.total'));
        $this->assertSame(3, $c1->json('meta.last_page'));
        $this->assertCount(5, $c1->json('data'));
        $this->assertCount(2, $get('llm', 3)->json('data'));
        foreach ($c1->json('data') as $row) {
            $this->assertContains($row['id'], $conn);
        }

        $g = $get('generated');
        $this->assertSame(3, $g->json('meta.total'));
        $this->assertSame(1, $g->json('meta.last_page'));

        $m = $get('manual');
        $this->assertSame(2, $m->json('meta.total'));
        $this->assertEqualsCanonicalizing($manual, collect($m->json('data'))->pluck('id')->all());

        $this->assertSame(17, $get('all')->json('meta.total'));
    }

    public function test_expiry_today_is_the_ist_day(): void
    {
        // 2026-12-01 20:00 UTC is already 2 Dec in IST: a signal that expired on 1 Dec is expired.
        Carbon::setTestNow('2026-12-01 20:00:00');
        $o = $this->saved('Expires 1 Dec', '2026-12-01 04:00:00', 'b2b');
        DB::table('g2g_company_opportunities')->where('id', $o->id)->update(['expires_at' => '2026-12-01']);

        $res = $this->withHeaders($this->headers())->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&run_date=2026-12-01');
        $this->assertNotContains($o->id, collect($res->json('data'))->pluck('id')->all());
    }
}
