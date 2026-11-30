<?php

namespace App\Domain\Signals\Ingestion;

use App\Domain\Signals\SignalRunner;
use App\Jobs\AnalyzeIngestionSourceJob;
use Illuminate\Support\Facades\Log;

/**
 * Recovers MANUAL (uploaded file / added URL) analyses whose worker was lost, so a source never sits on "Generating signals" forever.
 *
 * An analysis row is `running` from the moment it is queued. One still `running` after the stale window (`signals.stale_run_minutes`, never
 * less than the job timeout plus the analysis lock TTL, so a live worker is not mistaken for a dead one) lost its worker or was never picked up.
 *
 *  - The stuck row is closed `failed` / `stuck_retried` by compare-and-set (a row that finished a moment ago is never touched).
 *  - While fewer than `signals.ingestion.stuck_max_retries` consecutive recoveries precede it, a NEW analysis row is begun and the SAME
 *    AnalyzeIngestionSourceJob is dispatched for it (no second queue system). Signals are not duplicated: the importer de-duplicates by
 *    fingerprint, only the newest analysis' findings are shown, and a late worker for the old row cannot overwrite it (the analyzer closes
 *    its row by compare-and-set on `running`).
 *  - Past the limit the row is closed `failed` / `stuck_exhausted` with a plain-language reason; the user can still press Retry.
 *  - The attempt count is derived from the analysis history itself (consecutive `stuck_retried` rows), so no column or cache is needed.
 *
 * Analyses that belong to a connector sync are not touched here (DataConnectorSyncReaper owns those).
 */
final class IngestionAnalysisReaper
{
    public const RETRIED = 'stuck_retried';
    public const EXHAUSTED = 'stuck_exhausted';
    /** Job timeout (900 s) plus a minute: below this a live worker could still be writing (the per-source analysis lock lasts 900 s). */
    public const MIN_STALE_SECONDS = 960;

    public static function staleSeconds(): int
    {
        return max(self::MIN_STALE_SECONDS, (int) config('signals.stale_run_minutes', 15) * 60);
    }

    public static function maxRetries(): int
    {
        return max(0, (int) config('signals.ingestion.stuck_max_retries', 2));
    }

    public static function sweepSafely(?int $tenantId = null): int
    {
        try {
            return self::sweep($tenantId);
        } catch (\Throwable $e) {
            Log::error('signals.ingestion_analysis_sweep_failed', ['tenant' => $tenantId, 'exception' => get_class($e), 'message' => mb_substr($e->getMessage(), 0, 300)]);

            return 0;
        }
    }

    /** @return int number of stuck analyses handled (retried or finally failed) */
    public static function sweep(?int $tenantId = null): int
    {
        $cutoff = now()->subSeconds(self::staleSeconds());
        $stuck = IngestionAnalysis::query()
            ->when($tenantId !== null, fn ($q) => $q->where('sub_institute_id', $tenantId))
            ->where('status', 'running')
            ->where('started_at', '<=', $cutoff)
            ->whereIn('source_id', IngestionSource::query()->whereNull('connector_id')->select('id'))
            ->orderBy('id')->limit(100)->get();

        $handled = 0;
        foreach ($stuck as $analysis) {
            if (self::recover($analysis, $cutoff)) {
                $handled++;
            }
        }

        return $handled;
    }

    private static function recover(IngestionAnalysis $candidate, $cutoff): bool
    {
        $attempt = self::priorRecoveries($candidate) + 1;       // 1 = the first recovery of this chain
        $max = self::maxRetries();
        $source = IngestionSource::where('sub_institute_id', $candidate->sub_institute_id)->where('id', $candidate->source_id)->first();

        $withinLimit = $attempt <= $max;
        $retry = $withinLimit && $source && $source->status === 'ready'
            && ! IngestionAnalysis::where('sub_institute_id', $candidate->sub_institute_id)->where('source_id', $candidate->source_id)
                ->where('status', 'running')->where('id', '>', $candidate->id)->exists();   // a newer run is already in flight: never start a parallel one
        if ($retry) {
            $retry = app(SignalRunner::class)->aiConfigured((int) $candidate->sub_institute_id);
        }

        $code = $retry ? self::RETRIED : self::EXHAUSTED;
        if ($retry) {
            $message = "The analysis did not finish (the queue worker stopped or timed out). It was queued again automatically (retry {$attempt} of {$max}).";
        } elseif (! $withinLimit) {
            $message = 'The analysis did not finish after ' . ($max + 1) . ' attempts (the queue worker stopped or timed out each time). Make sure the queue worker is running (php artisan queue:work --queue=signals), then press Retry.';
        } else {
            $message = 'The analysis did not finish and could not be queued again (the source or the AI provider is not available, or a newer analysis is already running). Check them, then press Retry.';
        }

        // Compare-and-set: the same row, still running, still past the cut-off.
        $closed = IngestionAnalysis::where('id', $candidate->id)->where('status', 'running')->where('started_at', '<=', $cutoff)
            ->update(['status' => 'failed', 'error_code' => $code, 'error_message' => mb_substr($message, 0, 500), 'completed_at' => now(), 'updated_at' => now()]);
        if ($closed !== 1) {
            return false;
        }
        Log::warning('signals.ingestion_analysis_recovered', ['tenant' => $candidate->sub_institute_id, 'source' => $candidate->source_id, 'analysis' => $candidate->id, 'outcome' => $code, 'attempt' => $attempt]);

        if ($retry) {
            $userId = $candidate->triggered_by ? (int) $candidate->triggered_by : null;
            $next = IngestionAnalyzer::begin($source, $userId);
            try {
                AnalyzeIngestionSourceJob::dispatch((int) $candidate->sub_institute_id, (int) $next->id, $userId);
                if (config('queue.default') !== 'sync') {
                    \App\Support\QueueWorkerLauncher::start((string) config('signals.queue', 'signals'));
                }
            } catch (\Throwable $e) {
                IngestionAnalysis::where('id', $next->id)->where('status', 'running')->update([
                    'status' => 'failed', 'error_code' => 'dispatch_failed', 'completed_at' => now(),
                    'error_message' => 'The analysis could not be queued again. Press Retry.',
                ]);
                Log::warning('signals.ingestion_analysis_requeue_failed', ['tenant' => $candidate->sub_institute_id, 'source' => $candidate->source_id, 'exception' => get_class($e)]);
            }
        }

        return true;
    }

    /** Consecutive earlier recoveries (`stuck_retried` rows) of this source, newest first, stopping at any other kind of analysis. */
    private static function priorRecoveries(IngestionAnalysis $candidate): int
    {
        $count = 0;
        $earlier = IngestionAnalysis::where('sub_institute_id', $candidate->sub_institute_id)->where('source_id', $candidate->source_id)
            ->where('id', '<', $candidate->id)->orderByDesc('id')->limit(20)->pluck('error_code');
        foreach ($earlier as $code) {
            if ($code !== self::RETRIED) {
                break;
            }
            $count++;
        }

        return $count;
    }
}
