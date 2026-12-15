<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditIntegrity;
use Illuminate\Console\Command;

/** Seals the next settled run of audit events (see App\Domain\Audit\AuditIntegrity). Needs AUDIT_HMAC_KEY. Safe to run as often as you like. */
class AuditSeal extends Command
{
    protected $signature = 'audit:seal {--batch= : events per seal (default config audit.seal.batch)} {--all : keep sealing until nothing settled is left}';

    protected $description = 'Seal the next settled run of audit events (tamper evidence)';

    public function handle(): int
    {
        try {
            do {
                $result = AuditIntegrity::seal($this->option('batch') !== null ? (int) $this->option('batch') : null);
                $this->line($result['message']);
            } while ($this->option('all') && $result['sealed']);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
