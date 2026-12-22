<?php

namespace Tests\Unit;

use App\Services\Dashboard\DashboardLinkResolver;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * DA5 (5 Dec 2026): the home dashboard's "My capability against my role" widget opens the employee's OWN capability page (menu row 404, /module/talent-management/my-capability), not Capability Explorer.
 *
 * The resolver said "no tenant has a menu row for My Capability" and sent the widget to the Explorer, an HR-oriented screen an employee often cannot open. The row exists, platform-wide and active, on both databases
 * (SELECT on dev and live, 5 Dec). This pins the new key and that the widget asks for it.
 */
class DashboardLinkResolverMyCapabilityTest extends TestCase
{
    public function test_the_resolver_has_a_my_capability_key_that_matches_the_real_menu_rows_last_segment(): void
    {
        $keys = (new ReflectionClass(DashboardLinkResolver::class))->getConstants()['KEYS'];

        $this->assertSame(['my-capability', null], $keys['my_capability']);

        // the resolver turns a stored access link into a slug by its last segment; the real row is this one
        $link = '/module/talent-management/my-capability';
        $this->assertSame('my-capability', substr($link, strrpos($link, '/') + 1));
    }

    public function test_the_employee_capability_widget_asks_for_my_capability_not_the_explorer(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Services/Dashboard/MeDashboardService.php');

        $this->assertSame(2, preg_match_all("/'action_key'\\s*=>\\s*'my_capability'/", $source), 'both the empty state and the measured state');
        $this->assertSame(0, preg_match_all("/'action_key'\\s*=>\\s*'capability_explorer'/", $source));
    }
}
