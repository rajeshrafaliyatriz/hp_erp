<?php

namespace Tests\Feature\Leave;

use App\Http\Controllers\Payroll\PayrollController;
use App\Services\Leave\Policy\LeaveBalance;
use App\Services\Payroll\PayrollMonthLock;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CASHING IN LEAVE DAYS through the REAL routes (`/api/leave/encashments`), real tokens, the real leave roles and the in-memory database (Master Setup, Track 5B, 22 Dec 2026).
 *
 * The world is in `BuildsEncashmentWorld` (read its class comment: today is 15 December 2026, Ravi has 21 days of Casual and of Earned Leave, BASIC 30,000). The numbers are worked by hand:
 *   a day in December 2026 = 30,000 / 31 = 967.74       5 days = 4,838.71 -> 4,839        2.5 days = 2,419.35 -> 2,419        1 day = 967.74 -> 968
 *   a day in January 2027  = 31,000 / 31 = 1,000        5 days = 5,000
 */
class LeaveEncashmentApiTest extends TestCase
{
    use BuildsEncashmentWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEncashmentWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownEncashmentWorld();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A call to the API as `$as` (null = nobody). @param array<string, mixed> $body */
    private function enc(string $method, string $path, ?int $as, array $body = []): TestResponse
    {
        $headers = $as === null ? [] : ['Authorization' => 'Bearer ' . $this->tokenOf($as)];

        return $this->withHeaders($headers)->json($method, '/api/leave/encashments' . $path, $body);
    }

    /** @param array<string, mixed> $extra */
    private function ask(int $as, int|string $type, float|int|string $days, array $extra = []): TestResponse
    {
        return $this->enc('POST', '', $as, ['leave_type_id' => $type, 'days' => $days] + $extra);
    }

    /** A request that was accepted: its id. */
    private function asked(int $as, int $type, float|int $days): int
    {
        $response = $this->ask($as, $type, $days);
        $response->assertStatus(201);

        return (int) $response->json('data.id');
    }

    private function decide(int $as, int $id, string $status, ?string $comment = null): TestResponse
    {
        return $this->enc('POST', '/' . $id . '/decision', $as, ['status' => $status] + ($comment === null ? [] : ['comment' => $comment]));
    }

    private function approve(int $as, int $id): TestResponse
    {
        return $this->decide($as, $id, 'approved');
    }

    /** What payroll's own calculation (`PayrollController::getEmpMonthlyData`) shows for the person. `$year` is the financial-year start year the payroll screen sends. @return array<string, mixed> */
    private function payrollSays(int $person, string $month, int $year, float $totalDay): array
    {
        $request = Request::create('/x', 'POST', ['token' => $this->tokenOf(self::HARI), 'month' => $month, 'year' => $year, 'emp_id' => $person, 'totalDay' => $totalDay]);

        return (new PayrollController())->getEmpMonthlyData($request);
    }

    private function auditCount(string $type): int
    {
        return DB::table('g2g_event')->where('type', $type)->count();
    }

    /** The balance of one leave type of one person today, in days. */
    private function balanceOf(int $person, int $type): float
    {
        foreach ((new LeaveBalance())->forUser(self::T, $person, '2026-12-15')['leave_types'] as $row) {
            if ($row['leave_type_id'] === $type) {
                return (float) $row['balance'];
            }
        }
        $this->fail("no balance for leave type $type");
    }

    // ═══ who gets in, and whose ids these are ═══════════════════════════════════════════════════════════════════════════════════

    public function test_nobody_without_a_token_gets_in(): void
    {
        foreach ([['GET', '/options'], ['GET', ''], ['POST', ''], ['POST', '/1/decision'], ['POST', '/1/cancel']] as [$method, $path]) {
            $response = $this->enc($method, $path, null, ['leave_type_id' => 2, 'days' => 1, 'status' => 'approved']);
            $this->assertSame(401, $response->getStatusCode(), "$method $path");
            $response->assertJsonPath('message', 'Token not provided');
        }
        $this->assertSame(0, DB::table('hrms_leave_encashment')->count());
    }

    public function test_a_token_nobody_holds_is_refused(): void
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer 999|not-a-real-token'])->json('GET', '/api/leave/encashments/options');
        $response->assertStatus(401);
        $response->assertJsonPath('message', 'Invalid token');
    }

    public function test_an_employee_may_ask_but_not_decide(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 2);
        $before = $this->moneyState();

        $refused = $this->approve(self::NEEL, $id);
        $refused->assertStatus(403);
        $refused->assertJsonPath('message', 'You do not have permission to decide requests to cash in leave.');

        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame($before, $this->moneyState());
    }

    public function test_a_request_of_another_organisation_is_not_found(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 2);

        // the other organisation's administrator can decide in THEIR organisation, but this number is not theirs
        $response = $this->approve(self::ADMIN2, $id);
        $response->assertStatus(404);
        $response->assertJsonPath('message', 'Request not found');
        $this->enc('POST', '/' . $id . '/cancel', self::ESHA)->assertStatus(404);
        $this->enc('GET', '', self::ADMIN2)->assertOk()->assertJsonPath('pagination.total', 0);

        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame(0, DB::table('hrms_leave_ledger')->where('kind', 'encash')->count());
    }

    public function test_the_leave_type_of_another_organisation_is_refused_in_words(): void
    {
        $response = $this->ask(self::RAVI, 4, 2);   // Casual Leave of organisation 11
        $response->assertStatus(422);
        $response->assertJsonPath('message', 'That leave type is not available to your organisation.');
        $response->assertJsonPath('errors.leave_type_id.0', 'That leave type is not available to your organisation.');
        $this->assertSame(0, DB::table('hrms_leave_encashment')->count());
    }

    public function test_a_colleague_cannot_cancel_somebody_elses_request(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 2);

        $this->enc('POST', '/' . $id . '/cancel', self::NEEL)->assertStatus(404);
        $this->enc('POST', '/' . $id . '/cancel', self::HARI)->assertStatus(404);   // not even an approver may withdraw what is not theirs
        $this->assertSame('pending', $this->requestRow($id)['status']);
    }

    public function test_an_approver_decides_only_inside_their_scope_and_never_their_own_request(): void
    {
        $ravi = $this->asked(self::RAVI, self::EARNED, 2);      // Sales (5)
        $neel = $this->asked(self::NEEL, self::EARNED, 2);      // Operations (6)
        $hari = $this->asked(self::HARI, self::EARNED, 2);      // the HR manager's own

        // the department head of Operations does not see Sales
        $this->approve(self::DEEP, $ravi)->assertStatus(404)->assertJsonPath('message', 'Request not found');
        $this->assertSame('pending', $this->requestRow($ravi)['status']);

        // nobody decides their own request, whatever their role
        $own = $this->approve(self::HARI, $hari);
        $own->assertStatus(403);
        $own->assertJsonPath('message', 'You cannot decide your own request. Ask your approver.');
        $this->assertSame('pending', $this->requestRow($hari)['status']);

        // inside the scope it works
        $this->approve(self::DEEP, $neel)->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_the_list_is_your_own_for_everyone_and_your_scope_for_an_approver(): void
    {
        $ravi = $this->asked(self::RAVI, self::CASUAL, 2);
        $neel = $this->asked(self::NEEL, self::EARNED, 3);
        $hari = $this->asked(self::HARI, self::CASUAL, 1);

        $ids = fn (TestResponse $r): array => array_column((array) $r->json('data'), 'id');

        $this->assertSame([$ravi], $ids($this->enc('GET', '', self::RAVI)->assertOk()));
        $this->assertSame([$neel], $ids($this->enc('GET', '', self::NEEL)));
        $this->assertSame([$hari, $neel, $ravi], $ids($this->enc('GET', '', self::HARI)), 'the HR manager sees the whole organisation, newest first');
        $this->assertSame([$neel], $ids($this->enc('GET', '', self::DEEP)), 'the department head sees their own department');
        $this->assertSame([], $ids($this->enc('GET', '', self::ESHA)), 'another organisation sees nothing');

        $this->assertSame([$hari], $ids($this->enc('GET', '?status=pending&per_page=1', self::HARI)));
        $this->assertSame([$neel], $ids($this->enc('GET', '?per_page=1&page=2', self::HARI)));
        $this->assertSame([], $ids($this->enc('GET', '?status=approved', self::HARI)));
        $this->assertSame([$hari, $neel, $ravi], $ids($this->enc('GET', '?status=nonsense', self::HARI)), 'a status nobody has is no filter');

        $page = $this->enc('GET', '?per_page=2', self::HARI)->json('pagination');
        $this->assertSame(['page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2], $page);

        $row = collect($this->enc('GET', '', self::HARI)->json('data'))->firstWhere('id', $neel);
        $this->assertSame([
            'id' => $neel, 'user_id' => self::NEEL, 'employee_name' => 'Neel Joshi', 'employee_no' => 'E008', 'department' => 'Operations', 'leave_type_id' => self::EARNED,
            'leave_type' => 'Earned Leave', 'days' => 3, 'status' => 'pending', 'reason' => null, 'created_at' => '2026-12-15 09:00:00', 'decided_by_name' => null,
            'decided_at' => null, 'decision_note' => null, 'payroll_month' => null, 'payroll_year' => null, 'amount' => null,
        ], $row);
    }

    // ═══ what a person may cash in ══════════════════════════════════════════════════════════════════════════════════════════════

    public function test_the_options_say_what_may_be_cashed_in_and_what_it_is_worth(): void
    {
        $response = $this->enc('GET', '/options', self::RAVI)->assertOk();

        // (JSON writes a whole number of days without a decimal point: 21 days is 21)
        // Casual: 21 days, keep 5, no limit  -> 16 days now;  Earned: keep 5 and at most 10 at a time -> 10 days now. A day is 30,000 / 31 = 967.741935.
        //   16 days = 30,000 x 16 / 31 = 15,483.87 -> 15,484      10 days = 9,677.42 -> 9,677      (Sick is not there: its days cannot be cashed in)
        $this->assertSame([
            'engine_on' => true,
            'leave_types' => [
                ['leave_type_id' => 1, 'leave_type' => 'Casual Leave', 'balance' => 21, 'keep_days' => 5, 'max_days' => null, 'can_cash_in_now' => 16, 'per_day' => 967.741935, 'payroll_month' => 'Dec', 'payroll_year' => 2026, 'estimate_for_max' => 15484],
                ['leave_type_id' => 2, 'leave_type' => 'Earned Leave', 'balance' => 21, 'keep_days' => 5, 'max_days' => 10, 'can_cash_in_now' => 10, 'per_day' => 967.741935, 'payroll_month' => 'Dec', 'payroll_year' => 2026, 'estimate_for_max' => 9677],
            ],
            'payroll' => ['month' => 'Dec', 'year' => 2026, 'locked' => false],
            'reason' => null,
        ], $response->json('data'));
    }

    public function test_the_options_say_why_when_the_policy_is_off_or_allows_nothing(): void
    {
        $this->engineOff();
        $off = $this->enc('GET', '/options', self::RAVI)->assertOk()->json('data');
        $this->assertFalse($off['engine_on']);
        $this->assertSame([], $off['leave_types']);
        $this->assertSame('Leave policy is not turned on for your organisation.', $off['reason']);

        $this->engineOn(self::T, '2026-04-01');
        $this->savePolicy([self::CASUAL => $this->rules(['amount' => 21]), self::EARNED => $this->rules(['amount' => 21])], '2026-12-10');
        $none = $this->enc('GET', '/options', self::RAVI)->assertOk()->json('data');
        $this->assertTrue($none['engine_on']);
        $this->assertSame([], $none['leave_types']);
        $this->assertSame('No leave can be cashed in yet.', $none['reason']);
    }

    public function test_a_person_with_no_salary_still_sees_their_options_but_no_amount(): void
    {
        $types = $this->enc('GET', '/options', self::DEEP)->assertOk()->json('data.leave_types');

        $this->assertCount(2, $types);
        $this->assertNull($types[0]['per_day']);
        $this->assertNull($types[0]['estimate_for_max']);
        $this->assertSame(16.0, (float) $types[0]['can_cash_in_now']);
    }

    public function test_a_waiting_request_reserves_its_days_in_the_options(): void
    {
        $this->asked(self::RAVI, self::EARNED, 6);

        $earned = collect($this->enc('GET', '/options', self::RAVI)->json('data.leave_types'))->firstWhere('leave_type_id', self::EARNED);

        // 21 - 6 waiting = 15; keep 5 leaves 10; at most 10 at a time less the 6 waiting leaves 4
        $this->assertSame(15.0, (float) $earned['balance']);
        $this->assertSame(4.0, (float) $earned['can_cash_in_now']);
    }

    public function test_the_options_name_the_month_that_is_open_for_payroll(): void
    {
        $this->lockMonth('Dec', 2026);
        $moved = $this->enc('GET', '/options', self::RAVI)->json('data');
        $this->assertSame(['month' => 'Jan', 'year' => 2027, 'locked' => false], $moved['payroll']);
        $this->assertSame('Jan', $moved['leave_types'][0]['payroll_month']);
        $this->assertSame(2027, $moved['leave_types'][0]['payroll_year']);
        $this->assertSame(1000.0, (float) $moved['leave_types'][0]['per_day'], 'January 2027: BASIC 31,000 over 31 days');

        $this->lockMonth('Jan', 2027);
        $this->assertSame(['month' => 'Dec', 'year' => 2026, 'locked' => true], $this->enc('GET', '/options', self::RAVI)->json('data.payroll'));
    }

    // ═══ a request, and every sentence that refuses it ══════════════════════════════════════════════════════════════════════════

    public function test_a_request_is_taken_and_reserves_its_days(): void
    {
        $response = $this->ask(self::RAVI, self::EARNED, 5, ['reason' => 'Wedding in the family']);

        $response->assertStatus(201);
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('message', 'Your request to cash in leave was sent.');
        $id = (int) $response->json('data.id');

        $row = $this->requestRow($id);
        $this->assertSame([self::T, self::RAVI, self::EARNED, 500, 'pending', 'Wedding in the family', self::RAVI, '2026-12-15 09:00:00'],
            [(int) $row['sub_institute_id'], (int) $row['user_id'], (int) $row['leave_type_id'], (int) $row['hundredths'], $row['status'], $row['reason'], (int) $row['requested_by'], $row['created_at']]);
        $this->assertSame($this->policyVersion->id, (int) $row['policy_version_id']);
        $this->assertSame(16.0, $this->balanceOf(self::RAVI, self::EARNED), '21 days less the 5 that are waiting');
        $this->assertSame(0, DB::table('hrms_leave_ledger')->where('kind', 'encash')->count(), 'nothing leaves the ledger until it is approved');
        $this->assertSame([], DB::table('hrms_emp_payroll_deduction')->get()->all(), 'nothing is paid until it is approved');
        $this->assertSame(1, $this->auditCount('master_setup.encashment_requested'));
    }

    public function test_a_request_is_always_for_the_callers_own_days(): void
    {
        $id = (int) $this->enc('POST', '', self::RAVI, ['leave_type_id' => self::EARNED, 'days' => 2, 'employee_id' => self::NEEL, 'user_id' => self::NEEL])->json('data.id');

        $this->assertSame(self::RAVI, (int) $this->requestRow($id)['user_id']);
        $this->assertSame(21.0, $this->balanceOf(self::NEEL, self::EARNED));
    }

    public function test_every_refusal_of_a_request_says_what_is_wrong_and_writes_nothing(): void
    {
        $cases = [
            'a leave type whose days cannot be cashed in' => [self::SICK, 1, 'leave_type_id', 'Days of this leave cannot be cashed in.'],
            'a leave type the policy does not mention' => [self::STUDY, 1, 'leave_type_id', 'Days of this leave cannot be cashed in.'],
            'a fraction of a day' => [self::CASUAL, 2.3, 'days', 'Choose a whole number of days or half days to cash in.'],
            'nothing' => [self::CASUAL, 0, 'days', 'Choose a whole number of days or half days to cash in.'],
            'a negative number' => [self::CASUAL, -1, 'days', 'Choose a whole number of days or half days to cash in.'],
            'a number of days that is not a number' => [self::CASUAL, 'many', 'days', 'Enter the days to cash in as a number.'],
            'the most at one time' => [self::EARNED, 11, 'days', 'At most 10 days can be cashed in at one time.'],
            'the days to keep' => [self::CASUAL, 17, 'days', 'You must keep at least 5 days. You have 21 days, so at most 16 days can be cashed in.'],
            'a leave type that is not a number' => ['abc', 1, 'leave_type_id', 'Choose the leave to cash in.'],
        ];

        $before = $this->moneyState();
        foreach ($cases as $why => [$type, $days, $field, $sentence]) {
            $response = $this->ask(self::RAVI, $type, $days);
            $this->assertSame(422, $response->getStatusCode(), $why);
            $this->assertSame(0, $response->json('status'), $why);
            $this->assertSame($sentence, $response->json('message'), $why);
            $this->assertSame($sentence, $response->json("errors.$field.0"), $why);
        }
        $this->assertSame(0, DB::table('hrms_leave_encashment')->count());
        $this->assertSame($before, $this->moneyState());
    }

    public function test_a_missing_number_of_days_and_an_overlong_reason_are_refused(): void
    {
        $this->enc('POST', '', self::RAVI, ['leave_type_id' => self::CASUAL])->assertStatus(422)->assertJsonPath('message', 'Enter how many days to cash in.');
        $this->enc('POST', '', self::RAVI, ['days' => 2])->assertStatus(422)->assertJsonPath('message', 'Choose the leave to cash in.');
        $this->ask(self::RAVI, self::CASUAL, 2, ['reason' => str_repeat('x', 256)])->assertStatus(422)->assertJsonPath('message', 'The reason can be at most 255 characters.');
        $this->assertSame(0, DB::table('hrms_leave_encashment')->count());
    }

    public function test_both_limits_are_reported_together_and_the_first_one_leads(): void
    {
        $response = $this->ask(self::RAVI, self::EARNED, 17);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'At most 10 days can be cashed in at one time.');
        $this->assertSame(
            ['At most 10 days can be cashed in at one time.', 'You must keep at least 5 days. You have 21 days, so at most 16 days can be cashed in.'],
            $response->json('errors.days')
        );
    }

    public function test_waiting_requests_count_towards_the_most_at_a_time_and_the_days_to_keep(): void
    {
        $this->asked(self::RAVI, self::EARNED, 6);   // waiting

        $together = $this->ask(self::RAVI, self::EARNED, 5);
        $together->assertStatus(422);
        $together->assertJsonPath('message', 'You already have 6 days waiting to be decided. At most 10 days can be cashed in at one time, so you can ask for up to 4 days more.');
        $this->ask(self::RAVI, self::EARNED, 4)->assertStatus(201);   // 6 + 4 = 10: exactly the most

        $full = $this->ask(self::RAVI, self::EARNED, 1);
        $full->assertStatus(422);
        $full->assertJsonPath('message', 'You already have 10 days waiting to be decided. At most 10 days can be cashed in at one time, so nothing more can be asked for now.');

        // the days to keep are judged against what is left after the waiting ones: Casual 21, 10 waiting -> 11 left, so 7 would leave 4
        $this->asked(self::RAVI, self::CASUAL, 10);
        $keep = $this->ask(self::RAVI, self::CASUAL, 7);
        $keep->assertStatus(422);
        $keep->assertJsonPath('message', 'You must keep at least 5 days. You have 11 days, so at most 6 days can be cashed in.');
        $this->ask(self::RAVI, self::CASUAL, 6)->assertStatus(201);
    }

    public function test_a_request_is_refused_while_the_leave_policy_is_off(): void
    {
        $this->engineOff();

        $response = $this->ask(self::RAVI, self::EARNED, 2);
        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Leave policy is not turned on for your organisation.');
        $this->assertSame(0, DB::table('hrms_leave_encashment')->count());
    }

    // ═══ approving: the happy path, with the pay line, worked by hand ═══════════════════════════════════════════════════════════

    public function test_an_approved_request_takes_the_days_and_adds_the_money_to_the_pay_of_the_month(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $this->assertSame(16.0, $this->balanceOf(self::RAVI, self::EARNED));

        $response = $this->decide(self::HARI, $id, 'approved', 'Looks fine');

        // 5 days x 30,000 / 31 = 4,838.71 -> 4,839
        $response->assertOk();
        $response->assertJsonPath('message', 'The request was approved.');
        // (JSON writes a whole number of days without a decimal point: 5 days is 5)
        foreach (['id' => $id, 'status' => 'approved', 'days' => 5, 'amount' => 4839, 'payroll_month' => 'Dec', 'payroll_year' => 2026, 'decided_by_name' => 'Hari Rao', 'decision_note' => 'Looks fine', 'decided_at' => '2026-12-15 09:00:00', 'note' => null] as $key => $expected) {
            $this->assertSame($expected, $response->json('data')[$key], $key);
        }

        // the request says how it was worked out
        $row = $this->requestRow($id);
        $this->assertSame(['approved', self::HARI, 'Dec', 2026, 30000, 31, 4839], [$row['status'], (int) $row['decided_by'], $row['payroll_month'], (int) $row['payroll_year'], (int) $row['basic_monthly'], (int) $row['month_days'], (int) $row['amount']]);

        // the days left the ledger once, dated the approval day, under the policy of that day
        $this->assertSame([[
            'user_id' => self::RAVI, 'leave_type_id' => self::EARNED, 'kind' => 'encash', 'effective_on' => '2026-12-15', 'hundredths' => -500, 'ref_key' => 'enc-' . $id,
            'policy_version_id' => $this->policyVersion->id, 'created_by' => self::HARI,
        ]], $this->cashedInLedger());

        // the balance is 5 lower and is NOT lowered twice (the waiting reservation became the ledger row)
        $this->assertSame(16.0, $this->balanceOf(self::RAVI, self::EARNED));
        $earned = collect($this->enc('GET', '/options', self::RAVI)->json('data.leave_types'))->firstWhere('leave_type_id', self::EARNED);
        $this->assertSame(16.0, (float) $earned['balance']);
        $this->assertSame(10.0, (float) $earned['can_cash_in_now'], '16 - 5 to keep = 11, and at most 10 at a time');

        // the pay head of its own, made once, the way payroll's own screen makes one
        $heads = $this->leaveEncashmentHeads();
        $this->assertCount(1, $heads);
        $head = $heads[0];
        $this->assertSame([1, 'Leave encashment', 1, 1, '1', 2, self::T, '0', self::HARI], [(int) $head['payroll_type'], $head['payroll_name'], (int) $head['amount_type'], (int) $head['status'], $head['day_count'], (int) $head['sort_order'], (int) $head['sub_institute_id'], $head['payroll_percentage'], (int) $head['created_by']]);

        // the head is in Ravi's salary of 2026 at 0, and BASIC is untouched; his salary of 2027 is not touched
        $structure = json_decode((string) DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->value('employee_salary_data'), true);
        $this->assertSame([1 => 30000, (int) $head['id'] => 0], $structure);
        $this->assertSame('{"1":31000}', DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2027)->value('employee_salary_data'));

        // and the pay row: tenant, person, month as payroll spells it, the CALENDAR year, the head, the whole amount
        $pay = $this->payRows();
        $this->assertCount(1, $pay);
        $this->assertSame([self::T, self::RAVI, 'Dec', 2026, (int) $head['id'], 4839], [(int) $pay[0]['sub_institute_id'], (int) $pay[0]['employee_id'], $pay[0]['month'], (int) $pay[0]['year'], (int) $pay[0]['deduction_type'], (int) $pay[0]['deduction_amount']]);

        $this->assertSame(1, $this->auditCount('master_setup.encashment_decided'));
        $this->assertStringContainsString('4839', (string) DB::table('g2g_event')->where('type', 'master_setup.encashment_decided')->value('payload'));
    }

    public function test_payroll_itself_adds_the_line_to_the_net_pay_and_a_month_with_no_paid_days_drops_it(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $this->approve(self::HARI, $id)->assertOk();
        $head = (int) $this->leaveEncashmentHeads()[0]['id'];

        // December 2026, the whole month worked (31 days): BASIC 30,000 in full, the line NOT pro-rated, net = 30,000 + 4,839
        $full = $this->payrollSays(self::RAVI, 'Dec', 2026, 31);
        $this->assertSame(30000, (int) $full['salaryData'][1]);
        $this->assertSame(4839, (int) $full['salaryData'][$head]);
        $this->assertSame(34839, (int) $full['salaryData']['total_payment']);

        // half the month worked (15.5 of 31 days): BASIC is halved, the line is not
        $half = $this->payrollSays(self::RAVI, 'Dec', 2026, 15.5);
        $this->assertSame(15000, (int) $half['salaryData'][1]);
        $this->assertSame(4839, (int) $half['salaryData'][$head]);

        // THE KNOWN LIMIT, pinned so nobody is surprised: payroll zeroes every line of a person with no paid days in the month
        $none = $this->payrollSays(self::RAVI, 'Dec', 2026, 0);
        $this->assertSame(0, (int) $none['salaryData'][$head]);
    }

    public function test_two_approvals_in_one_month_add_up_and_the_row_is_recomputed_every_time(): void
    {
        $first = $this->asked(self::RAVI, self::EARNED, 5);
        $second = $this->asked(self::RAVI, self::EARNED, 2.5);
        $third = $this->asked(self::RAVI, self::EARNED, 1);
        $this->approve(self::HARI, $first)->assertOk()->assertJsonPath('data.amount', 4839);
        $head = (int) $this->leaveEncashmentHeads()[0]['id'];
        $this->assertSame(4839, (int) $this->payRows()[0]['deduction_amount']);

        // 2.5 days = 30,000 x 2.5 / 31 = 2,419.35 -> 2,419, and the row is 4,839 + 2,419 = 7,258
        $this->approve(self::HARI, $second)->assertOk()->assertJsonPath('data.amount', 2419);
        $this->assertSame(7258, (int) $this->payRows()[0]['deduction_amount']);

        // somebody changes the number by hand: the next approval does not add to it, it recomputes from the requests (1 day = 968): 4,839 + 2,419 + 968 = 8,226
        DB::table('hrms_emp_payroll_deduction')->where('deduction_type', $head)->update(['deduction_amount' => 99999]);
        $this->approve(self::HARI, $third)->assertOk()->assertJsonPath('data.amount', 968);
        $pay = $this->payRows();
        $this->assertCount(1, $pay, 'one row for the person, the month and the head');
        $this->assertSame(8226, (int) $pay[0]['deduction_amount']);

        // one head, once in the salary and still at 0, and the days are all gone: 21 - 5 - 2.5 - 1 = 12.5
        $this->assertCount(1, $this->leaveEncashmentHeads());
        $this->assertSame([1 => 30000, $head => 0], json_decode((string) DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->value('employee_salary_data'), true));
        $this->assertSame(12.5, $this->balanceOf(self::RAVI, self::EARNED));
        $this->assertSame([-500, -250, -100], array_map(fn ($r) => (int) $r['hundredths'], $this->cashedInLedger()));
    }

    public function test_the_head_is_made_once_for_the_organisation_and_put_into_each_persons_salary(): void
    {
        $this->approve(self::HARI, $this->asked(self::RAVI, self::EARNED, 5))->assertOk();
        $this->approve(self::DEEP, $this->asked(self::NEEL, self::EARNED, 5))->assertOk();   // 5 days x 31,000 / 31 = 5,000

        $heads = $this->leaveEncashmentHeads();
        $this->assertCount(1, $heads);
        $head = (int) $heads[0]['id'];
        $this->assertSame([1 => 31000, $head => 0], json_decode((string) DB::table('employee_salary_structures')->where('employee_id', self::NEEL)->where('year', 2026)->value('employee_salary_data'), true));
        $this->assertSame([[self::RAVI, 4839], [self::NEEL, 5000]], array_map(fn ($r) => [(int) $r['employee_id'], (int) $r['deduction_amount']], $this->payRows()));
    }

    public function test_a_head_that_is_already_in_the_salary_is_not_changed(): void
    {
        DB::table('payroll_types')->insert(['id' => 7, 'payroll_type' => 1, 'payroll_name' => ' leave ENCASHMENT ', 'amount_type' => 1, 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => self::T, 'payroll_percentage' => '0', 'day_count' => '1']);
        DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->update(['employee_salary_data' => '{"1":30000,"7":250}']);

        $this->approve(self::HARI, $this->asked(self::RAVI, self::EARNED, 5))->assertOk();

        $this->assertSame(1, DB::table('payroll_types')->where('sub_institute_id', self::T)->whereRaw('LOWER(TRIM(payroll_name)) = ?', ['leave encashment'])->count(), 'the head that was there is the head');
        $this->assertSame([1 => 30000, 7 => 250], json_decode((string) DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->value('employee_salary_data'), true), 'a head already in the salary keeps what it has');
        $this->assertSame([7, 4839], [(int) $this->payRows()[0]['deduction_type'], (int) $this->payRows()[0]['deduction_amount']]);
    }

    // ═══ the payroll month ══════════════════════════════════════════════════════════════════════════════════════════════════════

    public function test_a_locked_month_sends_the_line_to_the_next_month_and_payroll_finds_it_there(): void
    {
        $this->lockMonth('Dec', 2026);
        $id = $this->asked(self::RAVI, self::EARNED, 5);

        $response = $this->approve(self::HARI, $id);

        // January 2027: BASIC 31,000 over 31 days = 1,000 a day, 5 days = 5,000. The salary read is the one of 2027.
        $response->assertOk();
        $response->assertJsonPath('data.payroll_month', 'Jan');
        $response->assertJsonPath('data.payroll_year', 2027);
        $response->assertJsonPath('data.amount', 5000);
        $response->assertJsonPath('data.note', 'Payroll for December 2026 is locked, so the amount will be added to the pay for January 2027.');
        $row = $this->requestRow($id);
        $this->assertSame([31000, 31], [(int) $row['basic_monthly'], (int) $row['month_days']]);

        $head = (int) $this->leaveEncashmentHeads()[0]['id'];
        $this->assertSame(['Jan', 2027, 5000], [$this->payRows()[0]['month'], (int) $this->payRows()[0]['year'], (int) $this->payRows()[0]['deduction_amount']]);
        $this->assertSame([1 => 31000, $head => 0], json_decode((string) DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2027)->value('employee_salary_data'), true));
        $this->assertSame('{"1":30000}', DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->value('employee_salary_data'), 'the salary of 2026 is not touched');

        // payroll's own screen asks for January of the financial year that began in 2026 and finds the line (its year is the financial-year start year; it adds one for January)
        $says = $this->payrollSays(self::RAVI, 'Jan', 2026, 31);
        $this->assertSame(5000, (int) $says['salaryData'][$head]);
        $this->assertSame(36000, (int) $says['salaryData']['total_payment']);
    }

    public function test_when_the_first_month_is_open_again_it_goes_there(): void
    {
        $this->lockMonth('Dec', 2026);
        Carbon::setTestNow(Carbon::now()->addMinute());   // a month is open again only when it was reopened AFTER it was locked
        (new PayrollMonthLock())->reopen(self::T, 'Dec', 2026, self::HARI, 'A correction');

        $this->approve(self::HARI, $this->asked(self::RAVI, self::EARNED, 5))->assertOk()->assertJsonPath('data.payroll_month', 'Dec');
    }

    public function test_when_both_months_are_locked_the_approval_is_refused_and_nothing_is_written(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $this->lockMonth('Dec', 2026);
        $this->lockMonth('Jan', 2027);
        $before = $this->moneyState();

        $response = $this->approve(self::HARI, $id);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Payroll for December 2026 and January 2027 is locked. Ask payroll to reopen a month.');
        $this->assertSame($before, $this->moneyState());
        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame(0, $this->auditCount('master_setup.encashment_decided'), 'a refusal leaves no audit row of a decision');
        $this->assertSame(16.0, $this->balanceOf(self::RAVI, self::EARNED), 'the days are still reserved');
    }

    public function test_the_next_months_salary_must_exist_too(): void
    {
        DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2027)->delete();
        $this->lockMonth('Dec', 2026);
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $before = $this->moneyState();

        $this->approve(self::HARI, $id)->assertStatus(422)->assertJsonPath('message', 'Ravi Shah has no salary set up for 2027, so the value of a day cannot be worked out. Ask payroll to set it up.');
        $this->assertSame($before, $this->moneyState());
    }

    public function test_in_january_the_line_is_filed_under_the_calendar_year_payroll_reads(): void
    {
        $this->atToday('2027-01-20');
        $id = $this->asked(self::RAVI, self::EARNED, 5);

        $this->approve(self::HARI, $id)->assertOk()->assertJsonPath('data.payroll_month', 'Jan')->assertJsonPath('data.payroll_year', 2027)->assertJsonPath('data.amount', 5000);

        $head = (int) $this->leaveEncashmentHeads()[0]['id'];
        $this->assertSame(['Jan', 2027], [$this->payRows()[0]['month'], (int) $this->payRows()[0]['year']], 'the calendar year of the month, NOT the financial year (2026) the payroll screen sends');
        $this->assertSame(5000, (int) $this->payrollSays(self::RAVI, 'Jan', 2026, 31)['salaryData'][$head], 'payroll asks for January of the financial year 2026 and reads the row of 2027');
        $this->assertSame('2027-01-20', $this->cashedInLedger()[0]['effective_on']);
    }

    public function test_a_payslip_that_is_already_saved_is_said_in_the_answer(): void
    {
        DB::table('employee_monthly_salary_data')->insert(['sub_institute_id' => self::T, 'employee_id' => self::RAVI, 'month' => 'Dec', 'year' => 2026, 'total_day' => 31]);
        $id = $this->asked(self::RAVI, self::EARNED, 5);

        $this->approve(self::HARI, $id)->assertOk()->assertJsonPath('data.note', 'The December 2026 payslip of this person is already saved, so payroll has to save it again before this amount shows.');
    }

    // ═══ the payroll refusals: each one is a sentence, and each leaves everything as it was ═══════════════════════════════════════

    /** @return array<string, array{0: callable(self): void, 1: string}> */
    public static function payrollRefusals(): array
    {
        return [
            'no salary for the year' => [fn (self $t) => DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->delete(),
                'Ravi Shah has no salary set up for 2026, so the value of a day cannot be worked out. Ask payroll to set it up.'],
            'no pay head named BASIC' => [fn (self $t) => DB::table('payroll_types')->where('id', 1)->update(['payroll_name' => 'Basic pay']),
                'Your payroll has no pay head named BASIC, so the value of a day cannot be worked out. Ask payroll to add it.'],
            'BASIC switched off' => [fn (self $t) => DB::table('payroll_types')->where('id', 1)->update(['status' => 0]),
                'Your payroll has no pay head named BASIC, so the value of a day cannot be worked out. Ask payroll to add it.'],
            'BASIC not in the salary' => [fn (self $t) => DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->update(['employee_salary_data' => '{"9":5000}']),
                'Ravi Shah has no BASIC amount in the salary for 2026, so the value of a day cannot be worked out. Ask payroll to correct the salary.'],
            'BASIC is a percentage' => [fn (self $t) => DB::table('payroll_types')->where('id', 1)->update(['amount_type' => 2]),
                'BASIC is a percentage in your payroll, not a fixed amount, so the value of a day cannot be worked out. Ask payroll to make it a fixed amount.'],
            'BASIC is 0' => [fn (self $t) => DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->update(['employee_salary_data' => '{"1":0}']),
                'The BASIC of Ravi Shah for 2026 is 0, so a day is worth nothing. Ask payroll to correct the salary.'],
            'BASIC is not a number' => [fn (self $t) => DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->update(['employee_salary_data' => '{"1":"lots"}']),
                'The BASIC of Ravi Shah for 2026 is 0, so a day is worth nothing. Ask payroll to correct the salary.'],
            'two heads named BASIC are in the salary' => [function (self $t) {
                DB::table('payroll_types')->insert(['id' => 2, 'payroll_type' => 1, 'payroll_name' => 'Basic', 'amount_type' => 1, 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => self::T, 'day_count' => '0']);
                DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->update(['employee_salary_data' => '{"1":30000,"2":100}']);
            }, 'More than one pay head in your payroll is named BASIC. Ask payroll to keep only one of them.'],
            'a pay head "Leave encashment" that would be pro-rated' => [fn (self $t) => DB::table('payroll_types')->insert(['id' => 7, 'payroll_type' => 1, 'payroll_name' => 'Leave encashment', 'amount_type' => 1, 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => self::T, 'day_count' => '0']),
                'A pay head named "Leave encashment" already exists but is not set up to pay a fixed extra amount in full: it must be an allowance, switched on, a fixed amount, with "Day wise count" ticked. Ask payroll to correct it.'],
            'a pay head "Leave encashment" that is a deduction' => [fn (self $t) => DB::table('payroll_types')->insert(['id' => 7, 'payroll_type' => 2, 'payroll_name' => 'Leave encashment', 'amount_type' => 1, 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => self::T, 'day_count' => '1']),
                'A pay head named "Leave encashment" already exists but is not set up to pay a fixed extra amount in full: it must be an allowance, switched on, a fixed amount, with "Day wise count" ticked. Ask payroll to correct it.'],
            'BASIC so small that a day is worth nothing' => [fn (self $t) => DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->update(['employee_salary_data' => '{"1":1}']),
                'This would add nothing to the pay of Ravi Shah, so it cannot be approved.'],
        ];
    }

    #[DataProvider('payrollRefusals')]
    public function test_a_payroll_problem_refuses_the_approval_in_words_and_writes_nothing(callable $break, string $sentence): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $break($this);
        $before = $this->moneyState();

        $response = $this->approve(self::HARI, $id);

        $response->assertStatus(422);
        $response->assertJsonPath('status', 0);
        $this->assertSame($sentence, $response->json('message'));
        $this->assertSame($before, $this->moneyState(), 'no ledger row, no pay row, no new head, no change to any salary');
        $row = $this->requestRow($id);
        $this->assertSame(['pending', null, null, null], [$row['status'], $row['decided_by'], $row['payroll_month'], $row['amount']]);
        $this->assertSame(0, $this->auditCount('master_setup.encashment_decided'));
        $this->assertSame(16.0, $this->balanceOf(self::RAVI, self::EARNED), 'the days are still reserved, once');
    }

    public function test_a_head_number_that_the_pay_table_cannot_hold_is_refused_and_the_head_is_not_left_behind(): void
    {
        // the pay table keeps the head number in a TINYINT on some hosts (largest 127): make the next head number 200
        DB::table('payroll_types')->insert(['id' => 199, 'sub_institute_id' => 999, 'payroll_name' => 'filler']);
        DB::table('payroll_types')->where('id', 199)->delete();
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $before = $this->moneyState();

        $response = $this->approve(self::HARI, $id);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Payroll on this system cannot yet keep a line for the pay head "Leave encashment", because the payroll table is too narrow for the number of that head. Ask your system administrator to widen it.');
        $this->assertSame($before, $this->moneyState(), 'the head that was made inside the approval was rolled back with it');
        $this->assertSame([], $this->leaveEncashmentHeads());
        $this->assertSame('pending', $this->requestRow($id)['status']);

        // on a host where that column is wide, the same head number is fine
        $this->payDeductionTable('bigint');
        $this->approve(self::HARI, $id)->assertOk()->assertJsonPath('data.amount', 4839);
        $this->assertSame(200, (int) $this->leaveEncashmentHeads()[0]['id']);
        $this->assertSame(200, (int) $this->payRows()[0]['deduction_type']);
    }

    // ═══ the policy at the moment of approval ═══════════════════════════════════════════════════════════════════════════════════

    public function test_a_request_whose_leave_no_longer_allows_it_cannot_be_approved(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        // from 10 December the policy no longer lets Earned Leave be cashed in
        $this->savePolicy([self::CASUAL => $this->rules(['amount' => 21]), self::EARNED => $this->rules(['amount' => 21]), self::SICK => $this->rules(['amount' => 7])], '2026-12-10');
        $before = $this->moneyState();

        $response = $this->approve(self::HARI, $id);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'This request cannot be approved now. Days of this leave cannot be cashed in. Reject it, or ask the person to apply again.');
        $this->assertSame($before, $this->moneyState());
        $this->assertSame('pending', $this->requestRow($id)['status']);

        // a rejection still works
        $this->decide(self::HARI, $id, 'rejected', 'Policy changed')->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_the_balance_is_judged_without_the_requests_own_reservation(): void
    {
        $id = $this->asked(self::RAVI, self::CASUAL, 10);    // 21 - 10 = 11 kept, fine
        // meanwhile 10 days of Casual Leave were taken
        $this->leave(self::T, self::RAVI, self::CASUAL, '2026-12-01', '2026-12-10', 10.0);
        $before = $this->moneyState();

        $response = $this->approve(self::HARI, $id);

        // without its own 10 days the balance is 21 - 10 taken = 11, and 11 - 10 would leave 1 of the 5 to keep ("You have 1 day" would be the words if its own reservation were counted)
        $response->assertStatus(422);
        $response->assertJsonPath('message', 'This request cannot be approved now. You must keep at least 5 days. You have 11 days, so at most 6 days can be cashed in. Reject it, or ask the person to apply again.');
        $this->assertSame($before, $this->moneyState());
        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame(1.0, $this->balanceOf(self::RAVI, self::CASUAL), 'the reservation is put back after the read');
    }

    public function test_the_leave_policy_being_off_stops_an_approval_but_not_a_rejection(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $this->engineOff();
        $before = $this->moneyState();

        $this->approve(self::HARI, $id)->assertStatus(422)->assertJsonPath('message', 'Leave policy is not turned on for your organisation, so this request cannot be approved.');
        $this->assertSame($before, $this->moneyState());

        $this->decide(self::HARI, $id, 'rejected')->assertOk();
    }

    // ═══ rejecting, cancelling, and doing either twice ═════════════════════════════════════════════════════════════════════════

    public function test_a_rejection_records_who_and_why_and_leaves_no_money_behind(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $before = $this->moneyState();

        $response = $this->decide(self::HARI, $id, 'rejected', 'Not this month');

        $response->assertOk();
        $response->assertJsonPath('message', 'The request was rejected.');
        $this->assertSame(['rejected', 'Hari Rao', 'Not this month', null, null], [$response->json('data.status'), $response->json('data.decided_by_name'), $response->json('data.decision_note'), $response->json('data.amount'), $response->json('data.payroll_month')]);
        $this->assertSame($before, $this->moneyState(), 'no ledger row, no pay row, no head');
        $this->assertSame(21.0, $this->balanceOf(self::RAVI, self::EARNED), 'the reserved days are free again');
        $this->assertSame(1, $this->auditCount('master_setup.encashment_decided'));

        $again = $this->approve(self::HARI, $id);
        $again->assertStatus(422);
        $again->assertJsonPath('message', 'This request is already rejected. It cannot be decided again.');
        $this->assertSame($before, $this->moneyState());
    }

    public function test_a_person_withdraws_their_own_waiting_request_and_it_leaves_nothing_behind(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $before = $this->moneyState();

        $response = $this->enc('POST', '/' . $id . '/cancel', self::RAVI);

        $response->assertOk();
        $response->assertJsonPath('message', 'Your request was cancelled.');
        $response->assertJsonPath('data.status', 'cancelled');
        $this->assertSame($before, $this->moneyState());
        $this->assertSame(21.0, $this->balanceOf(self::RAVI, self::EARNED));
        $this->assertSame(1, $this->auditCount('master_setup.encashment_cancelled'));

        $again = $this->enc('POST', '/' . $id . '/cancel', self::RAVI);
        $again->assertStatus(422);
        $again->assertJsonPath('message', 'Only a request that is still waiting can be cancelled.');

        // and a withdrawn request cannot be approved
        $this->approve(self::HARI, $id)->assertStatus(422)->assertJsonPath('message', 'This request is already cancelled. It cannot be decided again.');
        $this->assertSame($before, $this->moneyState());
    }

    public function test_an_approved_request_cannot_be_withdrawn(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $this->approve(self::HARI, $id)->assertOk();
        $state = $this->moneyState();

        $this->enc('POST', '/' . $id . '/cancel', self::RAVI)->assertStatus(422)->assertJsonPath('message', 'Only a request that is still waiting can be cancelled.');
        $this->assertSame($state, $this->moneyState());
        $this->assertSame('approved', $this->requestRow($id)['status']);
    }

    public function test_approving_the_same_request_twice_pays_it_once(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $this->approve(self::HARI, $id)->assertOk();
        $state = $this->moneyState();

        $second = $this->approve(self::HARI, $id);

        $second->assertStatus(422);
        $second->assertJsonPath('message', 'This request is already approved. It cannot be decided again.');
        $this->assertSame($state, $this->moneyState(), 'one ledger row, one pay row, the same amount');
        $this->assertCount(1, $this->cashedInLedger());
        $this->assertSame(1, $this->auditCount('master_setup.encashment_decided'));
        $this->assertSame(4839, (int) $this->payRows()[0]['deduction_amount']);

        // a second approver arriving a moment later is told the same
        $this->approve(self::DEEP, $id)->assertStatus(404);   // outside the department head's scope
        $this->approve(self::ADMIN2, $id)->assertStatus(404);
    }

    public function test_a_decision_that_lost_a_race_is_refused_and_writes_nothing(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);
        $before = $this->moneyState();

        // another writer rejects the request in the moment between this decision reading it (it was waiting) and writing it: the first query of the pay line is where that happens here
        $raced = false;
        DB::listen(function ($query) use (&$raced, $id) {
            if (! $raced && str_contains($query->sql, 'payroll_types')) {
                $raced = true;
                DB::table('hrms_leave_encashment')->where('id', $id)->update(['status' => 'rejected']);
            }
        });

        $response = $this->approve(self::HARI, $id);

        $this->assertTrue($raced);
        $response->assertStatus(409);
        $response->assertJsonPath('message', 'This request was decided a moment ago. Reload to see where it is now.');
        $this->assertSame('rejected', $this->requestRow($id)['status'], 'the other writer\'s decision stands');
        $this->assertSame($before, $this->moneyState(), 'no ledger row, no pay row, no head');
        $this->assertSame(0, $this->auditCount('master_setup.encashment_decided'));
    }

    public function test_a_decision_must_say_approved_or_rejected(): void
    {
        $id = $this->asked(self::RAVI, self::EARNED, 5);

        $this->decide(self::HARI, $id, 'maybe')->assertStatus(422)->assertJsonPath('message', 'Choose whether to approve or reject the request.');
        $this->enc('POST', '/' . $id . '/decision', self::HARI, [])->assertStatus(422);
        $this->decide(self::HARI, $id, 'rejected', str_repeat('x', 256))->assertStatus(422)->assertJsonPath('message', 'The comment can be at most 255 characters.');
        $this->decide(self::HARI, 999999, 'approved')->assertStatus(404);
        $this->assertSame('pending', $this->requestRow($id)['status']);
    }

    // ═══ the audit log, and what a caller is never shown ════════════════════════════════════════════════════════════════════════

    public function test_every_write_is_in_the_audit_log_in_words_and_without_the_reason(): void
    {
        $id = $this->ask(self::RAVI, self::EARNED, 5, ['reason' => 'A private family matter'])->json('data.id');
        $this->approve(self::HARI, (int) $id)->assertOk();
        $other = $this->asked(self::RAVI, self::CASUAL, 2);
        $this->enc('POST', '/' . $other . '/cancel', self::RAVI)->assertOk();

        foreach (['master_setup.encashment_requested' => 2, 'master_setup.encashment_decided' => 1, 'master_setup.encashment_cancelled' => 1] as $type => $count) {
            $this->assertSame($count, $this->auditCount($type), $type);
        }
        $everything = (string) DB::table('g2g_event')->where('type', 'like', 'master_setup.encashment_%')->pluck('payload')->implode(' ');
        $this->assertStringNotContainsString('private family', $everything, 'the reason a person types is never written to the log');
        $this->assertStringContainsString('Earned Leave', $everything);
        $this->assertStringContainsString('5 days', $everything);
    }

    public function test_a_database_error_never_shows_the_caller_any_sql(): void
    {
        DB::statement('DROP TABLE hrms_leave_encashment');

        foreach ([['GET', ''], ['GET', '/options'], ['POST', '']] as [$method, $path]) {
            $response = $this->enc($method, $path, self::RAVI, ['leave_type_id' => self::EARNED, 'days' => 2]);
            $this->assertSame(500, $response->getStatusCode(), "$method $path");
            $this->assertSame('The request could not be completed.', $response->json('message'));
            $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
            $this->assertStringNotContainsString('hrms_leave_encashment', (string) $response->getContent());
        }
    }

    public function test_the_three_settings_of_the_leave_policy_are_on_because_the_controller_exists(): void
    {
        $this->assertTrue(class_exists(\App\Services\Leave\Policy\LeaveEncashment::CONTROLLER));
        $this->assertTrue(\App\Services\Leave\Policy\LeaveEncashment::wired());
        $keys = array_map(static fn ($setting) => $setting->key, (new \App\Domain\MasterSetup\Areas\LeavePolicyArea())->settings());
        $this->assertSame(\App\Services\Leave\Policy\LeaveEncashment::KEYS, array_values(array_intersect($keys, \App\Services\Leave\Policy\LeaveEncashment::KEYS)));
    }
}
