<?php

namespace App\Console\Commands;

use App\Domain\CustomerPortal\CustomerProducts;
use App\Services\Crm\DealOutcomes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Applies the purchase rule (CustomerProducts::applyPurchaseRule) to deals won before it existed: the organisation gets the deal's product, and the deal's
 * quotes, sales orders and invoices get the organisation. A dry run unless --apply is given; repeating it changes nothing.
 *
 *   php artisan portal:backfill                        (dry run, every organisation that has opportunities)
 *   php artisan portal:backfill --tenant=6             (dry run for one)
 *   php artisan portal:backfill --tenant=6 --apply     (each deal in its own transaction)
 *
 * A won deal with no organisation is left alone and listed: making the organisation is the job of the win itself (OpportunityWon), not of this command.
 */
class PortalBackfill extends Command
{
    protected $signature = 'portal:backfill
        {--apply : Write the changes (default: only count them)}
        {--tenant= : One organisation (sub_institute_id); every one when omitted}';

    protected $description = 'Record the customer products of deals already won. Dry run unless --apply.';

    public function handle(DealOutcomes $outcomes): int
    {
        if (! Schema::hasTable('crm_opportunities') || ! Schema::hasTable('crm_organizations') || ! Schema::hasTable('crm_customer_products')) {
            $this->error('The CRM and Customer Portal tables are needed: run the migrations first.');

            return self::FAILURE;
        }
        $option = (string) $this->option('tenant');
        if ($option !== '' && (! ctype_digit($option) || (int) $option <= 0)) {
            $this->error('--tenant must be a whole number above 0.');

            return self::INVALID;
        }
        $tenants = $option !== ''
            ? [(int) $option]
            : DB::table('crm_opportunities')->whereNull('deleted_at')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($id) => (int) $id)->all();
        $apply = (bool) $this->option('apply');
        $code = self::SUCCESS;

        $this->line(($apply ? 'APPLY' : 'DRY RUN').' on connection '.DB::getDefaultConnection());
        foreach ($tenants as $tenant) {
            try {
                $stage = $outcomes->wonStage($tenant);
            } catch (\Throwable $e) {
                // Writing on a guessed stage could record purchases that never happened: this organisation is skipped instead.
                $this->error("Organisation {$tenant}: its won stage could not be read (".class_basename($e).'). Skipped.');
                $code = self::FAILURE;

                continue;
            }
            if ($this->backfill($tenant, $stage, $apply) > 0) {
                $code = self::FAILURE;
            }
        }
        $this->line($apply ? 'Done. Running it again changes nothing.' : 'Dry run: nothing was written. Run again with --apply to write.');

        return $code;
    }

    /** One organisation: prints what was (or would be) done and returns how many deals failed. */
    private function backfill(int $tenant, string $stage, bool $apply): int
    {
        $total = ['won' => 0, 'created' => 0, 'quotes' => 0, 'salesOrders' => 0, 'invoices' => 0, 'noProduct' => 0];
        $noOrganization = [];
        $failed = [];

        DB::table('crm_opportunities')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereRaw('TRIM(sales_stage) = ?', [$stage])
            ->chunkById(200, function ($deals) use ($tenant, $stage, $apply, &$total, &$noOrganization, &$failed) {
                foreach ($deals as $deal) {
                    // The database compares words loosely; the win rule does not (capitals count).
                    if (trim((string) $deal->sales_stage) !== $stage) {
                        continue;
                    }
                    $total['won']++;
                    $organizationId = (int) ($deal->organization_id ?? 0);
                    if ($organizationId <= 0 || ! DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $organizationId)->whereNull('deleted_at')->exists()) {
                        $noOrganization[] = (int) $deal->id;

                        continue;
                    }
                    if ((int) ($deal->product_master_id ?? 0) <= 0) {
                        $total['noProduct']++;
                    }
                    try {
                        $done = DB::transaction(fn () => CustomerProducts::applyPurchaseRule($tenant, $deal, $organizationId, null, ! $apply, $this->wonOn($deal, $stage)));
                    } catch (\Throwable $e) {
                        Log::warning('portal.backfill_failed', ['opportunity' => (int) $deal->id, 'error' => class_basename($e), 'detail' => $e->getMessage()]);
                        $failed[] = (int) $deal->id;

                        continue;
                    }
                    $total['created'] += $done['created'] ? 1 : 0;
                    foreach (['quotes', 'salesOrders', 'invoices'] as $key) {
                        $total[$key] += $done[$key];
                    }
                }
            });

        $verb = $apply ? '' : ' to be';
        $this->line('');
        $this->line("Organisation {$tenant} (won stage \"{$stage}\"): {$total['won']} won deal(s)");
        $this->line("  customer products{$verb} added: {$total['created']}");
        $this->line("  quotes{$verb} given their organisation: {$total['quotes']}");
        $this->line("  sales orders{$verb} given their organisation: {$total['salesOrders']}");
        $this->line("  invoices{$verb} given their organisation: {$total['invoices']}");
        $this->line("  deals with no product (no customer product for them): {$total['noProduct']}");
        if ($noOrganization !== []) {
            $this->warn('  deals left alone because they have no organisation, opportunity ids: '.implode(', ', $noOrganization));
        }
        if ($failed !== []) {
            $this->error('  deals that failed (see the log), opportunity ids: '.implode(', ', $failed));
        }

        return count($failed);
    }

    /** The day the deal was won: the last move into the won stage; else its closing date when that is not in the future; else today. */
    private function wonOn(object $deal, string $stage): string
    {
        if (Schema::hasTable('crm_opportunity_stage_history')) {
            $moved = DB::table('crm_opportunity_stage_history')->where('opportunity_id', $deal->id)->whereRaw('TRIM(to_stage) = ?', [$stage])->max('created_at');
            if ($moved) {
                return substr((string) $moved, 0, 10);
            }
        }
        $closing = CustomerProducts::day($deal->closing_date ?? null);
        $today = now()->toDateString();

        return $closing !== null && $closing <= $today ? $closing : $today;
    }
}
