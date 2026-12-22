<?php

namespace App\Domain\Audit\Legacy;

use App\Domain\Audit\AuditSchema;
use Illuminate\Support\Facades\DB;

/**
 * COPY THE OLD AUDIT TRAILS INTO `g2g_audit_legacy`. A DRY RUN WRITES NOTHING.
 *
 * Reads each old trail in id order, in chunks, maps every row (LegacyMapper), and either only counts (dry run) or inserts the rows that are not there yet. The same old row is never
 * copied twice: UNIQUE (sub_institute_id, source_table, source_id) in the table, and a look-up before every insert so that a repeated run reports "already there" instead of failing.
 * Every import has a batch id; a rollback deletes exactly that batch from the copy. The old tables are only read.
 *
 * The result of a run is a plain array so the command can print it and a test can assert on it:
 *   sources[table] = { present, rows, imported, existing, skipped, cut, cut_but_valid, system, skip_reasons[reason]=n, examples[], by[tenant][month] = {rows,imported,existing,skipped} }
 * and for every source: rows = imported + existing + skipped (the reconciliation).
 */
final class LegacyBackfill
{
    private const INSERT_SLICE = 40; // rows per INSERT statement: stays far below sqlite's old 999-variable limit
    /** An old row and the event of the same action are written by the same request: seconds apart at most (the floor writes after the response). */
    public const SUPERSEDED_WINDOW_SECONDS = 10;

    /** @return list<string> the old tables a `--source` value names ('all', a table name, or the short alias) */
    public static function tablesFor(string $source): array
    {
        $all = array_keys((array) config('audit_legacy.sources', []));

        if ($source === '' || $source === 'all') {
            return $all;
        }

        foreach ((array) config('audit_legacy.sources', []) as $table => $definition) {
            if ($source === $table || $source === ($definition['alias'] ?? null)) {
                return [$table];
            }
        }

        return [];
    }

    public static function newBatchId(): string
    {
        return (string) config('audit_legacy.batch_prefix', 'bf-') . now()->utc()->format('Ymd-His');
    }

    /**
     * @param list<string> $tables
     * @return array{batch: string, apply: bool, table_present: bool, sources: array<string, array<string,mixed>>}
     */
    public function run(array $tables, bool $apply, string $batchId): array
    {
        $tablePresent = AuditSchema::hasLegacyTable();

        if ($apply && ! $tablePresent) {
            throw new \RuntimeException('g2g_audit_legacy does not exist on this database. Run its migration first: php artisan migrate --path=database/migrations/2027_01_15_092000_create_g2g_audit_legacy.php');
        }

        $report = ['batch' => $batchId, 'apply' => $apply, 'table_present' => $tablePresent, 'sources' => []];
        $importedAt = now()->utc()->format('Y-m-d H:i:s.v');

        foreach ($tables as $table) {
            $report['sources'][$table] = $this->source($table, $apply, $tablePresent, $batchId, $importedAt);
        }

        return $report;
    }

    /** Delete exactly the rows of one batch from the copy. The old tables are never touched. @return int rows deleted */
    public function rollback(string $batchId): int
    {
        if (! AuditSchema::hasLegacyTable()) {
            return 0;
        }

        return DB::table('g2g_audit_legacy')->where('batch_id', $batchId)->delete();
    }

    /** @return array<string, int> how many rows of a batch each old table has (for the rollback report) */
    public function batchCounts(string $batchId): array
    {
        if (! AuditSchema::hasLegacyTable()) {
            return [];
        }

        $counts = [];

        foreach (DB::table('g2g_audit_legacy')->where('batch_id', $batchId)->selectRaw('source_table, COUNT(*) as n')->groupBy('source_table')->get() as $row) {
            $counts[(string) $row->source_table] = (int) $row->n;
        }

        return $counts;
    }

    // ------------------------------------------------------------------------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function source(string $table, bool $apply, bool $tablePresent, string $batchId, string $importedAt): array
    {
        $result = [
            'present' => $this->tableExists($table), 'rows' => 0, 'imported' => 0, 'existing' => 0, 'skipped' => 0,
            'cut' => 0, 'cut_but_valid' => 0, 'system' => 0, 'skip_reasons' => [], 'examples' => [], 'by' => [],
        ];

        if (! $result['present']) {
            return $result;
        }

        $chunk = max(1, (int) config('audit_legacy.chunk', 500));
        $last = 0;
        $firstOfKind = [];
        $morePlain = [];

        while (true) {
            $rows = DB::table($table)->where('id', '>', $last)->orderBy('id')->limit($chunk)->get();

            if ($rows->isEmpty()) {
                break;
            }

            $last = (int) $rows->last()->id;
            $mapped = [];
            $ids = [];

            foreach ($rows as $source) {
                $one = LegacyMapper::map($table, $source, $batchId, $importedAt);
                $tenant = isset($one['skip']) ? (int) ($source->sub_institute_id ?? 0) : (int) $one['row']['sub_institute_id'];
                $month = isset($one['skip']) ? $this->month($source->created_at ?? null) : substr((string) $one['row']['occurred_at'], 0, 7);

                $result['rows']++;
                $result['by'][$tenant][$month]['rows'] = ($result['by'][$tenant][$month]['rows'] ?? 0) + 1;

                if (isset($one['skip'])) {
                    $result['skipped']++;
                    $result['skip_reasons'][$one['skip']] = ($result['skip_reasons'][$one['skip']] ?? 0) + 1;
                    $result['by'][$tenant][$month]['skipped'] = ($result['by'][$tenant][$month]['skipped'] ?? 0) + 1;

                    continue;
                }

                $result['cut'] += $one['cut'] ? 1 : 0;
                $result['cut_but_valid'] += $one['cut_but_valid'] ? 1 : 0;
                $result['system'] += $one['system'] ? 1 : 0;
                $ids[(int) $source->id] = true;
                $mapped[(int) $source->id] = ['one' => $one, 'tenant' => $tenant, 'month' => $month];
            }

            $existing = $tablePresent && $ids !== []
                ? array_flip(array_map('intval', DB::table('g2g_audit_legacy')->where('source_table', $table)->whereIn('source_id', array_keys($ids))->pluck('source_id')->all()))
                : [];
            $superseded = $this->supersededIds($mapped);
            $fresh = [];

            foreach ($mapped as $id => $entry) {
                $by = &$result['by'][$entry['tenant']][$entry['month']];

                if (isset($superseded[$id])) {
                    // The same action is already in the event store: the module's route now writes a real event, so the old trail's copy would show it twice.
                    $result['skipped']++;
                    $result['skip_reasons']['superseded_by_event'] = ($result['skip_reasons']['superseded_by_event'] ?? 0) + 1;
                    $by['skipped'] = ($by['skipped'] ?? 0) + 1;
                } elseif (isset($existing[$id])) {
                    $result['existing']++;
                    $by['existing'] = ($by['existing'] ?? 0) + 1;
                } else {
                    $result['imported']++;
                    $by['imported'] = ($by['imported'] ?? 0) + 1;
                    $fresh[] = $entry['one']['row'];
                    $this->example($firstOfKind, $morePlain, $entry['one']);
                }

                unset($by);
            }

            if ($apply && $fresh !== []) {
                DB::transaction(function () use ($fresh) {
                    foreach (array_chunk($fresh, self::INSERT_SLICE) as $slice) {
                        DB::table('g2g_audit_legacy')->insert($slice);
                    }
                });
            }
        }

        $result['examples'] = $this->examples($firstOfKind, $morePlain);
        ksort($result['by']);

        foreach ($result['by'] as $tenant => $months) {
            ksort($months);
            $result['by'][$tenant] = $months;
        }

        return $result;
    }

    /**
     * Keep the first row of each kind (an ordinary row, a row whose change the old log cut short, a row done by the system) and the first few ordinary rows.
     *
     * @param array<string, array<string,mixed>> $firstOfKind
     * @param list<array<string,mixed>> $morePlain
     * @param array<string,mixed> $one
     */
    /**
     * The old rows whose action the EVENT STORE already holds. Since the routes of Capability, Performance and Onboarding are declared to the Audit Log, one action writes the old
     * trail row (the controller's own helper) AND a real event (the coverage floor): copying the old row as well would list the action twice in the central list and in the module
     * view. A row is "the same action" when an event of the same organisation, the same module and the same person was recorded within WINDOW seconds of it.
     *
     * Deliberately forgiving in one direction: if a different action of the same person in the same module falls into the same few seconds, the older row is left uncopied, and the
     * event that IS in the store still tells that the person did something there. Showing an action twice is the failure this removes.
     *
     * @param array<int, array{one: array<string,mixed>, tenant: int, month: string}> $mapped
     * @return array<int, true> source id => true
     */
    private function supersededIds(array $mapped): array
    {
        if ($mapped === [] || ! \Illuminate\Support\Facades\Schema::hasTable('g2g_event') || ! \Illuminate\Support\Facades\Schema::hasColumn('g2g_event', 'module')) {
            return [];
        }

        $window = self::SUPERSEDED_WINDOW_SECONDS;
        $times = array_map(static fn (array $e) => strtotime((string) $e['one']['row']['occurred_at'] . ' UTC') ?: 0, $mapped);
        $from = gmdate('Y-m-d H:i:s', min($times) - $window);
        $to = gmdate('Y-m-d H:i:s', max($times) + $window + 1);
        $tenants = array_values(array_unique(array_map(static fn (array $e) => (int) $e['tenant'], $mapped)));
        $modules = array_values(array_unique(array_map(static fn (array $e) => (string) $e['one']['row']['module'], $mapped)));

        $events = [];

        foreach (DB::table('g2g_event')->whereIn('sub_institute_id', $tenants)->whereIn('module', $modules)->whereNotNull('actor_id')
            ->where('occurred_at', '>=', $from)->where('occurred_at', '<=', $to)->get(['sub_institute_id', 'module', 'actor_id', 'occurred_at']) as $event) {
            $events[(int) $event->sub_institute_id . '|' . $event->module . '|' . (int) $event->actor_id][] = strtotime((string) $event->occurred_at . ' UTC') ?: 0;
        }

        $superseded = [];

        foreach ($mapped as $id => $entry) {
            $row = $entry['one']['row'];

            if ($row['actor_id'] === null) {
                continue;
            }

            $at = strtotime((string) $row['occurred_at'] . ' UTC') ?: 0;

            foreach ($events[(int) $entry['tenant'] . '|' . $row['module'] . '|' . (int) $row['actor_id']] ?? [] as $eventAt) {
                if (abs($eventAt - $at) <= $window) {
                    $superseded[(int) $id] = true;

                    break;
                }
            }
        }

        return $superseded;
    }

    private function example(array &$firstOfKind, array &$morePlain, array $one): void
    {
        $kind = $one['cut'] ? 'cut' : ($one['system'] ? 'system' : 'plain');
        $example = ['kind' => $kind, 'occurred_at' => $one['row']['occurred_at'], 'summary' => $one['row']['summary']];

        if (! isset($firstOfKind[$kind])) {
            $firstOfKind[$kind] = $example;
        } elseif ($kind === 'plain' && count($morePlain) < 2) {
            $morePlain[] = $example;
        }
    }

    /**
     * Up to three example sentences: one of each kind that exists, in the order plain, cut, system, then more ordinary rows.
     *
     * @param array<string, array<string,mixed>> $firstOfKind
     * @param list<array<string,mixed>> $morePlain
     * @return list<array<string,mixed>>
     */
    private function examples(array $firstOfKind, array $morePlain): array
    {
        $out = [];

        foreach (['plain', 'cut', 'system'] as $kind) {
            if (isset($firstOfKind[$kind])) {
                $out[] = $firstOfKind[$kind];
            }
        }

        return array_slice(array_merge($out, $morePlain), 0, 3);
    }

    private function month(mixed $value): string
    {
        $text = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}/', $text) === 1 && ! str_starts_with($text, '0000') ? substr($text, 0, 7) : 'no time';
    }

    private function tableExists(string $table): bool
    {
        try {
            if (DB::getDriverName() === 'sqlite') {
                return DB::select("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1", [$table]) !== [];
            }

            return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
        } catch (\Throwable) {
            return false;
        }
    }
}
