<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * The modern way to give a person a role: PUT /api/employees-management/{id} (Roles and Permissions review, 14 Dec 2026). Its rules were written earlier (own role, rank) and had no
 * test; this pins them next to the two legacy paths that were closed in UserRoleEscalationTest, with the same people (BuildsRolePermissionsWorld).
 *
 *   - an employee cannot use the endpoint at all (`profile:admin,hr`);
 *   - nobody changes their OWN role;
 *   - HR hands out only roles strictly below their own (an HR manager cannot make an administrator, nor a person whose role is "Administrator" by name only);
 *   - a role of another organisation is refused;
 *   - an administrator may hand out any role of the organisation.
 */
class EmployeeRoleAssignmentTest extends TestCase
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

    private function holds(int $user): int
    {
        return (int) DB::table('tbluser')->where('id', $user)->value('user_profile_id');
    }

    public function test_an_employee_cannot_change_anyones_role_through_the_directory(): void
    {
        $this->asPerson('e1', 'PUT', '/api/employees-management/5', ['user_profile_id' => 801])->assertStatus(403);
        $this->asPerson('e1', 'PUT', '/api/employees-management/4', ['user_profile_id' => 801])->assertStatus(403);
        $this->assertSame(804, $this->holds(5));
        $this->assertSame(804, $this->holds(4));
    }

    public function test_nobody_changes_their_own_role_not_even_an_administrator(): void
    {
        $this->asPerson('h1', 'PUT', '/api/employees-management/2', ['user_profile_id' => 801])->assertStatus(403)->assertJsonPath('message', 'You cannot change your own role. Ask another administrator.');
        $this->asPerson('a1', 'PUT', '/api/employees-management/1', ['user_profile_id' => 804])->assertStatus(403);
        $this->assertSame(802, $this->holds(2));
        $this->assertSame(801, $this->holds(1));
    }

    public function test_hr_hands_out_only_roles_below_their_own(): void
    {
        $this->asPerson('h1', 'PUT', '/api/employees-management/5', ['user_profile_id' => 801])->assertStatus(403);
        $this->asPerson('h1', 'PUT', '/api/employees-management/5', ['user_profile_id' => 802])->assertStatus(403);
        $this->asPerson('h1', 'PUT', '/api/employees-management/5', ['user_profile_id' => 807])->assertStatus(403);   // "Administrator" by its name only
        $this->assertSame(804, $this->holds(5));

        $this->asPerson('h1', 'PUT', '/api/employees-management/5', ['user_profile_id' => 805])->assertOk();
        $this->assertSame(805, $this->holds(5));
    }

    public function test_a_role_of_another_organisation_is_refused(): void
    {
        $this->asPerson('a1', 'PUT', '/api/employees-management/5', ['user_profile_id' => 811])->assertStatus(422);
        $this->assertSame(804, $this->holds(5));
    }

    public function test_an_administrator_may_hand_out_any_role_of_their_organisation(): void
    {
        $this->asPerson('a1', 'PUT', '/api/employees-management/5', ['user_profile_id' => 801])->assertOk();
        $this->assertSame(801, $this->holds(5));
    }

    // ------------------------------------------------------------------ RP-021 creating a person is handing out a role too

    private function newPerson(int $profile, string $email = 'brandnew@example.test'): array
    {
        return ['first_name' => 'Brand', 'last_name' => 'New', 'email' => $email, 'user_profile_id' => $profile];
    }

    public function test_hr_cannot_create_an_administrator_or_a_role_as_high_as_their_own(): void
    {
        $before = DB::table('tbluser')->count();

        foreach ([801, 802, 807] as $profile) {
            $this->asPerson('h1', 'POST', '/api/employees-management', $this->newPerson($profile))->assertStatus(403)->assertJsonPath('message', 'You can only assign a role below your own.');
        }

        $this->asPerson('e1', 'POST', '/api/employees-management', $this->newPerson(804))->assertStatus(403);
        $this->assertSame($before, DB::table('tbluser')->count(), 'nobody was created');
    }

    public function test_a_role_of_another_organisation_cannot_be_given_to_a_new_person(): void
    {
        $before = DB::table('tbluser')->count();

        $this->asPerson('a1', 'POST', '/api/employees-management', $this->newPerson(811))->assertStatus(422);
        $this->asPerson('h1', 'POST', '/api/employees-management', $this->newPerson(811))->assertStatus(422);
        $this->assertSame($before, DB::table('tbluser')->count());
    }

    public function test_the_role_list_of_the_employee_form_does_not_offer_a_deleted_role(): void
    {
        // Deleting a role (RP-013) is a soft delete. The form's role list read every row of the organisation, so a deleted role stayed in the dropdown and picking it
        // failed with "That role does not belong to this organisation."
        $created = $this->asPerson('a1', 'POST', '/user/save_user_profile_g2g', ['name' => 'Short Lived'])->assertOk()->json('data.id');
        $names = fn () => collect($this->asPerson('a1', 'GET', '/api/employees-management/reference-data')->assertOk()->json('data.user_profiles'))->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains((int) $created, $names(), 'a live role is offered');

        $this->asPerson('a1', 'DELETE', '/user/delete_user_profile_g2g/' . $created)->assertOk();

        $this->assertNotContains((int) $created, $names(), 'a deleted role is not');
        $this->assertContains(804, $names(), 'the others are untouched');
    }
}
