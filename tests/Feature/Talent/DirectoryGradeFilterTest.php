<?php

namespace Tests\Feature\Talent;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\HRMS\EmployeeDirectoryController;
use App\Services\Account\ProfileVisibility;
use App\Services\Attendance\ShiftSchema;
use App\Services\People\DesignationGrades;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE GRADE IN THE DIRECTORY LIST (S1, 30 Dec 2026): `GET api/employees-management?grade=<code>|_none`, and `grade_code` / `grade` on each row, through the controller's real `index()` on an
 * in-memory table (the pattern of DirectoryFormerEmployeesTest).
 *
 * A person's grade is what Probation and notice see: the FIRST live row of `org_designation`, its words turned into a step of the organisation's ladder. The list uses that same reader, so the
 * people a grade filter keeps are exactly the people that grade's rules reach. Only HR and administrators see grades or filter by them (the same people as the grade on the record).
 *
 * Organisation 6501 has a ladder G1 Trainee, G2 Executive, G3 Manager; 6502 has none.
 *   1 Hira      the HR caller, no row
 *   2 Asha      "G2"                       -> g2
 *   3 Ravi      "g1 " (capitals, a space)  -> g1
 *   4 Meera     "Board of Director"        -> on no step: no grade here
 *   5 Neel      "NULL"                     -> the word an import leaves: no grade
 *   6 Esha      a DELETED first row "G3", then a live row "G1" -> g1 (the first row that is not deleted)
 *   7 Omar      the plain employee who is asking in the "not HR" tests, "G3" -> g3
 *   20          of organisation 6502, "G2": never in 6501's list, whatever is asked
 */
class DirectoryGradeFilterTest extends TestCase
{
    private const T = 6501;

    private const T2 = 6502;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-30 10:00:00', 'UTC'));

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
            $t->string('deleted_at')->nullable();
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
        Schema::create('user_preferences', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->text('pref_value')->nullable();
            $t->timestamps();
        });
        Schema::create('org_designation', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('designation')->default('');
            $t->string('level')->default('');
            $t->string('branch')->default('');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        ShiftSchema::flush();

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'name' => 'HR', 'role_key' => 'hr_manager'],
            ['id' => 2, 'sub_institute_id' => self::T, 'name' => 'Employee', 'role_key' => 'employee'],
        ]);
        foreach ([[1, 'Hira', 'HR', 1], [2, 'Asha', 'Two', 2], [3, 'Ravi', 'Three', 2], [4, 'Meera', 'Four', 2], [5, 'Neel', 'Five', 2], [6, 'Esha', 'Six', 2], [7, 'Omar', 'Seven', 2]] as [$id, $first, $last, $profile]) {
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::T, 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@example.test', 'status' => 1, 'user_profile_id' => $profile]);
        }
        DB::table('tbluser')->insert(['id' => 20, 'sub_institute_id' => self::T2, 'first_name' => 'Other', 'last_name' => 'Organisation', 'email' => 'other@example.test', 'status' => 1, 'user_profile_id' => 2]);

        $row = fn (int $user, string $level, ?string $deleted = null, int $org = self::T) => ['user_id' => $user, 'sub_institute_id' => $org, 'designation' => 'x', 'level' => $level, 'branch' => 'Main', 'deleted_at' => $deleted];
        DB::table('org_designation')->insert([
            $row(2, 'G2'), $row(3, 'g1 '), $row(4, 'Board of Director'), $row(5, 'NULL'),
            $row(6, 'G3', '2026-01-01 00:00:00'), $row(6, 'G1'),   // the first row is deleted: the live one counts
            $row(7, 'G3'), $row(20, 'G2', null, self::T2),
        ]);

        $clean = (new DesignationGradesArea())->normalise(self::T, ['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']]]);
        (new PolicyStore())->append(self::T, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2020-01-01', '2020-01-01', null, 1);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ShiftSchema::flush();
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>} the status and the body of the real `index()` for this caller */
    private function ask(array $query = [], int $caller = 1, int $org = self::T): array
    {
        $controller = new class extends EmployeeDirectoryController {
            public int $org = 0;

            public int $caller = 0;

            public function __construct() {}

            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => $this->org, 'user_id' => $this->caller, 'user' => (object) ['id' => $this->caller, 'user_profile_id' => null, 'department_id' => null]];
            }
        };
        $controller->org = $org;
        $controller->caller = $caller;

        $response = $controller->index(Request::create('/api/employees-management', 'GET', $query), app(ProfileVisibility::class));

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    /** @return list<int> */
    private function ids(array $body): array
    {
        $ids = array_map(fn ($row) => (int) $row['id'], $body['data']);
        sort($ids);

        return $ids;
    }

    // ── the filter ──────────────────────────────────────────────────────────────

    public function test_hr_can_list_the_people_who_hold_a_grade(): void
    {
        [$status, $g2] = $this->ask(['grade' => 'g2']);
        $this->assertSame(200, $status);
        $this->assertSame([2], $this->ids($g2));
        $this->assertSame(1, $g2['meta']['total'], 'the count is of the same list');
        $this->assertTrue($g2['meta']['grade_filter'], 'the answer says it can be filtered by grade and carries the grade: the screen draws its filter and column on this word');

        $this->assertSame([3, 6], $this->ids($this->ask(['grade' => 'g1'])[1]), 'Ravi ("g1 ") and Esha (her first row is deleted: the live "G1" row counts)');
        $this->assertSame([7], $this->ids($this->ask(['grade' => 'g3'])[1]), 'Esha\'s deleted "G3" row is nobody\'s grade');
    }

    public function test_no_grade_is_asked_for_with_none_and_means_anybody_who_holds_no_step_of_the_ladder(): void
    {
        [$status, $none] = $this->ask(['grade' => '_none']);

        $this->assertSame(200, $status);
        $this->assertSame([1, 4, 5], $this->ids($none), 'Hira has no row; Meera\'s words are on no step; Neel\'s row says NULL');
        $this->assertNotContains(20, $this->ids($none), 'another organisation\'s people are never in the list');
    }

    public function test_the_filter_works_with_the_other_filters_and_the_organisations_own_people_only(): void
    {
        $this->assertSame([6], $this->ids($this->ask(['grade' => 'g1', 'q' => 'Esha'])[1]));
        $this->assertSame([], $this->ids($this->ask(['grade' => 'g2', 'q' => 'Esha'])[1]));
        $this->assertNotContains(20, $this->ids($this->ask(['grade' => 'g2'])[1]), 'person 20 holds "G2" in organisation 6502: not this organisation\'s G2');
    }

    public function test_an_empty_answer_under_the_grade_filter_says_it_is_the_filter(): void
    {
        DB::table('org_designation')->where('user_id', 2)->delete();

        [, $none] = $this->ask(['grade' => 'g2']);

        $this->assertSame([], $this->ids($none));
        $this->assertSame('No employees match these filters.', $none['meta']['empty_reason']);
        $this->assertFalse($none['meta']['empty_is_expected']);
    }

    public function test_a_grade_that_is_not_on_the_ladder_is_refused_not_answered_with_an_empty_list(): void
    {
        [$status, $body] = $this->ask(['grade' => 'g9']);
        $this->assertSame(422, $status);
        $this->assertSame('That grade is not on your list.', $body['message']);

        $this->assertSame(422, $this->ask(['grade' => 'G2'])[0], 'a code, not words');
        $this->assertSame(422, $this->ask(['grade' => 'none'])[0], 'the way to ask for nobody is _none, which can never be a code');
    }

    public function test_an_organisation_with_no_ladder_refuses_a_grade_and_shows_none(): void
    {
        DB::table('tbluser')->where('id', 21)->delete();
        DB::table('tbluser')->insert(['id' => 21, 'sub_institute_id' => self::T2, 'first_name' => 'Boss', 'last_name' => 'Two', 'email' => 'boss2@example.test', 'status' => 1, 'user_profile_id' => 1]);

        [$status] = $this->ask(['grade' => 'g2'], 21, self::T2);
        $this->assertSame(422, $status, 'no ladder: no step to ask for');

        [$status, $list] = $this->ask([], 21, self::T2);
        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('grade_code', $list['data'][0], 'nothing to say about a ladder that does not exist');
        $this->assertFalse($list['meta']['grade_filter'], 'no ladder: no Grade filter on the screen');
    }

    // ── who may ask ──────────────────────────────────────────────────────────────

    public function test_a_plain_employee_may_not_filter_by_grade_and_is_not_shown_anybodys_grade(): void
    {
        [$status, $body] = $this->ask(['grade' => 'g3'], 7);
        $this->assertSame(403, $status);
        $this->assertSame('Only HR and administrators can filter by grade.', $body['message']);
        $this->assertSame(403, $this->ask(['grade' => '_none'], 7)[0], 'asking for "nobody" would give the same secret away');

        [$status, $list] = $this->ask([], 7);
        $this->assertSame(200, $status);
        $this->assertFalse($list['meta']['grade_filter'], 'a plain employee is not offered the filter');
        $this->assertNotEmpty($list['data']);
        foreach ($list['data'] as $row) {
            $this->assertArrayNotHasKey('grade_code', $row);
            $this->assertArrayNotHasKey('grade', $row);
        }
    }

    // ── the column ───────────────────────────────────────────────────────────────

    public function test_every_row_for_hr_says_the_persons_grade_the_way_the_readers_see_it(): void
    {
        $rows = collect($this->ask([])[1]['data'])->keyBy('id');

        $this->assertSame(['g2', 'G2'], [$rows[2]['grade_code'], $rows[2]['grade']]);
        $this->assertSame(['g1', 'G1'], [$rows[3]['grade_code'], $rows[3]['grade']], 'the words of the step, whatever capitals the record has');
        $this->assertSame(['g1', 'G1'], [$rows[6]['grade_code'], $rows[6]['grade']]);
        $this->assertSame([null, null], [$rows[4]['grade_code'], $rows[4]['grade']], 'words on no step: no grade here (the Edit drawer says what they are)');
        $this->assertSame([null, null], [$rows[5]['grade_code'], $rows[5]['grade']]);
        $this->assertSame([null, null], [$rows[1]['grade_code'], $rows[1]['grade']], 'no row');
        $this->assertArrayNotHasKey(20, $rows->all());

        // and it is the SAME answer the Master Setup resolver reads, for every person of the list
        $facts = (new \App\Domain\MasterSetup\DbSubjectFacts())->grades(self::T, $rows->keys()->map(fn ($id) => (int) $id)->all());
        foreach ($rows as $id => $row) {
            $this->assertSame($facts[(int) $id] ?? null, $row['grade_code'], "person {$id}: the list and the reader agree");
        }
    }

    public function test_the_grade_changes_when_the_record_changes_there_is_no_copy_to_go_stale(): void
    {
        $this->assertSame('g2', collect($this->ask([])[1]['data'])->keyBy('id')[2]['grade_code']);

        DB::table('org_designation')->where('user_id', 2)->update(['level' => 'G3']);

        $rows = collect($this->ask([])[1]['data'])->keyBy('id');
        $this->assertSame('g3', $rows[2]['grade_code']);
        $this->assertSame([2, 7], $this->ids($this->ask(['grade' => 'g3'])[1]));
    }
}
