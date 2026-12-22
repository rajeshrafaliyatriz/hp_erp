<?php

/**
 * S0 security slice, track T2 - Sessions & Calendar (LMS-041, LMS-042, LMS-044).
 *
 * Before the fix: any employee could list a session's attendees with e-mail addresses (LMS-041); cancelling a registration had no tenant condition, an admin could
 * register a learner of another organisation, and `trainer_id` was never validated so a foreign trainer's name and e-mail could be reached through the left join
 * (LMS-042); a learner or admin could overwrite 'attended' / 'no-show' with 'cancelled' and deleting a session erased its attendance (LMS-044).
 *
 * Runs on PHPUnit's in-memory SQLite; nothing here touches a real database.
 *
 * G-HARNESS-01: the controller caches the caller's identity on its own instance and the router keeps one instance per route for the life of the test
 * application, so send() flushes the cached controllers before every request. A production request is a fresh process and never needs it.
 */

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

class LmsSessionSecurityTest extends TestCase
{
    use CreatesEventStore;

    private int $admin;
    private int $hr;
    private int $alice;      // employee, organisation 1, registered
    private int $bob;        // employee, organisation 1, attended
    private int $dave;       // employee, organisation 1, not on the session
    private int $carol;      // employee, organisation 2
    private int $adminT2;

    private int $session;    // organisation 1
    private int $foreignSession; // organisation 2
    private int $trainer;    // organisation 1
    private int $foreignTrainer; // organisation 2

    private string $date;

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
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
            $t->softDeletes();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->string('display_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->softDeletes();
        });
        Schema::create('lms_trainers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('name');
            $t->string('email')->nullable();
            $t->tinyInteger('status')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_virtual_classroom', function ($t) {
            $t->id();
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('course_id')->nullable();
            $t->string('room_name')->nullable();
            $t->string('session_type')->nullable()->default('virtual');
            $t->text('description')->nullable();
            $t->string('trainer_name')->nullable();
            $t->string('trainer_email')->nullable();
            $t->unsignedBigInteger('trainer_id')->nullable();
            $t->string('venue')->nullable();
            $t->unsignedSmallInteger('seats_total')->nullable();
            $t->text('notes')->nullable();
            $t->date('event_date')->nullable();
            $t->time('from_time')->nullable();
            $t->time('to_time')->nullable();
            $t->text('url')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_session_registrations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('session_id');
            $t->unsignedBigInteger('user_id');
            $t->string('status')->default('registered');
            $t->timestamp('registered_at')->nullable();
            $t->unsignedBigInteger('registered_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['session_id', 'user_id'], 'lms_session_reg_session_user_unique');
        });
        // markAttendance() records one training_attendance.changed event per learner.
        $this->createEventStoreTable();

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
        $this->dave = $person('Dave', 'Iyer', 1, 1);
        $this->carol = $person('Carol', 'Foreign', 2, 4);
        $this->adminT2 = $person('Zed', 'Boss', 2, 5);

        DB::table('sub_std_map')->insert([
            ['id' => 50, 'display_name' => 'Fire Safety', 'sub_institute_id' => 1],
            ['id' => 60, 'display_name' => 'Foreign Course', 'sub_institute_id' => 2],
        ]);

        $this->trainer = DB::table('lms_trainers')->insertGetId(['sub_institute_id' => 1, 'name' => 'Tara Trainer', 'email' => 'tara@t1.test']);
        $this->foreignTrainer = DB::table('lms_trainers')->insertGetId(['sub_institute_id' => 2, 'name' => 'Felix Foreign', 'email' => 'felix@t2.test']);

        $this->date = now()->addDays(10)->toDateString();
        $session = fn (int $tenant, string $name, ?int $trainerId = null) => DB::table('lms_virtual_classroom')->insertGetId([
            'room_name' => $name, 'session_type' => 'classroom', 'trainer_name' => 'Typed Name', 'trainer_id' => $trainerId, 'seats_total' => 10,
            'event_date' => $this->date, 'from_time' => '10:00', 'to_time' => '11:00', 'status' => '1', 'sub_institute_id' => $tenant, 'course_id' => $tenant === 1 ? 50 : 60,
        ]);
        $this->session = $session(1, 'Fire drill', $this->trainer);
        $this->foreignSession = $session(2, 'Foreign drill', $this->foreignTrainer);

        $register = fn (int $sessionId, int $user, int $tenant, string $status) => DB::table('lms_session_registrations')->insert([
            'session_id' => $sessionId, 'user_id' => $user, 'status' => $status, 'registered_at' => now(), 'sub_institute_id' => $tenant,
        ]);
        $register($this->session, $this->alice, 1, 'registered');
        $register($this->session, $this->bob, 1, 'attended');
        $register($this->foreignSession, $this->carol, 2, 'registered');
    }

    protected function tearDown(): void
    {
        RoleKey::flushCache();

        parent::tearDown();
    }

    private function send(string $method, string $uri, array $data, int $userId)
    {
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }

        $headers = ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken, 'Accept' => 'application/json'];

        return $this->json($method, $uri, $data, $headers);
    }

    private function regStatus(int $sessionId, int $userId): ?string
    {
        return DB::table('lms_session_registrations')->where('session_id', $sessionId)->where('user_id', $userId)->value('status');
    }

    private function body(): array
    {
        return ['room_name' => 'New session', 'event_date' => $this->date, 'from_time' => '09:00', 'to_time' => '10:00', 'seats_total' => 5];
    }

    // ── LMS-041: attendees ──────────────────────────────────────────────────

    public function test_an_employee_cannot_list_the_attendees(): void
    {
        $r = $this->send('GET', "/api/lms/sessions/{$this->session}/attendees", [], $this->alice);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertStringNotContainsString('@t1.test', $r->getContent(), 'no e-mail address in a refusal');
    }

    public function test_admin_and_hr_still_list_the_attendees(): void
    {
        foreach ([$this->admin, $this->hr] as $caller) {
            $rows = $this->send('GET', "/api/lms/sessions/{$this->session}/attendees", [], $caller)->assertOk()->json('data');

            $this->assertEqualsCanonicalizing([$this->alice, $this->bob], collect($rows)->pluck('user_id')->all());
            $this->assertEqualsCanonicalizing(['id', 'user_id', 'status', 'registered_at', 'employee_no', 'email', 'learner_name'], array_keys($rows[0]), 'the response shape is unchanged');
        }
    }

    public function test_attendees_of_another_organisations_session_is_404(): void
    {
        $this->assertSame(404, $this->send('GET', "/api/lms/sessions/{$this->foreignSession}/attendees", [], $this->admin)->getStatusCode());
        $this->assertSame(404, $this->send('GET', "/api/lms/sessions/{$this->session}/attendees", [], $this->adminT2)->getStatusCode());
        $this->assertSame(404, $this->send('GET', '/api/lms/sessions/99999/attendees', [], $this->admin)->getStatusCode());
    }

    // ── LMS-042: register ───────────────────────────────────────────────────

    public function test_a_learner_still_registers_themselves(): void
    {
        $r = $this->send('POST', "/api/lms/sessions/{$this->session}/register", [], $this->dave);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame('registered', $this->regStatus($this->session, $this->dave));
    }

    public function test_admin_still_registers_a_colleague_of_the_same_organisation(): void
    {
        $r = $this->send('POST', "/api/lms/sessions/{$this->session}/register", ['learner_id' => $this->dave], $this->admin);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame('registered', $this->regStatus($this->session, $this->dave));
    }

    public function test_admin_cannot_register_a_learner_of_another_organisation(): void
    {
        $r = $this->send('POST', "/api/lms/sessions/{$this->session}/register", ['learner_id' => $this->carol], $this->admin);

        $this->assertSame(404, $r->getStatusCode(), $r->getContent());
        $this->assertNull($this->regStatus($this->session, $this->carol), 'no registration was written');
        $this->assertSame(0, DB::table('lms_session_registrations')->where('user_id', $this->carol)->where('session_id', $this->session)->count());
    }

    public function test_a_learner_id_that_names_nobody_is_refused(): void
    {
        $this->assertSame(404, $this->send('POST', "/api/lms/sessions/{$this->session}/register", ['learner_id' => 999999], $this->admin)->getStatusCode());
        $this->assertSame(422, $this->send('POST', "/api/lms/sessions/{$this->session}/register", ['learner_id' => 'abc'], $this->admin)->getStatusCode());
    }

    public function test_an_employee_cannot_register_somebody_else(): void
    {
        $r = $this->send('POST', "/api/lms/sessions/{$this->session}/register", ['learner_id' => $this->dave], $this->alice);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertNull($this->regStatus($this->session, $this->dave));
    }

    public function test_registering_on_another_organisations_session_is_404(): void
    {
        $this->assertSame(404, $this->send('POST', "/api/lms/sessions/{$this->foreignSession}/register", [], $this->dave)->getStatusCode());
        $this->assertSame(404, $this->send('POST', "/api/lms/sessions/{$this->foreignSession}/register", ['learner_id' => $this->dave], $this->admin)->getStatusCode());
        $this->assertNull($this->regStatus($this->foreignSession, $this->dave));
    }

    // ── LMS-042 + LMS-044: cancel ───────────────────────────────────────────

    public function test_a_registered_learner_still_cancels_their_own_seat(): void
    {
        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", [], $this->alice);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('cancelled', $this->regStatus($this->session, $this->alice));
        $this->assertSame(['id'], array_keys($r->json('data')));
    }

    public function test_admin_still_cancels_somebody_elses_registered_seat(): void
    {
        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", ['learner_id' => $this->alice], $this->admin);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('cancelled', $this->regStatus($this->session, $this->alice));
    }

    public function test_a_learner_cannot_erase_an_attended_record(): void
    {
        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", [], $this->bob);

        $this->assertSame(409, $r->getStatusCode(), $r->getContent());
        $this->assertStringContainsString('attended', (string) $r->json('message'));
        $this->assertSame('attended', $this->regStatus($this->session, $this->bob));
    }

    public function test_a_learner_cannot_erase_a_no_show_record(): void
    {
        DB::table('lms_session_registrations')->where('session_id', $this->session)->where('user_id', $this->alice)->update(['status' => 'no-show']);

        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", [], $this->alice);

        $this->assertSame(409, $r->getStatusCode(), $r->getContent());
        $this->assertSame('no-show', $this->regStatus($this->session, $this->alice));
    }

    public function test_not_even_an_admin_cancels_over_an_attended_record(): void
    {
        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", ['learner_id' => $this->bob], $this->admin);

        $this->assertSame(409, $r->getStatusCode(), $r->getContent());
        $this->assertSame('attended', $this->regStatus($this->session, $this->bob));
    }

    public function test_cancelling_a_cancelled_or_missing_registration_is_still_404(): void
    {
        DB::table('lms_session_registrations')->where('user_id', $this->alice)->update(['status' => 'cancelled']);

        $this->assertSame(404, $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", [], $this->alice)->getStatusCode());
        $this->assertSame(404, $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", [], $this->dave)->getStatusCode());
    }

    public function test_another_organisations_admin_cannot_cancel_a_registration_here(): void
    {
        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", ['learner_id' => $this->alice], $this->adminT2);

        $this->assertSame(404, $r->getStatusCode(), $r->getContent());
        $this->assertSame('registered', $this->regStatus($this->session, $this->alice));

        // and a learner of another organisation cancelling by session id
        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", [], $this->carol);
        $this->assertSame(404, $r->getStatusCode());
    }

    public function test_an_employee_cannot_cancel_a_colleagues_seat(): void
    {
        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}/register", ['learner_id' => $this->alice], $this->dave);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('registered', $this->regStatus($this->session, $this->alice));
    }

    // ── LMS-044: deleting a session ─────────────────────────────────────────

    public function test_a_session_with_recorded_attendance_cannot_be_deleted(): void
    {
        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}", [], $this->admin);

        $this->assertSame(409, $r->getStatusCode(), $r->getContent());
        $this->assertStringContainsString('has recorded attendance', (string) $r->json('message'));
        $this->assertNull(DB::table('lms_virtual_classroom')->where('id', $this->session)->value('deleted_at'));
        $this->assertSame(0, DB::table('lms_session_registrations')->where('session_id', $this->session)->whereNotNull('deleted_at')->count(), 'no registration was erased');
        $this->assertSame('attended', $this->regStatus($this->session, $this->bob));
    }

    public function test_a_session_without_attendance_is_deleted_as_before(): void
    {
        DB::table('lms_session_registrations')->where('session_id', $this->session)->where('user_id', $this->bob)->update(['status' => 'registered']);

        $r = $this->send('DELETE', "/api/lms/sessions/{$this->session}", [], $this->admin);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(['id' => $this->session], $r->json('data'));
        $this->assertNotNull(DB::table('lms_virtual_classroom')->where('id', $this->session)->value('deleted_at'));
        $this->assertSame(2, DB::table('lms_session_registrations')->where('session_id', $this->session)->whereNotNull('deleted_at')->count(), 'its registrations go with it, as before');
    }

    public function test_a_no_show_alone_does_not_block_deleting_a_session(): void
    {
        DB::table('lms_session_registrations')->where('session_id', $this->session)->where('user_id', $this->bob)->update(['status' => 'no-show']);

        $this->assertSame(200, $this->send('DELETE', "/api/lms/sessions/{$this->session}", [], $this->admin)->getStatusCode());
    }

    public function test_deleting_another_organisations_session_is_404_and_an_employee_is_refused(): void
    {
        $this->assertSame(404, $this->send('DELETE', "/api/lms/sessions/{$this->foreignSession}", [], $this->admin)->getStatusCode());
        $this->assertNull(DB::table('lms_virtual_classroom')->where('id', $this->foreignSession)->value('deleted_at'));
        $this->assertSame(403, $this->send('DELETE', "/api/lms/sessions/{$this->session}", [], $this->alice)->getStatusCode());
    }

    // ── attendance: tenant control ──────────────────────────────────────────

    public function test_admin_still_marks_attendance_and_another_organisation_cannot(): void
    {
        $r = $this->send('POST', "/api/lms/sessions/{$this->session}/attendance", ['user_ids' => [$this->alice], 'status' => 'attended'], $this->admin);
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('attended', $this->regStatus($this->session, $this->alice));

        $r = $this->send('POST', "/api/lms/sessions/{$this->session}/attendance", ['user_ids' => [$this->bob], 'status' => 'no-show'], $this->adminT2);
        $this->assertSame(404, $r->getStatusCode());
        $this->assertSame('attended', $this->regStatus($this->session, $this->bob));

        $this->assertSame(403, $this->send('POST', "/api/lms/sessions/{$this->session}/attendance", ['user_ids' => [$this->alice], 'status' => 'no-show'], $this->dave)->getStatusCode());
    }

    // ── LMS-042: trainer_id ─────────────────────────────────────────────────

    public function test_a_session_is_created_with_a_trainer_of_the_same_organisation(): void
    {
        $r = $this->send('POST', '/api/lms/sessions', $this->body() + ['trainer_id' => $this->trainer], $this->admin);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame($this->trainer, (int) $r->json('data.trainer_id'));
    }

    public function test_a_session_is_created_without_a_trainer_as_before(): void
    {
        $this->assertSame(201, $this->send('POST', '/api/lms/sessions', $this->body(), $this->admin)->getStatusCode());
        $this->assertSame(201, $this->send('POST', '/api/lms/sessions', $this->body() + ['trainer_id' => null], $this->admin)->getStatusCode());
    }

    public function test_a_session_cannot_be_created_with_a_trainer_of_another_organisation_or_none(): void
    {
        $before = DB::table('lms_virtual_classroom')->count();

        $this->assertSame(422, $this->send('POST', '/api/lms/sessions', $this->body() + ['trainer_id' => $this->foreignTrainer], $this->admin)->getStatusCode());
        $this->assertSame(422, $this->send('POST', '/api/lms/sessions', $this->body() + ['trainer_id' => 999999], $this->admin)->getStatusCode());
        $this->assertSame($before, DB::table('lms_virtual_classroom')->count(), 'nothing was written');
    }

    public function test_a_soft_deleted_trainer_is_not_accepted(): void
    {
        DB::table('lms_trainers')->where('id', $this->trainer)->update(['deleted_at' => now()]);

        $this->assertSame(422, $this->send('POST', '/api/lms/sessions', $this->body() + ['trainer_id' => $this->trainer], $this->admin)->getStatusCode());
    }

    public function test_updating_a_session_validates_the_trainer_too(): void
    {
        $r = $this->send('PUT', "/api/lms/sessions/{$this->session}", $this->body() + ['trainer_id' => $this->foreignTrainer], $this->admin);

        $this->assertSame(422, $r->getStatusCode(), $r->getContent());
        $this->assertSame($this->trainer, (int) DB::table('lms_virtual_classroom')->where('id', $this->session)->value('trainer_id'), 'the trainer is unchanged');

        $this->assertSame(200, $this->send('PUT', "/api/lms/sessions/{$this->session}", $this->body() + ['trainer_id' => null], $this->admin)->getStatusCode());
        $this->assertNull(DB::table('lms_virtual_classroom')->where('id', $this->session)->value('trainer_id'), 'a trainer can still be cleared');
    }

    public function test_the_calendar_does_not_expose_another_organisations_trainer(): void
    {
        // a row written before the validation existed: this organisation's session pointing at another organisation's trainer
        DB::table('lms_virtual_classroom')->where('id', $this->session)->update(['trainer_id' => $this->foreignTrainer]);

        $rows = $this->send('GET', "/api/lms/sessions?from={$this->date}&to={$this->date}", [], $this->dave)->assertOk()->json('data');
        $row = collect($rows)->firstWhere('id', $this->session);

        $this->assertNotNull($row);
        $this->assertSame('Typed Name', $row['trainer_name'], 'falls back to the typed name');
        $this->assertNull($row['trainer_record_email']);
        $this->assertStringNotContainsString('Felix', json_encode($rows));
        $this->assertStringNotContainsString('felix@', json_encode($rows));
    }

    public function test_the_calendar_still_shows_this_organisations_trainer_record(): void
    {
        $rows = $this->send('GET', "/api/lms/sessions?from={$this->date}&to={$this->date}", [], $this->dave)->assertOk()->json('data');
        $row = collect($rows)->firstWhere('id', $this->session);

        $this->assertSame('Tara Trainer', $row['trainer_name']);
        $this->assertSame('tara@t1.test', $row['trainer_record_email']);
        $this->assertSame(['id', 'room_name'], array_slice(array_keys($row), 0, 2), 'same shape');
    }

    // ── control: writes stay admin / HR ─────────────────────────────────────

    public function test_an_employee_cannot_schedule_or_edit_a_session(): void
    {
        $this->assertSame(403, $this->send('POST', '/api/lms/sessions', $this->body(), $this->alice)->getStatusCode());
        $this->assertSame(403, $this->send('PUT', "/api/lms/sessions/{$this->session}", $this->body(), $this->alice)->getStatusCode());
    }
}
