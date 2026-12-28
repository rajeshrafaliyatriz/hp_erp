<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Competency\NineBoxController;
use App\Services\Competency\ProficiencyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\TestCase;

/**
 * T-B22, the nine-box names (contract C1 of the BE-3 / FE-2 contract, 24 Dec 2026).
 *
 * The 9-box answered `{user_id, performance, capability, box, competencies_required}` for every rated person and nothing that says WHO the person is, so the grid printed "Employee 101" for
 * anybody who was not in the filter list (which is cut at 500 people). Every element now carries `name`: the person's first and last name from `tbluser`, read for the caller's organisation,
 * trimmed and single-spaced; `null` when the person has no usable name (never an empty string, never the id, never the login name).
 *
 * Run through the real controller on in-memory tables, with the one person of BuildsFoEngineEverywhereWorld (person 101, "Asha 101") and the people each test adds.
 */
class ClosureBe3NineBoxNamesTest extends TestCase
{
    use BuildsFoEngineEverywhereWorld;

    private const OTHER_ORGANISATION = 7;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();

        Schema::create('s_performance_reviews', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->decimal('manager_rating', 3, 1)->nullable();
            $t->decimal('overall_rating', 3, 1)->nullable();
            $t->decimal('potential_rating', 3, 1)->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownEverywhereWorld();
        parent::tearDown();
    }

    /** A person of an organisation with exactly this first and last name (null stays null), and one rated review in `$reviewTenant`. */
    private function ratedPerson(int $id, ?string $first, ?string $last, int $tenant = self::TENANT, ?int $reviewTenant = null): void
    {
        DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'first_name' => $first, 'last_name' => $last, 'status' => 1]);
        DB::table('s_performance_reviews')->insert(['sub_institute_id' => $reviewTenant ?? $tenant, 'user_id' => $id, 'manager_rating' => 3.0, 'overall_rating' => 3.0, 'potential_rating' => 3.0]);
    }

    /** The 9-box as the organisation of the caller reads it. @return array<string, mixed> `data` of the answer */
    private function nineBox(int $tenant = self::TENANT): array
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

        return $controller->index(Request::create('/competency/nine-box', 'GET'))->getData(true)['data'];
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

    public function test_every_rated_person_carries_the_name_the_directory_holds(): void
    {
        DB::table('s_performance_reviews')->insert(['sub_institute_id' => self::TENANT, 'user_id' => self::PERSON_A, 'manager_rating' => 3.0, 'overall_rating' => 3.0, 'potential_rating' => 3.0]);
        $this->ratedPerson(102, 'Bela', 'Shah');

        $people = $this->byUser($this->nineBox());

        $this->assertSame('Asha 101', $people[self::PERSON_A]['name'], 'the world gives person 101 the first name Asha and the last name 101');
        $this->assertSame('Bela Shah', $people[102]['name']);
    }

    public function test_the_name_is_trimmed_and_single_spaced(): void
    {
        $this->ratedPerson(102, '  Bela ', "\tShah  ");
        $this->ratedPerson(103, 'Mary   Ann', 'de  Souza');
        $this->ratedPerson(104, "Raj\u{00A0}", 'Rao');

        $people = $this->byUser($this->nineBox());

        $this->assertSame('Bela Shah', $people[102]['name'], 'leading and trailing spaces and tabs go');
        $this->assertSame('Mary Ann de Souza', $people[103]['name'], 'runs of spaces inside a name become one');
        $this->assertMatchesRegularExpression('/^Raj Rao$/u', $people[104]['name'], 'a no-break space is a space, not part of the name');
    }

    public function test_a_person_with_only_one_of_the_two_names_is_named_by_it_without_stray_spaces(): void
    {
        $this->ratedPerson(102, 'Bela', null);
        $this->ratedPerson(103, null, 'Shah');
        $this->ratedPerson(104, 'Cara', '   ');

        $people = $this->byUser($this->nineBox());

        $this->assertSame('Bela', $people[102]['name']);
        $this->assertSame('Shah', $people[103]['name']);
        $this->assertSame('Cara', $people[104]['name']);
    }

    public function test_a_person_with_no_usable_name_has_a_null_name_never_an_empty_string_or_the_id(): void
    {
        $this->ratedPerson(102, null, null);
        $this->ratedPerson(103, '', '');
        $this->ratedPerson(104, "  \t ", ' ');
        // a login name is not a name: it can be an e-mail address
        DB::table('tbluser')->where('id', 104)->update(['first_name' => null, 'last_name' => null]);

        $people = $this->byUser($this->nineBox());

        foreach ([102, 103, 104] as $id) {
            $this->assertArrayHasKey('name', $people[$id], 'the key is there for everybody');
            $this->assertNull($people[$id]['name'], 'person ' . $id . ': nothing usable is null, not "" and not the id');
        }
    }

    public function test_a_person_of_another_organisation_with_a_review_here_is_never_named(): void
    {
        // the review is this organisation's, the person row is another organisation's: the name belongs to the other organisation and is not read
        $this->ratedPerson(105, 'Mallory', 'Outsider', self::OTHER_ORGANISATION, self::TENANT);
        $this->ratedPerson(102, 'Bela', 'Shah');

        $answer = $this->nineBox();
        $people = $this->byUser($answer);

        $this->assertArrayHasKey(105, $people, 'the review is this organisation\'s, so the person is still on the grid (as before)');
        $this->assertArrayHasKey('name', $people[105]);
        $this->assertNull($people[105]['name'], 'the join is read with the caller\'s organisation: another organisation\'s row gives no name');
        $this->assertStringNotContainsString('Mallory', (string) json_encode($answer), 'the name is nowhere in the answer');
        $this->assertSame('Bela Shah', $people[102]['name'], 'the organisation\'s own people are still named');
    }

    public function test_the_other_organisation_reads_its_own_names_and_not_ours(): void
    {
        $this->ratedPerson(106, 'Nora', 'Other', self::OTHER_ORGANISATION);
        $this->ratedPerson(102, 'Bela', 'Shah');

        $mine = $this->byUser($this->nineBox(self::TENANT));
        $theirs = $this->byUser($this->nineBox(self::OTHER_ORGANISATION));

        $this->assertSame('Bela Shah', $mine[102]['name']);
        $this->assertArrayNotHasKey(106, $mine);
        $this->assertSame('Nora Other', $theirs[106]['name']);
        $this->assertArrayNotHasKey(102, $theirs);
    }

    public function test_two_people_with_the_same_name_each_keep_their_own_row_and_nothing_else_changes(): void
    {
        $this->ratedPerson(102, 'Bela', 'Shah');
        $this->ratedPerson(103, 'Bela', 'Shah');

        $answer = $this->nineBox();
        $people = $this->byUser($answer);

        $this->assertSame('Bela Shah', $people[102]['name']);
        $this->assertSame('Bela Shah', $people[103]['name']);
        // `name` was the one key the answer gained on 24 Dec 2026; the five after it (where the person works) came on 25 Dec 2026 (NineBoxPeopleFieldsTest), after the old ones, in this order
        $this->assertSame(['user_id', 'name', 'performance', 'capability', 'box', 'competencies_required', 'department_id', 'department', 'jobrole', 'center_id', 'center'], array_keys($people[102]), 'every old key, then the new ones');
        $this->assertEquals(3.0, $people[102]['performance']);
        $this->assertNull($people[102]['capability'], 'a person with no job role is unmeasured, as before');
        $this->assertNull($people[102]['box']);
        $this->assertSame(['employees', 'grid', 'unplaced', 'placed', 'bands'], array_keys($answer), 'the rest of the answer keeps its shape');
    }

    public function test_an_organisation_with_no_rated_review_still_answers_as_before(): void
    {
        $answer = $this->nineBox(self::OTHER_ORGANISATION);

        $this->assertSame([], $answer['employees']);
        $this->assertSame(['employees', 'grid', 'unplaced', 'bands', 'note'], array_keys($answer));
    }
}
