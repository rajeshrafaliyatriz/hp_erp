<?php

namespace App\Domain\CustomerPortal;

use App\Domain\CustomerPortal\Auth\PortalSession;

/**
 * The portal's home page (docs/customer-portal/CONTRACT.md section 5): the products and their progress, what is waiting on the customer, what is open and owed, and
 * the latest news. Everything is read through CustomerView, PortalTickets and PortalDocuments, so nothing here can show what those would not, and the tickets and
 * billing permissions take their parts off the page.
 */
final class PortalDashboard
{
    private const UPDATES = 10;

    private const MOST_ACTIONS = 50;

    public static function build(PortalSession $session): array
    {
        $products = CustomerView::products($session->tenant, $session->organizationId);
        $invoices = $session->billing ? PortalDocuments::awaitingPayment($session->tenant, $session->organizationId) : [];

        return [
            'products' => $products,
            'actions' => array_slice(array_merge(self::steps($session, $products), self::replies($session), self::payments($invoices)), 0, self::MOST_ACTIONS),
            'openTickets' => $session->tickets ? PortalTickets::openCount($session) : 0,
            'unpaid' => $session->billing ? self::unpaid($invoices) : null,
            'updates' => CustomerView::updates($session->tenant, $session->organizationId, null, self::UPDATES),
        ];
    }

    /** The implementation steps that wait for the customer. */
    private static function steps(PortalSession $session, array $products): array
    {
        $actions = [];

        foreach ($products as $product) {
            if (($product['waitingOnYou'] ?? 0) < 1) {
                continue;
            }

            $detail = CustomerView::product($session->tenant, $session->organizationId, (int) $product['id']);

            foreach ($detail['steps'] ?? [] as $step) {
                if ($step['needsYou']) {
                    $actions[] = [
                        'type' => 'step',
                        'title' => $step['title'],
                        'detail' => trim('Waiting for you: ' . $product['productName'], ' :'),
                        'productId' => $product['id'],
                        'dueDate' => $step['dueDate'],
                    ];
                }
            }
        }

        return $actions;
    }

    private static function replies(PortalSession $session): array
    {
        if (! $session->tickets) {
            return [];
        }

        return array_map(fn (array $ticket) => [
            'type' => 'ticket',
            'title' => $ticket['subject'],
            'detail' => "{$ticket['number']} is waiting for your reply",
            'ticketId' => $ticket['id'],
        ], PortalTickets::waiting($session));
    }

    /** @param list<array<string, mixed>> $invoices */
    private static function payments(array $invoices): array
    {
        return array_map(fn (array $invoice) => [
            'type' => 'invoice',
            'title' => "Invoice {$invoice['number']}",
            'detail' => $invoice['overdue'] ? 'Payment is overdue' : 'Payment is due',
            'invoiceId' => $invoice['id'],
            'dueDate' => $invoice['dueDate'],
        ], $invoices);
    }

    /** How many invoices are awaiting payment and how much they add up to, per currency (amounts of different currencies are never added together). */
    private static function unpaid(array $invoices): array
    {
        $totals = [];

        foreach ($invoices as $invoice) {
            $currency = (string) ($invoice['currency'] ?? '');
            $totals[$currency] = round(($totals[$currency] ?? 0) + $invoice['balanceDue'], 2);
        }

        return [
            'count' => count($invoices),
            'totals' => array_map(fn (string $currency, float $amount) => ['currency' => $currency !== '' ? $currency : null, 'amount' => $amount], array_keys($totals), array_values($totals)),
        ];
    }
}
