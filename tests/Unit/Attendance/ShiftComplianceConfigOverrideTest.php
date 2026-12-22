<?php

namespace Tests\Unit\Attendance;

use App\Services\Attendance\ShiftCompliance;
use Tests\TestCase;

/**
 * With the application booted, ShiftCompliance reads `config('shift_compliance')`, so a deployment (or a test) can change the data without touching code. Two things must
 * hold then: the rules a pack lists still run only when they are default-enabled (or the pack lists them openly), and a figure changed in config changes the warning.
 */
final class ShiftComplianceConfigOverrideTest extends TestCase
{
    use WeekFixtures;

    public function test_a_rule_that_is_not_default_enabled_does_not_run_just_because_a_pack_names_it(): void
    {
        // Put OSH-DAILY-8 (default_enabled false) in the Shops pack's list WITHOUT include_non_default. It must stay silent: 8 h 30 worked is over 8 but not over 10.
        $rules = config('shift_compliance.packs.gujarat_shops.rules');
        config(['shift_compliance.packs.gujarat_shops.rules' => array_merge($rules, ['OSH-DAILY-8'])]);

        $week = self::week(['monday' => ['08:00', '17:30']]);
        $this->assertSame([], ShiftCompliance::evaluate($week, 60, 'gujarat_shops'));
        $this->assertNotContains('OSH-DAILY-8', ShiftCompliance::packs()['gujarat_shops']['rule_ids']);

        // Listed openly, it runs: this is the OSH pack's own mechanism.
        config(['shift_compliance.packs.gujarat_shops.include_non_default' => ['OSH-DAILY-8']]);
        $this->assertSame(['OSH-DAILY-8'], array_column(ShiftCompliance::evaluate($week, 60, 'gujarat_shops'), 'rule_id'));
    }

    public function test_a_figure_changed_in_config_changes_the_warning_and_its_wording(): void
    {
        config(['shift_compliance.rules.GJ-SEA-DAILY-10.value' => 9]);

        // 09:00-18:30 break 30 = 9 h worked: not over 9 (exactly), and 09:00-18:31 is.
        $this->assertSame([], ShiftCompliance::evaluate(self::week(['monday' => ['09:00', '18:30']]), 30));
        $w = ShiftCompliance::evaluate(self::week(['monday' => ['09:00', '18:31']]), 30);
        $this->assertSame('GJ-SEA-DAILY-10', $w[0]['rule_id']);
        $this->assertStringStartsWith('Over 9 hours on Monday.', $w[0]['message']);
    }

    public function test_the_class_reads_the_same_data_with_and_without_the_application(): void
    {
        $viaApp = ShiftCompliance::packs();
        $this->assertSame(['gujarat_shops', 'osh_code', 'off'], array_keys($viaApp));
        $this->assertSame(config('shift_compliance.default_pack'), 'gujarat_shops');
    }
}
