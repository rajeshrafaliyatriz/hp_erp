<?php

namespace Tests\Feature;

use App\Services\Graph\CypherRunner;
use Tests\Support\FakeCypherRunner;
use Tests\TestCase;

/**
 * Proves the rollback command's safety properties directly against its
 * actual Cypher — not just that it "feels" safe from reading the code.
 */
class EbCrossRefRollbackCommandTest extends TestCase
{
    private FakeCypherRunner $fake;

    protected function setUp(): void
    {
        parent::setUp();

        // FakeCypherRunner's query() keys canned responses by table/type/label
        // in $params, none of which this command's params use (it always
        // passes the same product/tables/version/prefix filter) — so both
        // the node and edge preview queries fall through to its generic
        // default response. That's fine here: these tests assert on the
        // Cypher/params actually SENT, not on realistic preview output.
        $this->fake = new FakeCypherRunner();
        $this->app->bind(CypherRunner::class, fn () => $this->fake);
    }

    public function test_default_invocation_only_previews_never_calls_run(): void
    {
        $this->artisan('g2g:eb-crossref-rollback')->assertSuccessful();

        // query() is read-only (FakeCypherRunner records both the same way,
        // so assert on the actual Cypher verb instead of the call count).
        foreach ($this->fake->calls as $call) {
            $this->assertStringNotContainsStringIgnoringCase('DELETE', $call['cypher'], 'preview must never issue a DELETE');
        }
    }

    public function test_execute_without_confirm_is_refused_and_deletes_nothing(): void
    {
        $this->artisan('g2g:eb-crossref-rollback --execute')->assertFailed();

        foreach ($this->fake->calls as $call) {
            $this->assertStringNotContainsStringIgnoringCase('DELETE', $call['cypher']);
        }
    }

    public function test_execute_with_confirm_deletes_relationships_before_nodes_with_the_full_ownership_filter(): void
    {
        $this->artisan('g2g:eb-crossref-rollback --execute --confirm')->assertSuccessful();

        $deleteCalls = array_values(array_filter($this->fake->calls, fn ($c) => str_contains($c['cypher'], 'DELETE')));
        $this->assertCount(2, $deleteCalls, 'exactly one relationship-delete and one node-delete statement');

        // Relationship delete runs first, is a plain DELETE (never DETACH —
        // must not be able to remove a node even by accident), and filters
        // on source_product + source_table only (relationships have no uid).
        $this->assertStringContainsString('DELETE r', $deleteCalls[0]['cypher']);
        $this->assertStringNotContainsStringIgnoringCase('DETACH', $deleteCalls[0]['cypher']);
        $this->assertSame('enterprise_brain', $deleteCalls[0]['params']['product']);
        $this->assertSame(
            ['hpbrain_signals', 'hpbrain_evidence', 'hpbrain_reasoning_steps', 'hpbrain_entity_mappings'],
            $deleteCalls[0]['params']['tables']
        );

        // Node delete runs second, uses the full 4-condition filter
        // including the schema version and the eb: uid prefix.
        $this->assertStringContainsString('DETACH DELETE n', $deleteCalls[1]['cypher']);
        $this->assertStringContainsString('source_schema_version', $deleteCalls[1]['cypher']);
        $this->assertStringContainsString('uid STARTS WITH', $deleteCalls[1]['cypher']);
        $this->assertSame('hpbrain-v1', $deleteCalls[1]['params']['version']);
        $this->assertSame('eb:', $deleteCalls[1]['params']['prefix']);
    }
}
