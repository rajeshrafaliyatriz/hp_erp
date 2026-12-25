<?php

namespace App\Http\Controllers\Api\Portal;

use App\Domain\CustomerPortal\Auth\PortalThrottle;
use App\Domain\CustomerPortal\DocumentPdf;
use App\Domain\CustomerPortal\PortalDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Quotations and invoices (docs/customer-portal/CONTRACT.md section 5). Without the billing permission they do not exist. */
class BillingController extends PortalApiController
{
    public function quotes(Request $request): JsonResponse
    {
        $who = $this->who($request);

        return $who->billing ? $this->ok('Your quotations.', PortalDocuments::quotes($who->tenant, $who->organizationId)) : $this->notFound();
    }

    public function quote(Request $request, int $id): JsonResponse
    {
        $who = $this->who($request);
        $quote = $who->billing ? PortalDocuments::quote($who->tenant, $who->organizationId, $id) : null;

        return $quote === null ? $this->notFound() : $this->ok('Quotation.', $quote);
    }

    public function quotePdf(Request $request, int $id): Response
    {
        $who = $this->who($request);
        $row = $who->billing ? PortalDocuments::findQuote($who->tenant, $who->organizationId, $id) : null;

        if ($row === null) {
            return $this->notFound();
        }

        return $this->tooMany($who->accountId) ?? DocumentPdf::quote($who->tenant, $row);
    }

    public function invoices(Request $request): JsonResponse
    {
        $who = $this->who($request);

        return $who->billing ? $this->ok('Your invoices.', PortalDocuments::invoices($who->tenant, $who->organizationId)) : $this->notFound();
    }

    public function invoice(Request $request, int $id): JsonResponse
    {
        $who = $this->who($request);
        $invoice = $who->billing ? PortalDocuments::invoice($who->tenant, $who->organizationId, $id) : null;

        return $invoice === null ? $this->notFound() : $this->ok('Invoice.', $invoice);
    }

    public function invoicePdf(Request $request, int $id): Response
    {
        $who = $this->who($request);
        $row = $who->billing ? PortalDocuments::findInvoice($who->tenant, $who->organizationId, $id) : null;

        if ($row === null) {
            return $this->notFound();
        }

        return $this->tooMany($who->accountId) ?? DocumentPdf::invoice($who->tenant, $row);
    }

    /** Making a PDF takes real work, so one account asks for only so many a minute. */
    private function tooMany(int $accountId): ?JsonResponse
    {
        return PortalThrottle::over('pdf', (string) $accountId, 30, 60) ? $this->fail('Too many downloads. Please wait a minute.', 429) : null;
    }
}
