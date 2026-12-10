<?php

namespace Tests\Feature;

use App\Domain\Signals\Icp\IcpProfile;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\OpportunityResearcher;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Products\ProductCatalog;
use App\Domain\Signals\Products\ProductNotConfigured;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A manual document or link sent WITHOUT a product is never read as ScholarClone's for an organisation that does not have ScholarClone.
 * Rule: an explicit product wins; else the organisation's single ready product; else an organisation that really has ScholarClone keeps the
 * earlier behaviour (stored unassigned = ScholarClone's); else it is refused ("product_required") and nothing is stored.
 * Runs on the in-memory sqlite database; no network.
 */
class IngestionDefaultProductTest extends TestCase
{
    private const SC_ONLY = 1;      // owns the built-ins, then only ScholarClone is kept
    private const OWNER = 2;        // owns all three built-ins (ScholarClone + Enterprise Brain + G2G)
    private const OWN_ONE = 11;     // not a built-in owner: one product of its own
    private const OWN_MANY = 12;    // not a built-in owner: two products of its own
    private const OWN_NONE = 13;    // not a built-in owner: no product at all
    private const OTHER_ONE = 14;   // not a built-in owner: a different single product

    private const TEXT = 'Podar World School announced a new campus in Vadodara and is hiring an ERP administrator ahead of admissions 2027.';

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
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_200000_add_research_sources_and_signal_kind', '2026_09_30_220000_create_g2g_portfolio_and_partners_tables',
            '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_12_01_090000_add_product_key_to_signals_runs_and_sources', '2026_10_14_100000_create_g2g_icp_profiles_tables',
            '2026_11_29_100000_add_date_provenance_to_g2g_research_sources', '2026_11_29_110000_add_modified_date_to_g2g_research_sources',
            '2026_10_13_100000_create_g2g_target_accounts_table', '2026_12_05_090000_create_g2g_signal_products_table',
            '2026_10_31_090000_add_research_run_configuration_scope', '2026_12_07_090000_add_scope_to_g2g_company_opportunities',
            '2026_10_27_200000_add_icp_config_to_g2g_product_offers_table',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        RoleKey::flushCache();
        Cache::flush();
        ProductCatalog::forgetCustom();
        Storage::fake('local');
        Queue::fake();
        config([
            'ai.provider.gemini.api_key' => 'test-key', 'signals.ai_attempts' => 1, 'signals.custom_products.generate' => true,
            'signals.icp.scholar_k12_tenants' => [self::SC_ONLY, self::OWNER],
            'product_isolation.builtin_owner_tenants' => [self::SC_ONLY, self::OWNER],
        ]);
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator']]);

        foreach ([self::SC_ONLY, self::OWNER] as $t) {
            ProductProfile::create([
                'sub_institute_id' => $t, 'product_name' => 'ScholarClone K-12 Bundle', 'description' => 'School ERP, LMS.', 'problems_solved' => 'Disconnected school systems',
                'features' => 'ERP, LMS', 'target_industries' => ['Education'], 'target_markets' => ['Gujarat'], 'keywords' => ['school erp'], 'excluded' => [],
                'research_enabled' => true, 'research_frequency' => 'daily', 'recency_days' => 30,
            ]);
        }
        // SC_ONLY keeps ScholarClone as its only product.
        $catalog = new ProductCatalog();
        $catalog->deleteProduct(self::SC_ONLY, null, 'enterprise_brain');
        $catalog->deleteProduct(self::SC_ONLY, null, 'g2g');
        $catalog->deleteProduct(self::SC_ONLY, null, 'fiber_valley');

        $this->ownProduct(self::OWN_ONE, 'payroll_cloud', 'Payroll Cloud');
        $this->ownProduct(self::OWN_MANY, 'payroll_cloud', 'Payroll Cloud');
        $this->ownProduct(self::OWN_MANY, 'hr_suite', 'HR Suite');
        $this->ownProduct(self::OTHER_ONE, 'crm_plus', 'CRM Plus');
    }

    private function ownProduct(int $tenant, string $key, string $label): void
    {
        (new ProductCatalog())->createCustom($tenant, null, $key, $label, ['status' => 'active']);
        ProductCatalog::forgetCustom();
        $line = ProductCatalog::definitionsFor($tenant)[$key]['icp_product_line'];
        $config = [
            'label' => $label, 'industry_label' => 'small manufacturers', 'buyer_types' => ['manufacturer'], 'regions' => ['Gujarat'],
            'parts' => ['core' => 'the core of ' . $label],
            'must_have' => [], 'disqualifiers' => [['label' => 'trader', 'phrases' => ['trading company']]],
            'triggers' => ['new_plant' => ['source' => 'news', 'part' => 'core', 'decay' => 90, 'pain' => 'a new plant needs it', 'phrases' => ['new plant']]],
            'queries' => [['id' => $key . '-q', 'source' => 'news', 'topic' => 'news', 'days' => 45, 'q' => 'manufacturer announces new plant Gujarat']],
            'per_run' => ['catalogue' => 1, 'accounts' => 0], 'account_query' => '"{name}" {city} new plant', 'account_days' => 30, 'account_recheck_days' => 7,
        ];
        IcpProfile::create(['sub_institute_id' => $tenant, 'key' => $line . '_icp', 'name' => $label, 'product_line' => $line,
            'status' => 'active', 'is_default' => true, 'version' => 1, 'created_by' => 1, 'config' => $config]);
        ProductCatalog::forgetCustom();
    }

    private function h(int $tenant): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => 1]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function upload(int $tenant, array $extra = [], string $text = self::TEXT)
    {
        return $this->post('/api/signals/ingestion/upload', ['file' => UploadedFile::fake()->createWithContent('n' . uniqid() . '.txt', $text)] + $extra, $this->h($tenant));
    }

    private function legacySource(int $tenant, ?string $product = null): IngestionSource
    {
        return IngestionSource::create(['sub_institute_id' => $tenant, 'type' => 'file', 'name' => 'old.txt', 'status' => 'ready',
            'segments' => json_encode([['text' => self::TEXT]]), 'product_key' => $product]);
    }

    private function resolvedKey(IngestionSource $source): ?string
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['opportunities' => []])]]], 'finishReason' => 'STOP']]], 200)]);
        $r = app(OpportunityResearcher::class);
        try {
            $r->leadsFromSources([$source]);
        } catch (ProductNotConfigured $e) {
            return 'refused';
        } catch (\Throwable) {
            // later stages are irrelevant here: only the product chosen matters
        }
        $p = new \ReflectionProperty($r, 'ctx');
        $p->setAccessible(true);

        return $p->getValue($r)?->key;
    }

    // ── 1. ScholarClone only ─────────────────────────────────────────────────

    public function test_a_tenant_with_only_scholarclone_gets_scholarclone_when_no_product_is_sent(): void
    {
        $this->assertSame(['scholarclone'], array_keys(ProductCatalog::definitionsFor(self::SC_ONLY)));
        $res = $this->upload(self::SC_ONLY)->assertStatus(201);

        $this->assertSame('scholarclone', IngestionSource::sole()->product_key);
        $res->assertJsonPath('analysis_started', true);
    }

    // ── 2. a tenant without ScholarClone ─────────────────────────────────────

    public function test_a_tenant_with_one_product_of_its_own_gets_that_product_never_scholarclone(): void
    {
        $this->assertNull(ProductCatalog::legacyProductFor(self::OWN_ONE));
        $res = $this->upload(self::OWN_ONE)->assertStatus(201);

        $this->assertSame('payroll_cloud', IngestionSource::sole()->product_key);
        $res->assertJsonPath('analysis_started', true);
    }

    public function test_a_link_without_a_product_follows_the_same_rule(): void
    {
        $this->postJson('/api/signals/ingestion/url', ['url' => 'https://93.184.216.34/page'], $this->h(self::OWN_MANY))
            ->assertStatus(422)->assertJsonPath('code', 'product_required');
        $this->assertSame(0, IngestionSource::count());
    }

    // ── 3. several products / none ───────────────────────────────────────────

    public function test_a_tenant_with_several_products_and_no_scholarclone_is_asked_to_choose_and_nothing_is_stored(): void
    {
        $this->upload(self::OWN_MANY)->assertStatus(422)->assertJsonPath('code', 'product_required');
        $this->assertSame(0, IngestionSource::count());
        $this->assertSame(0, DB::table('g2g_ingestion_analyses')->count());
    }

    public function test_a_tenant_with_no_product_at_all_is_asked_to_choose(): void
    {
        $this->upload(self::OWN_NONE)->assertStatus(422)->assertJsonPath('code', 'product_required');
        $this->assertSame(0, IngestionSource::count());
    }

    public function test_a_legacy_unassigned_document_of_a_multi_product_tenant_is_not_analysed_or_assigned(): void
    {
        $s = $this->legacySource(self::OWN_MANY);
        $this->postJson('/api/signals/ingestion/sources/' . $s->id . '/analyze', [], $this->h(self::OWN_MANY))
            ->assertStatus(422)->assertJsonPath('code', 'product_required');
        $this->assertNull($s->fresh()->product_key);
        $this->assertSame(0, DB::table('g2g_ingestion_analyses')->count());
    }

    public function test_a_tenant_that_has_scholarclone_among_several_products_keeps_the_earlier_unassigned_behaviour(): void
    {
        $this->assertGreaterThan(1, count(ProductCatalog::definitionsFor(self::OWNER)));
        $this->upload(self::OWNER)->assertStatus(201);
        $this->assertNull(IngestionSource::sole()->product_key, 'stored unassigned, as before (legacy ScholarClone reading, only because this tenant has it)');
    }

    // ── 4. explicit product wins ─────────────────────────────────────────────

    public function test_an_explicit_product_always_wins(): void
    {
        $this->upload(self::OWN_MANY, ['product' => 'hr_suite'])->assertStatus(201);
        $this->assertSame('hr_suite', IngestionSource::sole()->product_key);

        $this->upload(self::OWN_ONE, ['product' => 'scholarclone'])->assertStatus(422)->assertJsonPath('code', 'unknown_product');
        $this->upload(self::OWNER, ['product' => 'g2g'])->assertStatus(201);
        $this->assertSame(1, IngestionSource::where('product_key', 'g2g')->count());
    }

    // ── 5. tenant isolation ──────────────────────────────────────────────────

    public function test_one_tenants_product_is_never_given_to_another_tenants_upload(): void
    {
        $this->upload(self::OWN_ONE)->assertStatus(201);
        $this->upload(self::OTHER_ONE)->assertStatus(201);

        $this->assertSame('payroll_cloud', IngestionSource::where('sub_institute_id', self::OWN_ONE)->sole()->product_key);
        $this->assertSame('crm_plus', IngestionSource::where('sub_institute_id', self::OTHER_ONE)->sole()->product_key);
        $this->upload(self::OWN_ONE, ['product' => 'crm_plus'])->assertStatus(422)->assertJsonPath('code', 'unknown_product');
    }

    // ── 6. leadsFromSources scope ────────────────────────────────────────────

    public function test_analysis_scope_for_an_unassigned_document_is_never_scholarclone_for_a_tenant_without_it(): void
    {
        $this->assertSame('payroll_cloud', $this->resolvedKey($this->legacySource(self::OWN_ONE)));
        $this->assertSame('refused', $this->resolvedKey($this->legacySource(self::OWN_MANY)));
        $this->assertSame('refused', $this->resolvedKey($this->legacySource(self::OWN_NONE)));
        $this->assertSame('crm_plus', $this->resolvedKey($this->legacySource(self::OTHER_ONE)));
    }

    public function test_analysis_scope_for_an_unassigned_document_of_a_scholarclone_tenant_stays_scholarclone(): void
    {
        $this->assertSame('scholarclone', $this->resolvedKey($this->legacySource(self::SC_ONLY)));
        $this->assertSame('scholarclone', $this->resolvedKey($this->legacySource(self::OWNER)));
        $this->assertSame('enterprise_brain', $this->resolvedKey($this->legacySource(self::OWNER, 'enterprise_brain')));
    }
}
