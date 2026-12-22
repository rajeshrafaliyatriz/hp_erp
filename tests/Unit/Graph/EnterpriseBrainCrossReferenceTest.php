<?php

namespace Tests\Unit\Graph;

use App\Domain\AI\Support\SchemaCache;
use App\Domain\KnowledgeGraph\Adapters\CrossRefEdge;
use App\Domain\KnowledgeGraph\Adapters\CrossRefRecord;
use App\Domain\KnowledgeGraph\Adapters\EnterpriseBrainGraphAdapter;
use App\Domain\KnowledgeGraph\GraphPathTemplates;
use App\Services\Graph\G2gGraphProjector;
use App\Services\Graph\GraphSchema;
use Tests\Support\FakeCypherRunner;
use Tests\TestCase;

/**
 * Structural + write-path checks for the Enterprise Brain cross-reference
 * layer, mirroring GraphSchemaTest/G2gGraphProjectorTest's own "safe local
 * verification" style — a FakeCypherRunner records what Cypher would have
 * run, no live Neo4j connection.
 */
class EnterpriseBrainCrossReferenceTest extends TestCase
{
    public function test_cross_reference_labels_are_registered_without_disturbing_the_48_table_universe(): void
    {
        $this->assertSame(
            ['EbSignal', 'EbEvidence', 'EbReasoningStep', 'EbEntityMapping'],
            array_keys(GraphSchema::crossReferenceLabels())
        );

        foreach (GraphSchema::crossReferenceLabels() as $label => $touchpoint) {
            $this->assertTrue(GraphSchema::knowsLabel($label));
            $this->assertTrue(GraphSchema::isCrossReferenceLabel($label));
            $this->assertSame($touchpoint, GraphSchema::touchpointForLabel($label));
            $this->assertSame(GraphSchema::FAMILY_ENTERPRISE_BRAIN, GraphSchema::family($label));
            // The whole point: these 4 labels must never appear in the
            // trigger/outbox/backfill/reconcile universe.
            $this->assertArrayNotHasKey($label, array_flip(array_column(GraphSchema::nodes(), 'label')));
        }

        $this->assertContains(GraphSchema::FAMILY_ENTERPRISE_BRAIN, GraphSchema::families());
        $this->assertSame(
            array_keys(GraphSchema::crossReferenceLabels()),
            GraphSchema::labelsForFamily(GraphSchema::FAMILY_ENTERPRISE_BRAIN)
        );

        foreach (['ABOUT', 'EVIDENCE_FOR', 'REASONING_FOR'] as $type) {
            $this->assertTrue(GraphSchema::knowsRelationship($type));
        }

        $this->assertFalse(GraphSchema::isCrossReferenceLabel('Person'), 'a real G2G label must not be mistaken for a cross-reference one');
    }

    public function test_upsert_cross_reference_node_merges_on_the_eb_prefixed_uid_with_provenance_stamped(): void
    {
        $fake = new FakeCypherRunner();
        $projector = new G2gGraphProjector($fake);

        $record = new CrossRefRecord('EbSignal', 'b6f1-uuid', 42, ['signalId' => 'b6f1-uuid', 'relatedEntityType' => 'Person']);

        $projector->upsertCrossReferenceNode($record, 'hpbrain_signals', 'enterprise_brain', 'hpbrain-v1');

        $calls = $fake->callsContaining('MERGE (n:G2gNode:EbSignal');
        $this->assertCount(1, $calls);

        $params = $calls[0]['params'];
        $this->assertSame('eb:EbSignal:42:b6f1-uuid', $params['uid']);
        $this->assertSame(42, $params['props']['sub_institute_id']);
        $this->assertSame('hpbrain_signals', $params['props']['source_table']);
        $this->assertSame('b6f1-uuid', $params['props']['source_pk']);
        $this->assertSame('enterprise_brain', $params['props']['source_product']);
        $this->assertSame('hpbrain-v1', $params['props']['source_schema_version']);
        $this->assertArrayHasKey('synced_at', $params['props']);
    }

    public function test_upsert_cross_reference_node_with_no_tenant_gets_the_global_uid_and_null_sub_institute_id(): void
    {
        $fake = new FakeCypherRunner();
        $projector = new G2gGraphProjector($fake);

        $record = new CrossRefRecord('EbEntityMapping', '7', null, ['tenantScope' => '*']);

        $projector->upsertCrossReferenceNode($record, 'hpbrain_entity_mappings', 'enterprise_brain', 'hpbrain-v1');

        $calls = $fake->callsContaining('MERGE (n:G2gNode:EbEntityMapping');
        $this->assertSame('eb:EbEntityMapping:global:7', $calls[0]['params']['uid']);
        $this->assertNull($calls[0]['params']['props']['sub_institute_id']);
    }

    public function test_an_about_edge_links_to_the_pre_existing_g2g_node_not_a_duplicate(): void
    {
        $fake = new FakeCypherRunner();
        $projector = new G2gGraphProjector($fake);

        $record = new CrossRefRecord(
            'EbSignal',
            'sig-1',
            9,
            ['signalId' => 'sig-1'],
            [new CrossRefEdge('ABOUT', 'Person', '501', 'g2g')]
        );

        $projector->upsertCrossReferenceNode($record, 'hpbrain_signals', 'enterprise_brain', 'hpbrain-v1');

        $edgeCalls = $fake->callsContaining('r:ABOUT');
        $this->assertNotEmpty($edgeCalls);

        $merge = array_values(array_filter($edgeCalls, fn ($c) => str_contains($c['cypher'], 'MERGE (a')))[0];
        $this->assertSame('eb:EbSignal:9:sig-1', $merge['params']['fromUid']);
        // The target uses G2G's OWN g2g: uid scheme and this record's tenant —
        // the same node ContextGraphController::resolveKgAnchor() already
        // resolves, never a new eb:-prefixed duplicate of a Person.
        $this->assertSame('g2g:Person:9:501', $merge['params']['toUid']);
        // The relationship itself carries the same ownership stamp as the
        // node — required so a rollback/reconciliation query can identify
        // this integration's edges from their OWN properties, not by
        // inferring ownership from which node they happen to touch.
        $this->assertSame('enterprise_brain', $merge['params']['props']['source_product']);
        $this->assertSame('hpbrain-v1', $merge['params']['props']['source_schema_version']);
    }

    public function test_a_tenant_less_record_cannot_be_linked_to_a_g2g_node_and_is_skipped_not_guessed(): void
    {
        $fake = new FakeCypherRunner();
        $projector = new G2gGraphProjector($fake);

        $record = new CrossRefRecord(
            'EbEntityMapping',
            '7',
            null,
            ['tenantScope' => '*'],
            [new CrossRefEdge('ABOUT', 'Person', '501', 'g2g')]
        );

        $projector->upsertCrossReferenceNode($record, 'hpbrain_entity_mappings', 'enterprise_brain', 'hpbrain-v1');

        $this->assertEmpty($fake->callsContaining('r:ABOUT'), 'a null-tenant record must never produce a g2g-targeted edge');
    }

    public function test_delete_cross_reference_record_matches_by_source_table_and_pk(): void
    {
        $fake = new FakeCypherRunner();
        $projector = new G2gGraphProjector($fake);

        $projector->deleteCrossReferenceRecord('hpbrain_signals', 'sig-1');

        $calls = $fake->callsContaining('DETACH DELETE n');
        $this->assertSame('hpbrain_signals', $calls[0]['params']['table']);
        $this->assertSame('sig-1', $calls[0]['params']['pk']);
    }

    public function test_organization_to_capability_template_accepts_contiguous_sub_chains_either_direction(): void
    {
        $this->assertTrue(GraphPathTemplates::matchesOrganizationToCapability(['Organization', 'Department']));
        $this->assertTrue(GraphPathTemplates::matchesOrganizationToCapability(['JobRole', 'Competency']));
        $this->assertTrue(GraphPathTemplates::matchesOrganizationToCapability(['Competency', 'JobRole', 'Person']));
        $this->assertTrue(GraphPathTemplates::matchesOrganizationToCapability(['Organization']));
        $this->assertFalse(GraphPathTemplates::matchesOrganizationToCapability(['Organization', 'Competency']), 'not adjacent in the chain');
        $this->assertFalse(GraphPathTemplates::matchesOrganizationToCapability(['EbSignal', 'Person']), 'not part of the chain at all');
        $this->assertFalse(GraphPathTemplates::matchesOrganizationToCapability([]));
    }

    /**
     * EnterpriseBrainGraphAdapter's own degrade-safely contract: when a
     * touchpoint isn't actually there (fresh environment, or the migration
     * hasn't run), every pull returns an empty, non-throwing batch rather
     * than crashing. This is the one path testable without a live
     * `hpbrain_*` schema to pull real rows from.
     */
    public function test_adapter_degrades_to_an_empty_batch_when_a_touchpoint_table_does_not_exist(): void
    {
        $adapter = new EnterpriseBrainGraphAdapter(new SchemaCache());

        foreach ($adapter->touchpoints() as $touchpoint) {
            $batch = $adapter->pullNodes($touchpoint, null, 10);
            $this->assertSame([], $batch->records, "{$touchpoint} should yield no records when the table doesn't exist");
            $this->assertFalse($batch->hasMore);
        }
    }
}
