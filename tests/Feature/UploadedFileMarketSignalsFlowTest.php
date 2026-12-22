<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\IngestionAnalysis;
use App\Domain\Signals\Ingestion\IngestionFinding;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Models\auth\tbluserModel;
use App\Support\QueueWorkerLauncher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * End-to-end verification of:
 *   File Upload -> Ingestion Analysis -> OpportunityResearcher -> QualificationGate -> MarketImporter
 *   -> g2g_company_opportunities -> GET /api/signals/opportunities & /api/signals/research/dates.
 *
 * Uses realistic runtime config (legacy_product_icp = false, database/sync execution of queued job, mocked Gemini).
 */
class UploadedFileMarketSignalsFlowTest extends TestCase
{
    private const T1 = 1;

    private const DOC_TEXT = 'Bright Future Public School in Ahmedabad announced a new campus wing and invited proposals for a school ERP and fee management system to replace manual spreadsheets.';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-03 10:00:00');
        Cache::flush();
        Storage::fake('local');
        QueueWorkerLauncher::fake(fn () => null);
        config([
            'queue.default' => 'sync',
            'signals.legacy_product_icp' => false,
            'signals.discovery.screen_off_topic' => false,
            'signals.ingestion.related_news' => false,
            'ai.provider.gemini.api_key' => 'test-key',
            'signals.ai_attempts' => 1,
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
            '2026_12_31_090000_add_source_identity_and_context_audit_to_company_opportunities',
            '2026_11_04_120000_create_g2g_data_connector_tables',
            '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }

        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator']]);
        ProductProfile::create([
            'sub_institute_id' => self::T1,
            'product_name' => 'ScholarClone',
            'description' => 'School ERP platform',
            'problems_solved' => 'Manual fee and student record tracking',
            'features' => 'Fee management and student records',
            'target_industries' => ['K-12 Schools'],
            'target_markets' => ['India'],
            'keywords' => ['school erp'],
            'excluded' => ['Coaching centres'],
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

    private function headers(): array
    {
        $id = DB::table('tbluser')->insertGetId([
            'user_name' => 'u_' . uniqid(),
            'sub_institute_id' => self::T1,
            'user_profile_id' => 1,
        ]);

        return [
            'Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    private function fakeAiForUpload(string $part = 'scholarclone', array $extraFindings = []): void
    {
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);

        $opp = [
            'company_name' => 'Bright Future Public School',
            'website' => null,
            'industry' => 'Education',
            'location' => 'Ahmedabad, Gujarat',
            'buyer_type' => 'Private School',
            'context' => null,
            'trigger_type' => 'rfp',
            'intent_indicators' => [
                ['indicator' => 'demo_or_proposal_request', 'quote' => 'invited proposals for a school ERP and fee management system'],
            ],
            'needs_statement' => 'Bright Future Public School needs a school ERP for its new campus.',
            'closing_date' => null,
            'what_happened' => 'Bright Future Public School in Ahmedabad is opening a new wing. It invited proposals for school ERP software.',
            'trigger_summary' => 'Invited proposals for a school ERP and fee management system.',
            'likely_problem' => 'Manual spreadsheets slow down fee tracking across the new wing. ScholarClone fits that requirement directly.',
            'what_we_could_sell' => 'ScholarClone school ERP and fee management module for the Ahmedabad campus',
            'product_part' => $part,
            'fit_reason' => 'The school explicitly invited proposals for a school ERP and fee management system.',
            'unverified' => ['Exact budget has not been disclosed'],
            'entry_point' => 'pilot',
            'entry_point_reason' => null,
            'soft_marketing_angle' => 'Reach out to the school administrator to offer a short product walkthrough this week.',
            'likely_stakeholder' => null,
            'inference_reasoning' => null,
            'event_date' => '2026-12-01',
            'source_ids' => ['S1'],
            'evidence_quote' => 'Bright Future Public School in Ahmedabad announced a new campus wing and invited proposals for a school ERP and fee management system',
        ];

        $findings = array_merge([[
            'kind' => 'insight',
            'title' => 'School expanding campus operations',
            'detail' => 'General background note extracted from the uploaded document.',
            'business_impact' => 'Informational context only.',
            'suggested_action' => 'Keep in document review.',
            'priority' => 'Low',
            'confidence' => 'Medium',
            'evidence' => [['ref' => 'Section 1', 'quote' => 'new campus wing and invited proposals']],
        ]], $extraFindings);

        Http::fake(function ($request) use ($opp, $findings) {
            $isFindings = str_contains((string) $request->body(), 'extract signals relevant to the business');
            $text = json_encode($isFindings
                ? ['summary' => 'Campus expansion and ERP proposal note.', 'entities' => [], 'findings' => $findings]
                : ['opportunities' => [$opp]]);

            return Http::response([
                'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
            ], 200);
        });
    }

    public function test_uploaded_file_unassigned_and_assigned_flow_to_market_signals(): void
    {
        $h = $this->headers();
        $this->fakeAiForUpload('scholarclone');

        // 1. Default Ingestion Engine upload (customer_model omitted -> Unassigned)
        $uploadRes = $this->post('/api/signals/ingestion/upload', [
            'file' => UploadedFile::fake()->createWithContent('campus-erp.txt', self::DOC_TEXT),
            'product' => 'scholarclone',
        ], $h)->assertStatus(201);

        $source = IngestionSource::sole();
        $analysis = IngestionAnalysis::sole();
        $this->assertSame('success', $analysis->status);
        $this->assertSame(1, IngestionFinding::count());
        $this->assertSame(1, CompanyOpportunity::count());

        $opp = CompanyOpportunity::sole();
        $this->assertSame($source->id, (int) $opp->ingestion_source_id);
        $this->assertSame('ingestion', $opp->source_type);
        $this->assertSame('document', $opp->source_provider);
        $this->assertNull($opp->customer_model);
        $this->assertNull($opp->region_scope);

        // 2. Market Signals -> All Sources (with saved custom region like India / Gujarat and NO include_unscoped)
        $allSourcesWithRegion = $this->getJson(
            '/api/signals/opportunities?product=scholarclone&scope_filter=1&source=all&customer_model=b2b&include_unclassified=1&regions[0][country]=India&regions[0][state]=Gujarat',
            $h
        )->assertOk();
        $this->assertCount(1, $allSourcesWithRegion->json('data'), 'Uploaded file signal must appear in All Sources even when a region filter is saved');
        $this->assertSame('Ingestion · Document', $allSourcesWithRegion->json('data.0.source_label'));

        // 3. Market Signals -> Website / Documents (with saved custom region)
        $webDocs = $this->getJson(
            '/api/signals/opportunities?product=scholarclone&scope_filter=1&source=ingestion&customer_model=b2b&include_unclassified=1&regions[0][country]=India&regions[0][state]=Gujarat',
            $h
        )->assertOk();
        $this->assertCount(1, $webDocs->json('data'), 'Uploaded file signal must appear under Website / Documents');
        $this->assertSame('Ingestion · Document', $webDocs->json('data.0.source_label'));

        // 4. Market Signals -> Unassigned filter
        $unassigned = $this->getJson(
            '/api/signals/opportunities?product=scholarclone&scope_filter=1&source=all&context=unassigned&customer_model=b2b&regions[0][country]=India&regions[0][state]=Gujarat',
            $h
        )->assertOk();
        $this->assertCount(1, $unassigned->json('data'), 'Unassigned signal must appear under Unassigned');

        // 5. Run dates must include today's ingested signal date even when scoped
        $dates = $this->getJson(
            '/api/signals/research/dates?product=scholarclone&customer_model=b2b&regions[0][country]=India',
            $h
        )->assertOk();
        $this->assertNotNull(collect($dates->json('data.dates'))->firstWhere('date', '2026-12-03'));

        // 6. Clicking Today (run_date=2026-12-03) returns the uploaded-file signal
        $today = $this->getJson(
            '/api/signals/opportunities?product=scholarclone&scope_filter=1&source=ingestion&run_date=2026-12-03&customer_model=b2b&include_unclassified=1&regions[0][country]=India&regions[0][state]=Gujarat',
            $h
        )->assertOk();
        $this->assertCount(1, $today->json('data'));

        // 7. Raw findings stay in Ingestion Engine source detail; only qualified opportunities appear in Market Signals
        $sourceDetail = $this->getJson("/api/signals/ingestion/sources/{$source->id}", $h)->assertOk();
        $this->assertCount(1, $sourceDetail->json('data.findings'));
        $this->assertCount(1, $sourceDetail->json('data.linked_opportunities'));
        $this->assertSame('School expanding campus operations', $sourceDetail->json('data.findings.0.title'));
    }

    public function test_assigned_file_upload_and_explicitly_regioned_ingestion_respect_filters(): void
    {
        $h = $this->headers();
        $this->fakeAiForUpload('scholarclone');

        // Assigned B2B file upload (no region picker in Ingestion Engine -> region_scope is null)
        $this->post('/api/signals/ingestion/upload', [
            'file' => UploadedFile::fake()->createWithContent('b2b-campus.txt', self::DOC_TEXT),
            'product' => 'scholarclone',
            'customer_model' => 'b2b',
        ], $h)->assertStatus(201)->assertJsonPath('context.status', 'assigned');

        $opp = CompanyOpportunity::sole();
        $this->assertSame('b2b', $opp->customer_model);
        $this->assertNull($opp->region_scope);

        // Visible in All Sources and Website / Documents even when Region selector has a specific state
        $this->assertCount(1, $this->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&source=all&customer_model=b2b&regions[0][country]=India&regions[0][state]=Gujarat', $h)->assertOk()->json('data'));
        $this->assertCount(1, $this->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&source=ingestion&customer_model=b2b&regions[0][country]=India&regions[0][state]=Gujarat', $h)->assertOk()->json('data'));
        // Not listed under Unassigned once assigned to B2B
        $this->assertCount(0, $this->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&context=unassigned', $h)->assertOk()->json('data'));

        // Explicit region_scope on an ingestion record IS still strictly filtered by Region
        DB::table('g2g_company_opportunities')->where('id', $opp->id)->update(['region_scope' => '[{"country":"India","state":"Maharashtra","city":null}]']);
        $this->assertCount(0, $this->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&source=ingestion&customer_model=b2b&regions[0][country]=India&regions[0][state]=Gujarat', $h)->assertOk()->json('data'));
        $this->assertCount(1, $this->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&source=ingestion&customer_model=b2b&regions[0][country]=India&regions[0][state]=Maharashtra', $h)->assertOk()->json('data'));
    }

    public function test_uploaded_file_signals_still_appear_before_source_identity_migration(): void
    {
        $m = require base_path('database/migrations/2026_12_31_090000_add_source_identity_and_context_audit_to_company_opportunities.php');
        $m->down();

        $h = $this->headers();
        $this->fakeAiForUpload('scholarclone');

        $this->post('/api/signals/ingestion/upload', [
            'file' => UploadedFile::fake()->createWithContent('legacy-db.txt', self::DOC_TEXT),
            'product' => 'scholarclone',
        ], $h)->assertStatus(201);

        $all = $this->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&source=all&customer_model=b2b&include_unclassified=1&regions[0][country]=India&regions[0][state]=Gujarat', $h)->assertOk();
        $this->assertCount(1, $all->json('data'));
        $this->assertSame('Ingestion · Document', $all->json('data.0.source_label'));

        $webDocs = $this->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&source=ingestion&customer_model=b2b&include_unclassified=1&regions[0][country]=India&regions[0][state]=Gujarat', $h)->assertOk();
        $this->assertCount(1, $webDocs->json('data'));

        $unassigned = $this->getJson('/api/signals/opportunities?product=scholarclone&scope_filter=1&context=unassigned', $h)->assertOk();
        $this->assertCount(1, $unassigned->json('data'));
    }
}
