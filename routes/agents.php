<?php

use App\Http\Controllers\Platform\Agents\AgentChatController;
use App\Http\Controllers\Platform\Agents\AgentController;
use Illuminate\Support\Facades\Route;

/*
 * The Agent workspace: a separate frontend (hyper_agents) that answers from the records of the ERP with an offline model on this server.
 *
 * Declares its own prefix and middleware, so it is registered bare in bootstrap/app.php, like the files beside it. Nothing here changes a record of the ERP: lookups go through the
 * ERP's own API with the rights of the signed-in person, and a form confirmed in the workspace is sent by the browser to the ERP's own endpoint. What is kept is each person's own
 * agents (a file under storage/app/hyper-agents). The chat counts its questions for each person itself, because every request comes from the address of the workspace's server.
 */
Route::prefix('api/v1/agents')->middleware(['api', 'api.token'])->group(function () {
    Route::post('chat', [AgentChatController::class, 'query']);
    Route::get('bootstrap', [AgentController::class, 'session']);
    Route::get('/', [AgentController::class, 'index']);
    Route::get('models', [AgentController::class, 'models']);
    Route::post('/', [AgentController::class, 'store']);
    Route::put('{id}', [AgentController::class, 'update'])->where('id', '[a-f0-9]{8}');
    Route::delete('{id}', [AgentController::class, 'destroy'])->where('id', '[a-f0-9]{8}');
});
