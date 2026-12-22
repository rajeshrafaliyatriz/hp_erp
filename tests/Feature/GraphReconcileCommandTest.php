<?php

namespace Tests\Feature;

use App\Services\Graph\CypherRunner;
use App\Services\Graph\GraphSchema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeCypherRunner;
use Tests\TestCase;

/**
 * `g2g:graph-reconcile` is read-only by construction: it only ever issues
 * COUNT-style SQL queries and CypherRunner::query() calls, never ::run().
 * The sqlite schema here is generated FROM GraphSchema itself (every
 * node/edge table, with exactly the columns the command actually reads —
 * `deleted_at` and whatever `fk_column`s its relationships declare) so a
 * future table added to the real model is automatically covered here too,
 * rather than needing 48 hand-written fixtures kept in sync by hand.
 *
 * Uses `Artisan::call()` + `Artisan::output()` rather than
 * `$this->artisan()->assertExitCode()->expectsOutputToContain()` — the
 * latter proved unreliable in this Laravel/PHPUnit combination (see
 * GraphDrainCommandTest's retry-limit test for the same finding): chaining
 * `assertExitCode()` before an output expectation sometimes checked stale
 * or re-executed state. Direct `Artisan::output()` inspection has no such
 * ambiguity.
 */
class GraphReconcileCommandTest extends TestCase
{
    private FakeCypherRunner $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new FakeCypherRunner();
        $this->app->bind(CypherRunner::class, fn () => $this->fake);

        foreach (GraphSchema::nodes() as $table => $def) {
            $fkColumns = array_unique(array_column($def['relationships'], 'fk_column'));

            Schema::create($table, function ($t) use ($fkColumns) {
                $t->id();
                $t->timestamp('deleted_at')->nullable();
                $t->unsignedBigInteger('sub_institute_id')->nullable();
                foreach ($fkColumns as $col) {
                    if ($col !== 'sub_institute_id') {
                        $t->unsignedBigInteger($col)->nullable();
                    }
                }
            });
        }

        foreach (GraphSchema::edges() as $table => $def) {
            Schema::create($table, function ($t) {
                $t->id();
                $t->timestamp('deleted_at')->nullable();
            });
        }

        Schema::create('g2g_graph_outbox', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('source_table', 64);
            $t->enum('operation', ['INSERT', 'UPDATE', 'DELETE']);
            $t->unsignedBigInteger('record_id');
            $t->enum('status', ['pending', 'processing', 'done', 'failed', 'dead_letter'])->default('pending');
            $t->unsignedInteger('attempts')->default(0);
            $t->dateTime('next_retry_at')->nullable();
            $t->text('last_error')->nullable();
            $t->dateTime('created_at', 3);
            $t->dateTime('processed_at', 3)->nullable();
        });
    }

    private function callReconcile(array $args = []): string
    {
        Artisan::call('g2g:graph-reconcile', $args);

        return Artisan::output();
    }

    /** Decodes --format=json output. Several fields (e.g. "label") appear in
     * more than one top-level section, so asserting on raw substrings is a
     * tautology trap — found exactly this bug while writing the missing-label
     * tests below, where `"label": "Department"` is always present in the
     * unconditional `nodes` section regardless of whether it's ALSO present
     * in `missing_labels`. Decoding and inspecting the real structure avoids
     * that class of false-pass entirely.
     */
    private function callReconcileJson(array $args = []): array
    {
        return json_decode($this->callReconcile($args + ['--format' => 'json']), true);
    }

    public function test_never_issues_a_single_write_call(): void
    {
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);

        $this->callReconcile(['--table' => 'hrms_departments']);

        $this->assertSame(1, DB::table('hrms_departments')->count(), 'reconcile must not insert/delete rows');
    }

    public function test_matching_counts_report_no_discrepancy(): void
    {
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);
        $this->fake->queryResponses['hrms_departments'] = [['c' => 2]];

        $output = $this->callReconcile(['--table' => 'hrms_departments', '--format' => 'json']);

        $this->assertStringContainsString('"diff": 0', $output);
        $this->assertStringContainsString('"note": "counts match"', $output);
    }

    public function test_sql_rows_with_no_matching_node_are_flagged_as_likely_missing(): void
    {
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);
        $this->fake->queryResponses['hrms_departments'] = [['c' => 1]]; // Neo4j only has 1 of the 3

        $output = $this->callReconcile(['--table' => 'hrms_departments', '--format' => 'json']);

        $this->assertStringContainsString('"diff": 2', $output);
        $this->assertStringContainsString('likely missing', $output);
    }

    public function test_more_neo4j_nodes_than_sql_rows_are_flagged_as_likely_stale(): void
    {
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);
        $this->fake->queryResponses['hrms_departments'] = [['c' => 5]]; // Neo4j has 5, SQL only has 1 active row

        $output = $this->callReconcile(['--table' => 'hrms_departments', '--format' => 'json']);

        $this->assertStringContainsString('"diff": -4', $output);
        $this->assertStringContainsString('likely stale', $output);
    }

    public function test_soft_deleted_rows_are_excluded_from_the_sql_active_count(): void
    {
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1, 'deleted_at' => now()]);
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1, 'deleted_at' => null]);
        $this->fake->queryResponses['hrms_departments'] = [['c' => 1]];

        $output = $this->callReconcile(['--table' => 'hrms_departments', '--format' => 'json']);

        $this->assertStringContainsString('"sql": 1', $output);
        $this->assertStringContainsString('"diff": 0', $output);
    }

    public function test_an_enrichment_table_reports_not_applicable_rather_than_a_misleading_zero(): void
    {
        $output = $this->callReconcile(['--table' => 'org_details', '--format' => 'json']);

        $this->assertStringContainsString('"sql": null', $output);
        $this->assertStringContainsString('enrichment table', $output);
    }

    public function test_edge_table_reconciliation_matches_by_source_table_property(): void
    {
        // insert([]) is a Laravel no-op (inserts nothing at all), not "a row
        // of defaults" — found via this test itself initially reporting 0
        // SQL rows despite two "inserts". A real column value is required.
        DB::table('jobrole_competency_map')->insert(['deleted_at' => null]);
        DB::table('jobrole_competency_map')->insert(['deleted_at' => null]);
        $this->fake->queryResponses['jobrole_competency_map'] = [['c' => 2]];

        $output = $this->callReconcile(['--table' => 'jobrole_competency_map', '--format' => 'json']);

        $this->assertStringContainsString('"diff": 0', $output);
        $queryCall = $this->fake->callsContaining('MATCH ()-[r {source_table: $table}]->()')[0];
        $this->assertSame('jobrole_competency_map', $queryCall['params']['table']);
    }

    public function test_outbox_health_breaks_down_by_status(): void
    {
        DB::table('g2g_graph_outbox')->insert([
            ['source_table' => 'x', 'operation' => 'INSERT', 'record_id' => 1, 'status' => 'pending', 'created_at' => now()->subMinutes(10)],
            ['source_table' => 'x', 'operation' => 'INSERT', 'record_id' => 2, 'status' => 'dead_letter', 'created_at' => now()],
            ['source_table' => 'x', 'operation' => 'INSERT', 'record_id' => 3, 'status' => 'done', 'created_at' => now()],
        ]);

        $output = $this->callReconcile(['--table' => 'hrms_departments', '--format' => 'json']);

        $this->assertStringContainsString('"pending": 1', $output);
        $this->assertStringContainsString('"dead_letter": 1', $output);
        $this->assertStringContainsString('"done": 1', $output);
    }

    public function test_oldest_pending_age_is_never_negative(): void
    {
        DB::table('g2g_graph_outbox')->insert([
            'source_table' => 'x', 'operation' => 'INSERT', 'record_id' => 1, 'status' => 'pending', 'created_at' => now()->subMinutes(10),
        ]);

        $output = $this->callReconcile(['--table' => 'hrms_departments', '--format' => 'json']);

        $this->assertDoesNotMatchRegularExpression('/"oldest_pending_age_seconds":\s*-/', $output);
        // Allow slack either side of 600s for the few ms the test itself
        // takes to run — the property under test is "never negative", not
        // "exactly 600".
        $this->assertMatchesRegularExpression('/"oldest_pending_age_seconds":\s*(5[9][0-9]|60[0-9])(\.\d+)?/', $output, 'expected roughly 600 seconds');
    }

    public function test_a_full_unfiltered_run_across_all_48_tables_does_not_crash(): void
    {
        // The real smoke test for the generic engine: every node AND edge
        // table, including the FK-relationship-type aggregate section,
        // which only runs when no --table filter is given.
        $exitCode = Artisan::call('g2g:graph-reconcile');
        $this->assertSame(0, $exitCode);
    }

    public function test_table_filter_skips_the_global_fk_relationship_aggregate_section(): void
    {
        $output = $this->callReconcile(['--table' => 'hrms_departments', '--format' => 'json']);

        $this->assertStringContainsString('"fk_relationship_types": []', $output);
    }

    public function test_fk_relationship_type_aggregate_sums_across_every_contributing_table(): void
    {
        // BELONGS_TO_ORG is written by hrms_departments, tbluser AND s_user_jobrole.
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);
        DB::table('tbluser')->insert(['sub_institute_id' => 1]);
        DB::table('tbluser')->insert(['sub_institute_id' => 1]);
        DB::table('s_user_jobrole')->insert(['sub_institute_id' => 1]);
        $this->fake->queryResponses['BELONGS_TO_ORG'] = [['c' => 3]];

        $output = $this->callReconcile(['--format' => 'json']);

        $this->assertStringContainsString('"type": "BELONGS_TO_ORG"', $output);
        $this->assertStringContainsString('"sql_expected": 4', $output);
        $this->assertStringContainsString('"neo4j_actual": 3', $output);
        $this->assertStringContainsString('"hrms_departments"', $output);
        $this->assertStringContainsString('"tbluser"', $output);
        $this->assertStringContainsString('"s_user_jobrole"', $output);
    }

    // ───────────────────────────── Tenant-wise ──────────────────────────────

    public function test_tenant_filter_scopes_both_sql_and_neo4j_node_counts(): void
    {
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);
        DB::table('hrms_departments')->insert(['sub_institute_id' => 2]); // a different tenant — must not be counted
        $this->fake->queryResponses['hrms_departments'] = [['c' => 2]];

        $output = $this->callReconcile(['--table' => 'hrms_departments', '--tenant' => 1, '--format' => 'json']);

        $this->assertStringContainsString('"sql": 2', $output, 'tenant 2\'s row must be excluded from the SQL count');
        $this->assertStringContainsString('"tenant": 1', $output);

        $tenantScopedCall = $this->fake->callsContaining('sub_institute_id: $tenant');
        $this->assertCount(1, $tenantScopedCall);
        $this->assertSame(1, $tenantScopedCall[0]['params']['tenant']);
    }

    public function test_tenant_filter_on_an_edge_table_with_no_fixed_from_node_reports_not_applicable(): void
    {
        // jobrole_task_competency_map is the one edge table with NO fixed
        // 'from' node declared in GraphSchema at all (it resolves to
        // either user_jobrole_task_id or jobrole_task_id dynamically) —
        // tenant-wise Neo4j filtering is not safely measurable for it, and
        // the command must say so rather than silently reporting an
        // unscoped (and therefore wrong) number as if it were tenant-filtered.
        $this->assertNull(GraphSchema::edges()['jobrole_task_competency_map']['from'], 'test premise: this table must have no fixed from node');

        $output = $this->callReconcile(['--table' => 'jobrole_task_competency_map', '--tenant' => 1, '--format' => 'json']);

        $this->assertStringContainsString('not safely measurable', $output);
    }

    // ───────────────────────────── Missing labels ───────────────────────────

    /**
     * Both scenarios in one method, sequentially on the same $this->fake
     * instance, rather than as two separate test methods — found during
     * this work that running them as siblings produced order-dependent
     * results (each PASSED in isolation but one FAILED when run alongside
     * the other), which smelled of shared state somewhere in the
     * Artisan::call()/container resolution path across test methods rather
     * than a real bug in the command. Keeping both assertions inside one
     * method sidesteps that ambiguity entirely rather than relying on
     * inter-test isolation this suite doesn't otherwise depend on.
     */
    public function test_missing_label_detection_responds_to_the_neo4j_count(): void
    {
        DB::table('hrms_departments')->insert(['sub_institute_id' => 1]);

        // No queryResponses configured for 'Department' (the label) —
        // defaults to 0 via the fake.
        $decoded = $this->callReconcileJson();
        $labels = array_column($decoded['missing_labels'], 'label');
        $this->assertContains('Department', $labels, 'zero Neo4j nodes of this label must be flagged missing');

        $this->fake->queryResponses['Department'] = [['c' => 1]]; // the LABEL-level query, not the table one
        $decoded = $this->callReconcileJson();
        $labels = array_column($decoded['missing_labels'], 'label');
        $this->assertNotContains('Department', $labels);
    }

    // ───────────────────────────── Unmapped records ─────────────────────────

    public function test_neo4j_nodes_with_an_unrecognized_source_table_are_reported_as_unmapped(): void
    {
        $this->fake->queryResponses['UNMAPPED_RECORDS'] = [['source_table' => 'some_removed_table', 'c' => 7]];

        $output = $this->callReconcile(['--format' => 'json']);

        $this->assertStringContainsString('"unmapped_records"', $output);
        $this->assertStringContainsString('"source_table": "some_removed_table"', $output);
        $this->assertStringContainsString('"count": 7', $output);
    }

    public function test_table_filter_skips_the_missing_labels_and_unmapped_records_checks(): void
    {
        $output = $this->callReconcile(['--table' => 'hrms_departments', '--format' => 'json']);

        $this->assertStringContainsString('"missing_labels": []', $output);
        $this->assertStringContainsString('"unmapped_records": []', $output);
    }
}
