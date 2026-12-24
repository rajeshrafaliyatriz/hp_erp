<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\LabelRegistry;
use App\Services\Events\EventRecorder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE COVERAGE FLOOR: one line for a successful change request that wrote nothing of its own, and silence in every other case.
 */
class AuditChangeFloorTest extends TestCase
{
    use CreatesEventStore;

    private const TASKS = 'App\\Http\\Controllers\\Api\\TaskManagement\\TaskController@updateStatus';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createEventStoreTable();
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        DB::table('tbluser')->insert(['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => 1]);

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        // These tests are about the GENERIC floor line; the route declarations (their own tests: AuditRouteDeclarationTest) would otherwise answer for the routes the real application declared.
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'off', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    private function request(string $method, string $uri, string $action, bool $token = true): Request
    {
        $request = Request::create('/' . $uri, $method);

        if ($token) {
            $request->headers->set('Authorization', 'Bearer 1|secret');
        }

        $pattern = preg_replace('#/\d+#', '/{id}', $uri);
        // The router sets `controller` for a controller route (that is what getActionName() reports); a bare `uses` would read as a closure.
        $route = new Route($method, $pattern, ['uses' => $action, 'controller' => $action]);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        return $request;
    }

    private function floor(Request $request, int $status = 200): ?int
    {
        return ChangeFloor::afterResponse($request, new Response('', $status), ['user_id' => 145, 'sub_institute_id' => 1]);
    }

    public function test_a_change_with_no_event_of_its_own_gets_one_readable_line(): void
    {
        $id = $this->floor($this->request('POST', 'api/tasks/12/status', self::TASKS));

        $this->assertNotNull($id);
        $e = DB::table('g2g_event')->first();
        $this->assertSame('http.change', $e->type);
        $this->assertSame('task', $e->module);
        $this->assertSame('activity', $e->tier);
        $this->assertSame('partial', $e->data_quality, 'the values were not recorded, and the row says so');
        $this->assertSame('Milan Baldaniya made a change in Task Management: Update status', $e->summary);
        $this->assertSame(12, (int) $e->entity_id);
        $this->assertSame('task', $e->entity_type);
        $this->assertSame(145, (int) $e->actor_id);
    }

    public function test_reports_tests_and_previews_are_reads_and_real_changes_are_not(): void
    {
        $read = ['form16Report', 'monthlyPayrollReport', 'show_question_wise_report', 'leaveReportShow', 'payrollBankWiseReport', 'testConnection', 'test', 'check', 'checkConnection',
            'preview', 'previewFile', 'drilldown', 'simulate', 'report', 'listByStatus', 'search', 'downloadFile', 'exportUsers', 'printSlip'];
        $change = ['store', 'update', 'destroy', 'approve', 'checkIn', 'checkOut', 'confirmPreview', 'cancelPreview', 'storeReport', 'saveReport', 'updateStatus', 'bulkReview',
            'importUsers', 'storeBlueprint', 'regenerate', 'send', 'assign', 'recordSalaryPayment'];

        foreach ($read as $method) {
            $this->assertTrue(ChangeFloor::readsOnly('App\\Http\\Controllers\\X\\YController@' . $method), $method . ' reads');
        }
        foreach ($change as $method) {
            $this->assertFalse(ChangeFloor::readsOnly('App\\Http\\Controllers\\X\\YController@' . $method), $method . ' changes');
        }
        $this->assertFalse(ChangeFloor::readsOnly('Closure'), 'a closure route is judged by its path only');
    }

    public function test_a_create_names_the_record_the_application_answered_with(): void
    {
        $request = $this->request('POST', 'api/leave/holidays', 'App\\Http\\Controllers\\Api\\Leave\\HolidayApiController@store');
        ChangeFloor::afterResponse($request, new Response('{"status":1,"data":{"id":77}}', 201), ['user_id' => 145, 'sub_institute_id' => 1]);

        $this->assertSame(77, (int) DB::table('g2g_event')->where('type', 'http.change')->value('entity_id'));
        $this->assertSame('holiday', DB::table('g2g_event')->where('type', 'http.change')->value('entity_type'));
    }

    public function test_silence_when_the_request_already_wrote_its_own_event_or_failed_or_only_reads(): void
    {
        // its own event
        app(EventRecorder::class)->record('leave.decided', 1, 'user', 77, 145, ['decision' => 'approved']);
        $this->assertNull($this->floor($this->request('POST', 'api/tasks/12/status', self::TASKS)));

        // a refused or failed change, a read, a POST that only searches, a request with no token
        AuditContext::beginRequest();
        $this->assertNull($this->floor($this->request('POST', 'api/tasks/12/status', self::TASKS), 422));
        $this->assertNull($this->floor($this->request('GET', 'api/tasks/12/status', self::TASKS)));
        $this->assertNull($this->floor($this->request('POST', 'api/tasks/search', 'App\\Http\\Controllers\\Api\\TaskManagement\\TaskController@search')));
        $this->assertNull($this->floor($this->request('POST', 'api/tasks/list-by-status', 'App\\Http\\Controllers\\Api\\TaskManagement\\TaskController@listByStatus')));
        $this->assertNull($this->floor($this->request('POST', 'api/tasks/12/status', self::TASKS, false)));
        $this->assertSame(1, DB::table('g2g_event')->count(), 'only the writer\'s own event exists');
    }

    public function test_the_off_switch_and_the_words(): void
    {
        config(['audit.floor.mode' => 'off']);
        $this->assertNull($this->floor($this->request('POST', 'api/tasks/12/status', self::TASKS)));

        $this->assertSame(['LeaveRequest', 'Approve leave request'], ChangeFloor::describe('App\\Http\\Controllers\\Api\\Leave\\LeaveRequestController@approve', 'api/leave/1/approve'));
        $this->assertSame(['Holiday', 'Create holiday'], ChangeFloor::describe('App\\Http\\Controllers\\Api\\Leave\\HolidayApiController@store', 'api/leave/holidays'));
        $this->assertSame(['Lead', 'Create lead'], ChangeFloor::describe('App\\Http\\Controllers\\Api\\Crm\\LeadController@store', 'api/crm/leads'));
        $this->assertSame(['Lead', 'Delete lead'], ChangeFloor::describe('App\\Http\\Controllers\\Api\\Crm\\LeadController@destroy', 'api/crm/leads/{id}'));
        $this->assertSame('crm', ChangeFloor::moduleOf('App\\Http\\Controllers\\Api\\Crm\\LeadController@store', 'api/crm/leads'));
        $this->assertSame('widgets', ChangeFloor::moduleOf('App\\Http\\Controllers\\Api\\Widgets\\WidgetController@store', 'api/widgets'));
        $this->assertTrue(ChangeFloor::skippedPath('api/audit/export'));
        $this->assertTrue(ChangeFloor::skippedPath('api/auth/password-reset'));
        $this->assertFalse(ChangeFloor::skippedPath('api/tasks/12/status'));
    }
}
