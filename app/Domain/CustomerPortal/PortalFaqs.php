<?php

namespace App\Domain\CustomerPortal;

use App\Domain\CustomerPortal\Auth\PortalSession;
use Illuminate\Support\Facades\DB;

/**
 * The questions and answers a customer may read (docs/customer-portal/CONTRACT.md sections 1 and 5): published AND marked for the portal, and either general or
 * about a product their organisation has (one that is shown to the portal and not cancelled). The answers are text written by staff: show them as text.
 */
final class PortalFaqs
{
    private const LIMIT = 200;

    /**
     * @param  int|null  $customerProductId  only the questions about this product of theirs
     * @return list<array<string, mixed>>|null null when that product is not theirs
     */
    public static function search(PortalSession $session, string $search, ?int $customerProductId): ?array
    {
        $products = DB::table('crm_customer_products')
            ->where('sub_institute_id', $session->tenant)
            ->where('organization_id', $session->organizationId)
            ->where('portal_visible', 1)
            ->where('status', '!=', 'cancelled')
            ->whereNull('deleted_at')
            ->pluck('product_master_id', 'id');

        if ($customerProductId !== null && ! $products->has($customerProductId)) {
            return null;
        }

        $query = DB::table('crm_faqs as f')
            ->leftJoin('g2g_product_master as pm', fn ($join) => $join->on('pm.id', '=', 'f.product_master_id')->on('pm.sub_institute_id', '=', 'f.sub_institute_id'))
            ->where('f.sub_institute_id', $session->tenant)
            ->where('f.status', 'Published')
            ->where('f.portal_visible', 1)
            ->whereNull('f.deleted_at');

        if ($customerProductId !== null) {
            $query->where('f.product_master_id', (int) $products[$customerProductId]);
        } else {
            $query->where(fn ($q) => $q->whereNull('f.product_master_id')->orWhereIn('f.product_master_id', $products->map(fn ($id) => (int) $id)->unique()->values()->all()));
        }

        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(fn ($q) => $q->where('f.question', 'like', $like)->orWhere('f.answer', 'like', $like));
        }

        return $query->orderByDesc('f.id')->limit(self::LIMIT)->get(['f.id', 'f.question', 'f.answer', 'f.category', 'pm.name as product_name'])
            ->map(fn (object $row) => [
                'id' => (string) $row->id,
                'question' => (string) $row->question,
                'answer' => (string) $row->answer,
                'category' => $row->category,
                'productName' => $row->product_name,
            ])->all();
    }
}
