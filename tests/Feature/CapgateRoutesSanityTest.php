<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The matrix locks on the capability write endpoints name the right screens and the right actions (gate sweep QF20-QF25, 5 Dec 2026).
 *
 * A `capgate:<screen link>@<action>` whose link matches no menu row grants nothing to anyone but the administrator role, so one mistyped character would lock every other role out for good,
 * and a `PUT ... @delete` would ask for the wrong right. The mechanism is tested in RequireMatrixGateTest; this reads the frozen route list and checks each route's WIRING. No database is touched
 * (the router and the fixture are read); that every link below resolves to a live menu row on dev and live was proved with SELECT (Docs/capability-intelligence/_evidence/2026-12-05/capgate_links_check.php).
 */
class CapgateRoutesSanityTest extends TestCase
{
    /** The screens a lock may name. A new screen is added here on purpose, and is checked against both databases with capgate_links_check.php first. */
    private const KNOWN_SCREENS = [
        '/module/capability-intelligence/competency-framework',
        '/module/capability-intelligence/competency-library',
        '/module/capability-intelligence/capability-library',
        '/module/organizational-management/organization-setup/department-management',
        '/module/talent-management/development-and-career-paths',
        '/module/talent-management/certifications',
        '/module/lms/assessments',
    ];

    /** What each HTTP verb may ask for. A job role's delete also lists Department Management's `edit` (that screen has no delete right of its own); approving mapping reviews is an edit. */
    private const VERB_ACTIONS = ['POST' => ['add', 'edit'], 'PUT' => ['edit'], 'PATCH' => ['edit'], 'DELETE' => ['delete', 'edit']];

    /** @return list<array{route:string,verb:string,rules:list<array{0:string,1:string}>}> */
    private function lockedRoutes(): array
    {
        $doc = json_decode((string) file_get_contents(base_path('tests/Fixtures/competency-route-gates.json')), true);
        $out = [];

        foreach ($doc['routes'] as $route => $gate) {
            foreach (explode(' + ', (string) $gate) as $g) {
                if (!str_starts_with($g, 'capgate:')) {
                    continue;
                }
                $rules = array_map(fn ($rule) => explode('@', $rule, 2), explode(',', substr($g, 8)));
                $out[] = ['route' => $route, 'verb' => strtok($route, ' |'), 'rules' => $rules];
            }
        }

        return $out;
    }

    public function test_there_are_locked_routes_to_check(): void
    {
        $this->assertGreaterThanOrEqual(50, count($this->lockedRoutes()), 'QF20 locked 17, QF25 24, QF21/QF23/cycles 9 routes; the list can only grow');
    }

    public function test_every_lock_names_a_known_screen_and_a_real_action(): void
    {
        foreach ($this->lockedRoutes() as $r) {
            foreach ($r['rules'] as $rule) {
                $this->assertCount(2, $rule, "{$r['route']}: a lock must be <screen link>@<action>");
                [$link, $action] = $rule;
                $this->assertContains($link, self::KNOWN_SCREENS, "{$r['route']}: unknown screen link {$link}");
                $this->assertContains($action, ['add', 'edit', 'delete'], "{$r['route']}: {$action} is not a write right");
            }
        }
    }

    public function test_the_action_matches_what_the_verb_does(): void
    {
        foreach ($this->lockedRoutes() as $r) {
            foreach ($r['rules'] as [, $action]) {
                $this->assertContains($action, self::VERB_ACTIONS[$r['verb']] ?? [], "{$r['route']}: {$r['verb']} should not ask for the {$action} right");
            }
        }
    }

    public function test_a_write_that_two_screens_perform_lists_both_doors(): void
    {
        $by = [];
        foreach ($this->lockedRoutes() as $r) {
            $by[$r['route']] = array_column($r['rules'], 0);
        }

        // the taxonomy editor is rendered by both libraries
        foreach (['POST', 'PUT', 'DELETE'] as $verb) {
            $doors = $by[$verb . ' api/competency/library/taxonomy/{type}'] ?? [];
            $this->assertContains('/module/capability-intelligence/capability-library', $doors, "{$verb} taxonomy: Capability Library");
            $this->assertContains('/module/capability-intelligence/competency-library', $doors, "{$verb} taxonomy: Competency Library");
        }

        // a department's own panel edits and deletes its job roles in place
        foreach (['PUT', 'DELETE'] as $verb) {
            $doors = $by[$verb . ' api/competency/library/jobroles/{id}'] ?? [];
            $this->assertContains('/module/capability-intelligence/capability-library', $doors, "{$verb} job role: Capability Library");
            $this->assertContains('/module/organizational-management/organization-setup/department-management', $doors, "{$verb} job role: Department Management");
        }
    }

    public function test_the_competency_library_and_the_framework_screen_each_own_their_writes(): void
    {
        $framework = 0;
        $competencyLibrary = 0;

        foreach ($this->lockedRoutes() as $r) {
            foreach ($r['rules'] as [$link]) {
                $framework += $link === '/module/capability-intelligence/competency-framework' ? 1 : 0;
                $competencyLibrary += $link === '/module/capability-intelligence/competency-library' ? 1 : 0;
            }
        }

        // 17 from QF20 + the engine-switches write (FO1, 5 Dec): PUT /competency/engine-settings is gated on this screen, like the weighting configuration beside it,
        // + the plan-closing switch write (PL2b, 7 Dec): PUT /competency/plan-settings, the same lock,
        // + the group-weights write (FO8, 7 Dec): PUT /competency/group-weights, the same lock.
        // + the framework adoption apply (FO9, 7 Dec): POST /competency/frameworks/{id}/adopt (its preview is a GET and asks the same lock inside the controller).
        // + the promotion of an old role-skill reference into a real requirement (L1-B, 7 Dec): POST /competency/role-skill-references/promote, the same lock.
        // + the evidence-settings write (the automatic-evidence rules, Dec 2026): PUT /competency/evidence-settings, the same lock.
        $this->assertSame(23, $framework, 'the 17 Competency Framework writes (QF20) + the engine-settings write (FO1) + the plan-settings write (PL2b) + the group-weights write (FO8) + the framework adoption write (FO9) + the role-skill promotion (L1-B) + the evidence-settings write');
        // 11 from QF25 + the four Competency Taxonomy writes (FO2, 7 Dec): create / rename-move / delete a group or category, and filing a competency under a category.
        // + the competency level descriptions write (FO7, 7 Dec): PUT /competency-library/competency/{id}/levels moved from `profile:admin,hr` to this screen's edit lock.
        $this->assertSame(16, $competencyLibrary, '8 competency writes + the 3 skill-taxonomy writes the Competency Library also performs (QF25) + the 4 Competency Taxonomy writes (FO2) + the level descriptions write (FO7)');
    }
}
