<?php

namespace Tests\Feature;

use App\Http\Middleware\MirrorCrmAssignments;
use App\Models\auth\tbluserModel;
use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use App\Services\TaskManagement\LinkedTaskService;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * "A CRM record was just given to somebody": the terminable middleware makes the task right after the write succeeds, and can never fail or slow the user's own request.
 *
 * What must hold: it is on the api group; it acts only after a successful write (never a GET, never a refusal or a server error), only on the CRM / GTM / outreach paths, only for the
 * caller's own organisation (from the token), only on rows changed in the last few seconds, and only while the switch is on; and whatever goes wrong inside it is reported and
 * swallowed.
 */
class CrmAssignmentMirrorMiddlewareTest extends TestCase
{
    use CrmAssignmentMirrorFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMirrorWorld();

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownMirrorWorld();
        parent::tearDown();
    }

    private function bearer(int $userId = 28): string
    {
        return tbluserModel::find($userId)->createToken('t')->plainTextToken;
    }

    /** Run the middleware the way the framework does: handle() before the controller, terminate() after the response. */
    private function through(string $method, string $uri, int $status = 200, ?string $token = null, ?Closure $controller = null): Response
    {
        $request = Request::create($uri, $method);
        if ($token !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }
        $middleware = new MirrorCrmAssignments();
        $response = $middleware->handle($request, function () use ($status, $controller) {
            if ($controller) {
                $controller();
            }

            return new Response('', $status);
        });
        // The framework builds a fresh instance for terminate(): nothing may be carried on the object between the two calls.
        (new MirrorCrmAssignments())->terminate($request, $response);

        return $response;
    }

    private function lead(array $over = []): int
    {
        return $this->record('crm_leads', $over + ['lead_no' => 'LD1', 'first_name' => 'Asha', 'last_name' => 'Rao', 'lead_status' => 'New', 'converted' => 0, 'created_by' => 28]);
    }

    public function test_it_is_on_the_api_group(): void
    {
        $this->assertContains(MirrorCrmAssignments::class, app('router')->getMiddlewareGroups()['api']);
    }

    public function test_a_successful_crm_write_gives_the_new_assignee_their_task_at_once(): void
    {
        $lead = $this->lead();
        $token = $this->bearer();

        $this->through('POST', '/api/crm/leads', 201, $token);

        $task = $this->taskFor('lead', $lead);
        $this->assertNotNull($task, 'the lead given to user 28 is already a task for user 28');
        $this->assertSame(28, (int) $task->task_allocated_to);
        $this->assertSame('2025', $task->SYEAR);
    }

    public function test_every_write_verb_counts_and_every_listed_path_counts(): void
    {
        $token = $this->bearer();
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $n => $method) {
            $lead = $this->lead(['lead_no' => "V{$n}"]);
            $this->through($method, '/api/crm/leads/' . $lead, 200, $token);
            $this->assertNotNull($this->taskFor('lead', $lead), $method);
        }

        foreach (['/api/gtm/deals', '/api/signals/outreach/assign', '/api/signals/opportunities/5/promote-to-crm', '/api/signals/opportunities/5/convert-to-opportunity'] as $uri) {
            $lead = $this->lead(['lead_no' => $uri]);
            $this->through('POST', $uri, 200, $token);
            $this->assertNotNull($this->taskFor('lead', $lead), $uri);
        }
    }

    private function event(array $over = []): int
    {
        return $this->record('task_management_calendar_events', $over + [
            'syear' => '2025', 'title' => 'Demo call', 'description' => 'Walk through the product', 'start_at' => '2026-12-10 10:00:00', 'end_at' => '2026-12-10 11:00:00',
            'all_day' => 0, 'status' => 'Planned', 'visibility' => 'PUBLIC', 'linked_type' => 'LEAD', 'linked_id' => 1, 'created_by' => 28,
        ], 'sub_institute_id', 'owner_id');
    }

    public function test_a_follow_up_created_from_the_task_calendar_is_mirrored_in_the_same_request(): void
    {
        $token = $this->bearer();
        $event = null;

        // The Task Calendar's own route, not one under api/crm: the controller writes the event, the middleware then makes its owner's task.
        $this->through('POST', '/api/task-management/calendar/events', 201, $token, function () use (&$event) {
            $event = $this->event(['owner_id' => 35]);
        });

        $task = $this->taskFor('calendar_event', $event);
        $this->assertNotNull($task, 'the follow-up is already a task for its owner');
        $this->assertSame(35, (int) $task->task_allocated_to);
        $this->assertSame('2026-12-10', $task->task_date);
        $this->assertSame('10:00:00', $task->time_start);
    }

    public function test_every_write_route_of_the_task_calendar_counts_and_its_reads_do_not(): void
    {
        $token = $this->bearer();

        foreach ([
            ['POST', '/api/task-management/calendar/events'],
            ['PUT', '/api/task-management/calendar/events/5'],
            ['PATCH', '/api/task-management/calendar/events/5/reschedule'],
            ['DELETE', '/api/task-management/calendar/events/5'],
            ['PUT', '/api/task-management/calendar/events/5/recurrence'],
            ['POST', '/api/task-management/calendar/import'],
            ['POST', '/api/task-management/calendar/shares'],
        ] as $n => [$method, $uri]) {
            $event = $this->event(['title' => "E{$n}"]);
            $this->through($method, $uri, 200, $token);
            $this->assertNotNull($this->taskFor('calendar_event', $event), "{$method} {$uri}");
        }

        $quiet = $this->event(['title' => 'Quiet']);
        foreach (['/api/task-management/calendar/feed', '/api/task-management/calendar/events/5', '/api/task-management/calendar/export.ics'] as $uri) {
            $this->through('GET', $uri, 200, $token);
        }
        foreach ([401, 403, 404, 422, 500] as $status) {
            $this->through('POST', '/api/task-management/calendar/events', $status, $token);
        }
        $this->assertNull($this->taskFor('calendar_event', $quiet), 'a read, and a write that failed, made nothing');
    }

    public function test_the_rest_of_task_management_is_still_left_alone(): void
    {
        $this->lead();
        $token = $this->bearer();

        foreach (['/api/task-management/my-tasks', '/api/task-management/projects', '/api/task-management/calendarx/events', '/api/task-management/calendar'] as $uri) {
            $this->through('POST', $uri, 200, $token);
        }

        $this->assertSame(0, DB::table('task')->count());
    }

    public function test_a_read_does_nothing(): void
    {
        $this->lead();

        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $this->through($method, '/api/crm/leads', 200, $this->bearer());
        }

        $this->assertSame(0, DB::table('task')->count());
    }

    public function test_a_refused_or_failed_write_does_nothing(): void
    {
        $this->lead();
        $token = $this->bearer();

        foreach ([302, 401, 403, 404, 409, 422, 429, 500, 503] as $status) {
            $this->through('POST', '/api/crm/leads', $status, $token);
        }

        $this->assertSame(0, DB::table('task')->count(), 'a write that did not succeed made nobody a task');
    }

    public function test_other_paths_do_nothing(): void
    {
        $this->lead();
        $token = $this->bearer();

        foreach (['/api/task-management/my-tasks', '/api/signals/opportunities/5/review', '/api/hrms/leave', '/crm/leads', '/api/gtm', '/api/crmx/leads'] as $uri) {
            $this->through('POST', $uri, 200, $token);
        }

        $this->assertSame(0, DB::table('task')->count());
    }

    public function test_it_does_nothing_while_the_switch_is_off(): void
    {
        $this->lead();
        $token = $this->bearer();
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $this->through('POST', '/api/crm/leads', 201, $token);

        $this->assertSame(0, DB::table('task')->count());
        $this->assertSame(0, DB::table('task_links')->count());
    }

    public function test_with_the_switch_off_it_does_not_even_look_the_caller_up(): void
    {
        $this->lead();
        $token = $this->bearer();
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->through('POST', '/api/crm/leads', 201, $token);

        $this->assertSame([], $queries, 'a switched-off installation pays nothing for this middleware: not one query');
    }

    public function test_it_looks_only_at_rows_changed_in_the_last_few_seconds(): void
    {
        $token = $this->bearer();
        $fresh = $this->lead(['lead_no' => 'FRESH', 'updated_at' => '2026-12-08 08:59:57']);
        $edge = $this->lead(['lead_no' => 'EDGE', 'updated_at' => '2026-12-08 08:59:55']);
        $stale = $this->lead(['lead_no' => 'STALE', 'updated_at' => '2026-12-08 08:59:54']);
        $yesterday = $this->lead(['lead_no' => 'OLD', 'updated_at' => '2026-12-07 09:00:00']);

        $this->through('POST', '/api/crm/leads', 201, $token);

        $this->assertNotNull($this->taskFor('lead', $fresh));
        $this->assertNotNull($this->taskFor('lead', $edge), 'five seconds before the request began is still inside');
        $this->assertNull($this->taskFor('lead', $stale), 'the scheduled sweep catches older rows, not this');
        $this->assertNull($this->taskFor('lead', $yesterday));
    }

    public function test_a_slow_request_still_finds_the_row_it_wrote(): void
    {
        $token = $this->bearer();
        $lead = $this->lead(['lead_no' => 'SLOW', 'updated_at' => '2026-12-08 09:00:00']);

        // The controller takes half a minute; the window is anchored at the START of the request, not at the moment terminate() runs.
        $this->through('POST', '/api/crm/leads', 201, $token, fn () => \Carbon\Carbon::setTestNow('2026-12-08 09:00:30'));

        $this->assertNotNull($this->taskFor('lead', $lead));
    }

    public function test_it_serves_only_the_callers_own_organisation(): void
    {
        $mine = $this->lead(['lead_no' => 'MINE']);
        $theirs = $this->lead(['lead_no' => 'THEIRS', 'sub_institute_id' => $this->OTHER, 'assigned_to' => 90, 'created_by' => 90]);

        $this->through('POST', '/api/crm/leads', 201, $this->bearer(28));

        $this->assertNotNull($this->taskFor('lead', $mine));
        $this->assertNull($this->taskFor('lead', $theirs, $this->OTHER), 'user 28 belongs to tenant 6: tenant 7 is not theirs to sweep');
    }

    public function test_a_caller_with_no_usable_token_is_ignored(): void
    {
        $this->lead();

        $this->through('POST', '/api/crm/leads', 201, null);
        $this->through('POST', '/api/crm/leads', 201, '999|notatoken');
        $this->through('POST', '/api/crm/leads', 201, $this->bearer(28) . 'x');

        $this->assertSame(0, DB::table('task')->count());
    }

    public function test_a_failure_inside_the_mirror_is_reported_and_never_reaches_the_user(): void
    {
        Exceptions::fake();
        $this->lead();
        $token = $this->bearer();
        $this->app->instance(CrmAssignmentMirror::class, new class(app(LinkedTaskService::class)) extends \stdClass {
            public function __construct($links)
            {
            }

            public function run(...$args): array
            {
                throw new \RuntimeException('the database went away');
            }
        });

        $response = $this->through('POST', '/api/crm/leads', 201, $token);

        $this->assertSame(201, $response->getStatusCode(), 'the user\'s own request was a success and stays one');
        Exceptions::assertReported(\RuntimeException::class);
    }

    public function test_the_work_happens_after_the_response_not_before_it(): void
    {
        $lead = $this->lead();
        $token = $this->bearer();
        $seenInsideTheRequest = null;

        $request = Request::create('/api/crm/leads', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $middleware = new MirrorCrmAssignments();
        $response = $middleware->handle($request, function () use (&$seenInsideTheRequest, $lead) {
            $seenInsideTheRequest = $this->taskFor('lead', $lead);

            return new Response('', 201);
        });

        $this->assertNull($seenInsideTheRequest, 'handle() itself writes no task');
        $this->assertNull($this->taskFor('lead', $lead), 'not even after the response is built: only terminate() does');
        (new MirrorCrmAssignments())->terminate($request, $response);
        $this->assertNotNull($this->taskFor('lead', $lead));
    }

    public function test_it_runs_through_the_real_router_and_the_real_api_group(): void
    {
        Route::middleware('api')->post('/api/crm/mirror-probe', function () {
            DB::table('crm_leads')->insert(['lead_no' => 'PROBE', 'first_name' => 'Probe', 'lead_status' => 'New', 'converted' => 0, 'assigned_to' => 35, 'created_by' => 28,
                'sub_institute_id' => 6, 'created_at' => now(), 'updated_at' => now()]);

            return response()->json(['status' => 1], 201);
        });
        Route::middleware('api')->post('/api/crm/mirror-probe-refused', fn () => response()->json(['status' => 0], 422));
        $token = $this->bearer(28);

        $this->withHeader('Authorization', 'Bearer ' . $token)->postJson('/api/crm/mirror-probe-refused')->assertStatus(422);
        $this->assertSame(0, DB::table('task')->count());

        $this->withHeader('Authorization', 'Bearer ' . $token)->postJson('/api/crm/mirror-probe')->assertStatus(201);

        $task = DB::table('task')->where('task_title', 'Follow up lead: Probe')->first();
        $this->assertNotNull($task, 'the lead the request created for user 35 is already their task');
        $this->assertSame(35, (int) $task->task_allocated_to);
    }
}
