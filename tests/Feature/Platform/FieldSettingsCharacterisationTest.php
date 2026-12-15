<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Field Settings (custom fields), characterised BEFORE the rebuild (15 Dec 2026, finding FS-018: no test called these endpoints).
 *
 * Which KIND of check this is: a feature test through the real routes, middleware and tokens (`/api/platform/fields` and `/api/platform/fields/values/{record}/{id}`) on the in-memory
 * database, with the REAL migration files for the three tables and the platform's own fixtures for people, profiles and the rights matrix (`BuildsPlatformFixWorld`).
 *
 * It pins what the code does TODAY. Two kinds of test live here, and the names say which:
 *   - `test_...`        behaviour the rebuild keeps (tenant scoping, the allowlist, soft delete, immutability of record / name / type, the answer rules that exist);
 *   - `test_FS0nn_...`  a DEFECT pinned as it is today. The fix for that finding changes the test on purpose, so the diff of the test shows exactly what behaviour changed.
 *
 * Nothing here sends anything and no real secret appears.
 */
class FieldSettingsCharacterisationTest extends TestCase
{
    use BuildsPlatformFixWorld;

    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPlatformFixWorld();

        Schema::create('school_setup', function ($t) {
            $t->integer('id')->primary();
            $t->string('SchoolName')->nullable();
        });
        DB::table('school_setup')->insert([['id' => self::T, 'SchoolName' => 'A'], ['id' => self::T2, 'SchoolName' => 'B']]);
        // The two-factor gate that every api request passes reads this table.
        Schema::create('tenant_setting', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });

        foreach (['2025_06_03_112230_create_tblcustom_fields_table', '2026_09_26_110000_create_g2g_custom_field_values_table', '2026_09_28_100000_add_validation_rules_to_custom_fields'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        Schema::create('tblfields_data', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('field_id');
            $t->string('display_text')->nullable();
            $t->string('display_value')->nullable();
            $t->timestamp('created_on')->nullable();
        });
        foreach (['hrms_emp_leaves', 'crm_leads'] as $table) {
            Schema::create($table, function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id')->nullable();
            });
        }

        // The usual caller: an administrator of organisation T who holds the VIEW right on the Platform Services row of one module (the only verb these routes ask for).
        $this->admin = $this->person('administrator', ['organization' => ['view']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownPlatformFixWorld();
        parent::tearDown();
    }

    /** A definition written straight to the table, the way an older screen or a hand edit would have left it. @param array<string, mixed> $over */
    private function field(array $over = [], int $tenant = self::T): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId($over + [
            'table_name' => 'tbluser', 'field_name' => 'f' . uniqid(), 'field_label' => 'Label', 'field_type' => 'text', 'status' => 1, 'is_deleted' => 'N',
            'common_to_all' => 0, 'required' => 0, 'sort_order' => 1, 'sub_institute_id' => $tenant, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function answer(int $fieldId, int $recordId, ?string $value, string $table = 'tbluser', int $tenant = self::T): void
    {
        DB::table('g2g_custom_field_values')->insert(['sub_institute_id' => $tenant, 'field_id' => $fieldId, 'record_table' => $table, 'record_id' => $recordId, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ------------------------------------------------------------------ the gate

    public function test_a_person_without_a_platform_services_right_is_refused_on_every_route(): void
    {
        $nobody = $this->person('employee');
        $this->api('GET', '/fields', $nobody)->assertStatus(403);
        $this->api('POST', '/fields', $nobody, ['table_name' => 'tbluser', 'field_name' => 'x', 'field_label' => 'X', 'field_type' => 'text'])->assertStatus(403);
        $this->api('GET', '/fields/values/tbluser/' . $nobody['id'], $nobody)->assertStatus(403);
        $this->api('POST', '/fields/values/tbluser/' . $nobody['id'], $nobody, ['values' => []])->assertStatus(403);
    }

    // ------------------------------------------------------------------ definitions: list

    public function test_the_list_holds_own_and_platform_wide_rows_only_and_marks_platform_wide_rows_not_editable(): void
    {
        $this->field(['field_label' => 'Own']);
        $this->field(['field_label' => 'Platform', 'common_to_all' => 1], self::T2);
        $this->field(['field_label' => 'Other organisation'], self::T2);
        $this->field(['field_label' => 'Removed', 'is_deleted' => 'Y', 'status' => 0]);

        $rows = collect($this->api('GET', '/fields', $this->admin)->assertOk()->json('data.rows'))->keyBy('field_label');

        $this->assertEqualsCanonicalizing(['Own', 'Platform'], $rows->keys()->all());
        $this->assertTrue($rows['Own']['editable']);
        $this->assertFalse($rows['Platform']['editable']);
    }

    public function test_the_fifteen_allowlisted_records_are_offered_and_a_module_narrows_them(): void
    {
        $everything = $this->person('administrator', array_fill_keys(self::MODULES, ['view']));
        $count = fn (string $query) => count($this->api('GET', '/fields' . $query, $everything)->assertOk()->json('data.tables'));

        // A request that names a module needs the right on THAT module's row: the person who holds only "organization" is refused "crm".
        $this->api('GET', '/fields?module=crm', $this->admin)->assertStatus(403);

        $this->assertSame(15, $count(''));
        $this->assertSame(13, $count('?module=crm'));
        $this->assertSame(1, $count('?module=hrms'));
        $this->assertSame(1, $count('?module=organization'));
        $this->assertSame(0, $count('?module=talent'));
    }

    // ------------------------------------------------------------------ definitions: create

    public function test_creating_a_field_makes_a_private_row_and_ignores_a_request_to_make_it_platform_wide(): void
    {
        $response = $this->api('POST', '/fields', $this->admin, ['table_name' => 'tbluser', 'field_name' => 'Emergency Contact!', 'field_label' => 'Emergency Contact Number', 'field_type' => 'text', 'common_to_all' => 1, 'sub_institute_id' => self::T2])
            ->assertStatus(201);

        $row = DB::table('tblcustom_fields')->find($response->json('data.id'));
        $this->assertSame('emergency_contact', $row->field_name);
        $this->assertSame(0, (int) $row->common_to_all);
        $this->assertSame(self::T, (int) $row->sub_institute_id);
        $this->assertSame($this->admin['id'], (int) $row->created_by);
    }

    public function test_a_record_outside_the_allowlist_is_refused(): void
    {
        $this->api('POST', '/fields', $this->admin, ['table_name' => 'tblgroupwise_rights_g2g', 'field_name' => 'x', 'field_label' => 'X', 'field_type' => 'text'])->assertStatus(422);
        $this->assertSame(0, DB::table('tblcustom_fields')->count());
    }

    public function test_the_same_name_twice_on_one_record_is_refused_but_another_organisation_may_use_it(): void
    {
        $body = ['table_name' => 'tbluser', 'field_name' => 'grade', 'field_label' => 'Grade', 'field_type' => 'text'];

        $this->api('POST', '/fields', $this->admin, $body)->assertStatus(201);
        $this->api('POST', '/fields', $this->admin, $body)->assertStatus(422);
        $this->api('POST', '/fields', $this->person('administrator', ['organization' => ['view']], self::T2), $body)->assertStatus(201);
    }

    public function test_a_dropdown_needs_options_and_an_edit_replaces_them_as_a_whole(): void
    {
        $body = ['table_name' => 'tbluser', 'field_name' => 'blood', 'field_label' => 'Blood group', 'field_type' => 'dropdown'];
        $this->api('POST', '/fields', $this->admin, $body)->assertStatus(422);

        $id = $this->api('POST', '/fields', $this->admin, $body + ['options' => [['display_text' => 'A', 'display_value' => 'a'], ['display_text' => 'B', 'display_value' => 'b']]])->assertStatus(201)->json('data.id');
        $this->assertSame(2, DB::table('tblfields_data')->where('field_id', $id)->count());

        $this->api('PUT', "/fields/{$id}", $this->admin, ['options' => [['display_text' => 'O', 'display_value' => 'o']]])->assertOk();
        $this->assertSame(['o'], DB::table('tblfields_data')->where('field_id', $id)->pluck('display_value')->all());
    }

    // ------------------------------------------------------------------ definitions: edit and remove

    public function test_an_edit_never_changes_the_record_the_name_or_the_type(): void
    {
        $id = $this->field(['table_name' => 'tbluser', 'field_name' => 'grade', 'field_type' => 'text']);

        $this->api('PUT', "/fields/{$id}", $this->admin, ['table_name' => 'crm_leads', 'field_name' => 'other', 'field_type' => 'number', 'field_label' => 'New label'])->assertOk();

        $row = DB::table('tblcustom_fields')->find($id);
        $this->assertSame(['tbluser', 'grade', 'text', 'New label'], [$row->table_name, $row->field_name, $row->field_type, $row->field_label]);
    }

    public function test_removing_a_field_is_a_soft_delete_that_keeps_its_answers_and_hides_it_from_the_list(): void
    {
        $id = $this->field();
        $this->answer($id, $this->admin['id'], 'kept');

        $this->api('DELETE', "/fields/{$id}", $this->admin)->assertOk();

        $row = DB::table('tblcustom_fields')->find($id);
        $this->assertSame(['Y', 0], [$row->is_deleted, (int) $row->status]);
        $this->assertSame(1, DB::table('g2g_custom_field_values')->where('field_id', $id)->count());
        $this->assertCount(0, $this->api('GET', '/fields', $this->admin)->json('data.rows'));
    }

    public function test_a_platform_wide_field_and_another_organisations_field_cannot_be_edited_or_removed(): void
    {
        $platform = $this->field(['common_to_all' => 1], self::T2);
        $foreign = $this->field([], self::T2);

        foreach ([$platform, $foreign] as $id) {
            $this->api('PUT', "/fields/{$id}", $this->admin, ['field_label' => 'Hacked'])->assertStatus(404);
            $this->api('DELETE', "/fields/{$id}", $this->admin)->assertStatus(404);
        }
    }

    // ------------------------------------------------------------------ answers

    public function test_the_values_read_gives_the_definitions_with_this_records_answers(): void
    {
        $id = $this->field(['field_label' => 'Grade']);
        $this->answer($id, $this->admin['id'], 'A1');

        $fields = $this->api('GET', '/fields/values/tbluser/' . $this->admin['id'], $this->admin)->assertOk()->json('data.fields');

        $this->assertCount(1, $fields);
        $this->assertSame(['Grade', 'A1'], [$fields[0]['field_label'], $fields[0]['value']]);
    }

    public function test_a_record_of_another_organisation_reads_as_not_found(): void
    {
        $foreignRecord = $this->person('employee', [], self::T2)['id'];

        $this->api('GET', "/fields/values/tbluser/{$foreignRecord}", $this->admin)->assertStatus(404);
        $this->api('POST', "/fields/values/tbluser/{$foreignRecord}", $this->admin, ['values' => []])->assertStatus(404);
    }

    public function test_record_zero_gives_the_definitions_of_an_unsaved_record_with_no_values(): void
    {
        $this->field(['field_label' => 'Grade']);

        $fields = $this->api('GET', '/fields/values/tbluser/0', $this->admin)->assertOk()->json('data.fields');

        $this->assertSame(['Grade', null], [$fields[0]['field_label'], $fields[0]['value']]);
    }

    public function test_saving_answers_stores_the_valid_ones_and_reports_the_ignored_and_the_invalid(): void
    {
        $number = $this->field(['field_type' => 'number', 'min_value' => '5', 'max_value' => '10']);
        $code = $this->field(['field_type' => 'text', 'validation_pattern' => '^[A-Z]{2}\d{4}$']);
        $foreign = $this->field([], self::T2);
        $record = $this->admin['id'];

        $result = $this->api('POST', "/fields/values/tbluser/{$record}", $this->admin, ['values' => [$number => '3', $code => 'AB1234', $foreign => 'x']])->assertOk()->json('data');

        $this->assertSame(1, $result['saved']);
        $this->assertSame([$foreign], $result['ignored']);
        $this->assertSame([$number => 'Below the minimum of 5.'], $result['invalid']);
        $this->assertSame('AB1234', DB::table('g2g_custom_field_values')->where('field_id', $code)->value('value'));
        $this->assertSame(0, DB::table('g2g_custom_field_values')->where('field_id', $number)->count());
    }

    public function test_a_field_left_out_of_a_save_is_left_alone(): void
    {
        $kept = $this->field();
        $sent = $this->field();
        $this->answer($kept, $this->admin['id'], 'stays');

        $this->api('POST', '/fields/values/tbluser/' . $this->admin['id'], $this->admin, ['values' => [$sent => 'x']])->assertOk();

        $this->assertSame('stays', DB::table('g2g_custom_field_values')->where('field_id', $kept)->value('value'));
    }

    // ------------------------------------------------------------------ DEFECTS pinned as they are today (the fix changes the test on purpose)

    public function test_FS001_a_required_field_can_be_saved_empty(): void
    {
        $required = $this->field(['required' => 1]);

        $result = $this->api('POST', '/fields/values/tbluser/' . $this->admin['id'], $this->admin, ['values' => [$required => '']])->assertOk()->json('data');

        $this->assertSame(1, $result['saved']);
        $this->assertNull(DB::table('g2g_custom_field_values')->where('field_id', $required)->value('value'));
    }

    public function test_FS005_a_dropdown_answer_that_is_not_one_of_its_options_is_stored(): void
    {
        $dropdown = $this->field(['field_type' => 'dropdown']);
        DB::table('tblfields_data')->insert(['field_id' => $dropdown, 'display_text' => 'A', 'display_value' => 'a']);

        $this->api('POST', '/fields/values/tbluser/' . $this->admin['id'], $this->admin, ['values' => [$dropdown => 'zzz']])->assertOk();

        $this->assertSame('zzz', DB::table('g2g_custom_field_values')->where('field_id', $dropdown)->value('value'));
    }

    public function test_FS020_the_save_answers_200_saved_even_when_every_answer_was_refused(): void
    {
        $number = $this->field(['field_type' => 'number', 'min_value' => '5']);

        $response = $this->api('POST', '/fields/values/tbluser/' . $this->admin['id'], $this->admin, ['values' => [$number => '1']]);

        $response->assertOk();
        $this->assertSame('Saved.', $response->json('message'));
        $this->assertSame(0, $response->json('data.saved'));
    }

    public function test_FS021_answers_can_be_written_to_a_record_that_was_deleted(): void
    {
        $field = $this->field();
        $gone = DB::table('tbluser')->insertGetId(['user_name' => 'gone', 'sub_institute_id' => self::T, 'user_profile_id' => 1, 'status' => 1, 'deleted_at' => now()]);

        $this->api('POST', "/fields/values/tbluser/{$gone}", $this->admin, ['values' => [$field => 'x']])->assertOk();

        $this->assertSame(1, DB::table('g2g_custom_field_values')->where('record_id', $gone)->count());
    }

    public function test_FS022_a_holder_of_only_the_crm_row_can_define_a_field_on_the_employee_record(): void
    {
        $crmOnly = $this->person('administrator', ['crm' => ['view']]);

        $this->api('POST', '/fields', $crmOnly, ['table_name' => 'tbluser', 'field_name' => 'x', 'field_label' => 'X', 'field_type' => 'text'])->assertStatus(201);
    }

    public function test_FS004_the_view_right_alone_is_enough_to_create_and_to_remove_a_field(): void
    {
        $id = $this->api('POST', '/fields', $this->admin, ['table_name' => 'tbluser', 'field_name' => 'x', 'field_label' => 'X', 'field_type' => 'text'])->assertStatus(201)->json('data.id');

        $this->api('DELETE', "/fields/{$id}", $this->admin)->assertOk();
    }

    public function test_FS027_a_reorder_that_sends_only_the_new_position_wipes_the_help_text_and_the_rules(): void
    {
        $text = $this->field(['field_message' => 'Say it in words', 'validation_pattern' => '^[A-Z]+$']);
        $number = $this->field(['field_type' => 'number', 'min_value' => '1', 'max_value' => '9', 'field_message' => 'One to nine']);

        // This is exactly what the screen sends when a row is dragged (`updateCustomField(id, { sort_order })`).
        $this->api('PUT', "/fields/{$text}", $this->admin, ['sort_order' => 3])->assertOk();
        $this->api('PUT', "/fields/{$number}", $this->admin, ['sort_order' => 2])->assertOk();

        $a = DB::table('tblcustom_fields')->find($text);
        $b = DB::table('tblcustom_fields')->find($number);
        $this->assertSame([3, null, null], [(int) $a->sort_order, $a->field_message, $a->validation_pattern]);
        $this->assertSame([2, null, null, null], [(int) $b->sort_order, $b->field_message, $b->min_value, $b->max_value]);
    }
}
