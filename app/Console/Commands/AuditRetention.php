<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * WHAT A RETENTION PERIOD WOULD COVER. THIS COMMAND DELETES NOTHING.
 *
 * No deletion code ships with the audit log: a retention period is the owner's decision (config/audit.php `retention_days`, default: keep everything of the security and
 * business tiers, 365 days for ordinary activity). This only counts what such a period would reach, so the decision can be made with numbers. A real archive would run on a
 * privileged path and write its own audit event first.
 */
class AuditRetention extends Command
{
    protected $signature = 'audit:retention {--days= : report this many days instead of the configured period for every tier}';

    protected $description = 'Report (never delete) what a retention period would cover';

    public function handle(): int
    {
        if (! AuditSchema::hasFacts()) {
            $this->error('The audit facts are not installed on this database yet.');

            return self::FAILURE;
        }

        foreach (['security', 'business', 'activity'] as $tier) {
            $days = $this->option('days') !== null ? (int) $this->option('days') : config("audit.retention_days.{$tier}");

            if ($days === null) {
                $this->line(str_pad($tier, 9) . ' kept for ever (no period configured).');

                continue;
            }

            $cutoff = now()->subDays((int) $days)->format('Y-m-d H:i:s');
            $query = DB::table('g2g_event')->where('occurred_at', '<', $cutoff);
            $tier === 'business' ? $query->where(fn ($q) => $q->where('tier', 'business')->orWhereNull('tier')) : $query->where('tier', $tier);
            $this->line(str_pad($tier, 9) . " older than {$days} days: " . $query->count() . ' events would be covered. Nothing was deleted.');
        }

        return self::SUCCESS;
    }
}
