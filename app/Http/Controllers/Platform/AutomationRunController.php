<?php

namespace App\Http\Controllers\Platform;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Workflows and Schedules: the history of runs (CONTRACT.md section 10). A run is visible exactly when its workflow is (AutomationQuery::visible), and a run
 * can only be cancelled or tried again by someone who may edit its workflow (AutomationService::mayDo).
 */
class AutomationRunController extends AutomationController
{
    public function index(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->query()->runs($this->caller($request), $request->only(['automation_id', 'module', 'status', 'from', 'to', 'page', 'limit'])));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->query()->run($this->caller($request), $id));
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->service()->cancelRun($this->caller($request), $id), 'The run was cancelled.');
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->service()->retryRun($this->caller($request), $id), 'The run was queued to try again.');
    }
}
