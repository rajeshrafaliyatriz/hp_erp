<?php

namespace Tests\Feature\ProjectManagement;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\Floor\RouteDeclarations;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.5: the two NEW write routes (link and unlink a ticket under Project Management) are declared to the Audit Log's change floor, so the log carries the
 * name of the project and says what was done, in the same two events the Support routes of the same work write; the Support declarations are as they were.
 */
class ProjectRoutesAuditDeclarationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RouteDeclarations::flush();
        AuditCatalogue::flush();
    }

    protected function tearDown(): void
    {
        RouteDeclarations::flush();
        AuditCatalogue::flush();
        parent::tearDown();
    }

    /** @return array{0:string,1:string,2:string} method, uri, action of the one route that has this method and uri */
    private function routeOf(string $method, string $uri): array
    {
        foreach (Route::getRoutes() as $route) {
            if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                return [$method, $route->uri(), (string) ($route->getActionName())];
            }
        }
        $this->fail("no {$method} route {$uri}");
    }

    public function test_linking_and_unlinking_a_ticket_under_project_management_are_declared_with_the_support_doors_events(): void
    {
        foreach ([
            ['POST', 'api/task-management/projects/{id}/tickets', 'support.project_ticket_linked'],
            ['DELETE', 'api/task-management/projects/{id}/tickets/{ticketId}', 'support.project_ticket_unlinked'],
        ] as [$method, $uri, $type]) {
            [$m, $u, $action] = $this->routeOf($method, $uri);
            $declaration = RouteDeclarations::find($m, $u, $action);

            $this->assertNotNull($declaration, "{$method} {$uri} is declared");
            $this->assertSame($type, $declaration['type']);
            $this->assertSame('task_management_projects', $declaration['table']);
            $this->assertSame('sub_institute_id', $declaration['tenant']);
            $this->assertSame(['column' => 'project_kind', 'values' => ['SUPPORT']], $declaration['confidential'], 'a Customer implementation is hidden from the log like a Support Project');
            $this->assertSame([], RouteDeclarations::problems("{$method} {$uri}", $declaration));
        }
    }

    public function test_the_support_declarations_are_the_same_and_the_two_doors_declare_the_same_events(): void
    {
        $all = RouteDeclarations::all();

        $this->assertSame('support.project_ticket_linked', $all['POST api/support-projects/{id}/tickets']['type']);
        $this->assertSame('support.project_ticket_unlinked', $all['DELETE api/support-projects/{id}/tickets/{ticketId}']['type']);
        $this->assertSame($all['POST api/support-projects/{id}/tickets'], $all['POST api/task-management/projects/{id}/tickets']);
        $this->assertSame($all['DELETE api/support-projects/{id}/tickets/{ticketId}'], $all['DELETE api/task-management/projects/{id}/tickets/{ticketId}']);
        // The generic project routes the form now uses for a Customer implementation were declared already.
        $this->assertSame('task.project_created', $all['POST api/task-management/projects']['type']);
        $this->assertSame('task.project_updated', $all['PUT api/task-management/projects/{id}']['type']);
    }
}
