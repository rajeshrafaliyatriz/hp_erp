<?php

namespace App\Domain\CustomerPortal;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The quotations and invoices a customer may read (docs/customer-portal/CONTRACT.md sections 1, 3 and 5): their own organisation's only, and only the stages that
 * have gone out to them, so a draft or a cancelled one is not there at all. Every column a customer gets is named here; nothing internal (who made it, who it is
 * assigned to, the billing address book) is carried along. The controller checks the billing permission first.
 */
final class PortalDocuments
{
    public const QUOTE_STAGES = ['Sent', 'Accepted', 'Rejected', 'Revised', 'Expired'];

    public const INVOICE_STAGES = ['Sent', 'Paid', 'Credit Invoice'];

    /** The one stage whose balance the customer is still being asked for: Paid is settled, and a credit note is not a bill. */
    private const AWAITING_PAYMENT = 'Sent';

    private const LIMIT = 200;

    /** @return list<array<string, mixed>> Quote[], newest first */
    public static function quotes(int $tenant, int $organizationId): array
    {
        return self::visible('crm_quotes', 'quote_stage', self::QUOTE_STAGES, $tenant, $organizationId)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (object $row) => self::quoteSummary($row))->all();
    }

    /** The row when this customer may read it, else null: not theirs, never sent to them, cancelled or gone. */
    public static function findQuote(int $tenant, int $organizationId, int $id): ?object
    {
        return self::visible('crm_quotes', 'quote_stage', self::QUOTE_STAGES, $tenant, $organizationId)->where('id', $id)->first();
    }

    /** @return array<string, mixed>|null */
    public static function quote(int $tenant, int $organizationId, int $id): ?array
    {
        $row = self::findQuote($tenant, $organizationId, $id);

        return $row === null ? null : self::quoteSummary($row) + self::breakdown($row, self::lines('crm_quote_line_items', 'quote_id', (int) $row->id));
    }

    /** @return list<array<string, mixed>> Invoice[], newest first */
    public static function invoices(int $tenant, int $organizationId): array
    {
        return self::visible('crm_invoices', 'invoice_stage', self::INVOICE_STAGES, $tenant, $organizationId)
            ->orderByDesc('invoice_date')->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (object $row) => self::invoiceSummary($row))->all();
    }

    public static function findInvoice(int $tenant, int $organizationId, int $id): ?object
    {
        return self::visible('crm_invoices', 'invoice_stage', self::INVOICE_STAGES, $tenant, $organizationId)->where('id', $id)->first();
    }

    /** @return array<string, mixed>|null */
    public static function invoice(int $tenant, int $organizationId, int $id): ?array
    {
        $row = self::findInvoice($tenant, $organizationId, $id);

        return $row === null ? null : self::invoiceSummary($row) + self::breakdown($row, self::lines('crm_invoice_line_items', 'invoice_id', (int) $row->id));
    }

    /**
     * The invoices that still have money to pay, the longest due first: the dashboard's total and reminders.
     *
     * @return list<array<string, mixed>>
     */
    public static function awaitingPayment(int $tenant, int $organizationId): array
    {
        return self::visible('crm_invoices', 'invoice_stage', [self::AWAITING_PAYMENT], $tenant, $organizationId)
            ->orderBy('due_date')->orderBy('id')->limit(self::LIMIT * 5)->get()
            ->map(fn (object $row) => self::invoiceSummary($row))
            ->filter(fn (array $invoice) => $invoice['balanceDue'] > 0.004)
            ->values()->all();
    }

    private static function visible(string $table, string $stageColumn, array $stages, int $tenant, int $organizationId): Builder
    {
        return DB::table($table)
            ->where('sub_institute_id', $tenant)
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at')
            ->whereIn($stageColumn, $stages);
    }

    private static function quoteSummary(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'number' => (string) $row->quote_no,
            'subject' => (string) $row->subject,
            'stage' => (string) $row->quote_stage,
            'date' => CustomerProducts::day($row->created_at),
            'validTill' => CustomerProducts::day($row->valid_till),
            'currency' => $row->currency,
            'total' => self::amount($row->total),
        ];
    }

    /**
     * Paid, balance and payment status are worked out the way the staff screen does (CrmInvoiceController), with one difference: an invoice the supplier has
     * moved to stage Paid is settled for the customer even when no payment was recorded against it, so it never asks them for money again.
     */
    private static function invoiceSummary(object $row): array
    {
        $total = self::amount($row->total);
        $paid = self::amount($row->amount_paid ?? 0);
        $settled = strcasecmp((string) $row->invoice_stage, 'Paid') === 0;
        $balance = $settled ? 0.0 : round($total - $paid, 2);
        $due = CustomerProducts::day($row->due_date);

        return [
            'id' => (string) $row->id,
            'number' => (string) $row->invoice_no,
            'subject' => (string) $row->subject,
            'stage' => (string) $row->invoice_stage,
            'date' => CustomerProducts::day($row->invoice_date) ?? CustomerProducts::day($row->created_at),
            'dueDate' => $due,
            'currency' => $row->currency,
            'total' => $total,
            'amountPaid' => $paid,
            'balanceDue' => $balance,
            'paymentStatus' => match (true) {
                $settled => 'Paid',
                $total <= 0.0 || $paid <= 0.0 => 'Unpaid',
                $balance <= 0.004 => 'Paid',
                default => 'Partially Paid',
            },
            // Only an invoice still awaiting payment is late: a settled one or a credit note is not chased.
            'overdue' => strcasecmp((string) $row->invoice_stage, self::AWAITING_PAYMENT) === 0 && $balance > 0.004 && $due !== null && $due < now()->toDateString(),
        ];
    }

    private static function breakdown(object $row, array $items): array
    {
        return [
            'items' => $items,
            'subtotal' => self::amount($row->subtotal),
            'discountAmount' => self::amount($row->discount_amount),
            'taxTotal' => self::amount($row->tax_total),
            'shipping' => self::amount($row->shipping_handling_amount),
            'adjustment' => self::amount($row->adjustment),
            'terms' => self::text($row->terms_conditions),
        ];
    }

    /** The lines of a document the caller has already proved is this customer's. */
    private static function lines(string $table, string $column, int $documentId): array
    {
        return DB::table($table)->where($column, $documentId)->orderBy('sequence_no')->orderBy('id')
            ->get(['description', 'quantity', 'unit_price', 'discount_percent', 'tax_name_snapshot', 'tax_percent_snapshot', 'line_total'])
            ->map(fn (object $line) => [
                'description' => (string) $line->description,
                'quantity' => (float) $line->quantity,
                'unitPrice' => self::amount($line->unit_price),
                'discountPercent' => $line->discount_percent === null ? null : (float) $line->discount_percent,
                'taxName' => self::text($line->tax_name_snapshot),
                'taxPercent' => $line->tax_percent_snapshot === null ? null : (float) $line->tax_percent_snapshot,
                'total' => self::amount($line->line_total),
            ])->all();
    }

    private static function amount(mixed $value): float
    {
        return round((float) $value, 2);
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }
}
