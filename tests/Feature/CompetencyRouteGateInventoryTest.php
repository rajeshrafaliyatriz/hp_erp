<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * WHO MAY CALL WHAT, FOR EVERY CAPABILITY ENDPOINT - written down, and unable to get worse without anyone noticing.
 *
 * Measured on 2026-12-04: 275 routes under /api/competency*, /api/competency-library* and the legacy /api/skill_library/competency*. 123 of them write; **56 writes have no
 * role check at all** and 121 reads have none either (Docs/capability-intelligence/03-GAP-ANALYSIS.md GAP9). Hiding a button is not a control - the endpoint is still there.
 *
 * Two tests, two jobs:
 *
 *   1. INVENTORY. Every route's role gate (`profile:`, `subject:`, `anyaccess:`, `capgate:` = the matrix lock; "token" = authentication only; blank = none at the route, any check is inside the
 *      controller) is frozen in tests/Fixtures/competency-route-gates.json. Any route added, removed or regated fails with the exact line to review. A gate step
 *      (QF20-QF25) changes the fixture ON PURPOSE, and the diff of that file is the evidence of what the step did.
 *
 *   2. RATCHET. A write route with no role gate must be named in the fixture, either as intentionally open (a person acting on their own record through a
 *      subject-less endpoint) or as still to be gated. So a NEW unguarded write cannot slip in, and a list entry that is now gated must be removed - the list can only
 *      shrink.
 *
 * To refresh after a deliberate change:   UPDATE_GATE_FIXTURE=1 php vendor/bin/phpunit tests/Feature/CompetencyRouteGateInventoryTest.php
 * (that rewrites `routes` only; the two lists are edited by hand so every entry that leaves them is a conscious decision).
 *
 * No database is touched: the router is read, not called.
 */
class CompetencyRouteGateInventoryTest extends TestCase
{
    private const SCOPE = '#^api/(competency-library|competency|skill_library/competency)#';

    private const WRITE = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Open on purpose: the caller acts on their own record through an endpoint that accepts no subject id, or anyone may submit. Anything else that is open is a hole.
     * Used only to bootstrap the fixture the first time; after that the fixture's own list is the truth.
     */
    private const INTENDED_OPEN = [
        'POST api/competency/my-rating' => 'self-service: the caller rates themselves; the endpoint accepts no user id',
        'DELETE api/competency/my-rating' => 'self-service: the caller withdraws their own self-rating',
        'POST api/competency/ai-assessment/start' => 'self-service: the caller starts their own published test (confirm in the controller at QF22)',
        'POST api/competency/ai-assessment/submit' => 'self-service: the caller submits their own attempt (confirm at QF22)',
        'POST api/competency/approvals' => 'anyone may submit something for approval; approve/reject are gated',
        'POST api/competency/ai-assessment/attempts/{id}/mark' => 'self-service: the controller refuses unless the attempt belongs to the caller (AiAssessmentController::markMine, checked 5 Dec)',
        'POST api/competency/development-plans/{id}/decision' => 'the NAMED approver of one plan may be a plain employee, so no role tier fits; PlanApproval::refusalToDecide refuses everyone else (PL2a, 7 Dec)',
        'POST api/competency/my-certifications' => 'self-service: the person submits a credential for HR to verify; the holder is always the caller, never read from the body (MyCertificationsController::store, PL4a 7 Dec)',
        'PUT api/competency/my-certifications/{id}' => 'self-service: the person edits their OWN waiting credential; the controller refuses a colleague\'s, an HR-recorded one and a verified or rejected one (PL4a)',
        'DELETE api/competency/my-certifications/{id}' => 'self-service: the person withdraws their OWN waiting credential; same refusals as the edit (PL4a)',
        'POST api/competency/my-certifications/{id}/documents' => 'self-service: the person attaches a file or link to their OWN waiting credential; same refusals as the edit (PL4a)',
        'POST api/competency/development-plans/{id}/close' => 'the NAMED approver of one plan may be a plain employee, so no role tier fits; the controller refuses everyone except the manager tier and the named approver, and never the plan\'s own person (PL2b, 7 Dec)',
        'PUT api/competency/development-plans/{id}/actions/{actionId}' => 'the plan\'s own person ticks their own actions (DEC20); the controller lets a person change status only on their own plan and everything else only for people managers (PL2a, 7 Dec)',
    ];

    private function fixturePath(): string
    {
        return base_path('tests/Fixtures/competency-route-gates.json');
    }

    /** @return array<string,array{gate:string,action:string,write:bool}> keyed "GET api/competency/..." */
    private function currentRoutes(): array
    {
        $out = [];

        /** @var Route $route */
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            if (!preg_match(self::SCOPE, $route->uri())) {
                continue;
            }

            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            $gates = [];
            $token = false;

            foreach ($route->gatherMiddleware() as $mw) {
                if (!is_string($mw)) {
                    continue;
                }
                if (preg_match('/^(?:App\\\\Http\\\\Middleware\\\\RequireProfile|profile):(.+)$/', $mw, $m)) {
                    $gates[] = 'profile:' . $m[1];
                } elseif (preg_match('/^(?:App\\\\Http\\\\Middleware\\\\RequireSubjectAuthority|subject):(.+)$/', $mw, $m)) {
                    $gates[] = 'subject:' . $m[1];
                } elseif (preg_match('/^(?:App\\\\Http\\\\Middleware\\\\RequireAnyAccess|anyaccess):(.+)$/', $mw, $m)) {
                    $gates[] = 'anyaccess:' . $m[1];
                } elseif (preg_match('/^(?:App\\\\Http\\\\Middleware\\\\RequireMatrixGate|capgate):(.+)$/', $mw, $m)) {
                    // The matrix lock of the gate sweep (QF20-QF25): an administrator, or the right on the named screen in Role & Permissions.
                    $gates[] = 'capgate:' . $m[1];
                } elseif ($mw === 'api.token' || str_ends_with($mw, 'RequireApiToken')) {
                    $token = true;
                }
            }

            sort($gates);

            $key = implode('|', $methods) . ' ' . $route->uri();
            $out[$key] = [
                'gate' => $gates !== [] ? implode(' + ', $gates) : ($token ? 'token' : ''),
                'action' => ltrim(str_replace('App\\Http\\Controllers\\Api\\', '', $route->getActionName()), '\\'),
                'write' => array_intersect($methods, self::WRITE) !== [],
            ];
        }

        ksort($out);

        return $out;
    }

    /** A write is "open" when nothing at the route says which role may make it (blank, or authentication only). */
    private function openWrites(array $current): array
    {
        return array_keys(array_filter($current, fn ($r) => $r['write'] && in_array($r['gate'], ['', 'token'], true)));
    }

    private function fixture(): ?array
    {
        return is_file($this->fixturePath()) ? json_decode((string) file_get_contents($this->fixturePath()), true) : null;
    }

    private function writeFixture(array $current, ?array $existing): void
    {
        $open = $this->openWrites($current);
        $intended = $existing['open_writes_intended'] ?? array_values(array_intersect($open, array_keys(self::INTENDED_OPEN)));
        $toGate = $existing['open_writes_to_gate'] ?? array_values(array_diff($open, $intended));
        sort($intended);
        sort($toGate);

        $actions = [];
        foreach (array_merge($intended, $toGate) as $key) {
            $actions[$key] = $current[$key]['action'] ?? '(route no longer exists)';
        }
        ksort($actions);

        $doc = [
            '_note' => 'Role gate of every /api/competency*, /api/competency-library* and /api/skill_library/competency* route. "" = no role check at the route (any check is inside the controller); "token" = authentication only. '
                . 'Rewrite `routes` with UPDATE_GATE_FIXTURE=1; edit the two lists by hand. See tests/Feature/CompetencyRouteGateInventoryTest.php.',
            'generated' => '2026-12-04 baseline; refreshed by each gate-sweep step (QF20 Competency Framework: 5 Dec)',
            'routes' => array_map(fn ($r) => $r['gate'], $current),
            'open_writes_intended' => $intended,
            'open_writes_intended_reasons' => array_intersect_key(self::INTENDED_OPEN, array_flip($intended)),
            'open_writes_to_gate' => $toGate,
            'actions' => $actions,
        ];

        file_put_contents(
            $this->fixturePath(),
            json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );
    }

    public function test_every_competency_route_keeps_the_role_gate_the_fixture_records(): void
    {
        $current = $this->currentRoutes();

        $this->assertGreaterThan(
            250,
            count($current),
            'the scope pattern found far fewer competency routes than the 275 measured on 2026-12-04 - the inventory would be checking nothing'
        );

        if (getenv('UPDATE_GATE_FIXTURE') === '1') {
            $this->writeFixture($current, $this->fixture());
            $this->markTestSkipped('Fixture rewritten from the live router (' . count($current) . ' routes). Review the file diff, then run the test again without UPDATE_GATE_FIXTURE.');
        }

        $fixture = $this->fixture();
        $this->assertNotNull($fixture, 'tests/Fixtures/competency-route-gates.json is missing; create it with UPDATE_GATE_FIXTURE=1');

        $golden = $fixture['routes'];
        $diff = [];

        foreach (array_diff_key($current, $golden) as $key => $r) {
            $diff[] = "+ new route   {$key}   gate: " . ($r['gate'] === '' ? '(none)' : $r['gate']) . "   [{$r['action']}]";
        }
        foreach (array_diff_key($golden, $current) as $key => $gate) {
            $diff[] = "- removed     {$key}   was: " . ($gate === '' ? '(none)' : $gate);
        }
        foreach (array_intersect_key($current, $golden) as $key => $r) {
            if ($golden[$key] !== $r['gate']) {
                $diff[] = "~ gate moved {$key}   " . ($golden[$key] === '' ? '(none)' : $golden[$key]) . '  ->  ' . ($r['gate'] === '' ? '(none)' : $r['gate']);
            }
        }

        $this->assertSame(
            [],
            $diff,
            "A competency route changed its role gate. If that was the point of this step, refresh the fixture (UPDATE_GATE_FIXTURE=1) and say so in PROGRESS.md; if not, you just opened or closed an endpoint by accident:\n" . implode("\n", $diff)
        );
    }

    public function test_an_unguarded_write_route_must_be_on_the_list_and_the_list_can_only_shrink(): void
    {
        $fixture = $this->fixture();
        $this->assertNotNull($fixture, 'tests/Fixtures/competency-route-gates.json is missing; create it with UPDATE_GATE_FIXTURE=1');

        $open = $this->openWrites($this->currentRoutes());
        $intended = $fixture['open_writes_intended'];
        $toGate = $fixture['open_writes_to_gate'];

        $this->assertSame([], array_values(array_intersect($intended, $toGate)), 'a route cannot be both intentionally open and still to be gated');

        $known = array_merge($intended, $toGate);

        $unlisted = array_values(array_diff($open, $known));
        $this->assertSame(
            [],
            $unlisted,
            "New write route(s) with NO role gate. Gate them (profile:/subject:/anyaccess:/capgate:), or - only if the caller acts on their own record - add them to open_writes_intended with a reason:\n" . implode("\n", $unlisted)
        );

        $nowGated = array_values(array_diff($known, $open));
        $this->assertSame(
            [],
            $nowGated,
            "These are on the open-writes list but now have a gate (or no longer exist) - good. Remove them from the fixture so the list can only shrink:\n" . implode("\n", $nowGated)
        );
    }
}
