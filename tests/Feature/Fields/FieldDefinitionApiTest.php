<?php

namespace Tests\Feature\Fields;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Field settings, the DEFINITIONS side of the API (`/api/platform/field-settings`), through the real routes, middleware, tokens and rights matrix on the in-memory database, with the real
 * migration files for every table. The people are the owner's own example: organisations A (a group with one branch, A1), B and C, each with an administrator.
 *
 * What these pin, in the order they appear: who may open and use it; that a field is stored the way the contract says; that an update changes only what it was sent (FS-027); that a
 * field's key, type and scope never change; that nothing is deleted; that organisations never see each other's fields; that the organisation is never read from a header (rule R5); that a
 * module's right opens the door only for that module's own records (FS-022); and the group and platform scopes with their on / off switch.
 */
class FieldDefinitionApiTest extends TestCase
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

    // ── who may use it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_catalogue_lists_every_record_an_administrator_may_set_fields_for(): void
    {
        $admin = $this->fieldsAdmin(self::A);

        $data = $this->fapi('GET', '/catalogue', $admin)->assertOk()->json('data');

        $this->assertSame(['id' => self::A, 'name' => 'Org A', 'branch_count' => 1], $data['organisation']);
        $this->assertTrue($data['can_manage']);
        $this->assertFalse($data['can_offer'], 'only a platform owner may offer a field to everybody');

        $this->assertEqualsCanonicalizing(['organization', 'hrms', 'lms', 'competency', 'crm', 'talent', 'task'], array_column($data['modules'], 'key'), 'a module is keyed by the Platform Services module key, which is what ?module= and the editor match on');
        $this->assertSame('Sales, marketing and support', collect($data['modules'])->firstWhere('key', 'crm')['label']);
        $crmOnly = $this->fapi('GET', '/catalogue?module=crm', $admin)->assertOk()->json('data.modules');
        $this->assertSame(['crm'], array_column($crmOnly, 'key'));
        $this->assertCount(collect(config('platform_services.custom_field_tables'))->where('module', 'crm')->count(), $crmOnly[0]['entities'], 'every allowlisted crm record is offered, no more and no fewer');

        $entities = collect($data['modules'])->flatMap(fn ($m) => $m['entities'])->keyBy('key');
        $this->assertCount(collect(config('platform_services.custom_field_tables'))->count(), $entities, 'every allowlisted record is offered, no more and no fewer');
        $this->assertSame(['create', 'edit'], array_column($entities['tbluser']['surfaces'], 'key'), 'the tabs of the editor are the two forms: the registry also declares detail, list, filter and export, but a tab for those would be a screen with nothing to set');
        $this->assertSame('Add employee', $entities['tbluser']['surfaces'][0]['label']);
        $this->assertSame(['personal', 'employment', 'address', 'reporting_bank', 'attendance', 'additional'], array_column($entities['tbluser']['sections'], 'key'));
    }

    public function test_every_screen_the_catalogue_advertises_opens_a_form_so_no_tab_of_the_editor_is_a_card_that_cannot_load(): void
    {
        // One request per record and screen: far more than the Platform Services bucket allows a person a minute, and this test is not about the limit.
        $this->withoutMiddleware(\App\Http\Middleware\AiRateLimit::class);
        $admin = $this->fieldsAdmin(self::A);
        $modules = $this->fapi('GET', '/catalogue', $admin)->assertOk()->json('data.modules');
        $opened = 0;

        foreach ($modules as $module) {
            foreach ($module['entities'] as $entity) {
                $this->assertNotSame([], $entity['surfaces'], "{$entity['key']} has at least one screen to show");

                foreach ($entity['surfaces'] as $surface) {
                    $answer = $this->fapi('GET', "/forms/{$entity['key']}?surface={$surface['key']}", $admin);
                    $this->assertSame(200, $answer->getStatusCode(), "the editor draws a tab for {$entity['key']} > {$surface['key']}, and it must open: " . substr((string) $answer->getContent(), 0, 160));
                    $opened++;
                }
            }
        }

        $this->assertGreaterThanOrEqual(30, $opened, 'every registered record has a screen to add and a screen to change');
    }

    public function test_a_person_with_no_field_settings_right_cannot_open_or_use_it(): void
    {
        $hr = $this->person('hr_manager', [], self::A);

        $this->fapi('GET', '/catalogue', $hr)->assertStatus(403);
        $this->fapi('POST', '/fields', $hr, ['entity' => 'tbluser', 'label' => 'X', 'type' => 'text'])->assertStatus(403);
        $this->assertSame(0, DB::table('tblcustom_fields')->count());
    }

    public function test_a_request_with_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/field-settings/catalogue')->assertStatus(401);
    }

    public function test_a_module_row_opens_the_door_only_for_that_modules_own_records(): void   // FS-022
    {
        $crmOnly = $this->person('hr_manager', ['crm' => ['view', 'add', 'edit']], self::A);

        $this->fapi('POST', '/fields', $crmOnly, ['entity' => 'tbluser', 'label' => 'Sneaky', 'type' => 'text'])->assertStatus(403);
        $this->fapi('POST', '/fields', $crmOnly, ['entity' => 'crm_leads', 'label' => 'Lead source detail', 'type' => 'text'])->assertStatus(201);

        $entities = collect($this->fapi('GET', '/catalogue', $crmOnly)->assertOk()->json('data.modules'))->flatMap(fn ($m) => array_column($m['entities'], 'key'));
        $this->assertNotContains('tbluser', $entities->all(), 'a CRM-only role is not shown the employee');
        $this->assertContains('crm_leads', $entities->all());
    }

    public function test_a_person_who_may_only_look_can_look_and_cannot_change(): void
    {
        $viewer = $this->person('hr_manager', ['organization' => ['view']], self::A);

        $this->fapi('GET', '/forms/tbluser?surface=create', $viewer)->assertOk();
        $this->fapi('POST', '/fields', $viewer, ['entity' => 'tbluser', 'label' => 'X', 'type' => 'text'])->assertStatus(403);
    }

    // ── making a field ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_administrator_adds_a_field_and_it_is_stored_the_way_the_contract_says(): void
    {
        $admin = $this->fieldsAdmin(self::A);

        $id = $this->makeField($admin, ['help_text' => 'Who we call first', 'section' => 'personal', 'required' => false]);

        $row = DB::table('tblcustom_fields')->where('id', $id)->first();
        $this->assertSame('emergency_contact_number', $row->field_name);
        $this->assertSame('tbluser', $row->table_name);
        $this->assertSame('phone', $row->field_type);
        $this->assertSame('org', $row->scope);
        $this->assertSame(self::A, (int) $row->sub_institute_id);
        $this->assertSame(1, (int) $row->status);
        $this->assertSame('N', $row->is_deleted);
        $this->assertSame(0, (int) $row->common_to_all, 'the legacy "on for everybody" flag is never set by a new field');
        $this->assertSame(self::A . '|tbluser|emergency_contact_number', $row->live_key);
        $this->assertSame('Who we call first', $row->help_text);
        $this->assertSame('personal', DB::table('g2g_field_meta')->where('field_id', $id)->value('section_key'));
    }

    public function test_the_same_name_twice_is_refused_in_words_but_another_organisation_may_use_it(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $b = $this->fieldsAdmin(self::B);
        $this->makeField($a);

        $this->fapi('POST', '/fields', $a, ['entity' => 'tbluser', 'label' => 'Emergency contact number', 'type' => 'text'])
            ->assertStatus(422)
            ->assertJsonPath('errors.label.0', 'You already have a field called "Emergency contact number" on Employee. Open it, or pick another name.');

        $this->makeField($b);
        $this->assertSame(2, DB::table('tblcustom_fields')->count());
    }

    public function test_a_field_that_cannot_be_made_is_refused_with_a_sentence_for_the_part_to_fix(): void
    {
        $admin = $this->fieldsAdmin(self::A);

        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => '  ', 'type' => 'text'])->assertStatus(422)->assertJsonPath('errors.label.0', 'Give the field a name.');
        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => str_repeat('x', 51), 'type' => 'text'])->assertStatus(422)->assertJsonStructure(['errors' => ['label']]);
        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Photo', 'type' => 'file'])->assertStatus(422)->assertJsonStructure(['errors' => ['type']]);
        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Size', 'type' => 'dropdown'])->assertStatus(422)->assertJsonPath('errors.options.0', 'Add at least one choice.');
        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Age', 'type' => 'number', 'number_min' => '10', 'number_max' => '5'])->assertStatus(422)->assertJsonStructure(['errors' => ['number_min']]);
        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Note', 'type' => 'text', 'view_roles' => ['wizard']])->assertStatus(422)->assertJsonStructure(['errors' => ['view_roles']]);
        $this->fapi('POST', '/fields', $admin, ['entity' => 'not_a_record', 'label' => 'X', 'type' => 'text'])->assertStatus(404);
        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Everyone', 'type' => 'text', 'scope' => 'platform'])->assertStatus(422)->assertJsonStructure(['errors' => ['scope']]);

        $this->assertSame(0, DB::table('tblcustom_fields')->count(), 'nothing was written by any refused request');
    }

    public function test_the_forty_first_field_of_a_record_is_refused(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        for ($i = 0; $i < 40; $i++) {
            $this->rawField(self::A, ['field_name' => 'f' . $i]);
        }

        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'One too many', 'type' => 'text'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'You have reached the limit of 40 custom fields for Employees. Hide one you no longer use first.');
    }

    public function test_a_choice_field_keeps_stable_values_for_its_choices(): void
    {
        $admin = $this->fieldsAdmin(self::A);

        $id = $this->makeField($admin, ['label' => 'Blood group', 'type' => 'dropdown', 'options' => [['label' => 'A+'], ['label' => 'B+'], ['label' => 'O+']]]);

        $this->assertSame(['a', 'b', 'o'], DB::table('tblfields_data')->where('field_id', $id)->orderBy('id')->pluck('display_value')->all());
        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Twins', 'type' => 'dropdown', 'options' => [['label' => 'Same'], ['label' => 'same']]])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['options']]);
    }

    // ── changing a field ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_update_changes_only_what_it_was_sent(): void   // FS-027: reordering used to erase the help text and the limits
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, ['help_text' => 'Who we call first', 'required' => true, 'sensitive' => true, 'view_roles' => ['administrator', 'hr_manager']]);

        $this->fapi('PUT', "/fields/{$id}", $admin, ['label' => 'Emergency number'])->assertOk();

        $row = DB::table('tblcustom_fields')->where('id', $id)->first();
        $this->assertSame('Emergency number', $row->field_label);
        $this->assertSame('emergency_contact_number', $row->field_name, 'the key, which the answers hang on, never follows the label');
        $this->assertSame('Who we call first', $row->help_text);
        $this->assertSame(1, (int) $row->required);
        $meta = DB::table('g2g_field_meta')->where('field_id', $id)->first();
        $this->assertSame(1, (int) $meta->sensitive);
        $this->assertSame('administrator,hr_manager', $meta->view_roles);
    }

    public function test_a_number_fields_limits_survive_an_update_that_does_not_mention_them(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, ['label' => 'Dependants', 'type' => 'number', 'number_min' => '0', 'number_max' => '9']);

        $this->fapi('PUT', "/fields/{$id}", $admin, ['help_text' => 'Children and parents'])->assertOk();

        $row = DB::table('tblcustom_fields')->where('id', $id)->first();
        $this->assertSame(['0', '9'], [$row->min_value, $row->max_value]);
        $this->fapi('PUT', "/fields/{$id}", $admin, ['number_max' => '12'])->assertOk();
        $this->assertSame('12', DB::table('tblcustom_fields')->where('id', $id)->value('max_value'));
        $this->assertSame('0', DB::table('tblcustom_fields')->where('id', $id)->value('min_value'));
    }

    public function test_the_key_type_scope_and_record_of_a_field_cannot_be_changed(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin);

        foreach (['type' => 'text', 'scope' => 'group', 'key' => 'other', 'entity' => 'crm_leads'] as $name => $value) {
            $this->fapi('PUT', "/fields/{$id}", $admin, [$name => $value])->assertStatus(422)->assertJsonStructure(['errors' => [$name]]);
        }

        // An editor sends the whole form back: the same values are fine.
        $this->fapi('PUT', "/fields/{$id}", $admin, ['entity' => 'tbluser', 'type' => 'phone', 'scope' => 'org', 'key' => 'emergency_contact_number', 'label' => 'Emergency number'])->assertOk();
        $this->assertSame('phone', DB::table('tblcustom_fields')->where('id', $id)->value('field_type'));
    }

    public function test_a_choice_taken_away_is_hidden_and_never_deleted(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, ['label' => 'Blood group', 'type' => 'dropdown', 'options' => [['label' => 'A+'], ['label' => 'B+'], ['label' => 'O+']]]);

        $this->fapi('PUT', "/fields/{$id}", $admin, ['options' => [['value' => 'a', 'label' => 'A positive'], ['label' => 'AB+']]])->assertOk();

        $rows = DB::table('tblfields_data')->where('field_id', $id)->orderBy('id')->get()->keyBy('display_value');
        $this->assertCount(4, $rows, 'nothing was deleted');
        $this->assertSame('A positive', $rows['a']->display_text);
        $this->assertSame([1, 0, 0, 1], [(int) $rows['a']->is_active, (int) $rows['b']->is_active, (int) $rows['o']->is_active, (int) $rows['ab']->is_active]);

        // Put one back: it is the same stored value, active again.
        $this->fapi('PUT', "/fields/{$id}", $admin, ['options' => [['value' => 'a', 'label' => 'A positive'], ['value' => 'b', 'label' => 'B+'], ['label' => 'AB+']]])->assertOk();
        $this->assertSame(1, (int) DB::table('tblfields_data')->where('field_id', $id)->where('display_value', 'b')->value('is_active'));
        $this->assertSame(4, DB::table('tblfields_data')->where('field_id', $id)->count());
    }

    public function test_a_ready_made_format_is_for_text_fields_only(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $text = $this->makeField($admin, ['label' => 'Postal code', 'type' => 'text', 'preset' => 'pincode']);
        $this->assertSame('pincode', DB::table('g2g_field_meta')->where('field_id', $text)->value('preset'));

        $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Visits', 'type' => 'number', 'preset' => 'pincode'])->assertStatus(422)->assertJsonStructure(['errors' => ['preset']]);
        $this->fapi('PUT', "/fields/{$text}", $admin, ['preset' => 'zipcode'])->assertStatus(422)->assertJsonStructure(['errors' => ['preset']]);
        $this->fapi('PUT', "/fields/{$text}", $admin, ['preset' => null])->assertOk();
        $this->assertNull(DB::table('g2g_field_meta')->where('field_id', $text)->value('preset'));
    }

    // ── hiding, showing, ordering ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_hiding_keeps_the_field_and_its_answers_and_showing_brings_it_back(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin);
        $employee = $this->employee(self::A);
        DB::table('g2g_custom_field_values')->insert(['sub_institute_id' => self::A, 'field_id' => $id, 'record_table' => 'tbluser', 'record_id' => $employee, 'value' => '9820012345', 'created_at' => now(), 'updated_at' => now()]);

        $this->fapi('POST', "/fields/{$id}/hide", $admin)->assertOk();

        $row = DB::table('tblcustom_fields')->where('id', $id)->first();
        $this->assertSame([0, 'N', null], [(int) $row->status, $row->is_deleted, $row->live_key]);
        $this->assertSame('9820012345', DB::table('g2g_custom_field_values')->where('field_id', $id)->value('value'), 'the answer is kept');
        $form = $this->fapi('GET', '/forms/tbluser?surface=create', $admin)->assertOk()->json('data');
        $this->assertSame([$id], array_column($form['hidden'], 'id'));
        $this->assertSame([], collect($form['sections'])->flatMap(fn ($s) => $s['fields'])->all());

        $this->fapi('POST', "/fields/{$id}/show", $admin)->assertOk();
        $this->assertSame(self::A . '|tbluser|emergency_contact_number', DB::table('tblcustom_fields')->where('id', $id)->value('live_key'));
        $this->assertSame([$id], collect($this->fapi('GET', '/forms/tbluser?surface=create', $admin)->json('data.sections'))->flatMap(fn ($s) => array_column($s['fields'], 'id'))->all());
    }

    public function test_a_field_can_be_moved_up_and_down_among_the_fields_of_its_record(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $one = $this->makeField($admin, ['label' => 'One', 'type' => 'text']);
        $two = $this->makeField($admin, ['label' => 'Two', 'type' => 'text']);
        $three = $this->makeField($admin, ['label' => 'Three', 'type' => 'text']);
        $order = fn (): array => DB::table('tblcustom_fields')->orderBy('sort_order')->orderBy('id')->pluck('id')->all();

        $this->assertSame([$one, $two, $three], $order());

        $this->fapi('POST', "/fields/{$three}/move", $admin, ['direction' => 'up'])->assertOk();
        $this->assertSame([$one, $three, $two], $order());
        $this->assertSame([1, 2, 3], DB::table('tblcustom_fields')->orderBy('sort_order')->pluck('sort_order')->map(fn ($n) => (int) $n)->all(), 'every field has its own position');

        $this->fapi('POST', "/fields/{$one}/move", $admin, ['direction' => 'up'])->assertOk();   // already first: stays
        $this->assertSame([$one, $three, $two], $order());
        $this->fapi('POST', "/fields/{$one}/move", $admin, ['direction' => 'down'])->assertOk();
        $this->assertSame([$three, $one, $two], $order());
        $this->fapi('POST', "/fields/{$one}/move", $admin, ['direction' => 'sideways'])->assertStatus(422);
    }

    public function test_up_and_down_move_a_field_among_the_fields_of_its_own_section_and_never_past_one_of_another_section(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $personalOne = $this->makeField($admin, ['label' => 'Personal one', 'type' => 'text', 'section' => 'personal']);
        $addressOne = $this->makeField($admin, ['label' => 'Address one', 'type' => 'text', 'section' => 'address']);
        $personalTwo = $this->makeField($admin, ['label' => 'Personal two', 'type' => 'text', 'section' => 'personal']);
        $addressTwo = $this->makeField($admin, ['label' => 'Address two', 'type' => 'text', 'section' => 'address']);

        $inSection = function (string $section) use ($admin): array {
            $sections = collect($this->fapi('GET', '/forms/tbluser?surface=create', $admin)->assertOk()->json('data.sections'))->keyBy('key');

            return array_column($sections[$section]['fields'], 'id');
        };

        $this->assertSame([$personalOne, $personalTwo], $inSection('personal'));
        $this->assertSame([$addressOne, $addressTwo], $inSection('address'));

        // The second address field moves up: it changes places with the FIRST ADDRESS field, not with the personal field that sits between them in the record's own order.
        $this->fapi('POST', "/fields/{$addressTwo}/move", $admin, ['direction' => 'up'])->assertOk();
        $this->assertSame([$addressTwo, $addressOne], $inSection('address'), 'it moved within its own section');
        $this->assertSame([$personalOne, $personalTwo], $inSection('personal'), 'and nothing moved in the other section');

        $this->fapi('POST', "/fields/{$personalTwo}/move", $admin, ['direction' => 'up'])->assertOk();
        $this->assertSame([$personalTwo, $personalOne], $inSection('personal'));
        $this->assertSame([$addressTwo, $addressOne], $inSection('address'), 'the other section is as it was');

        // The first of a section cannot go further up, and the last cannot go further down: nothing changes and it is not an error.
        $this->fapi('POST', "/fields/{$personalTwo}/move", $admin, ['direction' => 'up'])->assertOk();
        $this->fapi('POST', "/fields/{$addressOne}/move", $admin, ['direction' => 'down'])->assertOk();
        $this->assertSame([$personalTwo, $personalOne], $inSection('personal'));
        $this->assertSame([$addressTwo, $addressOne], $inSection('address'));

        $this->assertSame([1, 2, 3, 4], DB::table('tblcustom_fields')->orderBy('sort_order')->pluck('sort_order')->map(fn ($n) => (int) $n)->all(), 'every field still has its own position');
    }

    public function test_a_hidden_field_of_the_same_section_is_stepped_over_and_one_of_another_section_is_never_a_neighbour(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $one = $this->makeField($admin, ['label' => 'One', 'type' => 'text', 'section' => 'personal']);
        $hidden = $this->makeField($admin, ['label' => 'Hidden one', 'type' => 'text', 'section' => 'personal']);
        $elsewhere = $this->makeField($admin, ['label' => 'Elsewhere', 'type' => 'text', 'section' => 'address']);
        $three = $this->makeField($admin, ['label' => 'Three', 'type' => 'text', 'section' => 'personal']);
        $this->fapi('POST', "/fields/{$hidden}/hide", $admin)->assertOk();

        $personal = fn (): array => array_column(collect($this->fapi('GET', '/forms/tbluser?surface=create', $admin)->json('data.sections'))->keyBy('key')['personal']['fields'], 'id');
        $this->assertSame([$one, $three], $personal());

        $this->fapi('POST', "/fields/{$three}/move", $admin, ['direction' => 'up'])->assertOk();
        $this->assertSame([$three, $one], $personal(), 'the hidden field and the field of another section were both stepped over');
        $this->assertSame($elsewhere, collect($this->fapi('GET', '/forms/tbluser?surface=create', $admin)->json('data.sections'))->keyBy('key')['address']['fields'][0]['id']);
    }

    public function test_a_limit_must_be_a_plain_number_so_it_can_never_be_saved_and_then_limit_nothing(): void
    {
        $admin = $this->fieldsAdmin(self::A);

        // Each of these used to be accepted (`is_numeric`) and then ignored by the check that applies a limit, which reads only digits with an optional fraction.
        foreach (['.5', '5.', '1e2', '1E-3', '0x1A', '1,5', 'abc', '--1', '+-1', '1 2', '١٢'] as $bad) {
            $refused = $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Count ' . md5($bad), 'type' => 'number', 'number_max' => $bad]);
            $this->assertSame(422, $refused->getStatusCode(), "a limit of \"{$bad}\" is refused");
            $this->assertArrayHasKey('number_max', $refused->json('errors'), "and the sentence is about the box it came from: \"{$bad}\"");
            $this->assertStringContainsString('such as', implode(' ', $refused->json('errors.number_max')), 'it says what is accepted');
        }

        foreach (['5', '-5', '+5', '0.5', '12.75', '1000000'] as $good) {
            $this->fapi('POST', '/fields', $admin, ['entity' => 'tbluser', 'label' => 'Number ' . md5($good), 'type' => 'number', 'number_min' => $good, 'number_max' => '2000000'])->assertStatus(201);
        }
    }

    public function test_a_limit_that_was_saved_limits(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, ['label' => 'Ratio', 'type' => 'number', 'number_max' => '0.5']);
        $employee = $this->employee(self::A);

        $over = $this->fapi('POST', "/values/tbluser/{$employee}", $admin, ['values' => [(string) $id => '0.6']]);
        $this->assertSame(422, $over->getStatusCode(), 'above the largest is refused');

        $this->fapi('POST', "/values/tbluser/{$employee}", $admin, ['values' => [(string) $id => '0.4']])->assertOk();
    }

    public function test_impact_counts_the_saved_answers_of_this_organisation_only(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin);
        $now = now();
        foreach ([[self::A, 'x'], [self::A, 'y'], [self::A, ''], [self::B, 'z']] as $i => [$org, $value]) {
            DB::table('g2g_custom_field_values')->insert(['sub_institute_id' => $org, 'field_id' => $id, 'record_table' => 'tbluser', 'record_id' => 100 + $i, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }

        $this->assertSame(2, $this->fapi('GET', "/fields/{$id}/impact", $admin)->assertOk()->json('data.answers'), 'two real answers of A; the empty one and B\'s are not counted');
    }

    // ── organisations never see each other ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisation_cannot_see_or_change_a_field(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $b = $this->fieldsAdmin(self::B);
        $id = $this->makeField($a);

        $this->fapi('PUT', "/fields/{$id}", $b, ['label' => 'Hacked'])->assertStatus(404);
        $this->fapi('POST', "/fields/{$id}/hide", $b)->assertStatus(404);
        $this->fapi('POST', "/fields/{$id}/move", $b, ['direction' => 'up'])->assertStatus(404);
        $this->fapi('GET', "/fields/{$id}/impact", $b)->assertStatus(404);

        $form = $this->fapi('GET', '/forms/tbluser?surface=create', $b)->assertOk()->json('data');
        $this->assertSame([], collect($form['sections'])->flatMap(fn ($s) => $s['fields'])->all());
        $this->assertSame([], $form['hidden']);
        $this->assertSame('Emergency contact number', DB::table('tblcustom_fields')->where('id', $id)->value('field_label'));
        $this->assertSame(1, (int) DB::table('tblcustom_fields')->where('id', $id)->value('status'));
    }

    public function test_the_organisation_is_the_token_owners_and_never_a_header_or_an_input(): void   // rule R5
    {
        $owner = $this->fieldsAdmin(self::A);
        $this->makePlatformOwner($owner);

        // A platform owner may name any organisation on the OLDER routes (X-AI-Institute-Id). Here the header and the input are both ignored.
        $this->fapi('POST', '/fields', $owner, ['entity' => 'tbluser', 'label' => 'Header test', 'type' => 'text', 'sub_institute_id' => self::B], ['X-AI-Institute-Id' => (string) self::B])->assertStatus(201);
        $this->assertSame(self::A, (int) DB::table('tblcustom_fields')->where('field_label', 'Header test')->value('sub_institute_id'));

        $catalogue = $this->fapi('GET', '/catalogue?sub_institute_id=' . self::B, $owner, [], ['X-AI-Institute-Id' => (string) self::B])->assertOk();
        $this->assertSame(self::A, $catalogue->json('data.organisation.id'));
    }

    // ── group and platform scopes ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_group_field_reaches_the_branch_and_nobody_else_and_only_the_group_can_change_it(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $a1 = $this->fieldsAdmin(self::A1);
        $b = $this->fieldsAdmin(self::B);
        $id = $this->makeField($a, ['label' => 'Group employee id', 'type' => 'text', 'scope' => 'group']);
        $branchHr = $this->person('hr_manager', [], self::A1);
        $branchEmployee = $this->employee(self::A1);
        $otherHr = $this->person('hr_manager', [], self::B);
        $otherEmployee = $this->employee(self::B);

        $seen = fn (array $as, int $employee): array => array_column($this->fapi('GET', "/resolve/tbluser/edit?record={$employee}", $as)->assertOk()->json('data.fields'), 'id');

        $this->assertSame([$id], $seen($branchHr, $branchEmployee), 'the branch sees its group\'s field');
        $this->assertSame([], $seen($otherHr, $otherEmployee), 'an unrelated organisation does not');
        $this->fapi('PUT', "/fields/{$id}", $a1, ['label' => 'Mine now'])->assertStatus(403);
        $this->fapi('POST', "/fields/{$id}/hide", $a1)->assertStatus(403);
        $this->fapi('PUT', "/fields/{$id}", $b, ['label' => 'Nope'])->assertStatus(404);
        $this->fapi('PUT', "/fields/{$id}", $a, ['label' => 'Group staff id'])->assertOk();
    }

    public function test_an_organisation_with_no_branches_cannot_make_a_group_field(): void
    {
        $b = $this->fieldsAdmin(self::B);

        $this->fapi('POST', '/fields', $b, ['entity' => 'tbluser', 'label' => 'Group thing', 'type' => 'text', 'scope' => 'group'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['scope']]);
    }

    public function test_offering_is_for_platform_owners_only_and_moves_no_answer(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $b = $this->fieldsAdmin(self::B);
        $c = $this->fieldsAdmin(self::C);
        $id = $this->makeField($a);
        $employee = $this->employee(self::A);
        DB::table('g2g_custom_field_values')->insert(['sub_institute_id' => self::A, 'field_id' => $id, 'record_table' => 'tbluser', 'record_id' => $employee, 'value' => '9820012345', 'created_at' => now(), 'updated_at' => now()]);
        $answers = fn (): string => json_encode(DB::table('g2g_custom_field_values')->orderBy('id')->get()->all());
        $before = $answers();

        $this->fapi('POST', "/fields/{$id}/offer", $a)->assertStatus(403);
        $this->assertSame('org', DB::table('tblcustom_fields')->where('id', $id)->value('scope'));

        $this->makePlatformOwner($a);
        $b1 = $this->makeField($b);   // B already has a field of that name

        $preview = $this->fapi('POST', "/fields/{$id}/offer?dry=1", $a)->assertOk()->json('data');
        $this->assertSame(3, $preview['organisations'], 'A1, B and C would be offered it');
        $this->assertSame([['organisation' => 'Org B']], $preview['key_clashes'], 'B has its own field of that name and will keep it');
        $this->assertSame('org', DB::table('tblcustom_fields')->where('id', $id)->value('scope'), 'a preview changes nothing');

        $this->fapi('POST', "/fields/{$id}/offer", $a)->assertOk();

        $row = DB::table('tblcustom_fields')->where('id', $id)->first();
        $this->assertSame('platform', $row->scope);
        $this->assertNull($row->sub_institute_id, 'the platform owns it (NULL, never 0)');
        $this->assertSame(0, (int) $row->common_to_all, 'the legacy "on for everybody" flag stays off: an offer is a choice, not a rule');
        $this->assertSame('platform|tbluser|emergency_contact_number', $row->live_key);
        $this->assertSame(self::A, (int) DB::table('g2g_field_meta')->where('field_id', $id)->value('origin_sub_institute_id'));
        $this->assertSame(1, (int) DB::table('g2g_field_org_state')->where('field_id', $id)->where('sub_institute_id', self::A)->value('enabled'), 'the organisation it came from keeps it');
        $this->assertSame($before, $answers(), 'no answer moved or changed');

        // C sees it offered and not yet on; it switches it on; B (which has its own) keeps its own; A1 never switched it on.
        $offered = $this->fapi('GET', '/forms/tbluser?surface=create', $c)->assertOk()->json('data.offered');
        $this->assertSame([[$id, false]], array_map(fn ($r) => [$r['id'], $r['org_on']], $offered));
        $this->fapi('POST', "/fields/{$id}/org-state", $c, ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $cHr = $this->person('hr_manager', [], self::C);
        $cEmployee = $this->employee(self::C);
        $this->assertSame([$id], array_column($this->fapi('GET', "/resolve/tbluser/edit?record={$cEmployee}", $cHr)->json('data.fields'), 'id'));

        $this->fapi('POST', "/fields/{$id}/org-state", $b, ['enabled' => true])->assertOk();
        $bHr = $this->person('hr_manager', [], self::B);
        $bEmployee = $this->employee(self::B);
        $this->assertSame([$b1], array_column($this->fapi('GET', "/resolve/tbluser/edit?record={$bEmployee}", $bHr)->json('data.fields'), 'id'), 'B\'s own field of that name wins over the offered one');

        $a1Hr = $this->person('hr_manager', [], self::A1);
        $a1Employee = $this->employee(self::A1);
        $this->assertSame([], array_column($this->fapi('GET', "/resolve/tbluser/edit?record={$a1Employee}", $a1Hr)->json('data.fields'), 'id'), 'off until the organisation switches it on');

        // Only a platform owner changes it now; everybody else may only switch it on or off for themselves.
        $this->fapi('PUT', "/fields/{$id}", $c, ['label' => 'Mine'])->assertStatus(403);
        $this->fapi('POST', "/fields/{$id}/org-state", $c, ['enabled' => false])->assertOk();
        $this->assertSame([], array_column($this->fapi('GET', "/resolve/tbluser/edit?record={$cEmployee}", $cHr)->json('data.fields'), 'id'));
    }

    public function test_an_offered_field_can_be_taken_back_only_while_nobody_else_has_answers(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $this->makePlatformOwner($a);
        $c = $this->fieldsAdmin(self::C);
        $id = $this->makeField($a);
        $this->fapi('POST', "/fields/{$id}/offer", $a)->assertOk();

        // Taking an offer back is the platform owner's alone: the administrator of an organisation that is not one (here C, which has the field offered to it) is refused, and nothing changes.
        $this->fapi('POST', "/fields/{$id}/withdraw", $c)->assertStatus(403);
        $this->assertSame('platform', DB::table('tblcustom_fields')->where('id', $id)->value('scope'));

        DB::table('g2g_custom_field_values')->insert(['sub_institute_id' => self::C, 'field_id' => $id, 'record_table' => 'tbluser', 'record_id' => 5, 'value' => 'theirs', 'created_at' => now(), 'updated_at' => now()]);
        $this->fapi('POST', "/fields/{$id}/withdraw", $a)->assertStatus(422);
        $this->assertSame('platform', DB::table('tblcustom_fields')->where('id', $id)->value('scope'));

        DB::table('g2g_custom_field_values')->where('sub_institute_id', self::C)->delete();
        $this->fapi('POST', "/fields/{$id}/withdraw", $a)->assertOk();
        $row = DB::table('tblcustom_fields')->where('id', $id)->first();
        $this->assertSame(['org', self::A], [$row->scope, (int) $row->sub_institute_id]);
        $this->fapi('POST', "/fields/{$id}/org-state", $c, ['enabled' => true])->assertStatus(404);
    }
}
