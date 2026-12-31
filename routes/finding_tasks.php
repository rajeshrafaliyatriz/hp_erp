<?php

use App\Http\Controllers\Api\TaskManagement\FindingTasksController;
use App\Http\Controllers\Api\TaskManagement\TaskCreateRightController;
use App\Http\Middleware\ThrottleByTokenOwner;
use Illuminate\Support\Facades\Route;

/*
 * "Task created" on the "Needs your attention" card (30 Dec 2026) and the task-create right that the card and the Assign Task buttons follow. Loaded by App\Providers\FindingTasksRoutesServiceProvider,
 * so routes/api.php needs no edit. This file is outside the `api` routing file, so it declares its own prefix and the `api` middleware group, like routes/talent_interviews.php.
 *
 *   GET  api/task-management/finding-tasks?fingerprints=<up to 10, separated by commas>     api.token + ThrottleByTokenOwner (60 a minute for each person)
 *   GET  api/task-management/create-right                                                   api.token + ThrottleByTokenOwner (60 a minute for each person)
 *
 * `api.token` and nothing else on purpose: the card is shown to everyone the Intelligence API shows a management finding to, and the answers are only ever about the caller (the person and the
 * organisation come from the token, see FindingTasksController and TaskCreateRightController). The limit is per PERSON (the owner of the token), never per office address, and never the unnamed
 * `throttle:N,M`.
 */
Route::prefix('api')
    ->middleware('api')
    ->group(function () {
        Route::middleware('api.token')->group(function () {
            Route::get('task-management/finding-tasks', [FindingTasksController::class, 'index'])
                ->middleware(ThrottleByTokenOwner::class . ':finding-tasks,60,1');

            Route::get('task-management/create-right', [TaskCreateRightController::class, 'show'])
                ->middleware(ThrottleByTokenOwner::class . ':task-create-right,60,1');
        });
    });
