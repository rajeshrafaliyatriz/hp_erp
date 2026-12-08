<?php

namespace Tests\Feature;

use App\Http\Controllers\AJAXController;
use App\Http\Controllers\front_desk\taskController;
use App\Http\Controllers\lms\lmsActivityStreamController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * The OLD screens and the mobile counts that still read `task` (Docs/task-integration, audit AU1 C01-C09, B06): a task that comes from a CRM record must show up in them, and
 * an archived one must not.
 *
 * A mirrored task is "given" by the record's creator, who may since have been disabled. Three old readers joined the giver, the creator and the assignee as INNER joins on
 * `status = 1`, so such a task vanished from the report and made the edit form's loader answer 500. They only need the NAMES: LEFT joins. Four old readers had no `deleted_at` test
 * at all, so an archived task was still listed and counted. The mobile counts compared statuses with the database's collation and a different spelling than the data holds.
 *
 * The controllers are called directly (they are web/mobile endpoints behind sessions); the counts go through their real route.
 */
class OngoingLegacyReadersTest extends TestCase
{
    use OngoingCountersWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCountersWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownCountersWorld();
        parent::tearDown();
    }

    private function token(int $userId): string
    {
        return tbluserModel::find($userId)->createToken('t')->plainTextToken;
    }

    /** A task given by Dan, who has been disabled since (a record's creator who left). */
    private function taskFromADisabledGiver(): int
    {
        $id = $this->leadTask(['task_title' => 'Follow up lead: Maria']);
        DB::table('tbluser')->where('id', $this->dan)->update(['status' => 0]);

        return $id;
    }

    // ── the old task list ────────────────────────────────────────────────────────

    public function test_the_old_task_list_does_not_list_an_archived_task_and_keeps_one_whose_giver_was_disabled(): void
    {
        $live = $this->taskFromADisabledGiver();
        $archived = $this->task(['task_title' => 'Archived', 'deleted_at' => now()]);
        $high = $this->task(['task_title' => 'High today', 'task_type' => 'High', 'task_date' => date('Y-m-d')]);
        $highArchived = $this->task(['task_title' => 'High archived', 'task_type' => 'High', 'task_date' => date('Y-m-d'), 'deleted_at' => now()]);

        $request = Request::create('/task', 'GET', ['type' => 'API', 'syear' => '2025', 'user_profile_name' => 'ADMIN', 'user_id' => $this->ann, 'token' => $this->token($this->ann)]);
        $request->setLaravelSession(app('session.store'));
        $body = app(taskController::class)->index($request)->getData(true);

        $ids = array_column($body['data'], 'id');
        $this->assertContains($live, $ids, 'a task whose giver was disabled is still listed');
        $this->assertContains($high, $ids);
        $this->assertNotContains($archived, $ids);
        $this->assertNotContains($highArchived, $ids);
        $this->assertSame([$high], array_column($body['checkList'], 'id'), 'today\'s High list leaves the archived one out too');
    }

    // ── the analysis report and the edit form's loader ───────────────────────────

    public function test_the_analysis_report_still_lists_a_task_whose_giver_was_disabled(): void
    {
        $live = $this->taskFromADisabledGiver();
        $archived = $this->task(['task_title' => 'Archived', 'deleted_at' => now()]);

        $request = Request::create('/task_analysis_report', 'GET', ['type' => 'API', 'token' => $this->token($this->ann), 'sub_institute_id' => $this->T, 'syear' => '2025']);
        $rows = app(taskController::class)->taskAnalysisReport($request)->getData(true)['taskData'];

        $this->assertSame([$live], array_column($rows, 'id'), 'the report used to lose it without a trace; the archived one is not in it');
    }

    public function test_the_edit_forms_loader_finds_a_task_whose_giver_was_disabled_and_answers_404_for_one_that_is_gone(): void
    {
        $live = $this->taskFromADisabledGiver();
        $archived = $this->task(['deleted_at' => now()]);
        $session = app('session.store');
        $session->put(['sub_institute_id' => $this->T, 'user_id' => $this->ann, 'syear' => '2025', 'user_profile_name' => 'ADMIN']);
        $request = Request::create('/task/' . $live . '/edit', 'GET');
        $request->setLaravelSession($session);

        $view = app(taskController::class)->edit($request, $live);

        $this->assertSame('Follow up lead: Maria', $view->getData()['data']['task_title'], 'it used to read $result[0] of an empty list and answer 500');

        $this->expectException(NotFoundHttpException::class);
        app(taskController::class)->edit($request, $archived);
    }

    // ── the employee task list of the AJAX controller ────────────────────────────

    public function test_the_ajax_employee_task_list_is_this_organisations_and_leaves_out_the_archived(): void
    {
        $mine = $this->task(['task_title' => 'Mine']);
        $this->task(['task_title' => 'Archived', 'deleted_at' => now()]);
        $this->task(['task_title' => 'Another organisation', 'sub_institute_id' => $this->OTHER_T]);

        $request = Request::create('/getUsersMappings', 'GET', ['token' => $this->token($this->admin), 'user_id' => $this->ann, 'getType' => 'tasks']);
        $result = app(AJAXController::class)->getUsersMappings($request);

        $this->assertSame([$mine], $result['data']->pluck('task_id')->map(fn ($i) => (int) $i)->all());
    }

    // ── the old Activity Stream ──────────────────────────────────────────────────

    public function test_the_old_activity_stream_readers_skip_an_archived_task(): void
    {
        $live = $this->task(['task_date' => '2026-12-20', 'observation_point' => 'Check the file']);
        $archived = $this->task(['task_date' => '2026-12-21', 'observation_point' => 'Check the file', 'deleted_at' => now()]);
        $stream = app(lmsActivityStreamController::class);

        $assigned = array_column($stream->getTaskAssigned($this->T, '2025', '2026-12-08', $this->ann, null, null, 'upcoming'), 'id');
        $observed = array_column($stream->getObserverAssigned($this->T, '2025', '2026-12-08', $this->ann, null, null, 'upcoming'), 'id');

        $this->assertSame([$live], $assigned);
        $this->assertSame([$live], $observed);
    }

    public function test_the_activity_stream_page_shows_a_dash_for_a_task_with_no_date_instead_of_today(): void
    {
        // The page extends the site layout, which needs a whole session; only the task rows are under test, so a bare layout stands in.
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'b2b-layout-' . uniqid();
        File::makeDirectory($dir);
        File::put($dir . DIRECTORY_SEPARATOR . 'layout.blade.php', "@yield('content')");
        View::getFinder()->prependLocation($dir);

        try {
            $row = (object) ['id' => 7, 'task_title' => 'Look after customer: ABC', 'task_date' => null, 'created_at' => null, 'status' => 'PENDING', 'task_user_name' => 'Ann', 'allocatedUser' => 'Ann', 'allocatedBy' => 'Dan', 'image' => null];
            $html = view('lms.newActivityStream', ['data' => ['todaytitle' => 'Today', 'checkList' => [], 'recent' => [], 'upcoming' => ['taskAssigned' => [$row]], 'today' => ['taskAssigned' => [$row]]]])->render();
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertStringContainsString('<a href="" class="startDate">-</a>', $html, 'no date shows a dash');
        $this->assertStringNotContainsString(now()->format('d-m-Y'), $html, 'and never today\'s date (Carbon::parse(null) is now)');
    }

    // ── the mobile counts ────────────────────────────────────────────────────────

    public function test_the_mobile_counts_count_each_status_spelling_in_its_bucket_and_leave_out_the_archived_and_a_responsibility(): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('MONTH', fn ($d) => (int) substr((string) $d, 5, 2), 1);
        $pdo->sqliteCreateFunction('MONTHNAME', fn ($d) => date('F', strtotime((string) $d)), 1);
        $this->task(['status' => 'PENDING']);
        $this->task(['status' => 'IN-PROGRESS']);
        $this->task(['status' => 'IN PROGRESS']);
        $this->task(['status' => 'COMPLETED']);
        $this->task(['status' => 'ON HOLD']);
        $this->task(['status' => 'PENDING', 'deleted_at' => now()]);
        $this->ongoingTask();

        $daily = $this->withHeaders($this->as($this->ann))->getJson('/api/tasks/daily')->assertOk()->json('data');
        $this->assertSame(5, $daily['count'], 'the archived task and the responsibility are not counted');

        $counts = $this->withHeaders($this->as($this->ann))->getJson('/api/tasks/counts')->assertOk()->json('data.daily');
        $this->assertSame(5, $counts['count']);
        $day = $counts['date_wise_counts'][0];
        $this->assertSame(1, $day['Pending'], 'PENDING is the Pending bucket (it used to stay 0 while the total grew)');
        $this->assertSame(2, $day['In Progress'], 'both spellings');
        $this->assertSame(1, $day['Completed']);
        $this->assertSame(1, $day['On Hold']);
        $this->assertSame(5, $day['total']);
    }
}
