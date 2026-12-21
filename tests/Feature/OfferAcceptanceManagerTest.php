<?php

namespace Tests\Feature;

use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A hire arrives with the manager the offer named (QF12, 5 Dec 2026; owner point 21; decision DEC10 = "the Employee Directory is the master").
 *
 * The offer form lets HR pick who the new person will report to (`talent_offers.reportmanager`, a tbluser id) and the onboarding journey already copied it, but the employee record did not:
 * OfferAcceptanceService passed no `reporting_manager_id`, so a new hire's profile said "Reports to: Not recorded". It now passes the manager - after re-checking it, because the offer form
 * validates the id against tbluser GLOBALLY (`exists:tbluser,id`), so an offer could name a person of another organisation or a deleted one.
 *
 * Runs the real service on in-memory tables; the employee creator is replaced by one that remembers what it was asked to create (tenant 6 has no accepted offer to replay: 0 on any database).
 */
class OfferAcceptanceManagerTest extends TestCase
{
    private const TENANT = 6301;

    private const OTHER_TENANT = 6302;

    private const MANAGER = 71;

    private const MANAGER_OF_OTHER_ORG = 72;

    private const DELETED_MANAGER = 73;

    private object $factory;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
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
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->softDeletes();
        });

        DB::table('tbluser')->insert([
            ['id' => self::MANAGER, 'sub_institute_id' => self::TENANT, 'first_name' => 'Kalpesh', 'deleted_at' => null],
            ['id' => self::MANAGER_OF_OTHER_ORG, 'sub_institute_id' => self::OTHER_TENANT, 'first_name' => 'Outsider', 'deleted_at' => null],
            ['id' => self::DELETED_MANAGER, 'sub_institute_id' => self::TENANT, 'first_name' => 'Gone', 'deleted_at' => now()],
        ]);
        DB::table('tbluserprofilemaster')->insert(['id' => 7, 'sub_institute_id' => self::TENANT, 'role_key' => 'employee']);
        DB::table('talent_job_postings')->insert(['id' => 1, 'sub_institute_id' => self::TENANT, 'department_id' => 4, 'title' => 'Full Stack Developer']);
        DB::table('talent_job_applications')->insert(['id' => 1, 'sub_institute_id' => self::TENANT, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'asha@example.test', 'mobile' => '9999999999', 'status' => 'Offer']);

        $this->factory = new class extends EmployeeFactory {
            /** @var list<array{0:int,1:int,2:array}> */
            public array $created = [];

            public ?int $existingEmployee = null;

            public function __construct() {}

            public function findByEmail(int $tenantId, ?string $email): ?int
            {
                return $this->existingEmployee;
            }

            public function create(int $tenantId, int $actorId, array $attributes, array $options = []): int
            {
                $this->created[] = [$tenantId, $actorId, $attributes];

                return 500;
            }

            public function issueInvite(?string $email, ?int $tenantId = null, string $purpose = 'invite'): array
            {
                return ['delivered' => 'none', 'link' => null, 'error' => null, 'expires_hours' => 0, 'sent' => false];
            }
        };
    }

    private function accept(?int $reportManager): array
    {
        $offer = (object) ['id' => 1, 'application_id' => 1, 'job_id' => 1, 'status' => 'sent', 'start_date' => '2026-12-15', 'reportmanager' => $reportManager];

        return (new OfferAcceptanceService($this->factory))->accept($offer, self::TENANT, '2026', 28, 'hr');
    }

    /** The attributes the creator was asked to create the employee with. */
    private function createdWith(): array
    {
        $this->assertCount(1, $this->factory->created, 'the employee creator was called once');

        return $this->factory->created[0][2];
    }

    public function test_the_manager_the_offer_named_becomes_the_new_hires_reporting_manager(): void
    {
        $result = $this->accept(self::MANAGER);

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['created']);
        $this->assertSame(self::MANAGER, $this->createdWith()['reporting_manager_id']);
    }

    public function test_an_offer_with_no_manager_leaves_it_empty_not_zero(): void
    {
        $this->accept(null);

        $attributes = $this->createdWith();
        $this->assertArrayHasKey('reporting_manager_id', $attributes);
        $this->assertNull($attributes['reporting_manager_id']);
    }

    public function test_a_manager_from_another_organisation_is_never_copied(): void
    {
        // The offer form validates the id against tbluser globally, so this can be stored.
        $this->accept(self::MANAGER_OF_OTHER_ORG);

        $this->assertNull($this->createdWith()['reporting_manager_id']);
    }

    public function test_a_deleted_manager_is_never_copied(): void
    {
        $this->accept(self::DELETED_MANAGER);

        $this->assertNull($this->createdWith()['reporting_manager_id']);
    }

    public function test_an_id_that_points_at_nobody_is_never_copied(): void
    {
        $this->accept(99999);

        $this->assertNull($this->createdWith()['reporting_manager_id']);
    }

    public function test_an_employee_who_already_exists_is_adopted_and_their_manager_is_left_alone(): void
    {
        $this->factory->existingEmployee = 321;

        $result = $this->accept(self::MANAGER);

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['created']);
        $this->assertSame(321, $result['employee_id']);
        $this->assertSame([], $this->factory->created, 'nothing is created, so nothing about an existing person is overwritten');
    }

    public function test_the_rest_of_the_hire_is_unchanged(): void
    {
        $this->accept(self::MANAGER);

        $a = $this->createdWith();
        $this->assertSame(['first_name', 'middle_name', 'last_name', 'email', 'mobile', 'department_id', 'allocated_standards', 'user_profile_id', 'joined_date', 'reporting_manager_id'], array_keys($a));
        $this->assertSame('asha@example.test', $a['email']);
        $this->assertSame(4, $a['department_id']);
        $this->assertSame(7, $a['user_profile_id']);
        $this->assertSame('2026-12-15', $a['joined_date']);
        $this->assertSame(self::TENANT, $this->factory->created[0][0]);
    }

    // ── The requisition's own choices reach the employee (21 Dec 2026) ─────────────────────────────────────────────────────────────────────────

    private function posting(array $over): void
    {
        DB::table('talent_job_postings')->where('id', 1)->update($over);
    }

    public function test_when_the_offer_names_nobody_the_requisitions_hiring_manager_becomes_the_reporting_manager(): void
    {
        $this->posting(['hiring_manager_id' => self::MANAGER]);

        $this->accept(null);

        $this->assertSame(self::MANAGER, $this->createdWith()['reporting_manager_id']);
    }

    public function test_the_manager_named_on_the_offer_wins_over_the_requisitions(): void
    {
        $this->posting(['hiring_manager_id' => self::MANAGER]);
        DB::table('tbluser')->insert(['id' => 74, 'sub_institute_id' => self::TENANT, 'first_name' => 'Offer Manager', 'deleted_at' => null]);

        $this->accept(74);

        $this->assertSame(74, $this->createdWith()['reporting_manager_id']);
    }

    public function test_a_requisition_manager_of_another_organisation_or_a_deleted_one_is_never_copied(): void
    {
        foreach ([self::MANAGER_OF_OTHER_ORG, self::DELETED_MANAGER] as $id) {
            $this->factory->created = [];
            $this->posting(['hiring_manager_id' => $id]);
            DB::table('talent_offer_acceptances')->delete();

            $this->accept(null);

            $this->assertNull($this->createdWith()['reporting_manager_id'], 'requisition manager ' . $id);
        }
    }

    public function test_the_requisitions_own_job_role_is_used_when_it_is_a_live_role_of_this_organisation(): void
    {
        DB::table('s_user_jobrole')->insert([
            ['id' => 31, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Backend Developer'],
            ['id' => 32, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Full Stack Developer'],
        ]);
        // the posting's own pick (31) wins over the role whose NAME equals the posting title (32)
        $this->posting(['jobrole_id' => 31]);

        $this->accept(null);

        $this->assertSame('31', $this->createdWith()['allocated_standards']);
    }

    public function test_the_job_role_falls_back_to_the_title_and_never_takes_another_organisations_role(): void
    {
        DB::table('s_user_jobrole')->insert([
            ['id' => 32, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Full Stack Developer'],
            ['id' => 33, 'sub_institute_id' => self::OTHER_TENANT, 'jobrole' => 'Spy Role'],
        ]);
        // 33 belongs to another organisation: it is refused, and the exact title (32) is used instead
        $this->posting(['jobrole_id' => 33]);

        $this->accept(null);

        $this->assertSame('32', $this->createdWith()['allocated_standards']);
    }

    // ── Stale links and the Rejected dead end (found by the independent review, 21 Dec 2026) ──────────────────────────────────────────────

    private function offerObject(string $status): object
    {
        return (object) ['id' => 9, 'application_id' => 1, 'job_id' => 1, 'status' => $status, 'start_date' => '2026-12-15', 'reportmanager' => null];
    }

    public function test_a_superseded_offer_cannot_be_declined_and_does_not_reject_the_candidate(): void
    {
        // A newer offer replaced this one (status expired) but the old e-mail link still resolves: declining it used to mark the candidate Rejected.
        $result = (new OfferAcceptanceService($this->factory))->decline($this->offerObject('expired'), self::TENANT, '2026', null, 'candidate');

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertSame('Offer', DB::table('talent_job_applications')->where('id', 1)->value('status'), 'the application was not touched');
    }

    public function test_a_stale_link_cannot_reject_a_candidate_who_already_accepted_another_offer(): void
    {
        DB::table('talent_offer_acceptances')->insert(['sub_institute_id' => self::TENANT, 'offer_id' => 5, 'application_id' => 1, 'decision' => 'accepted', 'accepted_employee_id' => 500]);

        $result = (new OfferAcceptanceService($this->factory))->decline($this->offerObject('sent'), self::TENANT, '2026', null, 'candidate');

        $this->assertFalse($result['ok']);
        $this->assertSame('Offer', DB::table('talent_job_applications')->where('id', 1)->value('status'));
    }

    public function test_a_rejected_candidate_cannot_be_hired_by_an_offer_link_that_is_still_open(): void
    {
        DB::table('talent_job_applications')->where('id', 1)->update(['status' => 'Rejected']);

        $result = $this->accept(null);

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertSame([], $this->factory->created, 'no employee was created');
        $this->assertSame('Rejected', DB::table('talent_job_applications')->where('id', 1)->value('status'), 'and Rejected did not become Hired');
    }
}
