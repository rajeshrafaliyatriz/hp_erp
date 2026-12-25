<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domain\CustomerPortal\ProductProjects;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The link between a product and the Task Management projects that build or serve it (docs/customer-portal/CONTRACT.md section 4.1).
 * GET with `productId` lists a product's projects; with `projectId` it says which products (and which customer implementation) a project belongs to.
 */
class ProductProjectController extends Controller
{
    use ResolvesApiIdentity;

    public function index(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $validator = Validator::make($request->all(), [
            'productId' => 'required_without:projectId|integer',
            'projectId' => 'required_without:productId|integer',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        $tenant = $identity['sub_institute_id'];

        if ($request->filled('productId')) {
            $productId = (int) $request->input('productId');

            return DB::table('g2g_product_master')->where('sub_institute_id', $tenant)->where('id', $productId)->exists()
                ? $this->ok('Projects of the product.', ProductProjects::forProduct($tenant, $productId))
                : $this->fail('Product not found.', 404);
        }
        $projectId = (int) $request->input('projectId');

        return DB::table('task_management_projects')->where('sub_institute_id', $tenant)->where('id', $projectId)->exists()
            ? $this->ok('Products of the project.', ProductProjects::forProject($tenant, $projectId))
            : $this->fail('Project not found.', 404);
    }

    public function store(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $validator = Validator::make($request->all(), ['productId' => 'required|integer', 'projectId' => 'required|integer']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        $result = ProductProjects::link($identity['sub_institute_id'], $identity['user_id'], (int) $request->input('productId'), (int) $request->input('projectId'));

        return $result['ok'] ? $this->ok($result['message'], $result['data'], $result['code']) : $this->fail($result['message'], $result['code']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return ProductProjects::unlink($identity['sub_institute_id'], $id) ? $this->ok('Unlinked.') : $this->fail('Link not found.', 404);
    }

    private function ok(string $message, mixed $data = null, int $code = 200): JsonResponse
    {
        return response()->json(['status' => 1, 'message' => $message, 'data' => $data], $code);
    }

    private function fail(string $message, int $code): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message], $code);
    }
}
