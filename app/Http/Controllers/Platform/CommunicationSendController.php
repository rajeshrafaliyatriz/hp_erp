<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Communication\Api\Rights;
use App\Domain\Communication\Api\SendService;
use App\Domain\Communication\Send\Communicator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The Send message dialog (CONTRACT.md 9a): `POST /explain` says which account a message would leave through and why, `POST /send` sends it through the one door.
 * Both need the Add right (the route's gate); `send` checks it once more for the module of the message, because the gate alone lets "any module" through.
 */
class CommunicationSendController extends CommunicationBaseController
{
    public function __construct(private readonly SendService $service)
    {
    }

    public function explain(Request $request): JsonResponse
    {
        try {
            return $this->success('Explained.', $this->service->explain(
                $this->tenant($request), $this->actor($request)->userId, $request->only(['type_key', 'channel', 'recipient', 'module']),
            ));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function send(Request $request): JsonResponse
    {
        try {
            $scope = $this->scope($request);
            $sent = $this->service->send(
                $scope->selectedInstituteId, $scope->userId, $request->only(['type_key', 'recipients', 'variables', 'module', 'idempotency_key']),
                app()->bound(Communicator::class) ? app(Communicator::class) : new Communicator(),
                static fn (?string $module): bool => Rights::allows($request, $scope, 'add', $module),
            );

            return $this->success('Done.', $sent);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
