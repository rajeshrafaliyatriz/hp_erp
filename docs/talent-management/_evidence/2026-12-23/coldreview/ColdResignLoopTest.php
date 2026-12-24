<?php

namespace ColdReview;

use App\Http\Controllers\Api\TalentDashboardController;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/** An ordinary Employee alternating resign / withdraw: what does it do to HR's Talent Dashboard? */
class ColdResignLoopTest extends TestCase
{
    use BuildsMyTalentWorld;

    private int $asha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'department_id' => 11]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    public function test_resign_withdraw_loop_inflates_the_hr_clearances_tile_without_limit(): void
    {
        $cycles = 25;
        for ($i = 0; $i < $cycles; $i++) {
            [$s1] = $this->mtCall('resign', $this->asha, 'POST', ['last_working_day' => '2027-01-31', 'exit_reason' => 'Better Opportunity']);
            [$s2] = $this->mtCall('withdraw', $this->asha, 'POST');
            $this->assertSame([201, 200], [$s1, $s2], "cycle $i");
        }

        $controller = app(TalentDashboardController::class);
        $m = new \ReflectionMethod($controller, 'pendingClearances');
        $m->setAccessible(true);
        $tile = $m->invoke($controller, self::ORG);

        $rows = DB::table('talent_offboarding_cases')->where('employee_id', $this->asha)->count();
        fwrite(STDERR, "\nCASE ROWS=$rows  Clearances Pending tile=$tile  (HR list shows 0 cases)\n");
        $this->assertSame(0, $tile, '25 withdrawn resignations must leave nothing pending on HR\'s dashboard');
    }
}
