<?php

namespace App\Providers;

use App\Database\Schema\LegacyMariaDbSchemaGrammar;
use App\Listeners\RecordScheduledTaskRun;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One SchemaCache per request, so its memoised table/column probes are shared
        // by every AI class that asks — see SchemaCache for why Schema::hasColumn() is
        // not used (it crashes on the live MariaDB 10.1).
        $this->app->scoped(\App\Domain\AI\Support\SchemaCache::class);

        // One credential resolver per request: its memo is dropped whenever connector settings are saved, and no secret is ever cached across requests.
        $this->app->scoped(\App\Domain\Signals\Connectors\ConnectorCredentialResolver::class);

        // Discovered data sources are worked out once per request: the module list, prefixes and
        // table specs are cached underneath, but the catalogue asks for its definitions many times.
        $this->app->scoped(\App\Domain\AI\Discovery\DiscoveredSources::class);

        // Centralized AI Orchestration singletons.
        $this->app->singleton(\App\Domain\AI\Orchestration\CentralAgentRegistry::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\OrchestrationGraphService::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\ConditionEvaluator::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\AgentSelector::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\TaskDecomposer::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\AgentHandoffBus::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\ExistingAgentExecutor::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\OrchestrationRunStore::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\WorkflowOrchestrator::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        $this->useLegacySafeSchemaGrammar();

        // (A-1) Nothing here creates `personal_access_tokens` any more: schema changes do not belong in a request. The table comes from the migration
        // 2025_04_30_053513_create_personal_access_tokens_table; if it is missing, token lookups fail closed (401).

        $this->recordScheduledTaskRuns();

        $this->limitSimulationUploads();
    }

    /**
     * `throttle:simulation-assets`: 30 uploads of a 3D model or image a minute for each PERSON (Simulation Learning, CONTRACT-v3 section 8).
     *
     * Named, and keyed here, because the plain `throttle:30,1` keys by `$request->user()`, which is empty on this application's routes - they
     * are authenticated by the bearer token inside their own middleware, not by a guard - so it would fall back to the caller's IP address, and a
     * school or a company behind one address would share one allowance. The key is the token's owner; a request with no usable token (it will be
     * refused a moment later) is keyed by address, so a flood of bad ones cannot spend anyone's allowance.
     */
    private function limitSimulationUploads(): void
    {
        RateLimiter::for('simulation-assets', function (Request $request) {
            $bearer = trim((string) ($request->bearerToken() ?: $request->input('token')));
            $token = $bearer === '' ? null : \App\Support\PersonalAccessTokenResolver::findToken($bearer);

            return Limit::perMinute(30)
                ->by($token ? 'user:' . $token->tokenable_type . ':' . $token->tokenable_id : 'ip:' . $request->ip())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'status' => false,
                    'message' => 'Too many uploads. Wait a minute and try again.',
                    'errors' => ['file' => ['Too many uploads. Wait a minute and try again.']],
                    'problems' => ['Too many uploads. Wait a minute and try again.'],
                ], 429, $headers));
        });
    }

    /**
     * Record every scheduled task run into `g2g_platform_task_runs`.
     *
     * ── WHY HERE AND NOT SIX `->onSuccess()` CALLS IN routes/console.php ─────
     *
     * Those would be six edits that a seventh task added next year would silently not
     * get, and the symptom — that one task shows "never run" forever — looks like a
     * problem with the task rather than with the instrumentation. Listening to the
     * framework's own scheduler events covers everything registered now and everything
     * registered later.
     *
     * There is no EventServiceProvider in this application, so the four listeners are
     * registered here. `RecordScheduledTaskRun` swallows its own failures: a ledger
     * that can break the job it documents is worse than no ledger.
     */
    private function recordScheduledTaskRuns(): void
    {
        Event::listen(ScheduledTaskStarting::class, [RecordScheduledTaskRun::class, 'starting']);
        Event::listen(ScheduledTaskFinished::class, [RecordScheduledTaskRun::class, 'finished']);
        Event::listen(ScheduledTaskFailed::class, [RecordScheduledTaskRun::class, 'failed']);
        Event::listen(ScheduledTaskSkipped::class, [RecordScheduledTaskRun::class, 'skipped']);
        // S1 / SCH: a background run is closed with its real exit code; registered here as well as by listener discovery, a second registration is a no-op on a closed run
        Event::listen(ScheduledBackgroundTaskFinished::class, [RecordScheduledTaskRun::class, 'handleBackgroundFinished']);
    }

    /**
     * Make schema introspection survive MariaDB below 10.2.
     *
     * Laravel asks information_schema for `generation_expression` when it reads
     * a table's columns. That column arrived in MariaDB 10.2, so on an older
     * engine every Schema::hasColumn() / getColumnListing() / getColumns() call
     * - and every Eloquent mass-assignment guard check - dies with
     *
     *   SQLSTATE[42S22]: Unknown column 'generation_expression' in 'field list'
     *
     * One of the two databases this application runs against is MariaDB 10.1.48,
     * and customer deployments run older engines still. The default development
     * database is 10.11, which is why this only ever surfaced as a bug report.
     *
     * The grammar is swapped at connection time rather than per call site:
     * getSchemaBuilder() only installs the default grammar when none is set
     * (MySqlConnection::getSchemaBuilder), so setting ours first wins, and it is
     * inert on any server new enough to have the column.
     *
     * The listener is deliberately narrow - only mysql/mariadb drivers - so a
     * sqlite test connection or a pgsql reporting connection is left alone.
     */
    private function useLegacySafeSchemaGrammar(): void
    {
        $applyGrammar = function ($connection) {
            if (! $connection instanceof Connection) {
                return;
            }

            if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                return;
            }

            $connection->setSchemaGrammar(new LegacyMariaDbSchemaGrammar($connection));
        };

        // Apply to any already-established connections
        foreach (\Illuminate\Support\Facades\DB::getConnections() as $connection) {
            $applyGrammar($connection);
        }

        // Apply to future connections when established
        Event::listen(function (ConnectionEstablished $event) use ($applyGrammar) {
            $applyGrammar($event->connection);
        });
    }
}
