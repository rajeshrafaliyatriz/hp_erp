<?php

namespace App\Domain\Crm\Sales;

/**
 * A quote that already has a live (not deleted) sales order cannot be turned into a second one. Thrown by SalesDocuments::salesOrderFromQuote after it has locked the quote's row, and carrying the
 * order that is already there, so each caller can answer with it: the screen's conversion answers 409 and names the order (so the quote page can open it), the automation records its step as skipped.
 */
final class OrderAlreadyExists extends \RuntimeException
{
    public function __construct(public readonly int $salesOrderId, public readonly int $quoteId)
    {
        parent::__construct("A sales order already exists for this quote (sales order {$salesOrderId}).");
    }
}
