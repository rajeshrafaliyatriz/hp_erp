<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\Areas\ProbationNoticeArea;
use App\Domain\MasterSetup\PolicyStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * The grade as a LEVEL of "Probation and notice" (the owner's answers of 24 Dec 2026: the grade rule beats the category; only probation and notice differ by grade), through the REAL
 * Master Setup routes, real tokens and the real rights matrix (in-memory sqlite).
 *
 * The grades are the organisation's own list (the area "Designations and grades", saved through the same API); a person's grade is the `level` of their `org_designation` row. The order
 * under test: a personal exception, then the department, then the grade, then the category, then the whole organisation.
 */
class ProbationNoticeGradeApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'people.probation_notice';

    private const LIST = 'org.grades';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [ProbationNoticeArea::class, DesignationGradesArea::class, TestPolicyArea::class]]);

        Schema::create('org_designation', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('level')->default('');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function org(array $payload): array
    {
        return ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => $payload];
    }

    /** Saves the organisation's list of grades through the API, as the screen does. @param array{h: array<string, string>} $as @param list<array<string, mixed>>|null $grades */
    private function saveList(array $as, ?array $grades = null): void
    {
        $grades ??= [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']];

        $this->ms('POST', '/areas/' . self::LIST . '/versions', $as, $this->org(['grades' => $grades]))->assertStatus(201);
    }

    /** One person of an organisation, with the grade HR typed on their designation row (none: no row at all). */
    private function staff(string $first, ?string $level, ?int $department = null, int $org = self::T): int
    {
        $id = $this->employee($org, ['first_name' => $first, 'last_name' => 'Shah', 'department_id' => $department]);
        if ($level !== null) {
            DB::table('org_designation')->insert(['user_id' => $id, 'level' => $level, 'sub_institute_id' => $org]);
        }

        return $id;
    }

    /** Saves a rule of probation and notice at one level, through the API. @param array{h: array<string, string>} $as */
    private function rule(array $as, string $type, string $id, int $months, int $days, string $state = 'set'): \Illuminate\Testing\TestResponse
    {
        $body = ['scope_type' => $type, 'scope_id' => $id, 'state' => $state];
        if ($state === 'set') {
            $body['payload'] = ['probation_months' => $months, 'notice_days' => $days];
        }

        return $this->ms('POST', '/areas/' . self::KEY . '/versions', $as, $body);
    }

    /** @param array{h: array<string, string>} $as */
    private function resolve(array $as, int $userId): \Illuminate\Testing\TestResponse
    {
        return $this->ms('GET', '/areas/' . self::KEY . "/resolve?user_id={$userId}", $as)->assertOk();
    }

    /** @return list<string> every statement that ran while `$go` ran */
    private function statements(callable $go): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $go();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return array_map(static fn (array $q): string => $q['query'], $log);
    }

    /** @param list<string> $statements */
    private function reading(array $statements, string $table): int
    {
        return count(array_filter($statements, static fn (string $s): bool => str_contains($s, '"' . $table . '"') || str_contains($s, '`' . $table . '`')));
    }

    // ── what the screen is told ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_screen_is_told_the_grade_level_and_the_grades_to_pick_from_in_the_lists_order(): void
    {
        $admin = $this->msAdmin();

        $before = $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk();
        $before->assertJsonPath('data.scopes', ['organisation', 'department', 'grade', 'category', 'employee'])
            ->assertJsonPath('data.pickers.grades', [])
            ->assertJsonPath('data.pickers.grade_list', false);

        $this->saveList($admin, [['grade' => 'M2', 'designation' => 'Manager'], ['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'Senior Executive']]);

        $after = $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk();
        $after->assertJsonPath('data.pickers.grades', [['code' => 'm2', 'label' => 'M2'], ['code' => 'g1', 'label' => 'G1'], ['code' => 'senior_executive', 'label' => 'Senior Executive']])
            ->assertJsonPath('data.pickers.grade_list', true)
            ->assertJsonPath('data.pickers.category_field', false);
    }

    public function test_the_other_areas_have_the_levels_and_the_lists_they_always_had(): void
    {
        $admin = $this->msAdmin();
        $this->saveList($admin);

        $this->ms('GET', '/areas/test.policy', $admin)->assertOk()
            ->assertJsonPath('data.scopes', ['organisation', 'department', 'employee', 'category'])
            ->assertJsonMissingPath('data.pickers.grades')
            ->assertJsonMissingPath('data.pickers.grade_list');
        $this->ms('GET', '/areas/' . self::LIST, $admin)->assertOk()->assertJsonPath('data.scopes', ['organisation']);
    }

    // ── saving a rule for a grade ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_rule_for_a_grade_is_saved_listed_read_back_and_told_in_words(): void
    {
        $admin = $this->msAdmin();
        $this->saveList($admin);

        $this->rule($admin, 'grade', 'g2', 3, 15)->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'grade G2')
            ->assertJsonPath('data.version.scope_type', 'grade')
            ->assertJsonPath('data.version.scope_id', 'g2')
            ->assertJsonPath('data.version.payload', ['probation_months' => 3, 'notice_days' => 15])
            ->assertJsonPath('data.sentences.0.sentence', 'New joiners are on probation for 3 months.')
            ->assertJsonPath('data.sentences.1.sentence', 'Notice period: 15 days.');

        $row = DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->first();
        $this->assertSame(['grade', 'g2'], [$row->scope_type, $row->scope_id], 'the level and the code of the grade, not its words');

        $levels = $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk()->json('data.levels');
        $this->assertSame([['grade', 'g2', 'grade G2', 'in_force']], array_map(static fn (array $l): array => [$l['scope_type'], $l['scope_id'], $l['applies_to'], $l['status']], $levels));

        $history = $this->ms('GET', '/areas/' . self::KEY . '/history?scope_type=grade&scope_id=g2', $admin)->assertOk();
        $history->assertJsonCount(1, 'data')->assertJsonPath('data.0.scope_id', 'g2')->assertJsonPath('data.0.sentences.1.sentence', 'Notice period: 15 days.');

        $this->rule($admin, 'grade', 'g2', 6, 30)->assertStatus(201)->assertJsonPath('data.version.version', 2);
        $this->ms('GET', '/areas/' . self::KEY . '/history?scope_type=grade&scope_id=g2', $admin)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_grade_rule_that_says_use_the_wider_one_is_saved_with_no_numbers(): void
    {
        $admin = $this->msAdmin();
        $this->saveList($admin);
        $this->rule($admin, 'grade', 'g2', 3, 15)->assertStatus(201);

        $this->rule($admin, 'grade', 'g2', 0, 0, 'inherit')->assertStatus(201)->assertJsonPath('data.applies_to', 'grade G2');

        $someone = $this->staff('Ravi', 'G2');
        $this->resolve($admin, $someone)->assertJsonPath('data.source', 'none');
    }

    public function test_every_save_for_a_grade_is_audited_in_words_naming_the_grade(): void
    {
        $admin = $this->msAdmin();
        $this->saveList($admin);
        $this->rule($admin, 'grade', 'g3', 2, 10)->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events, 'the list, then the rule');

        $this->assertStringContainsString('grade G3', json_encode($events[1]), 'the audit says whom the rule is for');
        $this->assertStringContainsString('New joiners are on probation for 2 months.', json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get()));
    }

    // ── a grade that is not there ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_with_no_list_there_is_no_grade_to_give_a_rule_to(): void
    {
        $admin = $this->msAdmin();

        $this->rule($admin, 'grade', 'g2', 3, 15)->assertStatus(404);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->count());
    }

    public function test_a_grade_that_is_not_on_the_list_is_not_found_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();
        $this->saveList($admin);

        $this->rule($admin, 'grade', 'g9', 3, 15)->assertStatus(404)->assertJsonPath('message', 'That was not found.');
        $this->rule($admin, 'grade', 'G2', 3, 15)->assertStatus(404);   // the code is exact: the words are not the code
        $this->ms('GET', '/areas/' . self::KEY . '/history?scope_type=grade&scope_id=g9', $admin)->assertStatus(404);
        $this->ms('GET', '/areas/' . self::KEY . '/impact?scope_type=grade&scope_id=g9', $admin)->assertStatus(404);

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->count());
    }

    public function test_a_grade_that_left_the_list_can_no_longer_be_given_a_rule(): void
    {
        $admin = $this->msAdmin();
        $this->saveList($admin);
        $this->rule($admin, 'grade', 'g3', 2, 10)->assertStatus(201);

        $this->saveList($admin, [['code' => 'g1', 'grade' => 'G1'], ['code' => 'g2', 'grade' => 'G2']]);

        $this->rule($admin, 'grade', 'g3', 4, 20)->assertStatus(404);
        $this->assertSame(1, DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->where('scope_type', 'grade')->count(), 'the old rule is kept (history), and nothing new was written');
    }

    public function test_a_grade_written_in_a_way_that_cannot_be_a_code_is_refused_as_not_given_to_that(): void
    {
        $admin = $this->msAdmin();
        $this->saveList($admin);

        foreach (['', 'g 2', 'g2;drop', 'g2<b>', str_repeat('a', 65)] as $bad) {
            $this->rule($admin, 'grade', $bad, 3, 15)->assertStatus(422)->assertJsonPath('message', 'This cannot be given to that.');
        }
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->count());
    }

    public function test_an_area_that_does_not_give_the_grade_level_refuses_it(): void
    {
        $admin = $this->msAdmin();
        $this->saveList($admin);

        $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'grade', 'scope_id' => 'g2', 'state' => 'set', 'payload' => ['amount' => 10]])->assertStatus(422);
        $this->ms('POST', '/areas/' . self::LIST . '/versions', $admin, ['scope_type' => 'grade', 'scope_id' => 'g2', 'state' => 'set', 'payload' => ['grades' => [['grade' => 'G1']]]])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->where('scope_type', 'grade')->count());
    }

    public function test_one_organisation_never_reaches_anothers_grades_or_people(): void
    {
        $one = $this->msAdmin(self::T);
        $two = $this->msAdmin(self::T2);
        $this->saveList($two, [['grade' => 'Q1'], ['grade' => 'G2']]);
        $this->rule($two, 'grade', 'g2', 24, 365)->assertStatus(201);

        // organisation 1 has no list: organisation 2's grades are not found for it
        $this->rule($one, 'grade', 'q1', 3, 15)->assertStatus(404);
        $this->rule($one, 'grade', 'g2', 3, 15)->assertStatus(404);

        // a person of organisation 1 typed "G2" on their row: with no list of their own they have no grade, and organisation 2's rule never reaches them
        $ravi = $this->staff('Ravi', 'G2', null, self::T);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $one, $this->org(['probation_months' => 6, 'notice_days' => 30]))->assertStatus(201);
        $this->resolve($one, $ravi)->assertJsonPath('data.source', 'organisation')->assertJsonPath('data.version.payload.probation_months', 6);

        // and organisation 1's list, once saved, is its own
        $this->saveList($one, [['grade' => 'G2']]);
        $this->rule($one, 'grade', 'g2', 3, 15)->assertStatus(201);
        $this->resolve($one, $ravi)->assertJsonPath('data.source', 'grade')->assertJsonPath('data.version.payload.probation_months', 3);
        $peopleOfTwo = $this->staff('Omar', 'G2', null, self::T2);
        $this->resolve($two, $peopleOfTwo)->assertJsonPath('data.source', 'grade')->assertJsonPath('data.version.payload.probation_months', 24);
    }

    // ── resolving: the order of the levels ───────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_of_a_grade_gets_the_rule_of_that_grade_and_the_why_says_so(): void
    {
        $admin = $this->msAdmin();
        $this->saveList($admin);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => 12, 'notice_days' => 60]))->assertStatus(201);
        $this->rule($admin, 'grade', 'g2', 3, 15)->assertStatus(201);

        $ravi = $this->staff('Ravi', 'G2');
        $asha = $this->staff('Asha', '  g2 ');
        $meena = $this->staff('Meena', 'G3');
        $dev = $this->staff('Dev', null);
        $odd = $this->staff('Odd', 'Wizard');

        $why = $this->resolve($admin, $ravi);
        $why->assertJsonPath('data.source', 'grade')->assertJsonPath('data.applies_to', 'grade G2')->assertJsonPath('data.version.payload', ['probation_months' => 3, 'notice_days' => 15])
            ->assertJsonPath('data.sentences.1.sentence', 'Notice period: 15 days.');
        $this->assertSame([['employee', (string) $ravi, 'nothing'], ['grade', 'g2', 'set']], array_map(static fn (array $c): array => [$c['scope_type'], $c['scope_id'], $c['outcome']], $why->json('data.considered')));

        $this->resolve($admin, $asha)->assertJsonPath('data.source', 'grade');   // typed in small letters with spaces: still G2

        $other = $this->resolve($admin, $meena);
        $other->assertJsonPath('data.source', 'organisation')->assertJsonPath('data.version.payload.probation_months', 12);
        $this->assertSame([['employee', (string) $meena, 'nothing'], ['grade', 'g3', 'nothing'], ['organisation', '', 'set']], array_map(static fn (array $c): array => [$c['scope_type'], $c['scope_id'], $c['outcome']], $other->json('data.considered')));

        $this->resolve($admin, $dev)->assertJsonPath('data.source', 'organisation');
        $this->resolve($admin, $odd)->assertJsonPath('data.source', 'organisation');   // a level that is on no step of the list is no grade
    }

    public function test_the_order_is_a_personal_exception_then_the_department_then_the_grade_then_everyone(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');
        $this->saveList($admin);

        $priya = $this->staff('Priya', 'G2', $sales);
        $ravi = $this->staff('Ravi', 'G2', $sales);
        $asha = $this->staff('Asha', 'G2');
        $meena = $this->staff('Meena', 'G3', $sales);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => 12, 'notice_days' => 60]))->assertStatus(201);
        $this->rule($admin, 'grade', 'g2', 3, 15)->assertStatus(201);
        $this->rule($admin, 'department', (string) $sales, 4, 20)->assertStatus(201);
        $this->rule($admin, 'employee', (string) $ravi, 1, 7)->assertStatus(201);

        $this->resolve($admin, $ravi)->assertJsonPath('data.source', 'employee')->assertJsonPath('data.version.payload.notice_days', 7);
        $this->resolve($admin, $priya)->assertJsonPath('data.source', 'department')->assertJsonPath('data.version.payload.notice_days', 20);
        $this->resolve($admin, $asha)->assertJsonPath('data.source', 'grade')->assertJsonPath('data.version.payload.notice_days', 15);
        $this->resolve($admin, $meena)->assertJsonPath('data.source', 'department')->assertJsonPath('data.version.payload.notice_days', 20);

        // the personal exception that says "use the wider one" hands Ravi back to his department, and taking the department rule off hands him on to his grade
        $this->rule($admin, 'employee', (string) $ravi, 0, 0, 'inherit')->assertStatus(201);
        $this->resolve($admin, $ravi)->assertJsonPath('data.source', 'department');
        $this->rule($admin, 'department', (string) $sales, 0, 0, 'inherit')->assertStatus(201);
        $this->resolve($admin, $ravi)->assertJsonPath('data.source', 'grade')->assertJsonPath('data.version.payload.notice_days', 15);
        $this->resolve($admin, $meena)->assertJsonPath('data.source', 'organisation');
    }

    // ── who a rule for a grade would reach ───────────────────────────────────────────────────────────────────────────────────────

    public function test_the_impact_of_a_grade_counts_its_people_even_before_the_first_rule_exists_and_leaves_out_those_held_by_a_narrower_rule(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');
        $this->saveList($admin);

        $this->staff('Ravi', 'G2');
        $this->staff('Priya', 'G2', $sales);
        $this->staff('Meena', 'G3');
        $this->staff('Dev', null);
        $this->rule($admin, 'department', (string) $sales, 4, 20)->assertStatus(201);
        $total = DB::table('tbluser')->where('sub_institute_id', self::T)->where('status', 1)->count();

        $before = $this->ms('GET', '/areas/' . self::KEY . '/impact?scope_type=grade&scope_id=g2', $admin)->assertOk();
        $before->assertJsonPath('data.applies_to', 'grade G2')->assertJsonPath('data.people', 1)->assertJsonPath('data.names', ['Ravi Shah'])->assertJsonPath('data.total_people', $total);

        $this->rule($admin, 'grade', 'g2', 3, 15)->assertStatus(201);
        $this->ms('GET', '/areas/' . self::KEY . '/impact?scope_type=grade&scope_id=g2', $admin)->assertOk()->assertJsonPath('data.people', 1)->assertJsonPath('data.names', ['Ravi Shah']);
        $this->ms('GET', '/areas/' . self::KEY . '/impact?scope_type=grade&scope_id=g3', $admin)->assertOk()->assertJsonPath('data.people', 1)->assertJsonPath('data.names', ['Meena Shah']);
    }

    // ── an organisation with no grade rule: nothing changes ──────────────────────────────────────────────────────────────────────

    public function test_an_organisation_with_no_list_sees_exactly_what_it_saw_before_and_the_grades_are_never_read(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');
        $ravi = $this->staff('Ravi', 'G2', $sales);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => 6, 'notice_days' => 30]))->assertStatus(201);

        $why = null;
        $statements = $this->statements(function () use ($admin, $ravi, &$why): void {
            $why = $this->resolve($admin, $ravi);
        });

        $why->assertJsonPath('data.source', 'organisation');
        $this->assertSame([['employee', (string) $ravi, 'nothing'], ['department', (string) $sales, 'nothing'], ['organisation', '', 'set']], array_map(static fn (array $c): array => [$c['scope_type'], $c['scope_id'], $c['outcome']], $why->json('data.considered')), 'no grade in the why');
        $this->assertSame(0, $this->reading($statements, 'org_designation'), 'the designation rows are not read when nobody asked for a grade');

        $show = $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk();
        $show->assertJsonPath('data.pickers.grades', [])->assertJsonPath('data.pickers.grade_list', false)->assertJsonCount(1, 'data.levels');
    }

    public function test_an_organisation_with_a_list_but_no_grade_rule_reads_no_designation_rows_either(): void
    {
        $admin = $this->msAdmin();
        $ravi = $this->staff('Ravi', 'G2');
        $this->saveList($admin);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => 6, 'notice_days' => 30]))->assertStatus(201);

        $before = $this->statements(fn () => $this->resolve($admin, $ravi)->assertJsonPath('data.source', 'organisation'));
        $this->assertSame(0, $this->reading($before, 'org_designation'));

        $this->rule($admin, 'grade', 'g2', 3, 15)->assertStatus(201);

        $after = $this->statements(fn () => $this->resolve($admin, $ravi)->assertJsonPath('data.source', 'grade'));
        $this->assertSame(1, $this->reading($after, 'org_designation'), 'once the organisation has a rule for a grade, the person\'s row is read, once');
    }

    public function test_a_save_of_the_grade_list_is_picked_up_at_once_by_the_next_answer(): void
    {
        $admin = $this->msAdmin();
        $ravi = $this->staff('Ravi', 'G2');
        $this->saveList($admin, [['grade' => 'G1'], ['grade' => 'G2']]);
        $this->rule($admin, 'grade', 'g2', 3, 15)->assertStatus(201);
        $this->resolve($admin, $ravi)->assertJsonPath('data.source', 'grade');

        // the organisation empties its list: nobody has a grade any more, and the rule reaches nobody (it is kept in the history)
        $this->saveList($admin, []);
        $this->resolve($admin, $ravi)->assertJsonPath('data.source', 'none');

        // the list comes back: the rule reaches Ravi again
        $this->saveList($admin, [['grade' => 'G1'], ['grade' => 'G2']]);
        $this->resolve($admin, $ravi)->assertJsonPath('data.source', 'grade');
    }
}
