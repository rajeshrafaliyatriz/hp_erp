<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Communication\Api\MessageService;
use App\Domain\Communication\Api\Refusal;
use App\Domain\Communication\Api\Rights;
use App\Domain\Communication\Dispatch\Attempt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The Messages and Activity tabs (CONTRACT.md 9a): the ledger as a list, one message in full, and Retry. The rules (what is hidden, what Retry may do) are in
 * `App\Domain\Communication\Api\MessageService`; this class only supplies the organisation and what the caller may see and do.
 */
class CommunicationMessageController extends CommunicationBaseController
{
    public function __construct(private readonly MessageService $messages)
    {
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);
            $scope = $this->scope($request);

            return $this->success('Messages.', $this->messages->list(
                $tenant, $this->zone($tenant), $request->only(['module', 'state', 'channel', 'from', 'to', 'q']), $this->page($request), $this->limit($request, 25, 100),
                Rights::viewableModules($request, $scope), Rights::allows($request, $scope, 'edit'),
            ));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);
            $scope = $this->scope($request);
            $detail = $this->messages->detail($tenant, $id, $this->zone($tenant), Rights::viewableModules($request, $scope), Rights::allows($request, $scope, 'edit'));

            return $detail === null ? throw Refusal::notFound('That message was not found.') : $this->success('Message.', $detail);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);
            $scope = $this->scope($request);

            $done = $this->messages->retry(
                $tenant, $id, $this->zone($tenant), Rights::viewableModules($request, $scope),
                static fn (?string $module): bool => Rights::allows($request, $scope, 'edit', $module),
                app()->bound(Attempt::class) ? app(Attempt::class) : new Attempt(),
            );

            return $this->success($done['result']['sentence'], $done);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
