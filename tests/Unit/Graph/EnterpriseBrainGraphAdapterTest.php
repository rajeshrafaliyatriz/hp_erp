<?php

namespace Tests\Unit\Graph;

use App\Domain\AI\Support\SchemaCache;
use App\Domain\KnowledgeGraph\Adapters\EnterpriseBrainGraphAdapter;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pins the two real bugs found verifying this adapter against the live
 * database (not merely against syntax/structure): most hpbrain_evidence/
 * hpbrain_entity_mappings rows belong to tenants that don't exist in this
 * G2G instance (Enterprise Brain's own standalone pilot datasets), and most
 * hpbrain_evidence/hpbrain_reasoning_steps rows reference a signal_id with
 * no corresponding hpbrain_signals row at all. Both must be SKIPPED, never
 * fabricated as a stub/mis-scoped node — this is what actually proves that,
 * not just that the method returns without throwing.
 */
class EnterpriseBrainGraphAdapterTest extends TestCase
{
    private EnterpriseBrainGraphAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adapter = new EnterpriseBrainGraphAdapter(new SchemaCache());

        Schema::create('school_setup', function ($t) {
            $t->id();
            $t->string('SchoolName');
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('hpbrain_signals', function ($t) {
            $t->string('id')->primary();
            $t->string('tenant_id');
            $t->string('related_entity_type')->nullable();
            $t->string('related_entity_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('classification')->nullable();
            $t->longText('metadata')->nullable();
            $t->timestamp('created_date')->useCurrent();
        });
        Schema::create('hpbrain_evidence', function ($t) {
            $t->string('id')->primary();
            $t->string('tenant_id');
            $t->string('signal_id')->nullable();
            $t->string('evidence_type')->nullable();
            $t->decimal('confidence', 5, 4)->nullable();
            $t->bigInteger('ledger_sequence')->nullable();
            $t->timestamp('created_date')->useCurrent();
        });
        Schema::create('hpbrain_reasoning_steps', function ($t) {
            $t->string('id')->primary();
            $t->string('tenant_id');
            $t->string('case_id')->nullable();
            $t->string('signal_id')->nullable();
            $t->string('mental_model_id')->nullable();
            $t->integer('step_order')->nullable();
            $t->text('description')->nullable();
            $t->decimal('confidence_score', 5, 4)->nullable();
            $t->timestamp('created_date')->useCurrent();
        });
        Schema::create('hpbrain_entity_mappings', function ($t) {
            $t->string('id')->primary();
            $t->string('tenant_id');
            $t->string('universal_entity')->nullable();
            $t->string('universal_field')->nullable();
            $t->string('source_system')->nullable();
            $t->string('source_entity')->nullable();
            $t->string('source_field')->nullable();
            $t->timestamp('created_date')->useCurrent();
        });

        // One real G2G tenant (22) with a real Person and Department.
        \Illuminate\Support\Facades\DB::table('school_setup')->insert(['id' => 22, 'SchoolName' => 'V1 Academy']);
        \Illuminate\Support\Facades\DB::table('tbluser')->insert(['id' => 611, 'first_name' => 'Rajesh', 'sub_institute_id' => 22]);
        \Illuminate\Support\Facades\DB::table('hrms_departments')->insert(['id' => 2250, 'department' => 'Secondary', 'sub_institute_id' => 22]);
    }

    public function test_a_row_for_a_real_g2g_tenant_is_synced_with_the_correct_tenant_and_edges(): void
    {
        \Illuminate\Support\Facades\DB::table('hpbrain_signals')->insert([
            'id' => 'sig-real', 'tenant_id' => '22', 'related_entity_type' => 'Person', 'related_entity_id' => '611',
            'department_id' => 2250, 'metadata' => json_encode(['title' => 'Real signal']),
        ]);

        $batch = $this->adapter->pullNodes('hpbrain_signals', null, 10);

        $this->assertSame(1, $batch->rowsSeen);
        $this->assertCount(1, $batch->records);
        $record = $batch->records[0];
        $this->assertSame(22, $record->tenantId);
        $this->assertSame('Real signal', $record->properties['title']);

        $edgeTypes = array_map(fn ($e) => $e->type, $record->edges);
        $this->assertContains('ABOUT', $edgeTypes);
        $this->assertContains('IN_DEPARTMENT', $edgeTypes);
    }

    /**
     * The core finding: a numeric tenant_id that doesn't correspond to any
     * real school_setup row (Enterprise Brain's own foreign/pilot tenant)
     * must be SKIPPED, not synced with a fabricated sub_institute_id.
     */
    public function test_a_row_for_a_foreign_non_g2g_tenant_is_skipped_not_fabricated(): void
    {
        \Illuminate\Support\Facades\DB::table('hpbrain_signals')->insert([
            'id' => 'sig-foreign', 'tenant_id' => '1000000', 'related_entity_type' => null, 'related_entity_id' => null,
        ]);

        $batch = $this->adapter->pullNodes('hpbrain_signals', null, 10);

        $this->assertSame(1, $batch->rowsSeen, 'the row was seen (cursor must still advance past it)');
        $this->assertCount(0, $batch->records, 'but it must not become a synced record');
        $this->assertSame(['foreign_tenant' => 1], $batch->skipTally());
    }

    /**
     * The second core finding: an evidence row whose signal_id has no
     * corresponding hpbrain_signals row must sync WITHOUT an EVIDENCE_FOR
     * edge, never create a stub EbSignal node just to satisfy the edge.
     */
    public function test_evidence_with_a_dangling_signal_id_syncs_edgeless_not_fabricated(): void
    {
        \Illuminate\Support\Facades\DB::table('hpbrain_evidence')->insert([
            'id' => 'ev-dangling', 'tenant_id' => '22', 'signal_id' => 'does-not-exist', 'evidence_type' => 'observation',
        ]);

        $batch = $this->adapter->pullNodes('hpbrain_evidence', null, 10);

        $this->assertCount(1, $batch->records, 'the evidence row itself still syncs — it is real data');
        $this->assertSame([], $batch->records[0]->edges, 'but with no edge to a signal that does not exist');
        $this->assertSame([], $batch->skipTally(), 'this is an edge omission, not a row skip');
        $this->assertSame(['dangling_signal_id' => 1], $batch->edgeOmissionTally());
    }

    public function test_evidence_with_a_real_signal_id_gets_the_evidence_for_edge(): void
    {
        \Illuminate\Support\Facades\DB::table('hpbrain_signals')->insert(['id' => 'sig-real', 'tenant_id' => '22']);
        \Illuminate\Support\Facades\DB::table('hpbrain_evidence')->insert([
            'id' => 'ev-real', 'tenant_id' => '22', 'signal_id' => 'sig-real', 'evidence_type' => 'observation',
        ]);

        $batch = $this->adapter->pullNodes('hpbrain_evidence', null, 10);

        $this->assertCount(1, $batch->records[0]->edges);
        $this->assertSame('EVIDENCE_FOR', $batch->records[0]->edges[0]->type);
        $this->assertSame('sig-real', $batch->records[0]->edges[0]->toPk);
    }

    public function test_reasoning_steps_uses_the_real_confirmed_columns(): void
    {
        \Illuminate\Support\Facades\DB::table('hpbrain_signals')->insert(['id' => 'sig-real', 'tenant_id' => '22']);
        \Illuminate\Support\Facades\DB::table('hpbrain_reasoning_steps')->insert([
            'id' => 'step-1', 'tenant_id' => '22', 'case_id' => 'case-1', 'signal_id' => 'sig-real',
            'step_order' => 2, 'description' => 'Some real description', 'confidence_score' => 0.9,
        ]);

        $batch = $this->adapter->pullNodes('hpbrain_reasoning_steps', null, 10);

        $props = $batch->records[0]->properties;
        $this->assertSame('case-1', $props['caseId']);
        $this->assertSame(2, $props['stepOrder']);
        $this->assertSame('Some real description', $props['description']);
        $this->assertSame(0.9, $props['confidenceScore']);
    }

    public function test_entity_mappings_wildcard_tenant_is_global_but_a_foreign_numeric_tenant_is_skipped(): void
    {
        \Illuminate\Support\Facades\DB::table('hpbrain_entity_mappings')->insert([
            ['id' => 'map-global', 'tenant_id' => '*', 'universal_entity' => 'person', 'universal_field' => 'email', 'source_system' => 'x', 'source_entity' => 'y', 'source_field' => 'z'],
            ['id' => 'map-foreign', 'tenant_id' => '1000000', 'universal_entity' => 'person', 'universal_field' => 'email', 'source_system' => 'x', 'source_entity' => 'y', 'source_field' => 'z'],
            ['id' => 'map-real', 'tenant_id' => '22', 'universal_entity' => 'person', 'universal_field' => 'email', 'source_system' => 'x', 'source_entity' => 'y', 'source_field' => 'z'],
        ]);

        $batch = $this->adapter->pullNodes('hpbrain_entity_mappings', null, 10);

        $this->assertSame(3, $batch->rowsSeen);
        $this->assertCount(2, $batch->records, 'global and real-tenant rows sync; the foreign one does not');
        $this->assertSame(['foreign_tenant' => 1], $batch->skipTally());

        $byId = collect($batch->records)->keyBy('sourcePk');
        $this->assertNull($byId['map-global']->tenantId);
        $this->assertSame(22, $byId['map-real']->tenantId);
    }

    public function test_cursor_advances_past_an_all_skipped_page_rows_seen_still_counts(): void
    {
        \Illuminate\Support\Facades\DB::table('hpbrain_signals')->insert([
            'id' => 'sig-foreign', 'tenant_id' => '1000000',
        ]);

        $batch = $this->adapter->pullNodes('hpbrain_signals', null, 10);

        // rowsSeen > 0 even though records is empty — the sync command's
        // loop must key off rowsSeen, not records, or it would stop here
        // forever even with more real rows further in the table.
        $this->assertGreaterThan(0, $batch->rowsSeen);
        $this->assertSame([], $batch->records);
        $this->assertNotNull($batch->nextCursor);
    }
}
