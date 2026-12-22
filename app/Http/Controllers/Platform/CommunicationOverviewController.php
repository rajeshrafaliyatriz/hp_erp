<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Communication\Api\OverviewService;
use App\Domain\Communication\Api\RulesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The strip and the Rules tab (CONTRACT.md 9 and 9a): `GET /overview`, `GET` and `PUT /rules`. Thin on purpose: the reading and the checking are in
 * `App\Domain\Communication\Api\{OverviewService, RulesService}` where a test can reach them without a request.
 */
class CommunicationOverviewController extends CommunicationBaseController
{
    public function __construct(private readonly OverviewService $overview, private readonly RulesService $rules)
    {
    }

    public function overview(Request $request): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);

            return $this->success('Communication overview.', $this->overview->build($tenant, $this->zone($tenant), $this->can($request)));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function rules(Request $request): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);

            return $this->success('Communication rules.', $this->rules->read($tenant, $this->zone($tenant), $this->can($request)));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function saveRules(Request $request): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);
            $this->rules->write($tenant, $this->actor($request)->userId, $request->only(['mode', 'inherit_from_parent', 'caps', 'quiet', 'confirm_live']));

            return $this->success('Saved.', $this->rules->read($tenant, $this->zone($tenant), $this->can($request)));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
