<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Approval\DomainApprovalPoints;
use App\Domain\Automation\Approval\DomainApprovals;
use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Support\InternalPath;
use App\Domain\Automation\Support\Utc;
use App\Services\Leave\LeaveApprovalWorkflow;
use App\Services\Platform\ApprovalEngine;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsDomainApprovalWorld;
use Tests\TestCase;

/**
 * The "My approvals" list of the OLD approval engines, read only (Stage B, track SD, 15 Dec 2026): leave, offers, requisitions and the other declared points, for the
 * person who has to decide them.
 *
 * What is pinned: whose rows (only this organisation's, only pending ones, only what the old engine's OWN rule lets the caller decide: the platform engine's roleMayDecide
 * and leave's, each compared with the real method for every role), what is left out (a closed leave request, the new engine's own questions, a person's own request that
 * the decision screen would refuse), how many and in which order (oldest-waiting first, at most 200), what each item says (the sentences, the exact keys, never an
 * answer), and where it opens (an address inside the product, one per point, and never for a point that has none).
 */
class DomainApprovalsTest extends TestCase
{
    use BuildsDomainApprovalWorld;

    private const KEYS = ['key', 'kind', 'id', 'title', 'body', 'workflow', 'run_id', 'asked_at', 'reminded', 'escalated', 'require_comment', 'about', 'can_answer', 'open_url'];

    /** The eight points and the screen of each, proved in g2gv0 (see DomainApprovalPoints for the file and line of every one). */
    private const URLS = [
        'hrms.leave.approval' => '/module/hrit-solutions/leave-management/leave-requests?status=pending',
        'hrms.attendance.regularisation' => '/module/hrit-solutions/attendance-management/attendance-tracking',
        'talent.recruitment.requisition' => '/module/talent-management/recruitment?tab=requisitions',
        'talent.recruitment.offer' => '/module/talent-management/recruitment?tab=offers',
        'talent.offboarding.clearance' => '/module/talent-management/offboarding',
        'talent.mobility.transfer' => '/module/talent-management/mobility-and-succession',
        'competency.assessment.review' => '/module/capability-intelligence/audit?tab=approvals&subject=role-mapping',
        'task.execution.approval' => '/module/task-management/task-management-dashboard?tab=approvals',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDomainApprovalWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    // ─── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param  array{id: int, profile: int}  $who  @return list<array<string, mixed>> */
    private function itemsFor(array $who, int $tenant = self::T): array
    {
        return (new DomainApprovals())->for($this->sdCaller($who, $tenant));
    }

    /** @param  array{id: int, profile: int}  $who  @return list<string> */
    private function keysFor(array $who, int $tenant = self::T): array
    {
        return array_column($this->itemsFor($who, $tenant), 'key');
    }

    /** One person for each role the product has, in one organisation. @return array<string, array{id: int, profile: int, h: array<string, string>}> */
    private function everyRole(int $tenant = self::T): array
    {
        $people = [];
        foreach (RoleKey::ALL as $role) {
            $people[$role] = $this->person($role, [], $tenant);
        }

        return $people;
    }

    // ─── whose rows ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_only_the_callers_organisation_is_ever_listed(): void
    {
        $hr = $this->person('hr_manager', [], self::T);
        $hrOther = $this->person('hr_manager', [], self::T2);
        $admin = $this->person('administrator', [], self::T);

        $mine = $this->sdPointStep('talent.recruitment.offer', 'talent_offer');
        $theirs = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['sub_institute_id' => self::T2]);

        $employee = $this->sdEmployee('Meena', 'Iyer');
        $myLeave = $this->sdLeave($employee);
        $myLeaveStep = $this->sdLeaveStep($myLeave, ['approver_role' => 'hr_manager']);
        $otherEmployee = $this->sdEmployee('Rohan', 'Shah', self::T2);
        $theirLeave = $this->sdLeave($otherEmployee, ['sub_institute_id' => self::T2]);
        $theirLeaveStep = $this->sdLeaveStep($theirLeave, ['approver_role' => 'hr_manager', 'sub_institute_id' => self::T2]);

        // a step that says organisation 1 but whose request is organisation 2's is nobody's to read either
        $mixed = $this->sdLeave($otherEmployee, ['sub_institute_id' => self::T2]);
        $mixedStep = $this->sdLeaveStep($mixed, ['approver_role' => 'hr_manager']);

        $this->assertEqualsCanonicalizing(["point:{$mine}", "leave:{$myLeaveStep}"], $this->keysFor($hr));
        $this->assertEqualsCanonicalizing(["point:{$theirs}", "leave:{$theirLeaveStep}"], $this->keysFor($hrOther, self::T2));
        $this->assertEqualsCanonicalizing(["point:{$mine}", "leave:{$myLeaveStep}"], $this->keysFor($admin), 'an administrator reads their own organisation, and only that');
        $this->assertNotContains("leave:{$mixedStep}", $this->keysFor($admin));
        $this->assertNotContains("leave:{$mixedStep}", $this->keysFor($hrOther, self::T2));
    }

    public function test_only_a_pending_row_is_listed_and_the_new_engines_own_questions_are_left_to_their_own_inbox(): void
    {
        $hr = $this->person('hr_manager');
        $listed = [];
        foreach (['pending', 'waiting', 'approved', 'rejected', 'sent_back', 'skipped'] as $status) {
            $id = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['status' => $status]);
            if ($status === 'pending') {
                $listed[] = "point:{$id}";
            }
            $employee = $this->sdEmployee('Meena', 'Iyer');
            $leaveStep = $this->sdLeaveStep($this->sdLeave($employee), ['approver_role' => 'hr', 'status' => $status]);
            if ($status === 'pending') {
                $listed[] = "leave:{$leaveStep}";
            }
        }
        // the workflow engine's own question: same table, asked of the same role, and not this list's business
        $this->sdPointStep('automation.approval', 'automation_step', null, ['approver_role' => 'hr_manager']);

        $this->assertEqualsCanonicalizing($listed, $this->keysFor($hr));
        $this->assertCount(2, $listed);
    }

    public function test_a_role_asked_row_is_for_the_holders_of_that_role_and_for_an_administrator_and_nobody_else(): void
    {
        $people = $this->everyRole();
        $row = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['approver_role' => 'hr_manager']);

        foreach ($people as $role => $person) {
            $expected = in_array($role, ['hr_manager', 'administrator'], true) ? ["point:{$row}"] : [];
            $this->assertSame($expected, $this->keysFor($person), "role {$role}");
        }
        // a second holder of the same role is a holder too
        $this->assertSame(["point:{$row}"], $this->keysFor($this->person('hr_manager')));
        // a person with no role at all is nobody's approver, in either engine
        $this->assertSame([], (new DomainApprovals())->for(new Caller($people['administrator']['id'], self::T, null, null)));
    }

    public function test_a_row_put_to_a_named_person_is_for_that_person_and_an_administrator_only(): void
    {
        $named = $this->person('employee');
        $colleague = $this->person('employee');
        $hr = $this->person('hr_manager');
        $admin = $this->person('administrator');
        $row = $this->sdPointStep('talent.mobility.transfer', 'mobility_transfer', null, ['approver_role' => 'user', 'approver_user_id' => $named['id'], 'approver_user_name' => 'Asha Rao']);
        // a named step that also carries a role: the person replaces the role, the role's holders do not gain it
        $both = $this->sdPointStep('talent.mobility.transfer', 'mobility_transfer', null, ['approver_role' => 'hr_manager', 'approver_user_id' => $named['id']]);

        $this->assertEqualsCanonicalizing(["point:{$row}", "point:{$both}"], $this->keysFor($named), 'a named person decides it whatever their role is');
        $this->assertSame([], $this->keysFor($colleague));
        $this->assertSame([], $this->keysFor($hr), 'the holder of the role does not gain a step that names somebody else');
        $this->assertEqualsCanonicalizing(["point:{$row}", "point:{$both}"], $this->keysFor($admin));
    }

    public function test_an_escalated_row_is_also_for_the_role_it_was_passed_to_and_only_once_it_has_been_escalated(): void
    {
        $manager = $this->person('reporting_manager');
        $hr = $this->person('hr_manager');
        $head = $this->person('department_head');
        $escalated = $this->sdPointStep('task.execution.approval', 'task_submission', null, [
            'approver_role' => 'reporting_manager', 'escalated_at' => Utc::str($this->now), 'escalated_to' => 'hr_manager',
        ]);
        // an escalation target recorded but never stamped is no escalation (the engine reads both)
        $notYet = $this->sdPointStep('task.execution.approval', 'task_submission', null, ['approver_role' => 'reporting_manager', 'escalated_to' => 'department_head']);

        $this->assertEqualsCanonicalizing(["point:{$escalated}", "point:{$notYet}"], $this->keysFor($manager), 'escalation widens who may decide, it does not take the step from the role');
        $this->assertSame(["point:{$escalated}"], $this->keysFor($hr));
        $this->assertSame([], $this->keysFor($head));

        $item = array_values(array_filter($this->itemsFor($hr), fn ($i) => $i['id'] === $escalated))[0];
        $this->assertTrue($item['escalated']);
        $this->assertFalse(array_values(array_filter($this->itemsFor($manager), fn ($i) => $i['id'] === $notYet))[0]['escalated']);
    }

    public function test_the_platform_list_agrees_with_the_platform_engines_own_rule_for_every_role(): void
    {
        $people = $this->everyRole();
        $named = $this->person('recruiter');
        $variants = [
            ['approver_role' => 'hr_manager'], ['approver_role' => 'reporting_manager'], ['approver_role' => 'department_head'], ['approver_role' => 'hr_executive'],
            ['approver_role' => 'administrator'], ['approver_role' => 'user', 'approver_user_id' => $named['id']], ['approver_role' => 'hr_manager', 'approver_user_id' => $named['id']],
            ['approver_role' => 'reporting_manager', 'escalated_at' => Utc::str($this->now), 'escalated_to' => 'hr_manager'],
            ['approver_role' => 'user', 'approver_user_id' => $named['id'], 'escalated_at' => Utc::str($this->now), 'escalated_to' => 'auditor'],
            ['approver_role' => 'executive', 'escalated_to' => 'recruiter'],
        ];
        $ids = [];
        foreach ($variants as $variant) {
            $ids[] = $this->sdPointStep('talent.recruitment.requisition', 'talent_job_posting', null, $variant);
        }

        $engine = new ApprovalEngine();
        $checked = 0;
        foreach (array_merge($people, ['named' => $named]) as $label => $person) {
            $role = RoleKey::forUserId($person['id']);
            $expected = [];
            foreach ($ids as $id) {
                if ($engine->roleMayDecide((array) DB::table('g2g_platform_approval_steps')->where('id', $id)->first(), $role, $person['id'])) {
                    $expected[] = "point:{$id}";
                }
            }
            $this->assertEqualsCanonicalizing($expected, $this->keysFor($person), "who {$label} ({$role})");
            $checked += count($expected);
        }
        $this->assertGreaterThan(18, $checked, 'the comparison is not vacuous: many rows are visible to many people');
    }

    public function test_a_leave_step_is_listed_by_the_leave_modules_own_rule_for_every_role(): void
    {
        $people = $this->everyRole();
        $named = $this->person('recruiter');
        $owner = $this->sdEmployee('Meena', 'Iyer');
        $variants = [
            ['approver_role' => 'reporting_manager'], ['approver_role' => 'department_head'], ['approver_role' => 'hr'], ['approver_role' => 'hr_manager'], ['approver_role' => 'hr_executive'],
            ['approver_role' => 'administrator'], ['approver_role' => 'user', 'approver_user_id' => $named['id']], ['approver_role' => 'hr', 'approver_user_id' => $named['id']],
            ['approver_role' => 'reporting_manager', 'escalated_at' => Utc::str($this->now), 'escalated_to' => 'hr'],
            ['approver_role' => 'department_head', 'escalated_at' => Utc::str($this->now), 'escalated_to' => 'administrator'],
            ['approver_role' => 'hr', 'escalated_to' => 'auditor'],
        ];
        $ids = [];
        foreach ($variants as $variant) {
            $ids[] = $this->sdLeaveStep($this->sdLeave($owner), $variant);
        }

        $workflow = new LeaveApprovalWorkflow();
        $checked = 0;
        foreach (array_merge($people, ['named' => $named]) as $label => $person) {
            $role = RoleKey::forUserId($person['id']);
            $expected = [];
            foreach ($ids as $id) {
                if ($workflow->roleMayDecide((array) DB::table('hrms_leave_approval_steps')->where('id', $id)->first(), $role, $person['id'])) {
                    $expected[] = "leave:{$id}";
                }
            }
            $this->assertEqualsCanonicalizing($expected, $this->keysFor($person), "who {$label} ({$role})");
            $checked += count($expected);
        }
        $this->assertGreaterThan(20, $checked);

        // the same rule written out, so a change to the old rule cannot move the oracle and this list together unnoticed
        [$hrStep, $managerStep] = [$ids[2], $ids[0]];
        $this->assertContains("leave:{$hrStep}", $this->keysFor($people['hr_manager']), '`hr` is both HR roles');
        $this->assertContains("leave:{$hrStep}", $this->keysFor($people['hr_executive']));
        $this->assertNotContains("leave:{$hrStep}", $this->keysFor($people['reporting_manager']));
        $this->assertContains("leave:{$managerStep}", $this->keysFor($people['reporting_manager']));
        $this->assertNotContains("leave:{$managerStep}", $this->keysFor($people['hr_manager']));
        $this->assertContains("leave:{$ids[8]}", $this->keysFor($people['hr_executive']), 'escalated to `hr` reaches both HR roles');
        $this->assertSame([], $this->keysFor($people['employee']));
    }

    public function test_a_closed_or_deleted_leave_request_is_not_listed_even_if_a_step_was_left_pending(): void
    {
        $hr = $this->person('hr_manager');
        $owner = $this->sdEmployee('Meena', 'Iyer');
        $open = $this->sdLeaveStep($this->sdLeave($owner), ['approver_role' => 'hr']);
        foreach (['approved', 'approved_lwp', 'rejected', 'cancelled', 'sent_back'] as $status) {
            $this->sdLeaveStep($this->sdLeave($owner, ['status' => $status]), ['approver_role' => 'hr']);
        }
        $this->sdLeaveStep($this->sdLeave($owner, ['deleted_at' => Utc::str($this->now)]), ['approver_role' => 'hr']);

        $this->assertSame(["leave:{$open}"], $this->keysFor($hr));
        $this->assertSame(["leave:{$open}"], $this->keysFor($this->person('administrator')));
    }

    public function test_a_platform_rows_own_status_decides_not_the_status_of_the_record_behind_it(): void
    {
        // The engine settles its rows when a record is decided or withdrawn (recordDecision, closeOpenSteps); the row is its one record of "still waiting".
        $hr = $this->person('hr_manager');
        $application = DB::table('talent_job_applications')->insertGetId(['first_name' => 'Rohan', 'last_name' => 'Shah']);
        $offer = DB::table('talent_offers')->insertGetId(['application_id' => $application, 'position' => 'Analyst', 'status' => 'rejected', 'sub_institute_id' => self::T]);
        $row = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', $offer);

        $this->assertSame(["point:{$row}"], $this->keysFor($hr));
        $this->assertSame('Offer for Rohan Shah', $this->itemsFor($hr)[0]['title']);
    }

    public function test_the_decision_screens_refuse_your_own_request_so_it_is_not_listed_for_you(): void
    {
        $admin = $this->person('administrator', [], self::T, ['first_name' => 'Asha', 'last_name' => 'Rao']);
        $otherAdmin = $this->person('administrator');
        $hr = $this->person('hr_manager', [], self::T, ['first_name' => 'Priya', 'last_name' => 'Nair']);

        $ownLeave = $this->sdLeaveStep($this->sdLeave($admin['id']), ['approver_role' => 'hr']);
        $hrsLeave = $this->sdLeaveStep($this->sdLeave($hr['id']), ['approver_role' => 'hr']);
        $ownDay = DB::table('hrms_attendance_regularisations')->insertGetId(['sub_institute_id' => self::T, 'user_id' => $admin['id'], 'day' => '2026-12-11', 'reason' => 'forgot to punch', 'status' => 'pending']);
        $ownRegularisation = $this->sdPointStep('hrms.attendance.regularisation', 'attendance_regularisation', $ownDay);
        // not covered: a task or an exit case may be about the approver, and nothing in their decision screens says otherwise
        $application = DB::table('talent_job_applications')->insertGetId(['first_name' => 'Asha', 'last_name' => 'Rao']);
        $ownOffer = DB::table('talent_offers')->insertGetId(['application_id' => $application, 'position' => 'Analyst', 'sub_institute_id' => self::T]);
        $offerRow = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', $ownOffer);

        $this->assertEqualsCanonicalizing(["leave:{$hrsLeave}", "point:{$offerRow}"], $this->keysFor($admin));
        $this->assertEqualsCanonicalizing(["leave:{$ownLeave}", "leave:{$hrsLeave}", "point:{$ownRegularisation}", "point:{$offerRow}"], $this->keysFor($otherAdmin));
        $this->assertEqualsCanonicalizing(["leave:{$ownLeave}", "point:{$ownRegularisation}", "point:{$offerRow}"], $this->keysFor($hr));
    }

    // ─── the leave module's gate: the right and the scope ────────────────────────────────────────────────────────────────────────────

    /** A pending correction of attendance by `$employee`, with its step put to `$role`; returns the step's id. */
    private function regularisationStep(int $employee, string $role): int
    {
        $day = DB::table('hrms_attendance_regularisations')->insertGetId(['sub_institute_id' => self::T, 'user_id' => $employee, 'day' => '2026-12-11', 'reason' => 'forgot to punch', 'status' => 'pending']);

        return $this->sdPointStep('hrms.attendance.regularisation', 'attendance_regularisation', $day, ['approver_role' => $role]);
    }

    public function test_a_role_without_the_right_to_decide_leave_is_shown_no_leave_or_attendance_item_but_still_the_others(): void
    {
        $hr = $this->person('hr_manager');
        $employee = $this->sdEmployee('Meena', 'Iyer');
        $leave = $this->sdLeaveStep($this->sdLeave($employee), ['approver_role' => 'hr']);
        $correction = $this->regularisationStep($employee, 'hr_manager');
        $offer = $this->sdPointStep('talent.recruitment.offer', 'talent_offer');

        $this->assertEqualsCanonicalizing(["leave:$leave", "point:$correction", "point:$offer"], $this->keysFor($hr), 'with the right, all three');

        $this->sdLeaveMatrix('HR Manager', ['approve_leave' => 0]);
        $this->assertSame(["point:$offer"], $this->keysFor($hr), 'the leave screen answers "nothing is waiting on you" for a role without approve_leave, so this list does too; an offer is not decided through it');

        DB::table('hrms_leave_role_permissions')->where('sub_institute_id', self::T)->where('role_name', 'HR Manager')->delete();
        $this->assertSame(["point:$offer"], $this->keysFor($hr), 'a role with no row at all is denied everything ("an unconfigured role is not a licence")');
    }

    public function test_a_team_role_is_shown_only_its_own_peoples_requests_and_a_department_role_only_its_departments(): void
    {
        $manager = $this->person('reporting_manager', [], self::T, ['department_id' => 7]);
        $head = $this->person('department_head', [], self::T, ['department_id' => 7]);
        $mine = $this->sdEmployee('Meena', 'Iyer', self::T, ['reporting_manager_id' => $manager['id'], 'department_id' => 7]);
        $sameDepartment = $this->sdEmployee('Ravi', 'Shah', self::T, ['department_id' => 7]);
        $elsewhere = $this->sdEmployee('Asha', 'Rao', self::T, ['department_id' => 8]);

        $steps = [];
        foreach (['reporting_manager', 'department_head'] as $role) {
            foreach (['mine' => $mine, 'department' => $sameDepartment, 'elsewhere' => $elsewhere] as $who => $employee) {
                $steps[$role][$who] = ['leave' => $this->sdLeaveStep($this->sdLeave($employee), ['approver_role' => $role]), 'correction' => $this->regularisationStep($employee, $role)];
            }
        }
        $keys = fn (string $role, array $who) => array_merge(...array_map(fn ($w) => ["leave:{$steps[$role][$w]['leave']}", "point:{$steps[$role][$w]['correction']}"], $who));

        $this->sdLeaveMatrix('Reporting Manager', ['scope' => 'Team']);
        $this->sdLeaveMatrix('Department Head', ['scope' => 'Department']);
        $this->assertEqualsCanonicalizing($keys('reporting_manager', ['mine']), $this->keysFor($manager), 'Team: the people who report to them, in leave and in attendance corrections');
        $this->assertEqualsCanonicalizing($keys('department_head', ['mine', 'department']), $this->keysFor($head), 'Department: their own department, not another');

        $this->sdLeaveMatrix('Reporting Manager', ['scope' => 'Organization']);
        $this->sdLeaveMatrix('Department Head', ['scope' => 'Organization']);
        $this->assertEqualsCanonicalizing($keys('reporting_manager', ['mine', 'department', 'elsewhere']), $this->keysFor($manager), 'Organization: everyone');
        $this->assertEqualsCanonicalizing($keys('department_head', ['mine', 'department', 'elsewhere']), $this->keysFor($head));

        $this->sdLeaveMatrix('Reporting Manager', ['scope' => 'Self']);
        $this->assertSame([], $this->keysFor($manager), 'Self: only their own, and their own is never theirs to decide');
    }

    public function test_the_scope_does_not_hide_the_other_points_and_an_unreadable_subject_is_not_hidden_by_it(): void
    {
        $manager = $this->person('reporting_manager');
        $elsewhere = $this->sdEmployee('Asha', 'Rao');
        $this->sdLeaveMatrix('Reporting Manager', ['scope' => 'Team']);
        $offer = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['approver_role' => 'reporting_manager']);
        $outOfScope = $this->sdLeaveStep($this->sdLeave($elsewhere), ['approver_role' => 'reporting_manager']);
        $unreadable = $this->sdLeaveStep($this->sdLeave(0, ['user_id' => null]), ['approver_role' => 'reporting_manager']);

        $this->assertEqualsCanonicalizing(["point:$offer", "leave:$unreadable"], $this->keysFor($manager), 'an offer is not scoped by the leave matrix; a request whose person cannot be read stays (the old screen has the last word); one that is plainly out of scope goes');
        $this->assertNotContains("leave:$outOfScope", $this->keysFor($manager));
    }

    // ─── how many, in which order ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_is_oldest_waiting_first_with_ties_by_row_id_across_both_engines(): void
    {
        $admin = $this->person('administrator');
        $owner = $this->sdEmployee('Meena', 'Iyer');
        $at = fn (string $m) => Utc::str($this->now->modify($m));

        $newest = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['pending_since' => $at('-1 hour')]);
        $oldestLeave = $this->sdLeaveStep($this->sdLeave($owner), ['pending_since' => $at('-5 hours')]);
        $tieA = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['pending_since' => $at('-3 hours')]);
        $tieB = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['pending_since' => $at('-3 hours')]);
        $middleLeave = $this->sdLeaveStep($this->sdLeave($owner), ['pending_since' => $at('-2 hours')]);
        // never stamped: the step's creation says when it began to wait
        $unstamped = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['pending_since' => null, 'created_at' => $at('-4 hours')]);

        $this->assertSame(
            ["leave:{$oldestLeave}", "point:{$unstamped}", "point:{$tieA}", "point:{$tieB}", "leave:{$middleLeave}", "point:{$newest}"],
            $this->keysFor($admin),
        );
    }

    public function test_at_most_two_hundred_are_listed_and_they_are_the_two_hundred_that_have_waited_longest(): void
    {
        $admin = $this->person('administrator');
        $hr = $this->person('hr_manager');
        $owner = $this->sdEmployee('Meena', 'Iyer');
        $base = $this->now->subDays(2);

        $platform = [];
        for ($i = 0; $i < 130; $i++) {
            $platform[] = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['pending_since' => Utc::str($base->addMinutes(2 * $i))]);
        }
        $leave = [];
        for ($i = 0; $i < 90; $i++) {
            $leave[] = $this->sdLeaveStep($this->sdLeave($owner), ['approver_role' => 'hr_manager', 'pending_since' => Utc::str($base->addMinutes(2 * $i + 1))]);
        }

        foreach ([$admin, $hr] as $who) {
            $items = $this->itemsFor($who);
            $this->assertCount(200, $items);
            $this->assertSame('point:' . $platform[0], $items[0]['key'], 'the oldest first');
            $this->assertSame('leave:' . $leave[0], $items[1]['key'], 'interleaved by when each began to wait');
            $stamps = array_map(fn ($i) => $i['asked_at']['utc'], $items);
            $sorted = $stamps;
            sort($sorted);
            $this->assertSame($sorted, $stamps);
            // 220 rows exist: the 20 that began to wait last (the platform rows after the 90 pairs) are the ones left out
            $kept = array_column($items, 'key');
            $this->assertContains('leave:' . $leave[89], $kept);
            $this->assertContains('point:' . $platform[109], $kept);
            $this->assertNotContains('point:' . $platform[110], $kept);
            $this->assertNotContains('point:' . $platform[129], $kept);
        }
    }

    // ─── what each item says ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_item_has_exactly_the_agreed_keys_and_never_an_answer(): void
    {
        $hr = $this->person('hr_manager');
        $employee = $this->sdEmployee('Meena', 'Iyer');
        $type = DB::table('hrms_leave_types')->insertGetId(['leave_type' => 'Casual Leave', 'sub_institute_id' => self::T]);
        $leaveStep = $this->sdLeaveStep($this->sdLeave($employee, ['leave_type_id' => $type]), ['approver_role' => 'hr', 'reminded_at' => Utc::str($this->now), 'require_comment' => 1]);
        $pointStep = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['escalated_at' => Utc::str($this->now), 'escalated_to' => 'hr_manager']);

        $items = $this->itemsFor($hr);
        $this->assertCount(2, $items);
        $byKey = array_column($items, null, 'key');

        foreach ($items as $item) {
            $this->assertSame(self::KEYS, array_keys($item), 'exactly these keys, in this order');
            $this->assertFalse($item['can_answer']);
            $this->assertNull($item['run_id']);
            $this->assertNull($item['workflow']['id']);
            $this->assertIsString($item['title']);
            $this->assertIsString($item['body']);
            $this->assertSame(['utc', 'label'], array_keys($item['asked_at']));
            $this->assertSame('2026-12-14T10:00:00Z', $item['asked_at']['utc']);
            $this->assertSame('Mon 14 Dec 2026, 3:30 PM (Asia/Kolkata)', $item['asked_at']['label']);
        }

        $leave = $byKey["leave:{$leaveStep}"];
        $this->assertSame(['kind' => 'leave', 'id' => $leaveStep], ['kind' => $leave['kind'], 'id' => $leave['id']]);
        $this->assertSame('Leave approval', $leave['workflow']['name']);
        $this->assertTrue($leave['reminded']);
        $this->assertFalse($leave['escalated']);
        $this->assertTrue($leave['require_comment']);
        $this->assertSame('Meena Iyer', $leave['about']);

        $point = $byKey["point:{$pointStep}"];
        $this->assertSame(['kind' => 'approval', 'id' => $pointStep], ['kind' => $point['kind'], 'id' => $point['id']]);
        $this->assertSame('Offer approval', $point['workflow']['name']);
        $this->assertFalse($point['reminded']);
        $this->assertTrue($point['escalated']);
        $this->assertFalse($point['require_comment']);
    }

    public function test_the_time_is_written_in_the_organisations_own_zone(): void
    {
        DB::table('tenant_setting')->insert(['sub_institute_id' => self::T2, 'setting_key' => 'org.timezone', 'setting_value' => 'Asia/Tokyo']);
        $hr = $this->person('hr_manager', [], self::T2);
        $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['sub_institute_id' => self::T2]);

        $this->assertSame('Mon 14 Dec 2026, 7:00 PM (Asia/Tokyo)', $this->itemsFor($hr, self::T2)[0]['asked_at']['label']);
    }

    public function test_each_point_says_in_a_plain_sentence_what_is_waiting(): void
    {
        $admin = $this->person('administrator');
        $meena = $this->sdEmployee('Meena', 'Iyer');
        $asha = $this->sdEmployee('Asha', 'Rao');
        $t = fn (string $table, array $row) => (int) DB::table($table)->insertGetId($row);

        $type = $t('hrms_leave_types', ['leave_type' => 'Casual Leave', 'sub_institute_id' => self::T]);
        $leave = $this->sdLeaveStep($this->sdLeave($meena, ['leave_type_id' => $type]), ['approver_role' => 'hr', 'step_name' => 'HR sign-off']);

        $day = $t('hrms_attendance_regularisations', ['sub_institute_id' => self::T, 'user_id' => $meena, 'day' => '2026-12-15', 'requested_in_time' => '09:30:00', 'requested_out_time' => '18:00:00', 'reason' => 'forgot', 'status' => 'pending']);
        $posting = $t('talent_job_postings', ['sub_institute_id' => self::T, 'title' => 'Senior Analyst', 'location' => 'Pune', 'requested_by' => $meena]);
        $application = $t('talent_job_applications', ['first_name' => 'Rohan', 'last_name' => 'Shah']);
        $offer = $t('talent_offers', ['application_id' => $application, 'position' => 'Data Engineer', 'start_date' => '2027-01-04', 'sub_institute_id' => self::T]);
        $exit = $t('talent_offboarding_cases', ['sub_institute_id' => self::T, 'employee_id' => $meena, 'exit_type' => 'end-of-contract', 'last_working_day' => '2026-12-31']);
        $transfer = $t('s_mobility_transfers', ['sub_institute_id' => self::T, 'user_id' => $meena, 'from_department' => 'Sales', 'to_department' => 'Marketing', 'effective_date' => '2027-01-01']);
        $review = $t('s_competency_mapping_reviews', ['sub_institute_id' => self::T, 'jobrole' => 'Data Analyst', 'department' => 'Analytics', 'submitted_by_name' => 'Asha Rao', 'changes_count' => 3]);
        $task = $t('task', ['sub_institute_id' => self::T, 'task_title' => 'Quarterly report', 'task_allocated_to' => $meena]);

        $rows = [
            'hrms.attendance.regularisation' => $this->sdPointStep('hrms.attendance.regularisation', 'attendance_regularisation', $day),
            'talent.recruitment.requisition' => $this->sdPointStep('talent.recruitment.requisition', 'talent_job_posting', $posting),
            'talent.recruitment.offer' => $this->sdPointStep('talent.recruitment.offer', 'talent_offer', $offer, ['step_name' => 'Finance check']),
            'talent.offboarding.clearance' => $this->sdPointStep('talent.offboarding.clearance', 'offboarding_case', $exit),
            'talent.mobility.transfer' => $this->sdPointStep('talent.mobility.transfer', 'mobility_transfer', $transfer),
            'competency.assessment.review' => $this->sdPointStep('competency.assessment.review', 'competency_mapping_review', $review, ['approver_role' => 'department_head']),
            'task.execution.approval' => $this->sdPointStep('task.execution.approval', 'task_submission', $task, ['approver_role' => 'user', 'approver_user_id' => $asha, 'approver_user_name' => 'Asha Rao']),
        ];

        $byKey = array_column($this->itemsFor($admin), null, 'key');
        $this->assertCount(8, $byKey);
        $say = fn (string $key) => [$byKey[$key]['title'], $byKey[$key]['body'], $byKey[$key]['about']];

        $this->assertSame(['Leave request: Meena Iyer, 22 to 24 Dec 2026 (casual leave)', 'Step: HR sign-off.', 'Meena Iyer'], $say("leave:{$leave}"));
        $this->assertSame(['Attendance correction: Meena Iyer, Tue 15 Dec 2026', 'Asks for in 09:30 and out 18:00. Step: HR Manager.', 'Meena Iyer'], $say('point:' . $rows['hrms.attendance.regularisation']));
        $this->assertSame(['Job requisition: Senior Analyst', 'Requested by Meena Iyer. Location: Pune. Step: HR Manager.', null], $say('point:' . $rows['talent.recruitment.requisition']));
        $this->assertSame(['Offer for Rohan Shah', 'Position: Data Engineer. Start date: 4 Jan 2027. Step: Finance check.', 'Rohan Shah'], $say('point:' . $rows['talent.recruitment.offer']));
        $this->assertSame(['Exit case closure: Meena Iyer', 'Exit type: end of contract. Last working day: 31 Dec 2026. Step: HR Manager.', 'Meena Iyer'], $say('point:' . $rows['talent.offboarding.clearance']));
        $this->assertSame(['Transfer request: Meena Iyer, Sales to Marketing', 'Effective 1 Jan 2027. Step: HR Manager.', 'Meena Iyer'], $say('point:' . $rows['talent.mobility.transfer']));
        $this->assertSame(['Role requirement change: Data Analyst (Analytics)', 'Proposed by Asha Rao. 3 changes. Step: Department Head.', null], $say('point:' . $rows['competency.assessment.review']));
        $this->assertSame(['Task handed in for approval: Quarterly report', 'Done by Meena Iyer. Step: Asha Rao.', 'Meena Iyer'], $say('point:' . $rows['task.execution.approval']));

        // none of the sentences carries a technical word
        foreach ($byKey as $item) {
            $this->assertDoesNotMatchRegularExpression('/\b(subject|flow|g2g_|platform|_id|talent_|hrms_|automation)\b/i', $item['title'] . ' ' . $item['body']);
        }
    }

    public function test_a_leave_span_reads_as_a_person_would_say_it(): void
    {
        $hr = $this->person('hr_manager');
        $meena = $this->sdEmployee('Meena', 'Iyer');
        $abbreviated = DB::table('hrms_leave_types')->insertGetId(['leave_type' => 'LOP', 'sub_institute_id' => self::T]);
        $otherOrganisations = DB::table('hrms_leave_types')->insertGetId(['leave_type' => 'Study Leave', 'sub_institute_id' => self::T2]);
        $cases = [
            ['from_date' => '2026-12-22', 'to_date' => '2026-12-22', 'leave_type_id' => null, 'say' => 'Leave request: Meena Iyer, 22 Dec 2026'],
            ['from_date' => '2026-12-28', 'to_date' => '2026-12-31', 'leave_type_id' => $abbreviated, 'say' => 'Leave request: Meena Iyer, 28 to 31 Dec 2026 (LOP)'],
            ['from_date' => '2026-11-27', 'to_date' => '2026-12-02', 'leave_type_id' => null, 'say' => 'Leave request: Meena Iyer, 27 Nov to 2 Dec 2026'],
            ['from_date' => '2026-12-30', 'to_date' => '2027-01-02', 'leave_type_id' => null, 'say' => 'Leave request: Meena Iyer, 30 Dec 2026 to 2 Jan 2027'],
            ['from_date' => '2026-12-22', 'to_date' => null, 'leave_type_id' => $otherOrganisations, 'say' => 'Leave request: Meena Iyer, 22 Dec 2026'],
        ];
        $steps = [];
        foreach ($cases as $case) {
            $steps[] = $this->sdLeaveStep($this->sdLeave($meena, ['from_date' => $case['from_date'], 'to_date' => $case['to_date'], 'leave_type_id' => $case['leave_type_id']]), ['approver_role' => 'hr']);
        }

        $titles = array_column($this->itemsFor($hr), 'title', 'id');
        foreach ($cases as $i => $case) {
            $this->assertSame($case['say'], $titles[$steps[$i]], "case {$i}");
        }
    }

    public function test_a_subject_that_cannot_be_described_is_called_by_its_points_name_and_number(): void
    {
        $admin = $this->person('administrator');
        $application = DB::table('talent_job_applications')->insertGetId(['first_name' => 'Rohan', 'last_name' => 'Shah']);
        // the offer exists, but in another organisation: it is not read, so it is not described
        $foreign = DB::table('talent_offers')->insertGetId(['application_id' => $application, 'position' => 'Analyst', 'sub_institute_id' => self::T2]);
        $foreignRow = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', $foreign);
        $missingRow = $this->sdPointStep('talent.mobility.transfer', 'mobility_transfer', 9001);
        // a row of the right point but another type of subject is not read as this point's subject
        $wrongType = $this->sdPointStep('talent.recruitment.offer', 'something_else', $foreign);
        // a point this code has never heard of, and a leave request with nobody and no days on it
        $unknown = $this->sdPointStep('future.thing.approval', 'future_thing', 7);
        $goneLeaveStep = $this->sdLeaveStep($this->sdLeave(0, ['user_id' => null, 'from_date' => null, 'to_date' => null]), ['approver_role' => 'hr']);

        $byKey = array_column($this->itemsFor($admin), null, 'key');
        $this->assertSame('Offer approval #' . $foreign, $byKey["point:{$foreignRow}"]['title']);
        $this->assertSame('Internal transfer #9001', $byKey["point:{$missingRow}"]['title']);
        $this->assertSame('Offer approval #' . $foreign, $byKey["point:{$wrongType}"]['title']);
        $this->assertSame('Approval request #7', $byKey["point:{$unknown}"]['title']);
        $this->assertSame('Approval request', $byKey["point:{$unknown}"]['workflow']['name']);
        $this->assertNull($byKey["point:{$unknown}"]['open_url']);
        $this->assertNull($byKey["point:{$foreignRow}"]['about']);
        $this->assertSame('Leave approval #' . DB::table('hrms_leave_approval_steps')->where('id', $goneLeaveStep)->value('leave_id'), $byKey["leave:{$goneLeaveStep}"]['title']);
    }

    public function test_a_table_this_host_does_not_have_never_takes_the_whole_list_down(): void
    {
        $admin = $this->person('administrator');
        $application = DB::table('talent_job_applications')->insertGetId(['first_name' => 'Rohan', 'last_name' => 'Shah']);
        $offer = DB::table('talent_offers')->insertGetId(['application_id' => $application, 'position' => 'Analyst', 'sub_institute_id' => self::T]);
        $offerRow = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', $offer);
        $other = $this->sdPointStep('talent.mobility.transfer', 'mobility_transfer', 5);
        $leaveStep = $this->sdLeaveStep($this->sdLeave($this->sdEmployee('Meena', 'Iyer')), ['approver_role' => 'hr']);

        Schema::drop('talent_offers');

        $byKey = array_column($this->itemsFor($admin), null, 'key');
        $this->assertSame('Offer approval #' . $offer, $byKey["point:{$offerRow}"]['title'], 'the item stays, in the words that need no table');
        $this->assertArrayHasKey("point:{$other}", $byKey);
        $this->assertSame('Leave request: Meena Iyer, 22 to 24 Dec 2026', $byKey["leave:{$leaveStep}"]['title']);
    }

    // ─── where each opens ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_eight_points_are_the_registrys_eight_and_each_opens_the_screen_that_exists_for_it(): void
    {
        $declared = array_keys((array) config('platform_services.workflows'));
        $known = DomainApprovalPoints::keys();
        sort($declared);
        sort($known);
        $this->assertSame($declared, $known, 'every point the registry declares is known here, and no other');
        $this->assertCount(8, $known);

        foreach (self::URLS as $flow => $url) {
            $this->assertSame($url, DomainApprovalPoints::openUrl($flow), $flow);
            $this->assertTrue(InternalPath::valid($url), $flow);
            $this->assertNotSame('', DomainApprovalPoints::label($flow));
            // (a flow key has dots in it, so it is looked up as an array key, never as a dotted config path)
            $this->assertSame(config('platform_services.workflows')[$flow]['label'], DomainApprovalPoints::label($flow), 'the name is the registry\'s, not a second copy');
        }
        $this->assertNull(DomainApprovalPoints::openUrl('future.thing.approval'));
        $this->assertNull(DomainApprovalPoints::openUrl('automation.approval'));
    }

    public function test_every_item_opens_an_address_inside_the_product_and_only_that(): void
    {
        $admin = $this->person('administrator');
        $meena = $this->sdEmployee('Meena', 'Iyer');
        $this->sdLeaveStep($this->sdLeave($meena), ['approver_role' => 'hr']);
        foreach (self::URLS as $flow => $url) {
            if ($flow !== 'hrms.leave.approval') {
                $this->sdPointStep($flow, 'x_' . uniqid());
            }
        }
        $this->sdPointStep('future.thing.approval', 'future_thing');

        $items = $this->itemsFor($admin);
        $this->assertCount(9, $items);
        $opened = [];
        foreach ($items as $item) {
            $opened[$item['workflow']['name']] = $item['open_url'];
        }
        foreach (self::URLS as $flow => $url) {
            $name = config('platform_services.workflows')[$flow]['label'];
            $this->assertSame($url, $opened[$name], $name);
        }
        foreach ($items as $item) {
            $this->assertTrue($item['open_url'] === null || InternalPath::valid($item['open_url']), 'an open_url is null or an address inside the product');
            $this->assertTrue($item['open_url'] === null || preg_match('~^/module/[a-z0-9-]+/[a-z0-9-]+(/[a-z0-9-]+)?(\?[a-z=&-]+)?$~', $item['open_url']) === 1, (string) $item['open_url']);
        }
        $this->assertNull($opened['Approval request']);
    }
}
