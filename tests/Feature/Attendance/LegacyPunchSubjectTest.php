<?php

namespace Tests\Feature\Attendance;

use App\Http\Controllers\HRMS\HrmsController;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * WHO A PUNCH THROUGH THE OLD IN/OUT ROUTES IS FOR (S2 / E, 30 Dec 2026, the owner's yes: "bind it to the token's owner unless HR or an administrator").
 *
 * `HrmsController::hrmsInTimeStore` and `hrmsOutTimeStore` took the person from the REQUEST (`user_id`). The route already lets in only administrator, HR, executive and auditor, but all four
 * could punch for anybody of ANY organisation. The token decides now:
 *   - everybody punches for themselves;
 *   - an administrator or HR (RECORD_OWNERS) also for a person of their OWN organisation, and the row says who pressed it (`created_by` / `updated_by`);
 *   - an executive or an auditor (read-only roles) only for themselves; a person of another organisation is never reachable, even by an administrator.
 * The controller is called directly with a real Sanctum token, so what is tested is the method, not the route's role gate (that gate is `hrit.role:admin,hr,executive,auditor`, unchanged).
 */
class LegacyPunchSubjectTest extends TestCase
{
    use BuildsMyTalentWorld;

    private int $employee;

    private int $colleague;

    private int $hr;

    private int $administrator;

    private int $auditor;

    private int $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        Schema::table('tbluser', function ($t) {
            $t->date('terminated_date')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach ([3 => 'employee', 4 => 'hr_manager', 5 => 'administrator', 6 => 'auditor'] as $id => $key) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => self::ORG, 'name' => ucfirst($key), 'role_key' => $key]);
        }
        Schema::create('hrms_attendances', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->date('day')->nullable();
            $t->dateTime('punchin_time')->nullable();
            $t->dateTime('punchout_time')->nullable();
            $t->string('ipaddress_in')->nullable();
            $t->string('ipaddress_out')->nullable();
            $t->string('photo_in')->nullable();
            $t->string('photo_out')->nullable();
            $t->string('timestamp_diff')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        RoleKey::flushCache();

        $this->employee = $this->mtUser(['user_profile_id' => 3]);
        $this->colleague = $this->mtUser(['user_profile_id' => 3]);
        $this->hr = $this->mtUser(['user_profile_id' => 4]);
        $this->administrator = $this->mtUser(['user_profile_id' => 5]);
        $this->auditor = $this->mtUser(['user_profile_id' => 6]);
        $this->stranger = $this->mtUser(['user_profile_id' => 3], self::OTHER_ORG);
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    /** Presses "in" or "out" as `$as`, for the person `$for` (a user id, or null to leave `user_id` out). @return array{0:int, 1:array<string, mixed>} */
    private function punch(string $direction, int $as, ?int $for, string $time = '2026-12-21 09:30:00'): array
    {
        $body = [
            'type' => 'API',
            'token' => $this->mtToken($as),
            'sub_institute_id' => self::ORG,
            'address_' . $direction => '10.0.0.1',
            'punch' . $direction . '_time' => $time,
        ];
        if ($for !== null) {
            $body['user_id'] = $for;
        }

        $request = Request::create('/hrms-' . $direction . '-time/store', 'POST', $body);
        $request->headers->set('Accept', 'application/json');
        $controller = app(HrmsController::class);
        $response = $direction === 'in' ? $controller->hrmsInTimeStore($request) : $controller->hrmsOutTimeStore($request);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    private function rows(): int
    {
        return DB::table('hrms_attendances')->count();
    }

    // ── in ──────────────────────────────────────────────────────────────────

    public function test_everybody_punches_in_for_themselves(): void
    {
        foreach ([$this->employee, $this->hr, $this->administrator, $this->auditor] as $person) {
            [$status, $body] = $this->punch('in', $person, $person);

            $this->assertSame(200, $status, "person {$person}");
            $this->assertSame('Success to time in', $body['message'] ?? null);
            $row = DB::table('hrms_attendances')->where('user_id', $person)->first();
            $this->assertNotNull($row, "person {$person}: the row is written");
            $this->assertSame($person, (int) $row->created_by);
            $this->assertSame(self::ORG, (int) $row->sub_institute_id);
        }
    }

    public function test_an_employee_cannot_punch_in_for_a_colleague(): void
    {
        [$status, $body] = $this->punch('in', $this->employee, $this->colleague);

        $this->assertSame(403, $status);
        $this->assertSame('You can punch only for yourself.', $body['message'] ?? null);
        $this->assertSame(0, $this->rows(), 'nothing is written for the colleague');
    }

    public function test_an_executive_or_auditor_reads_the_organisation_and_cannot_punch_for_others(): void
    {
        [$status] = $this->punch('in', $this->auditor, $this->employee);

        $this->assertSame(403, $status);
        $this->assertSame(0, $this->rows());
    }

    public function test_hr_and_an_administrator_punch_in_for_a_person_of_their_own_organisation_and_the_row_says_who_pressed_it(): void
    {
        foreach ([$this->hr, $this->administrator] as $presser) {
            DB::table('hrms_attendances')->delete();

            [$status, $body] = $this->punch('in', $presser, $this->employee);

            $this->assertSame(200, $status, "presser {$presser}");
            $this->assertSame('Success to time in', $body['message'] ?? null);
            $row = DB::table('hrms_attendances')->first();
            $this->assertSame($this->employee, (int) $row->user_id, 'the punch is the employee\'s');
            $this->assertSame($presser, (int) $row->created_by, 'the row says who pressed it');
            $this->assertSame(self::ORG, (int) $row->sub_institute_id, 'the organisation comes from the token, never the request');
        }
    }

    public function test_nobody_reaches_a_person_of_another_organisation_not_even_an_administrator(): void
    {
        [$status, $body] = $this->punch('in', $this->administrator, $this->stranger);

        $this->assertSame(404, $status);
        $this->assertSame('That person was not found in your organisation.', $body['message'] ?? null);
        $this->assertSame(0, $this->rows());

        [$status] = $this->punch('in', $this->administrator, 999999);
        $this->assertSame(404, $status, 'a person that does not exist is the same answer');
    }

    public function test_the_request_cannot_name_another_organisation(): void
    {
        $body = [
            'type' => 'API', 'token' => $this->mtToken($this->employee), 'sub_institute_id' => self::OTHER_ORG, 'user_id' => $this->employee,
            'address_in' => '10.0.0.1', 'punchin_time' => '2026-12-21 09:30:00',
        ];
        $request = Request::create('/hrms-in-time/store', 'POST', $body);
        $request->headers->set('Accept', 'application/json');
        app(HrmsController::class)->hrmsInTimeStore($request);

        $this->assertSame(self::ORG, (int) DB::table('hrms_attendances')->value('sub_institute_id'), 'the organisation is the token owner\'s');
    }

    public function test_a_person_after_their_last_working_day_still_cannot_be_punched_in_for(): void
    {
        DB::table('tbluser')->where('id', $this->employee)->update(['terminated_date' => '2026-12-18']);

        [$status, $body] = $this->punch('in', $this->hr, $this->employee, '2026-12-21 09:30:00');

        $this->assertStringContainsString('last working day', (string) ($body['message'] ?? ''), 'the exit rule still applies to whoever presses it');
        $this->assertSame(0, $this->rows());
        $this->assertContains($status, [200, 403]);
    }

    // ── out ─────────────────────────────────────────────────────────────────

    public function test_punch_out_follows_the_same_rule(): void
    {
        // the employee's own punch in, then out
        $this->punch('in', $this->employee, $this->employee, '2026-12-21 09:00:00');

        [$status, $body] = $this->punch('out', $this->colleague, $this->employee, '2026-12-21 18:00:00');
        $this->assertSame(403, $status, 'a colleague cannot punch the employee out');
        $this->assertSame('You can punch only for yourself.', $body['message'] ?? null);
        $this->assertNull(DB::table('hrms_attendances')->where('user_id', $this->employee)->value('punchout_time'), 'nothing was written');

        [$status] = $this->punch('out', $this->administrator, $this->stranger, '2026-12-21 18:00:00');
        $this->assertSame(404, $status, 'nor a person of another organisation');

        [$status] = $this->punch('out', $this->employee, $this->employee, '2026-12-21 18:00:00');
        $this->assertSame(200, $status);
        $row = DB::table('hrms_attendances')->where('user_id', $this->employee)->first();
        $this->assertNotNull($row->punchout_time);
        $this->assertSame($this->employee, (int) $row->updated_by);
    }

    public function test_hr_punches_a_person_out_and_the_row_says_who_pressed_it(): void
    {
        $this->punch('in', $this->employee, $this->employee, '2026-12-21 09:00:00');

        [$status] = $this->punch('out', $this->hr, $this->employee, '2026-12-21 18:00:00');

        $this->assertSame(200, $status);
        $row = DB::table('hrms_attendances')->where('user_id', $this->employee)->first();
        $this->assertNotNull($row->punchout_time);
        $this->assertSame($this->hr, (int) $row->updated_by);
    }

    public function test_a_request_without_a_token_is_refused_as_before(): void
    {
        $request = Request::create('/hrms-in-time/store', 'POST', ['type' => 'API', 'sub_institute_id' => self::ORG, 'user_id' => $this->employee]);
        $request->headers->set('Accept', 'application/json');

        $response = app(HrmsController::class)->hrmsInTimeStore($request);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(0, $this->rows());
    }
}
