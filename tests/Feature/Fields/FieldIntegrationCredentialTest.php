<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldIntegrationCredentialTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::create('g2g_integration_credentials', function ($table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('provider_key', 64);
            $table->string('status', 20)->default('not_configured');
            $table->longText('config')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_message', 500)->nullable();
            $table->string('created_by', 191)->nullable();
            $table->string('updated_by', 191)->nullable();
            $table->timestamps();
            $table->unique(['sub_institute_id', 'provider_key']);
        });

        Schema::create('smtp_details', function ($table): void {
            $table->bigIncrements('id');
            $table->string('label');
            $table->string('module_key');
            $table->string('gmail');
            $table->string('from_name')->nullable();
            $table->string('server_address');
            $table->string('port')->nullable();
            $table->text('password')->nullable();
            $table->unsignedBigInteger('sub_institute_id');
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_registry_names_the_vault_and_its_token_owned_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('g2g_integration_credentials');

        $this->assertNotNull($entity);
        $this->assertSame('g2g_integration_credentials', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/organization/delivery/sms', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/organization/delivery/sms/status', 'surface' => 'edit', 'id_from' => 'data.id'],
            ['method' => 'POST', 'uri' => 'api/organization/delivery/whatsapp', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/organization/delivery/whatsapp/status', 'surface' => 'edit', 'id_from' => 'data.id'],
            ['method' => 'POST', 'uri' => 'api/platform/integrations/{key}', 'surface' => 'create', 'id_from' => 'data.provider.id'],
        ], $entity->guard);
    }

    public function test_the_sms_route_rejects_a_missing_required_answer_before_writing_the_vault(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->rawField(self::A, [
            'table_name' => 'g2g_integration_credentials',
            'field_label' => 'SMS owner note',
            'field_type' => 'text',
            'required' => 1,
        ]);

        $response = $this->postJson('/api/organization/delivery/sms', [
            'url' => 'https://sms.example.test/send',
            'pram' => 'sender=demo',
            'mobile_var' => 'mobile',
            'text_var' => 'text',
        ], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')['custom_fields.' . $field] ?? null);
        $this->assertSame(0, DB::table('g2g_integration_credentials')->count());
    }

    public function test_the_sms_route_saves_the_answer_with_the_tenant_vault_row(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->rawField(self::A, [
            'table_name' => 'g2g_integration_credentials',
            'field_label' => 'SMS owner note',
            'field_type' => 'text',
            'required' => 1,
        ]);

        $response = $this->postJson('/api/organization/delivery/sms', [
            'url' => 'https://sms.example.test/send',
            'pram' => 'sender=demo',
            'mobile_var' => 'mobile',
            'text_var' => 'text',
            'custom_fields' => [(string) $field => 'Use the test gateway'],
        ], $admin['h'])->assertOk();

        $id = (int) $response->json('data.id');
        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, DB::table('g2g_integration_credentials')->where('id', $id)->where('sub_institute_id', self::A)->count());
        $index = $this->getJson('/api/organization/delivery/profiles', $admin['h'])->assertOk();
        $this->assertSame(['profiles', 'sms', 'whatsapp'], array_keys((array) $index->json('data')));
        $this->assertNotNull($index->json('data.sms'));
        $this->assertSame((string) $id, $index->json('data.sms.id'));
        $this->assertSame('Use the test gateway', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'g2g_integration_credentials',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_the_platform_integration_route_saves_the_answer_with_the_vault_row(): void
    {
        $admin = $this->person('administrator', ['organization' => ['view']], self::A);
        $field = $this->rawField(self::A, [
            'table_name' => 'g2g_integration_credentials',
            'field_label' => 'Integration owner note',
            'field_type' => 'text',
            'required' => 1,
        ]);

        $response = $this->postJson('/api/platform/integrations/smtp', [
            'config' => [
                'host' => 'smtp.example.test',
                'port' => 587,
                'encryption' => 'tls',
                'from_address' => 'no-reply@example.test',
            ],
            'custom_fields' => [(string) $field => 'Central credential note'],
        ], $admin['h'])->assertOk();

        $id = (int) $response->json('data.provider.id');
        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, DB::table('g2g_integration_credentials')->where('id', $id)->where('sub_institute_id', self::A)->count());
        $this->assertSame('Central credential note', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'g2g_integration_credentials',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));
    }
}
