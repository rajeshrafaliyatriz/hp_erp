<?php

namespace Tests\Feature;

use App\Domain\Signals\Connectors\DataConnectorRegistry;
use App\Domain\Signals\Ingestion\DataConnectorSync;
use App\Domain\Signals\Ingestion\IngestionAnalysis;
use App\Domain\Signals\Ingestion\IngestionAnalyzer;
use App\Domain\Signals\Ingestion\IngestionService;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\OpportunityResearcher;
use App\Jobs\SyncDataConnectorJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Support\IngestionReliabilityFixtures;
use Tests\TestCase;

/**
 * A fetched and read page is not a successful analysis: only a finished signal extraction is. Mocked AI/HTTP, in-memory sqlite.
 */
class IngestionExtractionStatusTest extends TestCase
{
    use IngestionReliabilityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootIngestionFixtures();
    }

    private function upload(array $h): \Illuminate\Testing\TestResponse
    {
        return $this->post('/api/signals/ingestion/upload', ['file' => UploadedFile::fake()->createWithContent('note.txt', self::SNIPPET)], $h);
    }

    public function test_a_failed_signal_extraction_is_failed_with_its_detail_and_is_retryable(): void
    {
        $h = $this->headers();
        $this->fakeAi([$this->opportunity()], leadsStatus: 500);

        $this->upload($h)->assertStatus(201);

        $analysis = IngestionAnalysis::sole();
        $this->assertSame('failed', $analysis->status, 'a read page whose signals could not be extracted is not a success');
        $this->assertSame(IngestionAnalyzer::EXTRACTION_FAILED, $analysis->error_code);
        $this->assertStringContainsString('extracting its signals failed', (string) $analysis->error_message);
        $this->assertSame(0, CompanyOpportunity::count());
        $source = IngestionSource::sole();
        $this->getJson('/api/signals/ingestion/sources/' . $source->id, $h)->assertOk()
            ->assertJsonPath('data.processing_status', 'failed')->assertJsonPath('data.can_retry', true);
    }

    public function test_retrying_a_failed_extraction_succeeds_without_duplicating_signals(): void
    {
        $h = $this->headers();
        $this->fakeAi([$this->opportunity()], leadsStatus: 500);
        $this->upload($h)->assertStatus(201);
        $source = IngestionSource::sole();

        $this->fakeAi([$this->opportunity()]);
        $this->postJson("/api/signals/ingestion/sources/{$source->id}/analyze", [], $h)->assertStatus(202);

        $this->assertSame(2, IngestionAnalysis::count(), 'the failed attempt is kept as history');
        $this->assertSame('success', IngestionAnalysis::orderByDesc('id')->first()->status);
        $this->assertSame(1, CompanyOpportunity::count());

        // The same signal surfacing again on a later run (e.g. the previous attempt failed AFTER importing) is deduplicated by the importer.
        IngestionAnalysis::orderByDesc('id')->first()->forceFill(['status' => 'failed', 'error_code' => IngestionAnalyzer::EXTRACTION_FAILED])->save();
        $this->postJson("/api/signals/ingestion/sources/{$source->id}/analyze", [], $h)->assertStatus(202);
        $this->assertSame(1, CompanyOpportunity::count(), 'a retry never duplicates a signal');

        // A finished analysis is not re-run.
        $this->postJson("/api/signals/ingestion/sources/{$source->id}/analyze", [], $h)->assertStatus(409)->assertJsonPath('code', 'already_analyzed');
    }

    public function test_a_source_with_no_qualified_signals_completes_with_its_own_status_distinct_from_failed(): void
    {
        $h = $this->headers();
        $this->fakeAi([]);

        $this->upload($h)->assertStatus(201);

        $analysis = IngestionAnalysis::sole();
        $this->assertSame('success', $analysis->status);
        $this->assertSame(IngestionAnalyzer::NO_SIGNALS, $analysis->error_code);
        $source = IngestionSource::sole();
        $this->getJson('/api/signals/ingestion/sources/' . $source->id, $h)->assertOk()
            ->assertJsonPath('data.processing_status', 'completed_no_signals')
            ->assertJsonPath('data.processing_label', 'Completed with no qualified signals')
            ->assertJsonPath('data.can_retry', false);
    }

    public function test_a_source_that_produced_a_signal_is_plainly_completed(): void
    {
        $h = $this->headers();
        $this->fakeAi([$this->opportunity()]);

        $this->upload($h)->assertStatus(201);

        $source = IngestionSource::sole();
        $this->assertSame(1, CompanyOpportunity::count());
        $this->getJson('/api/signals/ingestion/sources', $h)->assertOk()->assertJsonPath('data.0.processing_status', 'completed')->assertJsonPath('data.0.id', $source->id);
    }

    public function test_an_ai_that_became_unavailable_for_the_lead_step_is_a_failure_not_a_completed_analysis(): void
    {
        $h = $this->headers();
        $this->fakeAi([]);
        // leadsFromSources answers "no signals" when AI is not configured; that must not close the analysis as complete.
        $this->mock(OpportunityResearcher::class, function ($mock) {
            $mock->shouldReceive('leadsFromDocument')->andReturn(['qualified' => 0, 'new' => 0, 'rejected' => 0, 'candidates' => 0, 'per_source' => [], 'ai_unavailable' => true]);
        });

        $this->upload($h)->assertStatus(201);

        $analysis = IngestionAnalysis::sole();
        $this->assertSame('failed', $analysis->status);
        $this->assertSame(IngestionAnalyzer::EXTRACTION_FAILED, $analysis->error_code);
        $this->assertStringContainsString('not configured', (string) $analysis->error_message);
    }

    public function test_a_page_whose_extraction_failed_is_not_skipped_as_unchanged_by_the_next_sync(): void
    {
        $this->fakeAi([$this->opportunity()], leadsStatus: 500);
        $connector = $this->connector();

        $first = $this->queuedSync($connector);
        $this->runJob($connector, $first);
        $this->assertSame('failed', $first->fresh()->status, 'the sync did not extract signals, so it is not a success');
        $this->assertSame(1, (int) $first->fresh()->records_failed);
        $this->assertNull($connector->fresh()->last_successful_sync_at);

        // Same page, same text, AI healthy again: it is analysed now instead of being skipped as "content has not changed".
        $this->fakeAi([$this->opportunity()]);
        \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(5));   // past the 30 s "submitted a moment ago" guard
        $second = $this->queuedSync($connector);
        $this->runJob($connector, $second);

        $this->assertNotSame('skipped', $second->fresh()->status);
        $this->assertSame('completed', $second->fresh()->status);
        $this->assertSame(1, CompanyOpportunity::count());
        $this->assertNotNull($connector->fresh()->last_successful_sync_at);

        // And only now, with a finished analysis on record, is an identical page skipped as unchanged.
        \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(5));
        $third = $this->queuedSync($connector);
        $this->runJob($connector, $third);
        $this->assertSame('skipped', $third->fresh()->status);
        $this->assertSame(1, CompanyOpportunity::count());
    }

    private function runJob($connector, DataConnectorSync $sync): void
    {
        (new SyncDataConnectorJob((int) $connector->sub_institute_id, (int) $connector->id, (int) $sync->id, 1))
            ->handle(app(DataConnectorRegistry::class), app(IngestionService::class), app(IngestionAnalyzer::class));
    }
}
