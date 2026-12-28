<?php

namespace Tests\Feature\Talent;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\talent\talent_jobpostingcontroller;
use App\Services\People\DesignationGrades;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * D4 of the finish run (24 Dec 2026): the DESIGNATION and the GRADE a requisition is for.
 *
 * Master Setup keeps no table of designations or grades: the organisation's ladder is one policy version (`org.grades`, steps `{code, grade, designation}`), and a step is named by its
 * server-made CODE. So `talent_job_postings.designation_id` and `.grade_id` (the names the contract gave) hold a CODE of a step of the caller's own ladder, and the words are read from that
 * ladder every time. What is proved here, on the real controller in the recruitment world of BE-1 (in-memory sqlite, real tokens, two organisations):
 *   - the migration adds the two nullable columns, is safe to repeat and to run on a host that has one of them already, and its down() drops only them;
 *   - store and update accept a step of the caller's ladder and nothing else (a plain 422, nothing written): a made-up code, a code that exists only in ANOTHER organisation's ladder, any code
 *     while the organisation has no ladder, and a designation of a step that has none;
 *   - a requisition with neither behaves exactly as before (null in all four fields of the answer, no 422); a blank clears; a partial update leaves them alone;
 *   - a value the requisition already holds is kept even after the ladder lost that step, so an edit of the title is never blocked by it;
 *   - the list and the answer of a save carry the codes AND the words, the words of the caller's own ladder only, and the ladder itself (`grade_ladder`) for the form;
 *   - a host that does not have the columns yet keeps saving requisitions (nothing is written, nothing breaks).
 */
class Finish8aPostingLadderTest extends TestCase
{
    use BuildsClosureBe1World;

    private const LONG_AGO = '2020-01-01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The migration of this run, for real, on the world's table (which has neither column). */
    private function addTheColumns(): void
    {
        (require base_path('database/migrations/2027_01_29_130000_add_designation_and_grade_to_talent_job_postings.php'))->up();
    }

    /**
     * The organisation's ladder, as the screen would save it (cleaned by the area itself, so the codes are the server's): G1 Trainee, G2 Executive, G3 with no designation.
     *
     * @param  list<array{grade: string, designation: ?string}>|null  $grades
     * @return array<string, array{code: string, grade: string, designation: ?string}> the steps by grade words
     */
    private function saveLadder(int $tenant = self::ORG, ?array $grades = null): array
    {
        $grades ??= [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => null]];

        $clean = (new DesignationGradesArea())->normalise($tenant, ['grades' => $grades]);
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->where('area_key', DesignationGrades::AREA)->delete();
        (new PolicyStore())->append($tenant, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::LONG_AGO, self::LONG_AGO, null, 1);

        return array_column($clean['grades'], null, 'grade');
    }

    /** @param array<string, mixed> $body @return array{0: int, 1: array<string, mixed>} */
    private function store(array $body = [], ?int $person = null): array
    {
        return $this->send(app(talent_jobpostingcontroller::class), 'store', $person ?? $this->hr, 'POST', $body + ['title' => 'Accountant']);
    }

    /** @param array<string, mixed> $body @return array{0: int, 1: array<string, mixed>} */
    private function update(int $id, array $body, ?int $person = null): array
    {
        return $this->send(app(talent_jobpostingcontroller::class), 'update', $person ?? $this->hr, 'PUT', $body, [], (string) $id);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function listing(?int $person = null): array
    {
        return $this->send(app(talent_jobpostingcontroller::class), 'index', $person ?? $this->hr, 'GET');
    }

    private function stored(int $id): object
    {
        return DB::table('talent_job_postings')->where('id', $id)->first();
    }

    private function postings(): int
    {
        return DB::table('talent_job_postings')->count();
    }

    // ── the migration ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_migration_adds_two_nullable_code_columns_and_is_safe_to_repeat(): void
    {
        $this->assertFalse(Schema::hasColumn('talent_job_postings', 'designation_id'));
        $this->assertFalse(Schema::hasColumn('talent_job_postings', 'grade_id'));
        $existing = $this->posting(['title' => 'Before the migration']);

        $migration = require base_path('database/migrations/2027_01_29_130000_add_designation_and_grade_to_talent_job_postings.php');
        $migration->up();
        $migration->up();   // twice: nothing happens the second time

        $columns = collect(Schema::getColumns('talent_job_postings'))->keyBy('name');
        $this->assertTrue($columns['designation_id']['nullable']);
        $this->assertTrue($columns['grade_id']['nullable']);
        $this->assertNull($this->stored($existing)->designation_id, 'every requisition that exists keeps NULL');
        $this->assertNull($this->stored($existing)->grade_id);

        // the length of a ladder code (DesignationGrades::MAX_CODE) is what the column keeps; sqlite has no lengths, so the file is read
        $code = preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(base_path('database/migrations/2027_01_29_130000_add_designation_and_grade_to_talent_job_postings.php')));
        $this->assertStringContainsString('string($column, 30)', $code);
        $this->assertSame(30, DesignationGrades::MAX_CODE);
        $this->assertStringNotContainsString('->json(', $code);
        $this->assertStringNotContainsString('->foreign(', $code);

        $migration->down();
        $migration->down();   // twice: nothing happens the second time
        $this->assertFalse(Schema::hasColumn('talent_job_postings', 'designation_id'));
        $this->assertFalse(Schema::hasColumn('talent_job_postings', 'grade_id'));
        $this->assertSame('Before the migration', $this->stored($existing)->title, 'down() removed only the two columns');
    }

    public function test_the_migration_adds_only_what_is_missing_on_a_host_that_has_one_of_them(): void
    {
        Schema::table('talent_job_postings', function ($t) {
            $t->string('grade_id', 30)->nullable();
        });
        $existing = $this->posting(['grade_id' => 'g7']);

        $this->addTheColumns();

        $this->assertTrue(Schema::hasColumn('talent_job_postings', 'designation_id'));
        $this->assertSame('g7', $this->stored($existing)->grade_id, 'the column that was there is untouched, with its value');
    }

    // ── a step of the ladder is saved, in codes, and answered in words ──────────────────────────────────────────────────────────

    public function test_a_step_of_the_callers_ladder_is_saved_and_answered_in_words(): void
    {
        $this->addTheColumns();
        $steps = $this->saveLadder();

        [$status, $json] = $this->store(['grade_id' => $steps['G2']['code'], 'designation_id' => $steps['G2']['code']]);

        $this->assertSame(200, $status, json_encode($json));
        $id = (int) $json['data']['id'];
        $row = $this->stored($id);
        $this->assertSame($steps['G2']['code'], $row->grade_id);
        $this->assertSame($steps['G2']['code'], $row->designation_id);
        $this->assertSame($steps['G2']['code'], $json['data']['grade_id']);
        $this->assertSame('G2', $json['data']['grade_name']);
        $this->assertSame('Executive', $json['data']['designation_name']);
    }

    public function test_the_designation_and_the_grade_are_two_independent_fields(): void
    {
        $this->addTheColumns();
        $steps = $this->saveLadder();

        [$status, $json] = $this->store(['grade_id' => $steps['G1']['code']]);

        $this->assertSame(200, $status, json_encode($json));
        $this->assertSame('G1', $json['data']['grade_name']);
        $this->assertNull($json['data']['designation_id'], 'a grade alone does not name a designation by itself');
        $this->assertNull($json['data']['designation_name']);
    }

    public function test_a_requisition_with_neither_behaves_exactly_as_before(): void
    {
        $this->addTheColumns();
        $this->saveLadder();

        [$status, $json] = $this->store();

        $this->assertSame(200, $status, json_encode($json));
        $row = $this->stored((int) $json['data']['id']);
        $this->assertNull($row->designation_id);
        $this->assertNull($row->grade_id);
        foreach (['designation_id', 'grade_id', 'designation_name', 'grade_name'] as $key) {
            $this->assertArrayHasKey($key, $json['data']);
            $this->assertNull($json['data'][$key], $key);
        }
    }

    public function test_a_blank_value_is_no_value(): void
    {
        $this->addTheColumns();
        $this->saveLadder();

        [$status, $json] = $this->store(['grade_id' => '', 'designation_id' => null]);

        $this->assertSame(200, $status, json_encode($json));
        $this->assertNull($this->stored((int) $json['data']['id'])->grade_id);
    }

    // ── what is refused: a plain 422 and nothing written ────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function refusedValues(): array
    {
        return [
            'a made-up grade'                                 => ['grade_id', 'nope', 'Grade not found in this organisation.'],
            'a made-up designation'                           => ['designation_id', 'nope', 'Designation not found in this organisation.'],
            'a code of the OTHER organisation, as a grade'    => ['grade_id', 'other_only', 'Grade not found in this organisation.'],
            'a code of the OTHER organisation, as a designation' => ['designation_id', 'other_only', 'Designation not found in this organisation.'],
            'the words instead of the code'                   => ['grade_id', 'G2', 'Grade not found in this organisation.'],
            'a step that has no designation, as a designation' => ['designation_id', 'g3', 'Designation not found in this organisation.'],
            'a code in capitals, with outer spaces'           => ['grade_id', ' G1 ', 'Grade not found in this organisation.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedValues')]
    public function test_a_value_that_is_not_a_step_of_the_callers_ladder_is_a_422_on_store_and_writes_nothing(string $field, string $value, string $sentence): void
    {
        $this->addTheColumns();
        $this->saveLadder();
        // `other_only` is a code only the OTHER organisation holds (a real step of its real ladder)
        $this->saveLadder(self::OTHER_ORG, [['grade' => 'other_only', 'designation' => 'Other title']]);
        $this->assertSame(['other_only'], array_column(app(DesignationGrades::class)->steps(self::OTHER_ORG), 'code'));

        [$status, $json] = $this->store([$field => $value]);

        $this->assertSame(422, $status, json_encode($json));
        $this->assertSame($sentence, $json['message']);
        $this->assertSame(0, $json['status']);
        $this->assertSame(0, $this->postings(), 'nothing was written');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedValues')]
    public function test_a_value_that_is_not_a_step_of_the_callers_ladder_is_a_422_on_update_and_changes_nothing(string $field, string $value, string $sentence): void
    {
        $this->addTheColumns();
        $steps = $this->saveLadder();
        $this->saveLadder(self::OTHER_ORG, [['grade' => 'other_only', 'designation' => 'Other title']]);
        $id = $this->posting(['title' => 'Before', 'grade_id' => $steps['G1']['code']]);

        [$status, $json] = $this->update($id, [$field => $value, 'title' => 'After']);

        $this->assertSame(422, $status, json_encode($json));
        $this->assertSame($sentence, $json['message']);
        $this->assertSame('Before', $this->stored($id)->title, 'not even the other fields of the same request were written');
        $this->assertSame($steps['G1']['code'], $this->stored($id)->grade_id);
    }

    public function test_while_the_organisation_has_no_ladder_any_code_is_refused_and_a_posting_without_one_saves(): void
    {
        $this->addTheColumns();

        [$refused, $json] = $this->store(['grade_id' => 'g1']);
        [$saved] = $this->store();

        $this->assertSame(422, $refused, json_encode($json));
        $this->assertSame('Grade not found in this organisation.', $json['message']);
        $this->assertSame(200, $saved);
        $this->assertSame(1, $this->postings());
    }

    public function test_a_number_is_not_a_code(): void
    {
        $this->addTheColumns();
        $this->saveLadder();

        [$status, $json] = $this->store(['grade_id' => 7]);

        $this->assertSame(422, $status, json_encode($json));
        $this->assertSame(0, $this->postings());
    }

    // ── update ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_update_sets_clears_and_leaves_alone_only_what_it_is_told(): void
    {
        $this->addTheColumns();
        $steps = $this->saveLadder();
        $id = (int) $this->store(['grade_id' => $steps['G1']['code'], 'designation_id' => $steps['G1']['code']])[1]['data']['id'];

        // a partial update that does not mention them leaves them alone (F-69b)
        [$status] = $this->update($id, ['title' => 'Renamed']);
        $this->assertSame(200, $status);
        $this->assertSame($steps['G1']['code'], $this->stored($id)->grade_id);
        $this->assertSame($steps['G1']['code'], $this->stored($id)->designation_id);

        // a new step
        [$status] = $this->update($id, ['grade_id' => $steps['G2']['code']]);
        $this->assertSame(200, $status);
        $this->assertSame($steps['G2']['code'], $this->stored($id)->grade_id);
        $this->assertSame($steps['G1']['code'], $this->stored($id)->designation_id, 'the other field was not mentioned');

        // a blank clears one and only that one
        [$status] = $this->update($id, ['designation_id' => '']);
        $this->assertSame(200, $status);
        $this->assertNull($this->stored($id)->designation_id);
        $this->assertSame($steps['G2']['code'], $this->stored($id)->grade_id);
    }

    public function test_a_value_the_requisition_already_holds_is_kept_after_the_ladder_lost_that_step(): void
    {
        $this->addTheColumns();
        $steps = $this->saveLadder();
        $id = (int) $this->store(['grade_id' => $steps['G2']['code']])[1]['data']['id'];

        // the organisation rewrites its ladder: G2 is gone
        $this->saveLadder(self::ORG, [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G3', 'designation' => null]]);
        $this->assertNull(array_column(app(DesignationGrades::class)->steps(self::ORG), 'grade', 'code')[$steps['G2']['code']] ?? null);

        [$status, $json] = $this->update($id, ['title' => 'Edited', 'grade_id' => $steps['G2']['code']]);
        $this->assertSame(200, $status, json_encode($json));
        $this->assertSame('Edited', $this->stored($id)->title, 'an edit of anything else is not blocked by a grade nobody touched');
        $this->assertSame($steps['G2']['code'], $this->stored($id)->grade_id);

        // but changing it to another code that is not on the ladder is still refused
        [$refused] = $this->update($id, ['grade_id' => 'g9']);
        $this->assertSame(422, $refused);

        // and the list says the code and no words for it
        $row = collect($this->listing()[1]['data'])->firstWhere('id', $id);
        $this->assertSame($steps['G2']['code'], $row['grade_id']);
        $this->assertNull($row['grade_name']);
    }

    public function test_another_organisations_requisition_is_still_a_404(): void
    {
        $this->addTheColumns();
        $steps = $this->saveLadder();
        $theirs = $this->posting(['title' => 'Theirs'], self::OTHER_ORG);

        [$status] = $this->update($theirs, ['grade_id' => $steps['G1']['code']]);

        $this->assertSame(404, $status);
        $this->assertNull($this->stored($theirs)->grade_id);
    }

    // ── the list ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_carries_codes_words_and_the_ladder_and_only_the_callers_words(): void
    {
        $this->addTheColumns();
        $mine = $this->saveLadder();
        $theirs = $this->saveLadder(self::OTHER_ORG, [['grade' => 'G2', 'designation' => 'Intern'], ['grade' => 'G9', 'designation' => 'Chief']]);
        $this->assertSame($mine['G2']['code'], $theirs['G2']['code'], 'the same code means different words in two organisations');

        $myPosting = $this->posting(['title' => 'Mine', 'grade_id' => $mine['G2']['code'], 'designation_id' => $mine['G2']['code']]);
        $theirPosting = $this->posting(['title' => 'Theirs', 'grade_id' => $theirs['G2']['code'], 'designation_id' => $theirs['G2']['code']], self::OTHER_ORG);
        $plain = $this->posting(['title' => 'Plain']);

        [$status, $json] = $this->listing();

        $this->assertSame(200, $status, json_encode($json));
        $rows = collect($json['data'])->keyBy('id');
        $this->assertSame([$myPosting, $plain], $rows->keys()->sort()->values()->map(fn ($id) => (int) $id)->all(), 'only the caller\'s own requisitions');
        $this->assertSame(['G2', 'Executive'], [$rows[$myPosting]['grade_name'], $rows[$myPosting]['designation_name']], 'the words of the caller\'s ladder, not the other organisation\'s');
        $this->assertSame([null, null, null, null], [$rows[$plain]['grade_id'], $rows[$plain]['designation_id'], $rows[$plain]['grade_name'], $rows[$plain]['designation_name']]);
        $this->assertSame(array_values($mine), $json['grade_ladder'], 'the ladder itself, in order, for the form');

        [, $theirJson] = $this->listing($this->outsider);
        $theirRow = collect($theirJson['data'])->firstWhere('id', $theirPosting);
        $this->assertSame(['G2', 'Intern'], [$theirRow['grade_name'], $theirRow['designation_name']]);
    }

    public function test_the_list_of_an_organisation_with_no_ladder_has_an_empty_ladder_and_null_words(): void
    {
        $this->addTheColumns();
        $id = $this->posting(['title' => 'Plain']);

        [$status, $json] = $this->listing();

        $this->assertSame(200, $status, json_encode($json));
        $this->assertSame([], $json['grade_ladder']);
        $this->assertSame([$id], array_map(fn ($row) => (int) $row['id'], $json['data']));
        $this->assertNull($json['data'][0]['grade_name']);
    }

    // ── a host that does not have the columns yet ───────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_columns_keeps_saving_requisitions_and_the_list_still_answers(): void
    {
        $steps = $this->saveLadder();
        $this->assertFalse(Schema::hasColumn('talent_job_postings', 'grade_id'));

        [$status, $json] = $this->store(['grade_id' => $steps['G1']['code']]);
        $this->assertSame(200, $status, json_encode($json));
        $id = (int) $json['data']['id'];
        $this->assertNull($json['data']['grade_id'], 'nothing could be written, and the answer says so');
        $this->assertFalse(Schema::hasColumn('talent_job_postings', 'grade_id'), 'the controller never alters a table');

        [$status] = $this->update($id, ['title' => 'Edited', 'grade_id' => $steps['G2']['code']]);
        $this->assertSame(200, $status);
        $this->assertSame('Edited', $this->stored($id)->title);

        [, $list] = $this->listing();
        $this->assertNull($list['data'][0]['grade_id']);
        $this->assertCount(3, $list['grade_ladder']);

        // a value that is not on the ladder is refused the same way on a host with no column: one rule everywhere
        [$refused] = $this->store(['grade_id' => 'nope']);
        $this->assertSame(422, $refused);
    }
}
