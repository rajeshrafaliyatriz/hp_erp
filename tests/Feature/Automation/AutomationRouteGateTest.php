<?php

namespace Tests\Feature\Automation;

use Tests\TestCase;

/**
 * The gate on every workflow route, route by route (CONTRACT.md section 8).
 *
 * The older Workflow routes gated writes with `view` (WS-025: a person who could only VIEW one module could write another's approval chain). These routes use ONE
 * right per verb, and the service checks the same right again by scope, so the API's answers do not change if a route's gate is weakened: the second check hides
 * the first. That is why this test reads the route table itself. A route that quietly falls back to `view` is a defence removed, and nothing else would say so.
 */
class AutomationRouteGateTest extends TestCase
{
    private const PERSONAL = '/platform-services/my-workflows';

    /** Stage B, S1: the two routes of the approvals inbox have their OWN door, the right to open "My approvals"; which questions are the caller's is decided per question. */
    private const INBOX = '/platform-services/my-approvals';

    private const INBOX_ROUTES = ['GET automations/inbox', 'POST automations/approvals/{id}/decide'];

    /** @return array<string, string> "METHOD uri" => the verb the route's gate asks for, for every workflow route */
    private function gates(): array
    {
        $found = [];
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/platform/automations')) {
                continue;
            }
            $gate = collect($route->gatherMiddleware())->first(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'platformright:'));
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $found[$method . ' ' . substr($route->uri(), strlen('api/platform/'))] = $gate === null ? 'NO GATE' : $gate;
                }
            }
        }
        ksort($found);

        return $found;
    }

    public function test_every_route_asks_for_the_right_of_its_own_verb(): void
    {
        $expected = [
            'DELETE automations/{id}' => 'delete',
            'GET automations' => 'view',
            'GET automations/health' => 'view',
            'GET automations/inbox' => 'view',
            'GET automations/registry' => 'view',
            'GET automations/runs' => 'view',
            'GET automations/runs/{id}' => 'view',
            'GET automations/{id}' => 'view',
            'POST automations' => 'add',
            'POST automations/approvals/{id}/decide' => 'edit',
            'POST automations/preview' => 'add',
            'POST automations/runs/{id}/cancel' => 'edit',
            'POST automations/runs/{id}/retry' => 'edit',
            'POST automations/{id}/activate' => 'edit',
            'POST automations/{id}/pause' => 'edit',
            'POST automations/{id}/resume' => 'edit',
            'POST automations/{id}/run' => 'edit',
            'PUT automations/{id}' => 'edit',
        ];

        $verbs = array_map(fn (string $gate) => str_contains($gate, ',') ? substr($gate, strrpos($gate, ',') + 1) : $gate, $this->gates());

        $this->assertSame($expected, $verbs, 'a route whose gate is weaker than its verb (or missing) lets a person past the first door');
    }

    public function test_every_gate_accepts_the_module_row_or_the_personal_row_and_nothing_else(): void
    {
        foreach ($this->gates() as $route => $gate) {
            if (in_array($route, self::INBOX_ROUTES, true)) {
                continue;
            }
            $this->assertStringStartsWith('platformright:/platform-services/workflow?module={module}|' . self::PERSONAL . ',', $gate, $route);
        }
    }

    public function test_the_two_inbox_routes_are_gated_by_the_my_approvals_row_alone(): void
    {
        $gates = $this->gates();
        $this->assertSame('platformright:' . self::INBOX . ',view', $gates['GET automations/inbox']);
        $this->assertSame('platformright:' . self::INBOX . ',edit', $gates['POST automations/approvals/{id}/decide'], 'answering is a write: it must not be reachable with the view right');
    }

    public function test_no_workflow_route_is_left_open(): void
    {
        $this->assertCount(18, $this->gates());
        $this->assertNotContains('NO GATE', $this->gates());
    }
}
