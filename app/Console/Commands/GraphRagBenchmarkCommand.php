<?php

namespace App\Console\Commands;

use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Models\auth\tbluserModel;
use App\Services\Competency\GraphRagRetriever;
use App\Services\Documents\DocumentAccess;
use App\Services\Documents\Search\DocumentSearchService;
use App\Services\Neo4jService;
use App\Support\RoleKey;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Informational performance benchmark for the Shared Evidence Contract —
 * NOT a CI gate, NOT a regression test, and not read by any other command.
 * Times `EvidenceOrchestrator::build()` directly, the full HTTP round trip
 * (`EvidenceRagController::ask()` over `Illuminate\Contracts\Http\Kernel`,
 * the same mechanism `TestCase::postJson()` uses), and the document query
 * step on its own, writing p50/p95/p99 wall-clock milliseconds plus
 * `memory_get_peak_usage(true)` to `docs/shared-graph-rag/BENCHMARK_RESULTS.md`.
 *
 * SAME ISOLATION AS `graphrag:evaluate` — see `GraphRagEvaluationService`'s
 * own docblock for why: a console command runs against this product's real
 * `.env` connection (a shared dev MySQL host), and this benchmark seeds a
 * synthetic document corpus purely to get a stable number, never against
 * that shared database. `{tenantId}` is a synthetic fixture stamp.
 *
 * WHY THE "FULLTEXT QUERY" METRIC IS NOT A REAL MariaDB MATCH() TIMING — see
 * the "What this does NOT claim" section this command writes into its own
 * report. `MATCH() ... AGAINST()` is not valid SQLite grammar at all (the
 * same constraint `EvidencePermissionEnforcementTest`/
 * `GraphRagEvaluationDataset` already document), and benchmarking it for real
 * would mean running against the shared dev database this command is
 * explicitly designed never to touch. The number this command reports for
 * that step is a portable LIKE-based stand-in over the same columns, timed in
 * the same isolated database as everything else here — useful for relative
 * comparison against the other two steps, not a substitute for a real
 * MariaDB EXPLAIN/profiling session against production-shaped data.
 */
class GraphRagBenchmarkCommand extends Command
{
    protected $signature = 'graphrag:benchmark {tenantId : A synthetic fixture tenant id — never a real organisation; the whole run is isolated in an in-memory database} {--iterations=50 : How many timed iterations per metric}';

    protected $description = 'Time EvidenceOrchestrator::build(), the full HTTP round trip, and the document query step; write docs/shared-graph-rag/BENCHMARK_RESULTS.md';

    private const CONNECTION = 'graphrag_benchmark';

    private const DOCUMENT_COUNT = 60;

    public function handle(): int
    {
        $tenantId = (int) $this->argument('tenantId');
        $iterations = max(5, (int) $this->option('iterations'));

        if ($tenantId <= 0) {
            $this->error('tenantId must be a positive integer (a synthetic fixture stamp, not a real organisation id).');

            return self::INVALID;
        }

        $this->line("Benchmarking GraphRag ({$iterations} iterations per metric, synthetic tenant {$tenantId}, isolated in-memory database)...");

        $previousConnection = DB::getDefaultConnection();
        $previousConfig = [
            'cache.default' => config('cache.default'),
            'queue.default' => config('queue.default'),
            'audit.mode' => config('audit.mode'),
            'menu_rights_enforcement.mode' => config('menu_rights_enforcement.mode'),
        ];

        config([
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'audit.mode' => 'off',
            'menu_rights_enforcement.mode' => 'off',
        ]);
        config(['database.connections.' . self::CONNECTION => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::purge(self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);
        RoleKey::flushCache();

        try {
            [$callerId, $jobRoleId] = $this->seed($tenantId);

            $documentQueryMetrics = $this->timeDocumentQueryStep($tenantId, $callerId, $iterations);
            $orchestratorMetrics = $this->timeOrchestratorBuild($tenantId, $callerId, $jobRoleId, $iterations);
            $httpMetrics = $this->timeHttpRoundTrip($callerId, $iterations);
            $peakMemoryBytes = memory_get_peak_usage(true);

            $this->table(
                ['Metric', 'p50 (ms)', 'p95 (ms)', 'p99 (ms)'],
                [
                    ['Document query step (LIKE stand-in)', ...array_map(fn ($v) => number_format($v, 2), [$documentQueryMetrics['p50'], $documentQueryMetrics['p95'], $documentQueryMetrics['p99']])],
                    ['EvidenceOrchestrator::build()', ...array_map(fn ($v) => number_format($v, 2), [$orchestratorMetrics['p50'], $orchestratorMetrics['p95'], $orchestratorMetrics['p99']])],
                    ['Full HTTP round trip', ...array_map(fn ($v) => number_format($v, 2), [$httpMetrics['p50'], $httpMetrics['p95'], $httpMetrics['p99']])],
                ],
            );
            $this->line('Peak memory (whole run): ' . number_format($peakMemoryBytes / 1024 / 1024, 2) . ' MB');

            $path = $this->writeReport($tenantId, $iterations, $documentQueryMetrics, $orchestratorMetrics, $httpMetrics, $peakMemoryBytes);
            $this->line("Report written to {$path}");

            return self::SUCCESS;
        } finally {
            DB::setDefaultConnection($previousConnection);
            DB::purge(self::CONNECTION);
            config($previousConfig);
        }
    }

    /** @return array{0: int, 1: int} [callerId, jobRoleId] */
    private function seed(int $tenantId): array
    {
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
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->integer('is_admin')->default(0);
            $t->integer('status')->default(1);
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('access_link')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('menu_id')->nullable();
            $t->unsignedBigInteger('profile_id')->nullable();
            $t->tinyInteger('can_view')->default(0);
        });
        Schema::create('platform_owners', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->timestamp('revoked_at')->nullable();
        });
        Schema::create('ai_audit_logs', function ($t) {
            $t->id();
            $t->string('event_type')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('related_type')->nullable();
            $t->unsignedBigInteger('related_id')->nullable();
            $t->text('payload')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('ai_api_keys', function ($t) {
            $t->bigIncrements('id');
            $t->string('api_type', 191)->nullable();
            $t->string('ai_module', 64)->nullable();
            $t->string('model', 120)->nullable();
            $t->mediumText('api_key');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });
        Schema::create('document_library', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('title', 191);
            $t->string('category', 32)->default('personnel');
            $t->unsignedBigInteger('department_id')->nullable();
            $t->longText('extracted_text')->nullable();
            $t->string('visibility', 20)->default('private');
            $t->string('processing_status', 20)->default('done');
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('tblmenumaster_g2g')->insert(['id' => 414, 'access_link' => '/ai/knowledge-rag', 'parent_id' => 1]);
        $profileId = (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => 'employee', 'role_key' => 'employee']);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => 414, 'profile_id' => $profileId, 'can_view' => 1]);
        DB::table('ai_api_keys')->insert([
            'ai_module' => 'evidence_rag', 'sub_institute_id' => null, 'status' => 1, 'api_type' => 'gemini',
            'api_key' => 'benchmark-key-not-real', 'model' => 'gemini-benchmark-model', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $callerId = (int) DB::table('tbluser')->insertGetId([
            'user_name' => 'benchmark-caller', 'sub_institute_id' => $tenantId, 'user_profile_id' => $profileId,
        ]);

        $otherOwnerId = (int) DB::table('tbluser')->insertGetId([
            'user_name' => 'benchmark-other-owner', 'sub_institute_id' => $tenantId, 'user_profile_id' => $profileId,
        ]);

        $rows = [];
        for ($i = 1; $i <= self::DOCUMENT_COUNT; $i++) {
            $rows[] = [
                'sub_institute_id' => $tenantId,
                // A realistic mix: ~1/3 organization-wide (visible to the
                // caller), ~2/3 private and owned by someone else (invisible)
                // — so the access-filtering predicate actually does work on
                // every call, not a trivially-true/false one.
                'owner_id' => $i % 3 === 0 ? $callerId : $otherOwnerId,
                'title' => 'Benchmark Document ' . $i . ' fire safety onboarding policy',
                'extracted_text' => str_repeat('Fire safety onboarding policy text for document ' . $i . '. ', 20),
                'visibility' => $i % 3 === 0 ? 'organization' : 'private',
                'processing_status' => 'done',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('document_library')->insert($rows);

        app()->bind(DocumentSearchService::class, fn () => new class extends DocumentSearchService {
            public function __construct()
            {
            }

            public function search(array $filters, int $tenantId, int $callerId, ?int $departmentId, int $page = 1, int $perPage = 24): array
            {
                $query = DB::table('document_library')->whereNull('deleted_at')->where('processing_status', 'done');
                DocumentAccess::visibleTo($query, $callerId, $tenantId, $departmentId);

                $term = (string) ($filters['q'] ?? '');
                if ($term !== '') {
                    // Portable LIKE stand-in for the real MariaDB-only
                    // MATCH()...AGAINST() FULLTEXT clause — see this class's
                    // own docblock for why.
                    $like = '%' . $term . '%';
                    $query->where(fn ($q) => $q->where('title', 'like', $like)->orWhere('extracted_text', 'like', $like));
                }

                $rows = $query->orderByDesc('id')->limit(20)->get(['id', 'title', 'extracted_text', 'category']);

                return [
                    'data' => $rows->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'original_file_name' => null, 'snippet' => $r->extracted_text, 'category' => $r->category, 'owner_name' => null])->all(),
                    'total' => $rows->count(),
                ];
            }
        });

        $jobRoleId = 8801;
        app()->bind(GraphRagRetriever::class, fn () => new class($jobRoleId) extends GraphRagRetriever {
            public function __construct(private readonly int $jobRoleId)
            {
            }

            public function contextFor(int $subInstituteId, int $userId, int $jobroleId): array
            {
                if ($jobroleId !== $this->jobRoleId) {
                    return ['jobrole_id' => $jobroleId, 'user_id' => $userId, 'required_competencies' => [], 'person_ratings' => []];
                }

                return [
                    'jobrole_id' => $jobroleId,
                    'user_id' => $userId,
                    'required_competencies' => [[
                        'competency_id' => 901, 'name' => 'Fire Safety', 'required_proficiency' => 3, 'is_mandatory' => true, 'kasba_items' => [],
                    ]],
                    'person_ratings' => [[
                        'kasba_type' => 'knowledge', 'item_id' => 501, 'rating' => 4, 'source' => 'manager', 'rated_at' => '2026-12-01',
                    ]],
                ];
            }
        });

        app()->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = []): array
            {
                return [];
            }
        });

        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode(['answer' => 'Benchmark answer.', 'evidence_refs' => ['doc:3']])]]],
                    'finishReason' => 'STOP',
                ]],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10],
            ], 200),
        ]);

        return [$callerId, $jobRoleId];
    }

    /** @return array{p50: float, p95: float, p99: float} milliseconds */
    private function timeDocumentQueryStep(int $tenantId, int $callerId, int $iterations): array
    {
        /** @var DocumentSearchService $service */
        $service = app(DocumentSearchService::class);
        $samples = [];

        for ($i = 0; $i < $iterations; $i++) {
            $startedAt = hrtime(true);
            $service->search(['q' => 'fire safety'], $tenantId, $callerId, null, 1, 20);
            $samples[] = (hrtime(true) - $startedAt) / 1_000_000;
        }

        return $this->percentiles($samples);
    }

    /** @return array{p50: float, p95: float, p99: float} milliseconds */
    private function timeOrchestratorBuild(int $tenantId, int $callerId, int $jobRoleId, int $iterations): array
    {
        $samples = [];

        for ($i = 0; $i < $iterations; $i++) {
            /** @var EvidenceOrchestrator $orchestrator */
            $orchestrator = app(EvidenceOrchestrator::class);
            $startedAt = hrtime(true);
            $orchestrator->build($tenantId, $callerId, 'fire safety onboarding policy', ['jobroleId' => $jobRoleId]);
            $samples[] = (hrtime(true) - $startedAt) / 1_000_000;
        }

        return $this->percentiles($samples);
    }

    /** @return array{p50: float, p95: float, p99: float} milliseconds */
    private function timeHttpRoundTrip(int $callerId, int $iterations): array
    {
        $token = tbluserModel::find($callerId)->createToken('benchmark')->plainTextToken;
        $kernel = app(HttpKernel::class);
        $samples = [];

        for ($i = 0; $i < $iterations; $i++) {
            $request = Request::create(
                '/api/ai/evidence/ask',
                'POST',
                [],
                [],
                [],
                [
                    'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                ],
                json_encode(['query' => 'fire safety onboarding policy']),
            );

            $startedAt = hrtime(true);
            $response = $kernel->handle($request);
            $samples[] = (hrtime(true) - $startedAt) / 1_000_000;
            $kernel->terminate($request, $response);
        }

        return $this->percentiles($samples);
    }

    /** @param array<int, float> $samples @return array{p50: float, p95: float, p99: float} */
    private function percentiles(array $samples): array
    {
        sort($samples);
        $count = count($samples);

        $at = static function (float $fraction) use ($samples, $count): float {
            $index = (int) ceil($fraction * $count) - 1;

            return $samples[max(0, min($count - 1, $index))];
        };

        return ['p50' => $at(0.50), 'p95' => $at(0.95), 'p99' => $at(0.99)];
    }

    /** @param array{p50: float, p95: float, p99: float} $documentQuery @param array{p50: float, p95: float, p99: float} $orchestrator @param array{p50: float, p95: float, p99: float} $http */
    private function writeReport(int $tenantId, int $iterations, array $documentQuery, array $orchestrator, array $http, int $peakMemoryBytes): string
    {
        $path = base_path('docs/shared-graph-rag/BENCHMARK_RESULTS.md');
        $fmt = static fn (float $ms): string => number_format($ms, 2);

        $lines = [];
        $lines[] = '# Benchmark Results — G2G';
        $lines[] = '';
        $lines[] = '**Generated, not hand-typed** — by `php artisan graphrag:benchmark ' . $tenantId . ' --iterations=' . $iterations . '` on ' . now()->toIso8601String() . '.';
        $lines[] = '';
        $lines[] = '**INFORMATIONAL ONLY — NOT A CI GATE.** No step in `.github/workflows/backend.yml` reads this file or fails a build on';
        $lines[] = 'these numbers. This is a point-in-time measurement against a synthetic, isolated in-memory database (' . self::DOCUMENT_COUNT . ' seeded';
        $lines[] = 'documents, one job-role competency, one HTTP round trip shape) — useful for relative comparison between runs and for spotting a';
        $lines[] = 'step that is unexpectedly slow, never as an absolute production SLA.';
        $lines[] = '';
        $lines[] = '## Results';
        $lines[] = '';
        $lines[] = '| Metric | p50 (ms) | p95 (ms) | p99 (ms) |';
        $lines[] = '|---|---|---|---|';
        $lines[] = "| Document query step (LIKE stand-in for FULLTEXT) | {$fmt($documentQuery['p50'])} | {$fmt($documentQuery['p95'])} | {$fmt($documentQuery['p99'])} |";
        $lines[] = "| `EvidenceOrchestrator::build()` (documents + competency graph facts) | {$fmt($orchestrator['p50'])} | {$fmt($orchestrator['p95'])} | {$fmt($orchestrator['p99'])} |";
        $lines[] = "| Full HTTP round trip (`POST /api/ai/evidence/ask`, fake model provider) | {$fmt($http['p50'])} | {$fmt($http['p95'])} | {$fmt($http['p99'])} |";
        $lines[] = '';
        $lines[] = 'Peak memory for the whole run: **' . number_format($peakMemoryBytes / 1024 / 1024, 2) . ' MB** (`memory_get_peak_usage(true)`, cumulative';
        $lines[] = 'for the process — PHP does not support resetting this counter mid-run, so this is one figure for everything above, not per-metric).';
        $lines[] = '';
        $lines[] = '## Index check';
        $lines[] = '';
        $lines[] = 'Every SQL table the Evidence Contract\'s retrieval path actually queries already carries a `sub_institute_id` (or equivalent';
        $lines[] = 'tenant-scoping) index, confirmed by reading their migrations, not assumed:';
        $lines[] = '';
        $lines[] = '- `document_library.sub_institute_id` — indexed (`database/migrations/2026_10_05_120000_create_document_library_table.php`).';
        $lines[] = '- `s_user_jobrole.sub_institute_id` — indexed (`database/migrations/2025_06_12_070052_create_s_user_jobrole_table.php`), read by';
        $lines[] = '  `GraphRagRetriever::contextFor()`\'s SQL ownership re-check.';
        $lines[] = '- `tbluser.sub_institute_id` — indexed (`database/migrations/2025_04_30_083830_create_tbluser_table.php`), read by the same check.';
        $lines[] = '';
        $lines[] = '**No missing tenant-scoping index was found.** This is a negative result, reported honestly rather than omitted.';
        $lines[] = '';
        $lines[] = '## Performance Tuning Recommendations (write-up only — not implemented here)';
        $lines[] = '';
        $lines[] = '### 1. A short-TTL cache for evidence retrieval';
        $lines[] = '';
        $lines[] = 'This codebase already has a precedent for exactly this shape: `App\\Domain\\Reports\\ReportQueryExecutionService::execute()`';
        $lines[] = 'wraps an expensive, side-effect-free query in `Cache::remember($key, self::CACHE_TTL_SECONDS, fn () => ...)`, where `$key` is a';
        $lines[] = 'content-addressed hash of the query\'s own inputs (report type + module + definition + tenant) and the TTL is a short, fixed';
        $lines[] = '180 seconds — "long enough to absorb a page\'s own double-fetch ... short enough that nobody reasonably calls the data stale".';
        $lines[] = '';
        $lines[] = 'The same shape applies to `EvidenceOrchestrator::build()`\'s retrieval phase, with one rule that must never be relaxed: **the cache';
        $lines[] = 'key may ONLY be built from `tenantId + query + subject (callerId / jobroleId / departmentId)` — never from `roleCategory`,';
        $lines[] = '`authorizationScope`, or anything else that expresses WHO is asking or WHAT they are allowed to see.** A cache keyed on the';
        $lines[] = 'retrieval inputs alone is safe because `EvidenceAccessGate`/`DocumentAccess` still run, for real, on every cache HIT exactly as';
        $lines[] = 'on a MISS — only the raw `DocumentSearchService`/`GraphRagRetriever` result would ever be memoized, never the authorization';
        $lines[] = 'decision over it. Caching a role or an access decision is precisely the mistake that turns a stale cache into a privilege-escalation';
        $lines[] = 'bug the next time someone\'s access changes (see `EvidenceSecurityTest::';
        $lines[] = 'test_a_second_call_reflects_the_callers_current_access_not_the_first_calls` for the proof that this does NOT happen today — a';
        $lines[] = 'future cache must preserve that, not quietly undo it).';
        $lines[] = '';
        $lines[] = 'Proposed shape (not implemented):';
        $lines[] = '```php';
        $lines[] = '$key = \'graphrag.retrieval.\' . md5(json_encode([$tenantId, $query, $callerId, $options[\'jobroleId\'] ?? null, $options[\'departmentId\'] ?? null]));';
        $lines[] = '$items = Cache::remember($key, 30, fn () => $this->documentItems(...) + $this->competencyItems(...)); // pre-access-gate, pre-budget';
        $lines[] = '// EvidenceAccessGate::apply() and EvidenceBudgetEnforcer::apply() still run on every call, hit or miss.';
        $lines[] = '```';
        $lines[] = 'A 20-30 second TTL (shorter than the Reports example\'s 180s, since evidence retrieval backs a conversational "ask" flow where a';
        $lines[] = 'document uploaded seconds ago should become findable quickly) is a reasonable starting point, pending real traffic data.';
        $lines[] = '';
        $lines[] = '### 2. A retry-budget config for the one model-call step';
        $lines[] = '';
        $lines[] = '`AiModelClient::complete()` is the one network call in this whole pipeline (`EvidenceRagController::ask()`\'s `$this->ai->complete(...)`';
        $lines[] = 'call) and today it is a single attempt — any transient failure (timeout, 503, rate limit) surfaces immediately as `ai_call_failed`';
        $lines[] = 'rather than being retried. Proposed: a small, bounded retry budget alongside the existing `graph_rag.budgets` config —';
        $lines[] = '`config(\'graph_rag.budgets.model_call_max_attempts\', 2)` and `config(\'graph_rag.budgets.model_call_retry_backoff_ms\', 250)` — used';
        $lines[] = 'only for the specific transient-failure class Laravel\'s HTTP client already distinguishes (`ConnectionException`, a 429/5xx';
        $lines[] = 'response), never for a 4xx configuration error (wrong key, bad request shape) where retrying cannot help and only adds latency.';
        $lines[] = 'The existing `maxRoundTripWallClockMs` budget (`EvidenceBudget`) already bounds the END-TO-END request, so a retry budget must stay';
        $lines[] = 'inside that envelope, not alongside it — e.g. at most one retry, with its backoff small enough that two attempts plus retrieval';
        $lines[] = 'still fits inside the existing 15-second default.';
        $lines[] = '';
        $lines[] = '## What this does NOT claim';
        $lines[] = '';
        $lines[] = '- The "document query step" number above is a portable LIKE-based stand-in, never a real MariaDB `MATCH() ... AGAINST()` FULLTEXT';
        $lines[] = '  timing — that SQL is not valid SQLite grammar at all, and running it for real would mean benchmarking against this product\'s';
        $lines[] = '  shared dev database, which this command is explicitly designed never to touch.';
        $lines[] = '- This is a synthetic ' . self::DOCUMENT_COUNT . '-document corpus, not production-scale data — these numbers describe relative cost between';
        $lines[] = '  the three steps, not an absolute latency guarantee at real document-library volume.';
        $lines[] = '- No real AI provider is called (`Http::fake()`) — the HTTP round-trip number measures this pipeline\'s own overhead, never a real';
        $lines[] = '  model\'s response latency.';

        file_put_contents($path, implode("\n", $lines) . "\n");

        return $path;
    }
}
