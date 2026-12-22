<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSpool;
use App\Services\Events\EventRecorder;
use Illuminate\Console\Command;

/** Writes the events that waited in the spool (the database refused them while the action went on) back into the event store, with their ORIGINAL time. */
class AuditSpoolDrain extends Command
{
    protected $signature = 'audit:spool-drain';

    protected $description = 'Write spooled audit events back into the event store';

    public function handle(): int
    {
        $file = AuditSpool::dir() . DIRECTORY_SEPARATOR . 'pending.jsonl';

        if (! is_file($file)) {
            $this->info('The spool is empty.');

            return self::SUCCESS;
        }

        $kept = [];
        $written = 0;

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $r = json_decode($line, true);

            if (! is_array($r)) {
                $kept[] = $line;

                continue;
            }

            try {
                AuditFacts::stage((array) ($r['facts'] ?? []), (array) ($r['changes'] ?? []), (array) ($r['with'] ?? []));
                app(EventRecorder::class)->record(
                    (string) $r['type'], (int) $r['tenant'], (string) $r['entity_type'], isset($r['entity_id']) ? (int) $r['entity_id'] : null,
                    isset($r['actor']) ? (int) $r['actor'] : null, (array) ($r['payload'] ?? []), null, $r['idempotency_key'] ?? null,
                    $r['correlation'] ?? null, $r['causation'] ?? null, isset($r['acting_for']) ? (int) $r['acting_for'] : null, $r['occurred_at'] ?? null
                );
                $written++;
            } catch (\Throwable $e) {
                $this->warn('kept: ' . ($r['type'] ?? '?') . ' - ' . $e->getMessage());
                $kept[] = $line;
            } finally {
                AuditFacts::clear();
            }
        }

        file_put_contents($file, $kept === [] ? '' : implode(PHP_EOL, $kept) . PHP_EOL);
        $this->info("Written back: {$written}. Still waiting: " . count($kept) . '.');

        return $kept === [] ? self::SUCCESS : self::FAILURE;
    }
}
