<?php

namespace Tests\Unit\Payroll;

use App\Services\Payroll\LeaveCountingPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Which organisations count leave the corrected way from which payroll month (`tenant_setting.payroll.leave_count_from`). The default answer is "never": with no setting,
 * a setting that is not a real `Y-m`, or no `tenant_setting` table at all, `appliesTo` is false for every month, so no payslip anywhere changes until the activation command writes a month.
 */
class LeaveCountingPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        LeaveCountingPolicy::flush();
    }

    protected function tearDown(): void
    {
        LeaveCountingPolicy::flush();
        parent::tearDown();
    }

    private function table(): void
    {
        Schema::create('tenant_setting', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 100);
            $t->text('setting_value')->nullable();
            $t->timestamps();
            $t->unique(['sub_institute_id', 'setting_key']);
        });
    }

    private function set(int $tenant, ?string $value): void
    {
        DB::table('tenant_setting')->insert(['sub_institute_id' => $tenant, 'setting_key' => LeaveCountingPolicy::KEY, 'setting_value' => $value]);
        LeaveCountingPolicy::flush();
    }

    public function test_with_no_setting_it_never_applies(): void
    {
        $this->table();

        $this->assertNull(LeaveCountingPolicy::startMonth(3));
        foreach (['2020-01-01', '2026-12-01', '2099-12-31'] as $date) {
            $this->assertFalse(LeaveCountingPolicy::appliesTo(3, $date), $date);
        }
    }

    public function test_without_the_settings_table_it_never_applies_and_does_not_fail(): void
    {
        $this->assertNull(LeaveCountingPolicy::startMonth(3));
        $this->assertFalse(LeaveCountingPolicy::appliesTo(3, '2026-12-01'));
    }

    public function test_it_applies_from_the_start_month_on_and_never_before(): void
    {
        $this->table();
        $this->set(3, '2027-01');

        $this->assertSame('2027-01', LeaveCountingPolicy::startMonth(3));
        $this->assertFalse(LeaveCountingPolicy::appliesTo(3, '2026-12-01'));
        $this->assertFalse(LeaveCountingPolicy::appliesTo(3, '2026-12-31'));
        $this->assertTrue(LeaveCountingPolicy::appliesTo(3, '2027-01-01'));
        $this->assertTrue(LeaveCountingPolicy::appliesTo(3, '2027-01-31'));
        $this->assertTrue(LeaveCountingPolicy::appliesTo(3, '2027-02-01'));
        $this->assertTrue(LeaveCountingPolicy::appliesTo(3, '2028-06-15'));
    }

    public function test_the_month_is_decided_by_the_year_as_well_as_the_month_number(): void
    {
        $this->table();
        $this->set(3, '2026-11');

        $this->assertFalse(LeaveCountingPolicy::appliesTo(3, '2025-12-01'));   // December of the year before is not after November
        $this->assertTrue(LeaveCountingPolicy::appliesTo(3, '2026-11-01'));
        $this->assertTrue(LeaveCountingPolicy::appliesTo(3, '2027-01-01'));    // January of the year after is
    }

    public function test_one_organisations_setting_does_not_reach_another(): void
    {
        $this->table();
        $this->set(3, '2026-01');

        $this->assertTrue(LeaveCountingPolicy::appliesTo(3, '2026-06-01'));
        $this->assertFalse(LeaveCountingPolicy::appliesTo(4, '2026-06-01'));
        $this->assertNull(LeaveCountingPolicy::startMonth(4));
    }

    public function test_a_value_that_is_not_a_real_month_means_not_set(): void
    {
        $this->table();

        foreach (['2027-13', '2027-00', '27-01', '2027-1', '2027/01', 'January', '', ' ', '2027-01-01', 'soon'] as $junk) {
            DB::table('tenant_setting')->where('sub_institute_id', 3)->delete();
            $this->set(3, $junk);

            $this->assertNull(LeaveCountingPolicy::startMonth(3), "'{$junk}'");
            $this->assertFalse(LeaveCountingPolicy::appliesTo(3, '2030-01-01'), "'{$junk}'");
        }
    }

    public function test_surrounding_spaces_are_ignored_and_an_unparseable_date_is_false(): void
    {
        $this->table();
        $this->set(3, ' 2026-05 ');

        $this->assertSame('2026-05', LeaveCountingPolicy::startMonth(3));
        $this->assertFalse(LeaveCountingPolicy::appliesTo(3, 'not a date'));
    }

    public function test_no_organisation_means_never(): void
    {
        $this->table();
        $this->set(0, '2020-01');

        $this->assertNull(LeaveCountingPolicy::startMonth(0));
        $this->assertFalse(LeaveCountingPolicy::appliesTo(0, '2026-12-01'));
    }

    public function test_a_payroll_run_asks_the_database_once_per_organisation(): void
    {
        $this->table();
        $this->set(3, '2026-05');

        LeaveCountingPolicy::appliesTo(3, '2026-06-01');   // the first call reads and remembers it

        DB::table('tenant_setting')->where('sub_institute_id', 3)->update(['setting_value' => '2030-01']);

        $this->assertTrue(LeaveCountingPolicy::appliesTo(3, '2026-06-01'), 'a run of 122 employees must not ask 122 times');

        LeaveCountingPolicy::flush();
        $this->assertFalse(LeaveCountingPolicy::appliesTo(3, '2026-06-01'));
    }
}
