<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Competency\NineBoxController;
use App\Services\Competency\ProficiencyService;
use App\Support\OrgLocations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\TestCase;

/**
 * UI rework of 25 Dec 2026, track T3a: the 9-Box answer says where each person works, and can read the rating from one review cycle.
 *
 * Every element of `employees[]` gains `department_id`, `department`, `jobrole`, `center_id` and `center` (all nullable, always present), and `GET /api/competency/nine-box`
 * accepts an optional `cycle_id`. Every key that was there stays, in the same order, and the new ones follow them. Pinned here, through the real controller on in-memory tables
 * (the one person of BuildsFoEngineEverywhereWorld, person 101 on role 900 "Tester", and the people each test adds):
 *   - department, role and center are named from the organisation's own masters;
 *   - a person with none of them, a person of another organisation, and a database without the department or center columns answer null, never an error and never an id;
 *   - `cycle_id` reads each person's rating from that cycle's review (the latest rated review without it), says so when the cycle has none, and is ignored by a database whose
 *     reviews carry no cycle column.
 */
class NineBoxPeopleFieldsTest extends TestCase
{
    use BuildsFoEngineEverywhereWorld;

    private const OTHER_ORGANISATION = 7;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();
        $this->createReviewsTable(true);
    }

    protected function tearDown(): void
    {
        OrgLocations::forget();
        $this->tearDownEverywhereWorld();
        parent::tearDown();
    }

    private function createReviewsTable(bool $withCycle): void
    {
        Schema::dropIfExists('s_performance_reviews');
        Schema::create('s_performance_reviews', function ($t) use ($withCycle) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            if ($withCycle) {
                $t->unsignedBigInteger('cycle_id')->nullable();
            }
            $t->decimal('manager_rating', 3, 1)->nullable();
            $t->decimal('overall_rating', 3, 1)->nullable();
            $t->decimal('potential_rating', 3, 1)->nullable();
        });
    }

    /** The centres feature as it is installed on a host that has it (OrgLocations::ready() asks for exactly these). */
    private function installCenters(): void
    {
        Schema::create('org_locations', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->unsignedTinyInteger('status')->default(1);
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::table('tbluser', fn ($t) => $t->unsignedBigInteger('location_id')->nullable());
        Schema::table('hrms_departments', fn ($t) => $t->unsignedBigInteger('location_id')->nullable());
        Schema::create('s_mobility_transfers', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('to_location_id')->nullable();
        });
        OrgLocations::forget();
    }

    private function center(string $name, int $tenant = self::TENANT): int
    {
        return (int) DB::table('org_locations')->insertGetId(['sub_institute_id' => $tenant, 'name' => $name, 'status' => 1, 'sort_order' => 0]);
    }

    private function department(int $id, string $name): void
    {
        DB::table('hrms_departments')->insert(['id' => $id, 'department' => $name]);
    }

    /** One rated review of a person (the cycle may be null). */
    private function review(int $user, float $rating, ?int $cycle = null, int $tenant = self::TENANT, bool $withCycleColumn = true): void
    {
        $row = ['sub_institute_id' => $tenant, 'user_id' => $user, 'manager_rating' => $rating, 'overall_rating' => $rating, 'potential_rating' => $rating];
        if ($withCycleColumn) {
            $row['cycle_id'] = $cycle;
        }
        DB::table('s_performance_reviews')->insert($row);
    }

    /** The 9-box as the organisation of the caller reads it. @param array<string, mixed> $query @return array<string, mixed> `data` of the answer */
    private function nineBox(array $query = [], int $tenant = self::TENANT): array
    {
        $controller = new class(app(ProficiencyService::class), $tenant) extends NineBoxController {
            public function __construct($proficiency, private int $asTenant)
            {
                parent::__construct($proficiency);
            }

            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => $this->asTenant, 'user_id' => 1];
            }
        };

        return $controller->index(Request::create('/competency/nine-box', 'GET', $query))->getData(true)['data'];
    }

    /** @return array<int, array<string, mixed>> the elements of the answer by user id */
    private function byUser(array $data): array
    {
        $by = [];
        foreach ($data['employees'] as $employee) {
            $by[$employee['user_id']] = $employee;
        }

        return $by;
    }

    public function test_a_person_is_placed_in_a_department_a_role_and_a_center_by_the_organisations_own_masters(): void
    {
        $this->installCenters();
        $this->department(7, 'Accounts');
        $adajan = $this->center('Adajan');
        DB::table('tbluser')->where('id', self::PERSON_A)->update(['department_id' => 7, 'location_id' => $adajan]);
        $this->review(self::PERSON_A, 3.0);

        $person = $this->byUser($this->nineBox())[self::PERSON_A];

        $this->assertSame(7, $person['department_id']);
        $this->assertSame('Accounts', $person['department']);
        $this->assertSame('Tester', $person['jobrole'], 'the role the capability axis was worked out against');
        $this->assertSame($adajan, $person['center_id']);
        $this->assertSame('Adajan', $person['center']);
        $this->assertSame('medium:medium', $person['box'], 'the placement itself did not move');
    }

    public function test_every_old_key_stays_in_its_place_and_the_five_new_ones_follow_them(): void
    {
        $this->review(self::PERSON_A, 3.0);

        $answer = $this->nineBox();

        $this->assertSame(
            ['user_id', 'name', 'performance', 'capability', 'box', 'competencies_required', 'department_id', 'department', 'jobrole', 'center_id', 'center'],
            array_keys($answer['employees'][0]),
        );
        $this->assertSame(['employees', 'grid', 'unplaced', 'placed', 'bands'], array_keys($answer), 'the rest of the answer keeps its shape');
        $this->assertSame(1, $answer['placed']);
    }

    public function test_a_person_with_no_department_no_role_and_no_center_has_nulls_and_the_keys_are_still_there(): void
    {
        $this->installCenters();
        DB::table('tbluser')->insert(['id' => 102, 'sub_institute_id' => self::TENANT, 'first_name' => 'Bela', 'last_name' => 'Shah', 'status' => 1]);
        $this->review(102, 3.0);

        $person = $this->byUser($this->nineBox())[102];

        foreach (['department_id', 'department', 'jobrole', 'center_id', 'center'] as $key) {
            $this->assertArrayHasKey($key, $person);
            $this->assertNull($person[$key], $key . ' is null, never 0 and never an empty string');
        }
    }

    public function test_a_department_that_the_master_does_not_hold_keeps_its_id_and_has_no_name(): void
    {
        DB::table('tbluser')->where('id', self::PERSON_A)->update(['department_id' => 99]);
        $this->review(self::PERSON_A, 3.0);

        $person = $this->byUser($this->nineBox())[self::PERSON_A];

        $this->assertSame(99, $person['department_id']);
        $this->assertNull($person['department']);
    }

    public function test_a_database_without_the_center_columns_answers_the_same_grid_with_no_center(): void
    {
        $this->assertFalse(OrgLocations::ready(), 'this world has no centers feature');
        $this->review(self::PERSON_A, 3.0);

        $person = $this->byUser($this->nineBox())[self::PERSON_A];

        $this->assertNull($person['center_id']);
        $this->assertNull($person['center']);
        $this->assertSame('medium:medium', $person['box']);
    }

    public function test_a_database_without_the_department_column_answers_no_department_and_no_error(): void
    {
        Schema::drop('tbluser');
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->integer('status')->default(1);
        });
        $this->person(self::PERSON_A, self::ROLE, self::TENANT, 1, 'Asha');
        $this->review(self::PERSON_A, 3.0);

        $person = $this->byUser($this->nineBox())[self::PERSON_A];

        $this->assertNull($person['department_id']);
        $this->assertNull($person['department']);
        $this->assertSame('Tester', $person['jobrole'], 'the rest is still read');
    }

    public function test_a_person_of_another_organisation_is_given_no_department_no_role_and_no_center(): void
    {
        $this->installCenters();
        $this->department(8, 'Their department');
        $theirs = $this->center('Their campus', self::OTHER_ORGANISATION);
        // the review is this organisation's, the person row is another organisation's: nothing about where they work is this organisation's to be told
        DB::table('tbluser')->insert(['id' => 105, 'sub_institute_id' => self::OTHER_ORGANISATION, 'first_name' => 'Mallory', 'last_name' => 'Outsider', 'jobtitle_id' => self::ROLE, 'department_id' => 8, 'location_id' => $theirs, 'status' => 1]);
        $this->review(105, 3.0, null, self::TENANT);

        $answer = $this->nineBox();
        $person = $this->byUser($answer)[105];

        foreach (['department_id', 'department', 'jobrole', 'center_id', 'center'] as $key) {
            $this->assertNull($person[$key], $key);
        }
        $this->assertStringNotContainsString('Their campus', (string) json_encode($answer));
        $this->assertStringNotContainsString('Their department', (string) json_encode($answer));
    }

    public function test_a_center_of_another_organisation_is_never_named_for_this_organisations_person(): void
    {
        $this->installCenters();
        $theirs = $this->center('Their campus', self::OTHER_ORGANISATION);
        DB::table('tbluser')->where('id', self::PERSON_A)->update(['location_id' => $theirs]);
        $this->review(self::PERSON_A, 3.0);

        $person = $this->byUser($this->nineBox())[self::PERSON_A];

        $this->assertSame($theirs, $person['center_id']);
        $this->assertNull($person['center'], 'the name belongs to another organisation and is not read');
    }

    public function test_without_a_cycle_the_latest_rated_review_counts_and_with_one_that_cycles_review_does(): void
    {
        $this->review(self::PERSON_A, 4.5, 1);   // the older review, cycle 1
        $this->review(self::PERSON_A, 2.0, 2);   // the latest, cycle 2

        $latest = $this->byUser($this->nineBox())[self::PERSON_A];
        $first = $this->byUser($this->nineBox(['cycle_id' => 1]))[self::PERSON_A];
        $second = $this->byUser($this->nineBox(['cycle_id' => '2']))[self::PERSON_A];

        $this->assertEquals(2.0, $latest['performance'], 'no cycle: the latest rated review, as it always was');
        $this->assertEquals(4.5, $first['performance'], 'cycle 1: the review of that cycle');
        $this->assertEquals(2.0, $second['performance']);
        // capability 3.29 is medium on its own bands; performance 4.5 is high and 2.0 is low, so the box follows the review that was read
        $this->assertSame('low:medium', $latest['box']);
        $this->assertSame('high:medium', $first['box']);
        $this->assertSame('low:medium', $second['box']);
    }

    public function test_a_removed_review_places_nobody_on_the_grid(): void
    {
        Schema::table('s_performance_reviews', fn ($t) => $t->timestamp('deleted_at')->nullable());
        $this->review(self::PERSON_A, 4.5, 1);   // the live review
        $this->review(self::PERSON_A, 2.0, 2);   // the newest one, but it was removed
        DB::table('s_performance_reviews')->where('cycle_id', 2)->update(['deleted_at' => '2026-12-20 10:00:00']);

        $person = $this->byUser($this->nineBox())[self::PERSON_A];

        $this->assertEquals(4.5, $person['performance'], 'the removed review is not the latest rating');
    }

    public function test_a_cycle_with_no_rated_review_says_so_in_its_own_words(): void
    {
        $this->review(self::PERSON_A, 3.0, 1);

        $answer = $this->nineBox(['cycle_id' => 9]);

        $this->assertSame([], $answer['employees']);
        $this->assertSame(['employees', 'grid', 'unplaced', 'bands', 'note'], array_keys($answer));
        $this->assertStringContainsString('review cycle', $answer['note']);
        $this->assertStringNotContainsString('in this organisation', $answer['note']);
    }

    public function test_a_cycle_of_another_organisation_matches_nothing_of_this_one(): void
    {
        $this->review(self::PERSON_A, 3.0, 5, self::OTHER_ORGANISATION);

        $answer = $this->nineBox(['cycle_id' => 5]);

        $this->assertSame([], $answer['employees']);
    }

    public function test_a_cycle_that_is_not_a_number_or_not_positive_is_no_cycle(): void
    {
        $this->review(self::PERSON_A, 3.0, 1);

        foreach (['', '0', '-3', 'abc'] as $junk) {
            $this->assertCount(1, $this->nineBox(['cycle_id' => $junk])['employees'], 'cycle_id=' . $junk);
        }
    }

    public function test_a_database_whose_reviews_have_no_cycle_column_ignores_the_cycle(): void
    {
        $this->createReviewsTable(false);
        $this->review(self::PERSON_A, 3.0, null, self::TENANT, false);

        $answer = $this->nineBox(['cycle_id' => 4]);

        $this->assertCount(1, $answer['employees'], 'the cycle cannot be applied, so the grid is the one it always was');
        $this->assertSame(1, $answer['placed']);
    }
}
