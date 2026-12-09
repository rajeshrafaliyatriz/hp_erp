<?php

/**
 * S5 / track B1, item 4 - "I'm teaching": the trainer's own sessions, and the two session routes a trainer needs for THEIR session (the attendee list and marking attendance).
 *
 * A trainer is a person with a live, active `lms_trainers` row of their own organisation whose user_id is theirs; a session is theirs when its trainer_id names that row. Everything else about the
 * Sessions routes stays admin / HR only (T2, LMS-041 / 042 / 044), and marking attendance still goes through the one completion door (S1, LMS-045).
 *
 * Runs on PHPUnit's in-memory SQLite; nothing here touches a real database.
 *
 * G-HARNESS-01: the controller caches the caller's identity on its own instance and the router keeps one instance per route for the life of the test application, so send() flushes the cached
 * controllers before every request. A production request is a fresh process and never needs it.
 */

namespace Tests\Feature;

use App\Http\Controllers\Api\LmsSessionController;
use App\Models\auth\tbluserModel;
use App\Services\Lms\CourseLifecycle;
use App\Support\RoleKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

class LmsSessionTrainerTest extends TestCase
{
    use CreatesEventStore;

    /** label => tbluser id */
    private array $u = [];

    /** label => lms_virtual_classroom id */
    private array $s = [];

    /** @var object the stand-in for the completion door: it records who was synced */
    private object $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 10:00:00');
        RoleKey::flushCache();

        $this->registerTeachingRouteIfMissing();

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
            $t->string('password')->nullable();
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

        // the completion door: a recording stand-in (CourseLifecycle is final and has its own tests), so that "the trainer's attendance reaches the one door" is observable
        $this->lifecycle = new class {
            public array $calls = [];

            public function syncLearnerQuietly(int $tenant, int $userId, int $courseId, ?int $actorId = null): array
            {
                $this->calls[] = [$tenant, $userId, $courseId, $actorId];

                return [];
            }
        };
        $this->app->instance(CourseLifecycle::class, $this->lifecycle);

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 1],
            ['id' => 3, 'name' => 'HR Manager', 'role_key' => 'hr_manager', 'sub_institute_id' => 1],
            ['id' => 4, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 2],
            ['id' => 5, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 2],
        ]);
        $person = fn (string $first, int $tenant, int $profile) => DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($first), 'first_name' => $first, 'last_name' => 'Test', 'email' => strtolower($first) . '@t' . $tenant . '.test',
            'employee_no' => 'E-' . strtoupper($first), 'sub_institute_id' => $tenant, 'user_profile_id' => $profile,
        ]);
        foreach (['admin' => [1, 2], 'hr' => [1, 3], 'tara' => [1, 1], 'tom' => [1, 1], 'inactive' => [1, 1], 'removed' => [1, 1], 'wrongorg' => [1, 1], 'adminTrainer' => [1, 2],
            'alice' => [1, 1], 'bob' => [1, 1], 'eve' => [1, 1], 'frank' => [1, 1], 'gus' => [1, 1], 'dave' => [1, 1], 'carol' => [2, 4], 'adminT2' => [2, 5], 'foreignTrainer' => [2, 4]] as $label => [$tenant, $profile]) {
            $this->u[$label] = $person(ucfirst($label), $tenant, $profile);
        }

        DB::table('sub_std_map')->insert([
            ['id' => 50, 'display_name' => 'Fire Safety', 'sub_institute_id' => 1],
            ['id' => 51, 'display_name' => 'Data Privacy', 'sub_institute_id' => 1],
            ['id' => 60, 'display_name' => 'Foreign Course', 'sub_institute_id' => 2],
        ]);

        // Tara and Tom are internal trainers; "inactive" is switched off, "removed" is deleted, "wrongorg" has a trainer row of ANOTHER organisation, the administrator is a trainer too
        $trainer = fn (string $label, int $tenant, array $extra = []) => DB::table('lms_trainers')->insertGetId(array_merge(['sub_institute_id' => $tenant, 'user_id' => $this->u[$label], 'name' => ucfirst($label) . ' Trainer', 'email' => $label . '@t.test', 'status' => 1], $extra));
        $tara = $trainer('tara', 1);
        $tom = $trainer('tom', 1);
        $inactive = $trainer('inactive', 1, ['status' => 0]);
        $removed = $trainer('removed', 1, ['deleted_at' => '2026-11-01 00:00:00']);
        $wrongorg = $trainer('wrongorg', 2);
        $adminTrainer = $trainer('adminTrainer', 1);
        $foreign = $trainer('foreignTrainer', 2);

        $session = function (string $label, int $tenant, ?int $trainerId, string $date, array $extra = []) {
            $this->s[$label] = DB::table('lms_virtual_classroom')->insertGetId(array_merge([
                'room_name' => $label, 'session_type' => 'classroom', 'trainer_name' => 'Typed Name', 'trainer_id' => $trainerId, 'venue' => 'Room 1', 'url' => 'https://meet.example.test/' . $label, 'password' => 'secret',
                'seats_total' => 10, 'event_date' => $date, 'from_time' => '10:00:00', 'to_time' => '11:00:00', 'status' => '1', 'sub_institute_id' => $tenant, 'course_id' => $tenant === 1 ? 50 : 60,
            ], $extra));
        };
        // Tara's: far past (out of the window), 30 days ago exactly (in), yesterday, today (two, ordered by time), next month, one deleted, one in ANOTHER organisation that names her row
        $session('ancient', 1, $tara, '2026-10-25');
        $session('edge', 1, $tara, '2026-11-09');
        $session('yesterday', 1, $tara, '2026-12-08', ['course_id' => 51]);
        $session('today_late', 1, $tara, '2026-12-09', ['from_time' => '15:00:00', 'to_time' => '16:00:00']);
        $session('today_early', 1, $tara, '2026-12-09', ['from_time' => '09:00:00', 'to_time' => '10:00:00', 'course_id' => null, 'venue' => null, 'url' => null]);
        $session('next_month', 1, $tara, '2027-01-12', ['seats_total' => null]);
        $session('deleted', 1, $tara, '2026-12-15', ['deleted_at' => '2026-12-01 00:00:00']);
        $session('poisoned', 2, $tara, '2026-12-12');
        // other people's
        $session('tom_s', 1, $tom, '2026-12-12');
        $session('nobody_s', 1, null, '2026-12-12');
        $session('inactive_s', 1, $inactive, '2026-12-12');
        $session('removed_s', 1, $removed, '2026-12-12');
        $session('wrongorg_s', 1, $wrongorg, '2026-12-12');
        $session('admin_s', 1, $adminTrainer, '2026-12-12');
        $session('foreign_s', 2, $foreign, '2026-12-12');

        $register = fn (string $sessionLabel, string $who, string $status, int $tenant = 1, ?string $deleted = null) => DB::table('lms_session_registrations')->insert([
            'session_id' => $this->s[$sessionLabel], 'user_id' => $this->u[$who], 'status' => $status, 'registered_at' => '2026-12-01 09:00:00', 'sub_institute_id' => $tenant, 'deleted_at' => $deleted,
        ]);
        foreach (['today_late'] as $label) {
            $register($label, 'alice', 'registered');
            $register($label, 'bob', 'attended');
            $register($label, 'eve', 'no-show');
            $register($label, 'frank', 'cancelled');
            $register($label, 'gus', 'registered', 1, '2026-12-02 00:00:00');   // a deleted registration counts nowhere
            $register($label, 'dave', 'registered');
        }
        $register('yesterday', 'alice', 'attended');
        $register('yesterday', 'bob', 'attended');
        $register('tom_s', 'alice', 'registered');
        $register('inactive_s', 'alice', 'registered');
        $register('foreign_s', 'carol', 'registered', 2);
        $register('poisoned', 'carol', 'registered', 2);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        RoleKey::flushCache();
        parent::tearDown();
    }

    /** The route line the lead adds to routes/api.php; registered here only until it is there. */
    private function registerTeachingRouteIfMissing(): void
    {
        foreach ($this->app['router']->getRoutes() as $route) {
            if ($route->uri() === 'api/lms/sessions/teaching') {
                return;
            }
        }
        Route::middleware('api')->prefix('api')->group(function () {
            Route::get('/lms/sessions/teaching', [LmsSessionController::class, 'teaching']);
        });
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();
    }

    private function send(string $method, string $uri, array $data, string $who)
    {
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }

        $headers = ['Authorization' => 'Bearer ' . tbluserModel::find($this->u[$who])->createToken('t')->plainTextToken, 'Accept' => 'application/json'];

        return $this->json($method, $uri, $data, $headers);
    }

    private function regStatus(string $session, string $who): ?string
    {
        return DB::table('lms_session_registrations')->where('session_id', $this->s[$session])->where('user_id', $this->u[$who])->value('status');
    }

    // ------------------------------------------------------------------ GET /lms/sessions/teaching

    public function test_a_trainer_gets_their_own_sessions_of_the_past_30_days_and_the_future_with_counts(): void
    {
        $r = $this->send('GET', '/api/lms/sessions/teaching', [], 'tara');

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertTrue($r->json('status'));
        $this->assertTrue($r->json('data.is_trainer'));
        $sessions = $r->json('data.sessions');
        $this->assertSame(
            ['edge', 'yesterday', 'today_early', 'today_late', 'next_month'],
            array_column($sessions, 'title'),
            'by date, then by time: 30 days ago is in, 45 days ago is out, a deleted session, another organisation\'s session and other trainers\' sessions are not there'
        );
        $this->assertSame(
            ['id', 'title', 'course_id', 'course_title', 'event_date', 'from_time', 'to_time', 'session_type', 'venue', 'url', 'seats_total', 'registered', 'attended', 'no_show', 'status'],
            array_keys($sessions[0])
        );

        $late = collect($sessions)->firstWhere('title', 'today_late');
        $this->assertSame($this->s['today_late'], $late['id']);
        $this->assertSame([50, 'Fire Safety', '2026-12-09', '15:00:00', '16:00:00', 'classroom', 'Room 1', 'https://meet.example.test/today_late', 10, '1'], [
            $late['course_id'], $late['course_title'], $late['event_date'], $late['from_time'], $late['to_time'], $late['session_type'], $late['venue'], $late['url'], $late['seats_total'], $late['status'],
        ]);
        $this->assertSame([2, 1, 1], [$late['registered'], $late['attended'], $late['no_show']], 'Alice and Dave are still to be marked; Bob attended; Eve was a no-show; Frank cancelled and Gus\'s deleted registration count nowhere');

        $yesterday = collect($sessions)->firstWhere('title', 'yesterday');
        $this->assertSame([51, 'Data Privacy', 0, 2, 0], [$yesterday['course_id'], $yesterday['course_title'], $yesterday['registered'], $yesterday['attended'], $yesterday['no_show']]);

        $early = collect($sessions)->firstWhere('title', 'today_early');
        $this->assertSame([null, null, null, null, 0, 0, 0], [$early['course_id'], $early['course_title'], $early['venue'], $early['url'], $early['registered'], $early['attended'], $early['no_show']], 'a session with no course, venue or link says so');
        $this->assertNull(collect($sessions)->firstWhere('title', 'next_month')['seats_total']);

        $this->assertStringNotContainsString('secret', $r->getContent(), 'the room password never leaves');
    }

    public function test_everybody_who_is_not_a_trainer_gets_an_empty_answer_not_an_error(): void
    {
        foreach (['alice', 'dave', 'admin', 'hr', 'carol', 'adminT2'] as $who) {
            $r = $this->send('GET', '/api/lms/sessions/teaching', [], $who);
            $this->assertSame(200, $r->getStatusCode(), "{$who}: " . $r->getContent());
            $this->assertSame(['status' => true, 'data' => ['is_trainer' => false, 'sessions' => []]], $r->json(), $who);
        }
    }

    public function test_only_a_live_active_trainer_row_of_the_callers_own_organisation_makes_a_trainer(): void
    {
        foreach (['inactive' => 'switched off (status 0)', 'removed' => 'soft-deleted', 'wrongorg' => 'a trainer row of ANOTHER organisation'] as $who => $why) {
            $r = $this->send('GET', '/api/lms/sessions/teaching', [], $who);
            $this->assertSame(200, $r->getStatusCode());
            $this->assertFalse($r->json('data.is_trainer'), "{$who}: {$why}");
            $this->assertSame([], $r->json('data.sessions'), $who);
        }
        // the other organisation's own trainer sees that organisation's session only
        $r = $this->send('GET', '/api/lms/sessions/teaching', [], 'foreignTrainer');
        $this->assertSame(['foreign_s'], array_column($r->json('data.sessions'), 'title'));
    }

    public function test_an_administrator_who_is_also_a_trainer_sees_their_own_sessions_only(): void
    {
        $r = $this->send('GET', '/api/lms/sessions/teaching', [], 'adminTrainer');

        $this->assertTrue($r->json('data.is_trainer'));
        $this->assertSame(['admin_s'], array_column($r->json('data.sessions'), 'title'), 'not every session of the organisation');
    }

    public function test_nothing_in_the_request_can_make_somebody_a_trainer_or_somebody_elses_sessions_theirs(): void
    {
        $uri = '/api/lms/sessions/teaching?user_id=' . $this->u['tara'] . '&trainer_id=1&sub_institute_id=1&user_profile_name=admin&role=trainer';

        $r = $this->send('GET', $uri, [], 'alice');

        $this->assertFalse($r->json('data.is_trainer'));
        $this->assertSame([], $r->json('data.sessions'));
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();   // the previous request's identity must not answer this one
        }
        $this->assertSame(401, $this->getJson('/api/lms/sessions/teaching', ['Accept' => 'application/json'])->getStatusCode(), 'no token, no answer');
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_sessions(): void
    {
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $count = function () use (&$queries): int {
            foreach (app('router')->getRoutes() as $route) {
                $route->flushController();
            }
            $headers = ['Authorization' => 'Bearer ' . tbluserModel::find($this->u['tara'])->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
            $queries = [];
            $this->assertSame(200, $this->json('GET', '/api/lms/sessions/teaching', [], $headers)->getStatusCode());

            return count($queries);
        };
        $count();   // warm the per-process role cache
        $small = $count();

        $tara = DB::table('lms_trainers')->where('user_id', $this->u['tara'])->value('id');
        for ($i = 0; $i < 40; $i++) {
            $id = DB::table('lms_virtual_classroom')->insertGetId(['room_name' => "bulk{$i}", 'trainer_id' => $tara, 'event_date' => '2026-12-20', 'from_time' => '09:00:00', 'sub_institute_id' => 1, 'course_id' => 50]);
            DB::table('lms_session_registrations')->insert(['session_id' => $id, 'user_id' => $this->u['alice'], 'status' => 'registered', 'sub_institute_id' => 1]);
        }

        $this->assertSame($small, $count(), 'the same queries for 5 sessions and for 45');
        $this->assertLessThanOrEqual(12, $small);
        $this->assertCount(45, $this->send('GET', '/api/lms/sessions/teaching', [], 'tara')->json('data.sessions'));
    }

    // ------------------------------------------------------------------ the trainer reads the attendees of THEIR session

    public function test_the_trainer_of_a_session_lists_its_attendees(): void
    {
        $r = $this->send('GET', "/api/lms/sessions/{$this->s['today_late']}/attendees", [], 'tara');

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $names = collect($r->json('data'))->pluck('learner_name')->sort()->values()->all();
        $this->assertSame(['Alice Test', 'Bob Test', 'Dave Test', 'Eve Test', 'Frank Test'], $names, 'every registrant of the session, the deleted registration aside');
        $this->assertSame('E-ALICE', collect($r->json('data'))->firstWhere('learner_name', 'Alice Test')['employee_no']);
    }

    public function test_a_different_trainers_session_a_non_trainer_and_a_switched_off_trainer_are_refused(): void
    {
        $uri = fn (string $session) => "/api/lms/sessions/{$this->s[$session]}/attendees";

        $this->assertSame(403, $this->send('GET', $uri('tom_s'), [], 'tara')->getStatusCode(), 'Tom\'s session is not Tara\'s');
        $this->assertSame(403, $this->send('GET', $uri('tom_s'), [], 'alice')->getStatusCode(), 'a learner on it');
        $this->assertSame(403, $this->send('GET', $uri('nobody_s'), [], 'tara')->getStatusCode(), 'a session with no trainer');
        $this->assertSame(403, $this->send('GET', $uri('today_late'), [], 'tom')->getStatusCode(), 'Tom on Tara\'s');
        $this->assertSame(403, $this->send('GET', $uri('inactive_s'), [], 'inactive')->getStatusCode(), 'a trainer switched off');
        $this->assertSame(403, $this->send('GET', $uri('removed_s'), [], 'removed')->getStatusCode(), 'a trainer removed');
        $this->assertSame(403, $this->send('GET', $uri('wrongorg_s'), [], 'wrongorg')->getStatusCode(), 'a trainer row of another organisation');
        $this->assertSame(403, $this->send('GET', $uri('poisoned'), [], 'tara')->getStatusCode(), 'a session of ANOTHER organisation that names her trainer row');
        $this->assertSame(403, $this->send('GET', $uri('foreign_s'), [], 'tara')->getStatusCode(), 'another organisation\'s own trainer session');
        $this->assertSame(403, $this->send('GET', $uri('deleted'), [], 'tara')->getStatusCode(), 'a deleted session');
    }

    public function test_admin_hr_and_the_tenant_rules_of_the_attendee_list_are_unchanged(): void
    {
        foreach (['admin', 'hr'] as $who) {
            $this->assertSame(200, $this->send('GET', "/api/lms/sessions/{$this->s['today_late']}/attendees", [], $who)->getStatusCode(), $who);
            $this->assertSame(200, $this->send('GET', "/api/lms/sessions/{$this->s['tom_s']}/attendees", [], $who)->getStatusCode(), "{$who} sees every session");
        }
        $this->assertSame(404, $this->send('GET', "/api/lms/sessions/{$this->s['today_late']}/attendees", [], 'adminT2')->getStatusCode(), 'another organisation\'s administrator: 404, as before');
    }

    // ------------------------------------------------------------------ the trainer marks attendance on THEIR session

    public function test_the_trainer_marks_attendance_on_their_session_and_the_completion_door_hears_about_it(): void
    {
        $r = $this->send('POST', "/api/lms/sessions/{$this->s['today_late']}/attendance", ['user_ids' => [$this->u['alice'], $this->u['dave']], 'status' => 'attended'], 'tara');

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(2, $r->json('data.updated'));
        $this->assertSame(['attended', 'attended'], [$this->regStatus('today_late', 'alice'), $this->regStatus('today_late', 'dave')]);
        $this->assertEqualsCanonicalizing([[1, $this->u['alice'], 50, $this->u['tara']], [1, $this->u['dave'], 50, $this->u['tara']]], $this->lifecycle->calls, 'S1\'s sync ran for each learner, as the trainer');
        $events = DB::table('g2g_event')->where('type', 'training_attendance.changed')->get();
        $this->assertCount(2, $events);
        $this->assertSame([$this->u['tara']], $events->pluck('actor_id')->map(fn ($v) => (int) $v)->unique()->values()->all(), 'the trainer is the actor on the record');

        // a mistaken mark can be undone, and a no-show recorded
        $this->assertSame(200, $this->send('POST', "/api/lms/sessions/{$this->s['today_late']}/attendance", ['user_ids' => [$this->u['dave']], 'status' => 'no-show'], 'tara')->getStatusCode());
        $this->assertSame('no-show', $this->regStatus('today_late', 'dave'));
    }

    public function test_a_trainer_cannot_mark_attendance_on_somebody_elses_session(): void
    {
        $before = DB::table('lms_session_registrations')->orderBy('id')->get()->toJson();

        foreach (['tom_s', 'nobody_s', 'poisoned', 'foreign_s', 'deleted'] as $session) {
            $r = $this->send('POST', "/api/lms/sessions/{$this->s[$session]}/attendance", ['user_ids' => [$this->u['alice'], $this->u['carol']], 'status' => 'attended'], 'tara');
            $this->assertSame(403, $r->getStatusCode(), "{$session}: " . $r->getContent());
        }
        $this->assertSame(403, $this->send('POST', "/api/lms/sessions/{$this->s['today_late']}/attendance", ['user_ids' => [$this->u['alice']], 'status' => 'attended'], 'tom')->getStatusCode());
        $this->assertSame(403, $this->send('POST', "/api/lms/sessions/{$this->s['inactive_s']}/attendance", ['user_ids' => [$this->u['alice']], 'status' => 'attended'], 'inactive')->getStatusCode(), 'a switched-off trainer');
        $this->assertSame(403, $this->send('POST', "/api/lms/sessions/{$this->s['today_late']}/attendance", ['user_ids' => [$this->u['dave']], 'status' => 'attended'], 'alice')->getStatusCode(), 'a learner');

        $this->assertSame($before, DB::table('lms_session_registrations')->orderBy('id')->get()->toJson(), 'nothing was marked');
        $this->assertSame([], $this->lifecycle->calls, 'and nothing reached the completion door');
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_the_trainer_keeps_every_existing_attendance_rule(): void
    {
        $uri = "/api/lms/sessions/{$this->s['today_late']}/attendance";

        $this->assertSame(422, $this->send('POST', $uri, ['user_ids' => [$this->u['carol']], 'status' => 'attended'], 'tara')->getStatusCode(), 'somebody who is not registered cannot be marked');
        $this->assertSame(422, $this->send('POST', $uri, ['user_ids' => [$this->u['frank']], 'status' => 'attended'], 'tara')->getStatusCode(), 'a cancelled seat cannot be revived by attendance');
        $this->assertSame(422, $this->send('POST', $uri, ['user_ids' => [$this->u['alice']], 'status' => 'cancelled'], 'tara')->getStatusCode(), 'a trainer cannot cancel a seat through attendance');
        $this->assertSame('registered', $this->regStatus('today_late', 'alice'));
        $this->assertSame('cancelled', $this->regStatus('today_late', 'frank'));
        $this->assertSame([], $this->lifecycle->calls);
    }

    public function test_admin_still_marks_attendance_on_any_session_and_the_other_organisation_still_cannot(): void
    {
        $this->assertSame(200, $this->send('POST', "/api/lms/sessions/{$this->s['tom_s']}/attendance", ['user_ids' => [$this->u['alice']], 'status' => 'attended'], 'admin')->getStatusCode());
        $this->assertSame(1, count($this->lifecycle->calls));
        $this->assertSame(404, $this->send('POST', "/api/lms/sessions/{$this->s['tom_s']}/attendance", ['user_ids' => [$this->u['alice']], 'status' => 'no-show'], 'adminT2')->getStatusCode());
    }

    // ------------------------------------------------------------------ a trainer is not an administrator

    public function test_a_trainer_gains_nothing_else_on_the_sessions_routes(): void
    {
        $session = $this->s['today_late'];
        $body = ['room_name' => 'New session', 'event_date' => '2026-12-20', 'from_time' => '09:00', 'to_time' => '10:00', 'seats_total' => 5];

        $this->assertSame(403, $this->send('POST', '/api/lms/sessions', $body, 'tara')->getStatusCode(), 'schedule');
        $this->assertSame(403, $this->send('PUT', "/api/lms/sessions/{$session}", $body, 'tara')->getStatusCode(), 'edit');
        $this->assertSame(403, $this->send('DELETE', "/api/lms/sessions/{$session}", [], 'tara')->getStatusCode(), 'delete');
        $this->assertSame(403, $this->send('POST', "/api/lms/sessions/{$session}/register", ['learner_id' => $this->u['gus']], 'tara')->getStatusCode(), 'register somebody else');
        $this->assertSame(1, DB::table('lms_virtual_classroom')->where('id', $session)->whereNull('deleted_at')->count());
        $this->assertNull(DB::table('lms_session_registrations')->where('session_id', $session)->where('user_id', $this->u['gus'])->whereNull('deleted_at')->value('id'));
    }
}
