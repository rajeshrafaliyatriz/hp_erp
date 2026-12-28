<?php

namespace Tests\Feature\Talent;

use App\Services\Competency\TaskEvidenceRecorder;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskExecutionApprovalWorkflow;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsOnboardingWorld;

/**
 * The world of the BE-7 tests (finish run of 24 Dec 2026, decisions D1, D8 and D16): who owns each onboarding task, the Task Management task it is mirrored as, the policies the journey API
 * serves and the work centre of a journey.
 *
 * Built on BuildsOnboardingWorld (the REAL migrations of the journey, task, offer and event-store tables; the clock is frozen at Monday 2026-12-14 10:00 UTC), plus, hand-built with only the
 * columns the code reads or writes:
 *
 *   - `tbluser`        the people: an HR starter, the IT head, managers; `status` 1 / 0 and `deleted_at` exactly as the real table has them
 *   - `hrms_departments`  the departments, with `head_user_id` and `status`
 *   - `task`, `task_management_*`, `task_links` (the REAL migration), `academic_year`   Task Management, as LinkedTaskServiceTest builds it
 *   - the real migration of this feature (`task_id` on `talent_onboarding_tasks`), unless a test asks for the world of a host that has not run it
 *
 * The approval chain and the competency-evidence recorder have their own tests and are mocked out (they only run for a task a PERSON finishes).
 */
trait Finish7World
{
    use BuildsOnboardingWorld;

    protected const HR = 900;          // the HR person who starts journeys

    protected const IT_HEAD = 910;     // head of the "IT" department

    protected const OTHER_HEAD = 911;  // head of "Facilities" (has the letters "it", not the word)

    protected const REPORTING = 920;   // reporting manager of employee 700 in the Directory

    protected const OFFER_MANAGER = 41; // the manager the offer names (BuildsOnboardingWorld::onbOffer)

    protected const EMPLOYEE = 700;    // the new person, once the employee record exists

    protected function buildFinish7World(bool $withTaskId = true, bool $linkedTasks = false): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        Schema::disableForeignKeyConstraints();
        $this->buildOnboardingTables(withEventStore: true, withUserTable: false);

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            foreach (['mobile', 'city', 'image', 'joined_date', 'probation_period_from', 'probation_period_to'] as $column) {
                $t->string($column)->nullable();
            }
            $t->unsignedBigInteger('location_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::table('talent_job_applications', function ($t) {
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_onboarding_notes', function ($t) {
            $t->id();
            $t->unsignedBigInteger('journey_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
        });
        // Deleting a journey stamps its stages too (OnboardingJourneyController::destroy); the launcher's world builds them without the soft-delete columns the real table has.
        Schema::table('talent_onboarding_journey_stages', function ($t) {
            $t->timestamp('deleted_at')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
        });
        Schema::create('org_designation', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('designation')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('document_type', function ($t) {
            $t->id();
            $t->string('document_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('head_user_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });

        $this->buildTaskManagementTables();

        if ($withTaskId) {
            // The REAL migration of this feature: the column the whole service stands on.
            (include base_path('database/migrations/2027_01_29_121000_add_task_id_to_talent_onboarding_tasks.php'))->up();
        }

        config(['task_links.enabled' => $linkedTasks]);
        LinkedTaskService::forgetTableCache();

        // The approval chain and the evidence recorder have their own tests; they only run for a task a PERSON finishes.
        $this->mock(TaskExecutionApprovalWorkflow::class, fn ($m) => $m->shouldReceive('openFor')->andReturn([]));
        $this->mock(TaskEvidenceRecorder::class, function ($m) {
            $m->shouldReceive('afterCompleted')->andReturnNull();
            $m->shouldReceive('afterWithdrawn')->andReturnNull();
        });

        // The people. Everybody is an active member of ORG unless a test says otherwise.
        foreach ([self::HR => 'Asha', self::IT_HEAD => 'Ishaan', self::OTHER_HEAD => 'Farhan', self::REPORTING => 'Rekha', self::OFFER_MANAGER => 'Omkar', self::EMPLOYEE => 'Meera'] as $id => $first) {
            $this->finish7User($id, $first);
        }
        DB::table('tbluser')->where('id', self::EMPLOYEE)->update(['reporting_manager_id' => self::REPORTING]);
    }

    /** Task Management as the real database has it, with the columns the writers read or write. */
    protected function buildTaskManagementTables(): void
    {
        Schema::create('task', function ($t) {
            $t->id();
            $t->string('task_title', 191)->nullable();
            $t->text('task_description')->nullable();
            $t->date('task_date')->nullable();
            $t->string('time_start', 10)->nullable();
            $t->string('time_end', 10)->nullable();
            $t->string('task_type', 50)->nullable();
            $t->string('status', 50)->nullable();
            $t->string('status_label', 100)->nullable();
            $t->string('delay_category', 100)->nullable();
            $t->string('delay_reason', 255)->nullable();
            $t->string('kra', 50)->nullable();
            $t->string('kpa', 50)->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('SYEAR', 10)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->string('visibility', 20)->nullable();
            $t->string('approve_status', 30)->nullable();
            $t->timestamp('approved_on')->nullable();
            $t->string('approve_remarks', 255)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task_management_statuses', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('category');
            $t->boolean('active')->default(true);
        });
        Schema::create('task_management_backlog_items', function ($t) {
            $t->id();
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status', 20)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('task_management_idempotency_keys', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('idempotency_key', 191);
            $t->unsignedBigInteger('task_id');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('academic_year', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 10);
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // The real migration builds task_links (its unique keys are the ones that ship).
        (include base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();

        DB::table('academic_year')->insert(['sub_institute_id' => self::ORG, 'syear' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31']);
    }

    /** A person of an organisation; active (status 1) and not deleted unless said otherwise. @param array<string, mixed> $over */
    protected function finish7User(int $id, string $first, array $over = []): int
    {
        DB::table('tbluser')->insert($over + [
            'id' => $id, 'user_name' => strtolower($first), 'first_name' => $first, 'last_name' => 'Tester', 'sub_institute_id' => self::ORG, 'status' => 1, 'deleted_at' => null,
        ]);

        return $id;
    }

    /** A department of an organisation. @param array<string, mixed> $over */
    protected function finish7Department(string $name, ?int $head, array $over = []): int
    {
        return (int) DB::table('hrms_departments')->insertGetId($over + ['sub_institute_id' => self::ORG, 'department' => $name, 'head_user_id' => $head, 'status' => 1, 'deleted_at' => null]);
    }

    /** The journey rows of this world, task by task, in template order. @return list<object> */
    protected function finish7Tasks(int $journeyId): array
    {
        return DB::table('talent_onboarding_tasks')->where('journey_id', $journeyId)->orderBy('sort_order')->get()->all();
    }

    protected function tearDownFinish7World(): void
    {
        LinkedTaskService::forgetTableCache();
        $this->tearDownOnboardingWorld();
    }
}
