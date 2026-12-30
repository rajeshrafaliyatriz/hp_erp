<?php

namespace Tests\Unit\Support;

use App\Support\ExitAccessRules;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * WHAT A PERSON WHOSE WORK ACCESS IS CLOSED CAN STILL OPEN (S2 / E, 30 Dec 2026): `ExitAccessRules`, a pure function of a method and a path, asked about EVERY route the application has registered.
 *
 * Closed BY DEFAULT is the point: a route added next year is closed without anybody remembering to close it. So this test does not list what is closed; it pins what is OPEN, in
 * `tests/Fixtures/exit-access-allowed-routes.json`. A route that is added under `api/my-hr`, or a rule that is widened, changes the list the test reads from the real route table and the test fails
 * until a person has read the new line and put it in the fixture.
 */
class ExitAccessRulesTest extends TestCase
{
    /** @return list<string> "METHOD uri" of every registered route the rules leave open, sorted */
    private function allowedRoutes(): array
    {
        $allowed = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD' && ExitAccessRules::allows($method, $route->uri())) {
                    $allowed[] = $method . ' ' . $route->uri();
                }
            }
        }
        sort($allowed);

        return array_values(array_unique($allowed));
    }

    public function test_the_routes_a_person_behind_door_one_can_open_are_exactly_the_ones_the_owner_read(): void
    {
        $pinned = json_decode((string) file_get_contents(base_path('tests/Fixtures/exit-access-allowed-routes.json')), true)['allowed'];

        $this->assertSame($pinned, $this->allowedRoutes(), 'a route joined or left the list a leaver may open: read it, then update tests/Fixtures/exit-access-allowed-routes.json');
    }

    public function test_every_route_the_leaver_keeps_is_a_payslip_a_document_the_sidebar_or_the_sign_out(): void
    {
        foreach ($this->allowedRoutes() as $route) {
            $this->assertMatchesRegularExpression('#^(GET|POST) (api/my-hr(/|$)|api/account/documents(/\{id\}/download)?$|user/ajax_sidebar_menu_g2g$|api/account/logout$)#', $route, "{$route} is not something a leaver is meant to keep");
        }
    }

    public function test_nothing_that_changes_a_record_outside_my_hr_is_open(): void
    {
        foreach ($this->allowedRoutes() as $route) {
            [$method, $uri] = explode(' ', $route);
            if ($method !== 'GET') {
                $this->assertTrue(str_starts_with($uri, 'api/my-hr/') || $uri === 'api/account/logout', "{$route}: only My HR (their own payslip tools) and signing out may be anything but a read");
            }
        }
    }

    public function test_the_things_a_leaver_must_never_reach_are_all_closed(): void
    {
        foreach ([
            'GET api/offboarding/cases', 'POST api/offboarding/cases/5/access/restore', 'GET api/employees-management', 'PATCH api/employees-management/5/status',
            'GET api/payroll/monthly', 'POST api/hrms/monthly-payroll', 'GET api/me/talent/interviews', 'GET api/me/talent/exit', 'POST api/account/documents',
            'DELETE api/account/documents/5', 'GET api/account/documents/trash', 'GET api/account/documents/5/shares', 'GET api/account/documents/5/download/extra',
            'GET api/my-hrx', 'GET api/my-hr-admin/payslips', 'GET user/ajax_sidebar_menu_g2g_extra', 'POST user/ajax_sidebar_menu_g2g', 'GET api/account/logout',
            'POST api/auth/login', 'GET api/task-management/tasks', 'GET', 'POST ',
        ] as $call) {
            [$method, $path] = array_pad(explode(' ', $call, 2), 2, '');
            $this->assertFalse(ExitAccessRules::allows($method, $path), "{$call} must be closed");
        }
    }

    public function test_the_open_ones_are_open_for_the_right_methods_and_with_or_without_a_leading_slash(): void
    {
        $this->assertTrue(ExitAccessRules::allows('GET', 'api/my-hr/payslips'));
        $this->assertTrue(ExitAccessRules::allows('get', '/api/my-hr/payslips/'), 'the method is case-blind and the slashes are trimmed');
        $this->assertTrue(ExitAccessRules::allows('POST', 'api/my-hr/salary-certificate'), 'My HR is open for every method: its endpoints take no subject');
        $this->assertTrue(ExitAccessRules::allows('HEAD', 'api/account/documents/12/download'));
        $this->assertTrue(ExitAccessRules::allows('GET', 'api/account/documents'));
        $this->assertFalse(ExitAccessRules::allows('POST', 'api/account/documents'), 'reading is open, uploading is not');
        $this->assertTrue(ExitAccessRules::allows('POST', 'api/account/logout'));
        $this->assertFalse(ExitAccessRules::allows('GET', 'api/account/logout'));
        $this->assertSame(['/module/hrit-solutions/my-hr'], ExitAccessRules::SIDEBAR_LINKS, 'the one sidebar row, the My HR row (migration 2026_09_08_100000_add_my_hr_menu_row)');
    }
}
