<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Email templates (Sales and Marketing > Support > Email Templates) carry the organisation's own questions. The host routes are the real ones
 * (`POST api/crm/email-templates` behind `platformright:<link>,add`, `PUT api/crm/email-templates/{id}` behind `platformright:<link>,edit`); the table is built by its real migration, and the
 * screen's menu row and the rights matrix are real rows.
 */
final class FieldCrmEmailTemplateTest extends TestCase
{
    use BuildsFieldsWorld;

    private const LINK = '/module/crm/support/email-templates';

    private const MENU = 910;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        (require base_path('database/migrations/2026_11_24_084200_create_crm_email_templates_table.php'))->up();
        DB::table('tblmenumaster_g2g')->insert(['id' => self::MENU, 'menu_name' => 'Email Templates', 'access_link' => self::LINK, 'status' => 1]);
        Cache::flush();   // MenuRight remembers a menu id for five minutes
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_registry_names_the_real_email_template_create_and_update_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('crm_email_templates');

        $this->assertNotNull($entity);
        $this->assertSame('crm_email_templates', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('crm', $entity->module);
        $this->assertSame(['type' => 'menu_right', 'links' => [self::LINK]], $entity->policy);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/crm/email-templates', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/crm/email-templates/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_template(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'crm_email_templates', 'label' => 'Template note', 'type' => 'text', 'required' => true]);
        $writer = $this->writer(self::A);

        $response = $this->postJson('/api/crm/email-templates', $this->body(), $writer['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('crm_email_templates')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_template(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'crm_email_templates', 'label' => 'Template note', 'type' => 'text', 'required' => true]);
        $writer = $this->writer(self::A);

        $id = (int) $this->postJson('/api/crm/email-templates', $this->body(['custom_fields' => [(string) $field => 'Use for renewals']]), $writer['h'])->assertCreated()->json('data.id');

        $this->assertSame(self::A, (int) DB::table('crm_email_templates')->where('id', $id)->value('sub_institute_id'));
        $this->assertSame('Use for renewals', $this->answer($id, $field));

        $this->putJson("/api/crm/email-templates/{$id}", ['subject' => 'Your renewal (v2)', 'custom_fields' => [(string) $field => 'Use for renewals and upgrades']], $writer['h'])->assertOk();

        $this->assertSame('Your renewal (v2)', DB::table('crm_email_templates')->where('id', $id)->value('subject'));
        $this->assertSame('Use for renewals and upgrades', $this->answer($id, $field));
    }

    public function test_a_person_of_another_organisation_can_neither_write_nor_read_the_answer(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $field = $this->makeField($adminA, ['entity' => 'crm_email_templates', 'label' => 'Template note', 'type' => 'text']);
        $writerA = $this->writer(self::A);

        $id = (int) $this->postJson('/api/crm/email-templates', $this->body(['custom_fields' => [(string) $field => 'Use for renewals']]), $writerA['h'])->assertCreated()->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $writerB = $this->writer(self::B);
        $this->putJson("/api/crm/email-templates/{$id}", ['subject' => 'Tampered', 'custom_fields' => [(string) $field => 'CROSS-ORG']], $writerB['h'])->assertNotFound();

        $this->assertSame('Your renewal', DB::table('crm_email_templates')->where('id', $id)->value('subject'));
        $this->assertSame('Use for renewals', $this->answer($id, $field));

        $this->fapi('POST', "/values/crm_email_templates/{$id}", $writerB, ['values' => [(string) $field => 'CROSS-ORG']])->assertNotFound();
        $this->assertSame('Use for renewals', $this->answer($id, $field));

        $this->fapi('GET', "/values/crm_email_templates/{$id}", $writerB)->assertNotFound();
        $seen = $this->fapi('GET', "/values/crm_email_templates?ids={$id}", $adminB)->assertOk()->json('data');
        $this->assertStringNotContainsString('Use for renewals', json_encode($seen));
    }

    public function test_a_person_without_the_screens_add_and_edit_rights_is_refused_as_the_host_refuses_and_nothing_is_written(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'crm_email_templates', 'label' => 'Template note', 'type' => 'text']);
        $writer = $this->writer(self::A);
        $viewer = $this->writer(self::A, ['view']);
        $nobody = $this->writer(self::A, []);

        // The host's own answer: `platformright:<link>,add` says 403 "Your role does not have access to this screen."
        foreach ([$viewer, $nobody] as $person) {
            $response = $this->postJson('/api/crm/email-templates', $this->body(['custom_fields' => [(string) $field => 'Sneaky']]), $person['h']);
            $response->assertForbidden();
            $this->assertSame('Your role does not have access to this screen.', $response->json('message'));
        }

        $this->assertSame(0, DB::table('crm_email_templates')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());

        $id = (int) $this->postJson('/api/crm/email-templates', $this->body(['custom_fields' => [(string) $field => 'Use for renewals']]), $writer['h'])->assertCreated()->json('data.id');

        $this->putJson("/api/crm/email-templates/{$id}", ['subject' => 'Tampered', 'custom_fields' => [(string) $field => 'VIEWER']], $viewer['h'])->assertForbidden();

        $this->assertSame('Your renewal', DB::table('crm_email_templates')->where('id', $id)->value('subject'));
        $this->assertSame('Use for renewals', $this->answer($id, $field));

        // The viewer still SEES the answer on the record (the registry asks the same `view` right as the host's list).
        $this->fapi('GET', "/values/crm_email_templates/{$id}", $viewer)->assertOk();
        // The person with no right on the screen does not.
        $this->fapi('GET', "/values/crm_email_templates/{$id}", $nobody)->assertForbidden();
    }

    /** A person of the organisation holding these rights on the Email Templates screen. @param list<string> $verbs */
    private function writer(int $org, array $verbs = ['view', 'add', 'edit']): array
    {
        $person = $this->person('executive', [], $org);

        if ($verbs !== []) {
            DB::table('tblgroupwise_rights_g2g')->insert([
                'sub_institute_id' => $org, 'menu_id' => self::MENU, 'profile_id' => $person['profile'],
            ] + array_combine(array_map(fn ($verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1)));
        }

        return $person;
    }

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private function body(array $over = []): array
    {
        return $over + ['name' => 'Renewal reminder', 'folder' => 'Sales', 'subject' => 'Your renewal', 'body' => 'Hello, your plan renews soon.'];
    }

    private function answer(int $record, int $field): ?string
    {
        return DB::table('g2g_custom_field_values')->where(['record_table' => 'crm_email_templates', 'record_id' => $record, 'field_id' => $field])->value('value');
    }
}
