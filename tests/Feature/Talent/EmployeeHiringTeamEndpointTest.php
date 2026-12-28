<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\HiringTeamReader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Performance\TeamScopeWorldTestCase;

/**
 * The hiring team in the employee's drawer (Talent round 2, 25 Dec 2026, track H-B2): `GET /api/employees-management/{id}/hiring-team`.
 *
 * Real requests over the real route table with real tokens, in the in-memory world of the team rule (people of every role, two organisations). What is proved: the gate is the one of the hire terms
 * beside it (administrator and HR yes; an employee, the person it is about, a reporting manager, a department head, an auditor and an executive 403; no token 401); the person is found the way the
 * directory finds one (this organisation, not deleted, not a group delegate: those, another organisation's person and a number that is nobody are the same 404; a disabled person IS found); the
 * answer is what `HiringTeamReader::membershipForUser` gives, key for key (the roster is built from the same reader, so the two cannot disagree): the newest live row, an inactive row shown as
 * inactive, a removed row and another organisation's row not at all, a switched-off hiring role passed through, the label rule for a row that holds no role id yet, the system role, and "can open
 * Recruitment" as true, false or NULL (not known); a host without the Talent tables answers `member: null`; every answer is `no-store`; and nothing is written (the roles are not seeded by a read).
 *
 * The tables are made the way the bulk recruiting world makes them (`talent_team_members` as dev and live have it today, without `role_id`), and the real migration of the hiring roles
 * (2027_02_03_100000) is applied on top where a test is about a host that has it.
 */
class EmployeeHiringTeamEndpointTest extends TeamScopeWorldTestCase
{
    private const RECRUITMENT = '/module/talent-management/recruitment';

    /** The keys of a membership, in the order the reader gives them. */
    private const KEYS = [
        'id', 'role_id', 'role', 'role_key', 'role_active', 'can_recruit', 'can_interview', 'active', 'department_id', 'department', 'added_on', 'system_role', 'can_open_recruitment',
    ];

    private const ADDED = '2026-12-20 09:30:00';

    protected function setUp(): void
    {
        parent::setUp();

        // as on dev and live today: no `role_id`, and no table of roles (the migration of the hiring roles adds both)
        Schema::create('talent_team_members', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('role', 30)->nullable()->default('Recruiter');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    // ── what the tests build ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** The hiring roles migration, loaded from its file: the table of roles and `talent_team_members.role_id`. */
    private function hiringRolesUpdate(): void
    {
        (require base_path('database/migrations/2027_02_03_100000_create_talent_team_roles_and_member_role_id.php'))->up();
    }

    private function role(string $name, bool $recruit, bool $interview, bool $active = true, int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_team_roles')->insertGetId([
            'sub_institute_id' => $tenant, 'role_key' => strtolower(str_replace(' ', '_', $name)), 'name' => $name, 'can_recruit' => $recruit ? 1 : 0, 'can_interview' => $interview ? 1 : 0,
            'profile_id' => null, 'sort_order' => 10, 'active' => $active ? 1 : 0, 'created_at' => self::ADDED, 'updated_at' => self::ADDED,
        ]);
    }

    /** A hiring-team row of a person (the label copy of the role is `$label`). @param array<string, mixed> $over */
    private function member(int $user, string $label, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_team_members')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'user_id' => $user, 'department_id' => self::DEVELOPMENT, 'role' => $label, 'active' => 1, 'created_at' => self::ADDED, 'updated_at' => self::ADDED,
        ]);
    }

    /** The rights tables of Roles & Permissions with the row of the Recruitment screen, as the shell reads them. */
    private function rightsWorld(bool $withRecruitmentRow = true): void
    {
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name')->nullable();
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            foreach (['view', 'add', 'edit', 'delete'] as $verb) {
                $t->tinyInteger('can_' . $verb)->default(0);
                $t->string('right_' . $verb)->nullable();
            }
        });

        if ($withRecruitmentRow) {
            DB::table('tblmenumaster_g2g')->insert(['id' => 150, 'menu_name' => 'Recruitment', 'access_link' => self::RECRUITMENT, 'status' => 1]);
        }

        Cache::flush();   // MenuRight remembers the id of a screen for five minutes
    }

    /** The profile may open the Recruitment screen (View ticked on its row). */
    private function mayOpenRecruitment(int $profile): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => self::ORG, 'menu_id' => 150, 'profile_id' => $profile, 'can_view' => 1]);
    }

    /** The drawer's read, as a person (the person asked about is Asha unless `$of` says otherwise). */
    private function drawer(int $caller, ?int $of = null): TestResponse
    {
        return $this->api($caller, 'GET', '/employees-management/' . ($of ?? $this->asha) . '/hiring-team');
    }

    /** @return array<string, mixed>|null the `member` of an answer that must be a 200 */
    private function memberOf(int $of, ?int $caller = null): ?array
    {
        $response = $this->drawer($caller ?? $this->hema, $of);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame($of, $response->json('data.employee_id'));
        $this->assertArrayHasKey('member', $response->json('data'), 'the key is always there, null or not');

        return $response->json('data.member');
    }

    // ── the route and its gate ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_route_is_one_read_only_get_with_the_very_tier_of_the_hire_terms_beside_it(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes());
        $mine = $routes->filter(fn ($r) => $r->uri() === 'api/employees-management/{id}/hiring-team');
        $hireTerms = $routes->first(fn ($r) => $r->uri() === 'api/employees-management/{id}/hire-terms');

        $this->assertCount(1, $mine, 'one route, and no write route beside it');
        $route = $mine->first();
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertContains('profile:admin,hr', $route->gatherMiddleware());
        $this->assertSame($hireTerms->gatherMiddleware(), $route->gatherMiddleware(), 'the same tier, group and all');
    }

    public function test_hr_and_the_administrator_read_the_membership_with_every_key_of_the_reader(): void
    {
        $this->hiringRolesUpdate();
        $interviewer = $this->role('Interviewer', false, true);
        $row = $this->member($this->asha, 'Interviewer', ['role_id' => $interviewer]);

        foreach ([$this->hema, $this->adam] as $caller) {
            $response = $this->drawer($caller);

            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
            $this->assertSame(1, $response->json('status'));
            $this->assertSame(['employee_id', 'member'], array_keys($response->json('data')));
            $this->assertSame($this->asha, $response->json('data.employee_id'));

            $member = $response->json('data.member');
            $this->assertSame(self::KEYS, array_keys($member), 'every key of the reader, in its order');
            $this->assertSame([
                'id' => $row, 'role_id' => $interviewer, 'role' => 'Interviewer', 'role_key' => 'interviewer', 'role_active' => true, 'can_recruit' => false, 'can_interview' => true,
                'active' => true, 'department_id' => self::DEVELOPMENT, 'department' => 'Development', 'added_on' => '2026-12-20',
                'system_role' => ['id' => 17, 'name' => 'Employee', 'key' => 'employee'], 'can_open_recruitment' => null,
            ], $member);
            $this->assertSame(HiringTeamReader::membershipForUser(self::ORG, $this->asha), $member, 'what the roster is built from, handed on as it is');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_nobody_but_administrators_and_hr_may_read_it_not_even_the_person_it_is_about(): void
    {
        $this->hiringRolesUpdate();
        $this->member($this->asha, 'Interviewer', ['role_id' => $this->role('Interviewer', false, true)]);

        foreach ([
            'the person it is about' => $this->asha, 'another employee' => $this->ravi, 'a reporting manager' => $this->meera, 'a department head' => $this->dhruv,
            'an auditor' => $this->arun, 'an executive' => $this->xavier,
        ] as $who => $caller) {
            $response = $this->drawer($caller);

            $this->assertSame(403, $response->getStatusCode(), $who);
            $this->assertStringNotContainsString('Interviewer', $response->getContent(), $who);
        }

        $noToken = $this->getJson('/api/employees-management/' . $this->asha . '/hiring-team');
        $this->assertSame(401, $noToken->getStatusCode());
        $this->assertStringNotContainsString('Interviewer', $noToken->getContent());
    }

    public function test_nothing_can_be_written_through_the_route_and_a_read_writes_nothing(): void
    {
        $this->member($this->asha, 'Recruiter');
        $before = DB::table('talent_team_members')->get()->all();

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $response = $this->api($this->hema, $method, '/employees-management/' . $this->asha . '/hiring-team', ['role' => 'Interviewer']);
            $this->assertContains($response->getStatusCode(), [404, 405], $method . ' is not a route');
        }
        $this->drawer($this->hema)->assertOk();

        $this->assertEquals($before, DB::table('talent_team_members')->get()->all(), 'no row was changed, added or removed');
    }

    // ── who is found ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_of_another_organisation_a_deleted_one_and_nobody_are_the_same_404_and_carry_no_membership(): void
    {
        $this->hiringRolesUpdate();
        $this->role('Recruiter', true, true);
        $this->role('Recruiter', true, true, true, self::OTHER_ORG);
        $this->member($this->olga, 'Recruiter', [], self::OTHER_ORG);     // Olga IS on the hiring team of her own organisation
        $gone = $this->person('Gone', 17, self::ORG, self::LEGAL);
        $this->member($gone, 'Recruiter');
        DB::table('tbluser')->where('id', $gone)->update(['deleted_at' => '2026-12-01 10:00:00']);

        $bodies = [];
        foreach (['another organisation' => $this->olga, 'deleted' => $gone, 'nobody' => 999999] as $what => $id) {
            $response = $this->drawer($this->hema, $id);

            $this->assertSame(404, $response->getStatusCode(), $what);
            $this->assertSame(0, $response->json('status'), $what);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $what);
            $this->assertStringNotContainsString('Recruiter', $response->getContent(), $what);
            $bodies[] = $response->getContent();
        }

        $this->assertSame([$bodies[0]], array_values(array_unique($bodies)), 'the three cases cannot be told apart');
    }

    public function test_the_hr_of_another_organisation_cannot_read_this_ones_people_and_reads_its_own_from_its_own_team(): void
    {
        $this->hiringRolesUpdate();
        $this->member($this->asha, 'Recruiter');
        $this->member($this->olga, 'Interviewer', ['department_id' => self::OTHER_ORG_OPS], self::OTHER_ORG);
        $otherHr = $this->person('OtherHr', 20, self::OTHER_ORG);

        $refused = $this->drawer($otherHr, $this->asha);
        $this->assertSame(404, $refused->getStatusCode());
        $this->assertStringNotContainsString('Recruiter', $refused->getContent());

        $own = $this->memberOf($this->olga, $otherHr);
        $this->assertSame(['Interviewer', 'Operations'], [$own['role'], $own['department']], 'her own organisation\'s row and department');
    }

    public function test_a_group_delegate_is_not_found_and_an_ordinary_person_still_is_where_the_marker_column_exists(): void
    {
        // the marker column exists only once its migration has run on a host; this test is about a host that has it (it must be added before the first request: the answer is remembered per application)
        Schema::table('tbluser', fn ($t) => $t->unsignedBigInteger('group_home_user_id')->nullable());
        $delegate = $this->person('Delegate', 25, self::ORG, self::LEGAL);
        DB::table('tbluser')->where('id', $delegate)->update(['group_home_user_id' => $this->adam]);
        $this->member($delegate, 'Recruiter');
        $this->member($this->asha, 'Recruiter');

        $refused = $this->drawer($this->adam, $delegate);
        $this->assertSame(404, $refused->getStatusCode(), 'the directory does not open a delegate either, nobody can');
        $this->assertStringNotContainsString('Recruiter', $refused->getContent());

        $this->assertSame('Recruiter', $this->memberOf($this->asha, $this->adam)['role'], 'an ordinary person is found as before');
    }

    public function test_a_disabled_person_is_found_as_the_directory_finds_them(): void
    {
        $this->member($this->ravi, 'Recruiter');
        DB::table('tbluser')->where('id', $this->ravi)->update(['status' => 0]);

        $member = $this->memberOf($this->ravi);

        $this->assertSame('Recruiter', $member['role']);
    }

    // ── what the membership is ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_who_is_not_on_the_hiring_team_reads_null_and_so_does_one_whose_row_was_removed_or_belongs_to_another_organisation(): void
    {
        $this->hiringRolesUpdate();
        $this->role('Recruiter', true, true);
        $this->member($this->asha, 'Recruiter', ['deleted_at' => '2026-12-21 10:00:00']);                    // removed
        $this->member($this->dhruv, 'Recruiter', ['sub_institute_id' => self::OTHER_ORG], self::OTHER_ORG);   // a row of the OTHER organisation that names a person of this one (damaged data)

        $this->assertNull($this->memberOf($this->ravi), 'never added');
        $this->assertNull($this->memberOf($this->asha), 'removed');
        $this->assertNull($this->memberOf($this->dhruv), 'the other organisation\'s row is not read');
    }

    public function test_an_inactive_row_is_shown_as_inactive_and_keeps_its_role(): void
    {
        $this->hiringRolesUpdate();
        $recruiter = $this->role('Recruiter', true, true);
        $this->member($this->asha, 'Recruiter', ['role_id' => $recruiter, 'active' => 0]);

        $member = $this->memberOf($this->asha);

        $this->assertFalse($member['active']);
        $this->assertSame(['Recruiter', true, true, true], [$member['role'], $member['role_active'], $member['can_recruit'], $member['can_interview']], 'the role itself is still on');
    }

    public function test_when_a_person_holds_two_live_rows_the_newest_is_the_answer_and_a_removed_newer_one_is_not(): void
    {
        $this->hiringRolesUpdate();
        $recruiter = $this->role('Recruiter', true, true);
        $interviewer = $this->role('Interviewer', false, true);
        $older = $this->member($this->asha, 'Recruiter', ['role_id' => $recruiter]);
        $newer = $this->member($this->asha, 'Interviewer', ['role_id' => $interviewer, 'department_id' => self::LEGAL]);
        $this->member($this->asha, 'Recruiter', ['role_id' => $recruiter, 'deleted_at' => '2026-12-22 10:00:00']);

        $member = $this->memberOf($this->asha);

        $this->assertGreaterThan($older, $newer);
        $this->assertSame([$newer, 'Interviewer', 'Legal'], [$member['id'], $member['role'], $member['department']]);
    }

    public function test_a_switched_off_hiring_role_passes_through_with_both_flags_off(): void
    {
        $this->hiringRolesUpdate();
        $retired = $this->role('Panel member', true, true, false);
        $this->member($this->asha, 'Panel member', ['role_id' => $retired]);

        $member = $this->memberOf($this->asha);

        $this->assertSame(['Panel member', false, false, false, true], [$member['role'], $member['role_active'], $member['can_recruit'], $member['can_interview'], $member['active']]);
    }

    public function test_a_row_without_a_role_id_is_matched_to_a_stored_role_by_its_label_and_otherwise_judged_by_the_built_in_one(): void
    {
        $this->hiringRolesUpdate();
        $stored = $this->role('Interviewer', false, true);
        $this->member($this->asha, 'interviewer');          // a legacy row: no role id, the label in another case
        $this->member($this->ravi, 'Janitor');              // a label nobody stored
        $this->member($this->nina, 'Recruiter');            // a built-in label this organisation has not stored (it was never seeded)

        $byLabel = $this->memberOf($this->asha);
        $this->assertSame([$stored, 'Interviewer', 'interviewer', true], [$byLabel['role_id'], $byLabel['role'], $byLabel['role_key'], $byLabel['role_active']], 'the role\'s own spelling');
        $this->assertSame([false, true], [$byLabel['can_recruit'], $byLabel['can_interview']]);

        $unknown = $this->memberOf($this->ravi);
        $this->assertSame([null, 'Janitor', null, null, false, false], [$unknown['role_id'], $unknown['role'], $unknown['role_key'], $unknown['role_active'], $unknown['can_recruit'], $unknown['can_interview']]);

        $builtIn = $this->memberOf($this->nina);
        $this->assertSame([null, 'Recruiter', 'recruiter', null, true, true], [$builtIn['role_id'], $builtIn['role'], $builtIn['role_key'], $builtIn['role_active'], $builtIn['can_recruit'], $builtIn['can_interview']]);

        $this->assertSame(1, DB::table('talent_team_roles')->count(), 'a read does not seed the roles');
    }

    public function test_a_host_that_has_not_had_the_hiring_roles_update_still_answers_by_label(): void
    {
        // no migration: no talent_team_roles and no talent_team_members.role_id
        $this->member($this->asha, 'Interviewer');

        $member = $this->memberOf($this->asha);

        $this->assertSame(self::KEYS, array_keys($member));
        $this->assertSame([null, 'Interviewer', 'interviewer', null, false, true], [$member['role_id'], $member['role'], $member['role_key'], $member['role_active'], $member['can_recruit'], $member['can_interview']]);
    }

    public function test_a_department_of_another_organisation_is_never_named(): void
    {
        $this->member($this->asha, 'Recruiter', ['department_id' => self::OTHER_ORG_OPS]);

        $response = $this->drawer($this->hema);

        $this->assertNull($response->json('data.member.department'));
        $this->assertStringNotContainsString('Operations', $response->getContent());
    }

    // ── the system role, and whether it can open Recruitment ───────────────────────────────────────────────────────────────────

    public function test_the_system_role_comes_through_and_can_open_recruitment_is_unknown_where_the_rights_tables_cannot_be_read(): void
    {
        $this->member($this->hema, 'HR Manager');
        $this->member($this->adam, 'HR Manager');
        $this->member($this->nina, 'Recruiter');
        $this->member($this->eve, 'Recruiter');
        DB::table('tbluser')->where('id', $this->nina)->update(['user_profile_id' => null]);   // no system role
        DB::table('tbluser')->where('id', $this->eve)->update(['user_profile_id' => 99]);      // a role that no longer exists

        $hr = $this->memberOf($this->hema);
        $this->assertSame(['id' => 20, 'name' => 'HR Manager', 'key' => 'hr_manager'], $hr['system_role']);
        $this->assertNull($hr['can_open_recruitment'], 'cannot be known without the rights tables: NULL, never "no"');

        $admin = $this->memberOf($this->adam);
        $this->assertSame(['id' => 25, 'name' => 'Administrator', 'key' => 'administrator'], $admin['system_role']);
        $this->assertTrue($admin['can_open_recruitment'], 'an administrator is always in, as the shell has it');

        foreach (['no system role' => $this->nina, 'a role that is gone' => $this->eve] as $what => $person) {
            $member = $this->memberOf($person);
            $this->assertNull($member['system_role'], $what);
            $this->assertNull($member['can_open_recruitment'], $what);
        }
    }

    public function test_can_open_recruitment_is_true_or_false_as_roles_and_permissions_say_and_null_when_the_screen_is_not_found(): void
    {
        $this->rightsWorld();
        DB::table('tbluserprofilemaster')->insert(['id' => 30, 'name' => 'Campus Coordinator', 'role_key' => null]);   // a role made on the Roles & Permissions screen
        $coordinator = $this->person('Coordinator', 30, self::ORG, self::LEGAL);
        $this->mayOpenRecruitment(20);
        $this->mayOpenRecruitment(30);
        foreach ([$this->hema, $this->asha, $this->adam, $coordinator] as $person) {
            $this->member($person, 'Interviewer');
        }

        $this->assertTrue($this->memberOf($this->hema)['can_open_recruitment'], 'HR holds View on Recruitment');
        $this->assertFalse($this->memberOf($this->asha)['can_open_recruitment'], 'an employee does not');
        $this->assertTrue($this->memberOf($this->adam)['can_open_recruitment'], 'an administrator always does');

        $custom = $this->memberOf($coordinator);
        $this->assertSame(['id' => 30, 'name' => 'Campus Coordinator', 'key' => null], $custom['system_role'], 'a role of the Roles & Permissions screen has no key');
        $this->assertTrue($custom['can_open_recruitment']);

        // the screen's own row is gone: nobody can be said to be refused
        DB::table('tblmenumaster_g2g')->delete();
        Cache::flush();
        $this->assertNull($this->memberOf($this->asha)['can_open_recruitment']);
        $this->assertNull($this->memberOf($this->hema)['can_open_recruitment']);
        $this->assertTrue($this->memberOf($this->adam)['can_open_recruitment']);
    }

    // ── a host that has not got the Talent tables ──────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_hiring_team_table_answers_null_and_one_without_the_roles_table_still_answers_the_row(): void
    {
        $this->hiringRolesUpdate();
        $this->member($this->asha, 'Recruiter');

        Schema::drop('talent_team_roles');
        $this->assertSame('Recruiter', $this->memberOf($this->asha)['role'], 'the roles table is absent: the row is judged by its label');

        Schema::drop('talent_team_members');
        $response = $this->drawer($this->hema);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame(1, $response->json('status'));
        $this->assertSame($this->asha, $response->json('data.employee_id'));
        $this->assertNull($response->json('data.member'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }
}
