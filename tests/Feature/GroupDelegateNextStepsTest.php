<?php

namespace Tests\Feature;

use App\Services\Onboarding\NextStepsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsGroupWorld;
use Tests\TestCase;

/**
 * A group admin's delegate is a technical identity inside a branch, not a person, so the setup nudges that COUNT people must not count it.
 *
 * Found in a real browser run: Branch 1's "What to do next" card said "None of your 8 people have a manager" while the branch has 7 people. The worst case is
 * a BRAND-NEW branch: it has exactly one real person, and "Add your people" reads "only your own account exists" at one or fewer. The delegate made it two,
 * which marks that step done and switches on the two steps that need more than one person.
 *
 * Each assertion here is the answer for a branch with ONE real person plus a delegate, and each would be different without the exclusion.
 */
class GroupDelegateNextStepsTest extends TestCase
{
    use BuildsGroupWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGroupWorld();

        Schema::table('tbluser', function (Blueprint $t) {
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
        });

        // Branch B starts with exactly ONE real person, its own administrator (the group world gives it none).
        DB::table('tbluser')->insert([
            'id' => 60, 'user_name' => 'b-admin', 'first_name' => 'Bea', 'last_name' => 'Admin', 'email' => 'bea@example.test', 'password' => 'x',
            'sub_institute_id' => self::BRANCH_B, 'user_profile_id' => self::BRANCH_B * 10 + 1, 'is_admin' => 1, 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array{0: bool, 1: string} [outstanding, detail] exactly as the service computes it */
    private function measure(string $stepKey, int $tenant): array
    {
        $service = app(NextStepsService::class);
        $catalogue = (new \ReflectionMethod($service, 'catalogue'))->invoke($service);
        $step = collect($catalogue)->firstWhere('key', $stepKey);
        $this->assertNotNull($step, "step {$stepKey} exists");

        return ($step['measure'])($tenant, 60, 0);
    }

    private function enterBranchB(): void
    {
        $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_B)->assertOk();
        $this->assertSame(1, DB::table('tbluser')->where('sub_institute_id', self::BRANCH_B)->whereNotNull('group_home_user_id')->count(), 'the delegate exists in the branch');
        $this->assertSame(2, DB::table('tbluser')->where('sub_institute_id', self::BRANCH_B)->count(), 'so the raw row count is TWO');
    }

    public function test_a_new_branch_with_one_real_person_still_says_add_your_people_after_the_group_admin_enters(): void
    {
        $this->enterBranchB();

        [$outstanding, $detail] = $this->measure('people', self::BRANCH_B);

        $this->assertTrue($outstanding, 'still outstanding: there is one real person');
        $this->assertSame('Only your own account exists so far.', $detail);
    }

    public function test_the_reporting_line_and_capability_steps_do_not_switch_on_because_of_a_delegate(): void
    {
        $this->enterBranchB();

        $this->assertSame([false, 'Not applicable yet.'], $this->measure('reporting_line', self::BRANCH_B), 'one real person: nothing to say about reporting');
        $this->assertSame([false, 'Add people first.'], $this->measure('measure_capability', self::BRANCH_B), 'one real person: add people first');
    }

    public function test_real_people_are_still_counted_and_the_delegate_is_the_only_thing_left_out(): void
    {
        $this->enterBranchB();
        DB::table('tbluser')->insert([
            'id' => 700, 'user_name' => 'b-emp', 'first_name' => 'Eve', 'last_name' => 'Employee', 'email' => 'eve@example.test', 'password' => 'x',
            'sub_institute_id' => self::BRANCH_B, 'user_profile_id' => self::BRANCH_B * 10 + 2, 'is_admin' => 0, 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // 2 real people + 1 delegate = 3 rows; the nudge must say 2
        $this->assertSame([false, '2 people.'], $this->measure('people', self::BRANCH_B));
        $this->assertSame([true, 'None of your 2 people have a manager, so approvals and team views cannot work.'], $this->measure('reporting_line', self::BRANCH_B));

        DB::table('tbluser')->where('id', 700)->update(['reporting_manager_id' => 60]);
        $this->assertSame([false, '1 of 2 have a manager.'], $this->measure('reporting_line', self::BRANCH_B), 'the manager count uses the same people');
    }

    public function test_an_ordinary_status_zero_person_without_the_marker_is_counted_exactly_as_before(): void
    {
        // The exclusion is the MARKER, not status: these queries have never filtered suspended people and that is not changed here.
        DB::table('tbluser')->insert([
            'id' => 701, 'user_name' => 'b-susp', 'first_name' => 'Sam', 'last_name' => 'Suspended', 'email' => 'sam@example.test', 'password' => 'x',
            'sub_institute_id' => self::BRANCH_B, 'user_profile_id' => self::BRANCH_B * 10 + 2, 'is_admin' => 0, 'status' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame([false, '2 people.'], $this->measure('people', self::BRANCH_B));
    }
}
