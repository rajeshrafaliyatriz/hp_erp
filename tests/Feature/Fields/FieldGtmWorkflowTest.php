<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FieldGtmWorkflowTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
        (require base_path('database/migrations/2026_10_11_130000_gtm_workflows.php'))->up();
        (require base_path('database/migrations/2026_10_11_160000_gtm_workflow_activation.php'))->up();
    }

    public function test_the_workflow_registry_names_its_tenant_and_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('gtm_workflows');

        $this->assertSame('gtm_workflows', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/gtm/workflows', 'surface' => 'create', 'id_from' => 'data.workflow.id'],
            ['method' => 'PATCH', 'uri' => 'api/gtm/workflows/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_workflow(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();

        $response = $this->postJson('/api/gtm/workflows', [
            'name' => 'Lead follow-up',
            'trigger_event' => 'crm.lead.created',
            'actions' => [['type' => 'add_lead_note', 'params' => ['text' => 'Follow up with {{lead.company}}']]],
        ], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('gtm_workflows')->count());
    }

    public function test_the_real_create_route_saves_a_valid_answer_with_the_workflow(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();

        $response = $this->postJson('/api/gtm/workflows', [
            'name' => 'Lead follow-up',
            'trigger_event' => 'crm.lead.created',
            'actions' => [['type' => 'add_lead_note', 'params' => ['text' => 'Follow up with {{lead.company}}']]],
            'custom_fields' => [(string) $field => 'Owner approval required'],
        ], $admin['h'])->assertCreated();
        $workflowId = (int) $response->json('data.workflow.id');

        $this->assertSame(1, DB::table('gtm_workflows')->where('id', $workflowId)->count());
        $this->assertSame('Owner approval required', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'gtm_workflows',
            'record_id' => $workflowId,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_a_workflow_from_another_organisation_cannot_be_updated(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $id = DB::table('gtm_workflows')->insertGetId([
            'sub_institute_id' => self::B,
            'name' => 'Organisation B workflow',
            'trigger_event' => 'crm.lead.created',
            'conditions' => '[]',
            'actions' => json_encode([['type' => 'add_lead_note', 'params' => ['text' => 'hello']]]),
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->patchJson("/api/gtm/workflows/{$id}", [
            'name' => 'Tampered workflow',
        ], $admin['h'])->assertNotFound();

        $this->assertSame('Organisation B workflow', DB::table('gtm_workflows')->where('id', $id)->value('name'));
    }

    private function requiredField(): int
    {
        return DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 'gtm_workflows',
            'field_name' => 'workflow_owner_note',
            'field_label' => 'Workflow owner note',
            'field_type' => 'text',
            'status' => 1,
            'is_deleted' => 'N',
            'common_to_all' => 0,
            'required' => 1,
            'sort_order' => 1,
            'sub_institute_id' => self::A,
            'scope' => 'org',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
