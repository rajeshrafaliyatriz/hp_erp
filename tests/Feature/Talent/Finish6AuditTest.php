<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\Api\Offboarding\OffboardingController;
use App\Http\Controllers\talent\talent_interviewschedulescontroller;
use App\Models\auth\tbluserModel;
use App\Support\OrgLocations;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE TWO NEW TYPED AUDIT LINES OF THE FINISH RUN (24 Dec 2026, track BE-6, decisions D2 and D3), on the REAL floor.
 *
 *   POST   interview-schedules/{id}/cancel   recruitment.interview_cancelled   "Hema Rao cancelled an interview, giving a reason"      (the status: Scheduled to Cancelled)
 *   DELETE offboarding/cases/{id}            offboarding.case_withdrawn        "Hema Rao withdrew the resignation of Esha Shah"       (the stage: Notice Period to Withdrawn)
 *
 * The method is the one of AuditTalentClosureRoutesTest: every request goes through ChangeFloor::beforeRequest, the REAL controller and ChangeFloor::afterResponse, on the REAL route object of the
 * route table, with a real Sanctum token, on the in-memory database. A SENTINEL text is in the request AND in the row each time, so that "never stored" means something: the reason HR typed
 * for a cancel and the note HR typed for a withdrawal never reach the log (the catalogue tracks the status only, and the floor reads nothing of the request); a refused request, another
 * organisation's record and a second press write nothing at all. Nothing is sent; only sqlite :memory:.
 */
class Finish6AuditTest extends TestCase
{
    use CreatesEventStore;

    private const ORG = 6;

    private const OTHER_ORG = 7;

    private const NOW = '2026-12-24 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        $this->createEventStoreTable();
        $this->buildWorld();

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        OrgLocations::forget();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── the world ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function buildWorld(): void
    {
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
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('status', 30)->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_interview_schedules', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('applicant_id')->nullable();
            $t->integer('round_no')->nullable();
            $t->date('interview_date')->nullable();
            $t->string('time')->nullable();
            $t->string('status')->nullable();
            $t->text('additional_notes')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_29_110000_add_cancel_columns_and_cancelled_status_to_talent_interview_schedules.php'))->up();

        // the exit cases: the create migration, the four long-text columns the centre keeps, and the withdrawal columns
        foreach (['2026_07_30_120001_create_talent_offboarding_tables', '2026_08_02_100000_add_columns_to_talent_offboarding_cases', '2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
    }

    private function person(string $first, string $last, int $tenant = self::ORG): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($first) . $tenant, 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@staff.invalid', 'sub_institute_id' => $tenant, 'status' => 1,
        ]);
    }

    private function token(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    /** An interview of a candidate at Interview Scheduled, starting tomorrow. @return array{interview: int, application: int} */
    private function interview(array $over = [], int $tenant = self::ORG): array
    {
        $application = (int) DB::table('talent_job_applications')->insertGetId(['sub_institute_id' => $tenant, 'first_name' => 'SECRET-CAND-FIRST', 'last_name' => 'SECRET-CAND-LAST', 'status' => 'Interview Scheduled', 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $interview = (int) DB::table('talent_interview_schedules')->insertGetId($over + [
            'job_id' => 1, 'applicant_id' => (string) $application, 'round_no' => 1, 'interview_date' => '2026-12-25', 'time' => '10:00', 'status' => 'Scheduled',
            'additional_notes' => 'SECRET-INTERVIEW-NOTE-6620', 'sub_institute_id' => $tenant, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return ['interview' => $interview, 'application' => $application];
    }

    private function exitCase(int $employee, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_offboarding_cases')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'employee_id' => $employee, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'exit_reason' => 'SECRET-EXIT-REASON-3310',
            'notice_date' => '2026-12-01', 'last_working_day' => '2026-12-31', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    // ── one request, the way production serves it ───────────────────────────────────────────────────────────────────────────────

    /**
     * @param callable(Request): Response $controller
     * @return array{0: Response, 1: ?int} the answer and the id of the event the floor wrote
     */
    private function through(string $method, string $path, ?int $userId, array $body, callable $controller): array
    {
        AuditContext::beginRequest();

        $token = $userId !== null ? $this->token($userId) : null;
        $request = Request::create('/' . $path, $method, $body + ($token !== null ? ['type' => 'API', 'token' => $token] : []));
        $request->headers->set('Accept', 'application/json');

        if ($token !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }

        $route = app('router')->getRoutes()->match($request);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        ChangeFloor::beforeRequest($request);
        $response = $controller($request);

        return [$response, ChangeFloor::afterResponse($request, $response)];
    }

    private function answer(Response $response): array
    {
        return (array) json_decode((string) $response->getContent(), true);
    }

    /** @return array<string,object> the change rows of an event keyed by field */
    private function changes(int $eventId): array
    {
        return DB::table('g2g_audit_change')->where('event_id', $eventId)->orderBy('position')->get()->keyBy('field_key')->all();
    }

    /** @param list<string> $needles */
    private function assertNeverStored(array $needles): void
    {
        $stored = (string) json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);

        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $stored, "'{$needle}' must never reach the audit log");
        }
    }

    private function eventCount(): int
    {
        return DB::table('g2g_event')->count();
    }

    // ── the catalogue and the declarations ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_two_types_are_in_the_catalogue_once_with_their_words_and_track_only_the_status(): void
    {
        $everywhere = '';

        foreach (glob(base_path('app/Domain/Audit/Catalogue/*.php')) as $file) {
            $everywhere .= (string) file_get_contents($file);
        }

        foreach ([
            'recruitment.interview_cancelled' => ['recruitment', 'Interviews', 'interview_schedule', 'Interview cancelled with a reason', '{actor} cancelled an interview, giving a reason'],
            'offboarding.case_withdrawn' => ['offboarding', 'Exit cases', 'offboarding_case', 'Exit case withdrawn', '{actor} withdrew the resignation of {subject}'],
        ] as $type => [$module, $subModule, $subject, $label, $summary]) {
            $this->assertSame(1, substr_count($everywhere, "'{$type}' =>"), "{$type} is defined exactly once");

            $definition = AuditCatalogue::definition($type);
            $this->assertNotNull($definition, $type);
            $this->assertSame($module, $definition['module']);
            $this->assertArrayHasKey($module, (array) config('audit.modules'));
            $this->assertSame($subModule, $definition['sub_module']);
            $this->assertSame($subject, $definition['subject']);
            $this->assertSame('business', $definition['tier']);
            $this->assertSame($label, $definition['label']);
            $this->assertSame($summary, $definition['summary']);
            $this->assertNotFalse($definition['changes'] ?? true, 'a change of stage has a before and an after');
            $this->assertSame(['status'], array_keys($definition['fields']), "{$type} tracks the status and nothing a person typed");
            $this->assertSame('status', $definition['fields']['status']['type']);
            $this->assertFalse(AuditCatalogue::failsClosed($type), "{$type}: fails open, like every other Talent event");
        }

        // the labels are told apart from the older ones; the older type stays, for the lines already in the log
        $this->assertNotSame(AuditCatalogue::definition('recruitment.interview_deleted')['label'], AuditCatalogue::definition('recruitment.interview_cancelled')['label']);
        $this->assertNotNull(AuditCatalogue::definition('offboarding.case_deleted'), 'the lines HR\'s old delete wrote keep their words');
    }

    public function test_the_routes_are_declared_with_the_new_types_and_exist_in_the_real_route_table(): void
    {
        foreach ([
            ['POST', 'api/interview-schedules/12/cancel', 'api/interview-schedules/{id}/cancel', 'recruitment.interview_cancelled', 'profile:admin,hr,recruiter'],
            ['DELETE', 'api/offboarding/cases/12', 'api/offboarding/cases/{id}', 'offboarding.case_withdrawn', 'subject:record_owners'],
        ] as [$verb, $path, $pattern, $type, $gate]) {
            $route = app('router')->getRoutes()->match(Request::create('/' . $path, $verb));

            $this->assertSame($pattern, $route->uri());
            $this->assertContains($gate, $route->gatherMiddleware(), "{$verb} {$pattern} is gated");

            $declared = RouteDeclarations::find($verb, $route->uri(), $route->getActionName());
            $this->assertNotNull($declared, "{$verb} {$pattern} is declared");
            $this->assertSame($type, $declared['type']);
            $this->assertSame([], RouteDeclarations::problems("{$verb} {$pattern}", $declared));
            $this->assertArrayHasKey("{$verb} {$pattern}", RouteDeclarations::all());
        }

        // HR's old delete no longer writes the "deleted" type: no route declares it any more
        $this->assertNotContains('offboarding.case_deleted', array_column(RouteDeclarations::all(), 'type'));
    }

    // ── the cancel of an interview ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_cancelling_an_interview_writes_its_own_line_that_says_a_reason_was_given_and_never_what_it_was(): void
    {
        $hema = $this->person('Hema', 'Rao');
        ['interview' => $interview, 'application' => $application] = $this->interview();

        [$response, $eventId] = $this->through(
            'POST', "api/interview-schedules/{$interview}/cancel", $hema, ['reason' => 'SECRET-CANCEL-REASON-7741: the candidate\'s mother is unwell'],
            fn (Request $r) => app(talent_interviewschedulescontroller::class)->cancel($r, $interview)
        );

        $this->assertSame(200, $response->getStatusCode(), json_encode($this->answer($response)));
        $this->assertNotNull($eventId, 'the floor wrote an event');
        $this->assertSame(['recruitment.interview_cancelled'], DB::table('g2g_event')->pluck('type')->all(), 'exactly one event, of the typed kind');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count(), 'and no second, generic line for the same request');

        $event = DB::table('g2g_event')->where('id', $eventId)->first();
        $this->assertSame('recruitment', $event->module);
        $this->assertSame('Interviews', $event->sub_module);
        $this->assertSame('business', $event->tier);
        $this->assertSame('interview_schedule', $event->entity_type);
        $this->assertSame($interview, (int) $event->entity_id);
        $this->assertSame('success', $event->outcome);
        $this->assertSame(self::ORG, (int) $event->sub_institute_id);
        $this->assertSame('Hema Rao cancelled an interview, giving a reason', $event->summary);

        $changes = $this->changes((int) $eventId);
        $this->assertSame(['status'], array_keys($changes), 'the one thing that changed in what the log tracks');
        $this->assertSame('Scheduled', $changes['status']->old_raw);
        $this->assertSame('Cancelled', $changes['status']->new_raw);

        // the row has the reason (that is where it lives); the log has neither it, nor the note of the interview, nor the candidate
        $this->assertStringContainsString('SECRET-CANCEL-REASON-7741', (string) DB::table('talent_interview_schedules')->where('id', $interview)->value('cancel_reason'));
        $this->assertNeverStored(['SECRET-CANCEL-REASON-7741', 'mother is unwell', 'SECRET-INTERVIEW-NOTE-6620', 'SECRET-CAND-FIRST', 'SECRET-CAND-LAST']);
        $this->assertSame('Shortlisted', DB::table('talent_job_applications')->where('id', $application)->value('status'));
    }

    public function test_a_refused_cancel_a_second_press_and_another_organisations_interview_write_no_line(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $olga = $this->person('Olga', 'Nair', self::OTHER_ORG);
        ['interview' => $mine] = $this->interview();
        ['interview' => $theirs] = $this->interview([], self::OTHER_ORG);
        ['interview' => $completed] = $this->interview(['status' => 'Completed']);
        ['interview' => $started] = $this->interview(['interview_date' => '2026-12-24', 'time' => '09:00']);
        $call = fn (int $id, mixed $reason) => fn (Request $r) => app(talent_interviewschedulescontroller::class)->cancel($r, $id);

        // each of these is a 4xx: the floor writes nothing
        foreach ([
            'no reason' => [$mine, ['reason' => '  '], 422],
            'a reason that is too short' => [$mine, ['reason' => 'ab'], 422],
            'a completed interview' => [$completed, ['reason' => 'Panel not available'], 422],
            'one that has started' => [$started, ['reason' => 'Panel not available'], 422],
            'another organisation\'s' => [$theirs, ['reason' => 'Panel not available'], 404],
            'an id that is nobody\'s' => [987654, ['reason' => 'Panel not available'], 404],
        ] as $name => [$id, $body, $expected]) {
            [$response, $eventId] = $this->through('POST', "api/interview-schedules/{$id}/cancel", $hema, $body, $call($id, null));

            $this->assertSame($expected, $response->getStatusCode(), $name);
            $this->assertNull($eventId, $name);
        }
        $this->assertSame(0, $this->eventCount(), 'no event of any kind: not the typed one and not the generic line');
        $this->assertSame('Scheduled', DB::table('talent_interview_schedules')->where('id', $theirs)->value('status'), 'the other organisation\'s interview was not touched');

        // the real cancel writes exactly one line; pressing it again is a 422 and writes no second one
        [, $first] = $this->through('POST', "api/interview-schedules/{$mine}/cancel", $hema, ['reason' => 'Panel not available'], $call($mine, null));
        [$again, $second] = $this->through('POST', "api/interview-schedules/{$mine}/cancel", $hema, ['reason' => 'Panel not available'], $call($mine, null));

        $this->assertNotNull($first);
        $this->assertSame(422, $again->getStatusCode());
        $this->assertNull($second);
        $this->assertSame(1, $this->eventCount());

        // the other organisation's own person: their line is in their organisation, not this one's
        [, $theirEvent] = $this->through('POST', "api/interview-schedules/{$theirs}/cancel", $olga, ['reason' => 'Position on hold'], $call($theirs, null));
        $this->assertSame(self::OTHER_ORG, (int) DB::table('g2g_event')->where('id', $theirEvent)->value('sub_institute_id'));
    }

    // ── HR's withdraw of an exit ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_withdrawing_an_exit_writes_its_own_line_with_the_stage_before_and_after_and_never_the_note(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $esha = $this->person('Esha', 'Shah');
        $case = $this->exitCase($esha);

        [$response, $eventId] = $this->through(
            'DELETE', "api/offboarding/cases/{$case}", $hema, ['note' => 'SECRET-WITHDRAW-NOTE-5512: personal reasons'],
            fn (Request $r) => app(OffboardingController::class)->destroy($r, $case)
        );

        $this->assertSame(200, $response->getStatusCode(), json_encode($this->answer($response)));
        $this->assertNotNull($eventId);
        $this->assertSame(['offboarding.case_withdrawn'], DB::table('g2g_event')->pluck('type')->all(), 'exactly one event, of the typed kind: not "deleted"');
        $this->assertSame(0, DB::table('g2g_event')->whereIn('type', ['http.change', 'offboarding.case_deleted'])->count());

        $event = DB::table('g2g_event')->where('id', $eventId)->first();
        $this->assertSame('offboarding', $event->module);
        $this->assertSame('Exit cases', $event->sub_module);
        $this->assertSame('business', $event->tier);
        $this->assertSame('offboarding_case', $event->entity_type);
        $this->assertSame($case, (int) $event->entity_id);
        $this->assertSame('Esha Shah', $event->subject_label, 'the case is named by the person who is leaving');
        $this->assertSame('Hema Rao withdrew the resignation of Esha Shah', $event->summary);

        $changes = $this->changes((int) $eventId);
        $this->assertSame(['status'], array_keys($changes));
        $this->assertSame('Notice Period', $changes['status']->old_raw);
        $this->assertSame('Withdrawn', $changes['status']->new_raw);

        $row = DB::table('talent_offboarding_cases')->where('id', $case)->first();
        $this->assertSame('Withdrawn', $row->status);
        $this->assertNull($row->deleted_at);
        $this->assertStringContainsString('SECRET-WITHDRAW-NOTE-5512', (string) $row->withdraw_note, 'the note is kept on the case');
        $this->assertNeverStored(['SECRET-WITHDRAW-NOTE-5512', 'personal reasons', 'SECRET-EXIT-REASON-3310']);
    }

    public function test_a_refused_withdraw_a_second_press_and_another_organisations_case_write_no_line(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $esha = $this->person('Esha', 'Shah');
        $olga = $this->person('Olga', 'Nair', self::OTHER_ORG);
        $mine = $this->exitCase($esha);
        $closed = $this->exitCase($esha, ['status' => 'Closed']);
        $employees = $this->exitCase($esha, ['status' => 'cancelled', 'exit_type' => 'resignation']);
        $theirs = $this->exitCase($olga, [], self::OTHER_ORG);
        $call = fn (int $id) => fn (Request $r) => app(OffboardingController::class)->destroy($r, $id);

        foreach (['a closed exit' => [$closed, 422], 'one the employee withdrew' => [$employees, 422], 'another organisation\'s' => [$theirs, 404], 'an id that is nobody\'s' => [987654, 404]] as $name => [$id, $expected]) {
            [$response, $eventId] = $this->through('DELETE', "api/offboarding/cases/{$id}", $hema, ['note' => 'Anything'], $call($id));

            $this->assertSame($expected, $response->getStatusCode(), $name);
            $this->assertNull($eventId, $name);
        }
        $this->assertSame(0, $this->eventCount(), 'no event of any kind');
        $this->assertSame('Notice Period', DB::table('talent_offboarding_cases')->where('id', $theirs)->value('status'), 'the other organisation\'s case was not touched');

        [, $first] = $this->through('DELETE', "api/offboarding/cases/{$mine}", $hema, [], $call($mine));
        [$again, $second] = $this->through('DELETE', "api/offboarding/cases/{$mine}", $hema, [], $call($mine));

        $this->assertNotNull($first);
        $this->assertSame(422, $again->getStatusCode());
        $this->assertNull($second, 'a second press is refused and writes no second line');
        $this->assertSame(1, $this->eventCount());
    }
}
