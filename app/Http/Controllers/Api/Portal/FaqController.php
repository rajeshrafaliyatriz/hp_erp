<?php

namespace App\Http\Controllers\Api\Portal;

use App\Domain\CustomerPortal\PortalFaqs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** The help articles (docs/customer-portal/CONTRACT.md section 5): published ones marked for the portal. */
class FaqController extends PortalApiController
{
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), ['search' => 'nullable|string|max:100', 'productId' => 'nullable|integer|min:1']);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $faqs = PortalFaqs::search(
            $this->who($request),
            trim((string) $request->query('search', '')),
            $request->filled('productId') ? (int) $request->query('productId') : null,
        );

        return $faqs === null ? $this->notFound() : $this->ok('Help articles.', $faqs);
    }
}
