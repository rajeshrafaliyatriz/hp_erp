<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Policy\ScopeAuthority;
use App\Domain\Automation\Registry\ActionRefused;
use App\Domain\Automation\Support\TargetResolver;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * Who a workflow step may reach (TargetResolver) and who may own a workflow of a scope (ScopeAuthority): CONTRACT.md sections 4 and 8.
 *
 * These are the rules that stop a department head's workflow reaching another department, a person who left from still running things, and one organisation's
 * workflow touching another's people. Each test names the leak it closes.
 */
class TargetsAndAuthorityTest extends TestCase
{
    use BuildsAutomationWorld;

    private const LMS = '/platform-services/workflow?module=lms';

    private const HRMS = '/platform-services/workflow?module=hrms';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    private function resolver(): TargetResolver
    {
        return new TargetResolver(500);
    }

    // ─── what words a scope may use ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_scope_may_only_use_its_own_words(): void
    {
        $this->assertTrue(TargetResolver::isShapeAllowed('owner', 'personal'));
        $this->assertTrue(TargetResolver::isShapeAllowed('subject', 'personal'));
        $this->assertFalse(TargetResolver::isShapeAllowed('team', 'personal'));
        $this->assertFalse(TargetResolver::isShapeAllowed('user:5', 'personal'), 'a personal workflow reaches only its owner');
        $this->assertFalse(TargetResolver::isShapeAllowed('role:administrator', 'department'), 'a department workflow cannot name a role of the organisation');
        $this->assertFalse(TargetResolver::isShapeAllowed('department', 'team'));
        $this->assertTrue(TargetResolver::isShapeAllowed('team', 'team'));
        $this->assertTrue(TargetResolver::isShapeAllowed('role:hr_manager', 'tenant'));
        $this->assertFalse(TargetResolver::isShapeAllowed('role:wizard', 'tenant'), 'an unknown role is refused when the workflow is saved');
        $this->assertFalse(TargetResolver::isShapeAllowed('user:abc', 'tenant'));
        $this->assertFalse(TargetResolver::isShapeAllowed('user:0', 'tenant'));
        $this->assertFalse(TargetResolver::isShapeAllowed('everyone', 'tenant'));
        $this->assertFalse(TargetResolver::isShapeAllowed('owner:7', 'tenant'), 'a word that takes no parameter takes none');
    }

    // ─── resolving people ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_people_words_resolve_to_the_right_people(): void
    {
        $head = $this->person('department_head');
        $dept = $this->department(self::T, $head['id']);
        $manager = $this->person('reporting_manager', [], self::T, ['department_id' => $dept]);
        $asha = $this->person('employee', [], self::T, ['department_id' => $dept, 'reporting_manager_id' => $manager['id']]);
        $ravi = $this->person('employee', [], self::T, ['department_id' => $dept, 'reporting_manager_id' => $manager['id']]);
        $outsider = $this->person('employee', [], self::T, ['department_id' => $this->department()]);
        $r = $this->resolver();

        $this->assertSame([$manager['id']], $r->resolve('subject_manager', self::T, $head['id'], $asha['id'], 'tenant', 0));
        $this->assertSame([$head['id']], $r->resolve('subject_department_head', self::T, $manager['id'], $asha['id'], 'tenant', 0));
        $this->assertSame([$asha['id'], $ravi['id']], $r->resolve('team', self::T, $manager['id'], null, 'team', $manager['id']));
        $department = $r->resolve('department', self::T, $head['id'], null, 'department', $dept);
        $this->assertEqualsCanonicalizing([$head['id'], $manager['id'], $asha['id'], $ravi['id']], $department, 'the department is its members plus its head');
        $this->assertNotContains($outsider['id'], $department);
        $this->assertSame([$asha['id']], $r->resolve('subject', self::T, $manager['id'], $asha['id'], 'tenant', 0));
        $this->assertSame([$manager['id']], $r->resolve('owner', self::T, $manager['id'], null, 'tenant', 0));
    }

    public function test_a_person_who_is_not_active_is_never_reached(): void
    {
        $manager = $this->person('reporting_manager');
        $active = $this->person('employee', [], self::T, ['reporting_manager_id' => $manager['id']]);
        $this->person('employee', [], self::T, ['reporting_manager_id' => $manager['id'], 'status' => 0]);
        $this->person('employee', [], self::T, ['reporting_manager_id' => $manager['id'], 'deleted_at' => '2026-01-01 00:00:00']);

        $this->assertSame([$active['id']], $this->resolver()->resolve('team', self::T, $manager['id'], null, 'team', $manager['id']), 'a disabled person and a deleted person are not on the team');
    }

    public function test_a_named_person_must_be_inside_the_scope_and_inside_the_organisation(): void
    {
        $manager = $this->person('reporting_manager');
        $report = $this->person('employee', [], self::T, ['reporting_manager_id' => $manager['id']]);
        $stranger = $this->person('employee');
        $foreign = $this->person('employee', [], self::T2);
        $r = $this->resolver();

        $this->assertSame([$report['id']], $r->resolve('user:' . $report['id'], self::T, $manager['id'], null, 'team', $manager['id']));
        $this->assertSame([$manager['id']], $r->resolve('user:' . $manager['id'], self::T, $manager['id'], null, 'team', $manager['id']), 'a manager may name themself');
        $this->expectException(ActionRefused::class);
        $r->resolve('user:' . $stranger['id'], self::T, $manager['id'], null, 'team', $manager['id']);
        $this->assertNotNull($foreign);
    }

    public function test_another_organisations_person_cannot_be_named_even_in_a_whole_organisation_workflow(): void
    {
        $admin = $this->person('administrator');
        $foreign = $this->person('employee', [], self::T2);

        $this->expectException(ActionRefused::class);
        $this->resolver()->resolve('user:' . $foreign['id'], self::T, $admin['id'], null, 'tenant', 0);
    }

    public function test_a_department_workflow_may_name_its_own_people_and_head_but_not_another_department(): void
    {
        $head = $this->person('department_head');
        $dept = $this->department(self::T, $head['id']);
        $member = $this->person('employee', [], self::T, ['department_id' => $dept]);
        $other = $this->person('employee', [], self::T, ['department_id' => $this->department()]);
        $r = $this->resolver();

        $this->assertSame([$member['id']], $r->resolve('user:' . $member['id'], self::T, $head['id'], null, 'department', $dept));
        $this->assertSame([$head['id']], $r->resolve('user:' . $head['id'], self::T, $head['id'], null, 'department', $dept), 'the head belongs to the department they head');
        $this->expectException(ActionRefused::class);
        $r->resolve('user:' . $other['id'], self::T, $head['id'], null, 'department', $dept);
    }

    public function test_a_role_is_resolved_through_rolekey_so_a_profile_without_a_role_key_still_counts(): void
    {
        $hr = $this->person('hr_manager');
        // A legacy profile: no role_key, recognised only by its name (RoleKey::LEGACY_NAMES maps "hr").
        $legacyProfile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'HR', 'role_key' => null, 'sub_institute_id' => self::T]);
        $legacy = DB::table('tbluser')->insertGetId(['user_name' => 'legacy', 'sub_institute_id' => self::T, 'user_profile_id' => $legacyProfile, 'status' => 1]);
        $this->person('employee');

        $people = $this->resolver()->resolve('role:hr_manager', self::T, $hr['id'], null, 'tenant', 0);

        $this->assertContains($hr['id'], $people);
        $this->assertContains($legacy, $people, 'a NULL role_key must not hide an HR person (30 of 42 live profiles have one)');
        $this->assertCount(2, $people);
    }

    public function test_a_word_that_matches_nobody_says_so_in_a_plain_sentence(): void
    {
        $owner = $this->person('reporting_manager');
        $loner = $this->person('employee');

        foreach ([['subject_manager', $loner['id'], 'no reporting manager'], ['subject_department_head', $loner['id'], 'no head'], ['team', null, 'Nobody reports'], ['subject', null, 'not about one particular person']] as [$to, $subject, $needle]) {
            try {
                $this->resolver()->resolve($to, self::T, $owner['id'], $subject, $to === 'team' ? 'team' : 'tenant', $owner['id']);
                $this->fail("$to should have been refused");
            } catch (ActionRefused $e) {
                $this->assertStringContainsString($needle, $e->getMessage(), $to);
            }
        }
    }

    public function test_a_step_that_would_reach_a_crowd_is_refused(): void
    {
        $admin = $this->person('administrator');
        foreach (range(1, 4) as $i) {
            $this->person('employee');
        }

        $this->expectException(ActionRefused::class);
        $this->expectExceptionMessage('at most 3');
        (new TargetResolver(3))->resolve('role:employee', self::T, $admin['id'], null, 'tenant', 0);
    }

    // ─── who may own a workflow ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_personal_workflow_needs_the_personal_right_unless_the_owner_is_an_administrator(): void
    {
        $authority = new ScopeAuthority();
        $granted = $this->person('employee', ['/platform-services/my-workflows' => ['view', 'add']]);
        $plain = $this->person('employee');
        $admin = $this->person('administrator');

        $this->assertNull($authority->refusal(self::T, $granted['id'], 'personal', $granted['id'], [], 'add'));
        $this->assertStringContainsString('personal workflows', (string) $authority->refusal(self::T, $plain['id'], 'personal', $plain['id'], []));
        $this->assertNull($authority->refusal(self::T, $admin['id'], 'personal', $admin['id'], []));
        $this->assertStringContainsString('belongs to one person', (string) $authority->refusal(self::T, $admin['id'], 'personal', $granted['id'], []), 'a personal workflow cannot be someone else\'s');
        $this->assertStringContainsString('only remind you', (string) $authority->refusal(self::T, $granted['id'], 'personal', $granted['id'], ['lms']), 'a personal workflow stays inside the core steps');
        $this->assertStringContainsString('personal workflows', (string) $authority->refusal(self::T, $granted['id'], 'personal', $granted['id'], [], 'delete'), 'the right is checked for the action asked');
    }

    public function test_a_team_workflow_belongs_to_a_manager_and_an_employee_cannot_own_one(): void
    {
        $authority = new ScopeAuthority();
        $manager = $this->person('reporting_manager');
        $employee = $this->person('employee');
        $admin = $this->person('administrator');

        $this->assertNull($authority->refusal(self::T, $manager['id'], 'team', $manager['id'], []));
        $this->assertStringContainsString('Only a manager', (string) $authority->refusal(self::T, $employee['id'], 'team', $employee['id'], []));
        $this->assertStringContainsString('belongs to the manager', (string) $authority->refusal(self::T, $manager['id'], 'team', $employee['id'], []), 'a manager cannot own another manager\'s team');
        $this->assertNull($authority->refusal(self::T, $admin['id'], 'team', $manager['id'], []), 'an administrator may');
    }

    public function test_a_department_workflow_belongs_to_the_head_or_an_hr_role_and_a_deleted_department_stops_it(): void
    {
        $authority = new ScopeAuthority();
        $head = $this->person('department_head');
        $hr = $this->person('hr_executive');
        $other = $this->person('department_head');
        $dept = $this->department(self::T, $head['id']);

        $this->assertNull($authority->refusal(self::T, $head['id'], 'department', $dept, []));
        $this->assertNull($authority->refusal(self::T, $hr['id'], 'department', $dept, []));
        $this->assertStringContainsString('head of this department', (string) $authority->refusal(self::T, $other['id'], 'department', $dept, []), 'another department\'s head is not this department\'s');

        DB::table('hrms_departments')->where('id', $dept)->update(['deleted_at' => '2026-12-01 00:00:00']);
        $this->assertStringContainsString('no longer exists', (string) $authority->refusal(self::T, $head['id'], 'department', $dept, []));
    }

    public function test_a_department_workflow_that_uses_a_module_needs_the_modules_right(): void
    {
        $authority = new ScopeAuthority();
        $dept = $this->department();
        $withRight = $this->person('department_head', [self::LMS => ['view']]);
        $without = $this->person('department_head');
        DB::table('hrms_departments')->where('id', $dept)->update(['head_user_id' => $withRight['id']]);
        $dept2 = $this->department(self::T, $without['id']);

        $this->assertNull($authority->refusal(self::T, $withRight['id'], 'department', $dept, ['lms']));
        $this->assertStringContainsString('does not hold the right', (string) $authority->refusal(self::T, $without['id'], 'department', $dept2, ['lms']));
        $this->assertNull($authority->refusal(self::T, $without['id'], 'department', $dept2, []), 'with no module step the head needs no module right');
    }

    public function test_an_organisation_wide_workflow_needs_an_administrator_or_the_right_for_every_module_it_uses(): void
    {
        $authority = new ScopeAuthority();
        $admin = $this->person('administrator');
        $lmsOnly = $this->person('hr_manager', [self::LMS => ['view', 'add']]);
        $both = $this->person('hr_manager', [self::LMS => ['view'], self::HRMS => ['view']]);
        $none = $this->person('hr_manager');

        $this->assertNull($authority->refusal(self::T, $admin['id'], 'tenant', 0, ['lms', 'hrms']));
        $this->assertNull($authority->refusal(self::T, $lmsOnly['id'], 'tenant', 0, ['lms'], 'add'));
        $this->assertNotNull($authority->refusal(self::T, $lmsOnly['id'], 'tenant', 0, ['lms', 'hrms']), 'a workflow across two modules needs both rights');
        $this->assertNull($authority->refusal(self::T, $both['id'], 'tenant', 0, ['lms', 'hrms']));
        $this->assertNotNull($authority->refusal(self::T, $none['id'], 'tenant', 0, ['lms']));
        $this->assertNotNull($authority->refusal(self::T, $none['id'], 'tenant', 0, []), 'with no module there is no row to hold: administrators only');
    }

    public function test_a_role_workflow_needs_the_role_to_exist(): void
    {
        $authority = new ScopeAuthority();
        $admin = $this->person('administrator');
        $role = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Trainers', 'role_key' => 'employee', 'sub_institute_id' => self::T]);

        $this->assertNull($authority->refusal(self::T, $admin['id'], 'role', $role, []));
        $this->assertStringContainsString('no longer exists', (string) $authority->refusal(self::T, $admin['id'], 'role', $role + 99, []));
        DB::table('tbluserprofilemaster')->where('id', $role)->update(['deleted_at' => '2026-12-01 00:00:00']);
        $this->assertStringContainsString('no longer exists', (string) $authority->refusal(self::T, $admin['id'], 'role', $role, []), 'a deleted role');
    }

    public function test_an_owner_who_left_or_belongs_to_another_organisation_may_own_nothing(): void
    {
        $authority = new ScopeAuthority();
        $left = $this->person('administrator', [], self::T, ['status' => 0]);
        $gone = $this->person('administrator', [], self::T, ['deleted_at' => '2026-12-01 00:00:00']);
        $foreign = $this->person('administrator', [], self::T2);

        foreach ([$left, $gone, $foreign] as $owner) {
            $this->assertSame('The owner no longer has access to this organisation.', $authority->refusal(self::T, $owner['id'], 'tenant', 0, []));
        }
        $this->assertSame('The owner no longer has access to this organisation.', $authority->refusal(self::T, 99999, 'tenant', 0, []), 'a person who does not exist');
    }
}
