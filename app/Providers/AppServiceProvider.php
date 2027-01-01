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
        // Laravel 12 does not fill a constructor parameter that has a default: without this binding the AI engine
        // gets null for its course, QA, change and task agents and silently falls back to counting tables.
        // Every caller of the task agent gets the shared engine unless AI_TASK_ENGINE=classic.
        $this->app->bind(\App\Domain\AI\ModuleAutomation\G2gTaskAgent::class, static function ($app) {
            $class = config('ai.agent.task_engine') === 'universal'
                ? \App\Domain\AI\ModuleAutomation\G2gUniversalTaskAgent::class
                : \App\Domain\AI\ModuleAutomation\G2gTaskAgent::class;

            return $app->build($class);
        });

        $this->app->bind(\App\Domain\AI\ModuleAutomation\G2gEngine::class, static function ($app) {
            $ns = 'App\\Domain\\AI\\ModuleAutomation\\';

            return new \App\Domain\AI\ModuleAutomation\G2gEngine(
                $app->make($ns . 'G2gModuleCatalogue'),
                $app->make($ns . 'G2gRequirementRouter'),
                $app->make($ns . 'G2gAutomationService'),
                $app->make($ns . 'G2gAutomationStore'),
                $app->make(\App\Domain\AI\Orchestration\CentralAgentRegistry::class),
                courses: $app->make($ns . 'G2gCourseIntent'),
                qa: $app->make($ns . 'G2gQaTester'),
                changes: $app->make($ns . 'G2gChangeService'),
                tasks: $app->make($ns . 'G2gTaskAgent'),
                intent: $app->make($ns . 'G2gIntent'),
                understanding: $app->make($ns . 'G2gUnderstanding'),
            );
        });

        // One SchemaCache per request, so its memoised table/column probes are shared
        // by every AI class that asks — see SchemaCache for why Schema::hasColumn() is
        // not used (it crashes on the live MariaDB 10.1).
        $this->app->scoped(\App\Domain\AI\Support\SchemaCache::class);

        // One credential resolver per request: its memo is dropped whenever connector settings are saved, and no secret is ever cached across requests.
        $this->app->scoped(\App\Domain\Signals\Connectors\ConnectorCredentialResolver::class);

        // Discovered data sources are worked out once per request: the module list, prefixes and
        // table specs are cached underneath, but the catalogue asks for its definitions many times.
        $this->app->scoped(\App\Domain\AI\Discovery\DiscoveredSources::class);

        // G2gGraphProjector depends on the CypherRunner interface (not
        // Neo4jService directly) so its tests can bind a fake that records
        // calls instead of opening a real Bolt connection — see
        // GraphControllerTenantIsolationTest for why Neo4jService itself
        // can't be faked this cleanly (its constructor always builds a real
        // client, with no seam to inject one).
        $this->app->bind(\App\Services\Graph\CypherRunner::class, \App\Services\Graph\Neo4jCypherRunner::class);

        $this->bindGraphHealthGovernance();

        // Finding contract — same "bind the composite, resolve each member via
        // the container" pattern K-12's sibling AiServiceProvider uses for its
        // own FindingComposer binding.
        $this->app->bind(\App\Domain\Intelligence\Findings\FindingComposer::class, fn ($app) => new \App\Domain\Intelligence\Findings\FindingComposer([
            $app->make(\App\Domain\Intelligence\Findings\Sources\CompetencyRelationshipCandidateFindingSource::class),
            $app->make(\App\Domain\Intelligence\Findings\Sources\GraphHealthProposalFindingSource::class),
            // B2 — root cause / pattern / future-risk, added once G2G's own
            // CompetencyGap* engines existed, same composite-binding pattern.
            $app->make(\App\Domain\Intelligence\Findings\Sources\CompetencyGapRootCauseFindingSource::class),
            $app->make(\App\Domain\Intelligence\Findings\Sources\CompetencyGapPatternFindingSource::class),
            $app->make(\App\Domain\Intelligence\Findings\Sources\CompetencyGapFutureRiskFindingSource::class),
            // The real gap closed 2026-12-31: the other 5 sources above never touched
            // InsightService/DetectorRegistry's 21 HR/Commercial/Platform/Cross detectors,
            // so an Insight never reached this contract before.
            $app->make(\App\Domain\Intelligence\Findings\Sources\InsightDetectorFindingSource::class),
        ], $app->make(\App\Domain\Intelligence\Findings\FindingSufficiency::class), $app->make(\App\Domain\Intelligence\Findings\FindingClassifier::class)));
    }

    /**
     * Epic 6 (Knowledge Graph Health) container wiring.
     *
     * `GraphGovernanceRepositoryInterface` is a plain bind — one real
     * implementation, no seam needed beyond what tests already get by
     * constructing `GraphChangeGovernanceService` directly with a mock.
     *
     * `GraphRecommendationAiAdvisorInterface` is the one EB left unbound
     * (dead code — its `GraphRecommendationEngine::$aiAdvisor` constructor
     * parameter always resolved to its own `null` default, since nothing
     * ever bound the interface). Bound here instead, conditional on
     * whether AI is actually configured for this platform — reusing the
     * SAME two checks `App\Domain\AI\Support\AiModelClient::complete()`
     * itself performs before deciding whether to throw
     * `AiNotConfiguredException` (`ProviderCatalog::isDriveable()` +
     * `ResolvedAiConfiguration::hasKey()`), not a new "isConfigured()" check
     * invented for this card. This is the same gateway
     * `App\Http\Controllers\AI\EvidenceRagController` already calls for the
     * Graph RAG epic.
     *
     * The configured-vs-not decision is made once, at bind time, from the
     * platform/env-level credential (no institute named yet — deciding
     * WHETHER to wire a completer at all does not need one). The
     * institute actually used for the completion call itself is resolved
     * LAZILY, inside the completer closure, from the current request's
     * `AiRequestScope` (the same scope `AiContextHydrator` puts on every
     * `/api/ai` request) — so the one-time "is anything configured"
     * decision does not leak a stale institute into every later call.
     * `LlmGraphRecommendationAdvisor::advise()` already wraps the
     * completer call in try/catch(Throwable), so a missing scope (e.g. a
     * console context) or a mid-flight provider failure falls back to the
     * deterministic, `ai_enhanced: false` shape rather than crashing.
     */
    private function bindGraphHealthGovernance(): void
    {
        $this->app->bind(
            \App\Domain\Graph\Health\GraphGovernanceRepositoryInterface::class,
            \App\Domain\Graph\Health\EloquentGraphGovernanceRepository::class
        );

        $this->app->bind(\App\Domain\Graph\Health\GraphRecommendationAiAdvisorInterface::class, function ($app) {
            $moduleKey = 'graph_health_recommendation_advisor';

            try {
                $configuration = $app->make(\App\Domain\AI\Configuration\AiConfigurationResolver::class);
                $providers = $app->make(\App\Domain\AI\Configuration\ProviderCatalog::class);
                $resolved = $configuration->resolve($moduleKey, null);
                $configured = $providers->isDriveable($resolved->provider) && $resolved->hasKey();
            } catch (\Throwable) {
                $configured = false;
            }

            if (! $configured) {
                return new \App\Domain\Graph\Health\LlmGraphRecommendationAdvisor(null);
            }

            $ai = $app->make(\App\Domain\AI\Support\AiModelClient::class);

            $completer = function (string $prompt) use ($app, $ai, $moduleKey): string {
                $institute = null;

                if ($app->bound('request')) {
                    $scope = $app->make('request')->attributes->get('ai_scope');
                    $institute = $scope instanceof \App\Services\Ai\AiRequestScope ? $scope->selectedInstituteId : null;
                }

                $completion = $ai->complete(
                    $moduleKey,
                    [['role' => 'user', 'content' => $prompt]],
                    ['json' => true, 'max_tokens' => 1200],
                    $institute
                );

                return $completion->text;
            };

            return new \App\Domain\Graph\Health\LlmGraphRecommendationAdvisor($completer);
        });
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
        $this->limitBookingPage();

        // A switched-on course autopilot must work without anyone starting a scheduler: after each web response, see whether one is due.
        // Never in the console or in tests, never allowed to break a request.
        if (! $this->app->runningInConsole() && ! $this->app->runningUnitTests()) {
            $this->app->terminating(static function (): void {
                try {
                    app(\App\Services\Lms\Builder\G2gAutopilotNudge::class)->run();
                } catch (\Throwable) {
                    // the nudge is a convenience; a failure here must never reach the person
                }
                try {
                    app(\App\Domain\AI\ModuleAutomation\G2gTaskAgentsNudge::class)->run();
                } catch (\Throwable) {
                    // same: switched-on task agents, never the person's problem
                }
            });
        }
    }

    /**
     * `throttle:booking-read` and `throttle:booking-write`: the public "Book a call" page (31 Dec 2026). Named so each has its own counter (two plain `throttle:N,M` on one request share the caller's single key and
     * count it twice) and so a refusal answers in the page's own envelope, `{ success, message, code, data }`, with `code: "rate_limited"`, which the page reads.
     */
    private function limitBookingPage(): void
    {
        $answer = fn (Request $request, array $headers) => response()->json(['success' => false, 'message' => 'Too many tries. Please wait a minute and try again.', 'code' => 'rate_limited', 'data' => null], 429, $headers);
        RateLimiter::for('booking-read', fn (Request $request) => Limit::perMinute(60)->by('booking-read:' . $request->ip())->response($answer));
        RateLimiter::for('booking-write', fn (Request $request) => Limit::perMinute(12)->by('booking-write:' . $request->ip())->response($answer));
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
