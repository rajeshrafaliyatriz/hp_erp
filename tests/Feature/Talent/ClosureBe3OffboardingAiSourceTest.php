<?php

namespace Tests\Feature\Talent;

use App\Domain\AI\Examples\Sources\TalentSources;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The AI source `talent.offboarding_cases` speaks the Offboarding centre's words (24 Dec 2026; "seen, not fixed" of 23 Dec).
 *
 * It listed every exit case that was not deleted, withdrawn resignations included (the centre's lists leave them out), and its `status` argument was described as "e.g. Notice Period, Clearance,
 * Completed": "Completed" has never been a status. Two vocabularies live in the `status` and `exit_type` columns of the table (OffboardingCase): the centre's own words ("Notice Period",
 * "Clearance", "Closed"; "voluntary") and the model's, which the Employee's own resignation uses ("notice-period", "closed"; "resignation"). A withdrawn resignation is "cancelled" and is over for
 * everybody. So the source now: leaves withdrawn cases out; takes a status in either vocabulary and finds the cases of both; takes "voluntary" for the Employee's own "resignation" too; says
 * in its description the six real statuses; and gives each case's status and exit type in the centre's words, so that a count by status is not split in two.
 *
 * The query is run through the source's own definition, the way the AI Stack runs it, on in-memory tables.
 */
class ClosureBe3OffboardingAiSourceTest extends TestCase
{
    private const ORG = 6;

    private const OTHER_ORG = 7;

    protected function setUp(): void
    {
        parent::setUp();

        // the source's SQL is MariaDB's: CONCAT of a name, written for the database of record
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)));

        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->string('department')->nullable();
        });
        Schema::create('talent_offboarding_cases', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('exit_type', 30)->nullable();
            $t->string('exit_reason')->nullable();
            $t->date('notice_date')->nullable();
            $t->date('last_working_day')->nullable();
            $t->string('status', 20)->nullable();
            $t->boolean('exit_interview_done')->default(false);
            $t->timestamp('deleted_at')->nullable();
        });

        DB::table('hrms_departments')->insert(['id' => 1, 'department' => 'Engineering']);
        DB::table('tbluser')->insert([
            ['id' => 1, 'sub_institute_id' => self::ORG, 'first_name' => 'Asha', 'last_name' => 'Patel'],
            ['id' => 2, 'sub_institute_id' => self::OTHER_ORG, 'first_name' => 'Olga', 'last_name' => 'Other'],
        ]);
    }

    /** One case, in the spelling the test gives it. */
    private function exit(?string $status, ?string $type = 'voluntary', int $tenant = self::ORG, ?string $deletedAt = null): int
    {
        return (int) DB::table('talent_offboarding_cases')->insertGetId([
            'sub_institute_id' => $tenant, 'employee_id' => $tenant === self::ORG ? 1 : 2, 'department_id' => 1, 'exit_type' => $type, 'exit_reason' => 'Better Opportunity',
            'last_working_day' => '2026-12-31', 'status' => $status, 'deleted_at' => $deletedAt,
        ]);
    }

    /** @return array<string, mixed> */
    private function definition(): array
    {
        foreach ((new TalentSources())->definitions() as $definition) {
            if ($definition['name'] === 'talent.offboarding_cases') {
                return $definition;
            }
        }

        $this->fail('the source talent.offboarding_cases is not defined');
    }

    private function scope(bool $admin = true, int $tenant = self::ORG): AiRequestScope
    {
        return new AiRequestScope(1, $admin ? 'admin' : 'employee', $tenant, [$tenant], 1, null, $admin, false);
    }

    /**
     * What the source gives for the arguments, as plain rows.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $arguments = [], ?AiRequestScope $scope = null): array
    {
        return array_map(fn ($row) => (array) $row, ($this->definition()['query'])($scope ?? $this->scope(), $arguments)->get()->all());
    }

    /** @return array<int, int> the ids of the cases, ascending */
    private function ids(array $rows): array
    {
        $ids = array_map(fn (array $row) => (int) $row['case_id'], $rows);
        sort($ids);

        return $ids;
    }

    /* ------------------------------------------------------------------ withdrawn cases are left out */

    public function test_a_withdrawn_resignation_is_not_listed(): void
    {
        $open = $this->exit('Notice Period');
        $mine = $this->exit('notice-period', 'resignation');
        $none = $this->exit(null);
        $closed = $this->exit('closed');
        $withdrawn = $this->exit('cancelled', 'resignation');

        $listed = $this->ids($this->rows());

        $this->assertSame([$open, $mine, $none, $closed], $listed);
        $this->assertNotContains($withdrawn, $listed, 'a withdrawn resignation is over for everybody and is in nobody\'s list');
    }

    public function test_a_withdrawn_resignation_is_not_listed_even_when_asked_for_by_its_status(): void
    {
        $this->exit('cancelled', 'resignation');
        $this->exit('Notice Period');

        $this->assertSame([], $this->rows(['status' => 'cancelled']));
        $this->assertSame([], $this->rows(['status' => 'Cancelled']));
    }

    public function test_a_case_that_was_deleted_and_a_case_of_another_organisation_are_still_not_listed(): void
    {
        $listed = $this->exit('Notice Period');
        $this->exit('Notice Period', 'voluntary', self::ORG, '2026-12-01 10:00:00');
        $this->exit('Notice Period', 'voluntary', self::OTHER_ORG);

        $this->assertSame([$listed], $this->ids($this->rows()));
        $this->assertSame([$listed], $this->ids($this->rows(['status' => 'Notice Period'])));
    }

    public function test_a_person_who_is_not_an_administrator_gets_no_rows_as_before(): void
    {
        $this->exit('Notice Period');

        $this->assertSame([], $this->rows([], $this->scope(false)));
    }

    /* ------------------------------------------------------------------ the status argument takes the real words, in either vocabulary */

    /** @return array<string, array{0: string, 1: list<string>}> what is asked for, and the stored words of the cases it finds */
    public static function statusesAskedFor(): array
    {
        return [
            'Resignation Submitted'                  => ['Resignation Submitted', ['initiated']],
            'Notice Period'                          => ['Notice Period', ['Notice Period', 'notice-period']],
            'Clearance'                              => ['Clearance', ['Clearance', 'clearance']],
            'Exit Interview'                         => ['Exit Interview', ['Exit Interview', 'exit-interview']],
            'Awaiting F&F'                           => ['Awaiting F&F', ['Awaiting F&F', 'awaiting-fnf']],
            'Closed'                                 => ['Closed', ['Closed', 'closed']],
            'the model\'s own word, notice-period'   => ['notice-period', ['Notice Period', 'notice-period']],
            'the model\'s own word, initiated'       => ['initiated', ['initiated']],
            'the model\'s own word, awaiting-fnf'    => ['awaiting-fnf', ['Awaiting F&F', 'awaiting-fnf']],
            'the model\'s own word, closed'          => ['closed', ['Closed', 'closed']],
        ];
    }

    /** @param list<string> $found */
    #[\PHPUnit\Framework\Attributes\DataProvider('statusesAskedFor')]
    public function test_a_status_is_found_in_the_centres_words_and_in_the_models(string $asked, array $found): void
    {
        $everyStored = ['initiated', 'Notice Period', 'notice-period', 'Clearance', 'clearance', 'Exit Interview', 'exit-interview', 'Awaiting F&F', 'awaiting-fnf', 'Closed', 'closed', 'cancelled'];
        $idOf = [];
        foreach ($everyStored as $stored) {
            $idOf[$stored] = $this->exit($stored);
        }
        $expected = array_map(fn (string $stored) => $idOf[$stored], $found);
        sort($expected);

        $this->assertSame($expected, $this->ids($this->rows(['status' => $asked])), 'status ' . $asked);
    }

    public function test_the_description_of_the_status_argument_lists_the_six_real_statuses_and_not_the_old_word(): void
    {
        $status = collect($this->definition()['arguments'])->firstWhere('key', 'status');

        $this->assertNotNull($status);
        foreach (['Resignation Submitted', 'Notice Period', 'Clearance', 'Exit Interview', 'Awaiting F&F', 'Closed'] as $word) {
            $this->assertStringContainsString($word, $status['description'], $word . ' is a status the centre uses');
        }
        $this->assertStringNotContainsString('Completed', $status['description'], '"Completed" has never been a status');
        $this->assertStringContainsString('withdrawn', strtolower($this->definition()['description']), 'the source says that withdrawn resignations are left out');
    }

    public function test_every_status_the_description_names_is_a_word_the_source_gives_back(): void
    {
        foreach (['initiated', 'notice-period', 'clearance', 'exit-interview', 'awaiting-fnf', 'closed'] as $stored) {
            $this->exit($stored);
        }
        $this->exit(null);

        $given = array_unique(array_column($this->rows(), 'status'));
        sort($given);
        $description = collect($this->definition()['arguments'])->firstWhere('key', 'status')['description'];

        $this->assertSame(['Awaiting F&F', 'Clearance', 'Closed', 'Exit Interview', 'Notice Period', 'Resignation Submitted'], $given, 'one vocabulary, whoever opened the case; an empty status reads as a submitted resignation');
        foreach ($given as $word) {
            $this->assertStringContainsString($word, $description);
        }
    }

    /* ------------------------------------------------------------------ the exit type */

    public function test_a_voluntary_exit_is_found_whether_the_centre_or_the_employee_opened_it(): void
    {
        $centre = $this->exit('Notice Period', 'voluntary');
        $employee = $this->exit('notice-period', 'resignation');
        $involuntary = $this->exit('Notice Period', 'involuntary');
        $termination = $this->exit('Notice Period', 'termination');

        $this->assertSame([$centre, $employee], $this->ids($this->rows(['exit_type' => 'voluntary'])));
        $this->assertSame([$centre, $employee], $this->ids($this->rows(['exit_type' => 'Voluntary'])));
        $this->assertSame([$involuntary], $this->ids($this->rows(['exit_type' => 'involuntary'])));
        $this->assertSame([$termination], $this->ids($this->rows(['exit_type' => 'termination'])));
    }

    public function test_the_exit_type_comes_out_in_the_centres_words(): void
    {
        $this->exit('Notice Period', 'voluntary');
        $this->exit('notice-period', 'resignation');
        $this->exit('Notice Period', null);
        $this->exit('Notice Period', 'involuntary');

        $types = array_column($this->rows(), 'exit_type');
        sort($types);

        $this->assertSame(['involuntary', 'voluntary', 'voluntary', 'voluntary'], $types);
    }

    public function test_the_rest_of_each_row_is_as_it_was(): void
    {
        $this->exit('Notice Period');

        $row = $this->rows()[0];

        $this->assertSame(['case_id', 'employee', 'department', 'exit_type', 'exit_reason', 'notice_date', 'last_working_day', 'status', 'exit_interview_done'], array_keys($row));
        $this->assertSame('Asha Patel', $row['employee']);
        $this->assertSame('Engineering', $row['department']);
        $this->assertSame('Better Opportunity', $row['exit_reason']);
        $this->assertSame('2026-12-31', $row['last_working_day']);
    }
}
