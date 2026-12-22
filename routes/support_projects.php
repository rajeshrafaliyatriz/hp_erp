<?php

use App\Http\Controllers\Api\TaskManagement\GanttController;
use App\Http\Controllers\Api\TaskManagement\ProjectController;
use App\Http\Controllers\Api\TaskManagement\ScheduleBatchController;
use App\Http\Controllers\Api\TaskManagement\SupportProjectTicketController;
use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SUPPORT PROJECTS API AND THE GANTT (Docs/support-projects/CONTRACT.md section 5)
|--------------------------------------------------------------------------
|
| Required once, at the END of routes/api.php, like routes/audit.php: it is served under /api with the `api` middleware group, which the framework wraps around that file.
|
| TWO PREFIXES, ONE RULE EACH.
|
|   /api/support-projects/...     the Support screens. NO second project system: the project routes below are the SAME ProjectController methods the generic project routes use, with a
|                                 route default `project_kind=SUPPORT`. The default is the only thing that makes a project a Support Project: a body field named project_kind is ignored.
|                                 Every route is gated by the menu right of Support -> Support Projects, one right per verb (the same row Role and Permissions lists):
|                                 view reads, add creates, edit changes and archives. What a person may do to WHICH project is then decided inside the controller (the project's creator,
|                                 manager or sponsor; the visibility of the project), so the middleware is only the first door.
|   /api/task-management/...      the three routes the Task Management screens share: a main project's implementations, the Gantt feed and the batch of schedule moves. They carry no
|                                 menu right (the module's reads are not gated); what a viewer may see or move is decided inside, by the project's visibility and the task's own authority.
|
| Static paths (`options`, `ticket-options`) are declared before the `{id}` ones, and every `{id}` is a number, so none is ever captured as an id.
*/
$projects = SupportProjects::MENU_LINK;
$tickets = SupportProjects::TICKETS_LINK;
$kind = static fn ($route) => $route->defaults('project_kind', SupportProjects::KIND_SUPPORT);

Route::prefix('support-projects')->middleware('task.sanitize')->group(function () use ($projects, $tickets, $kind) {
    // ─── view ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    Route::middleware("platformright:{$projects},view")->group(function () use ($kind) {
        $kind(Route::get('/', [ProjectController::class, 'index']));
        $kind(Route::get('/options', [ProjectController::class, 'supportOptions']));
        $kind(Route::get('/{id}', [ProjectController::class, 'show'])->whereNumber('id'));
        Route::get('/{id}/tickets', [SupportProjectTicketController::class, 'index'])->whereNumber('id');
    });

    // ─── add ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    $kind(Route::post('/', [ProjectController::class, 'store'])->middleware("platformright:{$projects},add"));

    // ─── edit ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    Route::middleware("platformright:{$projects},edit")->group(function () use ($kind, $tickets) {
        $kind(Route::put('/{id}', [ProjectController::class, 'update'])->whereNumber('id'));
        $kind(Route::post('/{id}/archive', [ProjectController::class, 'archive'])->whereNumber('id'));
        Route::delete('/{id}/tickets/{ticketId}', [SupportProjectTicketController::class, 'destroy'])->whereNumber(['id', 'ticketId']);

        // Linking a ticket also needs the right to READ tickets (CONTRACT D3): the picker shows their text.
        Route::middleware("platformright:{$tickets},view")->group(function () {
            Route::get('/ticket-options', [SupportProjectTicketController::class, 'options']);
            Route::post('/{id}/tickets', [SupportProjectTicketController::class, 'store'])->whereNumber('id');
        });
    });
});

Route::prefix('task-management')->middleware('task.sanitize')->group(function () {
    // A main project's Support Projects with their counts and progress, read when asked (D4).
    Route::get('/projects/{id}/implementations', [ProjectController::class, 'implementations'])->whereNumber('id');

    // The Gantt feed: one query plan for any scope (D7).
    Route::get('/gantt', [GanttController::class, 'index']);

    // A batch of schedule moves ("Move dependents"): all or nothing, through the same service as the single route (D5).
    Route::post('/schedule/batch', [ScheduleBatchController::class, 'store'])->middleware('task.permission:task.update');
});
