<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\IngestionSource;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * kg:ingest-connector-sources against real g2g_ingestion_sources rows (same migrations
 * BlogNewsletterConnectorsTest requires), proving the mapping onto the pinned EB `document`
 * shape and the per-row-failure-never-aborts-the-batch behaviour. HTTP is faked in the
 * non-dry-run test; --dry-run makes no request at all.
 */
class KgIngestConnectorSourcesCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables',
            '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_230000_add_claude_feed_and_linking_fields',
            '2026_10_08_100000_extend_g2g_signals_for_market_import',
            '2026_11_04_120000_create_g2g_data_connector_tables',
            '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync',
            '2026_12_01_090000_add_product_key_to_signals_runs_and_sources',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    private function segments(array $texts): string
    {
        return json_encode(array_map(fn ($t, $i) => ['ref' => "Section {$i}", 'text' => $t], $texts, array_keys($texts)));
    }

    private function fileSource(int $tenant = 1): IngestionSource
    {
        return IngestionSource::create([
            'sub_institute_id' => $tenant,
            'type' => 'file',
            'name' => 'quarterly-report.pdf',
            'original_filename' => 'quarterly-report.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'status' => 'ready',
            'segments' => $this->segments(['First page text.', 'Second page text.']),
            'char_count' => 33,
        ]);
    }

    private function connectorSource(int $tenant = 1, ?int $connectorId = null): IngestionSource
    {
        return IngestionSource::create([
            'sub_institute_id' => $tenant,
            'type' => 'url',
            'name' => 'Why schools are replacing their ERP',
            'page_title' => 'Why schools are replacing their ERP',
            'url' => 'https://blog.example.com/replacing-erp',
            'status' => 'ready',
            'segments' => $this->segments(['Many school groups are replacing their ERP this year.']),
            'char_count' => 55,
            'retrieved_at' => '2025-12-05 07:00:00',
            'connector_id' => $connectorId,
            'source_platform' => $connectorId ? 'blog_feed' : null,
            'external_content_id' => 'post-1',
        ]);
    }

    public function test_dry_run_maps_real_rows_onto_the_pinned_contract_and_sends_nothing(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        $connector = DataConnector::create([
            'sub_institute_id' => 1, 'type' => 'blog_feed', 'name' => 'Acme Blog Feed', 'product_key' => 'scholarclone',
        ]);
        $file = $this->fileSource();
        $post = $this->connectorSource(1, $connector->id);

        $this->artisan('kg:ingest-connector-sources --dry-run')->assertSuccessful();
        Http::assertNothingSent();

        $output = $this->artisan('kg:ingest-connector-sources --dry-run')->execute();
        $this->assertSame(0, $output);
    }

    public function test_dry_run_output_contains_the_correctly_mapped_document_for_each_row(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        $connector = DataConnector::create([
            'sub_institute_id' => 1, 'type' => 'blog_feed', 'name' => 'Acme Blog Feed', 'product_key' => 'scholarclone',
        ]);
        $file = $this->fileSource();
        $post = $this->connectorSource(1, $connector->id);

        // expectsOutputToContain() mocks the output stream's doWrite() and credits only ONE
        // registered expectation per physical write call (Mockery picks the first matching
        // one and never revisits it); the command prints each row's whole mapped payload in
        // a single line() call, so several of these substrings would share one call and only
        // the first-registered would ever be credited. Asserting on the real captured buffer
        // (Artisan::call()/Artisan::output()) checks every substring independently instead.
        $exitCode = Artisan::call('kg:ingest-connector-sources', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"document_id": "' . $file->id . '"', $output);
        $this->assertStringContainsString('"title": "quarterly-report.pdf"', $output);
        $this->assertStringContainsString('"content": "First page text.\nSecond page text."', $output);
        // CONFIRMED LIVE BUG, fixed 2026-12-25: document_type must always be the
        // fixed, valid GraphVocabulary label "KnowledgeAsset" — EB's
        // DocumentExtractor reads this field as the literal entity label, not a
        // description, and neither "file" nor "blog_feed" is a real label (both
        // were silently rejected server-side, confirmed live, before this fix).
        // The real source_platform/type now travels in `tags` instead.
        $this->assertStringContainsString('"document_type": "KnowledgeAsset"', $output);
        $this->assertStringContainsString('"tags": [' . "\n" . '            "file"' . "\n" . '        ]', $output);
        $this->assertStringContainsString('"author": null', $output);

        $this->assertStringContainsString('"document_id": "' . $post->id . '"', $output);
        $this->assertStringContainsString('"title": "Why schools are replacing their ERP"', $output);
        $this->assertStringContainsString('"content": "Many school groups are replacing their ERP this year."', $output);
        $this->assertStringContainsString('"document_type": "KnowledgeAsset"', $output);
        $this->assertStringContainsString('"tags": [' . "\n" . '            "blog_feed"' . "\n" . '        ]', $output);
        $this->assertStringContainsString('"author": "Acme Blog Feed"', $output);
        $this->assertStringContainsString('"dedup_key": "g2g_ingestion_source:' . $post->id . ':2025-12-05T07:00:00+00:00"', $output);
        $this->assertStringContainsString('processed=2 succeeded=0 failed=0', $output);
    }

    public function test_tenant_filter_only_processes_rows_for_that_sub_institute(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        $this->fileSource(1);
        $this->fileSource(2);

        $this->artisan('kg:ingest-connector-sources --dry-run --tenant=2')
            ->expectsOutputToContain('processed=1 succeeded=0 failed=0')
            ->assertSuccessful();
    }

    public function test_without_configuration_a_real_run_refuses_rather_than_silently_doing_nothing(): void
    {
        config(['cross_product.jwt_secret' => '', 'cross_product.eb_base_url' => '']);
        $this->fileSource();

        $this->artisan('kg:ingest-connector-sources')->assertFailed();
    }

    public function test_a_real_run_posts_each_row_to_eb_and_a_per_row_failure_does_not_abort_the_batch(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::preventStrayRequests();
        $ok = $this->fileSource(1);
        $bad = $this->fileSource(1);

        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            return $calls === 1
                ? Http::response(['status' => 'processed'], 200)
                : Http::response(['error' => 'empty_payload'], 422);
        });

        $this->artisan('kg:ingest-connector-sources')
            ->expectsOutputToContain('processed=2 succeeded=1 failed=1')
            ->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === "https://eb.example.test/api/v1/graph/1/ingest/document");
    }

    public function test_limit_stops_after_the_requested_number_of_rows(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        $this->fileSource(1);
        $this->fileSource(1);
        $this->fileSource(1);

        $this->artisan('kg:ingest-connector-sources --dry-run --limit=2')
            ->expectsOutputToContain('processed=2 succeeded=0 failed=0')
            ->assertSuccessful();
    }
}
