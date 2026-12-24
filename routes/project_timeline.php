<?php

use App\Http\Controllers\Api\TaskManagement\GanttController;
use App\Http\Controllers\Api\TaskManagement\ScheduleBatchController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| THE PROJECT TIMELINE (Gantt) API
|--------------------------------------------------------------------------
|
| Required once, at the END of routes/api.php, like routes/audit.php: it is served under /api with the `api` middleware group, which the framework wraps around that file.
|
| Two routes, both under /api/task-management. They carry no menu right (the module's reads are not gated); what a viewer may see or move is decided inside, by the task's own
| visibility and the person's authority over the task (TaskEditAccess).
*/
Route::prefix('task-management')->middleware('task.sanitize')->group(function () {
    // The Gantt feed: one query plan for any scope.
    Route::get('/gantt', [GanttController::class, 'index']);

    // A batch of schedule moves ("Move dependents"): all or nothing, through the same service as the single route.
    Route::post('/schedule/batch', [ScheduleBatchController::class, 'store'])->middleware('task.permission:task.update');
});
