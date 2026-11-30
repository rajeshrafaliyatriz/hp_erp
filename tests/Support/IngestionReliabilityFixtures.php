<?php

namespace Tests\Support;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\DataConnectorSync;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Support\SafeUrlFetcher;
use App\Models\auth\tbluserModel;
use App\Support\QueueWorkerLauncher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Shared schema and helpers for the ingestion reliability tests (extraction status, deferred sync, stuck analysis recovery).
 * Everything runs on the in-memory sqlite database with mocked HTTP and a fake worker launcher; no live provider is touched.
 */
trait IngestionReliabilityFixtures
{
    private const T1 = 1;

    protected function bootIngestionFixtures(): void
    {
        config([
            'signals.legacy_product_icp' => true, 'signals.discovery.screen_off_topic' => false,
            'ai.provider.gemini.api_key' => 'test-key', 'signals.ai_attempts' => 1,
            'queue.default' => 'sync',
        ]);
        Carbon::setTestNow();
        Cache::flush();
        \App\Domain\Signals\Ingestion\SyncDecision::forgetColumnCheck();
        Storage::fake('local');
        QueueWorkerLauncher::fake(function (string $queue) {
        });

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
            '2026_10_08_100000_extend_g2g_signals_for_market_import',
            '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_10_14_100000_create_g2g_icp_profiles_tables',
            '2026_12_01_090000_add_product_key_to_signals_runs_and_sources',
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities',
            '2026_11_04_120000_create_g2g_data_connector_tables',
            '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync',
            '2026_12_10_100000_create_g2g_connector_provider_settings_tables',
            '2026_12_20_100000_add_sync_report_and_monitoring_columns',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator']]);

        $this->app->instance(SafeUrlFetcher::class, new SafeUrlFetcher(fn () => ['93.184.216.34']));
        ProductProfile::create([
            'sub_institute_id' => self::T1, 'product_name' => 'PayrollPro', 'description' => 'Payroll software for mid-size firms.',
            'problems_solved' => 'Manual payroll errors', 'features' => 'Automated payroll runs',
            'target_industries' => ['Manufacturing'], 'target_markets' => ['India'], 'keywords' => ['payroll automation'],
            'excluded' => ['Gambling'], 'research_enabled' => true, 'research_frequency' => 'daily', 'recency_days' => 30,
        ]);
    }

    protected function headers(): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => self::T1, 'user_profile_id' => 1]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    protected function freshHttp(): void
    {
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
    }

    protected const SNIPPET = 'Acme Industries announced a new plant in Pune and said it is hiring 200 people while replacing its manual payroll system.';

    protected function opportunity(array $o = []): array
    {
        return $o + [
            'company_name' => 'Acme Industries', 'website' => 'https://acme.example.com', 'industry' => null, 'location' => 'Pune',
            'buyer_type' => 'enterprise', 'context' => null, 'trigger_type' => 'expansion',
            'what_happened' => 'Acme announced a Pune plant and 200 hires.',
            'trigger_summary' => 'Hiring 200 people in Pune while replacing its manual payroll system.',
            'likely_problem' => 'Fast hiring is straining its manual payroll. Our payroll automation fits that gap.',
            'what_we_could_sell' => 'payroll automation pilot for the new Pune plant HR team', 'product_part' => 'school_erp', 'fit_reason' => 'The new plant needs one system for its hiring and payroll.', 'intent_indicators' => [],
            'entry_point' => 'pilot', 'entry_point_reason' => null,
            'soft_marketing_angle' => 'Open with the cost of manual payroll errors during a 200-person hiring surge.',
            'likely_stakeholder' => null,
            'scores' => ['buying_signal' => 4, 'problem_fit' => 4, 'product_fit' => 4, 'accessibility' => 3, 'urgency' => 3, 'potential_value' => 3, 'evidence_quality' => 3, 'reasoning' => 'Clear hiring surge.'],
            'inference_reasoning' => null, 'event_date' => null, 'source_ids' => ['S1'],
            'evidence_quote' => 'Acme Industries announced a new plant in Pune and said it is hiring 200 people',
        ];
    }

    /**
     * Gemini fake: the findings call (document analysis) always answers; the leads call answers with $opportunities, or with an HTTP error when
     * $leadsStatus is not 200 (a transient AI failure that hits only the signal extraction).
     */
    protected function fakeAi(array $opportunities, int $leadsStatus = 200): void
    {
        $this->freshHttp();
        Http::fake(function ($request) use ($opportunities, $leadsStatus) {
            if (str_contains($request->url(), 'robots.txt')) {
                return Http::response('', 404);
            }
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return Http::response('<html><head><title>Acme</title></head><body><p>' . self::SNIPPET . '</p></body></html>', 200, ['Content-Type' => 'text/html']);
            }
            $isFindings = str_contains((string) $request->body(), 'extract signals relevant to the business');
            if (! $isFindings && $leadsStatus !== 200) {
                return Http::response(['error' => ['message' => 'temporarily unavailable']], $leadsStatus);
            }
            $text = json_encode($isFindings ? ['summary' => 'A note.', 'entities' => [], 'findings' => []] : ['opportunities' => $opportunities]);

            return Http::response([
                'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
            ], 200);
        });
    }

    protected function connector(array $o = []): DataConnector
    {
        return DataConnector::create($o + [
            'sub_institute_id' => self::T1, 'type' => 'public_web_page', 'name' => 'Acme News',
            'url' => 'https://news.example.com/acme', 'product_key' => 'scholarclone', 'connection_status' => 'connected',
            'sync_enabled' => true,
        ]);
    }

    protected function queuedSync(DataConnector $connector, array $o = []): DataConnectorSync
    {
        return DataConnectorSync::create($o + [
            'sub_institute_id' => $connector->sub_institute_id, 'connector_id' => $connector->id, 'status' => 'queued',
            'started_at' => now(), 'created_by' => 1,
        ]);
    }
}
