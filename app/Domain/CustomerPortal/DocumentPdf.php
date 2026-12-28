<?php

namespace App\Domain\CustomerPortal;

use App\Services\Crm\DocumentNumbers;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The customer's copy of a quotation or an invoice: the same Blade view and the same data as the staff PDF (docs/customer-portal/CONTRACT.md section 3), made on
 * the fly and NOT written to the document library, so opening it changes nothing. THE CALLER proves the document is theirs first (PortalDocuments).
 *
 * Everything the view prints is read here scoped to the tenant of the document.
 */
final class DocumentPdf
{
    public static function quote(int $tenant, object $quote): Response
    {
        $html = view('crm.quotes.pdf', [
            'quote' => self::withNames($tenant, $quote),
            'lineItems' => DB::table('crm_quote_line_items')->where('quote_id', $quote->id)->orderBy('sequence_no')->get(),
            'schoolName' => self::letterhead($tenant),
            'assignedToName' => self::assignedTo($tenant, $quote),
        ])->render();

        return self::attachment($html, 'quote_' . DocumentNumbers::fileSafe((string) $quote->quote_no) . '.pdf');
    }

    public static function invoice(int $tenant, object $invoice): Response
    {
        $html = view('crm.invoices.pdf', [
            'invoice' => self::withNames($tenant, $invoice),
            'lineItems' => DB::table('crm_invoice_line_items')->where('invoice_id', $invoice->id)->orderBy('sequence_no')->get(),
            'schoolName' => self::letterhead($tenant),
            'assignedToName' => self::assignedTo($tenant, $invoice),
            'balanceDue' => round((float) $invoice->total - (float) $invoice->amount_paid, 2),
        ])->render();

        return self::attachment($html, 'invoice_' . DocumentNumbers::fileSafe((string) $invoice->invoice_no) . '.pdf');
    }

    /** The staff query joins these two names onto the row; the view reads them off it. */
    private static function withNames(int $tenant, object $document): object
    {
        $row = clone $document;
        $row->organization_name = $document->organization_id
            ? DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $document->organization_id)->value('name')
            : null;
        $contact = $document->contact_id
            ? DB::table('crm_contacts')->where('sub_institute_id', $tenant)->where('id', $document->contact_id)->first(['first_name', 'last_name'])
            : null;
        $row->contact_name = $contact ? CustomerProducts::personName($contact->first_name, $contact->last_name) : null;

        return $row;
    }

    private static function letterhead(int $tenant): ?string
    {
        return DB::table('school_setup')->where('id', $tenant)->value('ReceiptHeader');
    }

    private static function assignedTo(int $tenant, object $document): ?string
    {
        if (! $document->assigned_to) {
            return null;
        }

        $user = DB::table('tbluser')->where('id', $document->assigned_to)->where('sub_institute_id', $tenant)->first(['first_name', 'last_name']);

        return $user ? CustomerProducts::personName($user->first_name, $user->last_name) : null;
    }

    private static function attachment(string $html, string $fileName): Response
    {
        $options = new Options();
        // The views use no remote resource, so nothing the document says can make the server fetch anything.
        $options->set('isRemoteEnabled', false);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $pdf = (string) $dompdf->output();

        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) strlen($pdf),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
