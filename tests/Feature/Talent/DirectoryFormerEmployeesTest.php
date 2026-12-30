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
}
