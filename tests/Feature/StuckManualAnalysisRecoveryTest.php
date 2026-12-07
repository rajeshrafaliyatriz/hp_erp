<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\IngestionAnalysis;
use App\Domain\Signals\Ingestion\IngestionAnalysisReaper;
use App\Domain\Signals\Ingestion\IngestionAnalyzer;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Jobs\AnalyzeIngestionSourceJob;
use App\Support\QueueWorkerLauncher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\IngestionReliabilityFixtures;
use Tests\TestCase;

/**
 * A manual file/URL analysis whose worker was lost is retried (bounded, through the same job) and finally failed with a reason; it never
 * duplicates signals and never re-runs a finished analysis. Mocked HTTP/AI and a fake queue, in-memory sqlite.
 */
class StuckManualAnalysisRecoveryTest extends TestCase
{
    use IngestionReliabilityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootIngestionFixtures();
        // These tests re-run the same text on purpose and count real provider calls, so the answer cache (which would return the earlier answer) is off here.
        config(['signals.ingestion.stuck_max_retries' => 2, 'signals.stale_run_minutes' => 15, 'signals.ai_cache.ttl_minutes' => 0]);
    }

    protected function tearDown(): void
    {
        QueueWorkerLauncher::fake(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A source whose analysis row was queued and then never ran (the job is captured by the fake queue), started $minutesAgo. */
    private function stuckSource(int $minutesAgo = 30): array
    {
        Queue::fake();
        $h = $this->headers();
        $this->post('/api/signals/ingestion/upload', ['file' => UploadedFile::fake()->createWithContent('note.txt', self::SNIPPET)], $h)->assertStatus(201);
        $source = IngestionSource::sole();
        $analysis = IngestionAnalysis::sole();
        $this->assertSame('running', $analysis->status);
        DB::table('g2g_ingestion_analyses')->where('id', $analysis->id)->update(['started_at' => now()->subMinutes($minutesAgo)]);

        return [$source, $analysis->fresh(), $h];
    }

    public function test_an_analysis_stuck_past_the_timeout_is_closed_with_its_reason_and_queued_again_through_the_same_job(): void
    {
        [$source, $stuck] = $this->stuckSource(30);
        Queue::fake();   // forget the original upload's job: only the recovery's dispatch is counted

        $this->assertSame(1, IngestionAnalysisReaper::sweep(self::T1));

        $old = $stuck->fresh();
        $this->assertSame('failed', $old->status);
        $this->assertSame(IngestionAnalysisReaper::RETRIED, $old->error_code);
        $this->assertStringContainsString('queued again automatically (retry 1 of 2)', (string) $old->error_message);
        $new = IngestionAnalysis::where('source_id', $source->id)->where('status', 'running')->sole();
        $this->assertGreaterThan($old->id, $new->id);
        Queue::assertPushed(AnalyzeIngestionSourceJob::class, fn ($job) => $job->analysisId === (int) $new->id && $job->tenantId === self::T1);
        Queue::assertPushedTimes(AnalyzeIngestionSourceJob::class, 1);
        $this->assertSame(0, IngestionAnalysisReaper::sweep(self::T1), 'the fresh row is not stuck yet');
    }

    public function test_nothing_is_touched_that_is_recent_finished_or_owned_by_a_connector(): void
    {
        [$source, $stuck] = $this->stuckSource(5);   // running, but within the window: a worker may be on it
        $this->assertSame(0, IngestionAnalysisReaper::sweep(self::T1));
        $this->assertSame('running', $stuck->fresh()->status);

        // A finished analysis is never re-run, however old.
        IngestionAnalysis::where('id', $stuck->id)->update(['status' => 'success', 'started_at' => now()->subDay()]);
        $this->assertSame(0, IngestionAnalysisReaper::sweep(self::T1));
        $this->assertSame('success', $stuck->fresh()->status);
        $this->assertSame(1, IngestionAnalysis::count());

        // A connector's analysis belongs to its sync (DataConnectorSyncReaper), not to this recovery.
        IngestionAnalysis::where('id', $stuck->id)->update(['status' => 'running', 'started_at' => now()->subDay()]);
        IngestionSource::where('id', $source->id)->update(['connector_id' => 99]);
        $this->assertSame(0, IngestionAnalysisReaper::sweep(self::T1));
        $this->assertSame('running', $stuck->fresh()->status);
    }

    public function test_a_recovered_analysis_completes_without_duplicating_signals_and_a_late_worker_cannot_redo_the_old_row(): void
    {
        [$source, $stuck] = $this->stuckSource(30);
        // The lost first attempt had already imported the signal before its worker died (simulated by a separate completed pass over the same source).
        $this->fakeAi([$this->opportunity()]);
        app(IngestionAnalyzer::class)->analyze($source, IngestionAnalysis::create(['sub_institute_id' => self::T1, 'source_id' => $source->id, 'status' => 'running', 'started_at' => now()]));
        $this->assertSame(1, CompanyOpportunity::count());

        Queue::fake();
        $this->assertSame(1, IngestionAnalysisReaper::sweep(self::T1));
        $new = IngestionAnalysis::where('status', 'running')->sole();
        (new AnalyzeIngestionSourceJob(self::T1, (int) $new->id, 1))->handle(app(IngestionAnalyzer::class));   // the worker picks the re-queued job up

        $this->assertSame('success', $new->fresh()->status, 'the retry completed');
        $this->assertSame(1, CompanyOpportunity::count(), 'the importer fingerprint de-duplicated the signal');

        // The lost worker finally wakes up on the OLD row: it is no longer running, so nothing is analysed or rewritten.
        $old = $stuck->fresh();
        $this->assertSame(IngestionAnalysisReaper::RETRIED, $old->error_code);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            return Http::response('{}', 500);
        });
        app(IngestionAnalyzer::class)->analyze($source, $old);
        $this->assertSame(0, $calls);
        $this->assertSame('failed', $old->fresh()->status);
        $this->assertSame(1, CompanyOpportunity::count());
    }

    public function test_a_worker_that_finishes_after_its_row_was_recovered_does_not_overwrite_the_recovery(): void
    {
        $this->fakeAi([]);
        $this->post('/api/signals/ingestion/upload', ['file' => UploadedFile::fake()->createWithContent('note.txt', self::SNIPPET)], $this->headers());
        $source = IngestionSource::sole();
        IngestionAnalysis::query()->delete();
        $analysis = IngestionAnalysis::create(['sub_institute_id' => self::T1, 'source_id' => $source->id, 'status' => 'running', 'started_at' => now()]);

        // While the (slow) worker is inside the AI call, the recovery closes its row.
        Http::fake(function ($request) use ($analysis) {
            IngestionAnalysis::where('id', $analysis->id)->update(['status' => 'failed', 'error_code' => IngestionAnalysisReaper::RETRIED]);

            return Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['summary' => 's', 'entities' => [], 'findings' => [], 'opportunities' => []])]]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
            ], 200);
        });

        $result = app(IngestionAnalyzer::class)->analyze($source, $analysis);

        $this->assertSame('failed', $analysis->fresh()->status);
        $this->assertSame(IngestionAnalysisReaper::RETRIED, $analysis->fresh()->error_code);
        $this->assertSame('failed', $result->status, 'the caller sees the real, recovered state');
    }

    public function test_retries_are_bounded_then_the_analysis_is_permanently_failed_with_an_understandable_reason(): void
    {
        [$source, $first] = $this->stuckSource(30);
        Queue::fake();

        // Attempt 1 and 2 are re-queued; each re-queued row is lost again.
        for ($round = 1; $round <= 2; $round++) {
            $this->assertSame(1, IngestionAnalysisReaper::sweep(self::T1));
            IngestionAnalysis::where('status', 'running')->update(['started_at' => now()->subMinutes(30)]);
        }
        Queue::assertPushedTimes(AnalyzeIngestionSourceJob::class, 2);

        // The third loss exhausts the limit: closed for good, nothing queued.
        $this->assertSame(1, IngestionAnalysisReaper::sweep(self::T1));
        Queue::assertPushedTimes(AnalyzeIngestionSourceJob::class, 2);
        $this->assertSame(0, IngestionAnalysis::where('status', 'running')->count());
        $last = IngestionAnalysis::orderByDesc('id')->first();
        $this->assertSame('failed', $last->status);
        $this->assertSame(IngestionAnalysisReaper::EXHAUSTED, $last->error_code);
        $this->assertStringContainsString('did not finish after 3 attempts', (string) $last->error_message);
        $this->assertStringContainsString('queue worker', (string) $last->error_message);
        $this->assertSame(3, IngestionAnalysis::where('source_id', $source->id)->count());
        $this->assertSame(0, IngestionAnalysisReaper::sweep(self::T1), 'a permanently failed analysis is not retried again');

        // The person can still retry, and the count starts afresh: a later loss is retried again rather than failing at once.
        $h = $this->headers();
        $this->postJson("/api/signals/ingestion/sources/{$source->id}/analyze", [], $h)->assertStatus(202);
        IngestionAnalysis::where('status', 'running')->update(['started_at' => now()->subMinutes(30)]);
        $before = IngestionAnalysis::count();
        $this->assertSame(1, IngestionAnalysisReaper::sweep(self::T1));
        $this->assertSame($before + 1, IngestionAnalysis::count());
        $this->assertSame(1, IngestionAnalysis::where('status', 'running')->count(), 'queued again, not failed at once');
    }

    public function test_viewing_the_sources_triggers_the_same_recovery_and_shows_generating_again(): void
    {
        [$source, $stuck, $h] = $this->stuckSource(30);

        $this->getJson('/api/signals/ingestion/sources', $h)->assertOk()
            ->assertJsonPath('data.0.processing_status', 'generating')
            ->assertJsonPath('data.0.latest_analysis.status', 'running');

        $this->assertSame(IngestionAnalysisReaper::RETRIED, $stuck->fresh()->error_code);
    }

    public function test_a_failed_requeue_is_recorded_and_the_scheduler_runs_the_recovery(): void
    {
        [$source, $stuck] = $this->stuckSource(30);
        config(['queue.default' => 'database']);   // no `jobs` table in this database: the dispatch itself fails
        Queue::swap(new \Illuminate\Queue\QueueManager($this->app));

        Artisan::call('signals:connectors:sync-scheduled');   // the scheduler's per-minute tick carries the recovery

        $this->assertSame(IngestionAnalysisReaper::RETRIED, $stuck->fresh()->error_code);
        $newest = IngestionAnalysis::orderByDesc('id')->first();
        $this->assertSame('failed', $newest->status);
        $this->assertSame('dispatch_failed', $newest->error_code);
        $this->assertSame(0, IngestionAnalysis::where('status', 'running')->count(), 'no analysis is left "generating" with nothing behind it');
    }
}
