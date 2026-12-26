<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\TalentTeamRoles;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsHiringTeamWorld;
use Tests\TestCase;

/**
 * The hiring roles of Talent > Administration > Hiring team (25 Dec 2026, Talent round 2): `GET / POST / PUT api/talent/hiring-roles`, the three built-in roles that are added the
 * first time an organisation opens them, the rules a role follows (a key that never changes, a unique name, a link only to a standard system role, switched off and never deleted),
 * and who may read and write them: decided by Roles & Permissions on the Administration screen, not by a role name.
 *
 * Real routes, real middleware, real tokens, in-memory sqlite. The roster that gives these roles to people is HiringTeamRosterTest.
 */
class HiringRolesTest extends TestCase
{
    use BuildsHiringTeamWorld;

    private const LIST = '/api/talent/hiring-roles';

    private int $admin;

    private int $hr;

    private int $recruiter;

    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHiringTeamWorld();
        $this->admin = $this->bwPerson('Adaeze', 20);
        $this->hr = $this->bwPerson('Hari', 19);
        $this->recruiter = $this->bwPerson('Rina', 22);
        $this->employee = $this->bwPerson('Esha', 17);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringTeamWorld();
        parent::tearDown();
    }

    /** @return array<string, array<string, mixed>> the organisation's roles by name, as the list answers them */
    private function rolesByName(?int $as = null): array
    {
        $roles = $this->htCall($as ?? $this->admin, 'GET', self::LIST)->assertOk()->json('data.roles');

        return array_column($roles, null, 'name');
    }

    // ── the built-in roles ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_three_built_in_roles_are_added_the_first_time_and_never_again(): void
    {
        $this->assertSame(0, DB::table('talent_team_roles')->count());

        $first = $this->htCall($this->admin, 'GET', self::LIST)->assertOk();
        $roles = $first->json('data.roles');

        $this->assertSame(['HR Manager', 'Recruiter', 'Interviewer'], array_column($roles, 'name'));
        $this->assertSame(['hr_manager', 'recruiter', 'interviewer'], array_column($roles, 'role_key'));
        $this->assertSame([[true, true], [true, true], [false, true]], array_map(fn ($role) => [$role['can_recruit'], $role['can_interview']], $roles));
        $this->assertSame([true, true, true], array_column($roles, 'active'));
        $this->assertSame([0, 0, 0], array_column($roles, 'member_count'));
        // each is linked to the organisation's own standard role when it has one
        $this->assertSame([19, 22, null], array_column($roles, 'profile_id'));
        $this->assertSame(['HR Manager', 'Recruiter', null], array_column($roles, 'profile_name'));
        $this->assertTrue($first->json('data.ready'));

        $this->htCall($this->hr, 'GET', self::LIST)->assertOk();
        $this->assertFalse(TalentTeamRoles::ensureFor(self::ORG), 'a second visit adds nothing');
        $this->assertSame(3, DB::table('talent_team_roles')->where('sub_institute_id', self::ORG)->count());
        $this->assertSame(0, DB::table('talent_team_roles')->where('sub_institute_id', self::OTHER_ORG)->count(), 'another organisation is untouched');
    }

    public function test_a_default_the_administrator_changed_is_left_as_they_left_it(): void
    {
        $roles = $this->rolesByName();
        $this->htCall($this->admin, 'PUT', self::LIST . '/' . $roles['Interviewer']['id'], ['name' => 'Panel member', 'active' => false])->assertOk();

        $this->assertFalse(TalentTeamRoles::ensureFor(self::ORG), 'the default is found by its key, not by its name or its switch');
        $this->assertSame(3, DB::table('talent_team_roles')->where('sub_institute_id', self::ORG)->count());
        $this->assertSame('Panel member', DB::table('talent_team_roles')->where('role_key', 'interviewer')->where('sub_institute_id', self::ORG)->value('name'));
    }

    public function test_the_link_is_decided_in_php_so_a_role_with_an_empty_key_still_resolves_by_its_legacy_name(): void
    {
        // Organisation 7 as live has it (measured 25 Dec 2026): its roles carry NO role_key, so only the exact legacy names resolve ("HR", "Admin").
        DB::table('tbluserprofilemaster')->where('id', self::OTHER_HR_ROLE)->update(['name' => 'HR', 'role_key' => null]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 40, 'name' => 'Admin', 'role_key' => '', 'sub_institute_id' => self::OTHER_ORG, 'status' => 1],
            ['id' => 41, 'name' => 'Recruiter', 'role_key' => null, 'sub_institute_id' => self::OTHER_ORG, 'status' => 1],
            ['id' => 42, 'name' => 'Old HR', 'role_key' => 'hr_manager', 'sub_institute_id' => self::OTHER_ORG, 'status' => 0],
        ]);
        $other = $this->bwPerson('Olu', 20, self::OTHER_ORG);

        $data = $this->htCall($other, 'GET', self::LIST)->assertOk()->json('data');

        $this->assertSame([self::OTHER_HR_ROLE, null, null], array_column($data['roles'], 'profile_id'), 'HR resolves by its legacy name; a role called Recruiter without a key does not resolve, so it is not linked');
        $this->assertSame([
            ['id' => 40, 'name' => 'Admin', 'role_key' => 'administrator'],
            ['id' => self::OTHER_HR_ROLE, 'name' => 'HR', 'role_key' => 'hr_manager'],
        ], $data['profiles'], 'only roles that resolve to a standard key, of this organisation, switched on');
    }

    // ── creating and renaming ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_new_role_gets_a_key_from_its_first_name_that_a_rename_never_changes(): void
    {
        $role = $this->htCall($this->admin, 'POST', self::LIST, ['name' => '  Panel   Chair ', 'can_recruit' => false, 'can_interview' => true])->assertCreated()->json('data');

        $this->assertSame('Panel Chair', $role['name'], 'trimmed, inner spaces collapsed');
        $this->assertSame('panel_chair', $role['role_key']);
        $this->assertSame([false, true, true], [$role['can_recruit'], $role['can_interview'], $role['active']]);
        $this->assertSame(40, $role['sort_order'], 'after the three built-in roles');
        $this->assertNull($role['profile_id']);
        $this->assertSame(4, DB::table('talent_team_roles')->where('sub_institute_id', self::ORG)->count(), 'the three built-in roles were added with it');

        $held = $this->bwPerson('Mem');
        $this->bwMember($held, 'Panel Chair', ['role_id' => $role['id']]);
        $legacy = $this->bwPerson('Leg');
        $this->bwMember($legacy, 'panel chair');   // a row from before the update: no role id, the word in another case
        $other = $this->bwPerson('Unr');
        $this->bwMember($other, 'Recruiter');

        $renamed = $this->htCall($this->admin, 'PUT', self::LIST . '/' . $role['id'], ['name' => 'Panel Lead'])->assertOk()->json('data');

        $this->assertSame('Panel Lead', $renamed['name']);
        $this->assertSame('panel_chair', $renamed['role_key'], 'the key never changes');
        $this->assertSame(2, $renamed['member_count']);

        foreach ([$held, $legacy] as $user) {
            $row = DB::table('talent_team_members')->where('user_id', $user)->first();
            $this->assertSame('Panel Lead', $row->role, 'the label copy follows the rename');
            $this->assertSame((int) $role['id'], (int) $row->role_id, 'a row that had no role id is moved onto the role');
        }

        $this->assertSame('Recruiter', DB::table('talent_team_members')->where('user_id', $other)->value('role'), 'another role is not touched');
    }

    public function test_a_name_is_unique_in_the_organisation_ignoring_case_and_at_most_thirty_characters(): void
    {
        $roles = $this->rolesByName();

        $duplicate = $this->htCall($this->admin, 'POST', self::LIST, ['name' => 'recruiter'])->assertStatus(422);
        $this->assertSame('There is already a role called "Recruiter". Choose a different name.', $duplicate->json('message'));

        $renamed = $this->htCall($this->admin, 'PUT', self::LIST . '/' . $roles['Interviewer']['id'], ['name' => 'RECRUITER'])->assertStatus(422);
        $this->assertSame('There is already a role called "Recruiter". Choose a different name.', $renamed->json('message'));

        $long = $this->htCall($this->admin, 'POST', self::LIST, ['name' => str_repeat('a', 31)])->assertStatus(422);
        $this->assertSame('A role name can have at most 30 characters.', $long->json('message'));
        $this->htCall($this->admin, 'POST', self::LIST, ['name' => str_repeat('b', 30)])->assertCreated();

        $empty = $this->htCall($this->admin, 'POST', self::LIST, ['name' => '   '])->assertStatus(422);
        $this->assertSame('Give the role a name.', $empty->json('message'));

        // saving a role under its own name (with another case) is not a clash with itself
        $this->htCall($this->admin, 'PUT', self::LIST . '/' . $roles['Recruiter']['id'], ['name' => 'RECRUITER'])->assertOk();
    }

    public function test_two_names_that_make_the_same_key_still_get_two_keys(): void
    {
        $first = $this->htCall($this->admin, 'POST', self::LIST, ['name' => 'Panel Chair'])->assertCreated()->json('data');
        $second = $this->htCall($this->admin, 'POST', self::LIST, ['name' => 'Panel-Chair!'])->assertCreated()->json('data');

        $this->assertSame('panel_chair', $first['role_key']);
        $this->assertSame('panel_chair_2', $second['role_key']);
    }

    // ── flags, the system role link, switching off ─────────────────────────────────────────────────────────────────────────────

    public function test_flags_and_the_system_role_link_change_and_only_standard_roles_of_the_organisation_can_be_linked(): void
    {
        $id = $this->rolesByName()['Interviewer']['id'];

        $changed = $this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['can_recruit' => true, 'can_interview' => false, 'profile_id' => 22])->assertOk()->json('data');
        $this->assertSame([true, false, 22, 'Recruiter'], [$changed['can_recruit'], $changed['can_interview'], $changed['profile_id'], $changed['profile_name']]);

        $sentence = 'That system role cannot be linked. Only the standard roles of this organisation can be.';
        // a role made on the Roles & Permissions screen has no key: it would promise access the API refuses
        $this->assertSame($sentence, $this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['profile_id' => self::CUSTOM_ROLE])->assertStatus(422)->json('message'));
        // another organisation's role, and one that does not exist
        $this->assertSame($sentence, $this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['profile_id' => self::OTHER_HR_ROLE])->assertStatus(422)->json('message'));
        $this->assertSame($sentence, $this->htCall($this->admin, 'POST', self::LIST, ['name' => 'Linked', 'profile_id' => 99999])->assertStatus(422)->json('message'));
        $this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['profile_id' => 'abc'])->assertStatus(422);

        $this->assertSame(22, (int) DB::table('talent_team_roles')->where('id', $id)->value('profile_id'), 'the refusals changed nothing');
        $this->assertSame(3, DB::table('talent_team_roles')->where('sub_institute_id', self::ORG)->count(), 'and the refused POST added no role (only the three built-in ones are there)');

        $this->assertNull($this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['profile_id' => null])->assertOk()->json('data.profile_id'), 'None clears the link');
    }

    public function test_a_role_is_switched_off_never_deleted_and_the_people_who_hold_it_keep_its_name(): void
    {
        $id = $this->rolesByName()['Interviewer']['id'];
        $holder = $this->bwPerson('Ivy');
        $this->bwMember($holder, 'Interviewer', ['role_id' => $id]);

        $this->htCall($this->admin, 'DELETE', self::LIST . '/' . $id)->assertStatus(405);

        $off = $this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['active' => false])->assertOk()->json('data');
        $this->assertFalse($off['active']);
        $this->assertSame(1, $off['member_count'], 'the people who hold it are still counted against it');
        $this->assertSame(1, DB::table('talent_team_roles')->where('id', $id)->count(), 'the row is still there');
        $this->assertSame('Interviewer', DB::table('talent_team_members')->where('user_id', $holder)->value('role'));

        $this->assertTrue($this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['active' => true])->assertOk()->json('data.active'));
    }

    public function test_a_change_that_names_a_field_with_a_wrong_type_is_refused_in_plain_words(): void
    {
        $id = $this->rolesByName()['Recruiter']['id'];

        $this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['sort_order' => -5])->assertStatus(422);
        $this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['active' => 'maybe'])->assertStatus(422);
        $this->htCall($this->admin, 'PUT', self::LIST . '/' . $id, ['name' => ''])->assertStatus(422);
        $this->assertSame('Recruiter', DB::table('talent_team_roles')->where('id', $id)->value('name'));
    }

    // ── tenancy ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_roles_are_never_listed_changed_or_confirmed_to_exist(): void
    {
        $mine = $this->rolesByName();
        $other = $this->bwPerson('Olu', 20, self::OTHER_ORG);

        $theirs = $this->htCall($other, 'GET', self::LIST)->assertOk()->json('data.roles');
        $this->assertCount(3, $theirs);
        $this->assertSame([], array_values(array_intersect(array_column($theirs, 'id'), array_column($mine, 'id'))), 'their roles are their own rows');

        $id = $mine['Recruiter']['id'];
        $this->htCall($other, 'PUT', self::LIST . '/' . $id, ['name' => 'Hijacked'])->assertNotFound();
        $this->assertSame('Recruiter', DB::table('talent_team_roles')->where('id', $id)->value('name'));
        $this->htCall($this->admin, 'PUT', self::LIST . '/99999', ['name' => 'Nobody'])->assertNotFound();

        // the same name in the other organisation is its own row
        $this->htCall($this->admin, 'POST', self::LIST, ['name' => 'Panel Chair'])->assertCreated();
        $this->htCall($other, 'POST', self::LIST, ['name' => 'Panel Chair'])->assertCreated();
    }

    // ── who may call it ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_who_may_read_and_who_may_write_is_decided_by_the_role_or_the_right_on_the_administration_screen(): void
    {
        $target = $this->rolesByName()['Interviewer']['id'];

        $people = [
            'an administrator' => [$this->admin, 200, 201, 200],
            'an HR manager' => [$this->hr, 200, 201, 200],
            'a recruiter reads only' => [$this->recruiter, 200, 403, 403],
            'an employee' => [$this->employee, 403, 403, 403],
            'a role with no rights' => [$this->bwPerson('Bare', $this->htCustomRole(35, 'Bare')), 403, 403, 403],
            // View alone does not read: many ordinary roles hold View on the Administration row only to see the menu item
            'a role with View only' => [$this->bwPerson('Viewer', $this->htCustomRole(32, 'Viewer', ['view'])), 403, 403, 403],
            'a role with View and Add may add but cannot read' => [$this->bwPerson('Adder', $this->htCustomRole(33, 'Adder', ['view', 'add'])), 403, 201, 403],
            'a role with Edit only reads and changes' => [$this->bwPerson('Solo', $this->htCustomRole(38, 'Solo editor', ['edit'])), 200, 403, 200],
            'a role with View and Edit' => [$this->bwPerson('Editor', $this->htCustomRole(34, 'Editor', ['view', 'edit'])), 200, 403, 200],
            'a role with Add and Edit but not View' => [$this->bwPerson('Blind', $this->htCustomRole(36, 'Blind', ['add', 'edit'])), 200, 201, 200],
        ];

        $n = 0;
        foreach ($people as $label => [$person, $get, $post, $put]) {
            $n++;
            $this->assertSame($get, $this->htCall($person, 'GET', self::LIST)->getStatusCode(), $label . ': read');
            $this->assertSame($post, $this->htCall($person, 'POST', self::LIST, ['name' => 'Role ' . $n])->getStatusCode(), $label . ': add a role');
            $this->assertSame($put, $this->htCall($person, 'PUT', self::LIST . '/' . $target, ['sort_order' => $n])->getStatusCode(), $label . ': change a role');
        }

        $this->assertSame(401, $this->htCall(null, 'GET', self::LIST)->getStatusCode(), 'no token');
    }

    public function test_the_answer_says_what_the_caller_may_do_so_the_screen_hides_the_rest(): void
    {
        $editor = $this->bwPerson('Ed', $this->htCustomRole(34, 'Editor', ['view', 'edit']));
        $editAndAdd = $this->bwPerson('Ann', $this->htCustomRole(36, 'Editor and adder', ['edit', 'add']));

        $permissions = fn (int $who) => $this->htCall($who, 'GET', self::LIST)->assertOk()->json('data.permissions');

        $this->assertSame(['can_manage' => true, 'can_add' => true, 'can_edit' => true, 'can_delete' => true], $permissions($this->admin));
        $this->assertSame(['can_manage' => true, 'can_add' => true, 'can_edit' => true, 'can_delete' => true], $permissions($this->hr));
        $this->assertSame(['can_manage' => false, 'can_add' => false, 'can_edit' => false, 'can_delete' => false], $permissions($this->recruiter));
        $this->assertSame(['can_manage' => true, 'can_add' => false, 'can_edit' => true, 'can_delete' => false], $permissions($editor));
        $this->assertSame(['can_manage' => true, 'can_add' => true, 'can_edit' => true, 'can_delete' => false], $permissions($editAndAdd));
    }

    public function test_a_role_that_only_holds_view_on_the_administration_screen_is_refused_the_read_too_and_a_role_that_holds_edit_may_read(): void
    {
        $this->rolesByName();   // the organisation's roles exist
        $viewer = $this->bwPerson('Vic', $this->htCustomRole(32, 'Viewer', ['view']));
        $editor = $this->bwPerson('Ed', $this->htCustomRole(34, 'Editor', ['edit']));

        $refused = $this->htCall($viewer, 'GET', self::LIST)->assertStatus(403);
        $this->assertSame('You do not have permission to perform this action.', $refused->json('message'));
        $this->assertStringNotContainsString('Recruiter', $refused->getContent(), 'nothing of the list leaks to a role that may only see the menu item');
        $this->assertSame(['HR Manager', 'Recruiter', 'Interviewer'], array_column($this->htCall($editor, 'GET', self::LIST)->assertOk()->json('data.roles'), 'name'));
    }

    // ── a host that has not had the update ─────────────────────────────────────────────────────────────────────────────────────

    public function test_before_the_update_the_list_is_the_three_built_in_roles_read_only_and_a_write_says_so(): void
    {
        $this->bwHiringRolesMigration()->down();
        $this->assertFalse(Schema::hasTable('talent_team_roles'));
        $this->assertFalse(TalentTeamRoles::ensureFor(self::ORG), 'nothing to seed into');

        $answer = $this->htCall($this->admin, 'GET', self::LIST)->assertOk()->json('data');

        $this->assertFalse($answer['ready']);
        $this->assertSame(['HR Manager', 'Recruiter', 'Interviewer'], array_column($answer['roles'], 'name'));
        $this->assertSame([null, null, null], array_column($answer['roles'], 'id'), 'built-in, not stored: they cannot be changed');
        $this->assertSame([], $answer['profiles']);
        $this->assertSame(['can_manage' => false, 'can_add' => false, 'can_edit' => false, 'can_delete' => false], $answer['permissions']);

        $refused = $this->htCall($this->admin, 'POST', self::LIST, ['name' => 'Panel Chair'])->assertStatus(409);
        $this->assertSame('This feature is not ready on this server yet.', $refused->json('message'));
        $this->htCall($this->admin, 'PUT', self::LIST . '/1', ['name' => 'Panel Chair'])->assertStatus(409);
    }

    public function test_the_migration_adds_what_it_says_does_nothing_the_second_time_and_down_removes_only_that(): void
    {
        $this->assertSame(
            ['id', 'sub_institute_id', 'role_key', 'name', 'can_recruit', 'can_interview', 'profile_id', 'sort_order', 'active', 'created_at', 'updated_at'],
            Schema::getColumnListing('talent_team_roles')
        );
        $this->assertTrue(Schema::hasColumn('talent_team_members', 'role_id'));

        $member = $this->bwPerson('Mem');
        $this->bwMember($member, 'Recruiter');
        DB::table('talent_team_roles')->insert(['sub_institute_id' => self::ORG, 'role_key' => 'x', 'name' => 'X', 'created_at' => now(), 'updated_at' => now()]);

        $this->bwApplyHiringRolesMigration();   // a second run
        $this->assertSame(1, DB::table('talent_team_roles')->count(), 'a second run keeps what is there');
        $this->assertSame(['can_recruit' => 0, 'can_interview' => 0, 'sort_order' => 0, 'active' => 1], (array) DB::table('talent_team_roles')->first(['can_recruit', 'can_interview', 'sort_order', 'active']), 'the defaults of the columns');

        $this->bwHiringRolesMigration()->down();
        $this->assertFalse(Schema::hasTable('talent_team_roles'));
        $this->assertFalse(Schema::hasColumn('talent_team_members', 'role_id'));
        $this->assertSame('Recruiter', DB::table('talent_team_members')->where('user_id', $member)->value('role'), 'the label copy is untouched');

        $this->bwApplyHiringRolesMigration();   // and up again
        $this->assertTrue(Schema::hasTable('talent_team_roles'));
        $this->assertTrue(Schema::hasColumn('talent_team_members', 'role_id'));
    }

    public function test_a_role_key_is_unique_inside_an_organisation_by_the_database_itself(): void
    {
        $row = ['sub_institute_id' => self::ORG, 'role_key' => 'panel_chair', 'name' => 'Panel Chair', 'created_at' => now(), 'updated_at' => now()];
        DB::table('talent_team_roles')->insert($row);
        DB::table('talent_team_roles')->insert(['sub_institute_id' => self::OTHER_ORG] + $row);

        $this->expectException(QueryException::class);
        DB::table('talent_team_roles')->insert(['name' => 'Another'] + $row);
    }
}
