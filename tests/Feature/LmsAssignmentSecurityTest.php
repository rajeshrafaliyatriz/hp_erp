<?php

/**
 * S0 security slice, track T2 - the Assignments controller (LMS-136, LMS-137, LMS-138, LMS-037).
 *
 * Before the fix every one of these routes accepted any signed-in employee: Import and the two status writes were open (LMS-136, LMS-137), the four read
 * routes returned the tenant's whole register and e-mail directory (LMS-138), and bulkReview took `reviewed_by` from the request and never created the
 * enrolment that the single review() creates (LMS-037).
 *
 * Owner decision D7 (9 Dec 2026): a hand-set status is an AUDITED OVERRIDE - admin / HR only, a reason of 5 to 500 characters, one audit row per assignment.
 *
 * Runs on PHPUnit's in-memory SQLite; nothing here touches a real database.
 *
 * G-HARNESS-01: the controller caches the caller's identity on its own instance and the router keeps one instance per route for the life of the test
 * application, so a second request to the SAME route with a different token would be answered as the first caller. send() flushes the cached controllers
 * before every request; a production request is a fresh process and never needs it.
 */

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use App\Services\Events\AuditLogProjector;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

class LmsAssignmentSecurityTest extends TestCase
{
    use CreatesEventStore;

    private int $admin;
    private int $hr;
    private int $alice;      // employee, organisation 1
    private int $bob;        // employee, organisation 1 (colleague)
    private int $carol;      // employee, organisation 2
    private int $adminT2;    // administrator, organisation 2

    private int $aliceAssignment;
    private int $bobAssignment;
    private int $carolAssignment;
    private int $alicePending;
    private int $bobPending;
    private int $carolPending;

    protected function setUp(): void
    {
        parent::setUp();

        // RoleKey remembers profile id -> role for the whole PHP process; this test's profile ids mean something else in other tests.
        RoleKey::flushCache();

        // MariaDB's CONCAT_WS, which the controller's queries use and SQLite 3.39 does not have.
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
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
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
        // LmsAudit records into the event store. Its follow-up step, AuditLogProjector::catchUp(), inserts
        // `attempts + 1` into the delivery ledger, which MariaDB accepts and SQLite does not, so here the
        // projection is a no-op and the tests read the event itself - the record the projection is built from.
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
            ['id' => 3, 'name' => 'HR Manager', 'role_key' => 'hr_manager', 'sub_institute_id' => 1],
            ['id' => 4, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 2],
            ['id' => 5, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 2],
        ]);

        $person = fn (string $first, string $last, int $tenant, int $profile) => DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($first), 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@t' . $tenant . '.test',
            'employee_no' => 'E-' . strtoupper($first), 'sub_institute_id' => $tenant, 'user_profile_id' => $profile,
        ]);
        $this->admin = $person('Ada', 'Admin', 1, 2);
        $this->hr = $person('Hana', 'Hr', 1, 3);
        $this->alice = $person('Alice', 'Ng', 1, 1);
        $this->bob = $person('Bob', 'Rao', 1, 1);
        $this->carol = $person('Carol', 'Foreign', 2, 4);
        $this->adminT2 = $person('Zed', 'Boss', 2, 5);

        DB::table('sub_std_map')->insert([
            ['id' => 50, 'display_name' => 'Fire Safety', 'subject_code' => 'C50', 'sub_institute_id' => 1],
            ['id' => 51, 'display_name' => 'Data Privacy', 'subject_code' => 'C51', 'sub_institute_id' => 1],
            ['id' => 52, 'display_name' => 'Ethics', 'subject_code' => 'C52', 'sub_institute_id' => 1],
            ['id' => 60, 'display_name' => 'Foreign Course', 'subject_code' => 'C60', 'sub_institute_id' => 2],
        ]);

        $assign = fn (int $user, int $course, int $tenant, string $approval = 'approved') => DB::table('lms_assignments')->insertGetId([
            'user_id' => $user, 'course_id' => $course, 'assignment_type' => 'Mandatory', 'status' => 'Not Started', 'progress' => 0,
            'approval_status' => $approval, 'requested_by' => $approval === 'pending' ? $user : null, 'sub_institute_id' => $tenant,
        ]);
        $this->aliceAssignment = $assign($this->alice, 50, 1);
        $this->bobAssignment = $assign($this->bob, 50, 1);
        $this->carolAssignment = $assign($this->carol, 60, 2);
        $this->alicePending = $assign($this->alice, 51, 1, 'pending');
        $this->bobPending = $assign($this->bob, 51, 1, 'pending');
        $this->carolPending = $assign($this->carol, 60, 2, 'pending');

        foreach ([[$this->alice, 50, 1], [$this->bob, 50, 1], [$this->carol, 60, 2]] as [$user, $course, $tenant]) {
            DB::table('lms_course_enroll')->insert(['user_id' => $user, 'course_id' => $course, 'sub_institute_id' => $tenant, 'status' => 'enrolled', 'start_date' => '2026-12-01']);
        }
    }

    protected function tearDown(): void
    {
        RoleKey::flushCache();

        parent::tearDown();
    }

    private function send(string $method, string $uri, array $data, int $userId, array $files = [])
    {
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }

        $headers = ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken, 'Accept' => 'application/json'];

        return $files === []
            ? $this->json($method, $uri, $data, $headers)
            : $this->call($method, $uri, $data, [], $files, $this->transformHeadersToServerVars($headers));
    }

    private function statusOf(int $id): ?string
    {
        return DB::table('lms_assignments')->where('id', $id)->value('status');
    }

    private function overrideAuditRows(): \Illuminate\Support\Collection
    {
        return DB::table('g2g_event')->where('type', 'lms.assignment.status_override')->select('*')->selectRaw('payload as detail')->orderBy('id')->get();
    }

    private const REASON = 'Paper certificate sighted by HR on 2026-12-01';

    // ── LMS-137: updateStatus ───────────────────────────────────────────────

    public function test_an_employee_cannot_set_a_colleagues_status(): void
    {
        $r = $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => 'Completed', 'reason' => self::REASON], $this->alice);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('Not Started', $this->statusOf($this->bobAssignment));
        $this->assertCount(0, $this->overrideAuditRows());
    }

    public function test_an_employee_cannot_set_even_their_own_status(): void
    {
        $r = $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->aliceAssignment}", ['status' => 'Completed', 'reason' => self::REASON], $this->alice);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('Not Started', $this->statusOf($this->aliceAssignment));
    }

    public function test_admin_sets_a_status_with_a_reason_and_it_is_audited(): void
    {
        $r = $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => 'Completed', 'reason' => self::REASON], $this->admin);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertTrue($r->json('status'));
        $this->assertSame('Completed', $this->statusOf($this->bobAssignment));

        $audit = $this->overrideAuditRows();
        $this->assertCount(1, $audit, 'one audit row for the one assignment changed');
        $this->assertSame(1, (int) $audit[0]->sub_institute_id);
        $this->assertSame($this->admin, (int) $audit[0]->actor_id, 'the actor is the token owner');
        $this->assertSame($this->bobAssignment, (int) $audit[0]->entity_id);
        $detail = json_decode($audit[0]->detail, true);
        $this->assertSame(self::REASON, $detail['reason']);
        $this->assertSame('Not Started', $detail['changes']['from']);
        $this->assertSame('Completed', $detail['changes']['to']);
    }

    public function test_hr_may_also_set_a_status(): void
    {
        $r = $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => 'In Progress', 'reason' => self::REASON], $this->hr);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('In Progress', $this->statusOf($this->bobAssignment));
        $this->assertSame([$this->hr], $this->overrideAuditRows()->pluck('actor_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_a_reason_is_required_and_bounded_on_a_single_status_change(): void
    {
        foreach ([[], ['reason' => ''], ['reason' => 'abcd'], ['reason' => str_repeat('x', 501)]] as $extra) {
            $r = $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => 'Completed'] + $extra, $this->admin);
            $this->assertSame(422, $r->getStatusCode(), json_encode($extra) . ' ' . $r->getContent());
        }

        $this->assertSame('Not Started', $this->statusOf($this->bobAssignment));
        $this->assertCount(0, $this->overrideAuditRows());

        // the bounds themselves are accepted
        $this->assertSame(200, $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => 'In Progress', 'reason' => 'abcde'], $this->admin)->getStatusCode());
        $this->assertSame(200, $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => 'Completed', 'reason' => str_repeat('x', 500)], $this->admin)->getStatusCode());
    }

    public function test_a_single_status_change_accepts_only_the_four_known_statuses(): void
    {
        // the same four as bulkUpdateStatus; anything else used to be written as typed and then matched by no filter
        foreach (['Done', 'completed', 'COMPLETED', 'Rejected', 'In-Progress', ' '] as $status) {
            $r = $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => $status, 'reason' => self::REASON], $this->admin);
            $this->assertSame(422, $r->getStatusCode(), "'{$status}' " . $r->getContent());
        }

        $this->assertSame('Not Started', $this->statusOf($this->bobAssignment), 'nothing was written');
        $this->assertCount(0, $this->overrideAuditRows());

        foreach (['In Progress', 'Completed', 'Overdue', 'Not Started'] as $status) {
            $r = $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => $status, 'reason' => self::REASON], $this->admin);
            $this->assertSame(200, $r->getStatusCode(), "'{$status}' " . $r->getContent());
            $this->assertSame($status, $this->statusOf($this->bobAssignment));
        }
    }

    public function test_another_organisations_administrator_gets_404_on_a_single_status_change(): void
    {
        $r = $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => 'Completed', 'reason' => self::REASON], $this->adminT2);

        $this->assertSame(404, $r->getStatusCode());
        $this->assertSame('Not Started', $this->statusOf($this->bobAssignment));

        $r = $this->send('POST', "/api/lmsAssignment/updateStatus/{$this->carolAssignment}", ['status' => 'Completed', 'reason' => self::REASON], $this->admin);
        $this->assertSame(404, $r->getStatusCode());
        $this->assertSame('Not Started', $this->statusOf($this->carolAssignment));
        $this->assertCount(0, $this->overrideAuditRows());
    }

    // ── LMS-137: bulkUpdateStatus ───────────────────────────────────────────

    public function test_an_employee_cannot_bulk_set_a_status(): void
    {
        $r = $this->send('POST', '/api/lmsAssignment/bulkUpdateStatus', ['ids' => [$this->bobAssignment, $this->aliceAssignment], 'status' => 'Completed', 'reason' => self::REASON], $this->alice);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('Not Started', $this->statusOf($this->bobAssignment));
        $this->assertSame('Not Started', $this->statusOf($this->aliceAssignment));
        $this->assertCount(0, $this->overrideAuditRows());
    }

    public function test_admin_bulk_sets_a_status_and_each_assignment_gets_its_own_audit_row(): void
    {
        $r = $this->send('POST', '/api/lmsAssignment/bulkUpdateStatus', ['ids' => [$this->bobAssignment, $this->aliceAssignment], 'status' => 'Completed', 'reason' => self::REASON], $this->admin);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(2, $r->json('data.affected'));
        $this->assertSame(0, $r->json('data.skipped'));
        $this->assertSame('Completed', $this->statusOf($this->bobAssignment));
        $this->assertSame(100, (int) DB::table('lms_assignments')->where('id', $this->bobAssignment)->value('progress'), 'Completed still forces progress to 100, as before');

        $audit = $this->overrideAuditRows();
        $this->assertCount(2, $audit);
        $this->assertEqualsCanonicalizing([$this->bobAssignment, $this->aliceAssignment], $audit->pluck('entity_id')->map(fn ($v) => (int) $v)->all());
        foreach ($audit as $row) {
            $detail = json_decode($row->detail, true);
            $this->assertSame('Not Started', $detail['changes']['from']);
            $this->assertSame('Completed', $detail['changes']['to']);
            $this->assertSame(self::REASON, $detail['reason']);
            $this->assertSame($this->admin, (int) $row->actor_id);
        }
    }

    public function test_the_bulk_audit_records_each_rows_own_previous_status(): void
    {
        DB::table('lms_assignments')->where('id', $this->aliceAssignment)->update(['status' => 'In Progress']);

        $this->send('POST', '/api/lmsAssignment/bulkUpdateStatus', ['ids' => [$this->bobAssignment, $this->aliceAssignment], 'status' => 'Completed', 'reason' => self::REASON], $this->admin);

        $from = $this->overrideAuditRows()->mapWithKeys(fn ($r) => [(int) $r->entity_id => json_decode($r->detail, true)['changes']['from']])->all();
        $this->assertSame([$this->aliceAssignment => 'In Progress', $this->bobAssignment => 'Not Started'], $from);
    }

    public function test_a_reason_is_required_and_bounded_on_a_bulk_status_change(): void
    {
        foreach ([[], ['reason' => 'abcd'], ['reason' => str_repeat('x', 501)]] as $extra) {
            $r = $this->send('POST', '/api/lmsAssignment/bulkUpdateStatus', ['ids' => [$this->bobAssignment], 'status' => 'Completed'] + $extra, $this->admin);
            $this->assertSame(422, $r->getStatusCode(), json_encode($extra) . ' ' . $r->getContent());
        }

        $this->assertSame('Not Started', $this->statusOf($this->bobAssignment));
        $this->assertCount(0, $this->overrideAuditRows());
    }

    public function test_a_bulk_status_change_skips_and_does_not_audit_another_organisations_row(): void
    {
        $r = $this->send('POST', '/api/lmsAssignment/bulkUpdateStatus', ['ids' => [$this->bobAssignment, $this->carolAssignment], 'status' => 'Completed', 'reason' => self::REASON], $this->admin);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(1, $r->json('data.affected'));
        $this->assertSame(1, $r->json('data.skipped'));
        $this->assertSame('Not Started', $this->statusOf($this->carolAssignment));
        $this->assertSame([$this->bobAssignment], $this->overrideAuditRows()->pluck('entity_id')->map(fn ($v) => (int) $v)->all());
    }

    // ── LMS-136: import ─────────────────────────────────────────────────────

    private function csv(string $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('import.csv', "employee_no,course_code,due_date\n" . $rows);
    }

    public function test_an_employee_cannot_import_assignments(): void
    {
        $before = DB::table('lms_assignments')->count();

        $r = $this->send('POST', '/api/lmsAssignment/import', [], $this->alice, ['file' => $this->csv("E-BOB,C52,2026-12-31\n")]);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame($before, DB::table('lms_assignments')->count(), 'nothing was written');
    }

    public function test_admin_still_imports_a_csv_and_the_assigner_is_the_token_owner(): void
    {
        // a body user_id naming somebody else must not become the recorded assigner
        $r = $this->send('POST', '/api/lmsAssignment/import', ['user_id' => $this->bob], $this->admin, ['file' => $this->csv("E-BOB,C52,2026-12-31\nE-ALICE,C52,\n")]);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame(2, $r->json('data.imported'));

        $row = DB::table('lms_assignments')->where('user_id', $this->bob)->where('course_id', 52)->first();
        $this->assertNotNull($row);
        $this->assertSame('Ada Admin', $row->assigned_by, 'assigned_by comes from the token, never from the request');
        $this->assertSame(1, (int) $row->sub_institute_id);
    }

    public function test_hr_may_import(): void
    {
        $r = $this->send('POST', '/api/lmsAssignment/import', [], $this->hr, ['file' => $this->csv("E-BOB,C52,\n")]);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
    }

    public function test_an_import_cannot_reach_another_organisations_learner_or_course(): void
    {
        $before = DB::table('lms_assignments')->count();

        $r = $this->send('POST', '/api/lmsAssignment/import', [], $this->admin, ['file' => $this->csv("E-CAROL,C50,\nE-BOB,C60,\n")]);

        $this->assertSame(422, $r->getStatusCode(), $r->getContent());
        $this->assertSame($before, DB::table('lms_assignments')->count());
    }

    // ── import enrols, exactly like store() ─────────────────────────────────

    /** The rows the learner's own course list reads (LmsLearningController::courses): their live enrolments, on a course of their own organisation. */
    private function courseListOf(int $userId, int $tenant): array
    {
        return DB::table('lms_course_enroll as e')
            ->join('sub_std_map as s', 'e.course_id', '=', 's.id')
            ->where('e.user_id', $userId)
            ->where('s.sub_institute_id', $tenant)
            ->where('e.sub_institute_id', $tenant)
            ->whereNull('e.deleted_at')
            ->whereNull('s.deleted_at')
            ->orderBy('s.id')
            ->pluck('e.status', 's.id')
            ->all();
    }

    public function test_an_imported_learner_gets_the_enrolment_and_sees_the_course_in_their_own_list(): void
    {
        $this->assertSame([50 => 'enrolled'], $this->courseListOf($this->bob, 1), 'bob starts with one course');

        $r = $this->send('POST', '/api/lmsAssignment/import', [], $this->admin, ['file' => $this->csv("E-BOB,C52,2026-12-31\nE-ALICE,C52,\n")]);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame([50 => 'enrolled', 52 => 'enrolled'], $this->courseListOf($this->bob, 1));
        $this->assertSame([50 => 'enrolled', 52 => 'enrolled'], $this->courseListOf($this->alice, 1));

        $row = DB::table('lms_course_enroll')->where('user_id', $this->bob)->where('course_id', 52)->first();
        $this->assertSame(1, (int) $row->sub_institute_id);
        $this->assertSame(now()->toDateString(), substr((string) $row->start_date, 0, 10), 'starts today, as store() does');
        $this->assertNull($row->end_date);
    }

    public function test_import_enrols_the_way_store_does(): void
    {
        // the same learner and course through the two doors: the enrolment rows must match field for field
        $this->send('POST', '/api/lmsAssignment', ['user_ids' => [$this->alice], 'course_id' => 52, 'assignment_type' => 'Mandatory'], $this->admin);
        $this->send('POST', '/api/lmsAssignment/import', [], $this->admin, ['file' => $this->csv("E-BOB,C52,\n")]);

        $viaStore = DB::table('lms_course_enroll')->where('user_id', $this->alice)->where('course_id', 52)->first();
        $viaImport = DB::table('lms_course_enroll')->where('user_id', $this->bob)->where('course_id', 52)->first();

        $this->assertNotNull($viaStore, 'store() enrols (control)');
        $this->assertNotNull($viaImport, 'import() enrols');
        foreach (['status', 'start_date', 'end_date', 'sub_institute_id'] as $field) {
            $this->assertSame($viaStore->$field, $viaImport->$field, $field);
        }
    }

    public function test_an_import_enrols_even_a_course_that_asks_for_approval_when_a_learner_enrols_themselves(): void
    {
        // enrollment_rule 'approval' governs a learner's OWN request; an administrator's assignment is the approval (store() does not look at it)
        Schema::create('lms_course_settings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('course_id');
            $t->string('enrollment_rule')->default('open');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        DB::table('lms_course_settings')->insert(['course_id' => 52, 'enrollment_rule' => 'approval', 'sub_institute_id' => 1]);

        $this->send('POST', '/api/lmsAssignment', ['user_ids' => [$this->alice], 'course_id' => 52, 'assignment_type' => 'Mandatory'], $this->admin);
        $this->send('POST', '/api/lmsAssignment/import', [], $this->admin, ['file' => $this->csv("E-BOB,C52,\n")]);

        $this->assertSame('enrolled', DB::table('lms_course_enroll')->where('user_id', $this->alice)->where('course_id', 52)->value('status'));
        $this->assertSame('enrolled', DB::table('lms_course_enroll')->where('user_id', $this->bob)->where('course_id', 52)->value('status'));
    }

    public function test_an_import_reuses_an_existing_enrolment_and_never_downgrades_one(): void
    {
        // bob has a pending self-request on 52, alice has finished it; neither has an assignment, so both rows are importable
        DB::table('lms_course_enroll')->insert(['user_id' => $this->bob, 'course_id' => 52, 'sub_institute_id' => 1, 'status' => 'pending', 'start_date' => '2026-11-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lms_course_enroll')->insert(['user_id' => $this->alice, 'course_id' => 52, 'sub_institute_id' => 1, 'status' => 'completed', 'start_date' => '2026-10-01', 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->send('POST', '/api/lmsAssignment/import', [], $this->admin, ['file' => $this->csv("E-BOB,C52,\nE-ALICE,C52,\n")]);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame(1, DB::table('lms_course_enroll')->where('user_id', $this->bob)->where('course_id', 52)->count(), 'no second row');
        $this->assertSame(1, DB::table('lms_course_enroll')->where('user_id', $this->alice)->where('course_id', 52)->count());
        $this->assertSame('enrolled', DB::table('lms_course_enroll')->where('user_id', $this->bob)->where('course_id', 52)->value('status'), 'a pending request is promoted');
        $this->assertSame('completed', DB::table('lms_course_enroll')->where('user_id', $this->alice)->where('course_id', 52)->value('status'), 'a finished course stays finished');
    }

    public function test_a_file_that_is_refused_enrols_nobody_and_skip_invalid_enrols_only_the_good_rows(): void
    {
        $before = DB::table('lms_course_enroll')->count();

        $r = $this->send('POST', '/api/lmsAssignment/import', [], $this->admin, ['file' => $this->csv("E-BOB,C52,\nE-NOBODY,C52,\n")]);
        $this->assertSame(422, $r->getStatusCode());
        $this->assertSame($before, DB::table('lms_course_enroll')->count(), 'a refused file writes no enrolment');

        $r = $this->send('POST', '/api/lmsAssignment/import', ['skip_invalid' => '1'], $this->admin, ['file' => $this->csv("E-BOB,C52,\nE-NOBODY,C52,\n")]);
        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame($before + 1, DB::table('lms_course_enroll')->count(), 'only the good row was enrolled');
        $this->assertSame(52, (int) DB::table('lms_course_enroll')->where('user_id', $this->bob)->orderByDesc('id')->value('course_id'));
    }

    public function test_an_employee_who_is_refused_the_import_creates_no_enrolment(): void
    {
        $before = DB::table('lms_course_enroll')->count();

        $this->assertSame(403, $this->send('POST', '/api/lmsAssignment/import', [], $this->alice, ['file' => $this->csv("E-ALICE,C52,\n")])->getStatusCode());
        $this->assertSame($before, DB::table('lms_course_enroll')->count());
    }

    // ── LMS-138: the read routes ────────────────────────────────────────────

    public function test_admin_reads_the_whole_register_of_the_organisation_and_only_that(): void
    {
        $ids = collect($this->send('GET', '/api/lmsAssignment', [], $this->admin)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->aliceAssignment, $this->bobAssignment], $ids, 'approved rows of organisation 1, not carol\'s');

        $ids = collect($this->send('GET', '/api/lmsAssignment?approval_status=pending', [], $this->admin)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->alicePending, $this->bobPending], $ids);
    }

    public function test_an_employee_reads_only_their_own_assignments(): void
    {
        $rows = $this->send('GET', '/api/lmsAssignment', [], $this->alice)->assertOk()->json('data');
        $this->assertSame([$this->aliceAssignment], collect($rows)->pluck('id')->all());
        $this->assertSame('Alice Ng', $rows[0]['learner_name'], 'the response shape is unchanged');

        // the approval-queue and the "all" views are still only their own
        $ids = collect($this->send('GET', '/api/lmsAssignment?approval_status=pending', [], $this->alice)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->alicePending], $ids);
        $ids = collect($this->send('GET', '/api/lmsAssignment?approval_status=all', [], $this->alice)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->aliceAssignment, $this->alicePending], $ids);
    }

    public function test_a_search_cannot_widen_an_employees_view(): void
    {
        $ids = collect($this->send('GET', '/api/lmsAssignment?search=Bob', [], $this->alice)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([], $ids);
    }

    public function test_stats_are_tenant_wide_for_admin_and_personal_for_an_employee(): void
    {
        $admin = $this->send('GET', '/api/lmsAssignment/stats', [], $this->admin)->assertOk()->json('data');
        $this->assertSame(4, $admin['total_assigned']);
        $this->assertSame(2, $admin['pending_approval']);

        $alice = $this->send('GET', '/api/lmsAssignment/stats', [], $this->alice)->assertOk()->json('data');
        $this->assertSame(2, $alice['total_assigned'], 'her approved row and her pending request');
        $this->assertSame(1, $alice['pending_approval']);
        $this->assertSame(['total_assigned', 'in_progress', 'completed', 'overdue', 'pending_approval'], array_keys($alice), 'same shape');
    }

    public function test_enrollments_are_tenant_wide_for_admin_and_personal_for_an_employee(): void
    {
        $rows = $this->send('GET', '/api/lmsAssignment/enrollments', [], $this->admin)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$this->alice, $this->bob], collect($rows)->pluck('user_id')->all());
        $this->assertArrayHasKey('employee_no', $rows[0]);

        $rows = $this->send('GET', '/api/lmsAssignment/enrollments', [], $this->alice)->assertOk()->json('data');
        $this->assertSame([$this->alice], collect($rows)->pluck('user_id')->all());
    }

    public function test_the_learner_directory_is_for_admin_and_hr_only(): void
    {
        $r = $this->send('GET', '/api/lmsAssignment/learners', [], $this->alice);
        $this->assertSame(403, $r->getStatusCode());
        $this->assertStringNotContainsString('@t1.test', $r->getContent(), 'no e-mail address in a refusal');

        $rows = $this->send('GET', '/api/lmsAssignment/learners?search=@', [], $this->admin)->assertOk()->json('data');
        $this->assertNotEmpty($rows);
        $this->assertSame(['id', 'employee_no', 'email', 'name'], array_keys($rows[0]));
        $this->assertNotContains($this->carol, collect($rows)->pluck('id')->all(), 'another organisation\'s people are not in the directory');
        $this->assertNotContains($this->adminT2, collect($rows)->pluck('id')->all());

        $this->assertSame(200, $this->send('GET', '/api/lmsAssignment/learners', [], $this->hr)->getStatusCode());
    }

    // ── LMS-037: bulkReview ─────────────────────────────────────────────────

    public function test_bulk_approve_creates_the_enrolment_exactly_as_the_single_review_does(): void
    {
        $this->assertSame(0, DB::table('lms_course_enroll')->where('course_id', 51)->count());

        // single review of alice's request, bulk review of bob's
        $this->assertSame(200, $this->send('POST', "/api/lmsAssignment/review/{$this->alicePending}", ['decision' => 'approved'], $this->admin)->getStatusCode());
        $r = $this->send('POST', '/api/lmsAssignment/bulkReview', ['ids' => [$this->bobPending], 'decision' => 'approved'], $this->admin);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(1, $r->json('data.affected'));

        $alice = DB::table('lms_course_enroll')->where('user_id', $this->alice)->where('course_id', 51)->whereNull('deleted_at')->get();
        $bob = DB::table('lms_course_enroll')->where('user_id', $this->bob)->where('course_id', 51)->whereNull('deleted_at')->get();
        $this->assertCount(1, $alice);
        $this->assertCount(1, $bob, 'bulk approve now creates the enrolment');
        $this->assertSame($alice[0]->status, $bob[0]->status);
        $this->assertSame('enrolled', $bob[0]->status);
        $this->assertSame(1, (int) $bob[0]->sub_institute_id);
        $this->assertSame('approved', DB::table('lms_assignments')->where('id', $this->bobPending)->value('approval_status'));
    }

    public function test_bulk_review_records_the_reviewer_from_the_token_not_the_body(): void
    {
        // `user_id` in the body names bob; the reviewer is whoever holds the token
        $this->send('POST', '/api/lmsAssignment/bulkReview', ['ids' => [$this->alicePending, $this->bobPending], 'decision' => 'approved', 'user_id' => $this->bob], $this->admin)->assertOk();

        foreach ([$this->alicePending, $this->bobPending] as $id) {
            $row = DB::table('lms_assignments')->where('id', $id)->first();
            $this->assertSame($this->admin, (int) $row->reviewed_by);
            $this->assertNotNull($row->reviewed_at);
        }
    }

    public function test_the_single_review_also_takes_the_reviewer_from_the_token(): void
    {
        $this->send('POST', "/api/lmsAssignment/review/{$this->alicePending}", ['decision' => 'rejected', 'user_id' => $this->bob], $this->admin)->assertOk();

        $this->assertSame($this->admin, (int) DB::table('lms_assignments')->where('id', $this->alicePending)->value('reviewed_by'));
    }

    public function test_bulk_reject_withdraws_an_existing_enrolment_as_the_single_review_does(): void
    {
        DB::table('lms_course_enroll')->insert(['user_id' => $this->alice, 'course_id' => 51, 'sub_institute_id' => 1, 'status' => 'pending', 'start_date' => '2026-12-01']);
        DB::table('lms_course_enroll')->insert(['user_id' => $this->bob, 'course_id' => 51, 'sub_institute_id' => 1, 'status' => 'pending', 'start_date' => '2026-12-01']);

        $this->send('POST', "/api/lmsAssignment/review/{$this->alicePending}", ['decision' => 'rejected'], $this->admin)->assertOk();
        $this->send('POST', '/api/lmsAssignment/bulkReview', ['ids' => [$this->bobPending], 'decision' => 'rejected'], $this->admin)->assertOk();

        $this->assertNotNull(DB::table('lms_course_enroll')->where('user_id', $this->alice)->where('course_id', 51)->value('deleted_at'));
        $this->assertNotNull(DB::table('lms_course_enroll')->where('user_id', $this->bob)->where('course_id', 51)->value('deleted_at'), 'bulk reject revokes like the single review');
        $this->assertSame('rejected', DB::table('lms_assignments')->where('id', $this->bobPending)->value('approval_status'));
    }

    public function test_bulk_review_skips_another_organisations_request_and_an_already_reviewed_one(): void
    {
        $r = $this->send('POST', '/api/lmsAssignment/bulkReview', ['ids' => [$this->bobPending, $this->carolPending, $this->bobAssignment], 'decision' => 'approved'], $this->admin);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(1, $r->json('data.affected'));
        $this->assertSame(2, $r->json('data.skipped'));
        $this->assertSame('pending', DB::table('lms_assignments')->where('id', $this->carolPending)->value('approval_status'));
        $this->assertSame(1, DB::table('lms_course_enroll')->where('user_id', $this->carol)->where('course_id', 60)->count(), 'carol keeps only the enrolment she already had');
    }

    public function test_an_employee_cannot_bulk_review(): void
    {
        $r = $this->send('POST', '/api/lmsAssignment/bulkReview', ['ids' => [$this->alicePending], 'decision' => 'approved'], $this->alice);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('pending', DB::table('lms_assignments')->where('id', $this->alicePending)->value('approval_status'));
    }

    // ── control: no token, no access ────────────────────────────────────────

    public function test_nothing_here_answers_without_a_token(): void
    {
        foreach ([['GET', '/api/lmsAssignment'], ['GET', '/api/lmsAssignment/stats'], ['GET', '/api/lmsAssignment/enrollments'], ['GET', '/api/lmsAssignment/learners'],
                  ['POST', '/api/lmsAssignment/import'], ['POST', "/api/lmsAssignment/updateStatus/{$this->bobAssignment}"], ['POST', '/api/lmsAssignment/bulkUpdateStatus'], ['POST', '/api/lmsAssignment/bulkReview']] as [$method, $uri]) {
            $this->assertSame(401, $this->json($method, $uri, [], ['Accept' => 'application/json'])->getStatusCode(), "$method $uri");
        }
    }
}
