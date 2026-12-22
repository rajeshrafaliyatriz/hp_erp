<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TaskManagement\CalendarController;
use App\Services\TaskManagement\CalendarFeedService;
use App\Services\TaskManagement\CalendarVisibilityService;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A CRM event that has a linked task is drawn ONCE on the Task Calendar feed: as the task (Docs/task-integration/CONTRACT.md C2, "Calendar dedupe").
 *
 * What must hold: with linked tasks on, an event whose task is alive, of this school year, inside the requested dates and visible to the viewer is left out of the feed; in every
 * other case (no link, a deleted task, a task on another date or in another year, a task the viewer may not see, another organisation's link, the switch off) the event stays, so it can
 * never vanish without its task appearing in its place. Only the feed changes: the CRM record's Schedule tab does not read this class.
 */
class CalendarFeedLinkedEventsTest extends TestCase
{
    use CrmAssignmentMirrorFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMirrorWorld();

        foreach (['hrms_departments', 'task_management_project_tasks', 'task_management_milestones', 'task_management_workstream_checkpoints', 'task_management_workstreams'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('hrms_departments', function (Blueprint $t) {
            $t->id();
            $t->string('department')->nullable();
        });
        Schema::create('task_management_project_tasks', function (Blueprint $t) {
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('project_id');
        });
        Schema::create('task_management_projects', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('syear', 10)->nullable();
        });
        Schema::create('task_management_milestones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->string('name');
            $t->date('target_date');
            $t->string('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 10);
        });
        Schema::create('task_management_workstreams', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('owner_id')->nullable();
        });
        Schema::create('task_management_workstream_checkpoints', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('workstream_id');
            $t->string('name');
            $t->date('target_date')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownMirrorWorld();
        parent::tearDown();
    }

    /** A feed for the test organisation's school year 2025 and the week of 8-14 Dec 2026. @param list<int>|null $visible null = the viewer sees everybody */
    private function feed(?array $visible = null, int $viewer = 28): array
    {
        $visibility = new class($visible) extends CalendarVisibilityService {
            public function __construct(private ?array $ids)
            {
            }

            public function visibleOwnerIds(int $viewerId, int $subInstituteId): ?array
            {
                return $this->ids;
            }
        };

        return (new CalendarFeedService($visibility))->range('2026-12-08', '2026-12-14', $viewer, $this->T, '2025');
    }

    private function kinds(array $feed): array
    {
        return array_map(fn ($e) => $e['kind'] . ':' . $e['id'], $feed);
    }

    private function event(array $over = []): int
    {
        return $this->record('task_management_calendar_events', $over + [
            'syear' => '2025', 'title' => 'Demo call', 'start_at' => '2026-12-10 10:00:00', 'end_at' => '2026-12-10 11:00:00', 'all_day' => 0, 'status' => 'Planned',
            'visibility' => 'PUBLIC', 'linked_type' => 'LEAD', 'linked_id' => 1,
        ], 'sub_institute_id', 'owner_id');
    }

    /** The task the mirror made for an event, as the mirror makes it. @param array<string,mixed> $over */
    private function linkedTask(int $event, array $over = [], ?int $tenant = null): int
    {
        $task = (int) DB::table('task')->insertGetId($over + [
            'task_title' => 'Demo call', 'task_date' => '2026-12-10', 'status' => 'PENDING', 'task_allocated_to' => 28, 'sub_institute_id' => $this->T, 'SYEAR' => '2025',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('task_links')->insert(['sub_institute_id' => $tenant ?? $this->T, 'task_id' => $task, 'source_type' => 'calendar_event', 'source_id' => $event, 'created_at' => now(), 'updated_at' => now()]);

        return $task;
    }

    public function test_an_event_with_a_linked_task_is_drawn_once_as_the_task(): void
    {
        $event = $this->event();
        $task = $this->linkedTask($event);

        $kinds = $this->kinds($this->feed());

        $this->assertContains("TASK:{$task}", $kinds, 'the task is on the calendar');
        $this->assertNotContains("EVENT:{$event}", $kinds, 'and its event is not drawn on top of it');
    }

    public function test_with_the_switch_off_the_feed_is_what_it_always_was(): void
    {
        $event = $this->event();
        $task = $this->linkedTask($event);
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $kinds = $this->kinds($this->feed());

        $this->assertContains("EVENT:{$event}", $kinds);
        $this->assertContains("TASK:{$task}", $kinds);
    }

    public function test_an_event_with_no_link_stays(): void
    {
        $event = $this->event();
        $other = $this->event(['title' => 'Other']);
        $this->linkedTask($other);

        $kinds = $this->kinds($this->feed());

        $this->assertContains("EVENT:{$event}", $kinds);
        $this->assertNotContains("EVENT:{$other}", $kinds);
    }

    public function test_an_event_whose_task_would_not_be_drawn_stays(): void
    {
        $deleted = $this->event(['title' => 'Task deleted']);
        $this->linkedTask($deleted, ['deleted_at' => now()]);
        $otherDay = $this->event(['title' => 'Task on another date']);
        $this->linkedTask($otherDay, ['task_date' => '2026-12-30']);
        $otherYear = $this->event(['title' => 'Task in another school year']);
        $this->linkedTask($otherYear, ['SYEAR' => '2024']);
        $otherTenant = $this->event(['title' => 'Link of another organisation']);
        $this->linkedTask($otherTenant, ['sub_institute_id' => $this->OTHER], $this->OTHER);
        // Even a link row that names another organisation but points at one of OUR tasks (a corrupt row) is not this organisation's link.
        $misfiled = $this->event(['title' => 'Misfiled link']);
        $this->linkedTask($misfiled, [], $this->OTHER);

        $kinds = $this->kinds($this->feed());

        foreach ([$deleted, $otherDay, $otherYear, $otherTenant, $misfiled] as $event) {
            $this->assertContains("EVENT:{$event}", $kinds, 'the event must not vanish without its task appearing in its place');
        }
    }

    public function test_an_event_stays_when_the_viewer_may_not_see_its_task(): void
    {
        // The event is owner 28's; the task was handed on to 35, whom this viewer (28, who sees only 28 and 29) cannot see.
        $handedOn = $this->event(['title' => 'Task handed on']);
        $this->linkedTask($handedOn, ['task_allocated_to' => 35]);
        // A private task of owner 29 is invisible to everyone else too.
        $private = $this->event(['title' => 'Private task', 'owner_id' => 29]);
        $this->linkedTask($private, ['task_allocated_to' => 29, 'visibility' => 'PRIVATE']);
        $visible = $this->event(['title' => 'Visible task']);
        $visibleTask = $this->linkedTask($visible);

        $kinds = $this->kinds($this->feed([28, 29], 28));

        $this->assertContains("EVENT:{$handedOn}", $kinds);
        $this->assertContains("EVENT:{$private}", $kinds);
        $this->assertNotContains("EVENT:{$visible}", $kinds);
        $this->assertContains("TASK:{$visibleTask}", $kinds);
    }

    public function test_only_a_link_made_for_an_event_hides_an_event(): void
    {
        $event = $this->event(['title' => 'Event number N']);
        // A support ticket whose number is the same as the event's: its task is the ticket's, not the event's.
        $task = (int) DB::table('task')->insertGetId(['task_title' => 'Ticket task', 'task_date' => '2026-12-10', 'status' => 'PENDING', 'task_allocated_to' => 28, 'sub_institute_id' => $this->T, 'SYEAR' => '2025']);
        DB::table('task_links')->insert(['sub_institute_id' => $this->T, 'task_id' => $task, 'source_type' => 'ticket', 'source_id' => $event, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertContains("EVENT:{$event}", $this->kinds($this->feed()));
    }

    public function test_an_event_a_person_made_themselves_without_any_link_is_not_touched(): void
    {
        $project = $this->event(['title' => 'Sprint review', 'linked_type' => 'PROJECT', 'linked_id' => 3]);

        $this->assertContains("EVENT:{$project}", $this->kinds($this->feed()));
    }

    public function test_the_crm_records_schedule_tab_does_not_read_the_feed(): void
    {
        // CalendarController::linkedEvents is the Schedule tab's endpoint: it reads the events table for one record and never calls the feed, so every event of the record stays listed.
        $method = new \ReflectionMethod(CalendarController::class, 'linkedEvents');
        $lines = file($method->getFileName());
        $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $this->assertStringContainsString("DB::table('task_management_calendar_events')", $body);
        $this->assertStringNotContainsString('feed->', $body);
        $this->assertStringNotContainsString('CalendarFeedService', $body);
    }
}
