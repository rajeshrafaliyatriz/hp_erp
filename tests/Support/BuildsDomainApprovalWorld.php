<?php

namespace Tests\Support;

use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Support\Utc;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the "My approvals" list of the OLD approval engines is tested in (Stage B, track SD, 15 Dec 2026): the workflow engine's world (BuildsAutomationWorld, which
 * this trait uses, so a test class uses ONLY this one) plus the old engine's table through its real migration, plus the tables of the eight points.
 *
 * Every table comes from its REAL migration file where that runs on sqlite: the platform engine's steps, leave's steps (create + the two later additions), attendance
 * regularisations, offboarding cases, mobility transfers and mapping reviews. Four are hand-built with only the columns the list reads, and each says why:
 *
 *   - `hrms_emp_leaves`, `hrms_leave_types`: their migrations reference tables that do not exist here and are altered by MariaDB-only statements (Sb0Fixtures does the same).
 *   - `talent_offers`, `talent_job_postings`, `talent_job_applications`: foreign keys to tables that do not exist here; the postings and applications tables are not created by
 *     any migration in this repository at all (they predate it).
 *
 * `$this->now` is Monday 2026-12-14 10:00:00 UTC (BuildsAutomationWorld); an organisation with no timezone setting is shown in Asia/Kolkata (UTC+5:30).
 */
trait BuildsDomainApprovalWorld
{
    use BuildsAutomationWorld;

    /** A counter so two rows made in one test never share a subject id (the engine's unique key is subject type + subject id + step). */
    private int $sdSubject = 1000;

    protected function buildDomainApprovalWorld(): void
    {
        $this->buildAutomationWorld();
        $this->buildApprovalTables();
        $this->buildTaskTables();

        Schema::create('hrms_emp_leaves', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->string('day_type', 191)->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->string('status', 20)->default('pending');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_leave_types', function ($t) {
            $t->id();
            $t->string('leave_type', 30)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach ([
            '2026_09_05_190000_create_hrms_leave_approval_steps_table',
            '2026_09_26_100000_add_platform_chain_columns_to_leave_approval_steps',
            '2026_09_26_100100_add_reminder_and_named_approver_columns_to_leave_steps',
            '2026_09_05_140000_create_hrms_attendance_regularisations_table',
            '2026_07_30_120001_create_talent_offboarding_tables',
            '2026_08_01_100000_create_internal_mobility_tables',
            '2026_07_28_130000_create_competency_studio_tables',
            '2026_07_25_100200_create_hrms_leave_role_permissions_table',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        // the grade system's columns are gone (S1, 30 Dec 2026)
        (require base_path('database/migrations/2027_02_10_090000_remove_the_grade_system_columns.php'))->up();
        // The leave module's gate (approve_leave + scope) is asked by the list. By default every role of both test organisations holds the right at Organization scope, so a
        // test about whose row it is stays about that; the tests about the gate itself narrow one row with sdLeaveMatrix().
        foreach ([self::T, 2] as $tenant) {
            foreach (['Employee', 'Reporting Manager', 'Department Head', 'HR Executive', 'HR Manager', 'Administrator', 'Executive', 'Auditor', 'Recruiter'] as $roleName) {
                $this->sdLeaveMatrix($roleName, ['sub_institute_id' => $tenant]);
            }
        }

        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title', 255)->nullable();
            $t->string('location', 255)->nullable();
            $t->string('status', 20)->default('Draft');
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });
        Schema::create('talent_offers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('position', 255)->nullable();
            $t->date('start_date')->nullable();
            $t->string('status', 20)->default('draft');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
    }

    /** The caller as the engine sees them: the person, their organisation and their role key from their profile (never a role they merely claim). @param array{id: int, profile: int} $person */
    protected function sdCaller(array $person, int $tenant = self::T): Caller
    {
        return new Caller($person['id'], $tenant, $person['profile'], RoleKey::forUserId($person['id']));
    }

    /** A step of the platform engine's table, pending since now and put to the HR manager unless said otherwise; each gets a subject id of its own. @param array<string, mixed> $over */
    protected function sdPointStep(string $flow, string $subjectType, ?int $subject = null, array $over = []): int
    {
        return (int) DB::table('g2g_platform_approval_steps')->insertGetId($over + [
            'sub_institute_id' => self::T, 'flow_key' => $flow, 'subject_type' => $subjectType, 'subject_id' => $subject ?? ++$this->sdSubject, 'step_order' => 1,
            'approver_role' => 'hr_manager', 'status' => 'pending', 'pending_since' => Utc::str($this->now), 'source' => 'platform',
            'created_at' => Utc::str($this->now), 'updated_at' => Utc::str($this->now),
        ]);
    }

    /**
     * One row of the leave module's role matrix (hrms_leave_role_permissions): the right to decide and the scope, for a role as the matrix names it ("HR Manager").
     * Calling it again for the same role and organisation replaces the row. @param array<string, mixed> $over
     */
    protected function sdLeaveMatrix(string $roleName, array $over = []): void
    {
        $row = $over + ['sub_institute_id' => self::T, 'role_name' => $roleName, 'scope' => 'Organization', 'approve_leave' => 1, 'status' => 1,
            'created_at' => Utc::str($this->now), 'updated_at' => Utc::str($this->now)];
        DB::table('hrms_leave_role_permissions')->where('sub_institute_id', $row['sub_institute_id'])->where('role_name', $roleName)->delete();
        DB::table('hrms_leave_role_permissions')->insert($row);
    }

    /** A leave request, pending unless said otherwise. @param array<string, mixed> $over */
    protected function sdLeave(int $userId, array $over = []): int
    {
        return (int) DB::table('hrms_emp_leaves')->insertGetId($over + [
            'sub_institute_id' => self::T, 'user_id' => $userId, 'leave_type_id' => null, 'from_date' => '2026-12-22', 'to_date' => '2026-12-24', 'status' => 'pending',
        ]);
    }

    /** One step of a leave request's chain, pending unless said otherwise. @param array<string, mixed> $over */
    protected function sdLeaveStep(int $leaveId, array $over = []): int
    {
        return (int) DB::table('hrms_leave_approval_steps')->insertGetId($over + [
            'leave_id' => $leaveId, 'sub_institute_id' => self::T, 'step_order' => 1, 'approver_role' => 'hr', 'status' => 'pending', 'pending_since' => Utc::str($this->now),
            'source' => 'settings', 'created_at' => Utc::str($this->now), 'updated_at' => Utc::str($this->now),
        ]);
    }

    /** A person with no role of their own to speak of: a name for a subject. @param array<string, mixed> $over */
    protected function sdEmployee(string $first, string $last, int $tenant = self::T, array $over = []): int
    {
        return (int) DB::table('tbluser')->insertGetId($over + ['user_name' => 'sd_' . uniqid(), 'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $tenant, 'status' => 1]);
    }
}
