<?php

namespace Tests\Feature\Talent;

use App\Services\Events\EventRecorder;
use App\Services\HRMS\EmployeeFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * T-C10 (closure run of 24 Dec 2026, track BE-2): ADOPTING AN EXISTING EMPLOYEE when an offer is accepted.
 *
 * `EmployeeFactory::findByEmail` is how an acceptance finds the person an offer's candidate already is. It matched on organisation and e-mail only, so a SOFT-DELETED account and a DISABLED
 * one (`status` 0) were "adopted": the hire was linked to a login nobody can use, and the new person never became anybody. Now:
 *   - a soft-deleted row is invisible (never adopted);
 *   - a live, enabled account is adopted, as before;
 *   - a live but DISABLED account is refused with the sentence HR reads (a `DomainException` whose message is that sentence; OfferAcceptanceService turns it into a plain 422: see the
 *     acceptance test of this track, ClosureBe2HireAcceptanceTest).
 *
 * Real SQL on in-memory sqlite: the real EmployeeFactory, a tbluser table with only the columns the lookup reads. Nothing is sent, nothing touches a real database.
 */
class ClosureBe2HireAdoptionTest extends TestCase
{
    private const TENANT = 6401;

    private const OTHER_TENANT = 6402;

    /** The sentence HR reads (the lead's wording, word for word). */
    public const DISABLED_SENTENCE = 'An account with this e-mail address exists but is disabled. HR must enable it, or change the e-mail, before this offer can be accepted.';

    private EmployeeFactory $factory;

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

        $this->factory = new EmployeeFactory(new EventRecorder());
    }

    private function person(string $email, ?int $status = 1, ?string $deletedAt = null, int $tenant = self::TENANT): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'sub_institute_id' => $tenant, 'first_name' => 'Asha', 'email' => $email, 'status' => $status, 'deleted_at' => $deletedAt,
        ]);
    }

    public function test_a_live_enabled_employee_of_the_organisation_is_found_and_adopted(): void
    {
        $id = $this->person('asha@example.test');

        $this->assertSame($id, $this->factory->findByEmail(self::TENANT, 'asha@example.test'));
    }

    public function test_a_soft_deleted_account_is_never_adopted(): void
    {
        $this->person('gone@example.test', 1, '2026-12-01 10:00:00');

        $this->assertNull($this->factory->findByEmail(self::TENANT, 'gone@example.test'), 'a deleted account is not an employee to link the candidate to');
    }

    public function test_a_live_account_wins_over_a_deleted_one_with_the_same_address(): void
    {
        $this->person('same@example.test', 1, '2026-12-01 10:00:00');
        $live = $this->person('same@example.test');

        $this->assertSame($live, $this->factory->findByEmail(self::TENANT, 'same@example.test'));
    }

    public function test_a_disabled_account_is_refused_with_the_sentence_hr_reads(): void
    {
        $this->person('off@example.test', 0);

        try {
            $this->factory->findByEmail(self::TENANT, 'off@example.test');
            $this->fail('a disabled account must not be adopted, and must not be passed over in silence either');
        } catch (\DomainException $e) {
            $this->assertSame(self::DISABLED_SENTENCE, $e->getMessage());
        }
    }

    public function test_an_account_with_no_status_at_all_is_disabled_too(): void
    {
        // login refuses it ((int) status !== 1), so adopting it would be the same dead link
        $this->person('blank@example.test', null);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage(self::DISABLED_SENTENCE);

        $this->factory->findByEmail(self::TENANT, 'blank@example.test');
    }

    public function test_an_account_that_is_both_deleted_and_disabled_is_simply_gone(): void
    {
        $this->person('both@example.test', 0, '2026-12-01 10:00:00');

        $this->assertNull($this->factory->findByEmail(self::TENANT, 'both@example.test'), 'deleted wins: nobody can enable a deleted account, so the message about enabling it would mislead');
    }

    public function test_another_organisations_account_and_a_blank_address_find_nothing(): void
    {
        $this->person('other@example.test', 1, null, self::OTHER_TENANT);
        $this->person('othersoff@example.test', 0, null, self::OTHER_TENANT);

        $this->assertNull($this->factory->findByEmail(self::TENANT, 'other@example.test'));
        $this->assertNull($this->factory->findByEmail(self::TENANT, 'othersoff@example.test'), 'a disabled account of ANOTHER organisation is none of this organisation\'s business: no sentence, no leak');
        $this->assertNull($this->factory->findByEmail(self::TENANT, null));
        $this->assertNull($this->factory->findByEmail(self::TENANT, ''));
    }
}
