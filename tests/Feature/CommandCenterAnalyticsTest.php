<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CommandCenterController;
use App\Http\Middleware\RequireSubjectAuthority;
use App\Models\auth\tbluserModel;
use App\Services\Competency\CommandCenterAnalytics;
use App\Services\Competency\CommandCenterCalendar;
use App\Services\Competency\CommandCenterService;
use App\Services\Competency\EngineSwitches;
use App\Support\Competency\UsableRatings;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * THE DASHBOARD'S ANALYTICS FEED (`GET /competency/command-center/analytics`): four small series by month.
 *
 * The REAL controller behind the REAL gate (`subject:record_readers`) with real Sanctum tokens, the REAL service and the REAL analytics + calendar classes, over one in-memory world worked out by hand.
 * sqlite has no DATE_FORMAT, so a shim for the one format the class uses ('%Y-%m') is registered, as the calendar test registers DATABASE().
 *
 * THE WORLD (organisation 6101, today 2026-12-07, so months_back = 2026-07 .. 2026-12 and months_ahead = 2026-12 .. 2027-05)
 *   callers   500 administrator | 501 reporting manager (reports: 101, 102) | 504 employee | 600 administrator of ANOTHER organisation (6102)
 *   people    101, 102, 105 Engineer (900; 105 through allocated_standards) | 103 Designer (901) | 104 "Zed Zebra", Engineer, INACTIVE | 106 Engineer, TERMINATED
 *   centers   North: 101, 103 | South: 102, 105
 *
 *   ratings   (user, level, when, who gave it, source)                                                       month    checked / self
 *     R1  101 L3 07-15 assessor 999                                                                          2026-07  checked
 *     R2  101 L4 10-05 assessor 999                                                                          2026-10  checked
 *     R3  101 L2 10-06 assessor 101 (herself, source manual)                                                 2026-10  SELF (by the assessor rule)
 *     R4  102 L5 10-20 no assessor, source self                                                              2026-10  SELF (by the source)
 *     R5  103 L1 12-01 assessor 999                                                                          2026-12  checked
 *     R6  105 L3 12-02 no assessor, source self_assessment                                                   2026-12  SELF
 *     R7  102 L4 12-04 no assessor, source lms_quiz (a quiz is not a self-rating)                            2026-12  checked
 *     R8  103 L0 12-04 assessor 999 (not a level 1..5: it is a rating, so it is counted in the month, not in the levels)   2026-12  checked
 *     R9  101 L2 12-31 23:59:59 (the last second of the window)                                              2026-12  checked
 *     R10 101 L5 2026-06-30 23:59:59 (one second before the window) and R11 102 L3 2027-01-01 00:00:00 (the first after it): in no month, in the levels
 *     left out entirely: a test-data rating (101), 104's (inactive), 106's (terminated), 6102's (201)
 *   by month   07: 1/0 | 08: 0/0 | 09: 0/0 | 10: 1/2 | 11: 0/0 | 12: 4/1          levels  1:1  2:2  3:3  4:2  5:2
 *
 *   assessments completed   07-20 (101) | 10-10 (102) | 10-30 23:59:59 (103) | 12-05 (101) | 12-06 (104, inactive: the dashboard's own tile counts the row too)
 *                           left out: open, completed with no date, 06-30 23:59:59, 2027-01-01, in_progress with a date, soft-deleted, another organisation's
 *   by month   07: 1 | 08: 0 | 09: 0 | 10: 2 | 11: 0 | 12: 2
 *
 *   due        assessments 12-01 (101, overdue) 12-10 (101, 102) 2027-01-15 (103) 2027-05-31 (101)          credentials 12-05 (103, overdue) 2027-02-10 (101) 2027-02-20 (102)
 *              plans 12-03 (102, overdue) 2027-03-01 (101) 2027-03-15 (103)                                  learning 12-02 (103, overdue) 2027-04-12 (101, 102)
 *              left out: out of range both sides, completed / expired / revoked, soft-deleted, another organisation's; a cycle starting 2027-01-05 is not a "due"
 *   by month   2026-12: 3/1/1/1 | 2027-01: 1/0/0/0 | 02: 0/2/0/0 | 03: 0/0/2/0 | 04: 0/0/0/2 | 05: 1/0/0/0
 */
class CommandCenterAnalyticsTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const ADMIN = 500;

    private const MANAGER = 501;

    private const EMPLOYEE = 504;

    private const OTHER_ADMIN = 600;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
        UsableRatings::forget();
        Carbon::setTestNow('2026-12-07 12:00:00');

        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->string('user_name')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::table('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('industries')->nullable();
        });
        Schema::table('competency_kasba_rating', function ($t) {
            $t->tinyInteger('is_test_data')->default(0);
        });
        UsableRatings::forget();

        Schema::create('s_competency_assessments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->nullable();
            $t->date('due_date')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_competency_certifications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('name')->nullable();
            $t->string('status')->nullable();
            $t->date('expiry_date')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_competency_development_plans', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->nullable();
            $t->string('approval_status')->nullable();
            $t->date('due_date')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_competency_assessment_cycles', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name')->nullable();
            $t->string('status')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('lms_assignments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id')->default(0);
            $t->string('source')->nullable();
            $t->string('status')->default('Not Started');
            $t->string('approval_status')->default('approved');
            $t->date('due_date')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('status')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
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
        Schema::create('school_setup', function ($t) {
            $t->increments('id');
        });
        DB::table('school_setup')->insert(['id' => 1]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });

        // information_schema shim (sqlite has none), as the calendar test builds it; and MariaDB's DATE_FORMAT for the one format the analytics class groups by
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATABASE', static fn () => 'main', 0);
        $pdo->sqliteCreateFunction('DATE_FORMAT', static function ($value, $format) {
            $time = $value === null ? false : strtotime((string) $value);

            return $time === false ? null : date(strtr((string) $format, ['%Y' => 'Y', '%m' => 'm']), $time);
        }, 2);
        $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $pdo->exec('CREATE TABLE information_schema.tables (table_schema TEXT, table_name TEXT)');
        $pdo->exec('CREATE TABLE information_schema.columns (table_schema TEXT, table_name TEXT, column_name TEXT)');

        $this->theWorld();
        $this->syncInformationSchema();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        UsableRatings::forget();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ the world

    private function theWorld(): void
    {
        $t = self::TENANT;
        $o = self::OTHER_TENANT;

        DB::table('s_user_jobrole')->insert([
            ['id' => 900, 'sub_institute_id' => $t, 'jobrole' => 'Engineer', 'department_id' => 10],
            ['id' => 901, 'sub_institute_id' => $t, 'jobrole' => 'Designer', 'department_id' => 11],
            ['id' => 910, 'sub_institute_id' => $o, 'jobrole' => 'Engineer', 'department_id' => 10],
        ]);

        foreach ([[800, $t, 'administrator'], [801, $t, 'reporting_manager'], [803, $t, 'employee'], [810, $o, 'administrator']] as [$profile, $tenant, $key]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'sub_institute_id' => $tenant, 'name' => $key, 'role_key' => $key]);
        }
        foreach ([[self::ADMIN, 800, $t], [self::MANAGER, 801, $t], [self::EMPLOYEE, 803, $t], [self::OTHER_ADMIN, 810, $o]] as [$id, $profile, $tenant]) {
            $this->person($id, null, $tenant, 1, 'Caller');
            DB::table('tbluser')->where('id', $id)->update(['user_profile_id' => $profile, 'user_name' => 'caller' . $id]);
            $this->tokens[$id] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }

        $this->person(101, 900);
        $this->person(102, 900);
        $this->person(103, 901);
        $this->person(104, 900, $t, 0, 'Zed');                // INACTIVE
        DB::table('tbluser')->where('id', 104)->update(['last_name' => 'Zebra']);
        $this->person(105, null);
        DB::table('tbluser')->where('id', 105)->update(['allocated_standards' => '900,901']);
        $this->person(106, 900);
        DB::table('tbluser')->where('id', 106)->update(['terminated_date' => '2026-11-01 00:00:00']);   // TERMINATED
        $this->person(201, 910, $o);
        DB::table('tbluser')->whereIn('id', [101, 102])->update(['reporting_manager_id' => self::MANAGER]);
        DB::table('tbluser')->whereIn('id', [101, 103])->update(['location_id' => 1]);
        DB::table('tbluser')->whereIn('id', [102, 105])->update(['location_id' => 2]);

        // ratings
        $this->rating(101, 3, '2026-07-15 10:00:00');
        $this->rating(101, 4, '2026-10-05 10:00:00');
        $this->rating(101, 2, '2026-10-06 10:00:00', 101);
        $this->rating(102, 5, '2026-10-20 10:00:00', null, 'self');
        $this->rating(103, 1, '2026-12-01 10:00:00');
        $this->rating(105, 3, '2026-12-02 10:00:00', null, 'self_assessment');
        $this->rating(102, 4, '2026-12-04 10:00:00', null, 'lms_quiz');
        $this->rating(103, 0, '2026-12-04 11:00:00');
        $this->rating(101, 2, '2026-12-31 23:59:59');
        $this->rating(101, 5, '2026-06-30 23:59:59');
        $this->rating(102, 3, '2027-01-01 00:00:00');
        // left out
        $this->rating(101, 5, '2026-12-02 12:00:00', 999, 'manual', $t, 1);   // test data
        $this->rating(104, 5, '2026-12-03 10:00:00');                         // inactive
        $this->rating(106, 5, '2026-12-03 10:00:00');                         // terminated
        $this->rating(201, 5, '2026-12-03 10:00:00', 999, 'manual', $o);      // another organisation

        // assessments completed
        $done = fn (int $user, string $jobrole, ?string $at, string $status = 'completed', array $extra = []) => $extra + [
            'sub_institute_id' => $t, 'user_id' => $user, 'jobrole' => $jobrole, 'title' => 'Review of ' . $user, 'status' => $status, 'completed_at' => $at,
        ];
        foreach ([
            $done(101, 'Engineer', '2026-07-20 09:00:00'),
            $done(102, 'Engineer', '2026-10-10 09:00:00'),
            $done(103, 'Designer', '2026-10-30 23:59:59'),
            $done(101, 'Engineer', '2026-12-05 09:00:00'),
            $done(104, 'Engineer', '2026-12-06 09:00:00', 'completed', ['title' => 'Review of Zed Zebra']),
            // left out
            $done(101, 'Engineer', null, 'open'),
            $done(101, 'Engineer', null),
            $done(101, 'Engineer', '2026-06-30 23:59:59'),
            $done(101, 'Engineer', '2027-01-01 00:00:00'),
            $done(101, 'Engineer', '2026-12-01 09:00:00', 'in_progress'),
            $done(101, 'Engineer', '2026-12-01 09:00:00', 'completed', ['deleted_at' => '2026-12-02 00:00:00']),
            $done(201, 'Engineer', '2026-12-02 09:00:00', 'completed', ['sub_institute_id' => $o]),
        ] as $row) {
            DB::table('s_competency_assessments')->insert($row);
        }

        // what falls due
        $due = fn (int $user, string $jobrole, string $status, ?string $date, array $extra = []) => $extra + [
            'sub_institute_id' => $t, 'user_id' => $user, 'jobrole' => $jobrole, 'title' => 'Annual review of ' . $user, 'status' => $status, 'due_date' => $date,
        ];
        foreach ([
            $due(101, 'Engineer', 'open', '2026-12-01'),
            $due(101, 'Engineer', 'open', '2026-12-10'),
            $due(102, 'Engineer', 'in_progress', '2026-12-10'),
            $due(103, 'Designer', 'open', '2027-01-15'),
            $due(101, 'Engineer', 'open', '2027-05-31'),
            // left out
            $due(101, 'Engineer', 'open', '2027-06-01'),
            $due(101, 'Engineer', 'open', '2026-11-30'),
            $due(101, 'Engineer', 'completed', '2026-12-12'),
            $due(101, 'Engineer', 'open', '2026-12-15', ['deleted_at' => '2026-12-02 00:00:00']),
            $due(201, 'Engineer', 'open', '2026-12-10', ['sub_institute_id' => $o]),
        ] as $row) {
            DB::table('s_competency_assessments')->insert($row);
        }

        foreach ([
            ['sub_institute_id' => $t, 'user_id' => 103, 'jobrole' => 'Designer', 'name' => 'Figma Pro', 'status' => 'valid', 'expiry_date' => '2026-12-05'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'name' => 'AWS', 'status' => 'valid', 'expiry_date' => '2027-02-10'],
            ['sub_institute_id' => $t, 'user_id' => 102, 'jobrole' => 'Engineer', 'name' => 'AWS', 'status' => 'expiring', 'expiry_date' => '2027-02-20'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'name' => 'Old', 'status' => 'expired', 'expiry_date' => '2027-02-01'],
            ['sub_institute_id' => $o, 'user_id' => 201, 'jobrole' => 'Engineer', 'name' => 'Other organisation', 'status' => 'valid', 'expiry_date' => '2027-02-10'],
        ] as $row) {
            DB::table('s_competency_certifications')->insert($row);
        }

        foreach ([
            ['sub_institute_id' => $t, 'user_id' => 102, 'jobrole' => 'Engineer', 'title' => 'Plan B', 'status' => 'overdue', 'due_date' => '2026-12-03'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Plan A', 'status' => 'active', 'due_date' => '2027-03-01'],
            ['sub_institute_id' => $t, 'user_id' => 103, 'jobrole' => 'Designer', 'title' => 'Plan C', 'status' => 'active', 'approval_status' => 'approved', 'due_date' => '2027-03-15'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Finished', 'status' => 'completed', 'due_date' => '2027-03-02'],
            ['sub_institute_id' => $o, 'user_id' => 201, 'jobrole' => 'Engineer', 'title' => 'Other organisation', 'status' => 'active', 'due_date' => '2027-03-01'],
        ] as $row) {
            DB::table('s_competency_development_plans')->insert($row);
        }

        $learning = fn (int $user, string $date, array $extra = []) => $extra + [
            'sub_institute_id' => $t, 'user_id' => $user, 'course_id' => 1, 'source' => 'competency', 'status' => 'Not Started', 'approval_status' => 'approved', 'due_date' => $date,
        ];
        foreach ([
            $learning(103, '2026-12-02', ['status' => 'Overdue']),
            $learning(101, '2027-04-12'),
            $learning(102, '2027-04-12', ['status' => 'In Progress']),
            $learning(101, '2027-04-13', ['status' => 'Completed']),
            $learning(101, '2027-04-12', ['sub_institute_id' => null]),
            $learning(201, '2027-04-12', ['sub_institute_id' => $o]),
        ] as $row) {
            DB::table('lms_assignments')->insert($row);
        }

        DB::table('s_competency_assessment_cycles')->insert(['sub_institute_id' => $t, 'name' => 'Q1 review', 'status' => 'active', 'start_date' => '2027-01-05', 'end_date' => '2027-02-05']);
    }

    private function rating(int $user, int $level, string $at, ?int $assessor = 999, string $source = 'manual', int $tenant = self::TENANT, int $testData = 0): void
    {
        DB::table('competency_kasba_rating')->insert([
            'sub_institute_id' => $tenant, 'user_id' => $user, 'rating' => $level, 'assessor_id' => $assessor, 'source' => $source, 'rated_at' => $at, 'is_test_data' => $testData,
        ]);
    }

    /** Make the information_schema shim say exactly what sqlite now holds. */
    private function syncInformationSchema(): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->exec('DELETE FROM information_schema.tables');
        $pdo->exec('DELETE FROM information_schema.columns');
        foreach ($pdo->query("SELECT name FROM main.sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $pdo->exec("INSERT INTO information_schema.tables VALUES ('main', " . $pdo->quote($table) . ')');
            foreach ($pdo->query('PRAGMA main.table_info("' . $table . '")')->fetchAll(\PDO::FETCH_ASSOC) as $column) {
                $pdo->exec("INSERT INTO information_schema.columns VALUES ('main', " . $pdo->quote($table) . ', ' . $pdo->quote($column['name']) . ')');
            }
        }
    }

    // ------------------------------------------------------------------ the ways in

    /** The REAL controller behind the REAL gate, with a real token. */
    private function through(?int $caller, array $query = []): Response
    {
        $request = Request::create('/api/competency/command-center/analytics', 'GET', $query);
        if ($caller !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$caller]);
        }

        return (new RequireSubjectAuthority())->handle($request, fn ($r) => app(CommandCenterController::class)->analytics($r, app(CommandCenterAnalytics::class)), 'record_readers');
    }

    /** @return array<string,mixed> the decoded `data` of a 200 */
    private function ok(?int $caller, array $query = []): array
    {
        $response = $this->through($caller, $query);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame(1, $body['status']);
        $this->assertIsString($body['message']);
        $this->assertSame(['status', 'message', 'data'], array_keys($body));

        return $body['data'];
    }

    /** "2026-10 1/2": month, checked / self, one short line per row. @return list<string> */
    private function ratingLines(array $data): array
    {
        return array_map(fn ($r) => $r['month'] . ' ' . $r['checked'] . '/' . $r['self'], $data['ratings_by_month']);
    }

    /** @return list<string> */
    private function assessmentLines(array $data): array
    {
        return array_map(fn ($r) => $r['month'] . ' ' . $r['completed'], $data['assessments_by_month']);
    }

    /** "1:1 2:2 3:3 4:2 5:2" @return string */
    private function levelLine(array $data): string
    {
        return implode(' ', array_map(fn ($r) => $r['level'] . ':' . $r['count'], $data['levels']));
    }

    /** "2026-12 3/1/1/1": month, assessments / credentials / plans / learning. @return list<string> */
    private function dueLines(array $data): array
    {
        return array_map(fn ($r) => $r['month'] . ' ' . $r['assessments'] . '/' . $r['credentials'] . '/' . $r['plans'] . '/' . $r['learning'], $data['due_by_month']);
    }

    /** @return array<string,mixed> the filters the controller builds when none is asked for */
    private function noFilters(array $extra = []): array
    {
        return $extra + ['department_id' => null, 'jobrole' => null, 'location' => null, 'business_unit' => null, 'job_family' => null, 'location_id' => null, 'scope' => null];
    }

    private const ALL_MONTHS_ZERO_RATINGS = ['2026-07 0/0', '2026-08 0/0', '2026-09 0/0', '2026-10 0/0', '2026-11 0/0', '2026-12 0/0'];

    // ------------------------------------------------------------------ the answer

    public function test_the_whole_answer_for_the_organisation_is_worked_out_by_hand(): void
    {
        $data = $this->ok(self::ADMIN);

        $this->assertSame(['months_back', 'months_ahead', 'ratings_by_month', 'assessments_by_month', 'levels', 'due_by_month'], array_keys($data));
        $this->assertSame(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], $data['months_back']);
        $this->assertSame(['2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05'], $data['months_ahead']);

        // R3 (assessor = the person) and R4 (source self) and R6 (self_assessment) are self; the quiz, the level 0 and the last second of December are checked; the test-data, inactive, terminated and
        // other-organisation ratings are in no number; R10 and R11 fall outside the six months
        $this->assertSame(['2026-07 1/0', '2026-08 0/0', '2026-09 0/0', '2026-10 1/2', '2026-11 0/0', '2026-12 4/1'], $this->ratingLines($data));
        $this->assertSame(['2026-07 1', '2026-08 0', '2026-09 0', '2026-10 2', '2026-11 0', '2026-12 2'], $this->assessmentLines($data));
        // every usable rating on record, all time, levels 1..5 only (R8 is level 0), R10 and R11 included
        $this->assertSame('1:1 2:2 3:3 4:2 5:2', $this->levelLine($data));
        $this->assertSame(['2026-12 3/1/1/1', '2027-01 1/0/0/0', '2027-02 0/2/0/0', '2027-03 0/0/2/0', '2027-04 0/0/0/2', '2027-05 1/0/0/0'], $this->dueLines($data));
    }

    public function test_the_shape_is_six_rows_a_month_and_five_levels_and_an_empty_world_answers_zeros_not_nulls(): void
    {
        foreach (['competency_kasba_rating', 's_competency_assessments', 's_competency_certifications', 's_competency_development_plans', 'lms_assignments', 's_competency_assessment_cycles'] as $table) {
            DB::table($table)->delete();
        }

        $data = $this->ok(self::ADMIN);

        $this->assertSame(self::ALL_MONTHS_ZERO_RATINGS, $this->ratingLines($data));
        $this->assertSame(['2026-07 0', '2026-08 0', '2026-09 0', '2026-10 0', '2026-11 0', '2026-12 0'], $this->assessmentLines($data));
        $this->assertSame('1:0 2:0 3:0 4:0 5:0', $this->levelLine($data));
        $this->assertSame(['2026-12 0/0/0/0', '2027-01 0/0/0/0', '2027-02 0/0/0/0', '2027-03 0/0/0/0', '2027-04 0/0/0/0', '2027-05 0/0/0/0'], $this->dueLines($data));

        foreach (['ratings_by_month', 'assessments_by_month', 'due_by_month'] as $section) {
            $this->assertCount(6, $data[$section]);
            $this->assertSame($section === 'due_by_month' ? $data['months_ahead'] : $data['months_back'], array_column($data[$section], 'month'));
        }
        $this->assertCount(5, $data['levels']);
        $this->assertSame([1, 2, 3, 4, 5], array_column($data['levels'], 'level'));
    }

    public function test_the_months_roll_over_a_year_and_a_month_end_never_overflows(): void
    {
        Carbon::setTestNow('2027-01-31 08:00:00');
        $data = $this->ok(self::ADMIN);
        $this->assertSame(['2026-08', '2026-09', '2026-10', '2026-11', '2026-12', '2027-01'], $data['months_back']);
        $this->assertSame(['2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06'], $data['months_ahead']);
        // the window moved with the clock: R11 (2027-01-01) is now inside the last month and R1 (07-15) is out
        $this->assertSame(['2026-08 0/0', '2026-09 0/0', '2026-10 1/2', '2026-11 0/0', '2026-12 4/1', '2027-01 1/0'], $this->ratingLines($data));
        $this->assertSame(['2027-01 1/0/0/0', '2027-02 0/2/0/0', '2027-03 0/0/2/0', '2027-04 0/0/0/2', '2027-05 1/0/0/0', '2027-06 1/0/0/0'], $this->dueLines($data), 'the 2027-06-01 assessment is now in range');

        Carbon::setTestNow('2026-03-31 08:00:00');
        $data = $this->ok(self::ADMIN);
        $this->assertSame(['2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03'], $data['months_back']);
        $this->assertSame(['2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08'], $data['months_ahead']);
    }

    // ------------------------------------------------------------------ whose rows

    public function test_another_organisations_rows_are_never_counted_and_its_own_answer_holds_only_its_own(): void
    {
        // 600 administers 6102: 201's one rating (L5, 12-03), its one completed assessment (12-02) and its own due rows
        $data = $this->ok(self::OTHER_ADMIN);
        $this->assertSame(['2026-07 0/0', '2026-08 0/0', '2026-09 0/0', '2026-10 0/0', '2026-11 0/0', '2026-12 1/0'], $this->ratingLines($data));
        $this->assertSame('1:0 2:0 3:0 4:0 5:1', $this->levelLine($data));
        $this->assertSame(['2026-07 0', '2026-08 0', '2026-09 0', '2026-10 0', '2026-11 0', '2026-12 1'], $this->assessmentLines($data));
        $this->assertSame(['2026-12 1/0/0/0', '2027-01 0/0/0/0', '2027-02 0/1/0/0', '2027-03 0/0/1/0', '2027-04 0/0/0/1', '2027-05 0/0/0/0'], $this->dueLines($data));

        // and none of it is in 6101's answer (see the hand-worked numbers above: 4/1 in December, level 5 twice, 3 assessments due in December)
        $mine = $this->ok(self::ADMIN);
        $this->assertSame('2026-12 4/1', $this->ratingLines($mine)[5]);
        $this->assertSame('1:1 2:2 3:3 4:2 5:2', $this->levelLine($mine));
    }

    public function test_a_leaver_an_inactive_person_and_test_data_are_not_in_the_rating_numbers(): void
    {
        $data = $this->ok(self::ADMIN);
        // 104 (inactive), 106 (terminated) and the test-data rating each gave a level 5 in December; December's five usable ratings and the two level-5s on record are all there is
        $this->assertSame('2026-12 4/1', $this->ratingLines($data)[5]);
        $this->assertSame(2, $data['levels'][4]['count']);

        // the same people come back the moment they are active again (the rule is the person's state, not a flag on the rating)
        DB::table('tbluser')->where('id', 104)->update(['status' => 1]);
        DB::table('tbluser')->where('id', 106)->update(['terminated_date' => null]);
        $back = $this->ok(self::ADMIN);
        $this->assertSame('2026-12 6/1', $this->ratingLines($back)[5]);
        $this->assertSame(4, $back['levels'][4]['count']);

        // test data stays out whoever it is about
        DB::table('competency_kasba_rating')->where('is_test_data', 1)->update(['is_test_data' => 0]);
        $this->assertSame('2026-12 7/1', $this->ratingLines($this->ok(self::ADMIN))[5]);
        $this->assertSame(5, $this->ok(self::ADMIN)['levels'][4]['count']);
    }

    public function test_scoped_people_is_the_active_employees_of_the_organisation_and_nobody_else(): void
    {
        $service = app(CommandCenterService::class);
        $scope = $service->resolveScope(self::TENANT, self::ADMIN, $this->noFilters());

        $ids = $service->scopedPeople(self::TENANT, $scope)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        $this->assertSame([101, 102, 103, 105, 500, 501, 504], $ids, '104 is inactive, 106 is terminated, 201 belongs to another organisation');
    }

    // ------------------------------------------------------------------ the filters

    public function test_a_center_narrows_the_ratings_and_the_assessments_and_the_due_counts_through_the_person(): void
    {
        $this->app->instance('org.locations.ready', true);   // OrgLocations::ready() reads this key; the test world has no movement-history table

        // North = 101 and 103
        $north = $this->ok(self::ADMIN, ['location_id' => '1']);
        $this->assertSame(['2026-07 1/0', '2026-08 0/0', '2026-09 0/0', '2026-10 1/1', '2026-11 0/0', '2026-12 3/0'], $this->ratingLines($north));
        $this->assertSame('1:1 2:2 3:1 4:1 5:1', $this->levelLine($north));
        $this->assertSame(['2026-07 1', '2026-08 0', '2026-09 0', '2026-10 1', '2026-11 0', '2026-12 1'], $this->assessmentLines($north));
        $this->assertSame(['2026-12 2/1/0/1', '2027-01 1/0/0/0', '2027-02 0/1/0/0', '2027-03 0/0/2/0', '2027-04 0/0/0/1', '2027-05 1/0/0/0'], $this->dueLines($north));

        // South = 102 and 105
        $south = $this->ok(self::ADMIN, ['location_id' => '2']);
        $this->assertSame(['2026-07 0/0', '2026-08 0/0', '2026-09 0/0', '2026-10 0/1', '2026-11 0/0', '2026-12 1/1'], $this->ratingLines($south));
        $this->assertSame('1:0 2:0 3:2 4:1 5:1', $this->levelLine($south));

        // a Center that has nobody (or belongs to another organisation) matches nobody: zeros, not everything
        $nobody = $this->ok(self::ADMIN, ['location_id' => '77']);
        $this->assertSame(self::ALL_MONTHS_ZERO_RATINGS, $this->ratingLines($nobody));
        $this->assertSame('1:0 2:0 3:0 4:0 5:0', $this->levelLine($nobody));

        // a Center that is not a plain integer is ignored, as on the dashboard
        $this->assertSame($this->ratingLines($this->ok(self::ADMIN)), $this->ratingLines($this->ok(self::ADMIN, ['location_id' => 'north'])));
    }

    public function test_my_reports_narrows_to_the_managers_direct_reports_and_composes_with_a_center(): void
    {
        $this->app->instance('org.locations.ready', true);

        // 501 manages 101 and 102
        $team = $this->ok(self::MANAGER, ['scope' => 'my_reports']);
        $this->assertSame(['2026-07 1/0', '2026-08 0/0', '2026-09 0/0', '2026-10 1/2', '2026-11 0/0', '2026-12 2/0'], $this->ratingLines($team));
        $this->assertSame('1:0 2:2 3:2 4:2 5:2', $this->levelLine($team));
        $this->assertSame(['2026-07 1', '2026-08 0', '2026-09 0', '2026-10 1', '2026-11 0', '2026-12 1'], $this->assessmentLines($team));
        $this->assertSame(['2026-12 3/0/1/0', '2027-01 0/0/0/0', '2027-02 0/2/0/0', '2027-03 0/0/1/0', '2027-04 0/0/0/2', '2027-05 1/0/0/0'], $this->dueLines($team));

        // my reports who work in North = 101 alone
        $both = $this->ok(self::MANAGER, ['scope' => 'my_reports', 'location_id' => '1']);
        $this->assertSame(['2026-07 1/0', '2026-08 0/0', '2026-09 0/0', '2026-10 1/1', '2026-11 0/0', '2026-12 1/0'], $this->ratingLines($both));

        // no scope word, or one the server does not know: the whole organisation
        $this->assertSame($this->ratingLines($this->ok(self::ADMIN)), $this->ratingLines($this->ok(self::MANAGER)));
        $this->assertSame($this->ratingLines($this->ok(self::ADMIN)), $this->ratingLines($this->ok(self::MANAGER, ['scope' => 'everyone'])));

        // a reader with no reports gets the honest empty team: zeros
        $none = $this->ok(self::ADMIN, ['scope' => 'my_reports']);
        $this->assertSame(self::ALL_MONTHS_ZERO_RATINGS, $this->ratingLines($none));
        $this->assertSame('1:0 2:0 3:0 4:0 5:0', $this->levelLine($none));
        $this->assertSame(['2026-07 0', '2026-08 0', '2026-09 0', '2026-10 0', '2026-11 0', '2026-12 0'], $this->assessmentLines($none));
    }

    public function test_a_department_or_job_role_filter_narrows_the_ratings_through_the_role_the_person_holds(): void
    {
        // department 10 = Engineer (900): 101, 102 by jobtitle, 105 through allocated_standards; not 103; 104 and 106 are not active
        $engineers = $this->ok(self::ADMIN, ['department_id' => '10']);
        $this->assertSame(['2026-07 1/0', '2026-08 0/0', '2026-09 0/0', '2026-10 1/2', '2026-11 0/0', '2026-12 2/1'], $this->ratingLines($engineers));
        $this->assertSame('1:0 2:2 3:3 4:2 5:2', $this->levelLine($engineers));
        // assessments follow the role NAMES (their `jobrole` column), exactly as the dashboard's tile does: 104's is an Engineer's too
        $this->assertSame(['2026-07 1', '2026-08 0', '2026-09 0', '2026-10 1', '2026-11 0', '2026-12 2'], $this->assessmentLines($engineers));

        // the job role, by name: Designer is 103 alone
        $designers = $this->ok(self::ADMIN, ['jobrole' => 'Designer']);
        $this->assertSame(['2026-07 0/0', '2026-08 0/0', '2026-09 0/0', '2026-10 0/0', '2026-11 0/0', '2026-12 2/0'], $this->ratingLines($designers));
        $this->assertSame('1:1 2:0 3:0 4:0 5:0', $this->levelLine($designers));

        // a filter that matched no role matches nobody: arrays of zeros, never null and never everything
        foreach ([['department_id' => '99'], ['business_unit' => 'Nowhere']] as $filter) {
            $nobody = $this->ok(self::ADMIN, $filter);
            $this->assertSame(self::ALL_MONTHS_ZERO_RATINGS, $this->ratingLines($nobody));
            $this->assertSame('1:0 2:0 3:0 4:0 5:0', $this->levelLine($nobody));
        }
    }

    // ------------------------------------------------------------------ the rules it shares

    public function test_the_self_rating_rule_is_the_dashboards_one_and_the_numbers_agree_with_its_evidence_split(): void
    {
        $service = app(CommandCenterService::class);

        // every switch off: QF29's SQL, byte for byte, no bindings
        $this->assertSame(
            ["source IN ('self', 'self_assessment') OR (assessor_id IS NOT NULL AND assessor_id = user_id)", []],
            $service->selfRatingSql(self::TENANT)
        );

        // the dashboard's own evidence split over the same people (private: read through reflection)
        $evidence = new ReflectionMethod(CommandCenterService::class, 'evidenceQuality');
        $evidence->setAccessible(true);
        $people = $service->scopedPeople(self::TENANT, $service->resolveScope(self::TENANT, self::ADMIN, $this->noFilters()))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $split = $evidence->invoke($service, self::TENANT, $people, null);

        $data = $this->ok(self::ADMIN);
        $self = array_sum(array_column($data['ratings_by_month'], 'self'));
        $checked = array_sum(array_column($data['ratings_by_month'], 'checked'));
        $this->assertSame(3, $self);
        $this->assertSame($split['self_reported'], $self, 'R10 and R11 are outside the six months but are not self-ratings, so the self counts agree');
        $this->assertSame($split['ratings'], $self + $checked + 2, 'the dashboard counts all time: the two ratings outside the six months are the difference');
    }

    public function test_an_engine_switch_changes_the_self_rating_rule_in_the_analytics_exactly_as_it_does_on_the_dashboard(): void
    {
        // a quiz result whose stored assessor is the learner: "self" by QF29's rule, a test (never self) once an engine switch is on
        $this->rating(103, 3, '2026-11-10 10:00:00', 103, 'lms_quiz');

        $off = $this->ok(self::ADMIN);
        $this->assertSame('2026-11 0/1', $this->ratingLines($off)[4]);

        $this->setSwitch(EngineSwitches::SELF_RATING, true);
        $service = app(CommandCenterService::class);
        [$sql, $bindings] = $service->selfRatingSql(self::TENANT);
        $this->assertStringContainsString("LOWER(TRIM(COALESCE(source, '')))", $sql);
        $this->assertSame(['self', 'self_assessment', 'lms_quiz'], $bindings);

        $on = $this->ok(self::ADMIN);
        $this->assertSame('2026-11 1/0', $this->ratingLines($on)[4]);

        // and the dashboard's evidence split, handed the same switches, says the same about the whole
        $evidence = new ReflectionMethod(CommandCenterService::class, 'evidenceQuality');
        $evidence->setAccessible(true);
        $people = $service->scopedPeople(self::TENANT, $service->resolveScope(self::TENANT, self::ADMIN, $this->noFilters()))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $split = $evidence->invoke($service, self::TENANT, $people, app(EngineSwitches::class)->for(self::TENANT));
        $this->assertSame($split['self_reported'], array_sum(array_column($on['ratings_by_month'], 'self')));
        $this->assertSame(3, $split['self_reported']);
    }

    public function test_due_by_month_is_the_calendars_own_counts_summed_for_the_same_range(): void
    {
        $data = $this->ok(self::ADMIN);

        // the range the class asks the calendar for: the first day of this month to the last day of the sixth, about half a year (183 days here), past the controller's 120-day cap
        $events = app(CommandCenterCalendar::class)->events(self::TENANT, self::ADMIN, $this->noFilters(), '2026-12-01', '2027-05-31')['events'];
        $this->assertSame(['2026-12-01', '2027-05-31'], [$events[0]['date'], end($events)['date']], 'the events of the whole range are there, not the first 120 days of it');

        $sum = ['assessment_due' => 0, 'credential_expiry' => 0, 'plan_due' => 0, 'learning_due' => 0];
        $overdue = 0;
        foreach ($events as $event) {
            if (isset($sum[$event['kind']])) {
                $sum[$event['kind']] += $event['count'];
                $overdue += $event['overdue'] ? $event['count'] : 0;
            }
        }
        $this->assertSame(
            [$sum['assessment_due'], $sum['credential_expiry'], $sum['plan_due'], $sum['learning_due']],
            [array_sum(array_column($data['due_by_month'], 'assessments')), array_sum(array_column($data['due_by_month'], 'credentials')), array_sum(array_column($data['due_by_month'], 'plans')), array_sum(array_column($data['due_by_month'], 'learning'))]
        );
        $this->assertSame([5, 3, 3, 3], [$sum['assessment_due'], $sum['credential_expiry'], $sum['plan_due'], $sum['learning_due']]);
        $this->assertSame(4, $overdue, 'the four overdue ones (12-01, 12-05, 12-03, 12-02) are counted in December, not left out');

        // the cycle that starts on 2027-01-05 is in the calendar and is not a "due"
        $this->assertContains('cycle_start', array_column($events, 'kind'));
        $this->assertSame('2027-01 1/0/0/0', $this->dueLines($data)[1]);

        // the controller's 120-day cap is on what a caller may ask the calendar for; the analytics route is not that call
        $this->assertSame(CommandCenterCalendar::MAX_DAYS, 120);
        $this->assertGreaterThan(CommandCenterCalendar::MAX_DAYS, (strtotime('2027-05-31') - strtotime('2026-12-01')) / 86400);
    }

    // ------------------------------------------------------------------ privacy

    public function test_the_answer_holds_months_and_counts_and_nothing_a_person_or_a_title_could_be_in(): void
    {
        foreach ([[], ['scope' => 'my_reports'], ['department_id' => '10'], ['jobrole' => 'Engineer']] as $filter) {
            $response = $this->through(self::ADMIN, $filter);
            $this->assertSame(200, $response->getStatusCode());
            $body = (string) $response->getContent();

            foreach (['Zed', 'Zebra', 'Review of', 'Annual review', 'Plan A', 'Plan B', 'Plan C', 'Figma', 'AWS', 'Caller', 'Person', 'caller5', 'Q1 review'] as $leak) {
                $this->assertStringNotContainsString($leak, $body, 'the analytics must not send "' . $leak . '"');
            }
            foreach (['user_id', 'first_name', 'last_name', 'user_name', 'title', 'name', 'jobrole', 'assessment_id', 'plan_id', 'email', 'assessor'] as $key) {
                $this->assertStringNotContainsString('"' . $key . '"', $body, 'the analytics must not carry a "' . $key . '" key');
            }

            $data = json_decode($body, true)['data'];
            $this->assertSame(['months_back', 'months_ahead', 'ratings_by_month', 'assessments_by_month', 'levels', 'due_by_month'], array_keys($data));
            foreach (['months_back', 'months_ahead'] as $key) {
                foreach ($data[$key] as $month) {
                    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}$/', $month);
                }
            }
            foreach ($data['ratings_by_month'] as $row) {
                $this->assertSame(['month', 'checked', 'self'], array_keys($row));
            }
            foreach ($data['assessments_by_month'] as $row) {
                $this->assertSame(['month', 'completed'], array_keys($row));
            }
            foreach ($data['levels'] as $row) {
                $this->assertSame(['level', 'count'], array_keys($row));
            }
            foreach ($data['due_by_month'] as $row) {
                $this->assertSame(['month', 'assessments', 'credentials', 'plans', 'learning'], array_keys($row));
            }
            foreach (['ratings_by_month', 'assessments_by_month', 'levels', 'due_by_month'] as $section) {
                foreach ($data[$section] as $row) {
                    foreach ($row as $key => $value) {
                        if ($key === 'month') {
                            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}$/', $value);
                        } else {
                            $this->assertIsInt($value);
                            $this->assertGreaterThanOrEqual($key === 'level' ? 1 : 0, $value);
                        }
                    }
                }
            }
        }
    }

    // ------------------------------------------------------------------ a source that is not there, or fails

    public function test_a_missing_table_makes_only_its_own_sections_null_and_the_answer_is_still_200(): void
    {
        $whole = $this->ok(self::ADMIN);

        Schema::drop('s_competency_assessments');
        $this->syncInformationSchema();
        $without = $this->ok(self::ADMIN);
        $this->assertNull($without['assessments_by_month']);
        $this->assertSame($whole['ratings_by_month'], $without['ratings_by_month']);
        $this->assertSame($whole['levels'], $without['levels']);
        // the calendar leaves the assessment kind out by itself, so that column reads 0 and the other three are as they were
        $this->assertSame(['2026-12 0/1/1/1', '2027-01 0/0/0/0', '2027-02 0/2/0/0', '2027-03 0/0/2/0', '2027-04 0/0/0/2', '2027-05 0/0/0/0'], $this->dueLines($without));
        $this->assertSame($whole['months_back'], $without['months_back']);
        $this->assertSame($whole['months_ahead'], $without['months_ahead']);

        Schema::drop('competency_kasba_rating');
        $this->syncInformationSchema();
        $both = $this->ok(self::ADMIN);
        $this->assertNull($both['ratings_by_month']);
        $this->assertNull($both['levels']);
        $this->assertNull($both['assessments_by_month']);
        $this->assertSame($this->dueLines($without), $this->dueLines($both), 'nothing else moved');

        // every source gone: nothing to draw, but still an answer
        foreach (['s_competency_certifications', 's_competency_development_plans', 'lms_assignments', 's_competency_assessment_cycles'] as $table) {
            Schema::drop($table);
        }
        $this->syncInformationSchema();
        $empty = $this->ok(self::ADMIN);
        $this->assertSame(['2026-12 0/0/0/0', '2027-01 0/0/0/0', '2027-02 0/0/0/0', '2027-03 0/0/0/0', '2027-04 0/0/0/0', '2027-05 0/0/0/0'], $this->dueLines($empty));
    }

    public function test_a_section_that_fails_is_logged_and_null_and_the_others_still_answer(): void
    {
        $whole = $this->ok(self::ADMIN);

        // the table "exists" (information_schema says so) but its `source` column is gone: the one query that reads it fails; the levels never read it
        Schema::table('competency_kasba_rating', fn ($t) => $t->dropColumn('source'));
        Log::spy();

        $data = $this->ok(self::ADMIN);

        $this->assertNull($data['ratings_by_month']);
        $this->assertSame($whole['levels'], $data['levels']);
        $this->assertSame($whole['assessments_by_month'], $data['assessments_by_month']);
        $this->assertSame($whole['due_by_month'], $data['due_by_month']);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains((string) $message, 'ratings_by_month'))->once();
    }

    public function test_when_the_shared_scope_cannot_be_read_every_section_that_needs_it_is_null_and_the_answer_is_still_200(): void
    {
        Schema::drop('s_user_jobrole');
        Log::spy();

        // a role filter needs the role library; without it neither the dashboard's scope nor the calendar's can be worked out
        $data = $this->ok(self::ADMIN, ['department_id' => '10']);

        $this->assertSame(['months_back', 'months_ahead', 'ratings_by_month', 'assessments_by_month', 'levels', 'due_by_month'], array_keys($data));
        $this->assertCount(6, $data['months_back']);
        $this->assertCount(6, $data['months_ahead']);
        $this->assertNull($data['ratings_by_month']);
        $this->assertNull($data['assessments_by_month']);
        $this->assertNull($data['levels']);
        $this->assertNull($data['due_by_month']);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains((string) $message, 'due_by_month'))->once();

        // and without a role filter the same missing table changes nothing
        $this->assertNotNull($this->ok(self::ADMIN)['ratings_by_month']);
    }

    // ------------------------------------------------------------------ the gate

    public function test_a_caller_nobody_can_identify_gets_401_and_an_employee_gets_403(): void
    {
        // the controller on its own, with no token: the same `{status:0,message}` 401 as the dashboard
        $response = app(CommandCenterController::class)->analytics(Request::create('/api/competency/command-center/analytics', 'GET'), app(CommandCenterAnalytics::class));
        $this->assertSame(401, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame(0, $body['status']);
        $this->assertIsString($body['message']);
        $this->assertArrayNotHasKey('data', $body);

        // behind the gate: no token is 401, an employee is 403 (the whole organisation's numbers are for the people who read people records)
        $this->assertSame(401, $this->through(null)->getStatusCode());
        $this->assertSame(403, $this->through(self::EMPLOYEE)->getStatusCode());
        $this->assertSame(403, $this->through(self::EMPLOYEE, ['scope' => 'my_reports'])->getStatusCode());
        $this->assertSame(200, $this->through(self::MANAGER)->getStatusCode());
    }

    public function test_the_route_exists_behind_the_same_gate_as_the_dashboard_and_the_frozen_list_holds_it(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/competency/command-center/analytics', 'GET'));

        $this->assertContains('subject:record_readers', $route->gatherMiddleware());
        $this->assertSame(CommandCenterController::class . '@analytics', $route->getActionName());

        $doc = json_decode((string) file_get_contents(base_path('tests/Fixtures/competency-route-gates.json')), true);
        $this->assertSame('subject:record_readers', $doc['routes']['GET api/competency/command-center/analytics'] ?? null, 'the frozen route list holds the new read');
        $this->assertSame($doc['routes']['GET api/competency/command-center'], $doc['routes']['GET api/competency/command-center/analytics'], 'same gate as the dashboard');
    }
}
