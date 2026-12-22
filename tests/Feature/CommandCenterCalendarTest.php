<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CommandCenterController;
use App\Http\Middleware\RequireSubjectAuthority;
use App\Models\auth\tbluserModel;
use App\Services\Competency\CommandCenterCalendar;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * THE DASHBOARD'S CALENDAR FEED (`GET /competency/command-center/calendar?from=&to=`).
 *
 * The REAL controller behind the REAL gate (`subject:record_readers`) with real Sanctum tokens, the REAL service and the REAL calendar class, over one in-memory world worked out by hand.
 *
 * THE WORLD (organisation 6101, today 2026-12-07; the range asked for is 2026-11-01 .. 2026-12-31 unless a test says otherwise)
 *   callers   500 administrator | 501 reporting manager (reports: 101, 102) | 504 employee | 600 administrator of ANOTHER organisation (6102)
 *   people    101, 102 Engineer (900) | 103 Designer (901) | 104 "Zed Zebra", Engineer | 105 no jobtitle, allocated_standards "900,901" (so Engineer)
 *   roles     900 Engineer (department 10) | 901 Designer (department 11)
 *
 *   assessments  due 12-01 (101, open, past)           1 | due 12-10: 101 open, 102 in_progress, 103 open, 104 open ("Review of Zed Zebra") 4
 *                left out: completed, no due date, out of range, soft-deleted, another organisation's
 *   credentials  expiry 12-05: 103 valid, the date has passed 1 (overdue) | 12-20: 101 valid, 102 expiring 2
 *                left out: status expired, revoked, no expiry date, another organisation's
 *   plans        due 12-03: 102 status overdue 1 (overdue) | 12-15: 101 active, 103 active+approved, 104 active ("Development plan for Zed Zebra") 3
 *                left out: completed, on_hold, completed_at set, rejected at approval, another organisation's
 *   learning     due 12-02: 103 'Overdue' 1 (overdue) | 12-12: 101, 102, 104 'Not Started' / 'In Progress' 3 | 12-14: 105 1
 *                left out: 'Completed', completed by an enrolment, source not 'competency', tenant NULL, another tenant, soft-deleted, approval pending
 *   cycles       'Q4 review' 11-15 .. 12-20 | 'Annual calibration' 12-01 .. 12-20 | 'Draft cycle' (no status) starts 12-28
 *                left out: closed, soft-deleted, another organisation's
 */
class CommandCenterCalendarTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const ADMIN = 500;

    private const MANAGER = 501;

    private const EMPLOYEE = 504;

    private const OTHER_ADMIN = 600;

    private const FROM = '2026-11-01';

    private const TO = '2026-12-31';

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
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
            $t->string('industries')->nullable();   // the "business unit" the old filter still accepts
        });

        // only the columns the calendar reads (plus the free-text ones it must never send: title, name)
        Schema::create('s_competency_assessments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->nullable();
            $t->date('due_date')->nullable();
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

        // The service asks information_schema whether a table (and a column) exists; sqlite has none, so a shim database is attached and filled from sqlite's own catalogue
        // (syncInformationSchema), which a test can re-run after dropping a table to make it "missing on this server".
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATABASE', static fn () => 'main', 0);
        $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $pdo->exec('CREATE TABLE information_schema.tables (table_schema TEXT, table_name TEXT)');
        $pdo->exec('CREATE TABLE information_schema.columns (table_schema TEXT, table_name TEXT, column_name TEXT)');

        $this->theWorld();
        $this->syncInformationSchema();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ the world

    private function theWorld(): void
    {
        DB::table('s_user_jobrole')->insert([
            ['id' => 900, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Engineer', 'department_id' => 10],
            ['id' => 901, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Designer', 'department_id' => 11],
            ['id' => 910, 'sub_institute_id' => self::OTHER_TENANT, 'jobrole' => 'Engineer', 'department_id' => 10],
        ]);

        foreach ([[800, self::TENANT, 'administrator'], [801, self::TENANT, 'reporting_manager'], [803, self::TENANT, 'employee'], [810, self::OTHER_TENANT, 'administrator']] as [$profile, $tenant, $key]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'sub_institute_id' => $tenant, 'name' => $key, 'role_key' => $key]);
        }
        foreach ([[self::ADMIN, 800, self::TENANT], [self::MANAGER, 801, self::TENANT], [self::EMPLOYEE, 803, self::TENANT], [self::OTHER_ADMIN, 810, self::OTHER_TENANT]] as [$id, $profile, $tenant]) {
            $this->person($id, null, $tenant, 1, 'Caller');
            DB::table('tbluser')->where('id', $id)->update(['user_profile_id' => $profile, 'user_name' => 'caller' . $id]);
            $this->tokens[$id] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }

        $this->person(101, 900);
        $this->person(102, 900);
        $this->person(103, 901);
        $this->person(104, 900);
        DB::table('tbluser')->where('id', 104)->update(['first_name' => 'Zed', 'last_name' => 'Zebra']);
        $this->person(105, null);
        DB::table('tbluser')->where('id', 105)->update(['allocated_standards' => '900,901']);
        DB::table('tbluser')->whereIn('id', [101, 102])->update(['reporting_manager_id' => self::MANAGER]);
        $this->person(201, 910, self::OTHER_TENANT);

        $t = self::TENANT;
        $o = self::OTHER_TENANT;
        $gone = '2026-11-20 00:00:00';

        // one insert per row: the rows below do not all name the same columns (a multi-row insert needs them to)
        $each = function (string $table, array $rows): void {
            foreach ($rows as $row) {
                DB::table($table)->insert($row);
            }
        };

        $each('s_competency_assessments', [
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Annual review', 'status' => 'open', 'due_date' => '2026-12-01'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Annual review', 'status' => 'open', 'due_date' => '2026-12-10'],
            ['sub_institute_id' => $t, 'user_id' => 102, 'jobrole' => 'Engineer', 'title' => 'Midyear review', 'status' => 'in_progress', 'due_date' => '2026-12-10'],
            ['sub_institute_id' => $t, 'user_id' => 103, 'jobrole' => 'Designer', 'title' => 'Design review', 'status' => 'open', 'due_date' => '2026-12-10'],
            ['sub_institute_id' => $t, 'user_id' => 104, 'jobrole' => 'Engineer', 'title' => 'Review of Zed Zebra', 'status' => 'open', 'due_date' => '2026-12-10'],
            // left out
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Done', 'status' => 'completed', 'due_date' => '2026-12-12'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'No date', 'status' => 'open', 'due_date' => null],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Far away', 'status' => 'open', 'due_date' => '2027-02-01'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Deleted', 'status' => 'open', 'due_date' => '2026-12-15', 'deleted_at' => $gone],
            ['sub_institute_id' => $o, 'user_id' => 201, 'jobrole' => 'Engineer', 'title' => 'Other organisation', 'status' => 'open', 'due_date' => '2026-12-10'],
        ]);

        $each('s_competency_certifications', [
            ['sub_institute_id' => $t, 'user_id' => 103, 'jobrole' => 'Designer', 'name' => 'Figma Pro', 'status' => 'valid', 'expiry_date' => '2026-12-05'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'name' => 'AWS', 'status' => 'valid', 'expiry_date' => '2026-12-20'],
            ['sub_institute_id' => $t, 'user_id' => 102, 'jobrole' => 'Engineer', 'name' => 'AWS', 'status' => 'expiring', 'expiry_date' => '2026-12-20'],
            // left out
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'name' => 'Old', 'status' => 'expired', 'expiry_date' => '2026-12-01'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'name' => 'Revoked', 'status' => 'revoked', 'expiry_date' => '2026-12-22'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'name' => 'Never expires', 'status' => 'valid', 'expiry_date' => null],
            ['sub_institute_id' => $o, 'user_id' => 201, 'jobrole' => 'Engineer', 'name' => 'Other organisation', 'status' => 'valid', 'expiry_date' => '2026-12-20'],
        ]);

        $each('s_competency_development_plans', [
            ['sub_institute_id' => $t, 'user_id' => 102, 'jobrole' => 'Engineer', 'title' => 'Plan B', 'status' => 'overdue', 'due_date' => '2026-12-03'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Plan A', 'status' => 'active', 'due_date' => '2026-12-15'],
            ['sub_institute_id' => $t, 'user_id' => 103, 'jobrole' => 'Designer', 'title' => 'Plan C', 'status' => 'active', 'approval_status' => 'approved', 'due_date' => '2026-12-15'],
            ['sub_institute_id' => $t, 'user_id' => 104, 'jobrole' => 'Engineer', 'title' => 'Development plan for Zed Zebra', 'status' => 'active', 'due_date' => '2026-12-15'],
            // left out
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Finished', 'status' => 'completed', 'due_date' => '2026-12-15'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Paused', 'status' => 'on_hold', 'due_date' => '2026-12-15'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Done late', 'status' => 'active', 'due_date' => '2026-12-15', 'completed_at' => '2026-12-06 09:00:00'],
            ['sub_institute_id' => $t, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Rejected', 'status' => 'active', 'approval_status' => 'rejected', 'due_date' => '2026-12-15'],
            ['sub_institute_id' => $o, 'user_id' => 201, 'jobrole' => 'Engineer', 'title' => 'Other organisation', 'status' => 'active', 'due_date' => '2026-12-15'],
        ]);

        $each('s_competency_assessment_cycles', [
            ['sub_institute_id' => $t, 'name' => 'Q4 review', 'status' => 'active', 'start_date' => '2026-11-15', 'end_date' => '2026-12-20'],
            ['sub_institute_id' => $t, 'name' => 'Annual calibration', 'status' => 'active', 'start_date' => '2026-12-01', 'end_date' => '2026-12-20'],
            ['sub_institute_id' => $t, 'name' => 'Draft cycle', 'status' => null, 'start_date' => '2026-12-28', 'end_date' => '2027-01-15'],
            // left out
            ['sub_institute_id' => $t, 'name' => 'Old cycle', 'status' => 'closed', 'start_date' => '2026-11-10', 'end_date' => '2026-11-30'],
            ['sub_institute_id' => $t, 'name' => 'Deleted cycle', 'status' => 'active', 'start_date' => '2026-11-25', 'end_date' => '2026-11-26', 'deleted_at' => $gone],
            ['sub_institute_id' => $o, 'name' => 'Other organisation cycle', 'status' => 'active', 'start_date' => '2026-11-20', 'end_date' => '2026-12-25'],
        ]);

        $learning = fn (int $user, string $due, array $extra = []) => $extra + [
            'sub_institute_id' => $t, 'user_id' => $user, 'course_id' => 1, 'source' => 'competency', 'status' => 'Not Started', 'approval_status' => 'approved', 'due_date' => $due,
        ];
        $each('lms_assignments', [
            $learning(103, '2026-12-02', ['status' => 'Overdue']),
            $learning(101, '2026-12-12'),
            $learning(102, '2026-12-12', ['status' => 'In Progress']),
            $learning(104, '2026-12-12'),
            $learning(105, '2026-12-14'),
            // left out
            $learning(101, '2026-12-12', ['status' => 'Completed']),
            $learning(101, '2026-12-12', ['source' => null]),
            $learning(101, '2026-12-12', ['source' => 'manual']),
            $learning(101, '2026-12-12', ['sub_institute_id' => null]),
            $learning(201, '2026-12-12', ['sub_institute_id' => $o]),
            $learning(101, '2026-12-12', ['deleted_at' => $gone]),
            $learning(101, '2026-12-12', ['approval_status' => 'pending']),
            $learning(101, '2026-12-13', ['course_id' => 7]),
        ]);
        // the assignment above (course 7) still reads 'Not Started', but the person finished the course: the module's one "not completed" rule leaves it out
        DB::table('lms_course_enroll')->insert(['sub_institute_id' => $t, 'user_id' => 101, 'course_id' => 7, 'status' => 'completed']);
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
        $request = Request::create('/api/competency/command-center/calendar', 'GET', $query);
        if ($caller !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$caller]);
        }

        return (new RequireSubjectAuthority())->handle($request, fn ($r) => app(CommandCenterController::class)->calendar($r, app(CommandCenterCalendar::class)), 'record_readers');
    }

    /** @return array<string,mixed> the decoded body of a 200 */
    private function ok(?int $caller, array $query = []): array
    {
        $response = $this->through($caller, $query + ['from' => self::FROM, 'to' => self::TO]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame(1, $body['status']);
        $this->assertSame('', $body['message']);

        return $body['data'];
    }

    /** "2026-12-10 assessment_due 4 overdue=0": one short line per event, for comparing a whole answer at once. @return list<string> */
    private function lines(array $data): array
    {
        return array_map(fn ($e) => $e['date'] . ' ' . $e['kind'] . ' ' . $e['count'] . ' overdue=' . (int) $e['overdue'], $data['events']);
    }

    /** The kinds present, each once, in alphabetical order. @return list<string> */
    private function kinds(array $data): array
    {
        $kinds = array_values(array_unique(array_column($data['events'], 'kind')));
        sort($kinds);

        return $kinds;
    }

    // ------------------------------------------------------------------ the answer

    public function test_each_of_the_six_kinds_appears_with_its_count_label_and_overdue_flag_and_the_whole_answer_is_ordered(): void
    {
        $data = $this->ok(self::ADMIN);

        $this->assertSame(self::FROM, $data['from']);
        $this->assertSame(self::TO, $data['to']);
        $this->assertSame(['from', 'to', 'events'], array_keys($data));

        $e = fn (string $date, string $kind, int $count, string $label, bool $overdue) => compact('date', 'kind', 'count', 'label', 'overdue');
        $this->assertSame([
            $e('2026-11-15', 'cycle_start', 1, 'Q4 review starts', false),
            $e('2026-12-01', 'assessment_due', 1, '1 assessment due', true),
            $e('2026-12-01', 'cycle_start', 1, 'Annual calibration starts', false),
            $e('2026-12-02', 'learning_due', 1, '1 learning assignment due', true),
            $e('2026-12-03', 'plan_due', 1, '1 plan due', true),
            $e('2026-12-05', 'credential_expiry', 1, '1 credential expires', true),
            $e('2026-12-10', 'assessment_due', 4, '4 assessments due', false),
            $e('2026-12-12', 'learning_due', 3, '3 learning assignments due', false),
            $e('2026-12-14', 'learning_due', 1, '1 learning assignment due', false),
            $e('2026-12-15', 'plan_due', 3, '3 plans due', false),
            $e('2026-12-20', 'credential_expiry', 2, '2 credentials expire', false),
            $e('2026-12-20', 'cycle_end', 2, '2 assessment cycles end', false),
            $e('2026-12-28', 'cycle_start', 1, 'Draft cycle starts', false),
        ], $data['events']);

        // exactly these six strings, and all six are there
        $this->assertSame(['assessment_due', 'credential_expiry', 'cycle_end', 'cycle_start', 'learning_due', 'plan_due'], CommandCenterCalendar::KINDS);
        $this->assertEqualsCanonicalizing(CommandCenterCalendar::KINDS, $this->kinds($data));
    }

    public function test_today_is_not_overdue_and_yesterday_is(): void
    {
        DB::table('s_competency_assessments')->insert([
            ['sub_institute_id' => self::TENANT, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'T', 'status' => 'open', 'due_date' => '2026-12-07'],
            ['sub_institute_id' => self::TENANT, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Y', 'status' => 'open', 'due_date' => '2026-12-06'],
        ]);

        $data = $this->ok(self::ADMIN, ['from' => '2026-12-06', 'to' => '2026-12-07']);

        $this->assertSame(['2026-12-06 assessment_due 1 overdue=1', '2026-12-07 assessment_due 1 overdue=0'], $this->lines($data));
        $this->assertSame('1 assessment due', $data['events'][0]['label']);
    }

    public function test_another_organisations_rows_never_appear_and_its_own_calendar_holds_only_its_own(): void
    {
        // 600 administers organisation 6102: its own cycle, assessment, assignment, plan and credential (all 201's), nothing of 6101's
        $data = $this->ok(self::OTHER_ADMIN);
        $this->assertSame(['2026-11-20 cycle_start 1 overdue=0', '2026-12-10 assessment_due 1 overdue=0', '2026-12-12 learning_due 1 overdue=0', '2026-12-15 plan_due 1 overdue=0', '2026-12-20 credential_expiry 1 overdue=0', '2026-12-25 cycle_end 1 overdue=0'], $this->lines($data));
        $this->assertSame('Other organisation cycle starts', $data['events'][0]['label']);

        // and the other direction: none of 6102's rows (or the tenant-NULL / other-tenant learning rows) is in 6101's answer
        $labels = implode('|', array_column($this->ok(self::ADMIN)['events'], 'label'));
        $this->assertStringNotContainsString('Other organisation', $labels);
        $this->assertContains('2026-12-12 learning_due 3 overdue=0', $this->lines($this->ok(self::ADMIN)), 'the 6102 and tenant-NULL assignments are not in the three');
    }

    public function test_scope_my_reports_narrows_the_people_kinds_to_the_managers_reports_and_leaves_the_institutes_cycles(): void
    {
        $data = $this->ok(self::MANAGER, ['scope' => 'my_reports']);

        $this->assertSame([
            '2026-11-15 cycle_start 1 overdue=0',
            '2026-12-01 assessment_due 1 overdue=1',     // 101's
            '2026-12-01 cycle_start 1 overdue=0',
            '2026-12-03 plan_due 1 overdue=1',           // 102's
            '2026-12-10 assessment_due 2 overdue=0',     // 101 and 102, not 103 or 104
            '2026-12-12 learning_due 2 overdue=0',       // 101 and 102, not 104
            '2026-12-15 plan_due 1 overdue=0',           // 101's, not 103's or 104's
            '2026-12-20 credential_expiry 2 overdue=0',  // 101 and 102
            '2026-12-20 cycle_end 2 overdue=0',
            '2026-12-28 cycle_start 1 overdue=0',
        ], $this->lines($data));

        // no scope word, or one the server does not know: the whole organisation, as the dashboard does
        $this->assertSame($this->lines($this->ok(self::ADMIN)), $this->lines($this->ok(self::MANAGER)));
        $this->assertSame($this->lines($this->ok(self::ADMIN)), $this->lines($this->ok(self::MANAGER, ['scope' => 'everyone'])));

        // a reader with no reports gets the honest empty answer for people - only the institute's cycles remain
        $none = $this->ok(self::ADMIN, ['scope' => 'my_reports']);
        $this->assertSame(['cycle_end', 'cycle_start'], $this->kinds($none));
    }

    public function test_a_department_or_job_role_filter_narrows_every_people_kind_including_learning_through_the_person(): void
    {
        // department 10 = Engineer (900): assessments by their jobrole, learning by the role the person holds (101, 102, 104 by jobtitle; 105 by allocated_standards)
        $engineering = $this->ok(self::ADMIN, ['department_id' => '10']);
        $this->assertSame([
            '2026-11-15 cycle_start 1 overdue=0',
            '2026-12-01 assessment_due 1 overdue=1',
            '2026-12-01 cycle_start 1 overdue=0',
            '2026-12-03 plan_due 1 overdue=1',
            '2026-12-10 assessment_due 3 overdue=0',    // not 103's design review
            '2026-12-12 learning_due 3 overdue=0',
            '2026-12-14 learning_due 1 overdue=0',      // 105 holds Engineer through allocated_standards
            '2026-12-15 plan_due 2 overdue=0',          // not 103's
            '2026-12-20 credential_expiry 2 overdue=0',
            '2026-12-20 cycle_end 2 overdue=0',
            '2026-12-28 cycle_start 1 overdue=0',
        ], $this->lines($engineering));

        // the job role filter, by name: Designer is 103 alone (and the institute's cycles)
        $designers = $this->ok(self::ADMIN, ['jobrole' => 'Designer']);
        $this->assertSame([
            '2026-11-15 cycle_start 1 overdue=0',
            '2026-12-01 cycle_start 1 overdue=0',
            '2026-12-02 learning_due 1 overdue=1',
            '2026-12-05 credential_expiry 1 overdue=1',
            '2026-12-10 assessment_due 1 overdue=0',
            '2026-12-15 plan_due 1 overdue=0',
            '2026-12-20 cycle_end 2 overdue=0',
            '2026-12-28 cycle_start 1 overdue=0',
        ], $this->lines($designers));

        // `business_unit` is still accepted (a role-library column: nothing here has one set, so it matches no role and so nobody)
        $none = $this->ok(self::ADMIN, ['business_unit' => 'Nowhere']);
        $this->assertSame(['cycle_end', 'cycle_start'], $this->kinds($none));

        // a department that matches no role matches nobody (an empty scope is "nothing", not "everything")
        $this->assertSame(['cycle_end', 'cycle_start'], $this->kinds($this->ok(self::ADMIN, ['department_id' => '99'])));
    }

    // ------------------------------------------------------------------ privacy

    public function test_the_answer_never_carries_a_name_an_id_or_the_title_of_anything(): void
    {
        $response = $this->through(self::ADMIN, ['from' => self::FROM, 'to' => self::TO]);
        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getContent();

        // the assessment "Review of Zed Zebra" and the plan "Development plan for Zed Zebra" belong to Zed Zebra (104), whose assignment is due on the 12th too: all three are COUNTED...
        $data = json_decode($body, true)['data'];
        $this->assertContains('2026-12-10 assessment_due 4 overdue=0', $this->lines($data));
        $this->assertContains('2026-12-15 plan_due 3 overdue=0', $this->lines($data));
        $this->assertContains('2026-12-12 learning_due 3 overdue=0', $this->lines($data));

        // ...and nothing of them is SAID
        foreach (['Zed', 'Zebra', 'Review of', 'Annual review', 'Midyear', 'Design review', 'Plan A', 'Plan B', 'Plan C', 'Development plan for', 'Figma', 'AWS', 'Caller', 'Person', 'caller5'] as $leak) {
            $this->assertStringNotContainsString($leak, $body, 'the calendar must not send "' . $leak . '"');
        }
        foreach (['user_id', 'first_name', 'last_name', 'user_name', 'title', 'jobrole', 'assessment_id', 'plan_id', 'email'] as $key) {
            $this->assertStringNotContainsString('"' . $key . '"', $body, 'the calendar must not carry a "' . $key . '" key');
        }

        // the shape is exactly five keys per event, and the words are counts plus the cycles' own names
        $cycleNames = ['Q4 review', 'Annual calibration', 'Draft cycle'];
        foreach ($data['events'] as $event) {
            $this->assertSame(['date', 'kind', 'count', 'label', 'overdue'], array_keys($event));
            if (in_array($event['kind'], ['cycle_start', 'cycle_end'], true)) {
                $this->assertMatchesRegularExpression('/^(' . implode('|', $cycleNames) . ') (starts|ends)$|^\d+ assessment cycles (start|end)$/', $event['label']);
            } else {
                $this->assertMatchesRegularExpression('/^\d+ (assessments? due|credentials? expires?|plans? due|learning assignments? due)$/', $event['label']);
            }
        }

        // the same through the filters and the team view
        foreach ([['scope' => 'my_reports'], ['department_id' => '10'], ['jobrole' => 'Engineer']] as $filter) {
            $this->assertStringNotContainsString('Zebra', (string) $this->through(self::ADMIN, $filter + ['from' => self::FROM, 'to' => self::TO])->getContent());
        }
    }

    public function test_dates_are_iso_year_month_day_never_a_display_format(): void
    {
        $data = $this->ok(self::ADMIN);

        $this->assertNotEmpty($data['events']);
        foreach ($data['events'] as $event) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $event['date']);
            $this->assertNotFalse(\DateTime::createFromFormat('Y-m-d', $event['date']));
            $this->assertIsInt($event['count']);
            $this->assertIsBool($event['overdue']);
            $this->assertIsString($event['kind']);
            $this->assertIsString($event['label']);
        }
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $data['from']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $data['to']);
    }

    public function test_a_zero_date_or_a_timestamp_in_a_date_column_is_not_an_event_and_does_not_break_the_answer(): void
    {
        DB::table('s_competency_assessments')->insert([
            ['sub_institute_id' => self::TENANT, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Zero', 'status' => 'open', 'due_date' => '0000-00-00'],
            ['sub_institute_id' => self::TENANT, 'user_id' => 101, 'jobrole' => 'Engineer', 'title' => 'Junk', 'status' => 'open', 'due_date' => 'tomorrow'],
        ]);

        $data = $this->ok(self::ADMIN);

        $this->assertNotContains('0000-00-00', array_column($data['events'], 'date'));
        $this->assertSame(1, count(array_filter($data['events'], fn ($e) => $e['kind'] === 'assessment_due' && $e['date'] === '2026-12-10')));
        $this->assertSame(13, count($data['events']), 'the thirteen events of the world, no more');
    }

    // ------------------------------------------------------------------ a source that is not there, or fails

    public function test_a_missing_optional_table_omits_only_its_kind_and_the_answer_is_still_200(): void
    {
        $whole = $this->ok(self::ADMIN);
        $this->assertContains('learning_due', $this->kinds($whole));

        Schema::drop('lms_assignments');
        $this->syncInformationSchema();

        $without = $this->ok(self::ADMIN);

        $this->assertNotContains('learning_due', $this->kinds($without));
        $this->assertEqualsCanonicalizing(['assessment_due', 'credential_expiry', 'cycle_end', 'cycle_start', 'plan_due'], $this->kinds($without));
        // nothing else moved: it is the full answer minus the learning rows
        $this->assertSame(
            array_values(array_filter($this->lines($whole), fn ($l) => ! str_contains($l, 'learning_due'))),
            $this->lines($without)
        );

        // and the same for each of the others, one at a time
        foreach (['s_competency_assessments' => 'assessment_due', 's_competency_certifications' => 'credential_expiry', 's_competency_development_plans' => 'plan_due'] as $table => $kind) {
            Schema::drop($table);
            $this->syncInformationSchema();
            $this->assertNotContains($kind, $this->kinds($this->ok(self::ADMIN)), $table . ' is gone, so is ' . $kind);
        }
        Schema::drop('s_competency_assessment_cycles');
        $this->syncInformationSchema();
        $this->assertSame([], $this->ok(self::ADMIN)['events'], 'with every source gone the answer is empty, not an error');
    }

    public function test_a_source_that_fails_is_logged_and_omitted_and_the_others_still_answer(): void
    {
        // the table "exists" (information_schema says so) but its date column is gone: the one query fails
        Schema::table('s_competency_certifications', fn ($t) => $t->dropColumn('expiry_date'));
        $this->syncInformationSchema();
        // the shim now says the column is missing too, but credentials only ask about the TABLE: the SELECT is what fails
        Log::spy();

        $data = $this->ok(self::ADMIN);

        $this->assertNotContains('credential_expiry', $this->kinds($data));
        $this->assertEqualsCanonicalizing(['assessment_due', 'cycle_end', 'cycle_start', 'learning_due', 'plan_due'], $this->kinds($data));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains((string) $message, 'credential_expiry'))->once();
    }

    // ------------------------------------------------------------------ the range, the gate

    public function test_a_missing_invalid_or_too_wide_range_is_a_422_with_the_usual_body(): void
    {
        $bad = [
            'no range at all'       => [],
            'no to'                 => ['from' => '2026-12-01'],
            'no from'               => ['to' => '2026-12-31'],
            'not a date'            => ['from' => 'soon', 'to' => '2026-12-31'],
            'a display format'      => ['from' => '01 Dec 2026', 'to' => '31 Dec 2026'],
            'a day that is not one' => ['from' => '2026-02-30', 'to' => '2026-03-05'],
            'a timestamp'           => ['from' => '2026-12-01 10:00:00', 'to' => '2026-12-31'],
            'an array'              => ['from' => ['2026-12-01'], 'to' => '2026-12-31'],
            'from after to'         => ['from' => '2026-12-31', 'to' => '2026-12-01'],
            '121 days'              => ['from' => '2026-01-01', 'to' => '2026-05-02'],
            'a year'                => ['from' => '2026-01-01', 'to' => '2026-12-31'],
        ];

        foreach ($bad as $why => $query) {
            $response = $this->through(self::ADMIN, $query);
            $this->assertSame(422, $response->getStatusCode(), $why);
            $body = json_decode((string) $response->getContent(), true);
            $this->assertSame(0, $body['status'], $why);
            $this->assertIsString($body['message'], $why);
            $this->assertNotSame('', $body['message'], $why);
            $this->assertArrayHasKey('errors', $body, $why);
            $this->assertNotEmpty($body['errors'], $why);
            $this->assertArrayNotHasKey('data', $body, $why . ': nothing is read');
        }

        // the edges that are allowed: one day, and exactly 120 days apart
        $this->assertSame(200, $this->through(self::ADMIN, ['from' => '2026-12-10', 'to' => '2026-12-10'])->getStatusCode());
        $this->assertSame(200, $this->through(self::ADMIN, ['from' => '2026-01-01', 'to' => '2026-05-01'])->getStatusCode(), '2026-01-01 + 120 days is 2026-05-01');
        $this->assertSame(['2026-12-10 assessment_due 4 overdue=0'], $this->lines($this->ok(self::ADMIN, ['from' => '2026-12-10', 'to' => '2026-12-10'])), 'a one-day range holds that day only');
    }

    public function test_a_caller_nobody_can_identify_gets_401_from_the_controller_and_from_the_gate(): void
    {
        // the controller on its own, with no token: the same `{status:0,message}` 401 as the dashboard
        $request = Request::create('/api/competency/command-center/calendar', 'GET', ['from' => self::FROM, 'to' => self::TO]);
        $response = app(CommandCenterController::class)->calendar($request, app(CommandCenterCalendar::class));
        $this->assertSame(401, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame(0, $body['status']);
        $this->assertIsString($body['message']);
        $this->assertArrayNotHasKey('data', $body);

        // a bad range does not matter to someone who is not signed in: they are refused first, and told nothing about the range
        $nobody = app(CommandCenterController::class)->calendar(Request::create('/x', 'GET'), app(CommandCenterCalendar::class));
        $this->assertSame(401, $nobody->getStatusCode());

        // behind the gate: no token is 401, an employee is 403 (a view of the whole organisation's dates is for the people who read people records)
        $this->assertSame(401, $this->through(null, ['from' => self::FROM, 'to' => self::TO])->getStatusCode());
        $this->assertSame(403, $this->through(self::EMPLOYEE, ['from' => self::FROM, 'to' => self::TO])->getStatusCode());
    }

    public function test_the_route_exists_behind_the_same_gate_as_the_dashboard(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/competency/command-center/calendar', 'GET'));

        $this->assertContains('subject:record_readers', $route->gatherMiddleware());
        $this->assertSame(CommandCenterController::class . '@calendar', $route->getActionName());

        $doc = json_decode((string) file_get_contents(base_path('tests/Fixtures/competency-route-gates.json')), true);
        $this->assertSame('subject:record_readers', $doc['routes']['GET api/competency/command-center/calendar'] ?? null, 'the frozen route list holds the new read');
        $this->assertSame($doc['routes']['GET api/competency/command-center'], $doc['routes']['GET api/competency/command-center/calendar'], 'same gate as the dashboard');
    }
}
