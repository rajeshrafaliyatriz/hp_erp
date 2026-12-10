<?php

namespace Tests\Feature;

use App\Http\Controllers\HRMS\EmployeeDirectoryController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * The Employee Directory can record an employee's experience (QF13, 5 Dec 2026; owner point 21; decision DEC10 = "the Employee Directory is the master").
 *
 * `tbluser.total_experience` (varchar(10)) was written only by the old Blade forms: the Directory's own API neither accepted it (not in WRITABLE) nor returned it, so the
 * Next.js Add Employee and Edit Employee screens had no way to fill it, and the profile card could only ever say "Not recorded". All 106 stored values on dev and live are plain
 * numbers of years (longest 2 characters); the rule accepts exactly that shape - whole years or one decimal, "5" or "2.5".
 *
 * The rule is the controller's own private rules(); the save and the read-back go through the real update() on an in-memory table.
 */
class EmployeeDirectoryExperienceTest extends TestCase
{
    public const TENANT = 6401;

    private const OTHER_TENANT = 6402;

    private const PERSON = 81;

    public const ACTOR = 82;

    protected function setUp(): void
    {
        parent::setUp();

        // SQLite has no TIME_FORMAT / CONCAT_WS, which the controller's real SELECT uses.
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('TIME_FORMAT', fn ($time, $format) => $time === null ? null : substr((string) $time, 0, 5), 2);
        $pdo->sqliteCreateFunction('CONCAT_WS', fn ($sep, ...$parts) => implode((string) $sep, array_filter($parts, fn ($p) => $p !== null)), -1);

        $columns = array_merge(
            array_map(fn ($c) => substr($c, 2), $this->constant('LIST_COLUMNS')),
            ['name_suffix', 'gender', 'birthdate', 'subject_ids', 'address', 'address_2', 'pincode', 'reporting_method', 'bank_name', 'branch_name', 'qualification', 'last_login', 'total_experience',
                'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday',
                'monday_in_date', 'tuesday_in_date', 'wednesday_in_date', 'thursday_in_date', 'friday_in_date', 'saturday_in_date', 'sunday_in_date',
                'monday_out_date', 'tuesday_out_date', 'wednesday_out_date', 'thursday_out_date', 'friday_out_date', 'saturday_out_date', 'sunday_out_date',
                'updated_by', 'sub_institute_id', 'deleted_at', 'created_at', 'updated_at']
        );
        $columns = array_values(array_unique(array_diff($columns, ['id'])));

        Schema::create('tbluser', function ($t) use ($columns) {
            $t->bigIncrements('id');
            foreach ($columns as $c) {
                $t->string($c)->nullable();
            }
        });
        Schema::create('hrms_shifts', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('start_time')->nullable();
            $t->string('end_time')->nullable();
            $t->string('deleted_at')->nullable();
        });

        DB::table('tbluser')->insert(['id' => self::PERSON, 'sub_institute_id' => self::TENANT, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'asha@example.test', 'status' => 1]);
        DB::table('tbluser')->insert(['id' => self::ACTOR, 'sub_institute_id' => self::TENANT, 'first_name' => 'Hira', 'last_name' => 'Shah', 'email' => 'hira@example.test', 'status' => 1]);
    }

    private function constant(string $name): array
    {
        return (new \ReflectionClassConstant(EmployeeDirectoryController::class, $name))->getValue();
    }

    private function controller(): EmployeeDirectoryController
    {
        return new class extends EmployeeDirectoryController {
            public function __construct() {}

            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => EmployeeDirectoryExperienceTest::TENANT, 'user_id' => EmployeeDirectoryExperienceTest::ACTOR];
            }
        };
    }

    /** @return array<string,mixed> the validation rules the controller applies on update */
    private function rules(): array
    {
        $controller = $this->controller();

        return (new \ReflectionMethod($controller, 'rules'))->invoke($controller, self::PERSON);
    }

    private function accepts(?string $value): bool
    {
        $payload = ['total_experience' => $value];

        return !Validator::make($payload, ['total_experience' => $this->rules()['total_experience']])->fails();
    }

    private function saveEmployee(array $body)
    {
        $request = Request::create('/api/employees-management/' . self::PERSON, 'PUT', $body);

        return $this->controller()->update($request, self::PERSON);
    }

    public function test_plain_numbers_of_years_are_accepted(): void
    {
        foreach (['0', '5', '12', '99', '2.5', '0.5', '18'] as $years) {
            $this->assertTrue($this->accepts($years), "'{$years}' should be accepted");
        }
    }

    public function test_empty_means_not_recorded_and_is_accepted(): void
    {
        $this->assertTrue($this->accepts(null));
        $this->assertTrue($this->accepts(''));
    }

    public function test_anything_that_is_not_a_plain_number_of_years_is_refused(): void
    {
        foreach (['five', '5 years', '5+', '-1', '100', '123', '2.55', '1e2', '.5', '5.', ' 5', '5,5'] as $bad) {
            $this->assertFalse($this->accepts($bad), "'{$bad}' should be refused");
        }
    }

    public function test_the_value_always_fits_the_column(): void
    {
        // varchar(10): the longest accepted value is "99.9" (4 characters).
        $this->assertLessThanOrEqual(10, strlen('99.9'));
        $this->assertTrue($this->accepts('99.9'));
    }

    public function test_the_refusal_says_what_is_wanted_in_plain_words(): void
    {
        $response = $this->saveEmployee(['total_experience' => 'five']);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Experience is a number of years, like 5 or 2.5.', json_decode($response->getContent(), true)['message']);
    }

    public function test_a_saved_experience_is_stored_and_read_back_in_the_response(): void
    {
        $response = $this->saveEmployee(['total_experience' => '7.5']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('7.5', DB::table('tbluser')->where('id', self::PERSON)->value('total_experience'));
        $this->assertSame('7.5', json_decode($response->getContent(), true)['data']['total_experience'], 'the edit form gets the value back');
    }

    public function test_clearing_the_box_clears_the_value(): void
    {
        DB::table('tbluser')->where('id', self::PERSON)->update(['total_experience' => '5']);

        $this->saveEmployee(['total_experience' => '']);

        $this->assertNull(DB::table('tbluser')->where('id', self::PERSON)->value('total_experience'));
    }

    public function test_a_save_that_does_not_mention_experience_leaves_it_alone(): void
    {
        DB::table('tbluser')->where('id', self::PERSON)->update(['total_experience' => '5']);

        $this->saveEmployee(['first_name' => 'Asha Rani']);

        $this->assertSame('5', DB::table('tbluser')->where('id', self::PERSON)->value('total_experience'));
        $this->assertSame('Asha Rani', DB::table('tbluser')->where('id', self::PERSON)->value('first_name'));
    }

    public function test_another_organisations_person_is_not_touched(): void
    {
        DB::table('tbluser')->insert(['id' => 90, 'sub_institute_id' => self::OTHER_TENANT, 'first_name' => 'Other', 'email' => 'other@example.test', 'status' => 1, 'total_experience' => '3']);

        $request = Request::create('/api/employees-management/90', 'PUT', ['total_experience' => '9']);
        $response = $this->controller()->update($request, 90);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('3', DB::table('tbluser')->where('id', 90)->value('total_experience'));
    }

    public function test_the_employee_number_and_joining_date_the_screen_will_send_are_saved_too(): void
    {
        $response = $this->saveEmployee(['employee_no' => 'EMP014', 'joined_date' => '2025-10-12', 'total_experience' => '5']);

        $this->assertSame(200, $response->getStatusCode());
        $row = DB::table('tbluser')->where('id', self::PERSON)->first();
        $this->assertSame('EMP014', $row->employee_no);
        $this->assertSame('2025-10-12', substr((string) $row->joined_date, 0, 10));
        $this->assertSame('5', $row->total_experience);
    }
}
