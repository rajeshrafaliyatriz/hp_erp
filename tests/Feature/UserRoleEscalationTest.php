<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * Who can change a person's ROLE, and so who can make themselves an administrator (Roles and Permissions review, 14 Dec 2026; RP-001, RP-005, RP-018).
 *
 * Each of these was reachable by any signed-in employee before the review:
 *   - PUT/DELETE /api/user-signup/{id}: rewrite or delete any user of any organisation (profile, admin flag, password);
 *   - the legacy /user/add_user_profile and rights editors: rename, delete or re-stamp a role, with ids and organisation taken from the request;
 *   - the legacy /user/add_user create / update / delete: set `user_profile_id` to the Administrator profile, reset the administrator's password, deactivate anybody by id;
 *   - POST /api/import-users: bulk-create accounts.
 *
 * The real routes, middleware and controllers, in-memory tables, real tokens (BuildsRolePermissionsWorld). The legacy calls are made the way the mobile app makes them:
 * a token and `type=API`, with the organisation and the user named in the request body - which must now be ignored.
 */
class UserRoleEscalationTest extends TestCase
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

    private function legacy(string $who, string $method, string $uri, array $data = []): \Illuminate\Testing\TestResponse
    {
        return $this->asPerson($who, $method, $uri, $data + ['type' => 'API']);
    }

    private function user(int $id): object
    {
        return DB::table('tbluser')->where('id', $id)->first();
    }

    // ------------------------------------------------------------------ RP-001 /api/user-signup/{id}

    public function test_an_employee_cannot_rewrite_read_or_delete_a_person_through_user_signup(): void
    {
        $administrator = $this->user(1);

        $this->asPerson('e1', 'PUT', '/api/user-signup/1', ['password' => 'hacked-password', 'email' => 'owned@example.test', 'is_admin' => 1])->assertStatus(404);
        $this->asPerson('e1', 'PUT', '/api/user-signup/4', ['user_profile_id' => 801, 'is_admin' => 1])->assertStatus(404);
        $this->asPerson('e1', 'PUT', '/api/user-signup/12', ['sub_institute_id' => self::T, 'user_profile_id' => 801])->assertStatus(404);
        $this->asPerson('e1', 'DELETE', '/api/user-signup/5')->assertStatus(404);
        $this->asPerson('e1', 'DELETE', '/api/user-signup/12')->assertStatus(404);
        $this->asPerson('e1', 'GET', '/api/user-signup/1')->assertStatus(404);

        $this->assertEquals($administrator, $this->user(1), 'the administrator\'s account is exactly as it was');
        $this->assertSame(804, (int) $this->user(4)->user_profile_id, 'the employee did not promote themselves');
        $this->assertSame(0, (int) $this->user(4)->is_admin);
        $this->assertSame(self::OTHER, (int) $this->user(12)->sub_institute_id, 'nobody was moved between organisations');
        $this->assertNull($this->user(5)->deleted_at);
        $this->assertSame(2, DB::table('academic_year')->count(), 'no organisation lost its academic years');
    }

    public function test_an_organisation_administrator_is_not_a_platform_owner_either(): void
    {
        $this->asPerson('a1', 'PUT', '/api/user-signup/5', ['first_name' => 'Renamed'])->assertStatus(404);
        $this->asPerson('a1', 'DELETE', '/api/user-signup/5')->assertStatus(404);
        $this->assertSame('E2', $this->user(5)->first_name);
    }

    public function test_a_platform_owner_still_can_use_user_signup(): void
    {
        $this->asPerson('p1', 'PUT', '/api/user-signup/5', ['first_name' => 'Renamed'])->assertOk();
        $this->assertSame('Renamed', $this->user(5)->first_name);
    }

    // ------------------------------------------------------------------ RP-005 the legacy role and rights editors

    public function test_a_token_holder_cannot_use_the_legacy_role_and_rights_editors(): void
    {
        foreach (['e1', 'h1'] as $who) {
            $this->legacy($who, 'DELETE', '/user/add_user_profile/805')->assertStatus(403);
            $this->legacy($who, 'PUT', '/user/add_user_profile/804', ['profile_name' => 'Administrator', 'sub_institute_id' => self::T])->assertStatus(403);
            $this->legacy($who, 'POST', '/user/add_user_profile', ['profile_name' => 'Boss', 'sub_institute_id' => self::T])->assertStatus(403);
            $this->legacy($who, 'POST', '/user/add_groupwise_rights', ['sub_institute_id' => self::T, 'profile_id' => 804])->assertStatus(403);
            $this->legacy($who, 'GET', '/user/ajax_groupwiserights', ['sub_institute_id' => self::T, 'profile_id' => 801])->assertStatus(403);
            $this->legacy($who, 'POST', '/user/user_profile_wise_menu_rights', ['profile_id' => 804])->assertStatus(403);
            $this->legacy($who, 'POST', '/user/add_individual_rights', ['profile_id' => 804])->assertStatus(403);
            $this->legacy($who, 'POST', '/user/mobile_app_menu_rights/store', ['profile_id' => 804])->assertStatus(403);
        }

        $this->assertNull(DB::table('tbluserprofilemaster')->where('id', 805)->value('deleted_at'));
        $this->assertSame('Employee', DB::table('tbluserprofilemaster')->where('id', 804)->value('name'));
        $this->assertSame(9, DB::table('tbluserprofilemaster')->count());
    }

    public function test_an_administrator_still_passes_the_legacy_gate(): void
    {
        $status = $this->legacy('a1', 'GET', '/user/add_user_profile')->status();

        $this->assertNotContains($status, [401, 403], 'the gate lets an administrator through (what the screen then does is its own business)');
    }

    // ------------------------------------------------------------------ RP-001 the legacy person editor

    public function test_an_employee_cannot_reset_someone_elses_password_through_the_legacy_user_route(): void
    {
        $before = $this->user(1);

        $this->legacy('e1', 'PUT', '/user/add_user/1', ['sub_institute_id' => self::T, 'user_id' => 1, 'password' => 'hacked', 'first_name' => 'Pwned'])->assertStatus(403);
        $this->legacy('e1', 'PUT', '/user/add_user/2', ['sub_institute_id' => self::T, 'user_id' => 1, 'password' => 'hacked'])->assertStatus(403);

        $this->assertEquals($before, $this->user(1));
        $this->assertSame('original-hash-h1', $this->user(2)->password);
    }

    public function test_a_person_cannot_change_their_own_role_but_can_edit_their_own_details(): void
    {
        $this->legacy('e1', 'PUT', '/user/add_user/4', ['user_profile_id' => 801])->assertStatus(403)->assertJsonPath('message', 'You cannot change your own role. Ask another administrator.');
        $this->assertSame(804, (int) $this->user(4)->user_profile_id);

        $this->legacy('e1', 'PUT', '/user/add_user/4', ['first_name' => 'Eve', 'user_profile_id' => 804, 'sub_institute_id' => self::OTHER, 'user_id' => 1, 'is_admin' => 1])->assertOk();

        $row = $this->user(4);
        $this->assertSame('Eve', $row->first_name, 'self-service still works');
        $this->assertSame(804, (int) $row->user_profile_id);
        $this->assertSame(self::T, (int) $row->sub_institute_id, 'the organisation in the request body is ignored');
        $this->assertSame(0, (int) $row->is_admin);
        $this->assertSame(4, (int) $row->updated_by, 'the acting user is the token\'s owner, not the user_id in the request');
    }

    public function test_hr_hands_out_only_roles_below_their_own(): void
    {
        $this->legacy('h1', 'PUT', '/user/add_user/5', ['user_profile_id' => 801])->assertStatus(403)->assertJsonPath('message', 'You can only assign a role below your own.');
        $this->legacy('h1', 'PUT', '/user/add_user/5', ['user_profile_id' => 802])->assertStatus(403);
        $this->legacy('h1', 'PUT', '/user/add_user/5', ['user_profile_id' => 807])->assertStatus(403);   // "Administrator" by name only
        $this->legacy('h1', 'PUT', '/user/add_user/5', ['user_profile_id' => 811])->assertStatus(403)->assertJsonPath('message', 'That role does not belong to this organisation.');
        $this->assertSame(804, (int) $this->user(5)->user_profile_id);

        $this->legacy('h1', 'PUT', '/user/add_user/5', ['user_profile_id' => 803])->assertOk();
        $this->assertSame(803, (int) $this->user(5)->user_profile_id);
        $this->legacy('h1', 'PUT', '/user/add_user/5', ['user_profile_id' => 805])->assertOk();
        $this->assertSame(805, (int) $this->user(5)->user_profile_id);
    }

    public function test_an_administrator_may_hand_out_any_role_of_their_own_organisation_and_no_other(): void
    {
        $this->legacy('a1', 'PUT', '/user/add_user/5', ['user_profile_id' => 801])->assertOk();
        $this->assertSame(801, (int) $this->user(5)->user_profile_id);

        $this->legacy('a1', 'PUT', '/user/add_user/5', ['user_profile_id' => 811])->assertStatus(403);
        $this->assertSame(801, (int) $this->user(5)->user_profile_id);
    }

    public function test_hr_cannot_touch_an_administrators_account(): void
    {
        $before = $this->user(1);

        $this->legacy('h1', 'PUT', '/user/add_user/1', ['password' => 'hacked'])->assertStatus(403)->assertJsonPath('message', 'You cannot change an account whose role is at or above your own.');
        $this->legacy('h1', 'DELETE', '/user/add_user/1')->assertStatus(403);

        $this->assertEquals($before, $this->user(1));
    }

    public function test_an_administrator_cannot_reach_into_another_organisation_whatever_the_request_names(): void
    {
        $before = $this->user(12);

        $this->legacy('a1', 'PUT', '/user/add_user/12', ['sub_institute_id' => self::OTHER, 'first_name' => 'X', 'password' => 'hacked'])->assertStatus(404);
        $this->legacy('a1', 'PUT', '/user/add_user/12', ['sub_institute_id' => self::T, 'first_name' => 'X'])->assertStatus(404);
        $this->legacy('a1', 'DELETE', '/user/add_user/12', ['sub_institute_id' => self::OTHER])->assertStatus(404);

        $this->assertEquals($before, $this->user(12));
    }

    public function test_deactivating_a_person_is_for_those_who_manage_them(): void
    {
        $this->legacy('e1', 'DELETE', '/user/add_user/5')->assertStatus(403);
        $this->assertSame(1, (int) $this->user(5)->status);

        $this->legacy('a1', 'DELETE', '/user/add_user/1')->assertStatus(403);   // not their own account
        $this->assertSame(1, (int) $this->user(1)->status);

        $this->legacy('a1', 'DELETE', '/user/add_user/5', ['user_id' => 99])->assertOk();
        $row = $this->user(5);
        $this->assertSame(0, (int) $row->status);
        $this->assertSame(1, (int) $row->deleted_by, 'recorded against the token\'s owner');
        $this->assertNotNull($row->deleted_at);
    }

    public function test_creating_a_person_needs_hr_or_an_administrator_and_a_role_the_creator_may_hand_out(): void
    {
        $new = ['user_name' => 'newbie', 'email' => 'newbie@example.test', 'first_name' => 'New', 'sub_institute_id' => self::OTHER, 'user_id' => 11];

        $this->legacy('e1', 'POST', '/user/add_user', $new + ['user_profile_id' => 804])->assertStatus(403)->assertJsonPath('message', 'Only an administrator or HR can add a person.');
        $this->legacy('h1', 'POST', '/user/add_user', $new + ['user_profile_id' => 801])->assertStatus(403);
        $this->assertSame(0, DB::table('tbluser')->where('email', 'newbie@example.test')->count());

        $this->legacy('h1', 'POST', '/user/add_user', $new + ['user_profile_id' => 804])->assertOk();

        $created = DB::table('tbluser')->where('email', 'newbie@example.test')->first();
        $this->assertNotNull($created);
        $this->assertSame(self::T, (int) $created->sub_institute_id, 'the new person belongs to the creator\'s organisation, not the one the request named');
        $this->assertSame(2, (int) $created->created_by);
        $this->assertSame(0, (int) $created->is_admin);
    }

    // ------------------------------------------------------------------ RP-018 bulk import

    public function test_only_an_administrator_or_hr_may_bulk_import_people(): void
    {
        $this->asPerson('e1', 'POST', '/api/import-users', [])->assertStatus(403);
        $this->assertNotContains($this->asPerson('h1', 'POST', '/api/import-users', [])->status(), [401, 403]);
        $this->assertNotContains($this->asPerson('a1', 'POST', '/api/import-users', [])->status(), [401, 403]);
    }
}
