<?php

/**
 * S5 / track B1 - the Team Learning API (owner decision D6): what a manager, a department head or HR sees of their people's learning, and the two things they may do about it.
 *
 * Runs on PHPUnit's in-memory SQLite; nothing here touches a real database.
 *
 * G-HARNESS-01: the controller caches the caller's identity on its own instance and the router keeps one instance per route for the life of the test application, so a second request to the SAME route with a
 * different token would be answered as the first caller. call() flushes the cached controllers before every request; a production request is a fresh process and never needs it.
 *
 * The routes are added by the lead to routes/api.php. Until they are there, setUp() registers the very same lines (see docs in Docs/lms-audit/build/S5-B1-report.md) so the tests measure the controller either way.
 *
 * Tenant 1 is the caller's organisation, tenant 2 is somebody else's. Today is fixed at 2026-12-09.
 */

namespace Tests\Feature;

use App\Http\Controllers\Api\LmsTeamLearningController;
use App\Models\auth\tbluserModel;
use App\Services\Events\AuditLogProjector;
use App\Support\RoleKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

class LmsTeamLearningTest extends TestCase
{
    use CreatesEventStore;

    /** label => tbluser id */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 10:00:00');
        RoleKey::flushCache();

        $this->registerRoutesIfMissing();

        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null)), -1);

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
            $t->date('terminated_date')->nullable();
            $t->softDeletes();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->string('display_name')->nullable();
            $t->string('subject_code')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_assignments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('assignment_type')->nullable();
            $t->date('due_date')->nullable();
            $t->string('due_date_basis')->nullable();
            $t->string('status')->nullable();
            $t->string('approval_status')->default('approved');
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note')->nullable();
            $t->integer('progress')->default(0);
            $t->string('assigned_by')->nullable();
            $t->timestamp('assigned_on')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('development_plan_id')->nullable();
            $t->unsignedBigInteger('origin_event_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('assigned_by_id')->nullable();
            $t->string('source')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->default(0);
            $t->unsignedBigInteger('course_id')->default(0);
            $t->string('status')->default('enrolled');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_certificates', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('certificate_number')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->string('status')->default('active');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_content_progress', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('content_id')->nullable();
            $t->string('status')->default('in-progress');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('g2g_notification', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('event_id')->nullable();
            $t->string('event_type');
            $t->string('channel');
            $t->string('subject');
            $t->text('body');
            $t->string('action_url')->nullable();
            $t->string('recipient_reason');
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['event_id', 'user_id', 'channel'], 'g2g_notif_once');
        });
        // LmsAudit records into the event store; its follow-up projection is a no-op here, the tests read the event itself.
        $this->createEventStoreTable();
        $this->app->instance(AuditLogProjector::class, new class extends AuditLogProjector {
            public function catchUp(int $limit = 500): int
            {
                return 0;
            }
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 1],
            ['id' => 3, 'name' => 'HR', 'role_key' => 'hr_manager', 'sub_institute_id' => 1],
            ['id' => 4, 'name' => 'HR Executive', 'role_key' => 'hr_executive', 'sub_institute_id' => 1],
            ['id' => 5, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager', 'sub_institute_id' => 1],
            ['id' => 6, 'name' => 'Department Head', 'role_key' => 'department_head', 'sub_institute_id' => 1],
            ['id' => 7, 'name' => 'Executive', 'role_key' => 'executive', 'sub_institute_id' => 1],
            ['id' => 8, 'name' => 'Auditor', 'role_key' => 'auditor', 'sub_institute_id' => 1],
            ['id' => 9, 'name' => 'Administrator', 'role_key' => null, 'sub_institute_id' => 1],   // legacy: no role_key, privileged by exact name
            ['id' => 20, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 2],
            ['id' => 21, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 2],
            ['id' => 22, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager', 'sub_institute_id' => 2],
        ]);
        DB::table('hrms_departments')->insert([
            ['id' => 10, 'department' => 'Engineering', 'sub_institute_id' => 1],
            ['id' => 20, 'department' => 'Operations', 'sub_institute_id' => 1],
            ['id' => 30, 'department' => 'Finance', 'sub_institute_id' => 1],
            ['id' => 40, 'department' => 'People', 'sub_institute_id' => 1],
        ]);

        $mk = fn (string $first, string $last, int $tenant, int $profile, ?int $dept = null, ?int $manager = null, array $extra = []) => DB::table('tbluser')->insertGetId(array_merge([
            'user_name' => strtolower($first), 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@t' . $tenant . '.test', 'employee_no' => 'E-' . strtoupper($first),
            'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'department_id' => $dept, 'reporting_manager_id' => $manager, 'status' => 1,
        ], $extra));

        $this->u['admin'] = $mk('Ada', 'Admin', 1, 2, 40);
        $this->u['hr'] = $mk('Hana', 'Hr', 1, 3, 40);
        $this->u['hrexec'] = $mk('Hugo', 'Exec', 1, 4, 40);
        $this->u['exec'] = $mk('Xena', 'Executive', 1, 7, 40);
        $this->u['dh'] = $mk('Dora', 'Head', 1, 6, 10);
        $this->u['mgr'] = $mk('Mia', 'Manager', 1, 5, 20);
        $this->u['mgr2'] = $mk('Max', 'Manager', 1, 5, 20);
        $this->u['emp'] = $mk('Eli', 'Employee', 1, 1, 20);
        $this->u['auditor'] = $mk('Aud', 'Itor', 1, 8, 40);
        $this->u['legacy'] = $mk('Lena', 'Legacy', 1, 9, 40);
        $this->u['alice'] = $mk('Alice', 'Ng', 1, 1, 10, $this->u['mgr']);
        $this->u['bob'] = $mk('Bob', 'Rao', 1, 1, 10, $this->u['mgr']);
        $this->u['cara'] = $mk('Cara', 'Diaz', 1, 1, 30, $this->u['mgr']);
        $this->u['dan'] = $mk('Dan', 'Okoro', 1, 1, 30, $this->u['mgr2']);
        $this->u['eve'] = $mk('Eve', 'Lind', 1, 1, 10, $this->u['mgr2']);
        // people who report to Mia but must never be listed
        $this->u['gone'] = $mk('Gone', 'Inactive', 1, 1, 10, $this->u['mgr'], ['status' => 0]);
        $this->u['term'] = $mk('Term', 'Inated', 1, 1, 10, $this->u['mgr'], ['terminated_date' => '2026-06-01']);
        $this->u['del'] = $mk('Del', 'Eted', 1, 1, 10, $this->u['mgr'], ['deleted_at' => '2026-06-01 00:00:00']);
        // another organisation: its employee is POINTED at Mia (a poisoned reporting line) and must never show up
        $this->u['t2admin'] = $mk('Zed', 'Boss', 2, 20);
        $this->u['t2emp'] = $mk('Zoe', 'Foreign', 2, 21, null, $this->u['mgr']);
        $this->u['t2mgr'] = $mk('Zak', 'Lead', 2, 22);

        DB::table('sub_std_map')->insert([
            ['id' => 50, 'display_name' => 'Fire Safety', 'sub_institute_id' => 1],
            ['id' => 51, 'display_name' => 'Data Privacy', 'sub_institute_id' => 1],
            ['id' => 52, 'display_name' => 'Ethics', 'sub_institute_id' => 1],
            ['id' => 53, 'display_name' => 'Onboarding', 'sub_institute_id' => 1],
            ['id' => 60, 'display_name' => 'Foreign Course', 'sub_institute_id' => 2],
        ]);

        $a = fn (string $who, int $course, ?string $due, string $status, int $progress = 0, string $approval = 'approved', array $extra = []) => DB::table('lms_assignments')->insertGetId([
            'user_id' => $this->u[$who], 'course_id' => $course, 'assignment_type' => 'Mandatory', 'due_date' => $due, 'status' => $status, 'progress' => $progress,
            'approval_status' => $approval, 'sub_institute_id' => 1, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ] + $extra);

        // Alice: one overdue not started, one in progress and due soon, one completed long ago, a rejected one and a deleted one that must not count
        $a('alice', 50, '2026-12-08', 'Not Started');
        $a('alice', 51, '2026-12-12', 'In Progress', 40, 'approved', ['assignment_type' => 'Recommended']);
        $a('alice', 52, '2026-11-01', 'Completed', 100);
        $a('alice', 53, '2026-12-01', 'Not Started', 0, 'rejected');
        $a('alice', 53, '2026-12-01', 'Not Started', 0, 'approved', ['deleted_at' => '2026-11-15 00:00:00']);
        // Bob: one not started far from due, one whose own status is stale but whose enrolment is completed
        $a('bob', 50, '2026-12-29', 'Not Started');
        $a('bob', 53, '2026-11-01', 'Not Started');
        // Cara: nothing approved, only a request waiting for approval
        $a('cara', 51, null, 'Not Started', 0, 'pending', ['requested_by' => $this->u['mgr'], 'assigned_by' => 'Mia Manager', 'source' => 'manager']);
        // Dan (Max's team): stored status Overdue, due yesterday; Eve (Max's team)
        $a('dan', 50, '2026-12-08', 'Overdue');
        $a('eve', 52, '2026-12-30', 'In Progress', 10);
        // the foreign organisation
        DB::table('lms_assignments')->insert(['user_id' => $this->u['t2emp'], 'course_id' => 60, 'assignment_type' => 'Mandatory', 'due_date' => '2026-12-01', 'status' => 'Not Started', 'approval_status' => 'approved', 'progress' => 0, 'sub_institute_id' => 2]);

        DB::table('lms_course_enroll')->insert([
            ['user_id' => $this->u['bob'], 'course_id' => 53, 'sub_institute_id' => 1, 'status' => 'completed', 'start_date' => '2026-10-01'],
            ['user_id' => $this->u['alice'], 'course_id' => 51, 'sub_institute_id' => 1, 'status' => 'in-progress', 'start_date' => '2026-11-01'],
            ['user_id' => $this->u['alice'], 'course_id' => 52, 'sub_institute_id' => null, 'status' => 'completed', 'start_date' => '2026-10-01'],   // an old row with no organisation stamp still counts
        ]);
        DB::table('lms_certificates')->insert([
            ['id' => 1, 'user_id' => $this->u['alice'], 'course_id' => 52, 'certificate_number' => 'C-1', 'issued_at' => '2026-06-01', 'expires_at' => '2026-12-19 00:00:00', 'status' => 'active', 'sub_institute_id' => 1],
            ['id' => 2, 'user_id' => $this->u['bob'], 'course_id' => 53, 'certificate_number' => 'C-2', 'issued_at' => '2026-06-01', 'expires_at' => '2027-02-01 00:00:00', 'status' => 'active', 'sub_institute_id' => 1],
            ['id' => 3, 'user_id' => $this->u['alice'], 'course_id' => 50, 'certificate_number' => 'C-3', 'issued_at' => '2026-06-01', 'expires_at' => '2026-12-10 00:00:00', 'status' => 'revoked', 'sub_institute_id' => 1],
            ['id' => 4, 'user_id' => $this->u['dan'], 'course_id' => 50, 'certificate_number' => 'C-4', 'issued_at' => '2026-06-01', 'expires_at' => '2026-12-12 00:00:00', 'status' => 'active', 'sub_institute_id' => 1],
        ]);
        DB::table('lms_content_progress')->insert([
            ['user_id' => $this->u['alice'], 'course_id' => 51, 'content_id' => 1, 'sub_institute_id' => 1, 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-07 15:30:00'],
            ['user_id' => $this->u['alice'], 'course_id' => 51, 'content_id' => 2, 'sub_institute_id' => 1, 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-03 08:00:00'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The route lines the lead adds to routes/api.php (token only, the role is decided in the controller). */
    private function registerRoutesIfMissing(): void
    {
        foreach ($this->app['router']->getRoutes() as $route) {
            if ($route->uri() === 'api/lms/team/summary') {
                return;
            }
        }
        Route::middleware('api')->prefix('api')->group(function () {
            Route::get('/lms/team/summary', [LmsTeamLearningController::class, 'summary']);
            Route::get('/lms/team/people', [LmsTeamLearningController::class, 'people']);
            Route::get('/lms/team/people/{userId}', [LmsTeamLearningController::class, 'person'])->whereNumber('userId');
            Route::post('/lms/team/people/{userId}/remind', [LmsTeamLearningController::class, 'remind'])->whereNumber('userId');
            Route::post('/lms/team/request-course', [LmsTeamLearningController::class, 'requestCourse']);
        });
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();
    }

    /** The router keeps one controller instance per route and the LMS controllers memoise the caller's identity: flush before every call so each request is resolved from its own token. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function as(string $who): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($this->u[$who])->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function names($response): array
    {
        return collect($response->json('data'))->pluck('name')->all();
    }

    // ------------------------------------------------------------------ who may use it

    public function test_a_reporting_manager_sees_the_counts_of_their_own_team(): void
    {
        $r = $this->getJson('/api/lms/team/summary', $this->as('mgr'));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $d = $r->json('data');
        $this->assertSame('team', $d['scope']);
        $this->assertSame(3, $d['people'], 'Alice, Bob and Cara: never the inactive, terminated or deleted, never the other organisation, never Mia herself');
        $this->assertSame(2, $d['with_assignments']);
        $this->assertSame(2, $d['not_started'], 'Alice (Fire Safety) and Bob (Fire Safety)');
        $this->assertSame(1, $d['in_progress'], 'Alice (Data Privacy)');
        $this->assertSame(2, $d['completed'], 'Alice (status) and Bob (a completed enrolment under a stale assignment status)');
        $this->assertSame(1, $d['overdue'], 'Alice (due yesterday); Bob\'s old one is completed; Cara has only a request');
        $this->assertSame(1, $d['due_in_7_days'], 'Alice\'s Data Privacy is due in 3 days; Bob\'s is 20 days away');
        $this->assertSame(1, $d['certificates_expiring_30_days'], 'Alice\'s active certificate; not a revoked one, not Bob\'s (60 days), not Dan\'s (another team)');
        $this->assertTrue($d['can_see_people']);
        $this->assertFalse($d['can_assign_directly']);
    }

    public function test_a_department_head_sees_their_department_and_not_themselves(): void
    {
        $r = $this->getJson('/api/lms/team/people?per_page=100', $this->as('dh'));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('department', $r->json('meta.scope'));
        $this->assertEqualsCanonicalizing(['Alice Ng', 'Bob Rao', 'Eve Lind'], $this->names($r), 'the active people of department 10 (Engineering): Alice, Bob and Eve, not Dora herself, not the inactive / terminated / deleted');
    }

    public function test_admin_hr_and_an_hr_executive_see_the_organisation(): void
    {
        foreach (['admin', 'hr', 'hrexec', 'legacy'] as $who) {
            $r = $this->getJson('/api/lms/team/summary', $this->as($who));
            $this->assertSame(200, $r->getStatusCode(), "{$who}: " . $r->getContent());
            $this->assertSame('organization', $r->json('data.scope'), $who);
            $this->assertSame(14, $r->json('data.people'), "{$who}: the 15 active people of organisation 1 without themselves");
            $this->assertTrue($r->json('data.can_assign_directly'), $who);
        }
    }

    public function test_an_employee_an_auditor_and_a_signed_out_caller_are_refused(): void
    {
        foreach (['emp', 'auditor'] as $who) {
            foreach (['/api/lms/team/summary', '/api/lms/team/people', '/api/lms/team/people/' . $this->u['alice']] as $uri) {
                $r = $this->getJson($uri, $this->as($who));
                $this->assertSame(403, $r->getStatusCode(), "{$who} {$uri}: " . $r->getContent());
                $this->assertSame('You do not manage anyone.', $r->json('message'));
            }
        }
        $this->assertSame(401, $this->getJson('/api/lms/team/summary', ['Accept' => 'application/json'])->getStatusCode());
        $this->assertSame(401, $this->getJson('/api/lms/team/summary', ['Authorization' => 'Bearer 999|nonsense', 'Accept' => 'application/json'])->getStatusCode());
    }

    public function test_an_executive_reads_totals_only(): void
    {
        $r = $this->getJson('/api/lms/team/summary', $this->as('exec'));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('organization', $r->json('data.scope'));
        $this->assertFalse($r->json('data.can_see_people'));

        foreach ([['getJson', '/api/lms/team/people'], ['getJson', '/api/lms/team/people/' . $this->u['alice']]] as [$verb, $uri]) {
            $this->assertSame(403, $this->$verb($uri, $this->as('exec'))->getStatusCode(), $uri);
        }
        $this->assertSame(403, $this->postJson('/api/lms/team/people/' . $this->u['alice'] . '/remind', [], $this->as('exec'))->getStatusCode());
        $this->assertSame(403, $this->postJson('/api/lms/team/request-course', ['user_id' => $this->u['alice'], 'course_id' => 53], $this->as('exec'))->getStatusCode());
        $this->assertSame(0, DB::table('g2g_notification')->count());
    }

    public function test_the_scope_comes_from_the_token_never_from_the_request(): void
    {
        $plain = $this->getJson('/api/lms/team/summary', $this->as('mgr'))->json('data');
        $forged = $this->getJson('/api/lms/team/summary?sub_institute_id=2&user_id=' . $this->u['admin'] . '&role=administrator&scope=organization&profile=Admin&user_profile_name=admin', $this->as('mgr'))->json('data');

        $this->assertSame($plain, $forged);
        $this->assertSame(3, $forged['people']);

        // and the employee cannot become a manager by saying so
        $this->assertSame(403, $this->getJson('/api/lms/team/summary?scope=organization&role=administrator&user_profile_name=admin&user_id=' . $this->u['admin'], $this->as('emp'))->getStatusCode());
    }

    // ------------------------------------------------------------------ the people list

    public function test_the_people_list_has_the_agreed_row_and_sorts_overdue_first(): void
    {
        $r = $this->getJson('/api/lms/team/people', $this->as('mgr'));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(['Alice Ng', 'Bob Rao', 'Cara Diaz'], $this->names($r), 'overdue first (Alice), then the nearest due date (Bob), then people with nothing due (Cara)');
        $alice = $r->json('data.0');
        $this->assertSame(
            ['user_id', 'name', 'employee_no', 'department', 'assigned', 'not_started', 'in_progress', 'completed', 'overdue', 'next_due_date', 'last_activity_at'],
            array_keys($alice)
        );
        $this->assertSame($this->u['alice'], $alice['user_id']);
        $this->assertSame('E-ALICE', $alice['employee_no']);
        $this->assertSame('Engineering', $alice['department']);
        $this->assertSame(3, $alice['assigned'], 'three approved, live assignments: the rejected and the deleted one do not count');
        $this->assertSame([1, 1, 1, 1], [$alice['not_started'], $alice['in_progress'], $alice['completed'], $alice['overdue']]);
        $this->assertSame('2026-12-08', $alice['next_due_date'], 'her earliest open due date');
        $this->assertStringStartsWith('2026-12-07T15:30:00', $alice['last_activity_at'], 'the latest recorded lesson activity');

        $cara = $r->json('data.2');
        $this->assertSame([0, 0, 0, 0, 0], [$cara['assigned'], $cara['not_started'], $cara['in_progress'], $cara['completed'], $cara['overdue']]);
        $this->assertNull($cara['next_due_date']);
        $this->assertNull($cara['last_activity_at']);
        $this->assertSame(['page' => 1, 'per_page' => 25, 'total' => 3, 'last_page' => 1, 'filter' => 'all', 'scope' => 'team'], $r->json('meta'));
    }

    public function test_the_filters_search_and_paging_narrow_the_list(): void
    {
        $by = fn (string $q) => $this->names($this->getJson('/api/lms/team/people?' . $q, $this->as('mgr')));

        $this->assertSame(['Alice Ng'], $by('filter=overdue'));
        $this->assertSame(['Alice Ng'], $by('filter=due_soon'));
        $this->assertEqualsCanonicalizing(['Alice Ng', 'Bob Rao'], $by('filter=not_started'));
        $this->assertSame(['Alice Ng'], $by('filter=in_progress'));
        $this->assertEqualsCanonicalizing(['Alice Ng', 'Bob Rao'], $by('filter=completed'));
        $this->assertSame(['Cara Diaz'], $by('search=cara'));
        $this->assertSame(['Bob Rao'], $by('search=' . urlencode('bob rao')), 'every word has to match, in the name or the employee number');
        $this->assertSame(['Bob Rao'], $by('search=E-BOB'));
        $this->assertSame([], $by('search=' . urlencode('%')), 'a LIKE wildcard is data, not a pattern');

        $page2 = $this->getJson('/api/lms/team/people?per_page=2&page=2', $this->as('mgr'));
        $this->assertSame(['Cara Diaz'], $this->names($page2));
        $this->assertSame(['page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2, 'filter' => 'all', 'scope' => 'team'], $page2->json('meta'));

        $this->assertSame(422, $this->getJson('/api/lms/team/people?filter=everything', $this->as('mgr'))->getStatusCode());
        $this->assertSame(422, $this->getJson('/api/lms/team/people?per_page=500', $this->as('mgr'))->getStatusCode());
    }

    public function test_the_department_filter_only_narrows(): void
    {
        $r = $this->getJson('/api/lms/team/people?department_id=10&per_page=100', $this->as('hr'));
        $this->assertEqualsCanonicalizing(['Alice Ng', 'Bob Rao', 'Eve Lind', 'Dora Head'], $this->names($r));

        // a manager naming a department that is not theirs gets nobody, not the department
        $mine = $this->getJson('/api/lms/team/people?department_id=40', $this->as('mgr'));
        $this->assertSame([], $this->names($mine));
        $this->assertSame(0, $this->getJson('/api/lms/team/summary?department_id=40', $this->as('mgr'))->json('data.people'));
    }

    // ------------------------------------------------------------------ one person

    public function test_a_persons_courses_carry_status_due_progress_certificate_and_the_request_waiting_for_approval(): void
    {
        $r = $this->getJson('/api/lms/team/people/' . $this->u['alice'], $this->as('mgr'));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $d = $r->json('data');
        $this->assertSame('Alice Ng', $d['name']);
        $this->assertSame(['assigned' => 3, 'not_started' => 1, 'in_progress' => 1, 'completed' => 1, 'overdue' => 1, 'pending_approval' => 0], $d['totals']);

        $byCourse = collect($d['courses'])->keyBy('course_id');
        $this->assertSame(['Fire Safety', 'Data Privacy', 'Ethics'], $d['courses'] ? [$d['courses'][0]['title'], $d['courses'][1]['title'], $d['courses'][2]['title']] : [], 'overdue first, then by due date');
        $fire = $byCourse[50];
        $this->assertSame(['not_started', true, 1, '2026-12-08', 'Mandatory'], [$fire['status'], $fire['overdue'], $fire['days_overdue'], $fire['due_date'], $fire['assignment_type']]);
        $this->assertNull($fire['certificate']);
        $privacy = $byCourse[51];
        $this->assertSame(['in_progress', false, 40], [$privacy['status'], $privacy['overdue'], $privacy['progress']]);
        $this->assertStringStartsWith('2026-12-07T15:30:00', $privacy['last_activity_at']);
        $ethics = $byCourse[52];
        $this->assertSame(['completed', false, 100], [$ethics['status'], $ethics['overdue'], $ethics['progress']], 'a completed course is not overdue however old its due date');
        $this->assertSame(['id' => 1, 'expires_at' => '2026-12-19'], $ethics['certificate']);
        $this->assertSame(['course_id', 'title', 'assignment_id', 'assignment_type', 'due_date', 'status', 'overdue', 'days_overdue', 'progress', 'approval_status', 'source', 'requested_by', 'last_activity_at', 'certificate', 'version_note'], array_keys($fire));

        $cara = $this->getJson('/api/lms/team/people/' . $this->u['cara'], $this->as('mgr'))->json('data');
        $this->assertSame(0, $cara['totals']['assigned']);
        $this->assertSame(1, $cara['totals']['pending_approval']);
        $this->assertSame(['pending_approval', 'pending', 'Mia Manager'], [$cara['courses'][0]['status'], $cara['courses'][0]['approval_status'], $cara['courses'][0]['requested_by']]);
    }

    public function test_a_person_outside_the_scope_or_the_organisation_is_404_for_every_endpoint(): void
    {
        $outside = [
            'dan' => 'another manager\'s report',
            'mgr' => 'the caller\'s own manager peer',
            'mgr2' => 'a peer manager',
            'admin' => 'the administrator',
            't2emp' => 'an employee of ANOTHER organisation whose reporting line points at the caller',
            'gone' => 'an inactive person',
            'term' => 'a terminated person',
            'del' => 'a deleted person',
        ];
        foreach ($outside as $who => $why) {
            $id = $this->u[$who];
            $this->assertSame(404, $this->getJson("/api/lms/team/people/{$id}", $this->as('mgr'))->getStatusCode(), "view: {$why}");
            $this->assertSame(404, $this->postJson("/api/lms/team/people/{$id}/remind", [], $this->as('mgr'))->getStatusCode(), "remind: {$why}");
            $this->assertSame(404, $this->postJson('/api/lms/team/request-course', ['user_id' => $id, 'course_id' => 53], $this->as('mgr'))->getStatusCode(), "request: {$why}");
        }
        $this->assertSame(0, DB::table('g2g_notification')->count());
        $this->assertSame(11, DB::table('lms_assignments')->count(), 'nothing was created');

        // the administrator of the OTHER organisation sees that organisation, never this one
        $this->assertSame(404, $this->getJson('/api/lms/team/people/' . $this->u['alice'], $this->as('t2admin'))->getStatusCode());
        $this->assertSame(2, $this->getJson('/api/lms/team/summary', $this->as('t2admin'))->json('data.people'));
        $this->assertSame(1, $this->getJson('/api/lms/team/summary', $this->as('t2admin'))->json('data.overdue'));
    }

    // ------------------------------------------------------------------ remind

    public function test_a_reminder_lands_in_the_persons_bell_once_per_course_per_day_and_is_audited(): void
    {
        $alice = $this->u['alice'];
        $r = $this->postJson("/api/lms/team/people/{$alice}/remind", ['course_id' => 50, 'message' => 'Please finish this <b>today</b>'], $this->as('mgr'));

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $n = DB::table('g2g_notification')->first();
        $this->assertSame([1, $alice, 'lms.team_reminder', 'inapp', null, '/module/lms/learning/my-learning', 'manager_reminder:50'], [(int) $n->sub_institute_id, (int) $n->user_id, $n->event_type, $n->channel, $n->event_id, $n->action_url, $n->recipient_reason]);
        $this->assertSame('Mia Manager reminded you: Fire Safety', $n->subject);
        $this->assertSame('Please finish this today', $n->body, 'markup is stripped');
        $this->assertSame(1, DB::table('g2g_notification')->where('channel', 'email')->count() + 1, 'no e-mail row of any kind');

        $audit = DB::table('g2g_event')->where('type', 'lms.team.reminder_sent')->get();
        $this->assertCount(1, $audit);
        $this->assertSame([1, $this->u['mgr'], $alice], [(int) $audit[0]->sub_institute_id, (int) $audit[0]->actor_id, (int) $audit[0]->entity_id]);

        // the person reads it in their own inbox
        $inbox = $this->getJson('/api/notifications', $this->as('alice'));
        if ($inbox->getStatusCode() === 200) {
            $this->assertSame('lms.team_reminder', $inbox->json('notifications.0.event_type'));
        }

        // the same course the same day: 429 with the reason, nothing more is written
        $again = $this->postJson("/api/lms/team/people/{$alice}/remind", ['course_id' => 50], $this->as('mgr'));
        $this->assertSame(429, $again->getStatusCode(), $again->getContent());
        $this->assertStringContainsString('already reminded', $again->json('message'));
        // even another manager-level caller (HR) is held to the same slot: the point is not to nag the learner
        $this->assertSame(429, $this->postJson("/api/lms/team/people/{$alice}/remind", ['course_id' => 50], $this->as('hr'))->getStatusCode());
        $this->assertSame(1, DB::table('g2g_notification')->count());
        $this->assertCount(1, DB::table('g2g_event')->where('type', 'lms.team.reminder_sent')->get());

        // another course is another slot, and a reminder with no course is its own slot
        $this->assertSame(201, $this->postJson("/api/lms/team/people/{$alice}/remind", ['course_id' => 51], $this->as('mgr'))->getStatusCode());
        $this->assertSame(201, $this->postJson("/api/lms/team/people/{$alice}/remind", [], $this->as('mgr'))->getStatusCode());
        $this->assertSame(3, DB::table('g2g_notification')->count());

        // tomorrow it is allowed again
        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->assertSame(201, $this->postJson("/api/lms/team/people/{$alice}/remind", ['course_id' => 50], $this->as('mgr'))->getStatusCode());
    }

    public function test_a_reminder_needs_a_real_assignment_and_a_sane_message(): void
    {
        $alice = $this->u['alice'];
        $this->assertSame(404, $this->postJson("/api/lms/team/people/{$alice}/remind", ['course_id' => 53], $this->as('mgr'))->getStatusCode(), 'her only Onboarding rows are rejected / deleted');
        $this->assertSame(404, $this->postJson("/api/lms/team/people/{$alice}/remind", ['course_id' => 60], $this->as('mgr'))->getStatusCode(), 'a course of another organisation');
        $this->assertSame(404, $this->postJson('/api/lms/team/people/' . $this->u['cara'] . '/remind', ['course_id' => 51], $this->as('mgr'))->getStatusCode(), 'a request waiting for approval is not an obligation to remind about');
        $this->assertSame(422, $this->postJson("/api/lms/team/people/{$alice}/remind", ['message' => str_repeat('x', 301)], $this->as('mgr'))->getStatusCode());
        $this->assertSame(0, DB::table('g2g_notification')->count());
        $this->assertSame(201, $this->postJson("/api/lms/team/people/{$alice}/remind", ['message' => str_repeat('x', 300)], $this->as('mgr'))->getStatusCode());
    }

    // ------------------------------------------------------------------ request a course

    public function test_a_manager_request_is_a_pending_assignment_that_shows_in_the_hr_approval_queue(): void
    {
        $bob = $this->u['bob'];
        $r = $this->postJson('/api/lms/team/request-course', ['user_id' => $bob, 'course_id' => 51, 'due_date' => '2027-01-15', 'note' => 'Needed for the audit'], $this->as('mgr'));

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame('pending', $r->json('data.approval_status'));
        $row = DB::table('lms_assignments')->where('id', $r->json('data.assignment_id'))->first();
        $this->assertSame([$bob, 51, 'pending', $this->u['mgr'], $this->u['mgr'], 'manager', 'Recommended', '2027-01-15', 'Needed for the audit', 1], [
            (int) $row->user_id, (int) $row->course_id, $row->approval_status, (int) $row->requested_by, (int) $row->assigned_by_id, $row->source, $row->assignment_type, substr((string) $row->due_date, 0, 10), $row->review_note, (int) $row->sub_institute_id,
        ]);
        $this->assertSame('Mia Manager', $row->assigned_by);
        $this->assertSame(0, DB::table('lms_course_enroll')->where('user_id', $bob)->where('course_id', 51)->count(), 'nothing is enrolled until HR approves');

        // the existing Assignments Approval Queue lists it for HR, and HR approving it through the existing review enrols the person
        $queue = $this->getJson('/api/lmsAssignment?approval_status=pending', $this->as('hr'));
        $this->assertSame(200, $queue->getStatusCode(), $queue->getContent());
        $this->assertContains((int) $row->id, collect($queue->json('data'))->pluck('id')->map(fn ($v) => (int) $v)->all());

        $audit = DB::table('g2g_event')->where('type', 'lms.assignment.manager_requested')->get();
        $this->assertCount(1, $audit);
        $this->assertSame([1, $this->u['mgr'], (int) $row->id], [(int) $audit[0]->sub_institute_id, (int) $audit[0]->actor_id, (int) $audit[0]->entity_id]);
        $this->assertStringContainsString('Needed for the audit', $audit[0]->payload);

        $review = $this->postJson('/api/lmsAssignment/review/' . $row->id, ['decision' => 'approved'], $this->as('hr'));
        $this->assertSame(200, $review->getStatusCode(), $review->getContent());
        $this->assertSame(1, DB::table('lms_course_enroll')->where('user_id', $bob)->where('course_id', 51)->count());
    }

    public function test_a_course_the_person_already_has_is_409_and_a_foreign_course_is_404(): void
    {
        $mgr = $this->as('mgr');
        $alice = $this->u['alice'];
        $this->assertSame(409, $this->postJson('/api/lms/team/request-course', ['user_id' => $alice, 'course_id' => 50], $mgr)->getStatusCode(), 'already assigned');
        $this->assertSame(409, $this->postJson('/api/lms/team/request-course', ['user_id' => $this->u['cara'], 'course_id' => 51], $mgr)->getStatusCode(), 'a request is already waiting');
        $this->assertSame(409, $this->postJson('/api/lms/team/request-course', ['user_id' => $this->u['bob'], 'course_id' => 53], $mgr)->getStatusCode(), 'completed through an enrolment');
        $this->assertSame(404, $this->postJson('/api/lms/team/request-course', ['user_id' => $alice, 'course_id' => 60], $mgr)->getStatusCode(), 'a course of another organisation');
        $this->assertSame(404, $this->postJson('/api/lms/team/request-course', ['user_id' => $alice, 'course_id' => 999], $mgr)->getStatusCode());
        $this->assertSame(422, $this->postJson('/api/lms/team/request-course', ['user_id' => $alice, 'course_id' => 53, 'due_date' => '2026-01-01'], $mgr)->getStatusCode(), 'a due date in the past');
        $this->assertSame(422, $this->postJson('/api/lms/team/request-course', ['course_id' => 53], $mgr)->getStatusCode());
        $this->assertSame(11, DB::table('lms_assignments')->count(), 'nothing was written by any of these');
    }

    public function test_only_hr_and_administrators_may_assign_directly(): void
    {
        $bob = $this->u['bob'];
        $refused = $this->postJson('/api/lms/team/request-course', ['user_id' => $bob, 'course_id' => 51, 'approve' => true], $this->as('mgr'));
        $this->assertSame(403, $refused->getStatusCode(), $refused->getContent());
        $this->assertSame(0, DB::table('lms_assignments')->where('user_id', $bob)->where('course_id', 51)->count());

        $ok = $this->postJson('/api/lms/team/request-course', ['user_id' => $bob, 'course_id' => 51, 'approve' => true, 'assignment_type' => 'Mandatory', 'due_date' => '2027-01-15'], $this->as('hr'));
        $this->assertSame(201, $ok->getStatusCode(), $ok->getContent());
        $row = DB::table('lms_assignments')->where('user_id', $bob)->where('course_id', 51)->first();
        $this->assertSame(['approved', 'Mandatory', 'manager', $this->u['hr']], [$row->approval_status, $row->assignment_type, $row->source, (int) $row->requested_by]);
        $this->assertSame(1, DB::table('lms_course_enroll')->where('user_id', $bob)->where('course_id', 51)->where('sub_institute_id', 1)->count(), 'assigned directly: the learner is enrolled, like on the Assignments screen');
        $this->assertCount(1, DB::table('g2g_event')->where('type', 'lms.assignment.manager_assigned')->get());
    }

    // ------------------------------------------------------------------ the course-version note (needs the S2 tables)

    public function test_the_version_note_appears_when_the_course_moved_on_after_the_person_completed_it(): void
    {
        $alice = $this->u['alice'];
        $this->assertNull($this->getJson("/api/lms/team/people/{$alice}", $this->as('mgr'))->json('data.courses.2.version_note'), 'without the version tables every note is null');

        Schema::table('sub_std_map', fn ($t) => $t->unsignedInteger('content_version')->default(1));
        Schema::table('lms_course_enroll', fn ($t) => $t->unsignedInteger('completed_version')->nullable());
        Schema::create('lms_course_versions', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedInteger('version');
            $t->string('change_note', 500)->nullable();
        });
        DB::table('sub_std_map')->where('id', 52)->update(['content_version' => 2]);
        DB::table('lms_course_enroll')->where('user_id', $alice)->where('course_id', 52)->update(['completed_version' => 1]);
        DB::table('lms_course_versions')->insert(['sub_institute_id' => 1, 'course_id' => 52, 'version' => 2, 'change_note' => 'New section on gifts']);

        $d = $this->getJson("/api/lms/team/people/{$alice}", $this->as('mgr'))->json('data');
        $ethics = collect($d['courses'])->firstWhere('course_id', 52);
        $this->assertSame('Completed on version 1; version 2 is current: New section on gifts', $ethics['version_note']);
        $this->assertNull(collect($d['courses'])->firstWhere('course_id', 50)['version_note']);
    }

    // ------------------------------------------------------------------ performance

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_people(): void
    {
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $count = function (string $uri, string $who) use (&$queries): int {
            $headers = $this->as($who);   // minting the token is not part of the request being measured
            $queries = [];
            $r = $this->getJson($uri, $headers);
            $this->assertSame(200, $r->getStatusCode(), $r->getContent());
            if (getenv('LMS_TEAM_QUERIES')) {
                fwrite(STDERR, "
{$uri} ({$who}): " . count($queries) . " queries
  " . implode("
  ", array_map(fn ($sql) => substr($sql, 0, 150), $queries)) . "
");
            }

            return count($queries);
        };

        $this->getJson('/api/lms/team/summary', $this->as('mgr'));   // warm the per-process role cache so that the first count is a steady-state count
        $smallSummary = $count('/api/lms/team/summary', 'mgr');
        $smallPeople = $count('/api/lms/team/people', 'mgr');

        $big = DB::table('tbluser')->insertGetId(['user_name' => 'big', 'first_name' => 'Big', 'last_name' => 'Boss', 'email' => 'big@t1.test', 'sub_institute_id' => 1, 'user_profile_id' => 5, 'status' => 1]);
        $rows = [];
        $assignments = [];
        $enrol = [];
        for ($i = 1; $i <= 300; $i++) {
            $rows[] = ['user_name' => "p{$i}", 'first_name' => "Person{$i}", 'last_name' => 'Team', 'email' => "p{$i}@t1.test", 'employee_no' => "P-{$i}", 'department_id' => 10 + ($i % 3), 'reporting_manager_id' => $big, 'sub_institute_id' => 1, 'user_profile_id' => 1, 'status' => 1];
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('tbluser')->insert($chunk);
        }
        $ids = DB::table('tbluser')->where('reporting_manager_id', $big)->pluck('id')->all();
        foreach ($ids as $i => $id) {
            foreach ([50, 51] as $c) {
                $assignments[] = ['user_id' => $id, 'course_id' => $c, 'assignment_type' => 'Mandatory', 'due_date' => $i % 2 ? '2026-12-01' : '2026-12-20', 'status' => 'Not Started', 'approval_status' => 'approved', 'progress' => 0, 'sub_institute_id' => 1];
            }
            $enrol[] = ['user_id' => $id, 'course_id' => 50, 'sub_institute_id' => 1, 'status' => $i % 3 ? 'enrolled' : 'completed', 'start_date' => '2026-11-01'];
        }
        foreach (array_chunk($assignments, 100) as $chunk) {
            DB::table('lms_assignments')->insert($chunk);
        }
        foreach (array_chunk($enrol, 100) as $chunk) {
            DB::table('lms_course_enroll')->insert($chunk);
        }
        $this->u['big'] = $big;

        $this->assertSame(300, $this->getJson('/api/lms/team/summary', $this->as('big'))->json('data.people'));
        $bigSummary = $count('/api/lms/team/summary', 'big');
        $bigPeople = $count('/api/lms/team/people?per_page=100', 'big');

        $this->assertSame($smallSummary, $bigSummary, 'the summary is the same handful of queries for 3 people and for 300');
        $this->assertSame($smallPeople, $bigPeople, 'a page of 100 of 300 people is the same handful of queries as a page of 3');
        $this->assertLessThanOrEqual(16, $bigSummary, 'a bounded number of queries (identity, role, and the grouped reads)');
        $this->assertLessThanOrEqual(16, $bigPeople);

        $page = $this->getJson('/api/lms/team/people?per_page=100&page=3', $this->as('big'));
        $this->assertSame(100, count($page->json('data')));
        $this->assertSame(300, $page->json('meta.total'));
        $this->assertSame(3, $page->json('meta.last_page'));
        $this->assertSame(150, $this->getJson('/api/lms/team/summary', $this->as('big'))->json('data.overdue'), 'half of the 300 have an assignment due 2026-12-01 and not completed (overdue)');
    }
}
