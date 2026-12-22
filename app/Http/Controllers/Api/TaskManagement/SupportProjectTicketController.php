<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\ProjectVisibility;
use App\Services\TaskManagement\SupportProjects;
use App\Services\TaskManagement\SupportProjectTickets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The tickets of a Support Project (Docs/support-projects/CONTRACT.md D3, section 5):
 *
 *   GET    /support-projects/{id}/tickets                     the linked tickets (text hidden from a person without the Tickets view right)      Support Projects VIEW
 *   POST   /support-projects/{id}/tickets   {ticket_id}       link a ticket (creates no task)                                                     Support Projects EDIT + Tickets VIEW
 *   DELETE /support-projects/{id}/tickets/{ticketId}          unlink it (the ticket and its task are not touched)                                 Support Projects EDIT
 *   GET    /support-projects/ticket-options?search=&project_id=   the picker                                                                      Support Projects EDIT + Tickets VIEW
 *
 * The rights are the routes' (routes/support_projects.php). What a person may SEE is decided here: a project that is not there, is of another organisation, is a main project, or is a
 * Support Project the person may not see (ProjectVisibility) is "not found", never "forbidden". The work is SupportProjectTickets.
 *
 * THE SAME FOUR ACTIONS ARE ALSO SERVED UNDER PROJECT MANAGEMENT (Docs/project-management-merge/CONTRACT.md 3.3), at `/task-management/projects/{id}/tickets`,
 * `/task-management/projects/{id}/tickets/{ticketId}` and `/task-management/projects/ticket-options`, gated by `task.permission:project.manage` (and the Tickets view right to read ticket
 * text), never by a right on the Support Projects row. Those routes carry the route default `any_project_kind`, which makes the project of ANY kind (a project with a customer, a main
 * project) the one the actions work on; everything else, including the "not found, never forbidden" rule for another organisation's id, is the same code.
 */
class SupportProjectTicketController extends Controller
{
    use ResolvesTaskContext;

    public function __construct(private readonly SupportProjectTickets $tickets)
    {
    }

    public function index(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (! is_array($context)) {
            return $context;
        }
        if ($this->project($context, $id, $this->anyKind($request)) === null) {
            return $this->fail('Project not found.', 404);
        }

        $mayRead = SupportProjectTickets::mayReadTickets((int) $context['user_id'], (int) $context['sub_institute_id']);

        return $this->ok('Tickets retrieved successfully.', [
            'tickets' => $this->tickets->listFor($context, $id, $mayRead),
            'viewer' => ['can_read_ticket_text' => $mayRead],
            'task_links_enabled' => \App\Services\TaskManagement\LinkedTaskService::enabled(),
        ]);
    }

    public function store(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), ['ticket_id' => 'required|integer|min:1']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $project = $this->project($context, $id, $this->anyKind($request));
        if ($project === null) {
            return $this->fail('Project not found.', 404);
        }

        $outcome = $this->tickets->link($context, $project, $request->integer('ticket_id'));

        return $outcome['ok'] ? $this->ok($outcome['message'], $outcome['data'], $outcome['status']) : $this->fail($outcome['message'], $outcome['status']);
    }

    public function destroy(Request $request, int $id, int $ticketId)
    {
        $context = $this->taskContext($request);
        if (! is_array($context)) {
            return $context;
        }
        if ($this->project($context, $id, $this->anyKind($request)) === null) {
            return $this->fail('Project not found.', 404);
        }

        $outcome = $this->tickets->unlink($context, $id, $ticketId);

        return $this->ok($outcome['message'], $outcome['data']);
    }

    public function options(Request $request)
    {
        $context = $this->taskContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $project = null;
        if ($request->filled('project_id')) {
            $project = $this->project($context, $request->integer('project_id'), $this->anyKind($request));
            if ($project === null) {
                return $this->fail('Project not found.', 404);
            }
        }

        return $this->ok('Ticket options retrieved successfully.', $this->tickets->options($context, $project, trim((string) $request->input('search', ''))));
    }

    /**
     * Is this the generic door (`/task-management/projects/{id}/tickets`, Docs/project-management-merge/CONTRACT.md 3.3), which works on any project the person may see? The route says so
     * with the default `any_project_kind`; the Support routes (`/support-projects/...`) have none and keep to Support Projects.
     */
    private function anyKind(Request $request): bool
    {
        return (bool) $request->route('any_project_kind');
    }

    /**
     * The project this person may work with, or null: not there, another organisation's or school year's, one the person may not see and, through the Support door, a main project
     * (the generic door takes a project of either kind).
     */
    private function project(array $context, int $id, bool $anyKind = false): ?object
    {
        if (! SupportProjects::ready()) {
            return null;
        }

        $project = DB::table('task_management_projects')->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])->where('syear', $context['syear'])
            ->first(['id', 'name', 'status', 'archived_at', 'crm_organization_id', 'project_kind', 'created_by', 'manager_id', 'sponsor_id']);

        if (! $project || (! $anyKind && ! SupportProjects::isSupport($project))) {
            return null;
        }

        return ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->canSee($project) ? $project : null;
    }
}
