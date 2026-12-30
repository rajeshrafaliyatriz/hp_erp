<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CourselessTopController;
use App\Http\Middleware\RequireSubjectAuthority;
use App\Models\auth\tbluserModel;
use App\Services\Competency\CommandCenterService;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * "COMPETENCIES WITHOUT A COURSE": the Dashboard's ranked list of what people are below target on and no working course covers, with its own read.
 *
 * THE WORLD (organisation 6101; every rating is an assessor's, one KASBA item per competency, so a person's level IS their rating)
 *
 *   roles       900 Engineer (people 101-104)   901 Analyst (105)   902 deleted   |   106 has no role, 107 is disabled (rated low everywhere: never counted)
 *   courses     10 live (6101)   11 deleted (6101)   12 live but ORGANISATION 6102's       45 does not exist
 *   links       C3 -> 10 (a working course)   C4 -> 45 (course gone)   C5 -> 11 (course deleted)   C6 -> 12 (another organisation's course)
 *
 *   competency                         needs (role)           mandatory   rated by 101 102 103 104 105   people below  worst gap  course
 *   C1  Secure Software Engineering    3 (900) and 3 (901)    yes         1   2   4   1   2             4 (101 102 104 105)  2.0   none
 *   C2  Negotiation                    2 (900)                no          1   2   1   -   -             2 (101 103)           1.0   none
 *   C3  Data privacy                   3 (900)                yes         1                              1                     2.0   WORKING
 *   C4  Risk awareness                 3 (900)                no          1   1   2                      3 (101 102 103)       2.0   gone
 *   C5  Cloud basics                   2 (900)                yes         1   1   1                      3 (101 102 103)       1.0   deleted
 *   C6  Writing                        2 (900)                yes         1                              1                     1.0   another organisation's
 *   C7  Planning                       2 (900)                yes         nobody is rated                0                     -     none
 *   C8  alpha skill / C9  Beta skill   3 (900)                no          1                              1 each                2.0   none
 *   C10 Zeta skill                     2 (900)                no          1                              1                     1.0   none
 *   C11 Library only (no role needs it, no link)   C12 deleted competency
 *
 * Ranked by hand: people below (most first), a mandatory requirement before an optional one, the biggest shortfall, the name.
 *   4: C1.   3: C5 (mandatory) before C4 (optional, though its shortfall is bigger).   2: C2.   1: C6 (mandatory), then C8 and C9 (shortfall 2.0, "alpha" before "Beta": names are compared without regard to case, which a plain byte comparison gets the other way round), then C10 (1.0).
 *   => C1, C5, C4, C2, C6, C8, C9, C10   (C3 is left out: it has a working course; C7: nobody is below)
 * Without a working course: C1 C2 C4 C5 C6 C7 C8 C9 C10 C11 = 10 (C3 has one, C12 is deleted). With a gap among them: 8.
 */
class CourselessTopTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const ADMIN = 500;

    private const MANAGER = 501;

    private const HR = 503;

    private const EMPLOYEE = 504;

    private const OTHER_ADMIN = 600;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();

        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->string('user_name')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::table('competency', fn ($t) => $t->dateTime('deleted_at')->nullable());
        Schema::create('sub_std_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('display_name')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('course_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('competency_id');
            $t->unique(['course_id', 'competency_id']);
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
        DB::table('school_setup')->insert([['id' => self::TENANT], ['id' => self::OTHER_TENANT]]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });

        $this->theWorld();
    }

    protected function tearDown(): void
    {
        RoleKey::flushCache();
        parent::tearDown();
    }

    private function theWorld(): void
    {
        foreach ([900 => 'Engineer', 901 => 'Analyst'] as $id => $name) {
            $this->role($id, $name);
        }
        DB::table('s_user_jobrole')->insert(['id' => 902, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Retired role', 'deleted_at' => '2026-11-01 00:00:00']);

        $names = [
            1 => 'Secure Software Engineering', 2 => 'Negotiation', 3 => 'Data privacy', 4 => 'Risk awareness', 5 => 'Cloud basics', 6 => 'Writing', 7 => 'Planning',
            8 => 'alpha skill', 9 => 'Beta skill', 10 => 'Zeta skill', 11 => 'Library only', 12 => 'Retired competency',
        ];
        $item = [];
        foreach ($names as $id => $name) {
            [$item[$id]] = $this->competency($id, $name, [1]);
        }
        DB::table('competency')->where('id', 12)->update(['deleted_at' => '2026-11-01 00:00:00']);

        // what the roles need: id => [level, mandatory]
        foreach ([1 => [3, true], 2 => [2, false], 3 => [3, true], 4 => [3, false], 5 => [2, true], 6 => [2, true], 7 => [2, true], 8 => [3, false], 9 => [3, false], 10 => [2, false]] as $id => [$level, $mandatory]) {
            $this->needsLevel($id, $level, $mandatory, 900);
        }
        $this->needsLevel(1, 3, true, 901);        // C1 is needed by a second live role
        $this->needsLevel(2, 2, false, 902);       // and C2 by a role that was deleted: neither counts toward "roles that need it"

        foreach ([101, 102, 103, 104] as $id) {
            $this->person($id, 900);
        }
        $this->person(105, 901);
        $this->person(106, null);
        $this->person(107, 900, self::TENANT, 0);   // disabled

        // C1 needs 3
        foreach ([101 => 1, 102 => 2, 103 => 4, 104 => 1] as $user => $rating) {
            $this->rate($user, $item[1], $rating);
        }
        $this->rate(105, $item[1], 2);
        // C2 needs 2, C4 needs 3, C5 needs 2
        foreach ([101 => 1, 102 => 2, 103 => 1] as $user => $rating) {
            $this->rate($user, $item[2], $rating);
        }
        foreach ([101 => 1, 102 => 1, 103 => 2] as $user => $rating) {
            $this->rate($user, $item[4], $rating);
        }
        foreach ([101, 102, 103] as $user) {
            $this->rate($user, $item[5], 1);
        }
        // one person below on each of the rest
        foreach ([3, 6, 8, 9, 10] as $id) {
            $this->rate(101, $item[$id], 1);
        }
        // the disabled person is below everywhere: counting them would change every number above
        foreach ([1, 4, 5] as $id) {
            $this->rate(107, $item[$id], 1);
        }

        // courses and links
        DB::table('sub_std_map')->insert([
            ['id' => 10, 'sub_institute_id' => self::TENANT, 'display_name' => 'Privacy basics', 'deleted_at' => null],
            ['id' => 11, 'sub_institute_id' => self::TENANT, 'display_name' => 'Cloud 101', 'deleted_at' => '2026-11-01 00:00:00'],
            ['id' => 12, 'sub_institute_id' => self::OTHER_TENANT, 'display_name' => 'Their writing course', 'deleted_at' => null],
        ]);
        foreach ([[10, 3], [45, 4], [11, 5], [12, 6]] as [$course, $competency]) {
            DB::table('course_competency_map')->insert(['sub_institute_id' => self::TENANT, 'course_id' => $course, 'competency_id' => $competency]);
        }

        // another organisation: one competency, one person below it, no course
        $this->role(910, 'Other engineer', self::OTHER_TENANT);
        $this->person(201, 910, self::OTHER_TENANT);
        [$other] = $this->competency(20, 'Other organisation competency', [1], self::OTHER_TENANT);
        $this->needsLevel(20, 3, true, 910, self::OTHER_TENANT);
        $this->rate(201, $other, 1, 'manual', 999, '2026-12-01 10:00:00', self::OTHER_TENANT);

        // callers
        foreach ([800 => 'administrator', 801 => 'reporting_manager', 802 => 'hr_manager', 803 => 'employee'] as $profile => $key) {
            DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'sub_institute_id' => self::TENANT, 'name' => $key, 'role_key' => $key]);
        }
        foreach ([[self::ADMIN, 800, self::TENANT], [self::MANAGER, 801, self::TENANT], [self::HR, 802, self::TENANT], [self::EMPLOYEE, 803, self::TENANT], [self::OTHER_ADMIN, 800, self::OTHER_TENANT]] as [$id, $profile, $tenant]) {
            $this->person($id, null, $tenant, 1, 'Caller');
            DB::table('tbluser')->where('id', $id)->update(['user_profile_id' => $profile, 'user_name' => 'caller' . $id]);
            $this->tokens[$id] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }
    }

    private function top(int $limit = 20): ?array
    {
        return app(CommandCenterService::class)->courselessTop(self::TENANT, $limit);
    }

    /** The real controller behind the real gate (`subject:record_readers`), with a real token. */
    private function through(?int $caller): Response
    {
        $request = Request::create('/api/competency/command-center/courseless-top', 'GET');
        if ($caller !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$caller]);
        }

        return (new RequireSubjectAuthority())->handle($request, fn ($r) => app(CourselessTopController::class)->index($r), 'record_readers');
    }

    private function data(Response $response): array
    {
        return json_decode((string) $response->getContent(), true)['data'];
    }

    // ------------------------------------------------------------------ the ranking

    public function test_the_list_is_the_competencies_somebody_is_below_on_that_have_no_working_course_in_the_order_worked_out_by_hand(): void
    {
        $answer = $this->top();

        $this->assertSame([1, 5, 4, 2, 6, 8, 9, 10], array_column($answer['rows'], 'competency_id'));
        $this->assertSame([4, 3, 3, 2, 1, 1, 1, 1], array_column($answer['rows'], 'people_below'));
        $this->assertSame(10, $answer['total_without_course']);
        $this->assertSame(8, $answer['without_course_with_gap']);

        // left out on purpose: C3 has a working course; C7 has nobody below it; C11 and C12 are nobody's requirement
        foreach ([3, 7, 11, 12, 20] as $absent) {
            $this->assertNotContains($absent, array_column($answer['rows'], 'competency_id'));
        }

        $this->assertSame(
            ['competency_id' => 1, 'name' => 'Secure Software Engineering', 'required' => 3, 'mandatory' => true, 'people_below' => 4, 'people_unmeasured' => 0, 'worst_gap' => 2.0, 'roles_needing' => 2],
            $answer['rows'][0]
        );
        $this->assertSame(
            ['competency_id' => 5, 'name' => 'Cloud basics', 'required' => 2, 'mandatory' => true, 'people_below' => 3, 'people_unmeasured' => 1, 'worst_gap' => 1.0, 'roles_needing' => 1],
            $answer['rows'][1],
            'a mandatory requirement comes before an optional one with the same number of people below, even when the optional shortfall is bigger'
        );
        $this->assertSame(['mandatory' => false, 'worst_gap' => 2.0], ['mandatory' => $answer['rows'][2]['mandatory'], 'worst_gap' => $answer['rows'][2]['worst_gap']], 'C4 comes second of the three-below pair');
        $this->assertSame(1, $answer['rows'][3]['roles_needing'], 'C2 is also listed by a deleted role, which is not counted');
    }

    public function test_a_course_that_is_gone_deleted_or_another_organisations_does_not_count_as_a_course(): void
    {
        $listed = array_column($this->top()['rows'], 'competency_id');

        $this->assertContains(4, $listed, 'the link points at a course row that is gone');
        $this->assertContains(5, $listed, 'the link points at a deleted course');
        $this->assertContains(6, $listed, 'the link points at a live course of another organisation');
        $this->assertNotContains(3, $listed, 'a live course of this organisation is a working course');

        // the same competency reads differently the moment its course is restored: the list follows the data, not a cache
        DB::table('sub_std_map')->where('id', 11)->update(['deleted_at' => null]);
        $this->assertNotContains(5, array_column($this->top()['rows'], 'competency_id'));
        $this->assertSame(9, $this->top()['total_without_course']);
    }

    public function test_two_rows_agree_with_a_count_made_straight_from_the_raw_tables(): void
    {
        // independent of the engine: active people holding a role that needs the competency, whose one rating on it is below the level
        $below = DB::table('jobrole_competency_map as m')
            ->join('tbluser as u', 'u.jobtitle_id', '=', 'm.jobrole_id')
            ->join('competency_kasba_item as i', 'i.competency_id', '=', 'm.competency_id')
            ->join('competency_kasba_rating as r', function ($join) {
                $join->on('r.kasba_item_id', '=', 'i.id')->on('r.user_id', '=', 'u.id');
            })
            ->where('m.sub_institute_id', self::TENANT)->where('u.sub_institute_id', self::TENANT)->where('u.status', 1)
            ->whereColumn('r.rating', '<', 'm.required_proficiency')
            ->groupBy('m.competency_id')
            ->selectRaw('m.competency_id as competency_id, COUNT(DISTINCT u.id) as n')
            ->pluck('n', 'competency_id')->all();

        $rows = array_column($this->top()['rows'], null, 'competency_id');

        $this->assertSame(4, (int) $below[1], 'by hand: 101, 102, 104 (role 900) and 105 (role 901); 103 is at level 4; the disabled 107 is not a person here');
        $this->assertSame((int) $below[1], $rows[1]['people_below']);
        $this->assertSame(3, (int) $below[5], 'by hand: 101, 102 and 103; 104 has no rating');
        $this->assertSame((int) $below[5], $rows[5]['people_below']);
        $this->assertSame(1, DB::table('jobrole_competency_map as m')->join('s_user_jobrole as r', 'r.id', '=', 'm.jobrole_id')->where('m.competency_id', 2)->whereNull('r.deleted_at')->count(), 'C2 is listed by one live role');
    }

    public function test_only_the_asked_number_of_rows_is_returned_but_the_counts_say_how_many_there_were(): void
    {
        $answer = $this->top(3);

        $this->assertSame([1, 5, 4], array_column($answer['rows'], 'competency_id'));
        $this->assertSame(8, $answer['without_course_with_gap'], 'the count is of the list before the cut');
        $this->assertSame(10, $answer['total_without_course']);
    }

    public function test_the_dashboard_block_is_what_it_always_was_and_still_counts_every_gap_with_or_without_a_course(): void
    {
        $this->top();   // asking for the list first must not leave anything behind in the ordinary answer

        $capability = new \ReflectionMethod(CommandCenterService::class, 'capabilityHealth');
        $block = $capability->invoke(app(CommandCenterService::class), self::TENANT, null, null, null);

        $this->assertSame(['roles', 'people', 'location', 'block'], array_keys($block), 'asked the ordinary way, capabilityHealth answers exactly what it always did');
        $this->assertSame(['people', 'requirements', 'roles', 'by_center', 'top_gaps', 'top_gaps_total', 'evidence', 'diagnostics'], array_keys($block['block']));
        $this->assertCount(5, $block['block']['top_gaps']);
        $this->assertSame(9, $block['block']['top_gaps_total'], 'C1 C2 C3 C4 C5 C6 C8 C9 C10: C3 has a working course and still counts here');
    }

    // ------------------------------------------------------------------ the organisation and the gate

    public function test_each_organisation_sees_only_its_own_competencies(): void
    {
        $mine = $this->data($this->through(self::ADMIN));
        $other = $this->data($this->through(self::OTHER_ADMIN));

        $this->assertSame([20], array_column($other['rows'], 'competency_id'));
        $this->assertSame(1, $other['total_without_course']);
        $this->assertNotContains(20, array_column($mine['rows'], 'competency_id'));
        $this->assertSame(8, $mine['without_course_with_gap']);
    }

    public function test_the_gate_is_the_dashboards_a_reader_gets_the_list_an_employee_is_refused(): void
    {
        foreach ([self::ADMIN, self::HR, self::MANAGER] as $reader) {
            $response = $this->through($reader);
            $this->assertSame(200, $response->getStatusCode(), 'caller ' . $reader);
            $this->assertSame([1, 5, 4, 2, 6, 8, 9, 10], array_column($this->data($response)['rows'], 'competency_id'));
        }

        $this->assertSame(403, $this->through(self::EMPLOYEE)->getStatusCode());
        $this->assertSame(401, $this->through(null)->getStatusCode());

        $doc = json_decode((string) file_get_contents(base_path('tests/Fixtures/competency-route-gates.json')), true);
        $this->assertSame('subject:record_readers', $doc['routes']['GET api/competency/command-center/courseless-top'], 'the frozen route gate is the dashboard\'s');
    }

    public function test_when_the_engine_cannot_be_read_the_answer_is_an_error_not_an_empty_list(): void
    {
        Schema::drop('jobrole_competency_map');

        $response = $this->through(self::ADMIN);

        $this->assertSame(503, $response->getStatusCode(), 'an empty list would say "nothing needs a course", which nobody checked');
        $this->assertStringContainsString('could not be measured', (string) $response->getContent());
        $this->assertNull($this->top());
    }
}
