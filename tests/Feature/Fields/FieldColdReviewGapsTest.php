<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\FieldsProvisionRights;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Three gaps of the cold review of 21 Dec 2026 that were real, each pinned (red first):
 *   - a label with no Latin letters (Gujarati, Chinese) made the key "field", so a SECOND such field was refused with a sentence naming somebody else's field;
 *   - the older DELETE soft-deleted a definition but kept its unique live key, so the same name could never be made again;
 *   - the Administrator of an organisation created after the migration got no Field settings right (the whole screen was a 403).
 */
final class FieldColdReviewGapsTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_two_fields_with_gujarati_names_can_both_be_made_and_a_repeated_name_is_refused_by_its_own_name(): void
    {
        $admin = $this->fieldsAdmin(self::A);

        $this->makeField($admin, ['label' => 'ઇમરજન્સી સંપર્ક નંબર']);
        $second = $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'આધાર નંબર', 'type' => 'text']);

        $second->assertStatus(201);
        $keys = DB::table('tblcustom_fields')->where('table_name', 'tbluser')->where('is_deleted', 'N')->orderBy('id')->pluck('field_name')->all();
        $this->assertCount(2, array_unique($keys), 'two different names, two different keys');

        $again = $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'આધાર નંબર', 'type' => 'text']);
        $again->assertStatus(422);
        $this->assertStringContainsString('આધાર નંબર', (string) json_encode($again->json('errors'), JSON_UNESCAPED_UNICODE), 'the refusal names the name that was repeated, not another field');
    }

    public function test_an_english_name_repeated_in_other_letters_is_still_refused(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $this->makeField($admin, ['label' => 'Shoe size', 'type' => 'number']);

        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'SHOE SIZE', 'type' => 'number'])->assertStatus(422);
    }

    public function test_a_field_removed_through_the_older_route_frees_its_name(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, ['label' => 'Blood group', 'type' => 'text']);
        $old = $this->person('administrator', ['organization' => ['view', 'delete']], self::A);

        $this->withHeaders($old['h'])->json('DELETE', "/api/platform/fields/{$id}")->assertOk();

        $this->assertNull(DB::table('tblcustom_fields')->where('id', $id)->value('live_key'), 'a removed field holds no unique key');
        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Blood group', 'type' => 'text'])->assertStatus(201);
    }

    public function test_the_administrator_of_a_new_organisation_is_given_the_field_settings_right_and_nobody_else(): void
    {
        $rows = FieldsProvisionRights::rows(self::C, 77);

        $this->assertCount(1, $rows);
        $this->assertSame([self::FIELDS_ROW, 77, self::C, 1, 1, 1, 1], [$rows[0]['menu_id'], $rows[0]['profile_id'], $rows[0]['sub_institute_id'], $rows[0]['can_view'], $rows[0]['can_add'], $rows[0]['can_edit'], $rows[0]['can_delete']]);
        $this->assertSame([], FieldsProvisionRights::rows(self::C, null), 'no administrator profile, no row');
        $this->assertSame([], FieldsProvisionRights::rows(0, 77));

        DB::table('tblmenumaster_g2g')->where('id', self::FIELDS_ROW)->delete();
        $this->assertSame([], FieldsProvisionRights::rows(self::C, 77), 'a host without the Field settings row gets nothing');
    }

    public function test_the_tenant_provisioner_hands_the_row_out_when_it_creates_an_organisation(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Organization/TenantProvisioner.php'));

        $this->assertStringContainsString('FieldsProvisionRights::rows(', $source, 'seedMenuRights must give a new Administrator the Field settings right');
    }
}
