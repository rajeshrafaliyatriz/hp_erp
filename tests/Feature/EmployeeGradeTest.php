<?php

namespace Tests\Feature;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\People\DesignationGrades;
use App\Services\People\ProbationNoticePolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * A GRADE ON THE EMPLOYEE (S1, 30 Dec 2026, item D of the week plan): the Employee Directory can give a person a step of the organisation's own ladder (Master Setup > Designations and grades)
 * when HR adds or edits them. It is written where the readers already look, the `level` of the person's first `org_designation` row, so Probation and notice (the only reader of a grade today) answers
 * differently for that person and for nobody else. No column is added anywhere.
 *
 * The people are those of BuildsRolePermissionsWorld, organisation 9701: a1 administrator, h1 HR manager, e1 and e2 plain employees (the grade is given to e2, id 5), t1 and i1 other staff, p1 a person
 * nobody touches; organisation 9702: a2 administrator and e3 (id 12), which has no ladder. The requests go through the real routes and middleware.
 */
class EmployeeGradeTest extends TestCase
{
    use BuildsRolePermissionsWorld;

    /** @var array<string,string> */
    private array $tokens = [];

    /** @var array<int,array<string,mixed>> */
    private array $events = [];

    private const DAY = '2026-12-30';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRolePermissionsWorld();

        Schema::create('org_designation', function (Blueprint $t) {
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

        // what the directory's own read (ProfileVisibility) asks for
        Schema::create('user_preferences', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->string('pref_value')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });

        $store = new PolicyStore();
        $clean = (new DesignationGradesArea())->normalise(self::T, ['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']]]);
        $store->append(self::T, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2020-01-01', '2020-01-01', null, 1);
        // Probation and notice: 6 months for the organisation, 3 months and 45 days of notice for a G2
        $store->append(self::T, ProbationNoticePolicy::AREA, Scope::ORGANISATION, '', Version::SET, ['probation_months' => 6, 'notice_days' => 30], '2020-01-01', '2020-01-01', null, 1);
        $store->append(self::T, ProbationNoticePolicy::AREA, Scope::GRADE, 'g2', Version::SET, ['probation_months' => 3, 'notice_days' => 45], '2020-01-01', '2020-01-01', null, 1);
    }

    // ── helpers ──────────────────────────────────────────────────────────────────

    /** @return array<int, array{probation_months: ?int, notice_days: int, source: string}> what the real engine says about every person of organisation 9701, by id */
    private function answers(): array
    {
        $out = [];
        foreach (DB::table('tbluser')->where('sub_institute_id', self::T)->orderBy('id')->pluck('id') as $id) {
            $out[(int) $id] = (new ProbationNoticePolicy())->forPerson(self::T, (int) $id, self::DAY);
        }

        return $out;
    }

    /** @return list<int> the ids whose answer differs */
    private function differing(array $before, array $after): array
    {
        return array_values(array_keys(array_filter($after, fn ($row, $id) => $row !== $before[$id], ARRAY_FILTER_USE_BOTH)));
    }

    private function rows(int $user): array
    {
        return DB::table('org_designation')->where('user_id', $user)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function save(string $who, int $id, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->asPerson($who, 'PUT', '/api/employees-management/' . $id, $body);
    }

    // ── what a grade does, and to whom ───────────────────────────────────────────

    public function test_hr_gives_a_grade_and_only_that_persons_probation_and_notice_change(): void
    {
        $before = $this->answers();
        $this->assertSame(['probation_months' => 6, 'notice_days' => 30, 'source' => 'organisation'], $before[5], 'before: the organisation\'s rule');
        $this->assertSame($before[4], $before[5], 'nobody has a grade yet');

        $this->save('h1', 5, ['grade' => 'g2'])->assertOk()->assertJsonPath('data.grade_code', 'g2')->assertJsonPath('data.grade_text', 'G2');

        $after = $this->answers();
        $this->assertSame(['probation_months' => 3, 'notice_days' => 45, 'source' => 'grade'], $after[5], 'after: the rule of the G2 grade');
        $this->assertSame([5], $this->differing($before, $after), 'exactly one person\'s answer differs; every other row of the organisation is the same');

        $rows = $this->rows(5);
        $this->assertCount(1, $rows, 'one row for the person');
        $this->assertSame('G2', $rows[0]['level'], 'the words of the step, as the offer and a promotion write them');
        $this->assertSame(self::T, (int) $rows[0]['sub_institute_id']);
        $this->assertSame(0, DB::table('org_designation')->where('user_id', '!=', 5)->count(), 'no other person got a row');
    }

    public function test_the_grade_reads_back_and_only_hr_and_administrators_see_the_ladder_and_the_grade(): void
    {
        $this->save('a1', 5, ['grade' => 'g3'])->assertOk();

        $show = $this->asPerson('h1', 'GET', '/api/employees-management/5')->assertOk();
        $show->assertJsonPath('data.grade_code', 'g3')->assertJsonPath('data.grade_text', 'G3');

        $grades = $this->asPerson('h1', 'GET', '/api/employees-management/reference-data')->assertOk()->json('data.grades');
        $this->assertSame([['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive'], ['code' => 'g3', 'grade' => 'G3', 'designation' => 'Manager']], $grades);

        // a plain employee is handed neither the ladder nor anybody's grade
        $this->assertSame([], $this->asPerson('e1', 'GET', '/api/employees-management/reference-data')->assertOk()->json('data.grades'));
        $this->assertArrayNotHasKey('grade_code', $this->asPerson('e1', 'GET', '/api/employees-management/5')->assertOk()->json('data'));
    }

    public function test_a_grade_that_is_not_on_the_list_is_refused_and_nothing_is_written(): void
    {
        $before = $this->answers();

        $this->save('h1', 5, ['grade' => 'g9'])->assertStatus(422)->assertJsonPath('message', 'That grade is not on your list.')->assertJsonPath('errors.grade.0', 'That grade is not on your list.');
        $this->save('h1', 5, ['grade' => 'G2'])->assertStatus(422);    // the words are not a code: only a code of the ladder is accepted

        $this->assertSame([], $this->rows(5));
        $this->assertSame([], $this->eventsOf('employee.grade_changed'));
        $this->assertSame($before, $this->answers());
    }

    public function test_an_organisation_with_no_list_cannot_give_a_grade(): void
    {
        $this->asPerson('a2', 'PUT', '/api/employees-management/12', ['grade' => 'g2'])->assertStatus(422)
            ->assertJsonPath('message', 'Your organisation has no grade list yet. Ask HR to set it up in Master Setup > Designations and grades.');

        $this->assertSame([], $this->rows(12));
        $this->assertSame([], $this->asPerson('a2', 'GET', '/api/employees-management/reference-data')->assertOk()->json('data.grades'), 'no list: nothing to choose from');
        // clearing a grade nobody has is not an error
        $this->asPerson('a2', 'PUT', '/api/employees-management/12', ['grade' => null])->assertOk();
    }

    public function test_a_person_of_another_organisation_is_not_found_and_an_employee_may_not_try(): void
    {
        $this->save('h1', 12, ['grade' => 'g2'])->assertStatus(404);
        $this->assertSame([], $this->rows(12));

        $this->save('e1', 5, ['grade' => 'g2'])->assertStatus(403);
        $this->save('t1', 5, ['grade' => 'g2'])->assertStatus(403);
        $this->assertSame([], $this->rows(5));
        $this->assertSame([], $this->eventsOf('employee.grade_changed'));
    }

    // ── the row, the audit entry, the second click ────────────────────────────────

    public function test_the_same_grade_twice_is_one_row_and_one_audit_entry(): void
    {
        $this->save('h1', 5, ['grade' => 'g2'])->assertOk();
        $firstStamp = DB::table('org_designation')->where('user_id', 5)->value('updated_at');
        $this->save('h1', 5, ['grade' => 'g2'])->assertOk();
        $this->save('h1', 5, ['grade' => 'g2', 'mobile' => '9000000001'])->assertOk();

        $this->assertCount(1, $this->rows(5), 'two clicks, one row');
        $this->assertSame($firstStamp, DB::table('org_designation')->where('user_id', 5)->value('updated_at'), 'a save that changes nothing writes nothing');
        $entries = $this->eventsOf('employee.grade_changed');
        $this->assertCount(1, $entries, 'one audit entry, for the one change');
        $this->assertSame(5, $entries[0]['entityId']);
        $this->assertSame(2, $entries[0]['actorId'], 'who did it comes from the token, not the request');
        $this->assertSame([['grade' => null], ['grade' => 'G2']], [$this->changedField($entries[0], 'old'), $this->changedField($entries[0], 'new')]);
    }

    public function test_changing_then_clearing_a_grade_keeps_one_row_and_audits_each_change(): void
    {
        $this->save('h1', 5, ['grade' => 'g2'])->assertOk();
        $this->save('h1', 5, ['grade' => 'g3'])->assertOk();
        $this->assertSame('G3', $this->rows(5)[0]['level']);
        $this->assertSame(['probation_months' => 6, 'notice_days' => 30, 'source' => 'organisation'], $this->answers()[5], 'G3 has no rule of its own: the organisation\'s');

        $this->save('h1', 5, ['grade' => null])->assertOk()->assertJsonPath('data.grade_code', null);
        $this->save('h1', 5, ['grade' => ''])->assertOk();    // clearing twice is not another change

        $this->assertCount(1, $this->rows(5));
        $this->assertSame('', $this->rows(5)[0]['level']);
        $entries = $this->eventsOf('employee.grade_changed');
        $this->assertCount(3, $entries, 'none to G2, G2 to G3, G3 to none');
        $this->assertSame(['G2', 'G3'], [$this->changedField($entries[1], 'old')['grade'], $this->changedField($entries[1], 'new')['grade']]);
        $this->assertSame(['G3', null], [$this->changedField($entries[2], 'old')['grade'], $this->changedField($entries[2], 'new')['grade']]);
    }

    public function test_a_grade_is_written_on_the_persons_existing_row_and_the_word_null_is_no_grade(): void
    {
        DB::table('org_designation')->insert(['user_id' => 5, 'sub_institute_id' => self::T, 'designation' => 'Analyst', 'level' => 'NULL', 'branch' => 'Pune']);
        DB::table('org_designation')->insert(['user_id' => 4, 'sub_institute_id' => self::T, 'designation' => 'Clerk', 'level' => 'g1 ', 'branch' => 'Pune']);

        $this->asPerson('h1', 'GET', '/api/employees-management/5')->assertOk()->assertJsonPath('data.grade_code', null)->assertJsonPath('data.grade_text', null);
        $this->asPerson('h1', 'GET', '/api/employees-management/4')->assertOk()->assertJsonPath('data.grade_code', 'g1')->assertJsonPath('data.grade_text', 'g1');

        $this->save('h1', 5, ['grade' => 'g2'])->assertOk();

        $rows = $this->rows(5);
        $this->assertCount(1, $rows, 'the existing row is used, not a second one');
        $this->assertSame(['Analyst', 'G2', 'Pune'], [$rows[0]['designation'], $rows[0]['level'], $rows[0]['branch']], 'only the level changed');
        $this->assertSame('g1 ', $this->rows(4)[0]['level'], 'somebody else\'s row is untouched');
        $this->assertCount(1, $this->eventsOf('employee.grade_changed'), 'one entry: only the change that was made');
    }

    public function test_a_text_that_is_on_no_step_is_shown_and_only_replaced_when_a_grade_is_chosen(): void
    {
        DB::table('org_designation')->insert(['user_id' => 5, 'sub_institute_id' => self::T, 'designation' => '', 'level' => 'Senior', 'branch' => 'Main']);

        $this->asPerson('h1', 'GET', '/api/employees-management/5')->assertOk()->assertJsonPath('data.grade_code', null)->assertJsonPath('data.grade_text', 'Senior');

        // a save that does not mention the grade leaves "Senior" alone
        $this->save('h1', 5, ['mobile' => '9000000002'])->assertOk();
        $this->assertSame('Senior', $this->rows(5)[0]['level']);
        $this->assertSame([], $this->eventsOf('employee.grade_changed'));

        $this->save('h1', 5, ['grade' => 'g1'])->assertOk();
        $this->assertSame('G1', $this->rows(5)[0]['level']);
        $entries = $this->eventsOf('employee.grade_changed');
        $this->assertSame('Senior', $this->changedField($entries[0], 'old')['grade'], 'the log says what was really there');
    }

    // ── a new person ─────────────────────────────────────────────────────────────

    private function newPerson(array $more = []): array
    {
        return $more + ['first_name' => 'Brand', 'last_name' => 'New', 'email' => 'brandnew@example.test', 'user_profile_id' => 804];
    }

    public function test_a_new_person_can_be_created_with_a_grade_and_a_bad_grade_creates_nobody(): void
    {
        $people = DB::table('tbluser')->count();

        $this->asPerson('h1', 'POST', '/api/employees-management', $this->newPerson(['grade' => 'g9']))->assertStatus(422)->assertJsonPath('message', 'That grade is not on your list.');
        $this->assertSame($people, DB::table('tbluser')->count(), 'nobody was created, not even half');
        $this->assertSame(0, DB::table('org_designation')->count());

        $made = $this->asPerson('h1', 'POST', '/api/employees-management', $this->newPerson(['grade' => 'g2']))->assertStatus(201)->assertJsonPath('data.grade_saved', true);
        $id = (int) $made->json('data.id');

        $this->assertSame($people + 1, DB::table('tbluser')->count());
        $this->assertSame(['G2'], array_column($this->rows($id), 'level'));
        $this->assertSame(['probation_months' => 3, 'notice_days' => 45, 'source' => 'grade'], (new ProbationNoticePolicy())->forPerson(self::T, $id, self::DAY));
        $this->assertCount(1, $this->eventsOf('employee.grade_changed'));

        // and a new person without one gets no row at all
        $plain = $this->asPerson('h1', 'POST', '/api/employees-management', $this->newPerson(['email' => 'second@example.test']))->assertStatus(201);
        $this->assertSame([], $this->rows((int) $plain->json('data.id')));
    }

    public function test_the_reader_every_module_uses_reads_what_this_writes(): void
    {
        // the reader every module uses (DbSubjectFacts) takes the FIRST non-deleted row and turns its words into the step's code: what this endpoint wrote
        $this->save('h1', 5, ['grade' => 'g2'])->assertOk();
        $this->save('a1', 4, ['grade' => 'g1'])->assertOk();

        $facts = new \App\Domain\MasterSetup\DbSubjectFacts();
        $this->assertSame([5 => 'g2', 4 => 'g1'], $facts->grades(self::T, [5, 4, 6]));
    }

    // ── the other places that say or write a grade must agree with the Grade box ──

    public function test_the_hire_terms_panel_says_the_same_grade_as_the_grade_box_and_never_the_word_null(): void
    {
        DB::table('org_designation')->insert([
            ['user_id' => 4, 'sub_institute_id' => self::T, 'designation' => 'Clerk', 'level' => 'g1 ', 'branch' => 'Main'],
            ['user_id' => 5, 'sub_institute_id' => self::T, 'designation' => 'Analyst', 'level' => 'NULL', 'branch' => 'Main'],
            ['user_id' => 6, 'sub_institute_id' => self::T, 'designation' => 'Head', 'level' => 'Board of Director', 'branch' => 'Main'],
        ]);

        // the panel next to the Grade box in the Edit drawer (and on the Salary structure and Onboarding screens)
        $this->asPerson('h1', 'GET', '/api/employees-management/4/hire-terms')->assertOk()->assertJsonPath('data.grade', 'G1');
        $this->asPerson('h1', 'GET', '/api/employees-management/5/hire-terms')->assertOk()->assertJsonPath('data.grade', null);
        $this->asPerson('h1', 'GET', '/api/employees-management/6/hire-terms')->assertOk()->assertJsonPath('data.grade', 'Board of Director');
        $this->asPerson('h1', 'GET', '/api/employees-management/7/hire-terms')->assertOk()->assertJsonPath('data.grade', null);   // no row at all

        // and it follows a save
        $this->save('h1', 5, ['grade' => 'g2'])->assertOk();
        $this->asPerson('h1', 'GET', '/api/employees-management/5/hire-terms')->assertOk()->assertJsonPath('data.grade', 'G2');
    }

    public function test_a_promotion_writes_the_row_every_reader_reads_and_nothing_else(): void
    {
        $grades = new \App\Services\People\EmployeeGrade();
        $row = fn (int $user, string $level, ?string $deleted = null, int $org = self::T) => ['user_id' => $user, 'sub_institute_id' => $org, 'designation' => 'Old', 'level' => $level, 'branch' => 'Pune', 'deleted_at' => $deleted];
        DB::table('org_designation')->insert([
            $row(5, 'G1', '2026-01-01 00:00:00'), $row(5, 'G1'),     // 5: the first row is deleted, a live row follows
            $row(4, 'G1', '2026-01-01 00:00:00'),                    // 4: only a deleted row
            $row(7, 'G1'), $row(7, 'G2'),                            // 7: two live rows
            $row(5, 'G3', null, self::OTHER),                        // somebody of another organisation with the same number
        ]);
        $before = DB::table('org_designation')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        DB::transaction(function () use ($grades) {
            $grades->placeOnRow(self::T, 5, 'Senior Analyst', 'G3');
            $grades->placeOnRow(self::T, 4, 'Analyst', 'G2');
            $grades->placeOnRow(self::T, 7, 'Lead', 'G3');
            $grades->placeOnRow(self::T, 6, 'New hire', null);
        });

        $after = DB::table('org_designation')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertSame($before[0], $after[0], '5\'s deleted row is left alone');
        $this->assertSame(['Senior Analyst', 'G3'], [$after[1]['designation'], $after[1]['level']], '5\'s LIVE row is the one promoted');
        $this->assertSame($before[2], $after[2], '4\'s deleted row is left alone');
        $this->assertSame(['Lead', 'G3'], [$after[3]['designation'], $after[3]['level']], '7\'s lowest live row');
        $this->assertSame($before[4], $after[4], '7\'s second row is left alone');
        $this->assertSame($before[5], $after[5], 'another organisation\'s row of the same number is never touched');

        $this->assertCount(8, $after, 'two new rows: 4 had only a deleted one, 6 had none');
        $this->assertSame(['Analyst', 'G2', 'Main'], [$after[6]['designation'], $after[6]['level'], $after[6]['branch']]);
        $this->assertSame(['New hire', '', 'Main'], [$after[7]['designation'], $after[7]['level'], $after[7]['branch']], 'no grade words: an empty level, never a NULL in a NOT NULL column');

        // and the readers see what the promotion wrote
        $read = (new \App\Domain\MasterSetup\DbSubjectFacts())->grades(self::T, [5, 4, 7, 6]);
        ksort($read);
        $this->assertSame([4 => 'g2', 5 => 'g3', 7 => 'g3'], $read, 'person 6 holds no grade (no words)');
    }

    public function test_the_promotion_goes_through_the_one_row_writer_not_its_own_query(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Controllers/Api/Mobility/MobilityPromotionController.php'));

        $this->assertStringContainsString('placeOnRow(', $source);
        $this->assertStringNotContainsString("DB::table('org_designation')", $source, 'a second way of picking the row is how a promotion landed on a row no module reads');
    }

    // ── small helpers over the recorded audit events ─────────────────────────────

    /** @return array<string,mixed> `{"grade": the old or the new value, as the log shows it}` of the first change of an entry */
    private function changedField(array $event, string $which): array
    {
        $change = $event['payload']['changes'][0] ?? [];

        return [($change['field_key'] ?? 'grade') => $change[$which . '_display'] ?? null];
    }
}
