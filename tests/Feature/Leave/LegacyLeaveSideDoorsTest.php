<?php

namespace Tests\Feature\Leave;

use App\Http\Controllers\leave\ApplyLeaveController;
use App\Http\Controllers\leave\LeaveAuthorisationController;
use App\Models\auth\tbluserModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The two legacy leave doors the web screens and the mobile app still use (Master Setup, Track 2, 21 Dec 2026):
 *
 *   POST leave-authorisation-store   LeaveAuthorisationController::leaveAuthorisationStore   (an approver decides the selected requests)
 *   POST leave-apply                 ApplyLeaveController::store                              (an employee, or HR for an employee, applies)
 *   POST my-leave-update             ApplyLeaveController::updateLeave                        (cancel)
 *
 * Direct controller calls on the in-memory sqlite database, with real Sanctum tokens, as the neighbouring leave tests do. The answers asserted for a call that works are the ones these doors
 * have always given (`{"message":"Leave updated successfully"}` and `{"status":"1","message":"Leave Applied successfully"}`); the refusals are new.
 *
 * THE WORLD: organisation 3 has employee 10 (Asha Mehta), approver 11 (Ravi Shah) and a group delegate 12 (status 0, as a delegate row is stored); organisation 4 has employee 20; user 40 has
 * no organisation. Leave type 1 belongs to organisation 3, type 2 to organisation 4. August 2026: Saturday is a half day, Sunday a weekend (so Fri 7th to Mon 10th costs 1 + 0.5 + 0 + 1 = 2.5).
 */
class LegacyLeaveSideDoorsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tbluser', function (Blueprint $t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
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
        Schema::create('hrms_emp_leaves', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->string('day_type', 191)->nullable();
            $t->string('slot', 191)->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->decimal('chargeable_days', 6, 2)->nullable();
            $t->string('comment', 255)->nullable();
            $t->string('hod_comment', 50)->nullable();
            $t->date('hod_comment_date')->nullable();
            $t->string('hr_remarks', 100)->nullable();
            $t->date('hr_remark_date')->nullable();
            $t->string('approved_by', 191)->nullable();
            $t->string('status', 30)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('hrms_leave_types', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('leave_type')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('hrms_weekdays', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('day')->nullable();
            $t->string('day_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_holidays', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('holiday_name')->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->string('department')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$parts) => implode((string) $separator, array_filter($parts, fn ($part) => $part !== null)), -1);
        $pdo->sqliteCreateFunction('FIND_IN_SET', function ($needle, $haystack) {
            if ($needle === null || $haystack === null) {
                return null;
            }
            $position = array_search((string) $needle, explode(',', (string) $haystack), true);

            return $position === false ? 0 : $position + 1;
        }, 2);

        foreach ([
            ['id' => 10, 'first_name' => 'Asha', 'last_name' => 'Mehta', 'sub_institute_id' => 3, 'department_id' => 5, 'status' => 1, 'group_home_user_id' => null],
            ['id' => 11, 'first_name' => 'Ravi', 'last_name' => 'Shah', 'sub_institute_id' => 3, 'department_id' => 5, 'status' => 1, 'group_home_user_id' => null],
            ['id' => 12, 'first_name' => 'Group', 'last_name' => 'Delegate (Group)', 'sub_institute_id' => 3, 'department_id' => null, 'status' => 0, 'group_home_user_id' => 99],
            ['id' => 20, 'first_name' => 'Other', 'last_name' => 'Org', 'sub_institute_id' => 4, 'department_id' => 5, 'status' => 1, 'group_home_user_id' => null],
            ['id' => 40, 'first_name' => 'No', 'last_name' => 'Org', 'sub_institute_id' => null, 'department_id' => null, 'status' => 1, 'group_home_user_id' => null],
        ] as $user) {
            DB::table('tbluser')->insert($user);
        }
        DB::table('hrms_leave_types')->insert([
            ['id' => 1, 'sub_institute_id' => 3, 'leave_type' => 'Casual'],
            ['id' => 2, 'sub_institute_id' => 4, 'leave_type' => 'Casual'],
        ]);
        DB::table('hrms_weekdays')->insert([
            ['sub_institute_id' => 3, 'day' => 'Saturday', 'day_type' => 'half'],
            ['sub_institute_id' => 3, 'day' => 'Sunday', 'day_type' => 'weekend'],
        ]);
    }

    // ─── helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function token(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    /** @param array<string, mixed> $over */
    private function leave(array $over = []): int
    {
        return (int) DB::table('hrms_emp_leaves')->insertGetId($over + [
            'sub_institute_id' => 3, 'user_id' => 10, 'leave_type_id' => 1, 'day_type' => '1',
            'from_date' => '2026-12-10', 'to_date' => '2026-12-10', 'chargeable_days' => 1, 'status' => 'pending',
        ]);
    }

    /** @param array<string, mixed> $input */
    private function callDoor(object $controller, string $method, string $verb, array $input, bool $withSession = false, array $session = []): JsonResponse
    {
        $request = Request::create('/legacy', $verb, $input);

        if ($withSession) {
            $store = $this->app['session.store'];
            $store->put($session);
            $request->setLaravelSession($store);
        }

        return $controller->{$method}($request);
    }

    /** @param array<string, mixed> $input */
    private function decide(array $input, ?string $asToken = null, bool $asApi = true): JsonResponse
    {
        $input += $asApi ? ['type' => 'API'] : [];
        if ($asToken !== null) {
            $input['token'] = $asToken;
        }

        return $this->callDoor(app(LeaveAuthorisationController::class), 'leaveAuthorisationStore', 'POST', $input);
    }

    /** @param array<string, mixed> $input */
    private function apply(array $input, ?string $asToken): JsonResponse
    {
        return $this->callDoor(app(ApplyLeaveController::class), 'store', 'POST', ['type' => 'API', 'token' => $asToken] + $input);
    }

    private function row(int $id): object
    {
        return DB::table('hrms_emp_leaves')->where('id', $id)->first();
    }

    // ─── leaveAuthorisationStore ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_organisation_is_the_callers_not_the_requests(): void
    {
        $theirs = $this->leave(['sub_institute_id' => 4, 'user_id' => 20, 'leave_type_id' => 2]);

        // an approver of organisation 3 names organisation 4 and organisation 4's request: nothing happens
        $response = $this->decide([
            'sub_institute_id' => 4, 'checkedEmp' => [$theirs => 'on'], 'single_leave_status' => [$theirs => 'approved'],
        ], $this->token(11));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['message' => 'No leave updated'], $response->getData(true));
        $this->assertSame('pending', $this->row($theirs)->status);
        $this->assertNull($this->row($theirs)->approved_by);
    }

    public function test_every_selected_request_is_decided_and_the_answer_is_the_one_it_always_gave(): void
    {
        $one = $this->leave();
        $two = $this->leave(['from_date' => '2026-12-11', 'to_date' => '2026-12-11']);

        $response = $this->decide([
            'checkedEmp' => [$one => 'on', $two => 'on'],
            'single_leave_status' => [$one => 'approved', $two => 'rejected'],
            'hod_comment' => [$one => 'fine'],
            'hr_remarks' => [$two => 'no cover'],
            // what a caller used to be able to choose, and may not any more
            'user_id' => 10, 'sub_institute_id' => 4,
        ], $this->token(11));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['message' => 'Leave updated successfully'], $response->getData(true));

        $this->assertSame('approved', $this->row($one)->status);
        $this->assertSame('rejected', $this->row($two)->status, 'the legacy loop returned after the first row; the second is decided too');
        $this->assertSame('Ravi Shah', $this->row($one)->approved_by, 'the approver is the signed-in caller, not whoever the request names');
        $this->assertSame('Ravi Shah', $this->row($two)->approved_by);
        $this->assertSame(11, (int) $this->row($one)->updated_by);
        $this->assertSame('fine', $this->row($one)->hod_comment);
        $this->assertNull($this->row($one)->hr_remarks);
        $this->assertSame('no cover', $this->row($two)->hr_remarks);
    }

    public function test_a_decision_in_any_case_is_stored_as_the_enum_value(): void
    {
        $one = $this->leave();

        $this->decide(['checkedEmp' => [$one => 'on'], 'single_leave_status' => [$one => ' Approved ']], $this->token(11));

        $this->assertSame('approved', $this->row($one)->status);
    }

    public function test_a_missing_or_unknown_decision_refuses_the_whole_call_and_writes_nothing(): void
    {
        $one = $this->leave();
        $two = $this->leave(['from_date' => '2026-12-11', 'to_date' => '2026-12-11']);

        foreach ([[$one => 'approved', $two => ''], [$one => 'approved'], [$one => 'approved', $two => 'bogus'], [$one => 'pending', $two => 'approved']] as $statuses) {
            $response = $this->decide(['checkedEmp' => [$one => 'on', $two => 'on'], 'single_leave_status' => $statuses], $this->token(11));

            $this->assertSame(422, $response->getStatusCode(), json_encode($statuses));
            $this->assertSame('pending', $this->row($one)->status);
            $this->assertSame('pending', $this->row($two)->status);
        }
    }

    public function test_only_a_live_pending_request_is_decided(): void
    {
        $pending = $this->leave();
        $approved = $this->leave(['status' => 'approved', 'from_date' => '2026-12-12', 'to_date' => '2026-12-12']);
        $withdrawn = $this->leave(['from_date' => '2026-12-13', 'to_date' => '2026-12-13', 'deleted_at' => '2026-12-01 10:00:00']);

        $response = $this->decide([
            'checkedEmp' => [$pending => 'on', $approved => 'on', $withdrawn => 'on'],
            'single_leave_status' => [$pending => 'rejected', $approved => 'rejected', $withdrawn => 'rejected'],
        ], $this->token(11));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('rejected', $this->row($pending)->status);
        $this->assertSame('approved', $this->row($approved)->status, 'a decided request is not decided a second time');
        $this->assertSame('pending', $this->row($withdrawn)->status, 'a withdrawn request is not decided');

        // and when nothing selected can be decided, it says so
        $again = $this->decide(['checkedEmp' => [$approved => 'on'], 'single_leave_status' => [$approved => 'rejected']], $this->token(11));
        $this->assertSame(400, $again->getStatusCode());
        $this->assertSame(['message' => 'No leave updated'], $again->getData(true));
    }

    public function test_nothing_selected_updates_nothing(): void
    {
        $this->leave();

        $response = $this->decide(['checkedEmp' => [], 'single_leave_status' => []], $this->token(11));
        $this->assertSame(400, $response->getStatusCode());

        $response = $this->decide(['single_leave_status' => [1 => 'approved']], $this->token(11));
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('pending', $this->row(1)->status);
    }

    public function test_a_group_delegate_can_decide_the_requests_of_the_branch_it_was_minted_for(): void
    {
        // The delegate's own row is IN the branch but is status 0, which the old lookup (`where status = 1`) turned into a null and a 500.
        $one = $this->leave();

        $response = $this->decide(['checkedEmp' => [$one => 'on'], 'single_leave_status' => [$one => 'approved']], $this->token(12));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['message' => 'Leave updated successfully'], $response->getData(true));
        $this->assertSame('approved', $this->row($one)->status);
        $this->assertSame('Group Delegate (Group)', $this->row($one)->approved_by);
    }

    public function test_a_web_session_decides_in_its_own_organisation_whatever_the_request_says(): void
    {
        $mine = $this->leave();
        $theirs = $this->leave(['sub_institute_id' => 4, 'user_id' => 20, 'leave_type_id' => 2]);

        $response = $this->callDoor(app(LeaveAuthorisationController::class), 'leaveAuthorisationStore', 'POST', [
            'sub_institute_id' => 4,
            'checkedEmp' => [$mine => 'on', $theirs => 'on'],
            'single_leave_status' => [$mine => 'approved', $theirs => 'approved'],
        ], true, ['user_id' => 11, 'sub_institute_id' => 3]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('approved', $this->row($mine)->status);
        $this->assertSame('pending', $this->row($theirs)->status);
    }

    public function test_nobody_signed_in_decides_nothing(): void
    {
        $one = $this->leave();

        $response = $this->decide(['checkedEmp' => [$one => 'on'], 'single_leave_status' => [$one => 'approved'], 'sub_institute_id' => 3, 'user_id' => 11]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('pending', $this->row($one)->status);

        $response = $this->decide(['checkedEmp' => [$one => 'on'], 'single_leave_status' => [$one => 'approved']], 'not-a-token');
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('pending', $this->row($one)->status);
    }

    public function test_the_listing_is_the_callers_organisation_whatever_the_request_names(): void
    {
        $mine = $this->leave(['from_date' => '2026-12-10', 'to_date' => '2026-12-10']);
        $theirs = $this->leave(['sub_institute_id' => 4, 'user_id' => 20, 'leave_type_id' => 2, 'from_date' => '2026-12-10', 'to_date' => '2026-12-10']);

        $response = $this->callDoor(app(LeaveAuthorisationController::class), 'leaveAuthorisation', 'POST', [
            'type' => 'API', 'token' => $this->token(11), 'sub_institute_id' => 4,
            'from_date' => '2026-12-01', 'to_date' => '2026-12-31', 'leave_status' => ['pending'],
        ]);

        $ids = array_column($response->getData(true)['get_employee_leave_lists'], 'id');
        $this->assertSame([$mine], $ids);
        $this->assertNotContains($theirs, $ids);
    }

    // ─── ApplyLeaveController::store ───────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function application(array $over = []): array
    {
        return $over + [
            'user_id' => 10, 'department_id' => 5, 'leave_type' => 1, 'day_type' => 'full',
            'from_date' => '2026-08-07', 'to_date' => '2026-08-10', 'comment' => 'family',
        ];
    }

    public function test_a_new_request_stores_the_days_it_costs_and_answers_as_it_always_did(): void
    {
        $response = $this->apply($this->application(['sub_institute_id' => 4]), $this->token(10));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertEquals(['status' => '1', 'message' => 'Leave Applied successfully'], $response->getData(true));

        $row = DB::table('hrms_emp_leaves')->first();
        $this->assertSame(1, DB::table('hrms_emp_leaves')->count());
        // Friday 1 + Saturday 0.5 (a half day in this organisation) + Sunday 0 (a weekend) + Monday 1
        $this->assertEquals(2.5, $row->chargeable_days);
        $this->assertSame('pending', $row->status);
        $this->assertSame(3, (int) $row->sub_institute_id, 'the organisation is the token owner\'s, not the one the request names');
        $this->assertSame(10, (int) $row->user_id);
        $this->assertSame('2026-08-07', $row->from_date);
        $this->assertSame('2026-08-10', $row->to_date);
    }

    public function test_a_half_day_costs_half_a_day(): void
    {
        $this->apply($this->application(['day_type' => 'half', 'slot' => 'first_half', 'from_date' => '2026-08-10', 'to_date' => '2026-08-12']), $this->token(10));

        $row = DB::table('hrms_emp_leaves')->first();
        $this->assertEquals(0.5, $row->chargeable_days);
        $this->assertSame('0.5', $row->day_type);
        $this->assertSame('2026-08-10', $row->to_date, 'a half day is one date');
    }

    public function test_a_request_that_overlaps_live_pending_or_approved_leave_is_refused(): void
    {
        $this->leave(['status' => 'approved', 'from_date' => '2026-08-07', 'to_date' => '2026-08-08']);

        $response = $this->apply($this->application(['from_date' => '2026-08-08', 'to_date' => '2026-08-12']), $this->token(10));

        $this->assertSame(200, $response->getStatusCode(), 'a refusal answers the way this door answers: status 0 and a message');
        $data = $response->getData(true);
        $this->assertSame('0', $data['status']);
        $this->assertStringContainsString('already have approved leave from 2026-08-07 to 2026-08-08', $data['message']);
        $this->assertSame(1, DB::table('hrms_emp_leaves')->count(), 'nothing was written');

        // the same for a pending one, whichever end of it the new dates overlap
        $this->leave(['status' => 'pending', 'from_date' => '2026-08-20', 'to_date' => '2026-08-21']);
        $this->apply($this->application(['from_date' => '2026-08-21', 'to_date' => '2026-08-24']), $this->token(10));
        $this->apply($this->application(['from_date' => '2026-08-19', 'to_date' => '2026-08-20']), $this->token(10));
        $this->assertSame(2, DB::table('hrms_emp_leaves')->count());
    }

    public function test_leave_that_is_not_live_does_not_block_a_new_request(): void
    {
        $this->leave(['status' => 'rejected', 'from_date' => '2026-08-10', 'to_date' => '2026-08-12']);
        $this->leave(['status' => 'cancelled', 'from_date' => '2026-08-10', 'to_date' => '2026-08-12']);
        $this->leave(['status' => 'approved', 'from_date' => '2026-08-10', 'to_date' => '2026-08-12', 'deleted_at' => '2026-08-01 10:00:00']);
        // and somebody else's does not either
        $this->leave(['user_id' => 11, 'status' => 'approved', 'from_date' => '2026-08-10', 'to_date' => '2026-08-12']);

        $response = $this->apply($this->application(['from_date' => '2026-08-10', 'to_date' => '2026-08-12']), $this->token(10));

        $this->assertSame('1', $response->getData(true)['status']);
        $this->assertSame(5, DB::table('hrms_emp_leaves')->count());
    }

    public function test_applying_again_for_the_same_start_date_edits_the_pending_request(): void
    {
        $existing = $this->leave(['from_date' => '2026-08-10', 'to_date' => '2026-08-10', 'chargeable_days' => 1]);

        $response = $this->apply($this->application(['from_date' => '2026-08-10', 'to_date' => '2026-08-12']), $this->token(10));

        $this->assertSame('1', $response->getData(true)['status'], 'a request is not an overlap with itself');
        $this->assertSame(1, DB::table('hrms_emp_leaves')->count());
        $this->assertSame('2026-08-12', $this->row($existing)->to_date);
        $this->assertEquals(3, $this->row($existing)->chargeable_days, 'the cost is recomputed for the new dates');
        $this->assertSame(10, (int) $this->row($existing)->updated_by, 'the edit used to name a column that does not exist');
    }

    public function test_the_person_the_leave_is_for_must_belong_to_the_callers_organisation(): void
    {
        $response = $this->apply($this->application(['emp_id' => 20]), $this->token(10));

        $data = $response->getData(true);
        $this->assertSame('0', $data['status']);
        $this->assertSame('Employee not found in your organisation.', $data['message']);
        $this->assertSame(0, DB::table('hrms_emp_leaves')->count());

        // HR applying for a colleague of the same organisation is still possible
        $this->apply($this->application(['emp_id' => 11]), $this->token(10));
        $this->assertSame(11, (int) DB::table('hrms_emp_leaves')->value('user_id'));
    }

    public function test_a_range_of_weekly_offs_and_holidays_is_refused_and_so_is_a_missing_date(): void
    {
        DB::table('hrms_holidays')->insert(['sub_institute_id' => 3, 'holiday_name' => 'Fest', 'from_date' => '2026-08-19', 'to_date' => '2026-08-19', 'department' => '5']);

        // Sunday the 9th is a weekend here
        $sunday = $this->apply($this->application(['from_date' => '2026-08-09', 'to_date' => '2026-08-09']), $this->token(10))->getData(true);
        $this->assertSame('0', $sunday['status']);
        $this->assertStringContainsString('no leave to take', $sunday['message']);

        $holiday = $this->apply($this->application(['from_date' => '2026-08-19', 'to_date' => '2026-08-19']), $this->token(10))->getData(true);
        $this->assertSame('0', $holiday['status']);

        $missing = $this->apply($this->application(['from_date' => '']), $this->token(10))->getData(true);
        $this->assertSame('0', $missing['status']);
        $this->assertStringContainsString('valid from date', $missing['message']);

        $this->assertSame(0, DB::table('hrms_emp_leaves')->count());
    }

    public function test_an_account_with_no_organisation_applies_for_nothing(): void
    {
        $response = $this->apply($this->application(['user_id' => 40]), $this->token(40));

        $this->assertSame('0', $response->getData(true)['status']);
        $this->assertSame(0, DB::table('hrms_emp_leaves')->count());
    }

    public function test_the_door_still_wants_a_valid_token_for_an_api_call(): void
    {
        $this->assertSame(401, $this->apply($this->application(), null)->getStatusCode());
        $this->assertSame(401, $this->apply($this->application(), 'not-a-token')->getStatusCode());
        $this->assertSame(0, DB::table('hrms_emp_leaves')->count());
    }

    // ─── ApplyLeaveController::updateLeave (cancel) ────────────────────────────────────────────────────────────────────────────

    public function test_cancelling_works_as_before_for_the_callers_own_organisation(): void
    {
        $mine = $this->leave();

        $response = $this->callDoor(app(ApplyLeaveController::class), 'updateLeave', 'POST', [
            'type' => 'API', 'token' => $this->token(10), 'user_name' => 'Asha Mehta',
            'LeaveUpdate' => [$mine => ['comment' => 'plans changed', 'hod_comment' => '', 'hr_remarks' => '', 'status' => 'cancelled']],
        ]);

        $this->assertEquals(['status' => '1', 'message' => 'Leave Cancelled Successfully!'], $response->getData(true));
        $this->assertSame('cancelled', $this->row($mine)->status);
    }

    public function test_an_account_with_no_organisation_cancels_nothing_not_even_a_row_that_has_none(): void
    {
        $orphan = $this->leave(['sub_institute_id' => null]);

        $response = $this->callDoor(app(ApplyLeaveController::class), 'updateLeave', 'POST', [
            'type' => 'API', 'token' => $this->token(40), 'user_name' => 'No Org',
            'LeaveUpdate' => [$orphan => ['comment' => 'x', 'hod_comment' => '', 'hr_remarks' => '', 'status' => 'cancelled']],
        ]);

        $this->assertSame('0', $response->getData(true)['status']);
        $this->assertSame('pending', $this->row($orphan)->status);
    }
}
