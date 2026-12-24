<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\GradeFacts;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\People\DesignationGrades;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The REAL source of a person's grade (`DbSubjectFacts::grades`): the `level` text of the person's `org_designation` row, turned into a CODE of the organisation's own grade list (in-memory sqlite,
 * the real policy table, the real area cleaning the list).
 *
 * The list (organisation 10): G1 Trainee (code g1), G2 Executive (g2), G3 Manager (g3), Senior Executive (senior_executive). Organisation 11 is a second organisation with its own rows.
 * The second half proves "nothing saved = today's behaviour" the strongest way a test can: the same questions are asked of the real source and of a copy of it that has no second door (which is
 * exactly what the source was before grades existed), and the SQL that runs, statement by statement, must be the same.
 */
class DbSubjectFactsGradeTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    private const AREA = 'people.probation_notice';

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        Schema::create('tbluser', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
        });
        Schema::create('org_designation', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('branch')->default('Main');
            $t->string('level')->default('');
            $t->unsignedBigInteger('user_id');
            $t->string('designation')->default('');
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Saves the organisation's list the way the screen does: cleaned by the area itself, in force long before any test day. @param list<array<string, mixed>> $grades */
    private function saveList(array $grades, int $tenant = self::T): void
    {
        $clean = (new DesignationGradesArea())->normalise($tenant, ['grades' => $grades]);
        (new PolicyStore())->append($tenant, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2020-01-01', '2020-01-01', null, 1);
    }

    private function standardList(int $tenant = self::T): void
    {
        $this->saveList([
            ['grade' => 'G1', 'designation' => 'Trainee'],
            ['grade' => 'G2', 'designation' => 'Executive'],
            ['grade' => 'G3', 'designation' => 'Manager'],
            ['grade' => 'Senior Executive', 'designation' => 'Director'],
        ], $tenant);
    }

    private function person(int $id, int $tenant = self::T, ?int $department = null): void
    {
        DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'department_id' => $department]);
    }

    private function row(int $user, string $level, int $tenant = self::T, ?string $deletedAt = null): int
    {
        return (int) DB::table('org_designation')->insertGetId(['user_id' => $user, 'level' => $level, 'sub_institute_id' => $tenant, 'deleted_at' => $deletedAt]);
    }

    /** @param list<int> $users @return array<int, string> */
    private function grades(array $users, int $tenant = self::T, ?DbSubjectFacts $facts = null): array
    {
        return ($facts ?? new DbSubjectFacts())->grades($tenant, $users);
    }

    /** @return list<string> every statement that ran, with its values */
    private function sql(callable $go): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $go();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return array_map(static fn (array $q): string => $q['query'] . ' ' . json_encode($q['bindings']), $log);
    }

    /** @param list<string> $statements */
    private function touching(array $statements, string $needle): int
    {
        return count(array_filter($statements, static fn (string $s): bool => str_contains($s, $needle)));
    }

    // ── a grade as it was typed, as a code ───────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: ?string}> the text of `org_designation.level` => the code it is read as */
    public static function typedGrades(): array
    {
        return [
            'the grade as the list writes it' => ['G2', 'g2'],
            'in small letters' => ['g2', 'g2'],
            'in capitals' => ['G3', 'g3'],
            'with spaces round it' => ['  G2  ', 'g2'],
            'with a tab and a line break round it' => ["\tG2\n", 'g2'],
            'the code itself' => ['senior_executive', 'senior_executive'],
            'the code in capitals' => ['SENIOR_EXECUTIVE', 'senior_executive'],
            'a grade of two words' => ['Senior Executive', 'senior_executive'],
            'a grade of two words in small letters' => ['senior executive', 'senior_executive'],
            'a grade of two words with a run of spaces' => ['Senior   Executive', 'senior_executive'],
            'a space inside a code-like grade is not the grade' => ['G 2', null],
            'a grade nobody put on the list' => ['G9', null],
            'the designation is not the grade' => ['Executive', null],
            'an empty level' => ['', null],
            'only spaces' => ['   ', null],
        ];
    }

    #[DataProvider('typedGrades')]
    public function test_the_level_typed_on_a_persons_row_is_read_as_the_code_of_a_step_of_the_list(string $level, ?string $code): void
    {
        $this->standardList();
        $this->person(1);
        $this->row(1, $level);

        $this->assertSame($code === null ? [] : [1 => $code], $this->grades([1]));
    }

    public function test_a_person_with_no_row_has_no_grade_and_everybody_else_is_read_in_one_go(): void
    {
        $this->standardList();
        foreach ([1, 2, 3, 4] as $id) {
            $this->person($id);
        }
        $this->row(1, 'G1');
        $this->row(2, 'G3');
        $this->row(4, 'Nonsense');

        $statements = $this->sql(fn () => $this->assertSame([1 => 'g1', 2 => 'g3'], $this->grades([1, 2, 3, 4])));

        $this->assertSame(1, $this->touching($statements, 'org_designation'), 'the rows of every person are one statement, not one for each person');
    }

    public function test_the_code_wins_when_one_step_has_it_as_a_code_and_another_has_it_as_its_words(): void
    {
        // step one has the CODE g2 and the words "Level B"; step two has the code level_b and the words "G2". The server never makes a list like this, so it is written by hand.
        $now = '2020-01-01';
        (new PolicyStore())->append(self::T, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, ['grades' => [
            ['code' => 'g2', 'grade' => 'Level B', 'designation' => null],
            ['code' => 'level_b', 'grade' => 'G2', 'designation' => null],
        ]], $now, $now, null, 1);
        $this->person(1);
        $this->row(1, 'g2');

        $this->assertSame([1 => 'g2'], $this->grades([1]), 'the text "g2" is the CODE of the first step and the WORDS of the second: the code is exact and wins');
    }

    // ── the row that counts ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_two_rows_takes_the_first_one(): void
    {
        $this->standardList();
        $this->person(1);
        $this->row(1, 'G1');
        $this->row(1, 'G3');

        $this->assertSame([1 => 'g1'], $this->grades([1]), 'the table has no unique index on the person: the lowest id is the row the promotion also takes');
    }

    public function test_a_deleted_row_is_not_the_persons_row(): void
    {
        $this->standardList();
        $this->person(1);
        $this->row(1, 'G1', self::T, '2026-11-01 10:00:00');
        $this->row(1, 'G3');

        $this->assertSame([1 => 'g3'], $this->grades([1]), 'the first row that is not deleted');

        $this->person(2);
        $this->row(2, 'G2', self::T, '2026-11-01 10:00:00');
        $this->assertSame([1 => 'g3'], $this->grades([1, 2]), 'a person whose only row is deleted has no grade');
    }

    public function test_when_the_first_row_is_on_no_step_the_person_has_no_grade_even_if_a_later_row_is(): void
    {
        $this->standardList();
        $this->person(1);
        $this->row(1, 'G9');
        $this->row(1, 'G3');

        $this->assertSame([], $this->grades([1]), 'the first row is the person\'s row: a later one does not take over');
    }

    // ── no list, no grade ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_with_no_saved_list_nobody_has_a_grade_and_the_rows_are_never_read(): void
    {
        $this->person(1);
        $this->row(1, 'G2');

        $statements = $this->sql(fn () => $this->assertSame([], $this->grades([1])));

        $this->assertSame(0, $this->touching($statements, 'org_designation'), 'with no list there is nothing to match a grade to, so the rows are not asked for');
    }

    public function test_a_list_that_was_emptied_is_no_list(): void
    {
        $this->standardList();
        $this->person(1);
        $this->row(1, 'G2');
        $this->assertSame([1 => 'g2'], $this->grades([1]));

        $this->saveList([]);

        $statements = $this->sql(fn () => $this->assertSame([], $this->grades([1])));
        $this->assertSame(0, $this->touching($statements, 'org_designation'));
    }

    public function test_a_list_saved_a_moment_ago_is_used_by_the_very_next_question_of_the_same_object(): void
    {
        $facts = new DbSubjectFacts();
        $this->person(1);
        $this->row(1, 'G2');
        $this->assertSame([], $this->grades([1], self::T, $facts), 'no list yet');

        $this->standardList();
        $this->assertSame([1 => 'g2'], $this->grades([1], self::T, $facts), 'the object remembers nothing about the list: a screen saved it a moment ago');

        $this->saveList([['grade' => 'Level 7']]);
        $this->assertSame([], $this->grades([1], self::T, $facts), 'and the newest list is the one in force');
    }

    // ── organisations ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_and_the_rows_of_another_organisation_are_never_used(): void
    {
        $this->standardList(self::T);
        $this->person(1, self::T);
        $this->row(1, 'G2', self::T);
        $this->person(2, self::T2);
        $this->row(2, 'G2', self::T2);

        $this->assertSame([], $this->grades([2], self::T2), 'organisation 11 has no list of its own: organisation 10\'s list is not its list');

        $this->saveList([['grade' => 'G2'], ['grade' => 'G1']], self::T2);
        $this->assertSame([2 => 'g2'], $this->grades([2], self::T2));
        $this->assertSame([], $this->grades([2], self::T), 'a person of organisation 11 is nobody in organisation 10');
        $this->assertSame([1 => 'g2'], $this->grades([1, 2], self::T));
    }

    public function test_a_row_filed_under_another_organisation_is_not_the_persons_row(): void
    {
        $this->standardList();
        $this->person(1);
        $this->row(1, 'G3', self::T2);   // the old promotion bug filed rows under the caller's organisation

        $this->assertSame([], $this->grades([1]));
    }

    // ── a host that is missing a table ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_org_designation_table_has_no_grades(): void
    {
        $this->standardList();
        $this->person(1);
        Schema::drop('org_designation');

        $this->assertSame([], $this->grades([1]));
    }

    public function test_a_host_without_the_policy_table_has_no_grades(): void
    {
        $this->person(1);
        $this->row(1, 'G2');
        Schema::drop(PolicyStore::TABLE);

        $this->assertSame([], $this->grades([1]));
    }

    public function test_nobody_to_ask_about_is_nothing_read(): void
    {
        $this->standardList();

        $statements = $this->sql(function () {
            $this->assertSame([], $this->grades([]));
            $this->assertSame([], $this->grades([0, -3]));
            $this->assertSame([], $this->grades([1], 0));
        });

        $this->assertSame([], $statements);
    }

    // ── what `many` still says ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_many_is_what_it_always_was_two_facts_and_no_grade(): void
    {
        $this->standardList();
        $this->person(1, self::T, 5);
        $this->person(2);
        $this->row(1, 'G2');

        $this->assertSame([
            1 => ['department' => 5, 'category' => null],
            2 => ['department' => null, 'category' => null],
        ], (new DbSubjectFacts())->many(self::T, [1, 2]), 'a person\'s grade is the second door\'s answer: many() does not carry it');
        $this->assertInstanceOf(GradeFacts::class, new DbSubjectFacts());
        $this->assertInstanceOf(SubjectFacts::class, new DbSubjectFacts());
    }

    // ── through the Resolver ─────────────────────────────────────────────────────────────────────────────────────────────────────

    private function rule(string $scope, string $id, int $months, int $tenant = self::T): void
    {
        (new PolicyStore())->append($tenant, self::AREA, $scope, $id, Version::SET, ['probation_months' => $months, 'notice_days' => 30], '2027-04-01', '2027-04-01', null, 1);
    }

    public function test_the_real_resolver_gives_a_person_the_rule_of_their_own_grade(): void
    {
        $this->standardList();
        foreach ([1, 2, 3, 4] as $id) {
            $this->person($id, self::T, 5);
        }
        $this->row(1, 'G2');
        $this->row(2, 'g3');
        $this->row(3, 'G9');
        $this->rule(Scope::ORGANISATION, '', 6);
        $this->rule(Scope::GRADE, 'g2', 3);

        $resolver = new Resolver(new PolicyStore(), new DbSubjectFacts());
        $out = $resolver->resolveMany(self::T, self::AREA, [1, 2, 3, 4], '2027-04-02');

        $this->assertSame('grade', $out[1]->source);
        $this->assertSame(3, $out[1]->version?->payload['probation_months']);
        $this->assertSame('organisation', $out[2]->source, 'G3 has no rule');
        $this->assertSame('organisation', $out[3]->source, 'a grade that is on no step is no grade');
        $this->assertSame('organisation', $out[4]->source, 'no row, no grade');
        $this->assertSame(['employee:1:nothing', 'department:5:nothing', 'grade:g2:set'], array_map(fn ($c) => $c['scope_type'] . ':' . $c['scope_id'] . ':' . $c['outcome'], $out[1]->considered));
    }

    // ── nothing saved: today's behaviour, statement for statement ───────────────────────────────────────────────────────────────

    /** A copy of the real source that has no second door: what the source was before grades existed. */
    private function beforeGrades(): SubjectFacts
    {
        return new class(new DbSubjectFacts()) implements SubjectFacts {
            public function __construct(private readonly DbSubjectFacts $inner)
            {
            }

            public function many(int $tenant, array $userIds): array
            {
                return $this->inner->many($tenant, $userIds);
            }
        };
    }

    /**
     * The same questions asked through a Resolver that has the real source and through one that has the copy without the second door.
     *
     * @return array{0: list<string>, 1: list<string>, 2: array<string, mixed>, 3: array<string, mixed>} the statements of each, then the answers of each
     */
    private function askBoth(): array
    {
        $ask = function (Resolver $resolver): array {
            $out = [];
            foreach ($resolver->resolveMany(self::T, self::AREA, [1, 2, 3], '2027-04-02') as $id => $resolution) {
                $out[$id] = $resolution->toArray();
            }
            $out['one'] = $resolver->resolve(self::T, self::AREA, 2, '2027-04-02')->toArray();
            $out['leave'] = $resolver->resolve(self::T, 'leave.policy', 1, '2027-04-02')->toArray();

            return $out;
        };

        $real = new Resolver(new PolicyStore(), new DbSubjectFacts());
        $old = new Resolver(new PolicyStore(), $this->beforeGrades());

        $realAnswers = [];
        $oldAnswers = [];
        $realSql = $this->sql(function () use ($ask, $real, &$realAnswers) {
            $realAnswers = $ask($real);
        });
        $oldSql = $this->sql(function () use ($ask, $old, &$oldAnswers) {
            $oldAnswers = $ask($old);
        });

        return [$realSql, $oldSql, $realAnswers, $oldAnswers];
    }

    public function test_an_organisation_with_no_grade_list_runs_the_same_statements_and_gets_the_same_answers_as_before_grades_existed(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->person($id, self::T, $id === 3 ? null : 5);
            $this->row($id, 'G2');   // a grade typed on every person: nothing reads it, there is no list
        }
        $this->rule(Scope::ORGANISATION, '', 6);
        $this->rule(Scope::DEPARTMENT, '5', 3);

        [$realSql, $oldSql, $realAnswers, $oldAnswers] = $this->askBoth();

        $this->assertNotSame([], $realSql);
        $this->assertSame($oldSql, $realSql, 'not one more statement, and not one different');
        $this->assertSame($oldAnswers, $realAnswers, 'and not one different word in any answer');
        $this->assertSame(0, $this->touching($realSql, 'org_designation'));
        $this->assertSame(0, $this->touching($realSql, DesignationGrades::AREA));
        $this->assertSame('department', $realAnswers[1]['source']);
        $this->assertSame('organisation', $realAnswers[3]['source']);
    }

    public function test_an_organisation_with_a_grade_list_but_no_grade_rule_also_runs_the_same_statements(): void
    {
        $this->standardList();
        foreach ([1, 2, 3] as $id) {
            $this->person($id, self::T, $id === 3 ? null : 5);
            $this->row($id, 'G2');
        }
        $this->rule(Scope::ORGANISATION, '', 6);
        $this->rule(Scope::DEPARTMENT, '5', 3);

        [$realSql, $oldSql, $realAnswers, $oldAnswers] = $this->askBoth();

        $this->assertSame($oldSql, $realSql, 'a list nobody has a rule for costs nothing: it is not read');
        $this->assertSame($oldAnswers, $realAnswers);
        $this->assertSame(0, $this->touching($realSql, 'org_designation'));
        $this->assertSame(0, $this->touching($realSql, DesignationGrades::AREA));
    }

    public function test_an_organisation_with_a_grade_rule_reads_the_list_and_the_rows_once_for_all_the_people(): void
    {
        $this->standardList();
        foreach ([1, 2, 3] as $id) {
            $this->person($id, self::T, $id === 3 ? null : 5);
            $this->row($id, $id === 1 ? 'G2' : 'G3');
        }
        $this->rule(Scope::ORGANISATION, '', 6);
        $this->rule(Scope::GRADE, 'g2', 2);

        $resolver = new Resolver(new PolicyStore(), new DbSubjectFacts());
        $out = [];
        $statements = $this->sql(function () use ($resolver, &$out) {
            $out = $resolver->resolveMany(self::T, self::AREA, [1, 2, 3], '2027-04-02');
        });

        $this->assertSame(['grade', 'organisation', 'organisation'], [$out[1]->source, $out[2]->source, $out[3]->source]);
        $this->assertSame(1, $this->touching($statements, 'org_designation'), 'one statement for all three people');
        $this->assertGreaterThanOrEqual(1, $this->touching($statements, '"' . DesignationGrades::AREA . '"'), 'the grade list is read (it is a version of its own area)');
    }

    public function test_a_grade_rule_with_the_list_since_emptied_reads_the_list_and_stops_there(): void
    {
        $this->standardList();
        $this->person(1, self::T, 5);
        $this->row(1, 'G2');
        $this->rule(Scope::ORGANISATION, '', 6);
        $this->rule(Scope::GRADE, 'g2', 2);
        $this->saveList([]);

        $resolver = new Resolver(new PolicyStore(), new DbSubjectFacts());
        $out = [];
        $statements = $this->sql(function () use ($resolver, &$out) {
            $out = $resolver->resolveMany(self::T, self::AREA, [1], '2027-04-02');
        });

        $this->assertSame('organisation', $out[1]->source, 'the rule of a grade nobody can be on any more reaches nobody');
        $this->assertSame(0, $this->touching($statements, 'org_designation'));
    }
}
