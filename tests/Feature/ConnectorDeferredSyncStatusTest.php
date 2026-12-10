<?php

namespace Tests\Feature;

use App\Domain\Signals\Connectors\DataConnectorRegistry;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\DataConnectorSync;
use App\Domain\Signals\Ingestion\IngestionAnalyzer;
use App\Domain\Signals\Ingestion\IngestionService;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\OpportunityResearcher;
use App\Domain\Signals\SignalRunner;
use App\Jobs\SyncDataConnectorJob;
use App\Support\QueueWorkerLauncher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\Support\IngestionReliabilityFixtures;
use Tests\TestCase;

/**
 * A sync that is DEFERRED (waiting for a retry or for the next run) is neither a success nor a skip: it keeps its place, says why, and does not
 * advance the connector's last successful sync. Skipped means an intentional skip only. Mocked HTTP/AI, in-memory sqlite.
 */
class ConnectorDeferredSyncStatusTest extends TestCase
{
    use IngestionReliabilityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootIngestionFixtures();
        Carbon::setTestNow('2026-11-20 10:00:00');
        config(['signals_connectors.analysis_batch_size' => 10]);
    }

    protected function tearDown(): void
    {
        QueueWorkerLauncher::fake(null);
        parent::tearDown();
    }

    private function facebook(array $o = []): DataConnector
    {
        return DataConnector::create($o + [
            'sub_institute_id' => self::T1, 'type' => 'facebook_page', 'name' => 'Our Page', 'url' => 'https://www.facebook.com/ourpage',
            'external_account_id' => 'PAGE1', 'product_key' => 'scholarclone', 'connection_status' => 'connected', 'sync_enabled' => true,
            'credentials' => ['access_token' => 'tok'],
        ]);
    }

    private function fakeFeed(int $n): void
    {
        $posts = [];
        for ($i = 1; $i <= $n; $i++) {
            $posts[] = ['id' => 'PAGE1_' . $i, 'message' => "Fixture post {$i}: our ScholarClone team shared an update about fee collection and attendance for schools.",
                'permalink_url' => 'https://www.facebook.com/ourpage/posts/' . $i, 'from' => ['id' => 'PAGE1'], 'is_published' => true, 'created_time' => '2026-11-18T08:00:00+0000'];
        }
        $this->freshHttp();
        Http::fake(['*/PAGE1/feed*' => Http::response(['data' => $posts], 200), '*/comments*' => Http::response(['data' => []], 200)]);
    }

    /** @param callable(array): void|null $onBatch runs before each batch is answered */
    private function fakeResearcher(?callable $onBatch = null): void
    {
        $this->mock(SignalRunner::class, fn ($m) => $m->shouldReceive('aiConfigured')->andReturn(true));
        $this->mock(OpportunityResearcher::class, fn ($m) => $m->shouldReceive('leadsFromSources')->andReturnUsing(function (array $docs) use ($onBatch) {
            if ($onBatch) {
                $onBatch($docs);
            }
            $per = [];
            foreach ($docs as $doc) {
                $per[(int) $doc->id] = ['code' => 'NO_BUYING_EVENT', 'detail' => 'none', 'quote' => null, 'organisation' => null];
            }

            return ['qualified' => 0, 'new' => 0, 'rejected' => 0, 'candidates' => 0, 'per_source' => $per];
        }));
    }

    private function runSync(SyncDataConnectorJob $job): void
    {
        $job->handle(app(DataConnectorRegistry::class), app(IngestionService::class), app(IngestionAnalyzer::class));
    }

    private function job(DataConnector $connector, DataConnectorSync $sync, int $attempt = 1, int $budgetSeconds = 240): SyncDataConnectorJob
    {
        return new class((int) $connector->sub_institute_id, (int) $connector->id, (int) $sync->id, 1, $attempt, $budgetSeconds) extends SyncDataConnectorJob {
            public ?int $releasedFor = null;

            public function __construct(int $t, int $c, int $s, ?int $u, private readonly int $fakeAttempt, private readonly int $budget)
            {
                parent::__construct($t, $c, $s, $u);
            }

            public function attempts(): int
            {
                return $this->fakeAttempt;
            }

            public function release($delay = 0): void
            {
                $this->releasedFor = (int) $delay;
            }

            protected function syncTimeBudgetSeconds(): int
            {
                return $this->budget;
            }
        };
    }

    public function test_posts_deferred_by_the_time_budget_make_a_partial_sync_that_is_neither_skipped_nor_a_success(): void
    {
        $this->fakeFeed(20);
        // Batch 1 uses up the whole budget (1 s); batch 2 is not started.
        $this->fakeResearcher(function () {
            usleep(1_200_000);
        });
        $previousSuccess = now()->subDays(2);
        $connector = $this->facebook(['last_successful_sync_at' => $previousSuccess]);
        $sync = $this->queuedSync($connector);

        $this->runSync($this->job($connector, $sync, 1, 1));

        $sync = $sync->fresh();
        $this->assertSame('partial', $sync->status, 'work was left for later: not completed, not skipped');
        $this->assertSame(10, (int) $sync->records_processed);
        $this->assertSame(0, (int) $sync->records_skipped, 'deferred posts are not counted as skipped');
        $this->assertSame(0, (int) $sync->records_failed);
        $this->assertStringContainsString('10 post(s) were left for the next sync', (string) $sync->error_message);
        $connector = $connector->fresh();
        $this->assertEquals($previousSuccess, $connector->last_successful_sync_at, 'a deferred sync does not advance last success');
        $this->assertSame('connected', $connector->connection_status, 'the platform was reached');
        $this->assertSame($sync->error_message, $connector->last_error, 'the card says why');

        // The next run picks up exactly the deferred posts and is then a genuine success.
        $this->fakeFeed(20);
        $this->fakeResearcher();
        $second = $this->queuedSync($connector);
        $this->runSync($this->job($connector, $second));
        $this->assertSame('completed', $second->fresh()->status);
        $this->assertSame(10, (int) $second->fresh()->records_processed);
        $this->assertSame(10, (int) $second->fresh()->records_duplicate);
        $this->assertTrue($connector->fresh()->last_successful_sync_at->greaterThan($previousSuccess));

        // Everything already known and analysed is an intentional skip: that, and only that, is "skipped".
        $third = $this->queuedSync($connector);
        $this->runSync($this->job($connector, $third));
        $this->assertSame('skipped', $third->fresh()->status);
        $this->assertSame(20, (int) $third->fresh()->records_skipped);
    }

    public function test_a_sync_that_finds_its_connector_busy_waits_for_a_retry_instead_of_being_skipped_or_lost(): void
    {
        $this->fakeFeed(3);
        $this->fakeResearcher();
        $previousSuccess = now()->subDays(2);
        $connector = $this->facebook(['last_successful_sync_at' => $previousSuccess, 'last_error' => null]);
        $sync = $this->queuedSync($connector);
        $lock = Cache::lock(SyncDataConnectorJob::lockName(self::T1, (int) $connector->id), 1800);
        $this->assertTrue($lock->get());

        $job = $this->job($connector, $sync, 1);
        $this->runSync($job);

        $row = $sync->fresh();
        $this->assertSame('queued', $row->status, 'still waiting for its turn');
        $this->assertStringContainsString('Waiting', (string) $row->error_message);
        $this->assertSame(60, $job->releasedFor, 'handed back to the queue with a delay');
        $this->assertEquals($previousSuccess, $connector->fresh()->last_successful_sync_at);
        $this->assertNull($connector->fresh()->last_error, 'nothing is reported against the connector');

        // The lock frees up: the retried job runs the very same sync and completes it (the request was not lost).
        $lock->release();
        $this->runSync($this->job($connector, $sync, 2));
        $this->assertSame('completed', $sync->fresh()->status);
        $this->assertSame(3, IngestionSource::where('connector_id', $connector->id)->count());
        $this->assertTrue($connector->fresh()->last_successful_sync_at->greaterThan($previousSuccess));
    }

    public function test_a_sync_that_never_got_the_lock_is_closed_as_failed_not_skipped_and_leaves_the_connector_alone(): void
    {
        $this->fakeFeed(3);
        $previousSuccess = now()->subDays(2);
        $connector = $this->facebook(['connection_status' => 'rate_limited', 'last_error' => 'Rate limited earlier.', 'last_successful_sync_at' => $previousSuccess]);
        $sync = $this->queuedSync($connector);
        $lock = Cache::lock(SyncDataConnectorJob::lockName(self::T1, (int) $connector->id), 1800);
        $this->assertTrue($lock->get());

        $this->runSync($this->job($connector, $sync, 4));   // the last attempt

        $row = $sync->fresh();
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('Run Sync Now again', (string) $row->error_message);
        $fresh = $connector->fresh();
        $this->assertSame('rate_limited', $fresh->connection_status);
        $this->assertSame('Rate limited earlier.', $fresh->last_error);
        $this->assertEquals($previousSuccess, $fresh->last_successful_sync_at);
        $lock->release();
    }

    public function test_a_requeued_retry_starts_its_counters_from_zero(): void
    {
        $connector = $this->facebook();
        $sync = $this->queuedSync($connector, ['status' => 'running', 'records_fetched' => 9, 'records_processed' => 4, 'records_skipped' => 2, 'records_failed' => 3, 'records_created' => 1, 'records_duplicate' => 2]);

        (new ReflectionMethod(SyncDataConnectorJob::class, 'requeue'))->invoke($this->job($connector, $sync), $sync, 'The platform could not be reached. The sync will retry.');

        $row = $sync->fresh();
        $this->assertSame('queued', $row->status);
        $this->assertSame([0, 0, 0, 0, 0, 0], [(int) $row->records_fetched, (int) $row->records_processed, (int) $row->records_skipped, (int) $row->records_failed, (int) $row->records_created, (int) $row->records_duplicate]);
        $this->assertSame('The platform could not be reached. The sync will retry.', $row->error_message);
    }

    public function test_an_ai_that_is_not_configured_during_a_batch_is_a_failure_not_a_completed_sync(): void
    {
        $this->fakeFeed(3);
        $this->mock(SignalRunner::class, fn ($m) => $m->shouldReceive('aiConfigured')->andReturn(true));
        $this->mock(OpportunityResearcher::class, fn ($m) => $m->shouldReceive('leadsFromSources')->andReturn(['qualified' => 0, 'new' => 0, 'rejected' => 0, 'candidates' => 0, 'per_source' => [], 'ai_unavailable' => true]));
        $connector = $this->facebook();
        $sync = $this->queuedSync($connector);

        $this->runSync($this->job($connector, $sync));

        $this->assertSame('failed', $sync->fresh()->status);
        $this->assertSame(3, (int) $sync->fresh()->records_failed);
        $this->assertNull($connector->fresh()->last_successful_sync_at);
    }
}
