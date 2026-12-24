<?php

namespace Tests\Feature\EmployeeRecord;

use App\Domain\EmployeeRecord\Access;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Access (CONTRACT 3): one answer to "may this caller see this person's record" and "may this caller change it", from the token's own person and organisation.
 */
class AccessTest extends TestCase
{
    use BuildsEmployeeRecordWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRecordWorld();
    }

    private function identity(int $userId): array
    {
        $user = tbluserModel::query()->findOrFail($userId);

        return ['user' => $user, 'user_id' => (int) $user->id, 'sub_institute_id' => (int) $user->sub_institute_id];
    }

    private function check(int $caller, int $person, string $mode = Access::READ): array
    {
        $grant = Access::for($this->identity($caller), $person, $mode);

        return [$grant->allowed, $grant->status, $grant->message];
    }

    public function test_a_person_reads_their_own_record(): void
    {
        [$allowed, $status] = $this->check(self::ASHA, self::ASHA);

        $this->assertTrue($allowed);
        $this->assertSame(200, $status);
        $this->assertTrue(Access::for($this->identity(self::ASHA), self::ASHA)->isSelf);
    }

    public function test_hr_the_administrator_the_auditor_and_a_manager_read_another_person_of_their_organisation(): void
    {
        foreach ([self::HIRA, self::ADITI, self::ARUN, self::MANAV] as $caller) {
            $this->assertTrue($this->check($caller, self::ASHA)[0], "caller {$caller}");
        }
    }

    public function test_a_plain_employee_may_not_read_a_colleague_and_is_told_so_in_plain_words(): void
    {
        $this->assertSame([false, 403, "You do not have access to this person's record."], $this->check(self::BHARAT, self::ASHA));
    }

    public function test_a_person_of_another_organisation_is_not_found_even_for_an_administrator(): void
    {
        $this->assertSame([false, 404, 'The person was not found.'], $this->check(self::ADITI, self::CHIRAG));
        $this->assertSame([false, 404, 'The person was not found.'], $this->check(self::CHIRAG, self::ASHA), 'and the other way round');
        $this->assertSame([false, 404, 'The person was not found.'], $this->check(self::ADITI, self::CHIRAG, Access::WRITE), 'a write asks the same first');
    }

    public function test_an_id_that_does_not_exist_is_not_found_and_so_is_a_deleted_person_and_a_group_delegate(): void
    {
        $this->assertSame(404, $this->check(self::ADITI, 999999)[1]);
        $this->assertSame(404, $this->check(self::ADITI, 0)[1]);
        $this->assertSame(404, $this->check(self::ADITI, -4)[1]);

        DB::table('tbluser')->where('id', self::BHARAT)->update(['deleted_at' => '2026-12-01 00:00:00']);
        $this->assertSame(404, $this->check(self::ADITI, self::BHARAT)[1], 'deleted');

        DB::table('tbluser')->where('id', self::ASHA)->update(['group_home_user_id' => self::CHIRAG]);
        $this->assertSame(404, $this->check(self::ADITI, self::ASHA)[1], 'a technical delegate is never an employee');
    }

    public function test_only_admin_and_hr_may_write_and_the_message_says_what_is_missing(): void
    {
        $this->assertTrue($this->check(self::ADITI, self::ASHA, Access::WRITE)[0]);
        $this->assertTrue($this->check(self::HIRA, self::ASHA, Access::WRITE)[0]);

        $refused = [false, 403, "You do not have permission to change this person's record."];
        $this->assertSame($refused, $this->check(self::ARUN, self::ASHA, Access::WRITE), 'an auditor reads and changes nothing');
        $this->assertSame($refused, $this->check(self::MANAV, self::ASHA, Access::WRITE), 'a reporting manager reads and changes nothing here');
        $this->assertSame($refused, $this->check(self::ASHA, self::ASHA, Access::WRITE), 'the person may not set their own level');
    }

    public function test_the_person_may_also_write_their_own_when_the_route_says_so_but_nobody_else_of_no_right(): void
    {
        $this->assertTrue($this->check(self::ASHA, self::ASHA, Access::WRITE_OR_SELF)[0]);
        $this->assertTrue($this->check(self::HIRA, self::ASHA, Access::WRITE_OR_SELF)[0]);
        $this->assertSame([false, 403, "You do not have access to this person's record."], $this->check(self::BHARAT, self::ASHA, Access::WRITE_OR_SELF));
        $this->assertSame(403, $this->check(self::MANAV, self::ASHA, Access::WRITE_OR_SELF)[1], 'a manager reads another person but may not change their contacts');
    }

    public function test_the_grant_says_what_the_screen_may_offer(): void
    {
        $self = Access::for($this->identity(self::ASHA), self::ASHA);
        $this->assertTrue($self->canWriteOrSelf());
        $this->assertFalse($self->canWrite());

        $hr = Access::for($this->identity(self::HIRA), self::ASHA);
        $this->assertTrue($hr->canWrite());
        $this->assertTrue($hr->canWriteOrSelf());

        $manager = Access::for($this->identity(self::MANAV), self::ASHA);
        $this->assertFalse($manager->canWrite());
        $this->assertFalse($manager->canWriteOrSelf());
    }

    public function test_an_account_flagged_as_administrator_with_no_profile_is_one_exactly_as_the_route_middleware_says(): void
    {
        DB::table('tbluser')->where('id', self::BHARAT)->update(['user_profile_id' => null, 'is_admin' => 1]);
        RoleKey::flushCache();

        $this->assertTrue($this->check(self::BHARAT, self::ASHA, Access::WRITE)[0]);

        DB::table('tbluser')->where('id', self::BHARAT)->update(['is_admin' => 0]);
        $this->assertSame(403, $this->check(self::BHARAT, self::ASHA)[1]);
    }

    public function test_a_request_cannot_widen_the_answer_the_organisation_is_the_one_of_the_identity(): void
    {
        // Access never reads the request: an identity of organisation T1 asking for a person of T2 is not found, whatever any request said.
        $identity = $this->identity(self::ADITI);
        $this->assertSame(self::T1, $identity['sub_institute_id']);
        $this->assertSame(404, Access::for($identity, self::DEEPA)->status);
    }
}
