<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domain\CustomerPortal\TaskCustomers;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Support\MenuRight;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The customer of a task: read where it comes from, and set the optional one by hand (docs/customer-portal/CONTRACT.md sections 3 and 4.1).
 */
class TaskCustomerController extends Controller
{
    use ResolvesApiIdentity;

    public function show(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $validator = Validator::make($request->all(), ['taskId' => 'required|integer']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->customer($identity, (int) $request->input('taskId'), 'Customer of the task.');
    }

    public function update(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $validator = Validator::make($request->all(), ['taskId' => 'required|integer', 'organizationId' => 'present|nullable|integer']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        $taskId = (int) $request->input('taskId');
        $organisationId = $request->filled('organizationId') ? (int) $request->input('organizationId') : null;
        $tenant = $identity['sub_institute_id'];
        if (TaskCustomers::of($tenant, $taskId) !== null && ! $this->maySetOn($identity, $taskId)) {
            return $this->fail('You can set the customer only on your own tasks.', 403);
        }
        $result = TaskCustomers::set($tenant, $identity['user_id'], $taskId, $organisationId);

        return $result['ok'] ? $this->customer($identity, $taskId, $result['message']) : $this->fail($result['message'], $result['code']);
    }

    /** @param  array{user:object, user_id:int, sub_institute_id:int}  $identity */
    private function customer(array $identity, int $taskId, string $message): JsonResponse
    {
        $customer = TaskCustomers::of($identity['sub_institute_id'], $taskId);
        if ($customer === null) {
            return $this->fail('Task not found.', 404);
        }
        $customer['editable'] = $customer['editable'] && $this->maySetOn($identity, $taskId);

        return response()->json(['status' => 1, 'message' => $message, 'data' => $customer]);
    }

    /**
     * The customer of a task is a note on the task, so a person may set it on their own tasks (the support person who logs their day in the calendar).
     * Anyone who may change the organisations may set it on any task.
     *
     * @param  array{user:object, user_id:int, sub_institute_id:int}  $identity
     */
    private function maySetOn(array $identity, int $taskId): bool
    {
        foreach (['/module/crm/marketing/organizations', '/module/crm/support/organizations'] as $link) {
            $menu = MenuRight::idForAccessLink($link);
            if ($menu !== null && MenuRight::can((int) $identity['user']->user_profile_id, $menu, $identity['sub_institute_id'], 'edit')) {
                return true;
            }
        }

        return TaskCustomers::isOwn($identity['sub_institute_id'], $taskId, $identity['user_id']);
    }

    private function fail(string $message, int $code): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message], $code);
    }
}
