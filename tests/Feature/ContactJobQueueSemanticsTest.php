<?php

namespace Tests\Feature;

use App\Jobs\EnrichSignalContactsJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The contact job on a REAL queue worker (the `database` driver over the in-memory sqlite test database; nothing else is touched): attempt 1 is
 * put back for 30 s, attempt 2 runs after that, and the last failed attempt is not queued again. Also a retry that succeeds.
 */
class ContactJobQueueSemanticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 960, 'signals.queue' => 'signals']);
        Schema::create('jobs', function ($t) {
            $t->bigIncrements('id');
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function ($t) {
            $t->id();
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->useCurrent();
        });
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'signals', '--once' => true, '--tries' => 1, '--sleep' => 0]);
    }

    private function makeDue(): void
    {
        DB::table('jobs')->update(['available_at' => time() - 1]);
    }

    public function test_the_lookup_is_retried_once_after_30_seconds_and_is_not_queued_again_after_the_last_attempt(): void
    {
        $this->assertFalse(Schema::hasTable('g2g_company_opportunities'), 'every attempt fails: its tables are missing');
        EnrichSignalContactsJob::dispatch(1, 99);
        $this->assertSame(1, DB::table('jobs')->count());

        $this->work();                                   // attempt 1 fails
        $row = DB::table('jobs')->first();
        $this->assertNotNull($row, 'released, not dropped');
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNull($row->reserved_at);
        $this->assertEqualsWithDelta(time() + 30, (int) $row->available_at, 3, 'the retry is due in 30 seconds');
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $this->work();                                   // not due yet: nothing runs
        $this->assertSame(1, (int) DB::table('jobs')->first()->attempts, 'the worker does not run it before it is due');

        $this->makeDue();
        $this->work();                                   // attempt 2 (the last) fails
        $this->assertSame(0, DB::table('jobs')->count(), 'attempts used up: it is not queued a third time');
    }

    public function test_a_retry_that_succeeds_completes_and_leaves_no_job_behind(): void
    {
        EnrichSignalContactsJob::dispatch(1, 99);
        $this->work();                                   // attempt 1 fails (no tables)
        $this->assertSame(1, (int) DB::table('jobs')->first()->attempts);

        foreach (['2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings', '2026_09_30_200000_add_research_sources_and_signal_kind',
            '2026_09_30_220000_create_g2g_portfolio_and_partners_tables', '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        $this->makeDue();
        $this->work();                                   // attempt 2 succeeds (the signal does not exist: the lookup ends quietly)
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }
}
