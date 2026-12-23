<?php

namespace App\Domain\AI\ModuleAutomation;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Runs a read-only automation: the reader, analyst and drafter stages of a blueprint, for ONE institute.
 *
 * What it reads is counts and shapes only: how many rows, a breakdown by a status-like column, how many values are
 * missing per column. It never returns a row's content, so no personal data leaves the database through a report. It issues
 * SELECTs only, every one restricted to the institute, and refuses a table the blueprint does not list or one that has
 * no tenant column.
 */
final class G2gReadOnlyRunner
{
    private const MAX_COLUMNS = 12;
    private const TOP = 8;

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /**
     * @param  array<string,mixed>  $bp
     * @return array{ok:bool, summary:string, tables:array<int,array<string,mixed>>, refused:array<int,string>, fingerprint:string, generated_at:string}
     */
    public function run(array $bp, int $inst): array
    {
        $allowed = [];
        foreach ((array) ($bp['tables'] ?? []) as $t) {
            $allowed[(string) $t['name']] = $t;
        }
        $reader = null;
        foreach ((array) ($bp['agents'] ?? []) as $a) {
            if (($a['role'] ?? '') === 'reader') {
                $reader = $a;
            }
        }
        $focus = [];
        foreach ((array) ($bp['agents'] ?? []) as $a) {
            if (($a['role'] ?? '') === 'analyst') {
                $focus = (array) ($a['focus'] ?? []);
            }
        }

        $tables = [];
        $refused = [];
        foreach ((array) ($reader['reads'] ?? []) as $name) {
            $def = $allowed[$name] ?? null;
            if ($def === null || ($def['tenant_column'] ?? null) === null) {
                $refused[] = $name . ($def === null ? ' (not part of this automation)' : ' (no tenant column)');
                continue;
            }
            try {
                $tables[] = $this->describe($name, $def, $inst, $focus[$name] ?? null);
            } catch (Throwable $e) {
                $refused[] = $name . ' (' . $e->getMessage() . ')';
            }
        }

        $total = array_sum(array_column($tables, 'total'));
        $report = [
            'ok' => $tables !== [],
            'summary' => $tables === []
                ? 'Nothing could be read for this institute.'
                : sprintf('%d table(s) read, %s record(s) in total for this institute.', count($tables), number_format($total)),
            'tables' => $tables,
            'refused' => $refused,
            'generated_at' => now()->toIso8601String(),
        ];
        $report['fingerprint'] = sha1(json_encode([$bp['module'] ?? '', $inst, $tables]));

        return $report;
    }

    /** @param array<string,mixed> $def @return array<string,mixed> */
    private function describe(string $table, array $def, int $inst, ?string $focus): array
    {
        $tenant = (string) $def['tenant_column'];
        $columns = array_values(array_filter((array) $def['columns'], static fn ($c) => ! in_array($c, ['id', $tenant, 'created_at', 'updated_at', 'deleted_at'], true)));
        $live = array_flip(Schema::connection($this->db->getName())->getColumnListing($table));
        $columns = array_values(array_filter($columns, static fn ($c) => isset($live[$c])));

        $base = fn () => $this->db->table($table)->where($tenant, $inst)
            ->when(isset($live['deleted_at']), fn ($q) => $q->whereNull('deleted_at'));

        $out = ['name' => $table, 'total' => (int) $base()->count(), 'breakdown' => null, 'missing' => []];

        if ($focus !== null && isset($live[$focus])) {
            $rows = $base()->selectRaw("`{$focus}` as v, COUNT(*) as n")->groupBy($focus)->orderByDesc('n')->limit(self::TOP)->get();
            $out['breakdown'] = ['by' => $focus, 'values' => $rows->map(static fn ($r) => ['value' => $r->v === null ? '(empty)' : (string) $r->v, 'count' => (int) $r->n])->all()];
        }

        if ($out['total'] > 0 && $columns !== []) {
            $pick = array_slice($columns, 0, self::MAX_COLUMNS);
            $sel = [];
            foreach ($pick as $i => $c) {
                $isText = in_array(strtolower((string) Schema::connection($this->db->getName())->getColumnType($table, $c)), ['string', 'text', 'varchar', 'char', 'tinytext', 'mediumtext', 'longtext'], true);
                $cond = $isText ? "(`{$c}` IS NULL OR TRIM(`{$c}`) = '')" : "`{$c}` IS NULL";
                $sel[] = "SUM(CASE WHEN {$cond} THEN 1 ELSE 0 END) as c{$i}";
            }
            $row = (array) $base()->selectRaw(implode(', ', $sel))->first();
            foreach ($pick as $i => $c) {
                $n = (int) ($row["c{$i}"] ?? 0);
                if ($n > 0) {
                    $out['missing'][] = ['column' => $c, 'missing' => $n, 'percent' => round($n * 100 / $out['total'], 1)];
                }
            }
            usort($out['missing'], static fn ($a, $b) => $b['missing'] <=> $a['missing']);
            $out['missing'] = array_slice($out['missing'], 0, self::TOP);
        }

        return $out;
    }
}
