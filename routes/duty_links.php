<?php

use App\Http\Controllers\Api\TaskManagement\DutyLinksController;
use Illuminate\Support\Facades\Route;

/*
 * Tasks and the job-role duties they are instances of (S1, 30 Dec 2026, item B). Loaded by App\Providers\DutyLinksRoutesServiceProvider, so routes/api.php needs no edit. This file is outside the `api`
 * routing file, so it declares its own prefix and the `api` middleware group, like routes/talent_interviews.php.
 *
 *   GET  api/task-management/duty-suggestions?title=&assignee_id=   api.token + task.permission:task.create (reads only)
 *   GET  api/task-management/duty-link-proposals                    api.token; the controller refuses anybody outside SubjectAuthority::TASK_PRIVILEGED (reads only)
 *   POST api/task-management/duty-link-proposals/approve            the same: a person's yes writes one link and one audit entry per task
 *   POST api/task-management/duty-link-proposals/skip              the same: a person's no changes nothing but the audit log
 */
Route::prefix('api')
    ->middleware('api')
    ->group(function () {
        Route::prefix('task-management')->middleware(['api.token', 'task.sanitize'])->group(function () {
            Route::get('duty-suggestions', [DutyLinksController::class, 'suggestions'])->middleware('task.permission:task.create');
            Route::get('duty-link-proposals', [DutyLinksController::class, 'proposals']);
            Route::post('duty-link-proposals/approve', [DutyLinksController::class, 'approve']);
            Route::post('duty-link-proposals/skip', [DutyLinksController::class, 'skip']);
        });
    });
