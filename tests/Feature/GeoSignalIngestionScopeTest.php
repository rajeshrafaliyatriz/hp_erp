<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * An uploaded document may carry the same optional place scope a Generate Signals request does (GEO-CONTRACT part 7, item 3): it is checked the same way, stored on the source, and
 * nothing sent stores nothing. A scope narrows what a document may give; it is never a signal's place (that is what each signal's own text states - GeoSignalExtractionTest).
 */
class GeoSignalIngestionScopeTest extends TestCase
{
    private const T = 1;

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
            '2026_10_13_100000_create_g2g_target_accounts_table', '2026_10_31_090000_add_research_run_configuration_scope', '2026_12_07_090000_add_scope_to_g2g_company_opportunities',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        RoleKey::flushCache();
        Cache::flush();
        Storage::fake('local');
        Queue::fake();
        config(['ai.provider.gemini.api_key' => 'test-key', 'signals.ai_attempts' => 1, 'signals.icp.scholar_k12_tenants' => [self::T]]);
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator']]);
        ProductProfile::create([
            'sub_institute_id' => self::T, 'product_name' => 'ScholarClone K-12 Bundle', 'description' => 'School ERP, LMS.', 'problems_solved' => 'Disconnected school systems',
            'features' => 'ERP, LMS', 'target_industries' => ['Education'], 'target_markets' => ['Gujarat'], 'keywords' => ['school erp'], 'excluded' => [],
            'research_enabled' => true, 'research_frequency' => 'daily', 'recency_days' => 30,
        ]);
    }

    private function upload(array $extra = [])
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => self::T, 'user_profile_id' => 1]);
        $h = ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];

        return $this->post('/api/signals/ingestion/upload', ['file' => UploadedFile::fake()->createWithContent('n' . uniqid() . '.txt', self::TEXT . ' Reference ' . uniqid()), 'product' => 'scholarclone'] + $extra, $h);
    }

    private function withColumn(): void
    {
        Schema::table('g2g_ingestion_sources', fn ($t) => $t->longText('region_scope')->nullable());
    }

    public function test_a_document_can_carry_a_place_scope_and_it_is_checked_like_a_runs(): void
    {
        $this->withColumn();

        $asText = $this->upload(['regions' => json_encode([['country' => 'India', 'state' => 'Gujarat', 'city' => 'Surat']])])->assertStatus(201);
        $this->assertSame([['country' => 'India', 'state' => 'Gujarat', 'city' => 'Surat']], IngestionSource::find($asText->json('data.id'))->region_scope);

        $none = $this->upload()->assertStatus(201);
        $this->assertNull(IngestionSource::find($none->json('data.id'))->region_scope, 'nothing sent stores nothing');

        $all = $this->upload(['regions' => 'all'])->assertStatus(201);
        $this->assertNull(IngestionSource::find($all->json('data.id'))->region_scope, 'All Regions stores nothing');

        $bad = $this->upload(['regions' => json_encode([['country' => 'India', 'state' => 'Gujarat', 'city' => 'Pune'], ['country' => '<b>']])]);
        $bad->assertStatus(422)->assertJsonPath('code', 'invalid_region');
        $this->assertSame(3, IngestionSource::count(), 'a refused scope stores no document (the three accepted ones are there)');
    }

    public function test_a_host_without_the_column_stores_the_document_as_before(): void
    {
        $this->assertFalse(Schema::hasColumn('g2g_ingestion_sources', 'region_scope'));

        $res = $this->upload(['regions' => json_encode([['country' => 'India', 'state' => 'Gujarat']])])->assertStatus(201);

        $this->assertNotNull(IngestionSource::find($res->json('data.id')), 'the document is stored, the scope is not (there is nowhere to keep it yet)');
    }
}
