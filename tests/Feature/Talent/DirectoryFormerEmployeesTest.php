<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\HRMS\EmployeeDirectoryController;
use App\Services\Account\ProfileVisibility;
use App\Services\Attendance\ShiftSchema;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE DIRECTORY LIST AND THE PEOPLE WHO HAVE LEFT (S2 / E, 30 Dec 2026): `GET api/employees-management?former=hide|show|only`, through the controller's real `index()` on an in-memory table.
 *
 * A person whose last working day has passed (`tbluser.terminated_date` earlier than the organisation's today) is a FORMER employee:
 *   - the default list (`former=hide`, and no parameter) does not carry them, so they are absent from every pick-list that reads the Directory (assignee, approver, manager);
 *   - `former=show` carries everybody, `former=only` carries only them; every row says `is_former` and `last_working_day` (the raw `terminated_date` never leaves the controller);
 *   - the LAST working day itself is still a working day; a leaving date in the future, an empty one and the legacy zero date (`0000-00-00`, which 200 rows of dev held) all mean "still here";
 *   - another organisation's people are never in the list, whatever the parameter says.
 * The clock is frozen at 21 Dec 2026 10:00 UTC (= 15:30 the same day on the organisation's clock).
 *
 * EX-EMPLOYEES, the owner's rule of 31 Dec 2026 ("until an administrator deactivates a person they stay; then the name leaves the Directory and the person is in an Ex-employees tab"): an
 * INACTIVE person (status other than 1) is an ex-employee too, whether or not a leaving date exists. The default list carries current people only (unless the caller sends `status`
 * itself), `former=only` carries both kinds, every ex-employee row says why (`former_reason`), what access is left (`access`, `access_until`) and which exit case it belongs to, and
 * `meta.counts` gives the two tab numbers for the whole organisation.
 */
class DirectoryFormerEmployeesTest extends TestCase
{
    private const TENANT = 6401;

    private const OTHER_TENANT = 6402;

    private const ACTOR = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00', 'UTC'));

        // SQLite has none of the MySQL functions the controller's real SELECT uses.
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('TIME_FORMAT', fn ($time, $format) => $time === null ? null : substr((string) $time, 0, 5), 2);
        $pdo->sqliteCreateFunction('CONCAT_WS', fn ($sep, ...$parts) => implode((string) $sep, array_filter($parts, fn ($p) => $p !== null)), -1);
        $pdo->sqliteCreateFunction('SUBSTRING_INDEX', fn ($text, $delimiter, $count) => $text === null ? null : implode((string) $delimiter, array_slice(explode((string) $delimiter, (string) $text), 0, (int) $count)), 3);

        $columns = array_merge(
            array_map(fn ($c) => substr($c, 2), (new \ReflectionClassConstant(EmployeeDirectoryController::class, 'LIST_COLUMNS'))->getValue()),
            ['middle_name', 'terminated_date', 'shift_id', 'location_id', 'group_home_user_id', 'sub_institute_id', 'deleted_at']
        );
        $columns = array_values(array_unique(array_diff($columns, ['id'])));
        Schema::create('tbluser', function ($t) use ($columns) {
            $t->bigIncrements('id');
            foreach ($columns as $c) {
                $t->string($c)->nullable();
            }
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('status')->nullable();
            $t->string('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('deleted_at')->nullable();
        });
        Schema::create('hrms_shifts', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('start_time')->nullable();
            $t->string('end_time')->nullable();
        });
        Schema::create('user_preferences', function ($t) {   // the colleague-visibility choices the list reads (the real migration asks information_schema, which sqlite has not)
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->text('pref_value')->nullable();
            $t->timestamps();
        });
        ShiftSchema::flush();

        $people = [
            [1, 'Hira', 'HR', null],                    // the caller, works here
            [2, 'Asha', 'Stays', null],                 // no leaving date
            [3, 'Ravi', 'Leaves', '2026-12-31'],        // leaves in the future: still here
            [4, 'Meera', 'Today', '2026-12-21'],        // the last working day is TODAY: still here
            [5, 'Neel', 'Left', '2026-12-20'],          // left yesterday: a former employee
            [6, 'Esha', 'Gone', '2026-06-30'],          // left months ago
            [7, 'Zara', 'Zero', '0000-00-00'],          // the legacy "never": still here
            [8, 'Omar', 'Empty', ''],                   // an empty string: still here
        ];
        foreach ($people as [$id, $first, $last, $left]) {
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::TENANT, 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@example.test', 'status' => 1, 'terminated_date' => $left]);
        }
        DB::table('tbluser')->insert(['id' => 20, 'sub_institute_id' => self::OTHER_TENANT, 'first_name' => 'Other', 'last_name' => 'Organisation', 'email' => 'other@example.test', 'status' => 1, 'terminated_date' => '2026-06-30']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ShiftSchema::flush();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function list(array $query = []): array
    {
        $controller = new class extends EmployeeDirectoryController {
            public function __construct() {}

            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => 6401, 'user_id' => 1, 'user' => (object) ['id' => 1, 'user_profile_id' => null, 'department_id' => null]];
            }
        };

        $response = $controller->index(Request::create('/api/employees-management', 'GET', $query), app(ProfileVisibility::class));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true);
    }

    /** @return list<int> the ids the list carries */
    private function ids(array $body): array
    {
        $ids = array_map(fn ($row) => (int) $row['id'], $body['data']);
        sort($ids);

        return $ids;
    }

    public function test_the_default_list_does_not_carry_people_who_have_left(): void
    {
        $default = $this->list();

        $this->assertSame([1, 2, 3, 4, 7, 8], $this->ids($default), 'Neel (left yesterday) and Esha (left in June) are gone; today\'s last working day, a future date, an empty date and a zero date are still here');
        $this->assertSame($this->ids($default), $this->ids($this->list(['former' => 'hide'])), 'no parameter is the same as hide');
        $this->assertSame($this->ids($default), $this->ids($this->list(['former' => 'anything else'])), 'a word it does not know is the default, never "everybody"');
        $this->assertSame(6, $default['meta']['total'], 'the count is of the same list');
    }

    public function test_every_row_carries_the_weekly_off_of_the_person_from_the_one_working_days_service(): void
    {
        // this world has no shift tables, so nobody has a schedule of their own: the rows say Sunday, and that it is the default (the shift-world test pins the five-day and six-day weeks)
        $rows = collect($this->list(['former' => 'show'])['data'])->keyBy('id');

        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $id) {
            $this->assertSame(['Sun'], $rows[$id]['weekly_off'], "person {$id}");
            $this->assertTrue($rows[$id]['weekly_off_is_default'], "person {$id}: the default is said");
        }
    }

    public function test_show_lists_everybody_and_only_lists_the_people_who_left(): void
    {
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8], $this->ids($this->list(['former' => 'show'])));
        $only = $this->list(['former' => 'only']);

        $this->assertSame([5, 6], $this->ids($only));
        $this->assertSame(2, $only['meta']['total']);
    }

    public function test_every_row_says_whether_the_person_is_a_former_employee_and_never_shows_the_raw_date(): void
    {
        $rows = collect($this->list(['former' => 'show'])['data'])->keyBy('id');

        $this->assertFalse($rows[2]['is_former']);
        $this->assertNull($rows[2]['last_working_day']);
        $this->assertFalse($rows[3]['is_former'], 'a leaving date in the future: still here');
        $this->assertSame('2026-12-31', $rows[3]['last_working_day'], 'the date is still told, so the screen can say "leaves on 31 Dec"');
        $this->assertFalse($rows[4]['is_former'], 'the last working day itself is a working day');
        $this->assertTrue($rows[5]['is_former']);
        $this->assertSame('2026-12-20', $rows[5]['last_working_day']);
        $this->assertTrue($rows[6]['is_former']);
        $this->assertFalse($rows[7]['is_former'], 'the legacy zero date is "never"');
        $this->assertNull($rows[7]['last_working_day']);
        $this->assertNull($rows[8]['last_working_day']);

        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('terminated_date', $row, 'the raw column is not part of the answer');
        }
    }

    public function test_another_organisations_people_are_never_in_the_list(): void
    {
        foreach (['hide', 'show', 'only'] as $mode) {
            $this->assertNotContains(20, $this->ids($this->list(['former' => $mode])), $mode);
        }
    }

    public function test_an_empty_answer_under_the_filter_says_it_is_the_filter(): void
    {
        DB::table('tbluser')->whereIn('id', [5, 6])->update(['terminated_date' => null]);

        $none = $this->list(['former' => 'only']);

        $this->assertSame([], $this->ids($none));
        $this->assertSame('No employees match these filters.', $none['meta']['empty_reason']);
        $this->assertFalse($none['meta']['empty_is_expected']);
    }

    public function test_the_date_moves_with_the_organisations_day(): void
    {
        // 20 Dec 2026, 18:29 UTC is still the 20th on the organisation's clock: a person whose last working day is the 20th is still here
        Carbon::setTestNow(Carbon::parse('2026-12-20 18:29:00', 'UTC'));
        $this->assertContains(5, $this->ids($this->list()), 'it is 23:59 on the last working day');

        // one minute later it is the 21st there
        Carbon::setTestNow(Carbon::parse('2026-12-20 18:30:00', 'UTC'));
        $this->assertNotContains(5, $this->ids($this->list()), 'the last working day is over on the organisation\'s clock, though the server still says the 20th');
    }

    public function test_a_host_without_the_leaving_date_column_lists_everybody_as_before(): void
    {
        Schema::table('tbluser', fn ($t) => $t->dropColumn('terminated_date'));
        ShiftSchema::flush();

        $body = $this->list();

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8], $this->ids($body));
        $this->assertArrayNotHasKey('is_former', $body['data'][0]);
    }

    // ── EX-EMPLOYEES: inactive people (31 Dec 2026) ─────────────────────────────────────────────────────────────────────────────────────

    /** Three people an administrator deactivated: no date at all, a date long past, and a date still ahead. */
    private function addInactive(): void
    {
        foreach ([[30, 'Ines', 'Inactive', ''], [31, 'Omar', 'Off', '2026-06-30'], [32, 'Kiran', 'Ahead', '2027-03-01']] as [$id, $first, $last, $left]) {
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::TENANT, 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@example.test', 'status' => 0, 'terminated_date' => $left]);
        }
    }

    public function test_an_inactive_person_is_not_in_the_default_list_and_is_an_ex_employee(): void
    {
        $this->addInactive();

        $this->assertSame([1, 2, 3, 4, 7, 8], $this->ids($this->list()), 'nobody who was deactivated is in the list people work from');
        $this->assertSame([5, 6, 30, 31, 32], $this->ids($this->list(['former' => 'only'])), 'ex-employees: the two who left AND the three who were deactivated');
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 30, 31, 32], $this->ids($this->list(['former' => 'show'])), 'show is still everybody');
    }

    public function test_a_caller_that_sends_status_itself_gets_what_it_asked_for(): void
    {
        $this->addInactive();

        $this->assertSame([30, 32], $this->ids($this->list(['status' => '0'])), 'status=0 still lists the inactive people who have not left (a screen that asks for them gets them)');
        $this->assertSame([1, 2, 3, 4, 7, 8], $this->ids($this->list(['status' => '1'])), 'status=1 is the list of old: active people who have not left');
        $this->assertSame([30, 31, 32], $this->ids($this->list(['status' => '0', 'former' => 'only'])), 'both asked for: both applied');
    }

    public function test_each_ex_employee_says_why_and_what_access_is_left(): void
    {
        $this->addInactive();
        $rows = collect($this->list(['former' => 'only'])['data'])->keyBy('id');

        $this->assertSame('left', $rows[5]['former_reason']);
        $this->assertSame('payslips_only', $rows[5]['access'], 'left yesterday: the thirty days after the last working day are still running');
        $this->assertSame('2027-01-19', $rows[5]['access_until'], '20 Dec 2026 + 30 days');
        $this->assertSame('login_off', $rows[6]['access'], 'left in June: the days are over');
        $this->assertNull($rows[6]['access_until']);

        $this->assertSame('inactive', $rows[30]['former_reason'], 'deactivated, no leaving date');
        $this->assertSame('login_off', $rows[30]['access']);
        $this->assertNull($rows[30]['last_working_day']);
        $this->assertSame('left', $rows[31]['former_reason'], 'deactivated AND a leaving date long past: they left');
        $this->assertSame('login_off', $rows[31]['access'], 'deactivated: no login, whatever the dates say');
        $this->assertSame('inactive', $rows[32]['former_reason'], 'a date still ahead has not passed: the reason is the deactivation');
        $this->assertSame('2027-03-01', $rows[32]['last_working_day'], 'the date is still told');
        $this->assertSame('login_off', $rows[32]['access']);

        foreach (['hide'] as $mode) {
            foreach ($this->list(['former' => $mode])['data'] as $row) {
                $this->assertFalse($row['is_former'], "person {$row['id']}");
                foreach (['former_reason', 'access', 'access_until', 'exit_type', 'exit_case_id'] as $member) {
                    $this->assertArrayNotHasKey($member, $row, "a person who works here carries no {$member}");
                }
            }
        }
    }

    public function test_a_person_who_was_deactivated_inside_the_days_after_leaving_has_no_login(): void
    {
        // left yesterday (the thirty days of payslips are running) AND an administrator then deactivated them: the deactivation wins, they cannot sign in
        DB::table('tbluser')->insert(['id' => 33, 'sub_institute_id' => self::TENANT, 'first_name' => 'Dev', 'last_name' => 'Deactivated', 'email' => 'dev@example.test', 'status' => 0, 'terminated_date' => '2026-12-20']);

        $row = collect($this->list(['former' => 'only'])['data'])->keyBy('id')[33];

        $this->assertSame('left', $row['former_reason']);
        $this->assertSame('login_off', $row['access']);
        $this->assertNull($row['access_until']);
    }

    public function test_the_tab_numbers_are_the_whole_organisation_and_not_narrowed_by_a_search(): void
    {
        $this->assertSame(['current' => 6, 'former' => 2], $this->list()['meta']['counts']);

        $this->addInactive();
        $body = $this->list(['q' => 'Asha']);

        $this->assertSame(1, $body['meta']['total'], 'the search narrows the list');
        $this->assertSame(['current' => 6, 'former' => 5], $body['meta']['counts'], 'but not the numbers of the tabs; another organisation\'s person is not counted');
        $this->assertSame($body['meta']['counts'], $this->list(['former' => 'only'])['meta']['counts'], 'the same numbers on whichever tab is asked for');
        $this->assertSame(6, $this->list()['meta']['total']);
        $this->assertSame(5, $this->list(['former' => 'only'])['meta']['total'], 'a tab\'s number is what its list holds');
    }

    public function test_an_ex_employee_names_the_exit_case_it_belongs_to_and_never_a_withdrawn_one(): void
    {
        $this->addInactive();
        Schema::create('talent_offboarding_cases', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('employee_id');
            $t->string('exit_type')->nullable();
            $t->string('status')->nullable();
            $t->string('deleted_at')->nullable();
        });
        DB::table('talent_offboarding_cases')->insert([
            ['id' => 1, 'sub_institute_id' => self::TENANT, 'employee_id' => 5, 'exit_type' => 'resignation', 'status' => 'Clearance', 'deleted_at' => null],
            ['id' => 2, 'sub_institute_id' => self::TENANT, 'employee_id' => 6, 'exit_type' => 'voluntary', 'status' => 'Withdrawn', 'deleted_at' => null],
            ['id' => 3, 'sub_institute_id' => self::TENANT, 'employee_id' => 6, 'exit_type' => 'involuntary', 'status' => 'Closed', 'deleted_at' => null],
            ['id' => 4, 'sub_institute_id' => self::TENANT, 'employee_id' => 30, 'exit_type' => 'voluntary', 'status' => 'cancelled', 'deleted_at' => null],
            ['id' => 5, 'sub_institute_id' => self::TENANT, 'employee_id' => 31, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'deleted_at' => '2026-12-01 00:00:00'],
            ['id' => 6, 'sub_institute_id' => self::OTHER_TENANT, 'employee_id' => 32, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'deleted_at' => null],
        ]);

        $rows = collect($this->list(['former' => 'only'])['data'])->keyBy('id');

        $this->assertSame([1, 'resignation'], [$rows[5]['exit_case_id'], $rows[5]['exit_type']]);
        $this->assertSame([3, 'involuntary'], [$rows[6]['exit_case_id'], $rows[6]['exit_type']], 'the withdrawn exit is skipped; the newest one that stands is told');
        $this->assertSame([null, null], [$rows[30]['exit_case_id'], $rows[30]['exit_type']], 'a withdrawn exit is not the person\'s exit');
        $this->assertSame([null, null], [$rows[31]['exit_case_id'], $rows[31]['exit_type']], 'a deleted case is not told');
        $this->assertSame([null, null], [$rows[32]['exit_case_id'], $rows[32]['exit_type']], 'another organisation\'s case is never told');
    }

    public function test_a_person_deactivated_by_hand_left_on_the_day_their_exit_case_says(): void
    {
        $this->addInactive();
        foreach ([[34, 'Tara', 'Ahead'], [35, 'Uma', 'Zero'], [36, 'Vik', 'Today']] as [$id, $first, $last]) {
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::TENANT, 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@example.test', 'status' => 0, 'terminated_date' => null]);
        }
        Schema::create('talent_offboarding_cases', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('employee_id');
            $t->string('exit_type')->nullable();
            $t->string('status')->nullable();
            $t->string('last_working_day')->nullable();
            $t->string('deleted_at')->nullable();
        });
        DB::table('talent_offboarding_cases')->insert([
            ['sub_institute_id' => self::TENANT, 'employee_id' => 30, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'last_working_day' => '2026-12-10', 'deleted_at' => null],
            ['sub_institute_id' => self::TENANT, 'employee_id' => 32, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'last_working_day' => '2026-12-01', 'deleted_at' => null],
            ['sub_institute_id' => self::TENANT, 'employee_id' => 34, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'last_working_day' => '2027-01-15', 'deleted_at' => null],
            ['sub_institute_id' => self::TENANT, 'employee_id' => 35, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'last_working_day' => '0000-00-00', 'deleted_at' => null],
            ['sub_institute_id' => self::TENANT, 'employee_id' => 36, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'last_working_day' => '2026-12-21', 'deleted_at' => null],
        ]);

        $rows = collect($this->list(['former' => 'only'])['data'])->keyBy('id');

        $this->assertSame('2026-12-10', $rows[30]['last_working_day'], 'deactivated, no date of their own: the day the exit case says they left');
        $this->assertSame('inactive', $rows[30]['former_reason'], 'what it says about WHY is not changed by the day');
        $this->assertSame('login_off', $rows[30]['access']);
        $this->assertSame('2027-03-01', $rows[32]['last_working_day'], 'their own leaving date always wins over the case');
        $this->assertNull($rows[34]['last_working_day'], 'a last working day still ahead is not "left on"');
        $this->assertNull($rows[35]['last_working_day'], 'a zero date in the case is no date');
        $this->assertSame('2026-12-21', $rows[36]['last_working_day'], 'the last working day is today: they have left by the end of it');
        $this->assertSame('2026-06-30', $rows[31]['last_working_day'], 'a person with their own date and no case is told as before');
    }

    public function test_a_host_without_the_leaving_date_column_has_no_tab_numbers(): void
    {
        Schema::table('tbluser', fn ($t) => $t->dropColumn('terminated_date'));
        ShiftSchema::flush();

        $this->assertArrayNotHasKey('counts', $this->list()['meta']);
    }
}
