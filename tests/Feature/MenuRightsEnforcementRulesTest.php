<?php

namespace Tests\Feature;

use App\Support\MenuRightsEnforcement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * D1 (14 Dec 2026): the REAL rule list of config/menu_rights_enforcement.php against the REAL registered routes. No database: it asks the router which write routes exist and the engine
 * which of them a rule would judge.
 *
 * What this pins:
 *   - every pattern of every rule names at least one write route that exists (a route that was renamed, or a typo, turns a rule into silence and the shadow log into false comfort);
 *   - no write route is judged by two rules (the first would win and the second would never be seen);
 *   - the routes that are NEVER judged stay that way: the caller's own records, the approval chain, reads sent as POST, the public candidate links, the document stores.
 */
class MenuRightsEnforcementRulesTest extends TestCase
{
    private const WRITE = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** @var array<int,array{method:string,uri:string,request:Request}>|null */
    private static ?array $writes = null;

    /** Every write route, one entry per method, with its parameters filled with `1`. @return array<int,array{method:string,uri:string,request:Request}> */
    private function writes(): array
    {
        if (self::$writes !== null) {
            return self::$writes;
        }

        $out = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = ltrim(preg_replace('/\{[^}]+\}/', '1', $route->uri()), '/');

            foreach (array_intersect($route->methods(), self::WRITE) as $method) {
                $out[] = ['method' => $method, 'uri' => $uri, 'request' => Request::create('/' . $uri, $method)];
            }
        }

        return self::$writes = $out;
    }

    /** The rule names that would judge this request (not just the first). @return array<int,string> */
    private function judgedBy(Request $request): array
    {
        $names = [];

        foreach (MenuRightsEnforcement::rules() as $name => $rule) {
            if (MenuRightsEnforcement::matchesAny($request, (array) ($rule['paths'] ?? [])) && ! MenuRightsEnforcement::matchesAny($request, (array) ($rule['except'] ?? []))) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    public function test_the_rules_are_well_formed(): void
    {
        $rules = MenuRightsEnforcement::rules();

        $this->assertGreaterThanOrEqual(20, count($rules), 'the first phase names about ten modules, several of them with one rule per screen');

        foreach ($rules as $name => $rule) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9-]*$/', (string) $name, 'a rule name is a lower-case slug (it is written to the log and into MENU_RIGHTS_ENFORCE_RULES)');
            $this->assertLessThanOrEqual(64, strlen((string) $name));

            $menus = (array) ($rule['menu'] ?? []);
            $this->assertNotEmpty($menus, "{$name}: a rule needs a menu row to be judged by");

            foreach ($menus as $link) {
                $this->assertStringStartsWith('/module/', (string) $link, "{$name}: the menu is named by its access_link, never by an id (ids differ between hosts)");
            }

            $this->assertNotEmpty((array) ($rule['paths'] ?? []), "{$name}: no paths");
            $this->assertContains($rule['mode'] ?? null, [null, 'off', 'shadow', 'enforce'], "{$name}: a pinned mode is off, shadow or enforce");

            foreach ((array) ($rule['action_paths'] ?? []) as $pattern => $actions) {
                foreach ((array) $actions as $action) {
                    $this->assertContains($action, ['add', 'edit', 'delete'], "{$name}: {$pattern} names a right that does not exist");
                }
            }

            foreach ((array) ($rule['actions'] ?? []) as $method => $actions) {
                $this->assertContains($method, self::WRITE, "{$name}: actions are per write method");
            }
        }
    }

    public function test_every_pattern_of_every_rule_names_a_route_that_exists(): void
    {
        $dead = [];

        foreach (MenuRightsEnforcement::rules() as $name => $rule) {
            $patterns = array_merge(
                array_map(fn ($p) => ['paths', $p], (array) ($rule['paths'] ?? [])),
                array_map(fn ($p) => ['except', $p], (array) ($rule['except'] ?? [])),
                array_map(fn ($p) => ['action_paths', $p], array_keys((array) ($rule['action_paths'] ?? []))),
            );

            foreach ($patterns as [$kind, $pattern]) {
                $hit = false;

                foreach ($this->writes() as $write) {
                    if (MenuRightsEnforcement::matchesAny($write['request'], [(string) $pattern])) {
                        $hit = true;
                        break;
                    }
                }

                if (! $hit) {
                    $dead[] = "{$name} {$kind}: {$pattern}";
                }
            }
        }

        $this->assertSame([], $dead, 'these patterns match no registered write route: a typo, or the route was renamed or removed');
    }

    public function test_every_rule_judges_at_least_one_route_and_no_route_is_judged_by_two_rules(): void
    {
        $perRule = array_fill_keys(array_keys(MenuRightsEnforcement::rules()), 0);
        $twice = [];

        foreach ($this->writes() as $write) {
            $names = $this->judgedBy($write['request']);

            foreach ($names as $name) {
                $perRule[$name]++;
            }

            if (count($names) > 1) {
                $twice[] = $write['method'] . ' /' . $write['uri'] . ' => ' . implode(', ', $names);
            }
        }

        $this->assertSame([], $twice, 'a route judged by two rules is only ever seen by the first');
        $this->assertSame([], array_keys(array_filter($perRule, fn ($n) => $n === 0)), 'these rules judge no route at all');
    }

    /** Self-service, the approval chain, reads sent as POST, the public candidate links and the document stores: never judged. */
    public function test_the_routes_that_must_never_be_judged_are_not(): void
    {
        $never = [
            // the caller's own records
            'POST api/leave/requests', 'DELETE api/leave/requests/1', 'POST api/leave/requests/1/cancel',
            'POST api/expenses/claims', 'PUT api/expenses/claims/1', 'DELETE api/expenses/claims/1', 'POST api/expenses/claims/1/submit', 'POST api/expenses/advances', 'POST api/expenses/advances/1/cancel',
            'POST api/attendance/punch-in', 'POST api/attendance/punch-out', 'POST api/attendance/regularisations', 'POST api/attendance/office-hours-requests',
            'PUT api/performance/reviews/1', 'POST api/performance/reviews/1/notes', 'POST api/performance/reviews/1/attachments', 'POST api/performance/saved-views',
            'POST api/department-process-runs/1/steps/1/claim', 'POST api/department-process-runs/1/steps/1/complete',
            'POST api/onboarding/next-steps/dismiss', 'POST api/onboarding/next-steps/restore',
            'POST api/travel-visits/start', 'POST api/travel-visits/1/end',
            'PUT api/employees-management/1/task-card-color',
            // the approval chain
            'POST api/leave/requests/1/decision', 'POST api/leave/requests/bulk-decision', 'POST api/expenses/claims/1/approve', 'POST api/expenses/claims/1/reject',
            'POST api/expenses/advances/1/approve', 'POST api/attendance/regularisations/1/decision', 'POST api/attendance/office-hours-requests/1/decision', 'POST api/job-postings/1/decision',
            // reads sent as POST
            'POST api/attendance/admin/schedules/preview', 'POST api/talent-acquisition/kpis', 'POST api/talent-acquisition/funnel', 'POST salary-structure-report', 'POST form16-report',
            'POST payroll-report', 'POST employee-salary-structure',
            // the public candidate links
            'POST api/careers/1/postings/1/apply', 'POST api/candidate-assessment/1/answer', 'POST api/offer-response/1',
            // the document stores and the report builder
            'POST api/account/documents', 'DELETE api/account/documents/1', 'POST api/documents/folders', 'POST api/report-builder', 'DELETE api/report-builder/1',
        ];

        $missing = [];
        $judged = [];

        foreach ($never as $entry) {
            [$method, $path] = explode(' ', $entry, 2);

            $exists = false;
            foreach ($this->writes() as $write) {
                if ($write['method'] === $method && $write['uri'] === $path) {
                    $exists = true;
                    break;
                }
            }

            // a route that matches by shape (a parameter filled differently) still counts as existing for the list's sake, but one that is not registered at all is a stale entry
            if (! $exists) {
                foreach ($this->writes() as $write) {
                    if ($write['method'] === $method && Request::create('/' . $path, $method)->is(preg_replace('#/1(?=/|$)#', '/*', $write['uri']))) {
                        $exists = true;
                        break;
                    }
                }
            }

            if (! $exists) {
                $missing[] = $entry;
            }

            $names = $this->judgedBy(Request::create('/' . $path, $method));

            if ($names !== []) {
                $judged[] = $entry . ' => ' . implode(', ', $names);
            }
        }

        $this->assertSame([], $judged, 'these must never be judged by a screen right');
        $this->assertSame([], $missing, 'these entries no longer name a registered write route: update the list (and re-check the claim)');
    }

    public function test_putting_people_into_a_department_is_judged_by_either_screens_right(): void
    {
        // the route's own gate (anyaccess:admin+hr,department-management@view) also lets anyone with View on the Employee Directory do it
        foreach (['POST', 'DELETE'] as $method) {
            $request = Request::create('/api/departments-management/7/employees', $method);

            $this->assertSame(['department-employees'], $this->judgedBy($request));
            $this->assertSame(['department-management', 'employee-directory'], array_map(
                fn ($link) => basename($link) === 'department-management' ? 'department-management' : 'employee-directory',
                (array) MenuRightsEnforcement::rules()['department-employees']['menu'],
            ));
        }

        $this->assertSame(['department-management'], $this->judgedBy(Request::create('/api/departments-management/7', 'PUT')), 'the rest of the department is still the department screen\'s');
    }

    public function test_the_phase_one_modules_are_all_there(): void
    {
        $names = array_keys(MenuRightsEnforcement::rules());

        foreach (['employee-directory', 'payroll-types', 'salary-structure', 'payroll-deductions', 'monthly-payroll', 'performance-compensation', 'leave-configuration', 'attendance-admin',
            'department-management', 'recruitment', 'onboarding', 'offboarding'] as $required) {
            $this->assertContains($required, $names);
        }
    }

    public function test_by_default_everything_is_shadow_and_nothing_is_enforced(): void
    {
        $this->assertSame('shadow', MenuRightsEnforcement::globalMode(), 'the shipped default measures; it never refuses');

        foreach (MenuRightsEnforcement::rules() as $name => $rule) {
            $this->assertSame('shadow', MenuRightsEnforcement::modeOf((string) $name, $rule), "{$name}: no rule ships pinned to enforce");
        }
    }
}
