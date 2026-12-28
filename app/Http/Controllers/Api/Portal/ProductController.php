<?php

namespace App\Http\Controllers\Api\Portal;

use App\Domain\CustomerPortal\CustomerView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer's products, how far each one is, and the news about them. Only CustomerView reads that data (docs/customer-portal/CONTRACT.md section 6). */
class ProductController extends PortalApiController
{
    private const UPDATES = 200;

    public function index(Request $request): JsonResponse
    {
        $who = $this->who($request);

        return $this->ok('Your products.', CustomerView::products($who->tenant, $who->organizationId));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $who = $this->who($request);
        $product = CustomerView::product($who->tenant, $who->organizationId, $id);

        return $product === null ? $this->notFound() : $this->ok('Product.', $product);
    }

    public function updates(Request $request): JsonResponse
    {
        $who = $this->who($request);

        return $this->ok('Updates.', CustomerView::updates($who->tenant, $who->organizationId, null, self::UPDATES));
    }
}
