<?php

namespace App\Domain\Crm\Sales;

use Illuminate\Support\Facades\DB;

/**
 * The stage history of a Quote: one row of `crm_quote_status_history` each time its stage changes. The ONE place that row is written, so that a person's change
 * (`CrmQuoteController::update`) and the daily check that marks a quote Expired (`QuoteSweep`) leave exactly the same trace. Append-only, like the table.
 */
final class QuoteStageHistory
{
    /** The quote went from `$from` to `$to`; `$changedBy` is the person who did it, or null when nobody did (the daily check). */
    public static function write(int $quoteId, ?string $from, ?string $to, ?int $changedBy): void
    {
        DB::table('crm_quote_status_history')->insert([
            'quote_id' => $quoteId,
            'from_stage' => $from,
            'to_stage' => $to,
            'changed_by' => $changedBy,
            'created_at' => now(),
        ]);
    }
}
