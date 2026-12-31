<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Definition\DefinitionValidator;
use App\Domain\Automation\Engine\RunExecutor;
use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CompetencyProvider;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Automation\Registry\Providers\HrmsProvider;
use App\Domain\Automation\Registry\Providers\LmsProvider;
use App\Domain\Automation\Service\Templates;
use App\Domain\Automation\Service\AutomationInvalid;
use App\Domain\Automation\Service\AutomationService;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The HR, Competency and Learning modules joining the engine (CONTRACT.md section 9): one class each, listed in config/automation.php, and nothing in the
 * engine edited for them. Every event payload used here was read from the code that records it; every expected sentence is written by hand.
 *
 * The world's frozen clock is Monday 14 Dec 2026, 10:00 UTC.
 */
class ModuleProvidersTest extends TestCase
{
    use BuildsAutomationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        $this->buildTaskTables();
        ProviderRegistry::useProviders([new CoreProvider(), new HrmsProvider(), new CompetencyProvider(), new LmsProvider()]);

        // The two tables App\Services\Lms\EnrolmentWriter reads and writes (columns as the writer uses them).
        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->string('display_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('status', 20)->default('enrolled');
            $t->date('start_date');
            $t->date('end_date')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $payload */
    private function happen(string $type, string $entity, int $entityId, array $payload, int $tenant = self::T): int
    {
        return app(EventRecorder::class)->record($type, $tenant, $entity, $entityId, null, $payload, null, null, null, null, null, $this->now->subMinutes(2)->format('Y-m-d H:i:s.v'));
    }

    /** A workflow made from a shipped template, switched on, as the builder would make it. */
    private function fromTemplate(string $key, array $over = []): int
    {
        $template = (new Templates(ProviderRegistry::shared()))->find($key, 'Asia/Kolkata');
        $this->assertNotNull($template, $key);

        return $this->workflow($template['definition'], $over + ['name' => $template['name'], 'module' => $template['module'], 'scope_type' => $template['scope_type']]);
    }

    private function go(int $runId): string
    {
        $executor = new RunExecutor(ProviderRegistry::shared());

        return $executor->execute($executor->claim($runId, Utc::now()), Utc::now()->addSeconds(30));
    }

    // ─── what the modules declare ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_module_declares_its_moments_and_learning_declares_its_one_step(): void
    {
        $catalogue = ProviderRegistry::shared()->catalogue();
        $triggers = collect($catalogue['triggers'])->keyBy('type');

        $this->assertEqualsCanonicalizing(['assessment.completed', 'capability.course_gap_flagged', 'certification.expiring', 'development_plan.overdue', 'employee.hired', 'learning.assignment_due_soon'], $triggers->keys()->all());
        $this->assertSame(
            ['employee.hired' => true, 'capability.course_gap_flagged' => false, 'certification.expiring' => true, 'learning.assignment_due_soon' => true, 'assessment.completed' => true],
            $triggers->map(fn ($t) => $t['has_subject'])->only(['employee.hired', 'capability.course_gap_flagged', 'certification.expiring', 'learning.assignment_due_soon', 'assessment.completed'])->all(),
            'a gap is about a group, so only role and organisation workflows may listen for it; the rest are about one person',
        );
        $this->assertSame(['hrms', 'competency', 'competency', 'lms', 'lms'], [$triggers['employee.hired']['module'], $triggers['capability.course_gap_flagged']['module'], $triggers['certification.expiring']['module'], $triggers['learning.assignment_due_soon']['module'], $triggers['assessment.completed']['module']]);

        $enrol = collect($catalogue['actions'])->firstWhere('key', 'lms.enrol');
        $this->assertSame(['lms', 'targets'], [$enrol['module'], $enrol['affects']]);
        $course = collect($enrol['params'])->firstWhere('key', 'course_id');
        $this->assertSame(['id', 'lms.course', true], [$course['type'], $course['pick'], $course['required']], 'the builder is told WHAT the id picks, so it draws a list of courses and not a box for a number');
        $this->assertEqualsCanonicalizing(['competency', 'hrms', 'lms', 'platform'], $catalogue['modules']);
    }

    public function test_every_shipped_template_is_offered_once_its_module_is_installed_and_saves_without_an_edit(): void
    {
        $templates = collect((new Templates(ProviderRegistry::shared()))->all('Asia/Kolkata'))->keyBy('key');

        $this->assertEqualsCanonicalizing(
            ['personal.reminder', 'personal.recurring_task', 'department.weekly_review', 'hr.new_hire_welcome', 'capability.gap_review', 'competency.plan_overdue_follow_up', 'lms.manager_course_due'],
            $templates->keys()->all(),
        );
        foreach ($templates as $key => $template) {
            $result = (new DefinitionValidator(ProviderRegistry::shared()))->validate($template['definition'], $template['scope_type'], 'Asia/Kolkata');
            $this->assertSame([], $result['errors'], $key);
        }

        // Without the module's provider the template is never shown broken.
        ProviderRegistry::useProviders([new CoreProvider()]);
        $this->assertEqualsCanonicalizing(['personal.reminder', 'personal.recurring_task', 'department.weekly_review'], collect((new Templates(ProviderRegistry::shared()))->all('Asia/Kolkata'))->pluck('key')->all());
    }

    // ─── each template, through the real clock ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_new_joiner_gives_hr_a_task_naming_them_and_tells_their_manager(): void
    {
        $hr = $this->person('hr_manager');
        $manager = $this->person('manager', [], self::T, ['first_name' => 'Meera', 'last_name' => 'Shah']);
        $hire = $this->person('employee', [], self::T, ['first_name' => 'Ravi', 'last_name' => 'Patel', 'reporting_manager_id' => $manager['id']]);
        $id = $this->fromTemplate('hr.new_hire_welcome');
        $this->happen('employee.hired', 'employee', $hire['id'], ['email' => 'ravi@example.org', 'department_id' => 3, 'jobrole_id' => 9]);

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['events']['runs']);
        $run = DB::table(Tables::RUN)->where('automation_id', $id)->first();
        $this->assertSame([Status::RUN_SUCCEEDED, $hire['id'], 'event'], [$run->status, (int) $run->subject_user_id, $run->trigger_kind], 'the run is about the person who joined');
        $task = DB::table('task')->first();
        $this->assertSame([$hr['id'], 'Prepare the first week for Ravi Patel', '2026-12-16'], [(int) $task->task_allocated_to, $task->task_title, $task->task_date]);
        $notice = DB::table('g2g_notification')->first();
        $this->assertSame([$manager['id'], 'Ravi Patel is joining your team', 'Please plan their first week.'], [(int) $notice->user_id, $notice->subject, $notice->body]);
        $this->assertSame(1, DB::table('g2g_notification')->count(), 'the new joiner is not told about their own welcome');
    }

    public function test_a_joiner_with_no_manager_recorded_gets_their_hr_task_and_the_run_says_exactly_why_the_second_step_could_not_happen(): void
    {
        $this->person('hr_manager');
        $hire = $this->person('employee');
        $id = $this->fromTemplate('hr.new_hire_welcome');
        $this->happen('employee.hired', 'employee', $hire['id'], ['email' => 'x@example.org']);

        (new Tick())->run();

        $run = DB::table(Tables::RUN)->where('automation_id', $id)->first();
        $steps = DB::table(Tables::STEP)->where('run_id', $run->id)->orderBy('position')->pluck('status', 'step_key')->all();
        $this->assertSame(Status::RUN_FAILED, $run->status);
        $this->assertSame('That person has no reporting manager recorded, so there is no one to reach.', $run->reason);
        $this->assertSame(['hr_task' => 'succeeded', 'tell_manager' => 'failed'], $steps, 'the first step stands; the second fails in a sentence, not a stack trace');
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_a_skill_gap_with_no_course_gives_hr_a_task_with_the_skill_and_the_number_of_people(): void
    {
        $hr = $this->person('hr_manager');
        $id = $this->fromTemplate('capability.gap_review');
        $this->happen('capability.course_gap_flagged', 'capability_course_request', 5, ['request_id' => 5, 'competency_id' => 11, 'competency_name' => 'Data analysis', 'required_proficiency' => 3, 'affected_count' => 12, 'is_mandatory' => true, 'example_user_id' => 99]);

        (new Tick())->run();

        $run = DB::table(Tables::RUN)->where('automation_id', $id)->first();
        $this->assertSame([Status::RUN_SUCCEEDED, null], [$run->status, $run->subject_user_id], 'a gap is about a group: the run has no one person as its subject');
        $task = DB::table('task')->first();
        $this->assertSame(
            [$hr['id'], 'Find a course for Data analysis', '12 people need this skill and no course covers it yet.', '2026-12-21'],
            [(int) $task->task_allocated_to, $task->task_title, $task->task_description, $task->task_date],
        );
    }

    public function test_a_course_due_soon_tells_the_learners_manager_in_the_learners_name(): void
    {
        $manager = $this->person('manager');
        $learner = $this->person('employee', [], self::T, ['first_name' => 'Ravi', 'last_name' => 'Patel', 'reporting_manager_id' => $manager['id']]);
        $this->fromTemplate('lms.manager_course_due');
        $this->happen('learning.assignment_due_soon', 'lms_assignment', 7, [
            'assignment_id' => 7, 'user_id' => $learner['id'], 'course_id' => 50, 'course_name' => 'Fire safety', 'due_date' => '2026-12-17', 'days_remaining' => 3, 'window_days' => 3, 'assignment_type' => 'mandatory',
        ]);

        (new Tick())->run();

        $notice = DB::table('g2g_notification')->first();
        $this->assertSame([$manager['id'], 'Ravi Patel: Fire safety is due in 3 days', 'It is due on 2026-12-17.'], [(int) $notice->user_id, $notice->subject, $notice->body]);
        $this->assertSame(1, DB::table('g2g_notification')->count());
    }

    public function test_an_event_from_another_organisation_starts_nothing(): void
    {
        $this->person('hr_manager');
        $id = $this->fromTemplate('hr.new_hire_welcome');
        $otherHire = $this->person('employee', [], self::T2);
        $this->happen('employee.hired', 'employee', $otherHire['id'], ['email' => 'x@example.org'], self::T2);

        (new Tick())->run();

        $this->assertSame(0, DB::table(Tables::RUN)->where('automation_id', $id)->count());
        $this->assertSame(0, DB::table('task')->count());
    }

    // ─── lms.enrol ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function course(int $tenant = self::T): int
    {
        return (int) DB::table('sub_std_map')->insertGetId(['display_name' => 'Fire safety', 'sub_institute_id' => $tenant]);
    }

    private function enrolStep(int $course, string $to = 'role:employee', ?int $days = null): array
    {
        return $this->step('enrol', 'lms.enrol', ['to' => $to, 'course_id' => $course] + ($days === null ? [] : ['due_in_days' => $days]));
    }

    public function test_a_step_puts_the_right_people_on_a_course_once_and_only_in_this_organisation(): void
    {
        $course = $this->course();
        $first = $this->person('employee');
        $second = $this->person('employee');
        $this->person('employee', [], self::T, ['status' => 0]);
        $this->person('employee', [], self::T2);
        $id = $this->workflow(['steps' => [$this->enrolStep($course, 'role:employee', 10)]], ['module' => 'lms']);

        $run = $this->queueRun($id);
        $this->assertSame('succeeded', $this->go($run));

        $rows = DB::table('lms_course_enroll')->orderBy('user_id')->get();
        $this->assertSame([$first['id'], $second['id']], $rows->pluck('user_id')->map(fn ($v) => (int) $v)->all(), 'not the disabled person, not another organisation\'s');
        foreach ($rows as $row) {
            $this->assertSame(['enrolled', $course, '2026-12-14', '2026-12-24', 1], [$row->status, (int) $row->course_id, $row->start_date, $row->end_date, (int) $row->sub_institute_id]);
        }
        $this->assertSame('2 people are on the course.', DB::table(Tables::STEP)->where('run_id', $run)->value('result'));

        $this->assertSame('succeeded', $this->go($this->queueRun($id)), 'a second run');
        $this->assertSame(2, DB::table('lms_course_enroll')->count(), 'nobody is put on the same course twice');
    }

    public function test_someone_who_already_finished_the_course_stays_finished(): void
    {
        $course = $this->course();
        $person = $this->person('employee');
        DB::table('lms_course_enroll')->insert(['user_id' => $person['id'], 'course_id' => $course, 'status' => 'completed', 'start_date' => '2026-01-05', 'sub_institute_id' => self::T]);
        $id = $this->workflow(['steps' => [$this->enrolStep($course)]], ['module' => 'lms']);

        $this->assertSame('succeeded', $this->go($this->queueRun($id)));

        $this->assertSame(['completed'], DB::table('lms_course_enroll')->pluck('status')->all(), 'the writer never moves a finished enrolment back to "enrolled"');
        $this->assertSame(1, DB::table('lms_course_enroll')->count());
    }

    public function test_a_course_from_another_organisation_fails_in_plain_words_and_puts_nobody_on_it(): void
    {
        $theirs = $this->course(self::T2);
        $this->person('employee');
        $id = $this->workflow(['steps' => [$this->enrolStep($theirs)]], ['module' => 'lms']);
        $run = $this->queueRun($id);

        $this->assertSame('failed', $this->go($run));

        $this->assertSame('That course does not exist in this organisation, so nobody was put on it.', DB::table(Tables::RUN)->where('id', $run)->value('reason'));
        $this->assertSame(0, DB::table('lms_course_enroll')->count());
    }

    public function test_preview_refuses_a_course_that_does_not_exist_in_this_organisation(): void
    {
        $admin = $this->person('administrator', ['/platform-services/workflow?module=lms' => ['view', 'add', 'edit', 'delete']]);
        $caller = new Caller($admin['id'], self::T, $admin['profile'], 'administrator');
        $definition = ['trigger' => ['kind' => 'manual'], 'steps' => [$this->enrolStep(987654321)]];

        $preview = (new AutomationService(ProviderRegistry::shared()))->preview($caller, ['scope_type' => 'tenant', 'definition' => $definition]);

        $this->assertSame(
            'That course does not exist in this organisation. Pick a course from the list.',
            $preview['problems']['steps.0.params.course_id'] ?? null,
        );
    }

    public function test_switching_on_refuses_a_course_that_does_not_exist_in_this_organisation(): void
    {
        $admin = $this->person('administrator', ['/platform-services/workflow?module=lms' => ['view', 'add', 'edit', 'delete']]);
        $caller = new Caller($admin['id'], self::T, $admin['profile'], 'administrator');
        $definition = ['trigger' => ['kind' => 'manual'], 'steps' => [$this->enrolStep(987654321)]];
        $service = new AutomationService(ProviderRegistry::shared());
        $draft = $service->create($caller, ['name' => 'Missing course', 'scope_type' => 'tenant', 'module' => 'lms', 'definition' => $definition]);

        try {
            $service->activate($caller, $draft['id']);
            $this->fail('A workflow with a course outside the organisation must not switch on.');
        } catch (AutomationInvalid $e) {
            $this->assertSame(
                'That course does not exist in this organisation. Pick a course from the list.',
                $e->errors()['steps.0.params.course_id'] ?? null,
            );
        }
    }

    public function test_who_may_use_the_step_and_on_whom_depends_on_the_scope(): void
    {
        $validator = new DefinitionValidator(ProviderRegistry::shared());
        $make = fn (string $to) => ['trigger' => ['kind' => 'manual'], 'steps' => [['key' => 'enrol', 'type' => 'lms.enrol', 'params' => ['to' => $to, 'course_id' => 5]]]];

        $this->assertSame([], $validator->validate($make('department'), 'department')['errors'], 'a department head may enrol the department');
        $this->assertArrayHasKey('steps.0.params.to', $validator->validate($make('role:employee'), 'department')['errors'], 'but not a whole role');
        $this->assertSame([], $validator->validate($make('role:employee'), 'tenant')['errors']);
        $this->assertSame(
            'A personal workflow can only remind you or give you tasks. This step belongs to another module.',
            $validator->validate($make('owner'), 'personal')['errors']['steps.0.type'],
        );
        $missing = $validator->validate(['trigger' => ['kind' => 'manual'], 'steps' => [['key' => 'enrol', 'type' => 'lms.enrol', 'params' => ['to' => 'owner']]]], 'tenant')['errors'];
        $this->assertSame('The course is needed.', $missing['steps.0.params.course_id']);
    }
}
