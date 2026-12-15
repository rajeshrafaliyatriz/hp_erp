<?php

namespace App\Console\Commands;

use App\Support\ColumnExists;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills `tblcustom_fields.live_key` for the ACTIVE definitions that were made before the column existed (CONTRACT.md section 6, migration 1).
 *
 * `live_key` is "<organisation>|<table>|<name>" while a field is active and NULL once it is hidden or removed; a UNIQUE index on it is what makes "one organisation, one kind of record, one
 * name" impossible to break even when two requests race. The migration adds the column empty (several NULLs are allowed, so the old rows are valid at once); this fills it.
 *
 * DATA, so it is a command and not a migration (docs/agentic-crm/DB-RULES.md): DRY RUN BY DEFAULT, `--apply` writes, one transaction per organisation, a filled value is never overwritten, a
 * row whose key is already taken is LISTED and left alone (never renamed), and a second run changes nothing.
 *
 *   php artisan fields:backfill-live-key                              (dry run: counts and conflicts)
 *   php artisan fields:backfill-live-key --apply
 *   php artisan fields:backfill-live-key --connection=live --apply    (db3)
 */
class FieldsBackfillLiveKey extends Command
{
    protected $signature = 'fields:backfill-live-key {--apply : write the keys (without it nothing is changed)} {--connection= : the database connection (default: the application\'s own)} {--summary= : write a JSON summary to this file}';

    protected $description = 'Fill the unique live_key of active custom field definitions that predate it (dry run unless --apply)';

    public function handle(): int
    {
        $connection = trim((string) $this->option('connection')) ?: null;
        $db = DB::connection($connection);
        $apply = (bool) $this->option('apply');

        if (! ColumnExists::has('tblcustom_fields', 'live_key', $connection)) {
            $this->error('tblcustom_fields has no live_key column on this connection: run migration 2027_01_16_090000 first. Nothing was changed.');

            return self::FAILURE;
        }

        $taken = $db->table('tblcustom_fields')->whereNotNull('live_key')->pluck('id', 'live_key')->all();
        $rows = $db->table('tblcustom_fields')->where('is_deleted', 'N')->where('status', 1)->whereNull('live_key')
            ->orderBy('id')->get(['id', 'table_name', 'field_name', 'sub_institute_id', 'scope']);

        $plan = [];
        $conflicts = [];

        foreach ($rows as $row) {
            $platform = (string) ($row->scope ?? '') === 'platform' || $row->sub_institute_id === null;
            $key = ($platform ? 'platform' : (string) $row->sub_institute_id) . '|' . $row->table_name . '|' . $row->field_name;

            if (isset($taken[$key]) || isset($plan[$key])) {
                $conflicts[] = ['id' => (int) $row->id, 'live_key' => $key, 'taken_by' => (int) ($taken[$key] ?? $plan[$key]['id'])];

                continue;
            }

            $plan[$key] = ['key' => $key, 'id' => (int) $row->id, 'org' => $platform ? 0 : (int) $row->sub_institute_id];
        }

        $written = 0;

        if ($apply) {
            foreach (collect($plan)->groupBy('org') as $items) {
                $db->transaction(function () use ($db, $items, &$written): void {
                    foreach ($items as $item) {
                        // `whereNull` again: a value somebody filled since the read is never overwritten.
                        $written += $db->table('tblcustom_fields')->where('id', $item['id'])->whereNull('live_key')->update(['live_key' => $item['key']]);
                    }
                });
            }
        }

        $summary = [
            'connection' => $connection ?? config('database.default'),
            'mode' => $apply ? 'apply' : 'dry run',
            'active_rows_without_a_key' => $rows->count(),
            'to_fill' => count($plan),
            'written' => $written,
            'conflicts' => $conflicts,
        ];

        $this->line(sprintf(
            '%s on "%s": %d active definition(s) without a key; %d to fill; %d written; %d conflict(s).',
            $summary['mode'], $summary['connection'], $summary['active_rows_without_a_key'], $summary['to_fill'], $written, count($conflicts),
        ));

        foreach ($conflicts as $conflict) {
            $this->warn(sprintf('  field %d wants "%s", which field %d already holds: left alone (rename one of them in Field settings).', $conflict['id'], $conflict['live_key'], $conflict['taken_by']));
        }

        if (! $apply && $plan !== []) {
            $this->line('Nothing was changed. Run again with --apply to write the keys.');
        }

        if (($path = trim((string) $this->option('summary'))) !== '') {
            file_put_contents($path, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return self::SUCCESS;
    }
}
