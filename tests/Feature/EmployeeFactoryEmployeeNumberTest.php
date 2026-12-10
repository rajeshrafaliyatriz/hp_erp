<?php

namespace Tests\Feature;

use App\Services\Events\EventRecorder;
use App\Services\HRMS\EmployeeFactory;
use App\Services\HRMS\EmployeeNumbering;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Nobody is created without an Employee ID (QF11, 5 Dec 2026; owner point 21; decision DEC10).
 *
 * EmployeeFactory::create() is the one creator behind both the Add Employee form and an accepted Talent offer. The form only SUGGESTED a number in a box the person could clear, and
 * the offer path never passed one, so a hire arrived with none. Now a number typed on the form is kept exactly, and anything else gets the next one in the organisation's own scheme.
 *
 * Runs the real factory on an in-memory table holding only the columns it writes; the event recorder is replaced by one that remembers what it was asked to record.
 */
class EmployeeFactoryEmployeeNumberTest extends TestCase
{
    private const TENANT = 6201;

    private const OTHER_TENANT = 6202;

    private EmployeeFactory $factory;

    /** The recorder the factory was given; remembers every event it was asked to record. */
    private object $recorder;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('password')->nullable();
            $t->string('user_name')->nullable();
            $t->string('employee_no', 50)->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->date('joined_date')->nullable();
            $t->integer('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        $this->recorder = new class extends EventRecorder {
            /** @var list<array{0:string,1:?int}> */
            public array $recorded = [];

            public function record(string $type, int $subInstituteId, string $entityType, ?int $entityId, ?int $actorId, array $payload, ?array $metadata = null, ?string $idempotencyKey = null, ?string $correlationId = null, ?string $causationId = null, ?int $actingForId = null, ?string $occurredAt = null): int
            {
                $this->recorded[] = [$type, $entityId];

                return count($this->recorded);
            }
        };
        $this->factory = new EmployeeFactory($this->recorder);
    }

    private function seedNumber(int $tenant, ?string $number, bool $deleted = false): void
    {
        DB::table('tbluser')->insert([
            'sub_institute_id' => $tenant, 'first_name' => 'Seed', 'last_name' => (string) $number, 'email' => 'seed' . random_int(1, 999999) . '@example.test',
            'employee_no' => $number, 'deleted_at' => $deleted ? now() : null,
        ]);
    }

    /** What the Talent offer path passes (OfferAcceptanceService): no employee_no at all. */
    private function hire(int $tenant, array $over = []): int
    {
        static $n = 0;
        $n++;

        return $this->factory->create($tenant, 1, array_merge([
            'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => "asha{$n}@example.test", 'user_profile_id' => 7, 'joined_date' => '2026-12-01',
        ], $over));
    }

    private function numberOf(int $id): ?string
    {
        return DB::table('tbluser')->where('id', $id)->value('employee_no');
    }

    public function test_a_hire_with_no_number_gets_1_in_an_organisation_that_has_none(): void
    {
        $this->assertSame('1', $this->numberOf($this->hire(self::TENANT)));
    }

    public function test_a_hire_continues_the_organisations_own_scheme(): void
    {
        $this->seedNumber(self::TENANT, 'EMP001');
        $this->seedNumber(self::TENANT, 'EMP002');
        $this->seedNumber(self::TENANT, 'EMP003');

        $this->assertSame('EMP004', $this->numberOf($this->hire(self::TENANT)));
    }

    public function test_a_number_typed_on_the_form_is_kept_exactly(): void
    {
        $this->seedNumber(self::TENANT, 'EMP001');

        $this->assertSame('X-77', $this->numberOf($this->hire(self::TENANT, ['employee_no' => 'X-77'])));
    }

    public function test_a_blank_or_spaces_only_box_counts_as_no_number(): void
    {
        $this->seedNumber(self::TENANT, 'EMP001');

        $this->assertSame('EMP002', $this->numberOf($this->hire(self::TENANT, ['employee_no' => ''])));
        $this->assertSame('EMP003', $this->numberOf($this->hire(self::TENANT, ['employee_no' => '   '])));
        $this->assertSame('EMP004', $this->numberOf($this->hire(self::TENANT, ['employee_no' => null])));
    }

    public function test_two_hires_in_a_row_get_consecutive_numbers(): void
    {
        $this->seedNumber(self::TENANT, 'EMP009');

        $first = $this->numberOf($this->hire(self::TENANT));
        $second = $this->numberOf($this->hire(self::TENANT));

        $this->assertSame(['EMP010', 'EMP011'], [$first, $second]);
    }

    public function test_another_organisations_numbers_do_not_count(): void
    {
        $this->seedNumber(self::OTHER_TENANT, 'EMP050');

        $this->assertSame('1', $this->numberOf($this->hire(self::TENANT)));
    }

    public function test_the_number_of_a_deleted_person_is_never_handed_out_again(): void
    {
        $this->seedNumber(self::TENANT, 'EMP009', true);

        $this->assertSame('EMP010', $this->numberOf($this->hire(self::TENANT)));
    }

    public function test_the_form_suggestion_and_the_automatic_number_are_the_same_rule(): void
    {
        $this->seedNumber(self::TENANT, 'EMP007');

        $suggested = EmployeeNumbering::forTenant(self::TENANT);

        $this->assertSame($suggested, $this->numberOf($this->hire(self::TENANT)));
    }

    public function test_the_add_employee_forms_own_suggestion_is_the_number_a_hire_then_gets(): void
    {
        $this->seedNumber(self::TENANT, 'EMP007');

        // The controller's private method, called the way the form's reference-data endpoint calls it.
        $controller = (new \ReflectionClass(\App\Http\Controllers\HRMS\EmployeeDirectoryController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($controller, 'nextEmployeeNo');
        $suggested = $method->invoke($controller, self::TENANT);

        $this->assertSame('EMP008', $suggested);
        $this->assertSame($suggested, $this->numberOf($this->hire(self::TENANT)));
    }

    public function test_everything_else_about_the_hire_is_still_written_and_the_event_still_fires(): void
    {
        $id = $this->hire(self::TENANT, ['allocated_standards' => 55]);
        $row = DB::table('tbluser')->where('id', $id)->first();

        $this->assertSame(self::TENANT, (int) $row->sub_institute_id);
        $this->assertSame('55', (string) $row->allocated_standards);
        $this->assertSame(55, (int) $row->jobtitle_id);
        $this->assertSame('2026-12-01', substr((string) $row->joined_date, 0, 10));
        $this->assertNotEmpty($row->password);
        $this->assertSame([['employee.hired', $id], ['employee.role_assigned', $id]], $this->recorder->recorded);
    }
}
