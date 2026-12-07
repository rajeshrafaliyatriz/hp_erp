<?php

namespace Tests\Feature;

use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Models\auth\tbluserModel;
use App\Support\QueueWorkerLauncher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The per-product signal count of the Product Portfolio: a signal counts for the product named by its own product_key; an older signal with no
 * product_key still counts through its business_fit; another product's signal never leaks in; an offer narrows the count; another organisation's
 * signals never count. In-memory sqlite, no external request.
 */
class ProductSignalCountsTest extends TestCase
{
    private const T1 = 1;
    private const T2 = 2;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-11-27 10:00:00');
        Cache::flush();
        config(['signals.legacy_product_icp' => true, 'signals.web_search.driver' => 'none']);
        QueueWorkerLauncher::fake(fn () => null);
        Queue::fake();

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
            '2026_09_30_200000_add_research_sources_and_signal_kind', '2026_09_30_220000_create_g2g_portfolio_and_partners_tables',
            '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_12_01_090000_add_product_key_to_signals_runs_and_sources', '2026_10_31_090000_add_research_run_configuration_scope', '2026_12_31_090000_add_source_identity_and_context_audit_to_company_opportunities', '2026_10_14_100000_create_g2g_icp_profiles_tables',
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_11_04_120000_create_g2g_data_connector_tables',
            '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync', '2026_12_10_100000_create_g2g_connector_provider_settings_tables',
            '2026_12_20_100000_add_sync_report_and_monitoring_columns', '2026_12_28_100000_create_g2g_signal_contacts_table',
            '2026_12_29_100000_create_g2g_ai_deliveries_table',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator'], ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee']]);
        ProductProfile::create([
            'sub_institute_id' => self::T1, 'product_name' => 'ScholarClone', 'description' => 'School ERP system', 'problems_solved' => 'Manual school operations',
            'features' => 'Fee collection', 'target_industries' => ['Education'], 'target_markets' => ['India'], 'keywords' => ['school erp'],
            'excluded' => [], 'research_enabled' => true, 'research_frequency' => 'daily', 'recency_days' => 30,
        ]);
    }


    protected function tearDown(): void
    {
        QueueWorkerLauncher::fake(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function h(int $tenant = self::T1): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => 1]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];
    }

    /** One stored signal. $key = its product_key (null = an older signal), $fit = the business_fit it was filed under. */
    private function signal(string $name, ?string $key, string $fit, ?string $offer = null, int $tenant = self::T1): void
    {
        $r = app(MarketImporter::class)->import($tenant, [[
            'buyer' => ['name' => $name, 'type' => 'school'], 'trigger_type' => 'vendor_search',
            'trigger_summary' => "{$name} invited school-ERP vendors to demonstrate for 2027-28.", 'what_happened' => 'A notice invites vendors.',
            'source_url' => 'https://' . strtolower(str_replace(' ', '', $name)) . '.example.com/n', 'event_date' => '2026-11-24', 'claim_level' => 'inference',
            'fetch_level' => 'search_snippet', 'business_fit' => $fit,
        ]], ['source_label' => 'x', 'context_assigned' => true, 'scope' => ['product_key' => $key, 'offer_id' => $offer, 'customer_model' => 'b2b', 'region_scope' => null]]);
        $this->assertSame(1, $r['accepted'], $name);
    }

    private function countFor(string $product, string $query = '', int $tenant = self::T1): int
    {
        return (int) $this->getJson('/api/portfolio/products/' . $product . $query, $this->h($tenant))->assertOk()->json('data.product.opportunities_count');
    }

    public function test_each_product_counts_its_own_signals_by_product_key(): void
    {
        $this->signal('Alpha School', 'scholarclone', 'scholar');
        $this->signal('Beta School', 'scholarclone', 'scholar');
        $this->signal('Gamma Board', 'g2g', 'g2g');

        $this->assertSame(2, $this->countFor('scholarclone'));
        $this->assertSame(1, $this->countFor('g2g'));
        $this->assertSame(0, $this->countFor('enterprise_brain'), 'a product with no signal counts zero');
    }

    public function test_a_signal_keyed_to_another_product_does_not_count_even_when_its_business_fit_matches(): void
    {
        // Filed under the scholar fit, but its own product_key says G2G: it belongs to G2G.
        $this->signal('Mismatch Co', 'g2g', 'scholar');
        $this->assertSame(0, $this->countFor('scholarclone'));
        $this->assertSame(1, $this->countFor('g2g'));
    }

    public function test_an_older_signal_with_no_product_key_still_counts_through_its_business_fit(): void
    {
        $this->signal('Older Co', null, 'scholar');
        $this->assertSame(1, $this->countFor('scholarclone'));
        $this->assertSame(0, $this->countFor('g2g'));
    }

    public function test_an_offer_narrows_the_count_to_that_offers_signals(): void
    {
        $this->signal('Offer A Co', 'scholarclone', 'scholar', 'offer-a');
        $this->signal('Offer B Co', 'scholarclone', 'scholar', 'offer-b');
        $this->assertSame(2, $this->countFor('scholarclone'));
        $this->assertSame(1, $this->countFor('scholarclone', '?offer_id=offer-a'));
        $this->assertSame(0, $this->countFor('scholarclone', '?offer_id=nope'));
    }

    public function test_another_organisations_signals_never_count(): void
    {
        $this->signal('Own Co', 'scholarclone', 'scholar');
        $this->signal('Other Org Co', 'scholarclone', 'scholar', null, self::T2);
        $this->assertSame(1, $this->countFor('scholarclone'));
    }
}
