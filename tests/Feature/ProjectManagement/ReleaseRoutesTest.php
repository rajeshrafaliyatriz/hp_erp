<?php

namespace Tests\Feature\ProjectManagement;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * The route table after the Support Projects sub-module was removed (owner decision, 22 Dec 2026): Project Management is what it was before it, plus the Gantt and the permanent delete.
 *
 *   - no route under `api/support-projects`, none for the tickets of a project, none for implementations or their options;
 *   - the Gantt feed and the batch of schedule moves are there, with the middleware they always had;
 *   - the permanent delete of a project is there, with the middleware of archive, and the numeric id the other project routes ask for;
 *   - the routes that were kept still resolve to the controllers that serve them.
 */
class ReleaseRoutesTest extends TestCase
{
    /** @return list<Route> */
    private function routes(): array
    {
        return array_values(iterator_to_array(RouteFacade::getRoutes()->getRoutes()));
    }

    private function find(string $method, string $uri): ?Route
    {
        foreach ($this->routes() as $route) {
            if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                return $route;
            }
        }

        return null;
    }

    public function test_no_route_of_the_removed_sub_module_is_left(): void
    {
        $left = [];
        foreach ($this->routes() as $route) {
            $uri = $route->uri();
            $controller = (string) ($route->getActionName());
            if (str_starts_with($uri, 'api/support-projects')
                || preg_match('#api/task-management/projects/(\{[a-z]+\}/)?(tickets|ticket-options|implementation-options|implementations)(/|$)#', $uri) === 1
                || str_contains($uri, 'implementation')
                || str_contains($controller, 'SupportProjectTicketController')) {
                $left[] = implode('|', $route->methods()) . ' ' . $uri;
            }
        }

        $this->assertSame([], $left);
    }

    public function test_the_project_routes_that_are_left_are_the_ones_the_module_had_before_plus_the_delete(): void
    {
        $projectRoutes = [];
        foreach ($this->routes() as $route) {
            if (str_starts_with($route->uri(), 'api/task-management/projects') && ! str_contains($route->uri(), 'workstream')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $projectRoutes[] = "{$method} {$route->uri()}";
                }
            }
        }
        sort($projectRoutes);

        $this->assertSame([
            'DELETE api/task-management/projects/{id}',
            'DELETE api/task-management/projects/{id}/tasks/{taskId}',
            'GET api/task-management/projects',
            'GET api/task-management/projects/options',
            'GET api/task-management/projects/{id}',
            'GET api/task-management/projects/{id}/linkable-tasks',
            'PATCH api/task-management/projects/{id}/archive',
            'POST api/task-management/projects',
            'POST api/task-management/projects/{id}/tasks',
            'PUT api/task-management/projects/{id}',
            'PUT api/task-management/projects/{id}/members',
            'PUT api/task-management/projects/{id}/tasks',
        ], $projectRoutes);
    }

    public function test_the_gantt_feed_and_the_schedule_batch_are_there_with_their_middleware(): void
    {
        $gantt = $this->find('GET', 'api/task-management/gantt');
        $this->assertNotNull($gantt, 'the Gantt feed');
        $this->assertSame('App\Http\Controllers\Api\TaskManagement\GanttController@index', $gantt->getActionName());
        $this->assertContains('task.sanitize', $gantt->gatherMiddleware());
        $this->assertNotContains('task.permission:task.update', $gantt->gatherMiddleware(), 'a read: no write permission');

        $batch = $this->find('POST', 'api/task-management/schedule/batch');
        $this->assertNotNull($batch, 'the batch of schedule moves');
        $this->assertSame('App\Http\Controllers\Api\TaskManagement\ScheduleBatchController@store', $batch->getActionName());
        $this->assertContains('task.sanitize', $batch->gatherMiddleware());
        $this->assertContains('task.permission:task.update', $batch->gatherMiddleware());

        $this->assertNotNull($this->find('PUT', 'api/task-management/workspace/{id}/schedule'), 'the single schedule route the Calendar and the Gantt share');
    }

    public function test_the_permanent_delete_is_routed_like_archive(): void
    {
        $delete = $this->find('DELETE', 'api/task-management/projects/{id}');
        $archive = $this->find('PATCH', 'api/task-management/projects/{id}/archive');

        $this->assertNotNull($delete);
        $this->assertNotNull($archive);
        $this->assertSame('App\Http\Controllers\Api\TaskManagement\ProjectController@destroy', $delete->getActionName());
        $this->assertContains('task.permission:project.manage', $delete->gatherMiddleware());
        $this->assertSame(['id' => '[0-9]+'], $delete->wheres, 'a number, like every project route');
        $this->assertSame($archive->wheres, $delete->wheres);
        $this->assertSame(
            array_values(array_diff($archive->gatherMiddleware(), ['task.permission:project.manage'])),
            array_values(array_diff($delete->gatherMiddleware(), ['task.permission:project.manage'])),
            'the same group middleware as archive'
        );
    }

    public function test_the_timeline_routes_come_from_their_own_file_and_the_old_file_is_gone(): void
    {
        $this->assertFileExists(base_path('routes/project_timeline.php'));
        $this->assertFileDoesNotExist(base_path('routes/support_projects.php'));
        $this->assertStringContainsString("require __DIR__.'/project_timeline.php';", (string) file_get_contents(base_path('routes/api.php')));
        $this->assertStringNotContainsString('support_projects.php', (string) file_get_contents(base_path('routes/api.php')));
    }
}
