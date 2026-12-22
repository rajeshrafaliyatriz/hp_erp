<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\AssessmentController;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The competency assessment list shows a person the assessments assigned to THEM (QF24, 5 Dec 2026; gap GAP9). `s_competency_assessments` holds who was assessed (`user_id`), and the list
 * answered every row of the organisation to every signed-in person (tenant 1 holds 140 rows). The readers (SubjectAuthority::RECORD_READERS) still see all; every filter is ANDed after the scope.
 */
class AssessmentListReadGuardTest extends TestCase
{
    public const T = 6951;

    private const A = 41;
    private const B = 42;
    private const HR = 43;

    private int $caller = self::A;

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        foreach ([[self::A, 'employee'], [self::B, 'employee'], [self::HR, 'hr_manager']] as [$id, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => 950 + $id, 'sub_institute_id' => self::T, 'name' => $role, 'role_key' => $role]);
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::T, 'user_profile_id' => 950 + $id]);
        }
        Schema::create('s_competency_assessments', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->softDeletes();
        });
        DB::table('s_competency_assessments')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'title' => 'For A', 'user_id' => self::A, 'status' => 'open'],
            ['id' => 2, 'sub_institute_id' => self::T, 'title' => 'For B', 'user_id' => self::B, 'status' => 'open'],
            ['id' => 3, 'sub_institute_id' => self::T, 'title' => 'For B, done', 'user_id' => self::B, 'status' => 'completed'],
            ['id' => 4, 'sub_institute_id' => 6999, 'title' => 'Another organisation', 'user_id' => self::A, 'status' => 'open'],
        ]);
    }

    public function callerId(): int
    {
        return $this->caller;
    }

    /** @return list<int> */
    private function listFor(int $user, array $query = []): array
    {
        $this->caller = $user;
        $test = $this;
        $controller = new class($test) extends AssessmentController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => AssessmentListReadGuardTest::T, 'user_id' => $this->test->callerId()];
            }
        };

        return array_map(fn ($r) => (int) $r['id'], json_decode((string) $controller->index(new Request($query))->getContent(), true)['data'] ?? []);
    }

    public function test_a_person_sees_only_the_assessments_assigned_to_them(): void
    {
        $this->assertSame([1], $this->listFor(self::A));
        $this->assertSame([3, 2], $this->listFor(self::B), 'newest first');
    }

    public function test_the_readers_see_every_assessment_of_the_organisation_and_none_of_another(): void
    {
        $this->assertSame([3, 2, 1], $this->listFor(self::HR));
    }

    public function test_a_filter_cannot_widen_what_a_person_sees(): void
    {
        $this->assertSame([], $this->listFor(self::A, ['status' => 'completed']), 'A has nothing completed; B\'s completed assessment is not theirs');
        $this->assertSame([1], $this->listFor(self::A, ['search' => 'For', 'status' => 'open']));
    }

    public function test_the_guard_comes_before_the_filters(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Controllers/Api/Competency/AssessmentController.php'));
        $start = strpos($source, 'public function index(');
        $body = substr($source, $start, 2500);

        $this->assertLessThan(strpos($body, "activeFilter(\$request->input('status'))"), strpos($body, 'competencyReadsEveryone'));
    }
}
