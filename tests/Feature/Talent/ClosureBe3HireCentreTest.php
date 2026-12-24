<?php

namespace Tests\Feature\Talent;

use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * T-B11 / I6, the work centre of a hire (rule R7 of the organisation structure: "a new employee gets the centre of their department").
 *
 * OfferAcceptanceService gives the new employee the centre of the posting's department (DepartmentCenterRules::centerOf), best effort: rule R8 ("a new employee must have a centre") is
 * deliberately NOT enforced on this path, because accepting an offer must never fail over it. The closure audit found no test of either half. This pins both, on the real service on in-memory
 * tables with an employee creator that remembers what it was asked to create (the way OfferAcceptanceManagerTest does):
 *
 *   a department with a centre     the hire is created with that centre, in the attributes of the employee and in the options of the creator (and the event says it was resolved)
 *   a department with no centre    the hire is created with none (no `location_id` at all) and the acceptance still succeeds: the offer is accepted, the employee exists, the application is Hired
 *
 * and what the centre must never be: another organisation's, a deleted department's, or invented when centres are not installed on the database.
 */
class ClosureBe3HireCentreTest extends TestCase
{
    private const TENANT = 6401;

    private const OTHER_TENANT = 6402;

    private const CENTRE = 31;

    private const OTHER_CENTRE = 32;

    private const DEPARTMENT_WITH_CENTRE = 4;

    private const DEPARTMENT_WITHOUT_CENTRE = 5;

    private const DEPARTMENT_OF_THE_OTHER_ORGANISATION = 6;

    private const DELETED_DEPARTMENT = 7;

    private object $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTables(true);
    }

    /** The tables the acceptance reads and writes, and (with `$withCentres`) the centre columns that make DepartmentCenterRules / OrgLocations answer. */
    private function buildTables(bool $withCentres): void
    {
        Schema::create('tbluser', function ($t) use ($withCentres) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            if ($withCentres) {
                $t->unsignedBigInteger('location_id')->nullable();
            }
            $t->softDeletes();
        });
        Schema::create('hrms_departments', function ($t) use ($withCentres) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('department')->nullable();
            if ($withCentres) {
                $t->unsignedBigInteger('location_id')->nullable();
            }
            $t->softDeletes();
        });
        if ($withCentres) {
            Schema::create('org_locations', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->string('name');
                $t->unsignedTinyInteger('status')->default(1);
                $t->softDeletes();
            });
            // OrgLocations::ready() asks for the movement history's column too: a half-migrated database is "not ready"
            Schema::create('s_mobility_transfers', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('to_location_id')->nullable();
            });
        }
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
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->softDeletes();
        });

        DB::table('tbluserprofilemaster')->insert(['id' => 7, 'sub_institute_id' => self::TENANT, 'role_key' => 'employee']);
        DB::table('talent_job_applications')->insert(['id' => 1, 'sub_institute_id' => self::TENANT, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'asha@example.test', 'mobile' => '9999999999', 'status' => 'Offer']);

        if ($withCentres) {
            DB::table('org_locations')->insert([
                ['id' => self::CENTRE, 'sub_institute_id' => self::TENANT, 'name' => 'Ahmedabad', 'status' => 1],
                ['id' => self::OTHER_CENTRE, 'sub_institute_id' => self::OTHER_TENANT, 'name' => 'Pune', 'status' => 1],
            ]);
        }

        $department = fn (int $id, int $tenant, string $name, ?int $centre, ?string $deletedAt = null) => ['id' => $id, 'sub_institute_id' => $tenant, 'department' => $name, 'deleted_at' => $deletedAt]
            + ($withCentres ? ['location_id' => $centre] : []);
        DB::table('hrms_departments')->insert([
            $department(self::DEPARTMENT_WITH_CENTRE, self::TENANT, 'Engineering, Ahmedabad', self::CENTRE),
            $department(self::DEPARTMENT_WITHOUT_CENTRE, self::TENANT, 'Legal (institute-wide)', null),
            $department(self::DEPARTMENT_OF_THE_OTHER_ORGANISATION, self::OTHER_TENANT, 'Operations, Pune', self::OTHER_CENTRE),
            $department(self::DELETED_DEPARTMENT, self::TENANT, 'Retired, Ahmedabad', self::CENTRE, '2026-11-01 10:00:00'),
        ]);

        $this->factory = new class extends EmployeeFactory {
            /** @var list<array{tenant:int, actor:int, attributes:array, options:array}> */
            public array $created = [];

            public ?int $existingEmployee = null;

            public function __construct() {}

            public function findByEmail(int $tenantId, ?string $email): ?int
            {
                return $this->existingEmployee;
            }

            public function create(int $tenantId, int $actorId, array $attributes, array $options = []): int
            {
                $this->created[] = ['tenant' => $tenantId, 'actor' => $actorId, 'attributes' => $attributes, 'options' => $options];

                return 500;
            }

            public function issueInvite(?string $email, ?int $tenantId = null, string $purpose = 'invite'): array
            {
                return ['delivered' => 'none', 'link' => null, 'error' => null, 'expires_hours' => 0, 'sent' => false];
            }
        };
    }

    /** The offer of the one candidate, for the posting that sits in `$department` (null: a posting with no department). */
    private function accept(?int $department): array
    {
        DB::table('talent_job_postings')->insert(['id' => 1, 'sub_institute_id' => self::TENANT, 'department_id' => $department, 'title' => 'Full Stack Developer']);
        $offer = (object) ['id' => 1, 'application_id' => 1, 'job_id' => 1, 'status' => 'sent', 'start_date' => '2026-12-15', 'reportmanager' => null];

        return (new OfferAcceptanceService($this->factory))->accept($offer, self::TENANT, '2026', 28, 'hr');
    }

    /** What the creator was asked to create, once. @return array{tenant:int, actor:int, attributes:array, options:array} */
    private function created(): array
    {
        $this->assertCount(1, $this->factory->created, 'the employee creator was called once');

        return $this->factory->created[0];
    }

    private function assertTheHireSucceeded(array $result): void
    {
        $this->assertTrue($result['ok'], (string) ($result['message'] ?? ''));
        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['created']);
        $this->assertSame(500, $result['employee_id']);
        $this->assertSame('accepted', DB::table('talent_offer_acceptances')->where('offer_id', 1)->value('decision'), 'the acceptance is recorded');
        $this->assertSame(500, (int) DB::table('talent_offer_acceptances')->where('offer_id', 1)->value('accepted_employee_id'));
        $this->assertSame('Hired', DB::table('talent_job_applications')->where('id', 1)->value('status'), 'the application moved to Hired');
    }

    /* ------------------------------------------------------------------ a department with a centre */

    public function test_a_department_with_a_centre_gives_the_hire_that_centre(): void
    {
        $result = $this->accept(self::DEPARTMENT_WITH_CENTRE);

        $this->assertTheHireSucceeded($result);
        $created = $this->created();
        $this->assertSame(self::CENTRE, $created['attributes']['location_id'], 'the employee is created with the department\'s centre');
        $this->assertSame(self::CENTRE, $created['options']['location_id'], 'and the creator is told the centre for the movement history');
        $this->assertSame(self::DEPARTMENT_WITH_CENTRE, $created['attributes']['department_id']);
        $this->assertSame(self::DEPARTMENT_WITH_CENTRE, $created['options']['department_id']);
        $this->assertTrue($created['options']['event_payload']['location_resolved'], 'the event says the centre was resolved');
    }

    /* ------------------------------------------------------------------ a department with no centre: best effort */

    public function test_a_department_with_no_centre_gives_the_hire_none_and_the_acceptance_still_succeeds(): void
    {
        $result = $this->accept(self::DEPARTMENT_WITHOUT_CENTRE);

        $this->assertTheHireSucceeded($result);
        $created = $this->created();
        $this->assertArrayNotHasKey('location_id', $created['attributes'], 'no centre is invented: the employee is created with none');
        $this->assertNull($created['options']['location_id']);
        $this->assertFalse($created['options']['event_payload']['location_resolved'], 'the event says the centre was not resolved');
        $this->assertSame(self::DEPARTMENT_WITHOUT_CENTRE, $created['attributes']['department_id'], 'the rest of the hire is as it was');
    }

    public function test_a_posting_with_no_department_gives_the_hire_no_centre_and_the_acceptance_still_succeeds(): void
    {
        $result = $this->accept(null);

        $this->assertTheHireSucceeded($result);
        $created = $this->created();
        $this->assertArrayNotHasKey('location_id', $created['attributes']);
        $this->assertNull($created['attributes']['department_id']);
        $this->assertNull($created['options']['location_id']);
    }

    public function test_the_centre_of_another_organisations_department_is_never_given(): void
    {
        // the posting is this organisation's, the department it names is another organisation's (an id typed or copied wrongly): its centre is not ours to give
        $result = $this->accept(self::DEPARTMENT_OF_THE_OTHER_ORGANISATION);

        $this->assertTheHireSucceeded($result);
        $this->assertArrayNotHasKey('location_id', $this->created()['attributes']);
        $this->assertNull($this->created()['options']['location_id']);
    }

    public function test_the_centre_of_a_deleted_department_is_never_given(): void
    {
        $result = $this->accept(self::DELETED_DEPARTMENT);

        $this->assertTheHireSucceeded($result);
        $this->assertArrayNotHasKey('location_id', $this->created()['attributes']);
        $this->assertNull($this->created()['options']['location_id']);
    }

    public function test_a_department_that_does_not_exist_gives_no_centre_and_the_acceptance_still_succeeds(): void
    {
        $result = $this->accept(98765);

        $this->assertTheHireSucceeded($result);
        $this->assertArrayNotHasKey('location_id', $this->created()['attributes']);
    }

    /* ------------------------------------------------------------------ centres not installed on this database */

    public function test_where_centres_are_not_installed_the_hire_gets_none_and_the_acceptance_still_succeeds(): void
    {
        // a deploy that is ahead of the migration: the centre table is not there, so a department has no centre to give (and this is the control of the first test: the centre it expects
        // comes only from the centre columns)
        Schema::drop('org_locations');
        \App\Support\OrgLocations::forget();

        $result = $this->accept(self::DEPARTMENT_WITH_CENTRE);

        $this->assertTheHireSucceeded($result);
        $this->assertArrayNotHasKey('location_id', $this->created()['attributes']);
        $this->assertNull($this->created()['options']['location_id']);
    }

    /* ------------------------------------------------------------------ an existing employee is adopted, not given a centre */

    public function test_an_employee_who_already_exists_is_adopted_and_no_centre_is_written_to_them(): void
    {
        $this->factory->existingEmployee = 321;

        $result = $this->accept(self::DEPARTMENT_WITH_CENTRE);

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['created']);
        $this->assertSame(321, $result['employee_id']);
        $this->assertSame([], $this->factory->created, 'nobody is created, so nobody\'s centre is changed');
    }
}
