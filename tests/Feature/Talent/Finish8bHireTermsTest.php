<?php

namespace Tests\Feature\Talent;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\HRMS\EmployeeFactory;
use App\Services\People\DesignationGrades;
use App\Services\Talent\HireTerms;
use App\Services\Talent\OfferAcceptanceService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * D6 of the finish run (24 Dec 2026): what a hire carries (employment type, designation, grade, CTC) stays with the new employee.
 *
 * The world is hand-built (the pattern of OfferAcceptanceManagerTest): the real OfferAcceptanceService and the real HireTerms on in-memory tables, with the employee creator replaced by one that really
 * inserts the person (so there is a row to write onto) and remembers what it was asked to create. The two migrations of D6 are the real files, run on the world's tables.
 *
 * What is proved: the migrations (additive, repeatable, MariaDB 10.1 rules); the reading of the offer's free-text salary (one plain number or nothing); the three parts written for a NEW employee and
 * only for one; a second acceptance and a second run change nothing; one part failing leaves the others and the hire; a host without the migrations simply skips; and the amount reaches no log
 * line, no event payload, no answer, and no row of payroll's `employee_salary_structures`.
 */
class Finish8bHireTermsTest extends TestCase
{
    private const TENANT = 6401;

    private const OTHER_TENANT = 6402;

    private const OFFER = 1;

    private const SALARY = '800000';

    private const COLUMN_MIGRATION = '2027_01_29_140000_add_employment_type_to_tbluser.php';

    private const TABLE_MIGRATION = '2027_01_29_140100_create_hrms_employee_ctc_table.php';

    private object $factory;

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> every log line written during the test: level, message, context */
    private array $logged = [];

    /** @var array<string, array{code: string, grade: string, designation: ?string}> the steps of the ladder by grade words */
    private array $ladder = [];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedTinyInteger('status')->default(1);
            $t->softDeletes();
        });
        Schema::create('talent_offer_acceptances', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear')->nullable();
            $t->unsignedBigInteger('offer_id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('decision')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decided_via')->nullable();
            $t->unsignedBigInteger('accepted_employee_id')->nullable();
            $t->string('candidate_email')->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('role_key')->nullable();
        });
        Schema::create('talent_job_postings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('hiring_manager_id')->nullable();
            $t->string('employment_type')->nullable();
            $t->string('designation_id', 30)->nullable();
            $t->string('grade_id', 30)->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->softDeletes();
        });
        // as the real migration makes it: the three words are NOT NULL
        Schema::create('org_designation', function ($t) {
            $t->id();
            $t->string('branch');
            $t->string('level');
            $t->unsignedBigInteger('user_id');
            $t->string('designation');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // payroll's own table: this work must never write to it
        Schema::create('employee_salary_structures', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('employee_id');
            $t->text('employee_salary_data')->nullable();
            $t->string('year', 4);
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamps();
            $t->softDeletes();
        });
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        DB::table('tbluserprofilemaster')->insert(['id' => 7, 'sub_institute_id' => self::TENANT, 'role_key' => 'employee']);
        DB::table('talent_job_applications')->insert(['id' => 1, 'sub_institute_id' => self::TENANT, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'asha@example.test', 'mobile' => '9999999999', 'status' => 'Offered']);

        $this->ladder = $this->saveLadder();

        $this->factory = new class extends EmployeeFactory {
            /** @var list<array{0: int, 1: int, 2: array<string, mixed>, 3: array<string, mixed>}> */
            public array $created = [];

            public ?int $existingEmployee = null;

            public function __construct() {}

            public function findByEmail(int $tenantId, ?string $email): ?int
            {
                return $this->existingEmployee;
            }

            public function create(int $tenantId, int $actorId, array $attributes, array $options = []): int
            {
                $this->created[] = [$tenantId, $actorId, $attributes, $options];

                return (int) DB::table('tbluser')->insertGetId(['sub_institute_id' => $tenantId, 'first_name' => $attributes['first_name'] ?? null, 'email' => $attributes['email'] ?? null, 'status' => 1]);
            }

            public function issueInvite(?string $email, ?int $tenantId = null, string $purpose = 'invite'): array
            {
                return ['delivered' => 'none', 'link' => null, 'error' => null, 'expires_hours' => 0, 'sent' => false];
            }
        };

        Event::listen(MessageLogged::class, function (MessageLogged $line) {
            $this->logged[] = [$line->level, $line->message, $line->context];
        });
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The organisation's ladder as the screen would save it (cleaned by the area, so the codes are the server's): G1 Trainee, G2 Executive, G3 with no designation. @return array<string, array{code: string, grade: string, designation: ?string}> */
    private function saveLadder(int $tenant = self::TENANT): array
    {
        $clean = (new DesignationGradesArea())->normalise($tenant, ['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => null]]]);
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->where('area_key', DesignationGrades::AREA)->delete();
        (new PolicyStore())->append($tenant, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2020-01-01', '2020-01-01', null, 1);

        return array_column($clean['grades'], null, 'grade');
    }

    private function migrate(): void
    {
        (require base_path('database/migrations/' . self::COLUMN_MIGRATION))->up();
        (require base_path('database/migrations/' . self::TABLE_MIGRATION))->up();
    }

    /** @param array<string, mixed> $over */
    private function posting(array $over = []): object
    {
        DB::table('talent_job_postings')->where('id', 1)->delete();
        DB::table('talent_job_postings')->insert($over + [
            'id' => 1, 'sub_institute_id' => self::TENANT, 'department_id' => 4, 'title' => 'Full Stack Developer', 'employment_type' => 'Full-Time',
            'designation_id' => $this->ladder['G2']['code'], 'grade_id' => $this->ladder['G2']['code'],
        ]);

        return DB::table('talent_job_postings')->where('id', 1)->first();
    }

    /** @param array<string, mixed> $over */
    private function offer(array $over = []): object
    {
        return (object) ($over + ['id' => self::OFFER, 'application_id' => 1, 'job_id' => 1, 'status' => 'sent', 'start_date' => '2026-12-15', 'reportmanager' => null, 'salary' => self::SALARY]);
    }

    /** @return array<string, mixed> */
    private function accept(?object $offer = null, ?int $actor = 28): array
    {
        return (new OfferAcceptanceService($this->factory))->accept($offer ?? $this->offer(), self::TENANT, '2026', $actor, 'hr');
    }

    private function newPerson(string $name = 'Newcomer'): int
    {
        return (int) DB::table('tbluser')->insertGetId(['sub_institute_id' => self::TENANT, 'first_name' => $name, 'email' => strtolower($name) . '@example.test', 'status' => 1]);
    }

    /** @return array<string, mixed>|null */
    private function ctcRow(): ?array
    {
        $row = DB::table('hrms_employee_ctc')->orderBy('id')->first();

        return $row ? (array) $row : null;
    }

    private function everythingLogged(): string
    {
        return json_encode($this->logged, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
    }

    // ── the migrations ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_column_migration_adds_one_nullable_column_and_is_safe_to_repeat(): void
    {
        DB::table('tbluser')->insert(['sub_institute_id' => self::TENANT, 'first_name' => 'Existing', 'email' => 'existing@example.test']);
        $this->assertFalse(Schema::hasColumn('tbluser', 'employment_type'));

        $migration = require base_path('database/migrations/' . self::COLUMN_MIGRATION);
        $migration->up();
        $migration->up();   // twice: nothing happens the second time

        $column = collect(Schema::getColumns('tbluser'))->firstWhere('name', 'employment_type');
        $this->assertNotNull($column);
        $this->assertTrue($column['nullable']);
        $this->assertNull(DB::table('tbluser')->value('employment_type'), 'everybody who exists reads "not recorded"');

        $migration->down();
        $migration->down();   // twice: nothing happens the second time
        $this->assertFalse(Schema::hasColumn('tbluser', 'employment_type'));
        $this->assertSame(1, DB::table('tbluser')->count(), 'down() removed only the column');
    }

    public function test_the_table_migration_makes_the_table_once_with_a_unique_offer_and_down_drops_only_it(): void
    {
        $migration = require base_path('database/migrations/' . self::TABLE_MIGRATION);
        $migration->up();
        $migration->up();   // twice: nothing happens the second time

        $this->assertSame(
            ['id', 'sub_institute_id', 'employee_id', 'ctc', 'ctc_text', 'currency', 'period', 'effective_from', 'source_offer_id', 'created_by', 'created_at', 'updated_at'],
            Schema::getColumnListing('hrms_employee_ctc')
        );
        foreach (Schema::getColumns('hrms_employee_ctc') as $column) {
            $this->assertTrue($column['auto_increment'] || $column['nullable'], $column['name'] . ' is nullable (the MariaDB 10.1 rule of this run)');
        }
        $unique = collect(Schema::getIndexes('hrms_employee_ctc'))->firstWhere('name', 'hrmsctc_offer_unique');
        $this->assertNotNull($unique);
        $this->assertTrue($unique['unique']);
        $this->assertSame(['source_offer_id'], $unique['columns']);

        DB::table('hrms_employee_ctc')->insert(['sub_institute_id' => self::TENANT, 'employee_id' => 1, 'source_offer_id' => 9]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        try {
            DB::table('hrms_employee_ctc')->insert(['sub_institute_id' => self::TENANT, 'employee_id' => 2, 'source_offer_id' => 9]);
        } finally {
            $migration->down();
            $migration->down();   // twice: nothing happens the second time
            $this->assertFalse(Schema::hasTable('hrms_employee_ctc'));
            $this->assertTrue(Schema::hasTable('tbluser'), 'down() dropped only its own table');
        }
    }

    public function test_the_migrations_keep_to_the_mariadb_10_1_rules(): void
    {
        foreach ([self::COLUMN_MIGRATION, self::TABLE_MIGRATION] as $file) {
            $code = (string) file_get_contents(base_path('database/migrations/' . $file));
            $code = (string) preg_replace('#/\*.*?\*/#s', '', $code);   // the docblock names what it avoids
            // (Schema::hasTable() stays allowed: it is only the sqlite branch of the catalogue check, MariaDB asks information_schema)
            foreach (['->json(', '->jsonb(', '->foreign(', '->change(', 'Schema::hasColumn(', '->storedAs(', '->virtualAs(', '->generatedAs(', 'DB::statement('] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $code, $file . ' must not use ' . $forbidden);
            }
        }

        // the new table's every column but the key is nullable, every index is named, nothing is dropped except what up() made
        $table = (string) file_get_contents(base_path('database/migrations/' . self::TABLE_MIGRATION));
        $this->assertStringContainsString("'hrmsctc_offer_unique'", $table);
        $this->assertStringContainsString("'hrmsctc_emp_idx'", $table);
        foreach (explode("\n", $table) as $line) {
            if (preg_match('/\$table->(string|decimal|date|unsignedBigInteger)\(/', $line) === 1) {
                $this->assertStringContainsString('->nullable()', $line, trim($line));
            }
        }
    }

    // ── reading the offer's free-text salary ────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: ?float}> */
    public static function salaryWords(): array
    {
        return [
            'plain digits'                 => ['800000', 800000.0],
            'rupee sign and Indian commas' => ["\u{20B9} 8,00,000", 800000.0],
            'western commas'               => ['800,000', 800000.0],
            'Rs and a closing dash'        => ['Rs. 800000/-', 800000.0],
            'INR and only'                 => ['INR 8,00,000 only', 800000.0],
            'crores in Indian grouping'    => ['1,23,45,678', 12345678.0],
            'two decimals'                 => ['800000.50', 800000.5],
            'a range'                      => ['6-8 LPA', null],
            'a unit'                       => ['12 LPA', null],
            'a month'                      => ['50000 per month', null],
            'a word'                       => ['negotiable', null],
            'a bad grouping'               => ['8,00,0', null],
            'a decimal comma'              => ['1,23', null],
            'zero'                         => ['0', null],
            'zero with decimals'           => ['0.00', null],
            'negative'                     => ['-5', null],
            'empty'                        => ['', null],
            'too big for the column'       => ['1000000000000000', null],
            'another currency'             => ['$80000', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('salaryWords')]
    public function test_only_one_plain_number_is_read_as_a_ctc(string $words, ?float $expected): void
    {
        $this->assertSame($expected, HireTerms::plainAmount($words));
    }

    // ── the three parts, for a new employee ─────────────────────────────────────────────────────────────────────────────────────

    public function test_all_three_parts_are_written_for_a_new_employee(): void
    {
        $this->migrate();
        $person = $this->newPerson();

        $written = app(HireTerms::class)->record(self::TENANT, $person, $this->offer(), $this->posting(), 28);

        $this->assertSame(['employment_type' => true, 'designation_grade' => true, 'ctc' => true], $written);
        $this->assertSame('Full-Time', DB::table('tbluser')->where('id', $person)->value('employment_type'));

        $designation = (array) DB::table('org_designation')->where('user_id', $person)->first();
        $this->assertSame('Executive', $designation['designation'], 'the WORDS of the step, not its code');
        $this->assertSame('G2', $designation['level']);
        $this->assertSame('Main', $designation['branch']);
        $this->assertSame(self::TENANT, (int) $designation['sub_institute_id']);

        $ctc = $this->ctcRow();
        $this->assertSame($person, (int) $ctc['employee_id']);
        $this->assertSame(self::TENANT, (int) $ctc['sub_institute_id']);
        $this->assertEquals(800000.0, (float) $ctc['ctc']);
        $this->assertSame(self::SALARY, $ctc['ctc_text']);
        $this->assertSame('INR', $ctc['currency']);
        $this->assertSame('year', $ctc['period']);
        $this->assertSame('2026-12-15', $ctc['effective_from'], 'effective from the joining date');
        $this->assertSame(self::OFFER, (int) $ctc['source_offer_id']);
        $this->assertSame(28, (int) $ctc['created_by']);
    }

    public function test_a_second_run_for_the_same_offer_changes_nothing(): void
    {
        $this->migrate();
        $person = $this->newPerson();
        $posting = $this->posting();

        app(HireTerms::class)->record(self::TENANT, $person, $this->offer(), $posting, 28);
        $again = app(HireTerms::class)->record(self::TENANT, $person, $this->offer(), $posting, 28);

        $this->assertSame(['employment_type' => false, 'designation_grade' => false, 'ctc' => false], $again);
        $this->assertSame(1, DB::table('hrms_employee_ctc')->count(), 'one accepted offer, one row');
        $this->assertSame(1, DB::table('org_designation')->count());
        $this->assertSame([], $this->logged, 'a repeat is not a failure and says nothing');
    }

    public function test_a_salary_that_is_not_one_plain_number_keeps_its_words_and_no_number(): void
    {
        $this->migrate();
        $person = $this->newPerson();

        app(HireTerms::class)->record(self::TENANT, $person, $this->offer(['salary' => '6-8 LPA']), $this->posting(), 28);

        $ctc = $this->ctcRow();
        $this->assertNull($ctc['ctc'], 'a range is never guessed at');
        $this->assertSame('6-8 LPA', $ctc['ctc_text']);
        $this->assertNull($ctc['currency']);
        $this->assertNull($ctc['period']);
    }

    public function test_a_missing_joining_date_stays_missing_and_an_offer_without_a_salary_writes_no_ctc(): void
    {
        $this->migrate();
        $person = $this->newPerson();

        app(HireTerms::class)->record(self::TENANT, $person, $this->offer(['start_date' => null]), $this->posting(), null);
        $this->assertNull($this->ctcRow()['effective_from'], 'a date is never invented');
        $this->assertNull($this->ctcRow()['created_by']);

        DB::table('hrms_employee_ctc')->delete();
        foreach ([null, '', '   '] as $blank) {
            $written = app(HireTerms::class)->record(self::TENANT, $person, $this->offer(['salary' => $blank, 'id' => 5]), $this->posting(), 28);
            $this->assertFalse($written['ctc']);
        }
        $this->assertSame(0, DB::table('hrms_employee_ctc')->count());
    }

    public function test_a_posting_that_says_nothing_about_the_job_writes_nothing_about_the_job(): void
    {
        $this->migrate();
        $person = $this->newPerson();
        $posting = $this->posting(['employment_type' => null, 'designation_id' => null, 'grade_id' => null]);

        $written = app(HireTerms::class)->record(self::TENANT, $person, $this->offer(), $posting, 28);

        $this->assertSame(['employment_type' => false, 'designation_grade' => false, 'ctc' => true], $written);
        $this->assertNull(DB::table('tbluser')->where('id', $person)->value('employment_type'));
        $this->assertSame(0, DB::table('org_designation')->count());

        $gone = app(HireTerms::class)->record(self::TENANT, $this->newPerson('Second'), $this->offer(['id' => 2]), null, 28);
        $this->assertSame(['employment_type' => false, 'designation_grade' => false, 'ctc' => true], $gone, 'a requisition that is gone still leaves the offer\'s CTC');
    }

    public function test_a_step_the_ladder_no_longer_has_writes_no_words_and_a_code_is_never_written_as_words(): void
    {
        $this->migrate();
        $person = $this->newPerson();
        $posting = $this->posting(['designation_id' => 'removed_step', 'grade_id' => 'removed_step']);

        $written = app(HireTerms::class)->record(self::TENANT, $person, $this->offer(), $posting, 28);

        $this->assertFalse($written['designation_grade']);
        $this->assertSame(0, DB::table('org_designation')->count(), 'nothing is written, least of all the code as if it were words');

        // an organisation with no ladder at all
        DB::table(PolicyStore::TABLE)->delete();
        $other = $this->newPerson('Third');
        $this->assertFalse(app(HireTerms::class)->record(self::TENANT, $other, $this->offer(['id' => 3]), $this->posting(), 28)['designation_grade']);
    }

    public function test_a_grade_with_no_designation_is_an_empty_designation_and_a_designation_with_no_grade_an_empty_grade(): void
    {
        $this->migrate();
        $a = $this->newPerson('Alpha');
        // G3 has no designation: the designation comes from the step named by designation_id, so name no designation
        app(HireTerms::class)->record(self::TENANT, $a, $this->offer(), $this->posting(['designation_id' => null, 'grade_id' => $this->ladder['G3']['code']]), 28);
        $row = (array) DB::table('org_designation')->where('user_id', $a)->first();
        $this->assertSame('', $row['designation']);
        $this->assertSame('G3', $row['level']);

        $b = $this->newPerson('Bravo');
        app(HireTerms::class)->record(self::TENANT, $b, $this->offer(['id' => 2]), $this->posting(['designation_id' => $this->ladder['G1']['code'], 'grade_id' => null]), 28);
        $row = (array) DB::table('org_designation')->where('user_id', $b)->first();
        $this->assertSame('Trainee', $row['designation']);
        $this->assertSame('', $row['level']);
    }

    public function test_a_person_who_already_has_a_designation_row_keeps_it(): void
    {
        $this->migrate();
        $person = $this->newPerson();
        DB::table('org_designation')->insert(['user_id' => $person, 'sub_institute_id' => self::TENANT, 'designation' => 'Existing title', 'level' => 'G9', 'branch' => 'Main']);

        $written = app(HireTerms::class)->record(self::TENANT, $person, $this->offer(), $this->posting(), 28);

        $this->assertFalse($written['designation_grade']);
        $this->assertSame(['Existing title'], DB::table('org_designation')->pluck('designation')->all());
    }

    public function test_the_employment_type_is_written_only_while_it_is_empty_and_is_cut_to_the_column(): void
    {
        $this->migrate();
        $person = $this->newPerson();
        DB::table('tbluser')->where('id', $person)->update(['employment_type' => 'Contract']);

        $this->assertFalse(app(HireTerms::class)->record(self::TENANT, $person, $this->offer(), $this->posting(), 28)['employment_type']);
        $this->assertSame('Contract', DB::table('tbluser')->where('id', $person)->value('employment_type'));

        $long = $this->newPerson('Long');
        app(HireTerms::class)->record(self::TENANT, $long, $this->offer(['id' => 2]), $this->posting(['employment_type' => str_repeat('x', 90)]), 28);
        $this->assertSame(40, strlen((string) DB::table('tbluser')->where('id', $long)->value('employment_type')));

        // another organisation's person with the same id is never touched
        $stranger = (int) DB::table('tbluser')->insertGetId(['sub_institute_id' => self::OTHER_TENANT, 'first_name' => 'Stranger', 'email' => 'stranger@example.test']);
        $written = app(HireTerms::class)->record(self::TENANT, $stranger, $this->offer(['id' => 3]), $this->posting(), 28);
        $this->assertSame(['employment_type' => false, 'designation_grade' => false, 'ctc' => false], $written, 'a person of another organisation is given nothing');
        $this->assertNull(DB::table('tbluser')->where('id', $stranger)->value('employment_type'));
        $this->assertSame(0, DB::table('org_designation')->where('user_id', $stranger)->count());
        $this->assertSame(0, DB::table('hrms_employee_ctc')->where('employee_id', $stranger)->count());
    }

    // ── failure isolation, and the amount stays out of every log line ───────────────────────────────────────────────────────────

    public function test_a_part_that_fails_leaves_the_others_and_the_log_names_no_amount(): void
    {
        $this->migrate();
        // a CTC table that is not the one the migration makes (no `ctc_text`): the insert throws a QueryException whose own message carries the SQL and the amount
        Schema::drop('hrms_employee_ctc');
        Schema::create('hrms_employee_ctc', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->decimal('ctc', 14, 2)->nullable();
            $t->unsignedBigInteger('source_offer_id')->nullable();
        });
        $person = $this->newPerson();

        $written = app(HireTerms::class)->record(self::TENANT, $person, $this->offer(['salary' => '7654321']), $this->posting(), 28);

        $this->assertSame(['employment_type' => true, 'designation_grade' => true, 'ctc' => false], $written);
        $this->assertSame(0, DB::table('hrms_employee_ctc')->count());
        $this->assertSame(1, DB::table('org_designation')->count(), 'the other parts stay');
        $this->assertSame('Full-Time', DB::table('tbluser')->where('id', $person)->value('employment_type'));

        $this->assertCount(1, $this->logged);
        [$level, $message, $context] = $this->logged[0];
        $this->assertSame('warning', $level);
        $this->assertSame($person, $context['employee_id']);
        $this->assertSame(self::OFFER, $context['offer_id']);
        $this->assertStringContainsString('QueryException', $context['reason']);
        $this->assertStringNotContainsString('7654321', $this->everythingLogged(), 'the amount is in the exception\'s message and must be in no log line');
        $this->assertStringNotContainsString('ctc_text', $this->everythingLogged(), 'nor is the SQL');
    }

    public function test_a_host_that_has_not_applied_the_migrations_simply_skips_and_says_nothing(): void
    {
        // no migration run: tbluser has no employment_type and there is no hrms_employee_ctc
        $person = $this->newPerson();

        $written = app(HireTerms::class)->record(self::TENANT, $person, $this->offer(), $this->posting(), 28);

        $this->assertSame(['employment_type' => false, 'designation_grade' => true, 'ctc' => false], $written);
        $this->assertSame([], $this->logged);
        $this->assertFalse(Schema::hasTable('hrms_employee_ctc'));
    }

    // ── through the real acceptance ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_accepted_offer_carries_the_terms_onto_the_new_employee_and_nothing_leaks(): void
    {
        $this->migrate();
        $this->posting();

        $result = $this->accept();

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['created']);
        $person = (int) $result['employee_id'];
        $this->assertSame('Full-Time', DB::table('tbluser')->where('id', $person)->value('employment_type'));
        $this->assertSame('G2', DB::table('org_designation')->where('user_id', $person)->value('level'));
        $this->assertEquals(800000.0, (float) $this->ctcRow()['ctc']);
        $this->assertSame($person, (int) $this->ctcRow()['employee_id']);

        // what the creator was asked for is exactly what it always was: no employment type, no designation, no grade, no CTC
        $this->assertCount(1, $this->factory->created);
        [, , $attributes, $options] = $this->factory->created[0];
        $this->assertSame(['first_name', 'middle_name', 'last_name', 'email', 'mobile', 'department_id', 'allocated_standards', 'user_profile_id', 'joined_date', 'reporting_manager_id'], array_keys($attributes));
        $this->assertSame(['offer_id', 'source', 'via', 'jobrole_resolved', 'location_resolved'], array_keys($options['event_payload']));
        $this->assertStringNotContainsString(self::SALARY, json_encode([$attributes, $options]), 'the amount is in no event payload');
        $this->assertStringNotContainsString(self::SALARY, json_encode($result), 'nor in the answer');
        $this->assertStringNotContainsString(self::SALARY, $this->everythingLogged());

        // payroll's own table is never touched
        $this->assertSame(0, DB::table('employee_salary_structures')->count());
    }

    public function test_accepting_the_same_offer_twice_leaves_one_employee_one_ctc_and_no_structure(): void
    {
        $this->migrate();
        $this->posting();

        $first = $this->accept();
        $second = $this->accept();

        $this->assertTrue($second['ok']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['employee_id'], $second['employee_id']);
        $this->assertCount(1, $this->factory->created, 'one employee');
        $this->assertSame(1, DB::table('hrms_employee_ctc')->count());
        $this->assertSame(1, DB::table('org_designation')->count());
        $this->assertSame(0, DB::table('employee_salary_structures')->count());
    }

    public function test_an_employee_who_already_existed_is_adopted_and_given_nothing(): void
    {
        $this->migrate();
        $this->posting();
        $existing = $this->newPerson('Existing');
        $this->factory->existingEmployee = $existing;

        $result = $this->accept();

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['created']);
        $this->assertSame($existing, $result['employee_id']);
        $this->assertSame([], $this->factory->created);
        $this->assertNull(DB::table('tbluser')->where('id', $existing)->value('employment_type'));
        $this->assertSame(0, DB::table('org_designation')->count());
        $this->assertSame(0, DB::table('hrms_employee_ctc')->count(), 'an adopted employee is never given a CTC');
        $this->assertSame(0, DB::table('employee_salary_structures')->count());
    }

    public function test_a_failure_of_the_whole_step_never_fails_the_hire(): void
    {
        $this->migrate();
        $this->posting();
        // even a step that cannot be built at all, with the amount in its message, leaves the hire done
        $this->app->bind(HireTerms::class, fn () => throw new \RuntimeException('cannot build 800000'));

        $result = $this->accept();

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['created']);
        $this->assertSame(1, DB::table('talent_offer_acceptances')->where('decision', 'accepted')->count(), 'the acceptance was recorded');
        $this->assertSame('Hired', DB::table('talent_job_applications')->where('id', 1)->value('status'));
        $this->assertSame(0, DB::table('hrms_employee_ctc')->count());
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('RuntimeException', $this->logged[0][2]['reason']);
        $this->assertStringNotContainsString('800000', $this->everythingLogged());
    }
}
