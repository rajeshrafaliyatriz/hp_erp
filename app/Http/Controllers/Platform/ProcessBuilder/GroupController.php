<?php

namespace App\Http\Controllers\Platform\ProcessBuilder;

use App\Domain\Process\Library\GroupRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Process groups (Docs/platform-services/process-builder/CONTRACT.md sections 1 and 5): the built-in ones, and the ones an organisation makes for itself.
 *
 * "Create in place": the group picker can make a new group without leaving the screen, so `POST /groups` is one of the cheapest calls here, gated by Add like creating a
 * process. A group's key is made from its words (`u_<slug>`), is never reused, and never changes when the group is renamed. A group in use cannot be deleted.
 */
class GroupController extends ProcessBuilderController
{
    public function __construct(private readonly GroupRepository $groups)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return $this->answer(fn () => ['groups' => $this->groups->all($this->actor($request)->tenantId)], 'Groups.');
    }

    public function store(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $actor = $this->actor($request);

            return $this->groups->create($actor->tenantId, $actor->userId, (string) $request->input('label', ''), $request->filled('module_key') ? (string) $request->input('module_key') : null);
        }, 'Group created.', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);
            $changes = [];
            if ($request->has('label')) {
                $changes['label'] = (string) $request->input('label');
            }
            if ($request->has('module_key')) {
                $changes['module_key'] = $request->filled('module_key') ? (string) $request->input('module_key') : null;
            }

            return $this->groups->update($actor->tenantId, $actor->userId, $id, $changes);
        }, 'Saved.');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->groups->delete($actor->tenantId, $actor->userId, $id);

            return ['id' => $id];
        }, 'Group deleted.');
    }
}
