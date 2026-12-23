<?php

namespace App\Domain\Crm\Sales;

use App\Domain\MasterSetup\TenantClock;
use App\Services\Crm\SalesTerms;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The clock-driven half of quote validity (Master Setup > Quote and invoice terms, the owner's answer D28): a quote that is still open and whose valid-till date has passed becomes Expired by itself.
 *
 * THE RULE, exactly:
 *   - a quote in Draft, Sent or Revised (`OPEN_STAGES`) whose `valid_till` is BEFORE today is moved to Expired. "Today" is the day on the ORGANISATION's own clock (`TenantClock`), not the server's UTC
 *     day, so an organisation in India expires its quotes at its own midnight; a quote valid till the 20th is still valid all through the 20th and is marked Expired on the 21st;
 *   - ONLY for an organisation that has saved a number of days for its quotes (`SalesTerms::expiresQuotes`). An organisation with nothing saved is not touched at all, whatever dates its quotes carry:
 *     until it chooses, nothing changes;
 *   - a quote that already led to a sales order is NEVER moved: making a sales order from a quote does not set the quote Accepted, so a quote with at least one sales order of the same organisation
 *     that is not deleted and whose quote is this one has done its work and keeps its stage. An order that is deleted protects nothing, and nor does an order of another organisation;
 *   - Accepted and Rejected are decisions and stay; so do Expired itself, a quote with no stage and a quote with no valid-till date (an empty or zero date is no date). A deleted quote is not
 *     looked at;
 *   - the move is written as a person's stage change is: the stage-history row (`QuoteStageHistory`, the one function the quote screen's own edit uses) with nobody as the one who changed it, and the
 *     `crm.quote.stage_changed` event (`SalesEvents::stageChanged`) with no actor, so the workflows that react to a quote changing stage see it. A quote is moved only if it is still in the stage the
 *     pass read it in, still past its date and still without an order: a second pass, or a person who got there first, changes nothing and writes nothing twice.
 * Idempotent: a quote that is Expired is no longer open, so a second run finds nothing. Nothing here sends a message or touches an invoice.
 *
 * ONE DEFINITION OF "WHICH QUOTES". `movable` writes the conditions once (open, not deleted, a real date, no sales order) and `pastDate` adds the organisation and its day; the discovery of the
 * organisations, the quotes a pass reads, the move of each one and `waiting` (the number the Quote and invoice terms screen shows before anyone saves: "3 open quotes are already past their date")
 * all start from them, so the screen can never promise a number the next pass will not move.
 *
 * Called from `GtmScheduler::tick` (every organisation) and `crm:automation-tick` (one organisation), next to `InvoiceSweep`. It only works when the scheduler runs: until it does, a quote past its
 * date keeps its stage, and the screen that sets the number says so.
 */
final class QuoteSweep
{
    /** The stages a quote is still open in: the only ones this sweep moves. */
    public const OPEN_STAGES = ['Draft', 'Sent', 'Revised'];

    /** The stage a quote past its date is moved to (a value of the shared quote-stage list). */
    public const EXPIRED = 'Expired';

    /** A date earlier than this is not a validity date at all: an empty box that a non-strict database turned into the zero date 0000-00-00 is "no date", not "long past". */
    public const FIRST_REAL_DAY = '1900-01-01';

    /**
     * @param  list<int>|null  $onlyIds  restrict the pass to these quotes (tests); null = every quote
     * @param  int|null  $tenant  restrict the pass to one organisation; null = every organisation
     * @return array{checked: int, expired: int}  `checked` is how many open quotes past their date were looked at (only organisations with a saved number are looked at)
     */
    public static function run(int $limit = 500, ?array $onlyIds = null, ?int $tenant = null): array
    {
        $out = ['checked' => 0, 'expired' => 0];
        $terms = app(SalesTerms::class);

        // Which organisations might have a quote to move. The bound is loose on purpose (an organisation's day is never more than one day ahead of the server's UTC day); each organisation is then
        // asked with its OWN day below.
        $bound = CarbonImmutable::now('UTC')->addDay()->toDateString();
        $tenants = self::movable()->where('crm_quotes.valid_till', '<=', $bound)
            ->when($onlyIds !== null, fn ($q) => $q->whereIn('crm_quotes.id', $onlyIds))->when($tenant !== null, fn ($q) => $q->where('crm_quotes.sub_institute_id', $tenant))
            ->distinct()->orderBy('crm_quotes.sub_institute_id')->pluck('crm_quotes.sub_institute_id');

        foreach ($tenants as $organisation) {
            $organisation = (int) $organisation;
            if ($out['checked'] >= $limit) {
                break;
            }
            if (! $terms->expiresQuotes($organisation)) {
                continue;
            }

            $today = TenantClock::today($organisation);
            $rows = self::pastDate($organisation, $today)->when($onlyIds !== null, fn ($q) => $q->whereIn('crm_quotes.id', $onlyIds))
                ->orderBy('crm_quotes.id')->limit($limit - $out['checked'])->get(['crm_quotes.id', 'crm_quotes.sub_institute_id', 'crm_quotes.quote_stage']);

            foreach ($rows as $quote) {
                $out['checked']++;
                $out['expired'] += self::expire($quote, $today) ? 1 : 0;
            }
        }

        return $out;
    }

    /**
     * How many quotes of an organisation the next pass will move (on the organisation's own day, today unless a day is given): the open quotes already past their date that no sales order was made
     * from. Counted with `pastDate`, the very conditions the pass reads its quotes with, and whether or not the organisation has saved a number (that is a different question: `SalesTerms::expiresQuotes`).
     * A host that has no quotes table has none waiting; any other database error is not hidden.
     */
    public static function waiting(int $organisation, ?string $today = null): int
    {
        try {
            return self::pastDate($organisation, $today ?? TenantClock::today($organisation))->count();
        } catch (QueryException $e) {
            if (! self::isMissingTable($e)) {
                throw $e;
            }

            return 0;
        }
    }

    /**
     * The quotes of one organisation that are past their date on `$today`: exactly the quotes a pass moves for it on that day. A query, so a caller reads them (`get`), counts them (`count`) or moves
     * one (`where` its id and `update`) under the same conditions.
     */
    public static function pastDate(int $organisation, string $today): Builder
    {
        return self::movable()->where('crm_quotes.sub_institute_id', $organisation)->where('crm_quotes.valid_till', '<', $today);
    }

    /**
     * Every quote this sweep may ever move, in every organisation: open (Draft, Sent or Revised), not deleted, with a real valid-till date, and with NO sales order made from it (a sales order of the
     * SAME organisation, not deleted, whose quote is this one). The one place these conditions are written.
     */
    private static function movable(): Builder
    {
        return DB::table('crm_quotes')
            ->whereNull('crm_quotes.deleted_at')
            ->whereIn('crm_quotes.quote_stage', self::OPEN_STAGES)
            ->where('crm_quotes.valid_till', '>', self::FIRST_REAL_DAY)
            ->whereNotExists(function ($orders): void {
                $orders->selectRaw('1')->from('crm_sales_orders as so')
                    ->whereColumn('so.quote_id', 'crm_quotes.id')
                    ->whereColumn('so.sub_institute_id', 'crm_quotes.sub_institute_id')
                    ->whereNull('so.deleted_at');
            });
    }

    /** Move one quote to Expired if it is still in the stage it was read in, still past its date and still without a sales order. True when this call moved it. */
    private static function expire(object $quote, string $today): bool
    {
        $organisation = (int) $quote->sub_institute_id;
        $id = (int) $quote->id;
        $from = $quote->quote_stage === null ? null : (string) $quote->quote_stage;

        $moved = DB::transaction(function () use ($organisation, $id, $from, $today): bool {
            $changed = self::pastDate($organisation, $today)->where('crm_quotes.id', $id)->where('crm_quotes.quote_stage', $from)
                ->update(['quote_stage' => self::EXPIRED, 'updated_at' => now()]);
            if ($changed !== 1) {
                return false;
            }
            QuoteStageHistory::write($id, $from, self::EXPIRED, null);

            return true;
        });

        if ($moved) {
            SalesEvents::stageChanged('quote', $organisation, $id, $from, self::EXPIRED, null);
        }

        return $moved;
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
