<?php

namespace Tests\Feature\Talent;

use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * T-C10 on the ACCEPTANCE (closure run of 24 Dec 2026, track BE-2): what OfferAcceptanceService does with the three kinds of account an e-mail address can already belong to.
 *
 * The real service and the REAL `EmployeeFactory::findByEmail` run on in-memory sqlite; only the two methods that would create a login and e-mail an invitation are replaced by a recording
 * double (the same technique as OfferAcceptanceManagerTest, which replaces findByEmail too and so cannot see this).
 *
 *   - a live, enabled account is adopted (unchanged);
 *   - a soft-deleted account is NOT adopted: the hire is created as a new person, never linked to a dead login;
 *   - a disabled account stops the acceptance with a plain 422 and the sentence HR reads; nothing is created, the offer is not accepted, the application does not move.
 *
 * THE LAST TEST NEEDS ONE CHANGE IN OfferAcceptanceService (a file this track may not edit): `findByEmail` throws a DomainException for a disabled account, and `accept()` must turn it into
 * its usual `fail(..., 422)`. Until the lead makes that change (the snippet is in the report of the track) the test is RED, on purpose: it is the tripwire that stops the exception reaching a
 * person as a 500.
 */
class ClosureBe2HireAcceptanceTest extends TestCase
{
    private const TENANT = 6411;

    private object $factory;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('email')->nullable();
            $t->integer('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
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

        DB::table('tbluserprofilemaster')->insert(['id' => 7, 'sub_institute_id' => self::TENANT, 'role_key' => 'employee']);
        DB::table('talent_job_postings')->insert(['id' => 1, 'sub_institute_id' => self::TENANT, 'department_id' => 4, 'title' => 'Full Stack Developer']);
        DB::table('talent_job_applications')->insert(['id' => 1, 'sub_institute_id' => self::TENANT, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'asha@example.test', 'mobile' => '9999999999', 'status' => 'Offer']);

        // The REAL findByEmail; only the two methods that make a login and send an invitation are replaced.
        $this->factory = new class extends EmployeeFactory {
            /** @var list<array> */
            public array $created = [];

            public function __construct() {}

            public function create(int $tenantId, int $actorId, array $attributes, array $options = []): int
            {
                $this->created[] = $attributes;

                return 500;
            }

            public function issueInvite(?string $email, ?int $tenantId = null, string $purpose = 'invite'): array
            {
                return ['delivered' => 'none', 'link' => null, 'error' => null, 'expires_hours' => 0, 'sent' => false];
            }
        };
    }

    private function accept(): array
    {
        $offer = (object) ['id' => 1, 'application_id' => 1, 'job_id' => 1, 'status' => 'sent', 'start_date' => '2026-12-15', 'reportmanager' => null];

        return (new OfferAcceptanceService($this->factory))->accept($offer, self::TENANT, '2026', 28, 'hr');
    }

    private function account(?int $status, ?string $deletedAt = null): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'sub_institute_id' => self::TENANT, 'first_name' => 'Asha', 'email' => 'asha@example.test', 'status' => $status, 'deleted_at' => $deletedAt,
        ]);
    }

    public function test_a_live_enabled_account_is_adopted_and_nothing_is_created(): void
    {
        $id = $this->account(1);

        $result = $this->accept();

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['created']);
        $this->assertSame($id, $result['employee_id']);
        $this->assertSame([], $this->factory->created);
    }

    public function test_a_soft_deleted_account_is_not_adopted_so_the_hire_is_never_linked_to_a_dead_login(): void
    {
        $dead = $this->account(1, '2026-12-01 10:00:00');

        $result = $this->accept();

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['created'], 'the candidate becomes a new person');
        $this->assertNotSame($dead, $result['employee_id'], 'and is not linked to the deleted account');
        $this->assertSame(500, $result['employee_id'], 'the id the creator answered');
        $this->assertCount(1, $this->factory->created);
        $this->assertSame($result['employee_id'], (int) DB::table('talent_offer_acceptances')->value('accepted_employee_id'));
    }

    public function test_a_disabled_account_stops_the_acceptance_with_a_plain_422_and_changes_nothing(): void
    {
        $this->account(0);

        $result = $this->accept();

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertSame(ClosureBe2HireAdoptionTest::DISABLED_SENTENCE, $result['message']);
        $this->assertNull($result['employee_id']);
        $this->assertSame([], $this->factory->created, 'no employee is created');
        $this->assertSame(0, DB::table('talent_offer_acceptances')->count(), 'the offer is not recorded as accepted');
        $this->assertSame('Offer', DB::table('talent_job_applications')->where('id', 1)->value('status'), 'the candidate does not become Hired');
    }
}
