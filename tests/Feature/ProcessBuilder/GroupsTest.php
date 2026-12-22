<?php

namespace Tests\Feature\ProcessBuilder;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * Process groups (B2, CONTRACT.md sections 1 and 5): the built-in ones, and the ones an organisation makes for itself. Their keys are `u_<slug>`, are never reused, and do
 * not change when a group is renamed; a group in use cannot be deleted; another organisation's groups are invisible.
 */
class GroupsTest extends TestCase
{
    use BuildsProcessApiWorld;

    private array $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
        $this->boss = $this->makeAdmin();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    private function group(string $label, array $extra = [], ?array $as = null)
    {
        return $this->callApi('POST', '/groups', $as ?? $this->boss, ['label' => $label] + $extra);
    }

    public function test_a_group_is_made_in_place_with_a_key_from_its_words(): void
    {
        $made = $this->group('Vendor audits')->assertCreated();

        $this->assertSame('u_vendor_audits', $made->json('data.key'));
        $this->assertSame('Vendor audits', $made->json('data.label'));
        $this->assertTrue($made->json('data.is_custom'));
        $this->assertSame(0, $made->json('data.in_use'));
        $this->assertDatabaseHas('process_groups', ['sub_institute_id' => $this->T, 'group_key' => 'u_vendor_audits', 'created_by' => $this->boss['id']]);
    }

    public function test_the_list_has_the_built_in_groups_and_the_organisations_own_with_how_much_each_is_used(): void
    {
        $this->group('Vendor audits')->assertCreated();
        $this->makeProcess(['category' => 'recruitment']);
        $this->makeProcess(['category' => 'u_vendor_audits']);
        $this->makeProcess(['category' => 'u_vendor_audits']);

        $groups = collect($this->callApi('GET', '/groups', $this->boss)->assertOk()->json('data.groups'))->keyBy('key');

        $this->assertFalse($groups['recruitment']['is_custom']);
        $this->assertSame(1, $groups['recruitment']['in_use']);
        $this->assertSame('People & HR', $groups['recruitment']['heading']);
        $this->assertTrue($groups['u_vendor_audits']['is_custom']);
        $this->assertSame(2, $groups['u_vendor_audits']['in_use']);
        $this->assertArrayHasKey('hrms.leave_management', $groups->all(), 'the converted Add process groups are built in too');
        $this->assertArrayHasKey('crm.sales_follow_up', $groups->all(), 'and CRM has groups at last');
    }

    public function test_a_key_is_never_reused_even_after_the_group_is_deleted(): void
    {
        $first = $this->group('Vendor audits')->assertCreated();
        $this->callApi('DELETE', '/groups/' . $first->json('data.id'), $this->boss)->assertOk();

        $this->assertDatabaseHas('process_groups', ['group_key' => 'u_vendor_audits']);
        $this->assertNotNull(DB::table('process_groups')->where('group_key', 'u_vendor_audits')->value('deleted_at'), 'the row stays, deleted: the key stays taken');

        $again = $this->group('Vendor audits')->assertCreated();
        $this->assertSame('u_vendor_audits_2', $again->json('data.key'), 'a new group of the same words never takes the old key');
    }

    public function test_two_groups_whose_words_make_the_same_slug_get_different_keys(): void
    {
        $this->assertSame('u_vendor_audits', $this->group('Vendor audits')->json('data.key'));
        $this->assertSame('u_vendor_audits_2', $this->group('Vendor-audits!')->json('data.key'));
        $this->assertSame('u_vendor_audits_3', $this->group('vendor   audits?')->json('data.key'));
    }

    public function test_words_a_slug_cannot_keep_still_get_a_stable_key(): void
    {
        $made = $this->group('વેન્ડર ઓડિટ')->assertCreated();

        $this->assertMatchesRegularExpression('/^u_g[0-9a-f]{8}$/', $made->json('data.key'));
        $this->assertSame('વેન્ડર ઓડિટ', $made->json('data.label'));
    }

    public function test_the_same_name_twice_is_refused_and_so_is_a_built_in_name(): void
    {
        $this->group('Vendor audits')->assertCreated();

        $this->group('vendor AUDITS')->assertStatus(422)->assertJsonPath('message', 'You already have a group called "Vendor audits".');
        $this->group('Onboarding')->assertStatus(422)->assertJsonPath('message', '"Onboarding" is already a built-in group. Choose it from the list.');
        $this->assertSame(1, DB::table('process_groups')->count());
    }

    public function test_a_label_must_exist_and_fit_the_column_and_is_never_cut(): void
    {
        $this->group('   ')->assertStatus(422)->assertJsonPath('message', 'Give the group a name.');
        $this->group(str_repeat('a', 192))->assertStatus(422)->assertJsonPath('message', 'A group name can be at most 191 characters.');
        $this->assertSame(0, DB::table('process_groups')->count(), 'nothing was made from a name that was too long');

        $edge = $this->group(str_repeat('b', 191))->assertCreated();
        $this->assertSame(191, mb_strlen($edge->json('data.label')));
        $this->assertLessThanOrEqual(100, strlen($edge->json('data.key')), 'the key fits its column however long the label');
    }

    public function test_markup_is_taken_out_of_a_label_but_a_sentence_with_a_less_than_sign_is_kept(): void
    {
        $this->assertSame('Safety', $this->group('<b>Safety</b><script>x()</script>')->json('data.label'));
        $this->assertSame('Reply in <5 days', $this->group('Reply in <5 days')->json('data.label'));
    }

    public function test_renaming_changes_the_label_only_and_every_process_follows_it(): void
    {
        $id = $this->group('Vendor audits')->json('data.id');
        $process = $this->makeProcess(['category' => 'u_vendor_audits']);

        $renamed = $this->callApi('PUT', "/groups/{$id}", $this->boss, ['label' => 'Supplier reviews'])->assertOk();

        $this->assertSame('u_vendor_audits', $renamed->json('data.key'), 'the key is for ever');
        $this->assertSame('Supplier reviews', $renamed->json('data.label'));
        $this->assertSame('u_vendor_audits', DB::table('department_processes')->where('id', $process)->value('category'));
        $this->assertSame('Supplier reviews', $this->callApi('GET', "/processes/{$process}", $this->boss)->json('data.group_label'));
    }

    public function test_a_group_can_be_about_a_module_the_organisation_has_and_only_that(): void
    {
        $this->group('Leave rules', ['module_key' => 'hrms'])->assertCreated()->assertJsonPath('data.module_key', 'hrit-solutions');
        $this->group('Nonsense', ['module_key' => 'no-such-module'])->assertStatus(422)->assertJsonPath('message', 'That module is not available to this organisation.');

        $id = $this->group('Anywhere')->json('data.id');
        $this->callApi('PUT', "/groups/{$id}", $this->boss, ['module_key' => 'lms'])->assertOk()->assertJsonPath('data.module_key', 'lms');
        $this->callApi('PUT', "/groups/{$id}", $this->boss, ['module_key' => null])->assertOk()->assertJsonPath('data.module_key', null);
    }

    public function test_a_group_in_use_cannot_be_deleted_until_nothing_is_filed_under_it(): void
    {
        $id = $this->group('Vendor audits')->json('data.id');
        $a = $this->makeProcess(['category' => 'u_vendor_audits']);
        $b = $this->makeProcess(['category' => 'u_vendor_audits', 'status' => 'archived']);

        $this->callApi('DELETE', "/groups/{$id}", $this->boss)->assertStatus(422)
            ->assertJsonPath('message', 'This group is used by 2 processes. Move them to another group first.');
        $this->assertNull(DB::table('process_groups')->where('id', $id)->value('deleted_at'));

        DB::table('department_processes')->where('id', $a)->update(['category' => 'recruitment']);
        DB::table('department_processes')->where('id', $b)->update(['deleted_at' => now()]);   // a deleted process no longer counts
        $this->callApi('DELETE', "/groups/{$id}", $this->boss)->assertOk();
        $this->assertNotNull(DB::table('process_groups')->where('id', $id)->value('deleted_at'));
    }

    public function test_a_process_can_only_be_filed_under_a_group_that_exists(): void
    {
        $this->group('Vendor audits')->assertCreated();
        $body = ['name' => 'P', 'scope_type' => 'organization'];

        $this->callApi('POST', '/processes', $this->boss, $body + ['group_key' => 'u_vendor_audits'])->assertCreated()->assertJsonPath('data.group_label', 'Vendor audits')->assertJsonPath('data.group_is_custom', true);
        $this->callApi('POST', '/processes', $this->boss, $body + ['group_key' => 'recruitment'])->assertCreated()->assertJsonPath('data.group_is_custom', false);
        $this->callApi('POST', '/processes', $this->boss, $body + ['group_key' => 'u_never_made'])->assertStatus(422)->assertJsonPath('message', 'Choose a group from the list, or create it first.');

        $deleted = $this->group('Short lived')->json('data.id');
        $this->callApi('DELETE', "/groups/{$deleted}", $this->boss)->assertOk();
        $this->callApi('POST', '/processes', $this->boss, $body + ['group_key' => 'u_short_lived'])->assertStatus(422);
    }

    public function test_one_organisations_groups_are_invisible_and_untouchable_to_another(): void
    {
        $mine = $this->group('Vendor audits')->json('data.id');
        $other = $this->makeAdmin($this->OTHER_T);

        $this->assertNotContains('u_vendor_audits', array_column($this->callApi('GET', '/groups', $other)->json('data.groups'), 'key'));
        $this->callApi('PUT', "/groups/{$mine}", $other, ['label' => 'Hijacked'])->assertNotFound();
        $this->callApi('DELETE', "/groups/{$mine}", $other)->assertNotFound();
        $this->assertSame('Vendor audits', DB::table('process_groups')->where('id', $mine)->value('label'));

        // the same words in the other organisation get the same key (the unique key is per organisation) and do not touch the first
        $this->assertSame('u_vendor_audits', $this->group('Vendor audits', [], $other)->assertCreated()->json('data.key'));
        $this->assertSame(2, DB::table('process_groups')->where('group_key', 'u_vendor_audits')->count());
    }

    public function test_a_group_is_made_by_adding_changed_by_editing_and_removed_by_deleting_nothing_less(): void
    {
        $viewer = $this->makePerson('Vera', 'employee', [self::ADD_PROCESS => ['view']]);
        $adder = $this->makePerson('Adam', 'employee', [self::ADD_PROCESS => ['view', 'add']]);
        $id = $this->group('Vendor audits')->json('data.id');

        $this->group('X', [], $viewer)->assertForbidden();
        $this->group('Made by an adder', [], $adder)->assertCreated();
        $this->callApi('PUT', "/groups/{$id}", $adder, ['label' => 'Renamed'])->assertForbidden();
        $this->callApi('DELETE', "/groups/{$id}", $adder)->assertForbidden();
        $this->assertSame('Vendor audits', DB::table('process_groups')->where('id', $id)->value('label'));
    }
}
