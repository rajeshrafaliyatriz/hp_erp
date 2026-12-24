<?php

namespace ColdReview;

use App\Http\Controllers\Api\TalentDashboardController;
use App\Services\Talent\OffboardingCaseFactory;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A withdrawn resignation is "in nobody's list or totals": is it still counted in the Talent Dashboard's Clearances Pending tile? */
class ColdWithdrawnClearancesTest extends TestCase
{
    public function test_withdrawn_resignation_still_counts_eight_pending_clearances(): void
    {
        (require base_path('database/migrations/2026_07_30_120001_create_talent_offboarding_tables.php'))->up();
        (require base_path('database/migrations/2026_08_02_100000_add_columns_to_talent_offboarding_cases.php'))->up();

        DB::table('talent_offboarding_cases')->insert([
            'sub_institute_id' => 6, 'employee_id' => 63, 'exit_type' => 'resignation', 'status' => 'cancelled',
            'clearance_tasks' => json_encode(OffboardingCaseFactory::DEFAULT_CLEARANCE_TASKS), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $controller = app(TalentDashboardController::class);
        $method = new \ReflectionMethod($controller, 'pendingClearances');
        $method->setAccessible(true);
        $count = $method->invoke($controller, 6);
        fwrite(STDERR, "\nCLEARANCES PENDING with ONE withdrawn resignation and nothing else = $count\n");
        $this->assertSame(0, $count, 'a withdrawn resignation is over; it must not leave 8 pending clearances on the dashboard');
    }
}
