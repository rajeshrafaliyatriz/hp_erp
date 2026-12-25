<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domain\CustomerPortal\TaskCustomers;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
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

        return $this->customer($identity['sub_institute_id'], (int) $request->input('taskId'), 'Customer of the task.');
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
        $result = TaskCustomers::set($identity['sub_institute_id'], $identity['user_id'], $taskId, $organisationId);

        return $result['ok'] ? $this->customer($identity['sub_institute_id'], $taskId, $result['message']) : $this->fail($result['message'], $result['code']);
    }

    private function customer(int $tenant, int $taskId, string $message): JsonResponse
    {
        $customer = TaskCustomers::of($tenant, $taskId);

        return $customer === null ? $this->fail('Task not found.', 404) : response()->json(['status' => 1, 'message' => $message, 'data' => $customer]);
    }

    private function fail(string $message, int $code): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message], $code);
    }
}
