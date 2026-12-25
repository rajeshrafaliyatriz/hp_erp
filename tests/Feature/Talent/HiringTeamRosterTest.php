<?php

namespace Tests\Feature\Talent;

use App\Services\Org\Concerns\RepointsReferences;
use App\Services\Talent\BulkApplicationService;
use App\Services\Talent\HiringTeamReader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsHiringTeamWorld;
use Tests\TestCase;

/**
 * The hiring team roster of Talent > Administration (25 Dec 2026, Talent round 2): `GET / POST / PUT / DELETE api/talent/hiring-team`, now with hiring roles from the database,
 * the real employee number, a picker that searches the server, the system role each member really has, and rights that follow Roles & Permissions.
 *
 * Real routes, real middleware, real tokens, in-memory sqlite. The roles themselves are HiringRolesTest.
 */
class HiringTeamRosterTest extends TestCase
{
    use BuildsHiringTeamWorld;

    private const TEAM = '/api/talent/hiring-team';

    private const ROLES = '/api/talent/hiring-roles';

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

    /** @param array<string, mixed> $query @return array<string, mixed> the answer's `data` */
    private function roster(?int $as = null, array $query = []): array
    {
        $uri = self::TEAM . ($query === [] ? '' : '?' . http_build_query($query));

        return $this->htCall($as ?? $this->admin, 'GET', $uri)->assertOk()->json('data');
    }

    private function roleId(string $name): int
    {
        $roles = $this->htCall($this->admin, 'GET', self::ROLES)->assertOk()->json('data.roles');

        return (int) array_column($roles, 'id', 'name')[$name];
    }

    /** @param array<string, mixed> $change */
    private function changeRole(int $id, array $change): void
    {
        $this->htCall($this->admin, 'PUT', self::ROLES . '/' . $id, $change)->assertOk();
    }

    /** @return list<string> the names the roster lists, in its order */
    private function names(array $data): array
    {
        return array_column($data['members'], 'name');
    }

    // ── adding and changing ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_adding_a_person_with_a_role_id_stores_the_id_and_the_name_as_a_label_copy(): void
    {
        $person = $this->htPerson('Asha', 17, self::ORG, ['employee_no' => 'E-0042']);
        $interviewer = $this->roleId('Interviewer');

        $item = $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $person, 'role_id' => $interviewer])->assertCreated()->json('data');

        $row = DB::table('talent_team_members')->where('user_id', $person)->first();
        $this->assertSame('Interviewer', $row->role, 'the label copy');
        $this->assertSame($interviewer, (int) $row->role_id);
        $this->assertSame([$interviewer, 'Interviewer', 'interviewer', true], [$item['role_id'], $item['role'], $item['role_key'], $item['role_active']]);
        $this->assertSame([false, true], [$item['can_recruit'], $item['can_interview']]);
        $this->assertSame(['Asha Tester', 'AT', 'E-0042', true], [$item['name'], $item['initials'], $item['employee_no'], $item['active']]);
        $this->assertSame('2026-12-22', $item['added_on']);
    }

    public function test_the_older_screen_that_sends_the_role_word_still_works_in_any_case_and_an_unknown_word_is_refused(): void
    {
        $recruiter = $this->roleId('Recruiter');
        $ann = $this->htPerson('Ann');

        $item = $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $ann, 'role' => ' recruiter '])->assertCreated()->json('data');
        $this->assertSame([$recruiter, 'Recruiter'], [$item['role_id'], $item['role']], 'the stored word is the role\'s own spelling');
        $this->assertSame('Recruiter', DB::table('talent_team_members')->where('user_id', $ann)->value('role'));

        $bo = $this->htPerson('Bo');
        $unknown = $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $bo, 'role' => 'Janitor'])->assertStatus(422);
        $this->assertSame('Choose one of the hiring roles on the list.', $unknown->json('message'));
        $none = $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $bo])->assertStatus(422);
        $this->assertSame('Choose a role for this person.', $none->json('message'));
        $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $bo, 'role_id' => 99999])->assertStatus(422);
        $this->assertSame(0, DB::table('talent_team_members')->where('user_id', $bo)->count());
    }

    public function test_the_same_person_cannot_be_added_twice_and_nobody_from_another_organisation_can_be_added(): void
    {
        $ann = $this->htPerson('Ann');
        $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $ann, 'role' => 'Recruiter'])->assertCreated();
        $again = $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $ann, 'role' => 'Interviewer'])->assertStatus(422);
        $this->assertSame('That person is already on the hiring team.', $again->json('message'));

        $stranger = $this->htPerson('Zed', 17, self::OTHER_ORG);
        $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $stranger, 'role' => 'Recruiter'])->assertNotFound();
        $foreignDepartment = $this->htDepartment('Elsewhere', self::OTHER_ORG);
        $bo = $this->htPerson('Bo');
        $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $bo, 'role' => 'Recruiter', 'department_id' => $foreignDepartment])->assertNotFound();
        $this->assertSame(1, DB::table('talent_team_members')->count());
    }

    public function test_a_role_can_be_changed_and_a_role_that_is_switched_off_cannot_be_given(): void
    {
        $recruiter = $this->roleId('Recruiter');
        $interviewer = $this->roleId('Interviewer');
        $cy = $this->htPerson('Cy');
        $member = (int) $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $cy, 'role_id' => $recruiter])->assertCreated()->json('data.id');

        $changed = $this->htCall($this->admin, 'PUT', self::TEAM . '/' . $member, ['role_id' => $interviewer])->assertOk()->json('data');
        $this->assertSame(['Interviewer', $interviewer], [$changed['role'], $changed['role_id']]);
        $this->assertSame('Interviewer', DB::table('talent_team_members')->where('id', $member)->value('role'));

        $this->changeRole($recruiter, ['active' => false]);
        $sentence = 'The role "Recruiter" is switched off. Choose another role, or switch it on under Manage roles.';

        $this->assertSame($sentence, $this->htCall($this->admin, 'PUT', self::TEAM . '/' . $member, ['role_id' => $recruiter])->assertStatus(422)->json('message'));
        $this->assertSame($sentence, $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $this->htPerson('Di'), 'role_id' => $recruiter])->assertStatus(422)->json('message'));
        $this->assertSame($sentence, $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $this->htPerson('Ed'), 'role' => 'Recruiter'])->assertStatus(422)->json('message'));
        $this->assertSame('Interviewer', DB::table('talent_team_members')->where('id', $member)->value('role'), 'the refusals changed nothing');

        // saving the role a person already holds is not a change, so it is not refused when that role has since been switched off
        $this->changeRole($interviewer, ['active' => false]);
        $saved = $this->htCall($this->admin, 'PUT', self::TEAM . '/' . $member, ['role_id' => $interviewer, 'role' => 'Interviewer', 'active' => false])->assertOk()->json('data');
        $this->assertSame(['Interviewer', false, false], [$saved['role'], $saved['active'], $saved['role_active']]);
    }

    public function test_a_member_of_a_switched_off_role_keeps_the_name_and_stops_counting_for_the_flags(): void
    {
        $recruiterRole = $this->roleId('Recruiter');
        $dee = $this->htPerson('Dee');
        $this->bwMember($dee, 'Recruiter', ['role_id' => $recruiterRole]);
        $service = app(BulkApplicationService::class);

        $before = $this->roster()['members'][0];
        $this->assertSame([true, true, true], [$before['can_recruit'], $before['can_interview'], $before['role_active']]);
        $this->assertTrue($service->isRecruiterOfTenant(self::ORG, $dee));

        $this->changeRole($recruiterRole, ['active' => false]);

        $data = $this->roster();
        $item = $data['members'][0];
        $this->assertSame(['Recruiter', false, false, false], [$item['role'], $item['role_active'], $item['can_recruit'], $item['can_interview']]);
        $this->assertFalse($service->isRecruiterOfTenant(self::ORG, $dee));
        $this->assertSame(['HR Manager', 'Interviewer'], array_column($data['roles'], 'name'), 'the Add dialog offers only the roles that are switched on');
        $this->assertSame(['HR Manager' => 0, 'Interviewer' => 0], $data['summary']['by_role'], 'the header counts the roles that are on the list');
        $this->assertSame(1, $data['summary']['total'], 'but the person is still on the team');
    }

    public function test_a_person_is_removed_and_can_be_added_again_and_the_newest_row_is_the_one_that_counts(): void
    {
        $ann = $this->htPerson('Ann');
        $first = (int) $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $ann, 'role' => 'Recruiter'])->assertCreated()->json('data.id');

        $this->htCall($this->admin, 'DELETE', self::TEAM . '/' . $first)->assertOk();
        $this->assertNotNull(DB::table('talent_team_members')->where('id', $first)->value('deleted_at'), 'a soft delete: the row stays');
        $this->assertSame([], $this->roster()['members']);
        $this->assertContains($ann, array_column($this->roster()['assignable'], 'id'), 'assignable again');
        $this->assertNull(HiringTeamReader::membershipForUser(self::ORG, $ann));
        $this->htCall($this->admin, 'DELETE', self::TEAM . '/' . $first)->assertNotFound();

        $second = (int) $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $ann, 'role' => 'Interviewer'])->assertCreated()->json('data.id');
        $this->assertNotSame($first, $second);
        $this->assertSame([$second, 'Interviewer'], [HiringTeamReader::membershipForUser(self::ORG, $ann)['id'], HiringTeamReader::membershipForUser(self::ORG, $ann)['role']]);
    }

    // ── the picker ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_picker_offers_active_people_who_are_not_on_the_team_and_narrows_by_what_is_typed(): void
    {
        $active = $this->htPerson('Aaron', 17, self::ORG, ['employee_no' => 'E-100']);
        $disabled = $this->htPerson('Dora', 17, self::ORG, ['status' => 0]);
        $gone = $this->htPerson('Gina', 17, self::ORG, ['deleted_at' => '2026-12-01 09:00:00']);
        $member = $this->htPerson('Mel');
        $this->bwMember($member, 'Recruiter');
        $elsewhere = $this->htPerson('Zed', 17, self::OTHER_ORG);

        $data = $this->roster();
        $ids = array_column($data['assignable'], 'id');

        $this->assertContains($active, $ids);
        foreach (['disabled (status 0)' => $disabled, 'deleted' => $gone, 'already on the team' => $member, 'another organisation' => $elsewhere] as $why => $id) {
            $this->assertNotContains($id, $ids, $why);
        }
        $this->assertSame(count($ids), $data['assignable_total']);
        $this->assertFalse($data['assignable_capped']);

        $email = (string) DB::table('tbluser')->where('id', $active)->value('email');
        foreach (['by first name' => 'aaron', 'by employee number' => 'E-100', 'by e-mail' => $email, 'by two words' => 'Aaron Tester', 'by a part of the number' => '-10'] as $how => $q) {
            $this->assertSame([$active], array_column($this->roster(null, ['q' => $q])['assignable'], 'id'), $how);
        }

        $none = $this->roster(null, ['q' => 'nobody-is-called-this']);
        $this->assertSame([[], 0, false], [$none['assignable'], $none['assignable_total'], $none['assignable_capped']]);
    }

    public function test_the_picker_shows_at_most_fifty_and_says_how_many_there_are(): void
    {
        foreach (range(1, 60) as $i) {
            $this->htPerson('Bulk', 17, self::ORG, ['last_name' => sprintf('N%02d', $i)]);
        }

        $data = $this->roster(null, ['q' => 'Bulk']);
        $this->assertCount(50, $data['assignable']);
        $this->assertSame(60, $data['assignable_total']);
        $this->assertTrue($data['assignable_capped']);

        $one = $this->roster(null, ['q' => 'Bulk N07']);
        $this->assertSame([1, 1, false], [count($one['assignable']), $one['assignable_total'], $one['assignable_capped']]);
    }

    public function test_the_employee_number_is_the_real_one_and_the_supervisor_link_is_never_shown_or_searched(): void
    {
        $eve = $this->htPerson('Eve', 17, self::ORG, ['employee_no' => 'E-0042', 'employee_id' => '9001']);
        $plain = $this->htPerson('Pat');

        $inPicker = array_column($this->roster()['assignable'], 'employee_no', 'id');
        $this->assertSame('E-0042', $inPicker[$eve]);
        $this->assertNull($inPicker[$plain], 'a person with no number has none, not their supervisor\'s');

        $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $eve, 'role' => 'Recruiter'])->assertCreated();
        $item = $this->roster()['members'][0];
        $this->assertSame('E-0042', $item['employee_no']);
        $this->assertSame(['Eve Tester'], $this->names($this->roster(null, ['search' => 'E-0042'])), 'found by the number');
        $this->assertSame([], $this->names($this->roster(null, ['search' => '9001'])), 'not by the supervisor link');
    }

    // ── the roster list ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_roster_filters_by_role_status_and_search_and_counts_every_active_role(): void
    {
        $engineering = $this->htDepartment('Engineering');
        $ann = $this->htPerson('Ann', 17, self::ORG, ['employee_no' => 'E-1']);
        $bo = $this->htPerson('Bo');
        $cy = $this->htPerson('Cy');
        $this->bwMember($ann, 'Recruiter', ['department_id' => $engineering]);
        $this->bwMember($bo, 'Interviewer', ['active' => 0]);
        $this->bwMember($cy, 'HR Manager');

        $all = $this->roster();
        $this->assertSame(['Cy Tester', 'Bo Tester', 'Ann Tester'], $this->names($all), 'by role word, then name');
        $this->assertSame([3, 2], [$all['summary']['total'], $all['summary']['active']], 'three people, two of them active');
        $this->assertSame(['HR Manager' => 1, 'Recruiter' => 1, 'Interviewer' => 1], $all['summary']['by_role'], 'in the order of the role list');
        $this->assertSame(['Engineering'], array_column($all['departments'], 'name'));

        $this->assertSame(['Ann Tester'], $this->names($this->roster(null, ['role' => 'recruiter'])));
        $this->assertSame(['Bo Tester'], $this->names($this->roster(null, ['active' => '0'])));
        $this->assertSame(['Cy Tester', 'Ann Tester'], $this->names($this->roster(null, ['active' => 'true'])));
        $this->assertSame(['Ann Tester'], $this->names($this->roster(null, ['search' => 'engineer'])), 'by department');
        $this->assertSame(['Bo Tester'], $this->names($this->roster(null, ['search' => 'bo tester'])), 'two words');

        // the filtered answer counts what it lists, and still has every role in the header
        $filtered = $this->roster(null, ['role' => 'Recruiter']);
        $this->assertSame(['HR Manager' => 0, 'Recruiter' => 1, 'Interviewer' => 0], $filtered['summary']['by_role']);
    }

    public function test_another_organisations_members_are_never_listed_changed_or_removed(): void
    {
        $theirs = $this->htPerson('Zed', 17, self::OTHER_ORG);
        $theirMember = $this->bwMember($theirs, 'Recruiter', [], self::OTHER_ORG);
        $other = $this->bwPerson('Olu', 20, self::OTHER_ORG);

        $this->assertSame([], $this->roster()['members']);
        $this->assertSame(['Zed Tester'], $this->names($this->roster($other)));
        $this->htCall($this->admin, 'PUT', self::TEAM . '/' . $theirMember, ['active' => false])->assertNotFound();
        $this->htCall($this->admin, 'DELETE', self::TEAM . '/' . $theirMember)->assertNotFound();
        $this->assertSame([1, null], [(int) DB::table('talent_team_members')->where('id', $theirMember)->value('active'), DB::table('talent_team_members')->where('id', $theirMember)->value('deleted_at')]);
    }

    // ── the system role each member really has ────────────────────────────────────────────────────────────────────────────────

    public function test_each_member_shows_the_system_role_they_really_have_and_whether_it_can_open_recruitment(): void
    {
        $this->htGrant(22, self::RECRUITMENT_SCREEN, ['view']);

        $people = [
            'eli' => [$this->htPerson('Eli', 17), 17],
            'rae' => [$this->htPerson('Rae', 22), 22],
            'ada' => [$this->htPerson('Ada', 20), 20],
            'cam' => [$this->htPerson('Cam', self::CUSTOM_ROLE), self::CUSTOM_ROLE],
            'hal' => [$this->htPerson('Hal', 19), 19],
            'nia' => [$this->htPerson('Nia', 17, self::ORG, ['user_profile_id' => null]), null],
            'oz' => [$this->htPerson('Oz', 17, self::ORG, ['user_profile_id' => 999]), 999],
        ];
        foreach ($people as [$id]) {
            $this->bwMember($id, 'Interviewer');
        }

        $items = array_column($this->roster()['members'], null, 'name');
        $of = fn (string $name) => $items[$name . ' Tester'];

        $this->assertSame(['id' => 17, 'name' => 'Employee', 'key' => 'employee'], $of('Eli')['system_role']);
        $this->assertFalse($of('Eli')['can_open_recruitment'], 'an Employee holds no View on Recruitment');
        $this->assertSame(['id' => 22, 'name' => 'Recruiter', 'key' => 'recruiter'], $of('Rae')['system_role']);
        $this->assertTrue($of('Rae')['can_open_recruitment']);
        $this->assertSame(['id' => 20, 'name' => 'Admin', 'key' => 'administrator'], $of('Ada')['system_role']);
        $this->assertTrue($of('Ada')['can_open_recruitment'], 'an administrator is always let in, like the shell does');
        $this->assertSame(['id' => self::CUSTOM_ROLE, 'name' => 'Panel Coordinator', 'key' => null], $of('Cam')['system_role'], 'a role made on the Roles & Permissions screen has no key');
        $this->assertFalse($of('Cam')['can_open_recruitment']);
        $this->assertSame(['id' => 19, 'name' => 'HR Manager', 'key' => 'hr_manager'], $of('Hal')['system_role']);
        $this->assertFalse($of('Hal')['can_open_recruitment'], 'HR holds no row for the screen here');
        $this->assertNull($of('Nia')['system_role']);
        $this->assertNull($of('Nia')['can_open_recruitment']);
        $this->assertNull($of('Oz')['system_role'], 'a role that no longer exists');

        // the Recruitment menu row cannot be found: nobody but an administrator can be judged
        DB::table('tblmenumaster_g2g')->where('access_link', self::RECRUITMENT_SCREEN)->delete();
        Cache::flush();
        $items = array_column($this->roster()['members'], null, 'name');
        $this->assertNull($items['Eli Tester']['can_open_recruitment']);
        $this->assertNull($items['Rae Tester']['can_open_recruitment']);
        $this->assertTrue($items['Ada Tester']['can_open_recruitment']);
    }

    public function test_the_reader_answers_the_drawers_question_the_same_way_the_roster_does(): void
    {
        $this->htGrant(22, self::RECRUITMENT_SCREEN, ['view']);
        $dept = $this->htDepartment('Engineering');
        $fay = $this->htPerson('Fay', 22, self::ORG, ['department_id' => $dept]);

        $this->assertNull(HiringTeamReader::membershipForUser(self::ORG, $fay), 'not a member');

        $older = $this->bwMember($fay, 'Interviewer', ['department_id' => $dept]);
        $newer = $this->bwMember($fay, 'Recruiter');   // an old duplicate: the newest live row is the one that counts

        $membership = HiringTeamReader::membershipForUser(self::ORG, $fay);
        $this->assertSame(
            ['id', 'role_id', 'role', 'role_key', 'role_active', 'can_recruit', 'can_interview', 'active', 'department_id', 'department', 'added_on', 'system_role', 'can_open_recruitment'],
            array_keys($membership)
        );
        $this->assertSame([$newer, 'Recruiter', 'recruiter', true], [$membership['id'], $membership['role'], $membership['role_key'], $membership['can_recruit']]);
        $this->assertSame(['id' => 22, 'name' => 'Recruiter', 'key' => 'recruiter'], $membership['system_role']);
        $this->assertTrue($membership['can_open_recruitment']);

        // the roster says the same about this member: the two cannot disagree
        $item = HiringTeamReader::find(self::ORG, $newer);
        $this->assertSame($membership, array_intersect_key($item, $membership));

        DB::table('talent_team_members')->where('id', $newer)->update(['deleted_at' => '2026-12-23 10:00:00']);
        $this->assertSame([$older, 'Interviewer', 'Engineering'], [HiringTeamReader::membershipForUser(self::ORG, $fay)['id'], HiringTeamReader::membershipForUser(self::ORG, $fay)['role'], HiringTeamReader::membershipForUser(self::ORG, $fay)['department']]);

        $this->assertNull(HiringTeamReader::membershipForUser(self::OTHER_ORG, $fay), 'another organisation');
        $this->assertNull(HiringTeamReader::membershipForUser(self::ORG, 0));

        Schema::drop('talent_team_members');
        $this->assertFalse(HiringTeamReader::available());
        $this->assertNull(HiringTeamReader::membershipForUser(self::ORG, $fay), 'no table, nobody');
        $this->assertSame([], HiringTeamReader::eligible(self::ORG, 'can_recruit'));
    }

    public function test_the_system_role_and_the_recruitment_question_can_be_asked_for_a_person_or_a_role(): void
    {
        $this->htGrant(22, self::RECRUITMENT_SCREEN, ['view']);
        $rae = $this->htPerson('Rae', 22);
        $gone = $this->htPerson('Gus', 22, self::ORG, ['deleted_at' => '2026-12-01 09:00:00']);

        $this->assertSame(['id' => 22, 'name' => 'Recruiter', 'key' => 'recruiter'], HiringTeamReader::systemRoleFor(self::ORG, $rae));
        $this->assertNull(HiringTeamReader::systemRoleFor(self::OTHER_ORG, $rae), 'another organisation');
        $this->assertNull(HiringTeamReader::systemRoleFor(self::ORG, $gone), 'a person who has left');
        $this->assertNull(HiringTeamReader::systemRoleFor(self::ORG, 0));

        $this->assertTrue(HiringTeamReader::canOpenRecruitment(self::ORG, 22));
        $this->assertFalse(HiringTeamReader::canOpenRecruitment(self::ORG, 17));
        $this->assertTrue(HiringTeamReader::canOpenRecruitment(self::ORG, 20), 'an administrator');
        $this->assertNull(HiringTeamReader::canOpenRecruitment(self::ORG, null));
        $this->assertNull(HiringTeamReader::canOpenRecruitment(self::ORG, 0));
    }

    // ── what the caller may do ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_roster_says_what_the_caller_may_do_and_only_a_person_who_can_add_is_shown_the_people_to_add(): void
    {
        $editor = $this->bwPerson('Ed', $this->htCustomRole(34, 'Editor', ['edit']));

        $admin = $this->roster();
        $this->assertSame(['can_manage' => true, 'can_add' => true, 'can_edit' => true, 'can_delete' => true], $admin['permissions']);
        $this->assertNotSame([], $admin['assignable']);

        $reads = [
            'a recruiter' => [$this->recruiter, ['can_manage' => false, 'can_add' => false, 'can_edit' => false, 'can_delete' => false]],
            'a role with Edit only' => [$editor, ['can_manage' => true, 'can_add' => false, 'can_edit' => true, 'can_delete' => false]],
        ];

        foreach ($reads as $who => [$person, $expected]) {
            $data = $this->roster($person);
            $this->assertSame($expected, $data['permissions'], $who);
            $this->assertSame([[], 0, false], [$data['assignable'], $data['assignable_total'], $data['assignable_capped']], $who . ' is not shown the people who could be added');
        }
    }

    public function test_the_roster_is_read_by_the_recruiting_roles_or_a_role_that_holds_edit_and_every_write_follows_its_own_right(): void
    {
        $people = [
            'an administrator' => [$this->admin, 200, 201, 200, 200],
            'an HR manager' => [$this->hr, 200, 201, 200, 200],
            'a recruiter reads only' => [$this->recruiter, 200, 403, 403, 403],
            'an employee' => [$this->employee, 403, 403, 403, 403],
            // View alone does not read: many ordinary roles hold View on the Administration row only to see the menu item
            'a role with View only' => [$this->bwPerson('Viewer', $this->htCustomRole(32, 'Viewer', ['view'])), 403, 403, 403, 403],
            'a role with View and Add' => [$this->bwPerson('Adder', $this->htCustomRole(33, 'Adder', ['view', 'add'])), 403, 201, 403, 403],
            'a role with View and Edit' => [$this->bwPerson('Editor', $this->htCustomRole(34, 'Editor', ['view', 'edit'])), 200, 403, 200, 403],
            'a role with View and Delete' => [$this->bwPerson('Deleter', $this->htCustomRole(35, 'Deleter', ['view', 'delete'])), 403, 403, 403, 200],
            'a role with Edit and Delete' => [$this->bwPerson('Both', $this->htCustomRole(36, 'Edit and delete', ['edit', 'delete'])), 200, 403, 200, 200],
        ];

        $n = 0;
        foreach ($people as $label => [$person, $get, $post, $put, $delete]) {
            $n++;
            $read = $this->htCall($person, 'GET', self::TEAM);
            $this->assertSame($get, $read->getStatusCode(), $label . ': read');
            $this->assertSame($get === 200, HiringTeamReader::canRead(self::ORG, \App\Models\auth\tbluserModel::find($person)), $label . ': the helper reads the gate the way the route does');

            $this->assertSame($post, $this->htCall($person, 'POST', self::TEAM, ['user_id' => $this->htPerson('Add' . $n), 'role' => 'Recruiter'])->getStatusCode(), $label . ': add');

            $member = $this->bwMember($this->htPerson('Put' . $n), 'Recruiter');
            $this->assertSame($put, $this->htCall($person, 'PUT', self::TEAM . '/' . $member, ['active' => false])->getStatusCode(), $label . ': change');

            $member = $this->bwMember($this->htPerson('Del' . $n), 'Recruiter');
            $this->assertSame($delete, $this->htCall($person, 'DELETE', self::TEAM . '/' . $member)->getStatusCode(), $label . ': remove');

            // what the answer says the caller may do is what the three write routes then did
            if ($get === 200) {
                $this->assertSame(
                    ['can_add' => $post === 201, 'can_edit' => $put === 200, 'can_delete' => $delete === 200],
                    array_intersect_key($read->json('data.permissions'), array_flip(['can_add', 'can_edit', 'can_delete'])),
                    $label . ': permissions say what the routes then allowed'
                );
            }
        }

        $this->assertSame(401, $this->htCall(null, 'GET', self::TEAM)->getStatusCode(), 'no token');
    }

    public function test_a_role_that_only_holds_view_on_the_administration_screen_is_refused_the_roster_too_and_a_role_that_holds_edit_may_read_it(): void
    {
        $this->bwMember($this->htPerson('Ann'), 'Recruiter');
        $viewer = $this->bwPerson('Vic', $this->htCustomRole(32, 'Viewer', ['view']));
        $editor = $this->bwPerson('Ed', $this->htCustomRole(34, 'Editor', ['edit']));

        foreach ([self::TEAM, self::ROLES] as $uri) {
            $refused = $this->htCall($viewer, 'GET', $uri)->assertStatus(403);
            $this->assertSame('You do not have permission to perform this action.', $refused->json('message'), $uri);
            $this->assertStringNotContainsString('Ann Tester', $refused->getContent(), $uri . ': nothing of the roster leaks to a role that may only see the menu item');
            $this->htCall($editor, 'GET', $uri)->assertOk();
        }
    }

    // ── the two screens that read the flags ────────────────────────────────────────────────────────────────────────────────────

    public function test_the_bulk_recruiter_list_follows_the_can_recruit_flag_and_falls_back_to_the_role_words_before_the_update(): void
    {
        foreach (['Ann' => 'Recruiter', 'Bo' => 'Interviewer', 'Cy' => 'HR Manager', 'Di' => 'Janitor'] as $name => $word) {
            $this->bwMember($this->htPerson($name), $word);   // rows from before the update: the word alone
        }
        $service = app(BulkApplicationService::class);
        $names = fn () => array_column($service->recruiters(self::ORG), 'name');
        $ann = (int) DB::table('tbluser')->where('first_name', 'Ann')->value('id');
        $bo = (int) DB::table('tbluser')->where('first_name', 'Bo')->value('id');
        $di = (int) DB::table('tbluser')->where('first_name', 'Di')->value('id');

        // the roles are not stored yet: the words decide, exactly as before
        $this->assertSame(['Ann Tester', 'Cy Tester'], $names());
        $this->assertTrue($service->isRecruiterOfTenant(self::ORG, $ann));
        $this->assertFalse($service->isRecruiterOfTenant(self::ORG, $bo));
        $this->assertFalse($service->isRecruiterOfTenant(self::ORG, $di), 'a word that is no role');

        // the first visit adds the roles: the same people, now judged by the flags of their role
        $roles = array_column($this->htCall($this->admin, 'GET', self::ROLES)->json('data.roles'), 'id', 'name');
        $this->assertSame(['Ann Tester', 'Cy Tester'], $names());
        $this->assertSame([['user_id' => $ann, 'name' => 'Ann Tester', 'role' => 'Recruiter']], array_slice($service->recruiters(self::ORG), 0, 1));

        // the administrator lets Interviewers be assigned and takes it away from Recruiters
        $this->changeRole($roles['Interviewer'], ['can_recruit' => true]);
        $this->changeRole($roles['Recruiter'], ['can_recruit' => false]);
        $this->assertSame(['Bo Tester', 'Cy Tester'], $names());
        $this->assertTrue($service->isRecruiterOfTenant(self::ORG, $bo));
        $this->assertFalse($service->isRecruiterOfTenant(self::ORG, $ann));

        // a role switched off stops counting
        $this->changeRole($roles['HR Manager'], ['active' => false]);
        $this->assertSame(['Bo Tester'], $names());

        // the route answers the same
        $this->assertSame(['Bo Tester'], array_column($this->htCall($this->hr, 'GET', '/api/talent/recruiters')->assertOk()->json('data'), 'name'));

        // and a host that has not had the update yet goes back to the words
        $this->bwHiringRolesMigration()->down();
        $this->assertSame(['Ann Tester', 'Cy Tester'], $names());
    }

    public function test_the_interview_panel_picker_marks_the_people_the_hiring_team_lets_onto_a_panel(): void
    {
        Schema::table('tbluser', function ($t) {
            $t->string('allocated_standards')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->id();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->id();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('title')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)), -1);

        $roles = array_column($this->htCall($this->admin, 'GET', self::ROLES)->json('data.roles'), 'id', 'name');
        $ann = $this->htPerson('Ann');
        $bo = $this->htPerson('Bo');
        $cy = $this->htPerson('Cy');
        $di = $this->htPerson('Di');
        $eve = $this->htPerson('Eve');
        $fay = $this->htPerson('Fay');
        $this->bwMember($ann, 'Recruiter', ['role_id' => $roles['Recruiter']]);
        $this->bwMember($bo, 'Interviewer', ['role_id' => $roles['Interviewer']]);
        $this->bwMember($cy, 'Interviewer', ['role_id' => $roles['Interviewer'], 'active' => 0]);   // a member who is switched off
        $this->bwMember($di, 'HR Manager', ['role_id' => $roles['HR Manager']]);                    // the role below is switched off
        $this->bwMember($eve, 'Interviewer', ['role_id' => $roles['Interviewer'], 'deleted_at' => '2026-12-20 10:00:00']);   // removed
        $this->changeRole($roles['HR Manager'], ['active' => false]);

        $rows = array_column($this->htCall($this->admin, 'GET', '/api/interview-panel/users')->assertOk()->json('data'), null, 'id');

        $this->assertSame(['role' => 'Recruiter'], $rows[$ann]['hiring_team']);
        $this->assertSame(['role' => 'Interviewer'], $rows[$bo]['hiring_team']);
        foreach (['an inactive member' => $cy, 'a member of a role that is switched off' => $di, 'a removed member' => $eve, 'somebody not on the team' => $fay] as $why => $id) {
            $this->assertArrayHasKey($id, $rows, $why . ' is still listed');
            $this->assertNull($rows[$id]['hiring_team'], $why);
        }

        // the interviewers-only role can be taken off the panel list too
        $this->changeRole($roles['Interviewer'], ['can_interview' => false]);
        $again = array_column($this->htCall($this->admin, 'GET', '/api/interview-panel/users')->json('data'), null, 'id');
        $this->assertNull($again[$bo]['hiring_team']);
        $this->assertSame(['role' => 'Recruiter'], $again[$ann]['hiring_team']);
    }

    // ── a host that has not had the update, and the department dialog ─────────────────────────────────────────────────────────────

    public function test_before_the_update_the_roster_still_answers_and_works_with_the_role_words_alone(): void
    {
        $ann = $this->htPerson('Ann');
        $this->bwMember($ann, 'Recruiter');
        $this->bwHiringRolesMigration()->down();
        $this->assertFalse(Schema::hasColumn('talent_team_members', 'role_id'));

        $data = $this->roster();
        $this->assertSame(['HR Manager', 'Recruiter', 'Interviewer'], array_column($data['roles'], 'name'));
        $this->assertSame([null, null, null], array_column($data['roles'], 'id'), 'built in, not stored');
        $this->assertSame(['HR Manager' => 0, 'Recruiter' => 1, 'Interviewer' => 0], $data['summary']['by_role']);
        $item = $data['members'][0];
        $this->assertSame([null, 'Recruiter', 'recruiter', null, true], [$item['role_id'], $item['role'], $item['role_key'], $item['role_active'], $item['can_recruit']]);

        // adding and changing by the word still work, and write no id (the column is not there)
        $bo = $this->htPerson('Bo');
        $added = $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $bo, 'role' => 'interviewer'])->assertCreated()->json('data');
        $this->assertSame('Interviewer', $added['role']);
        $this->htCall($this->admin, 'PUT', self::TEAM . '/' . $added['id'], ['role' => 'Recruiter'])->assertOk();
        $this->assertSame('Recruiter', DB::table('talent_team_members')->where('id', $added['id'])->value('role'));

        // an id cannot be honoured without the table, and a word that is no built-in role is refused
        $cy = $this->htPerson('Cy');
        $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $cy, 'role_id' => 3])->assertStatus(422);
        $this->htCall($this->admin, 'POST', self::TEAM, ['user_id' => $cy, 'role' => 'Panel Chair'])->assertStatus(422);
    }

    public function test_the_department_dialog_does_not_count_removed_members_and_counts_everything_else_as_before(): void
    {
        $dept = $this->htDepartment('Engineering');
        $this->bwMember($this->htPerson('Ann'), 'Recruiter', ['department_id' => $dept]);
        $this->bwMember($this->htPerson('Bo'), 'Recruiter', ['department_id' => $dept, 'deleted_at' => self::NOW]);
        $this->htPerson('Cy', 17, self::ORG, ['department_id' => $dept]);
        $this->htPerson('Di', 17, self::ORG, ['department_id' => $dept, 'deleted_at' => self::NOW]);

        $probe = new class
        {
            use RepointsReferences;

            // the real check asks information_schema, which sqlite has not
            protected function hasColumn($db, string $table, string $column): bool
            {
                return Schema::hasColumn($table, $column);
            }

            public function count($db, string $table, string $column, array $ids): int
            {
                return $this->countIn($db, $table, $column, $ids);
            }
        };

        $this->assertSame(1, $probe->count(DB::connection(), 'talent_team_members', 'department_id', [$dept]), 'the removed member is not counted');
        $this->assertSame(2, $probe->count(DB::connection(), 'tbluser', 'department_id', [$dept]), 'any other table counts as it always did, deleted rows and all');
    }
}
