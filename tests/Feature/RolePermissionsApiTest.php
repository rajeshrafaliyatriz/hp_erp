<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * The Role & Permissions endpoints (Roles and Permissions review, 14 Dec 2026): who may read the matrix, what a save keeps, refuses and records, and the role calls (create,
 * rename, delete). The real routes, middleware and controller, in-memory tables, real Sanctum tokens: see BuildsRolePermissionsWorld for who is who.
 *
 *   RP-002 the reads, RP-003 hidden rows, RP-004 the audit event, RP-006 role names, RP-010 an action needs View, RP-011 the Administrator keeps the screen,
 *   RP-012 a stale revision, RP-013 rename and delete.
 */
class RolePermissionsApiTest extends TestCase
{
    use BuildsRolePermissionsWorld;

    /** @var array<string,string> */
    private array $tokens = [];

    /** @var array<int,array<string,mixed>> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRolePermissionsWorld();
    }

    // ------------------------------------------------------------------ RP-002 the reads

    public function test_an_employee_cannot_read_the_matrix_or_the_list_of_roles(): void
    {
        $matrix = $this->asPerson('e1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 801]);
        $roles = $this->asPerson('e1', 'GET', '/user/ajax_user_profiles_g2g');

        $matrix->assertStatus(403)->assertJsonPath('status_code', 0);
        $roles->assertStatus(403);
        $this->assertStringContainsString('Role & Permissions', $matrix->json('message'));
    }

    public function test_a_role_that_the_matrix_gives_the_screen_may_read_but_is_told_it_cannot_manage(): void
    {
        $this->right(803, self::SCREEN, 1, 0, 0, 0);

        $roles = $this->asPerson('x1', 'GET', '/user/ajax_user_profiles_g2g');
        $matrix = $this->asPerson('x1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 804]);

        $roles->assertOk()->assertJsonPath('can_manage', false);
        $matrix->assertOk()->assertJsonPath('can_manage', false);
    }

    public function test_an_administrator_reads_the_matrix_with_a_revision_and_the_listed_menus_only(): void
    {
        $response = $this->asPerson('a1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 804]);

        $response->assertOk()->assertJsonPath('can_manage', true)->assertJsonPath('profile.id', 804)->assertJsonPath('profile.protected', true);
        $this->assertNotEmpty($response->json('revision'));

        $ids = collect($response->json('data'))->flatMap(fn ($m) => collect([$m['id']])->merge(collect($m['menus'])->flatMap(fn ($x) => collect([$x['id']])->merge(collect($x['submenus'])->pluck('id')))))->all();
        $this->assertContains(self::SCREEN, $ids);
        $this->assertContains(6, $ids, 'the platform-services allow-list is listed although hidden');
        $this->assertNotContains(5, $ids, 'a hidden row is not listed');
        $this->assertNotContains(7, $ids, 'a menu restricted to another organisation is not listed');
        $this->assertNotContains(8, $ids, 'an ACTIVE row whose parent is hidden has no place in the tree, so it is not listed either');
    }

    public function test_a_role_of_another_organisation_is_not_found_by_id(): void
    {
        $this->asPerson('a1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 811])->assertStatus(404);
        $this->asPerson('a1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 9999])->assertStatus(404);
    }

    public function test_the_list_of_roles_belongs_to_the_callers_organisation_and_says_what_each_holds(): void
    {
        $response = $this->asPerson('a1', 'GET', '/user/ajax_user_profiles_g2g');
        $response->assertOk()->assertJsonPath('can_manage', true);

        $byId = collect($response->json('data'))->keyBy('id');
        $this->assertEqualsCanonicalizing([801, 802, 803, 804, 805, 806, 807], $byId->keys()->all(), 'only this organisation, nothing of the other');
        $this->assertSame(1, $byId[806]['user_count']);
        $this->assertSame(3, $byId[804]['granted_screens'], 'the hidden row is not counted: it is not a screen of the matrix');
        $this->assertTrue($byId[801]['protected']);
        $this->assertTrue($byId[807]['protected'], 'a role named "Administrator" is privileged by its name, so it is protected');
        $this->assertFalse($byId[805]['protected']);
    }

    public function test_settings_roles_and_access_counts_screens_the_same_way_as_the_role_list(): void
    {
        // Found on the real screens: one role was "176 screens" in Settings, "170" in the Role and Permissions list and "157 of 157" in its matrix.
        $list = collect($this->asPerson('a1', 'GET', '/user/ajax_user_profiles_g2g')->json('data'))->keyBy('id');
        $settings = $this->asPerson('a1', 'GET', '/api/organization/roles');
        $settings->assertOk();
        $byId = collect($settings->json('data.roles'))->keyBy('id');

        foreach ([801, 802, 803, 804, 806] as $id) {
            $this->assertSame($list[$id]['granted_screens'], $byId[$id]['menu_count'], "role $id: both screens say the same number");
        }
        $this->assertSame(3, $byId[804]['menu_count'], 'the Employee holds 5 (hidden row) and 8 (under a hidden parent) as well, and neither is a screen of the matrix');
    }

    public function test_the_audit_screen_gets_a_rights_change_in_words_and_every_other_event_as_stored(): void
    {
        $payload = json_encode(['kind' => 'matrix_saved', 'profile_id' => 804, 'profile_name' => 'Employee', 'granted_count' => 1, 'revoked_count' => 0, 'granted' => ['Role & Permissions'], 'revoked' => []]);
        DB::table('g2g_audit_log')->insert([
            ['event_id' => 1, 'sub_institute_id' => self::T, 'type' => 'rights.changed', 'entity_type' => 'profile', 'entity_id' => 804, 'actor_id' => 1, 'detail' => $payload, 'occurred_at' => '2026-12-14 10:00:00'],
            ['event_id' => 2, 'sub_institute_id' => self::T, 'type' => 'leave.decided', 'entity_type' => 'leave', 'entity_id' => 5, 'actor_id' => 1, 'detail' => '{"decision":"approved"}', 'occurred_at' => '2026-12-14 09:00:00'],
            ['event_id' => 3, 'sub_institute_id' => self::OTHER, 'type' => 'rights.changed', 'entity_type' => 'profile', 'entity_id' => 812, 'actor_id' => 11, 'detail' => $payload, 'occurred_at' => '2026-12-14 08:00:00'],
        ]);

        $response = $this->asPerson('a1', 'GET', '/api/organization/audit');
        $response->assertOk();
        $entries = collect($response->json('data.entries'));

        $this->assertCount(2, $entries, 'only this organisation\'s entries');
        $this->assertSame('Saved the permissions of "Employee": granted 1 screen (Role & Permissions).', $entries->firstWhere('type', 'rights.changed')['detail']);
        $this->assertSame('{"decision":"approved"}', $entries->firstWhere('type', 'leave.decided')['detail'], 'another event type is handed over exactly as stored');
        $this->assertSame($payload, DB::table('g2g_audit_log')->where('event_id', 1)->value('detail'), 'the stored row is untouched');
    }

    public function test_the_sidebar_shows_the_callers_own_role_whatever_profile_the_request_names(): void
    {
        $own = $this->asPerson('e1', 'GET', '/user/ajax_sidebar_menu_g2g', ['type' => 'API', 'profile_id' => 801]);
        $own->assertOk();
        $ids = collect($own->json('data'))->flatMap(fn ($m) => collect($m['menus'])->pluck('id'))->all();
        $this->assertContains(2, $ids, 'the employee sees what the employee role holds');
        $ownScreens = collect($own->json('data'))->flatMap(fn ($m) => collect($m['menus'])->flatMap(fn ($x) => collect($x['submenus'])->pluck('id')))->all();
        $this->assertContains(4, $ownScreens);
        $this->assertNotContains(self::SCREEN, $ownScreens, 'and not what the Administrator role asked for');

        $preview = $this->asPerson('a1', 'GET', '/user/ajax_sidebar_menu_g2g', ['type' => 'API', 'profile_id' => 804]);
        $screens = collect($preview->json('data'))->flatMap(fn ($m) => collect($m['menus'])->flatMap(fn ($x) => collect($x['submenus'])->pluck('id')))->all();
        $this->assertNotContains(self::SCREEN, $screens, 'an administrator may preview another role of the organisation');
        $this->assertContains(4, $screens);

        $foreign = $this->asPerson('a1', 'GET', '/user/ajax_sidebar_menu_g2g', ['type' => 'API', 'profile_id' => 811]);
        $foreignScreens = collect($foreign->json('data'))->flatMap(fn ($m) => collect($m['menus'])->flatMap(fn ($x) => collect($x['submenus'])->pluck('id')))->all();
        $this->assertContains(self::SCREEN, $foreignScreens, 'another organisation\'s profile is ignored: the administrator sees their own menu');
    }

    // ------------------------------------------------------------------ the save

    public function test_only_an_administrator_may_save_and_nothing_changes_for_anyone_else(): void
    {
        $before = DB::table('tblgroupwise_rights_g2g')->count();

        foreach (['h1', 'e1', 'x1'] as $who) {
            $this->asPerson($who, 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'rights' => $this->matrix([[1, 1], [2, 1], [4, 1, 1, 1, 1]])])->assertStatus(403);
        }

        $this->assertSame($before, DB::table('tblgroupwise_rights_g2g')->count());
        $this->assertSame([], $this->eventsOf('rights.changed'));
    }

    public function test_an_administrator_cannot_save_the_role_of_another_organisation(): void
    {
        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 811, 'rights' => []])->assertStatus(404);
        $this->assertSame([1, 1, 1, 1], $this->held(811, 1), 'the other organisation\'s administrator still holds everything');
    }

    public function test_a_save_keeps_the_rights_a_role_holds_on_menus_the_matrix_does_not_list(): void
    {
        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'rights' => $this->matrix([[1, 1], [2, 1], [4, 1]])])
            ->assertOk()->assertJsonPath('data.saved', 3);

        $this->assertSame([1, 0, 0, 0], $this->held(804, 5), 'the right on the hidden row is untouched by the save');
        $this->assertSame([1, 0, 0, 0], $this->held(804, 8), 'so is the right on the active row the matrix cannot place (found on the real screen: 170 granted by the list, 157 shown)');
        $this->assertSame([1, 0, 0, 0], $this->held(804, 4), 'the listed rows are what the administrator sent');
    }

    public function test_a_row_the_matrix_cannot_place_is_not_counted_is_not_part_of_the_revision_and_is_never_reported_as_revoked(): void
    {
        // Menu 8 is active but hangs under the hidden row 5. The Employee role holds View on it. The screen cannot show it and so cannot send it, which means that
        // treating it as "listed" made every save delete it (and the audit then claimed the administrator revoked a screen they never saw).
        $read = $this->asPerson('a1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 804]);
        $revision = $read->json('revision');

        $counted = collect($this->asPerson('a1', 'GET', '/user/ajax_user_profiles_g2g')->json('data'))->keyBy('id');
        $this->assertSame(3, $counted[804]['granted_screens'], 'the list counts what the matrix shows (1, 2, 4), not the rows it cannot place (5 and 8)');

        // another path changes the unplaced row: nothing the screen shows has changed, so the screen is not stale
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 804)->where('menu_id', 8)->update(['can_add' => 1]);
        $this->assertSame($revision, $this->asPerson('a1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 804])->json('revision'), 'a row the screen cannot show does not make it stale');

        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'revision' => $revision, 'rights' => $this->matrix([[1, 1], [2, 1]])])->assertOk();

        $this->assertSame([1, 1, 0, 0], $this->held(804, 8), 'the unplaced row is exactly as it was, including the change made elsewhere');
        $event = $this->eventsOf('rights.changed')[0];
        $this->assertSame(['Employee Directory'], $event['payload']['revoked'], 'only the screen the administrator really removed is reported');
        $this->assertSame(1, $event['payload']['revoked_count']);
    }

    public function test_a_save_replaces_the_listed_rows_and_clears_a_duplicate_or_a_row_that_is_no_longer_sent(): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => 804, 'menu_id' => 1, 'can_view' => 1, 'sub_institute_id' => null]);   // a legacy NULL-stamped duplicate

        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'rights' => $this->matrix([[1, 1]])])->assertOk();

        $this->assertSame(1, DB::table('tblgroupwise_rights_g2g')->where('profile_id', 804)->where('menu_id', 1)->count());
        $this->assertNull($this->held(804, 2), 'menu 2 was not sent, so the role no longer holds it');
    }

    public function test_an_action_without_view_is_given_view_and_the_answer_says_so(): void
    {
        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'rights' => $this->matrix([[1, 1], [2, 1], [4, 0, 1, 0, 0]])])
            ->assertOk()->assertJsonPath('data.normalized', 1);

        $this->assertSame([1, 1, 0, 0], $this->held(804, 4));
    }

    public function test_unknown_menus_and_menus_of_another_organisation_are_ignored(): void
    {
        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'rights' => $this->matrix([[1, 1], [7, 1], [9999, 1]])])->assertOk()->assertJsonPath('data.saved', 1);

        $this->assertNull($this->held(804, 7));
        $this->assertNull($this->held(804, 9999));
    }

    public function test_a_save_with_no_rights_at_all_does_not_wipe_the_role(): void
    {
        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804])->assertStatus(400);

        $this->assertSame([1, 0, 0, 0], $this->held(804, 1));
        $this->assertSame([1, 0, 0, 0], $this->held(804, 2));
    }

    public function test_the_administrator_role_cannot_be_stripped_of_the_screen_that_manages_it(): void
    {
        $without = $this->matrix([[1, 1], [2, 1], [4, 1]]);
        $response = $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 801, 'rights' => $without]);

        $response->assertStatus(422)->assertJsonPath('code', 'administrator_access');
        $this->assertStringContainsString('Role & Permissions', $response->json('message'));
        $this->assertSame([1, 1, 1, 1], $this->held(801, self::SCREEN), 'nothing was saved');

        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 801, 'rights' => $this->matrix([[1, 1], [2, 1], [self::SCREEN, 1]])])->assertOk();

        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 801, 'rights' => []])->assertStatus(422);
    }

    public function test_a_role_named_administrator_without_a_role_key_is_held_to_the_same_rule(): void
    {
        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 807, 'rights' => []])->assertStatus(422)->assertJsonPath('code', 'administrator_access');
    }

    public function test_a_stale_revision_is_refused_and_a_fresh_or_missing_one_is_accepted(): void
    {
        $read = $this->asPerson('a1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 804])->json('revision');

        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'revision' => $read, 'rights' => $this->matrix([[1, 1], [2, 1]])])->assertOk();
        $this->assertNull($this->held(804, 4));

        $stale = $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'revision' => $read, 'rights' => $this->matrix([[1, 1], [4, 1]])]);
        $stale->assertStatus(409)->assertJsonPath('code', 'stale_revision');
        $this->assertNull($this->held(804, 4), 'the second administrator\'s save did not overwrite the first');

        $fresh = $this->asPerson('a1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 804])->json('revision');
        $this->assertSame($fresh, $stale->json('revision'));
        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'revision' => $fresh, 'rights' => $this->matrix([[1, 1]])])->assertOk();

        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'rights' => $this->matrix([[1, 1], [2, 1]])])->assertOk();   // an older front end sends none
    }

    public function test_a_save_is_recorded_with_who_which_role_and_which_screens(): void
    {
        $this->asPerson('a1', 'POST', '/user/save_groupwiserights_g2g', ['profile_id' => 804, 'rights' => $this->matrix([[1, 1], [2, 1], [self::SCREEN, 1]])])->assertOk();

        $events = $this->eventsOf('rights.changed');
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertSame(self::T, $event['tenant']);
        $this->assertSame('profile', $event['entityType']);
        $this->assertSame(804, $event['entityId']);
        $this->assertSame(1, $event['actorId'], 'the actor is the token\'s owner');
        $this->assertSame('matrix_saved', $event['payload']['kind']);
        $this->assertSame(['Role & Permissions'], $event['payload']['granted']);
        $this->assertSame(['Employee Directory'], $event['payload']['revoked']);
        $this->assertSame(1, $event['payload']['granted_count']);
        $this->assertArrayNotHasKey('affected_user', $event['payload'], 'a role-level change audits without notifying every holder');
    }

    // ------------------------------------------------------------------ RP-006 and RP-013: the roles themselves

    public function test_a_role_is_created_with_a_clean_name_as_a_custom_role_and_recorded(): void
    {
        $response = $this->asPerson('a1', 'POST', '/user/save_user_profile_g2g', ['name' => '  Sales    Lead ', 'description' => 'Runs the sales desk']);

        $response->assertOk()->assertJsonPath('data.name', 'Sales Lead')->assertJsonPath('data.protected', false);

        $row = DB::table('tbluserprofilemaster')->where('id', $response->json('data.id'))->first();
        $this->assertSame(self::T, (int) $row->sub_institute_id);
        $this->assertSame(0, (int) $row->is_system);
        $this->assertNull($row->role_key);
        $this->assertSame('role_created', $this->eventsOf('rights.changed')[0]['payload']['kind']);
    }

    public function test_a_reserved_or_taken_role_name_is_refused(): void
    {
        foreach (['Administrator', 'admin', ' ADMIN ', 'HR', 'organization administrator', 'HR Manager'] as $name) {
            $this->asPerson('a1', 'POST', '/user/save_user_profile_g2g', ['name' => $name])->assertStatus(422)->assertJsonPath('code', 'reserved_name');
        }

        $this->asPerson('a1', 'POST', '/user/save_user_profile_g2g', ['name' => 'team   lead'])->assertStatus(422)->assertJsonPath('code', 'duplicate_name');
        $this->asPerson('a1', 'POST', '/user/save_user_profile_g2g', ['name' => 'Employee'])->assertStatus(422)->assertJsonPath('code', 'duplicate_name');
        $this->assertSame(9, DB::table('tbluserprofilemaster')->count(), 'nothing was created');

        // the other organisation's names are its own business
        $this->asPerson('a1', 'POST', '/user/save_user_profile_g2g', ['name' => 'Interns 2'])->assertOk();
    }

    public function test_only_an_administrator_may_create_rename_or_delete_a_role(): void
    {
        foreach (['h1', 'e1'] as $who) {
            $this->asPerson($who, 'POST', '/user/save_user_profile_g2g', ['name' => 'Sneaky'])->assertStatus(403);
            $this->asPerson($who, 'PUT', '/user/update_user_profile_g2g/805', ['name' => 'Sneaky'])->assertStatus(403);
            $this->asPerson($who, 'DELETE', '/user/delete_user_profile_g2g/805')->assertStatus(403);
        }

        $this->assertSame('Team Lead', DB::table('tbluserprofilemaster')->where('id', 805)->value('name'));
        $this->assertNull(DB::table('tbluserprofilemaster')->where('id', 805)->value('deleted_at'));
    }

    public function test_a_custom_role_can_be_renamed_and_a_built_in_one_only_described(): void
    {
        $this->asPerson('a1', 'PUT', '/user/update_user_profile_g2g/805', ['name' => 'Squad  Lead', 'description' => 'Leads a squad'])->assertOk()->assertJsonPath('data.name', 'Squad Lead');
        $this->assertSame('role_updated', $this->eventsOf('rights.changed')[0]['payload']['kind']);
        $this->assertSame('Team Lead', $this->eventsOf('rights.changed')[0]['payload']['old_name']);

        $this->asPerson('a1', 'PUT', '/user/update_user_profile_g2g/802', ['name' => 'People Ops'])->assertStatus(409)->assertJsonPath('code', 'protected_role');
        $this->assertSame('HR', DB::table('tbluserprofilemaster')->where('id', 802)->value('name'));

        $this->asPerson('a1', 'PUT', '/user/update_user_profile_g2g/802', ['description' => 'Looks after people'])->assertOk();
        $this->assertSame('Looks after people', DB::table('tbluserprofilemaster')->where('id', 802)->value('description'));

        $this->asPerson('a1', 'PUT', '/user/update_user_profile_g2g/805', ['name' => 'Administrator'])->assertStatus(422)->assertJsonPath('code', 'reserved_name');
        $this->asPerson('a1', 'PUT', '/user/update_user_profile_g2g/805', ['name' => 'interns'])->assertStatus(422)->assertJsonPath('code', 'duplicate_name');
        $this->asPerson('a1', 'PUT', '/user/update_user_profile_g2g/811', ['name' => 'Taken over'])->assertStatus(404);
    }

    public function test_a_role_is_deleted_only_when_it_is_custom_and_nobody_holds_it_and_it_takes_its_rights_with_it(): void
    {
        $this->asPerson('a1', 'DELETE', '/user/delete_user_profile_g2g/806')->assertStatus(409)->assertJsonPath('code', 'role_in_use')->assertJsonPath('member_count', 1);
        $this->asPerson('a1', 'DELETE', '/user/delete_user_profile_g2g/802')->assertStatus(409)->assertJsonPath('code', 'protected_role');
        $this->asPerson('a1', 'DELETE', '/user/delete_user_profile_g2g/807')->assertStatus(409)->assertJsonPath('code', 'protected_role');
        $this->asPerson('a1', 'DELETE', '/user/delete_user_profile_g2g/811')->assertStatus(404);

        $this->right(805, 1, 1, 0, 0, 0);
        DB::table('tbluser')->where('id', 6)->update(['deleted_at' => now()]);   // its only holder has left the organisation

        $this->asPerson('a1', 'DELETE', '/user/delete_user_profile_g2g/805')->assertOk();

        $row = DB::table('tbluserprofilemaster')->where('id', 805)->first();
        $this->assertNotNull($row->deleted_at);
        $this->assertSame(0, (int) $row->status);
        $this->assertNull($this->held(805, 1), 'its rights went with it');
        $this->assertSame('role_deleted', end($this->events)['payload']['kind']);

        $list = collect($this->asPerson('a1', 'GET', '/user/ajax_user_profiles_g2g')->json('data'))->pluck('id')->all();
        $this->assertNotContains(805, $list);
        $this->asPerson('a1', 'GET', '/user/ajax_groupwiserights_g2g', ['profile_id' => 805])->assertStatus(404);
    }
}
