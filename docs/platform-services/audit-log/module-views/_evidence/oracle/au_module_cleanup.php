<?php
/**
 * REMOVES the controlled test records of the module-view oracle and PROVES the shared dev database is back to its baseline (21 Dec 2026, track O). DEV database only.
 *
 *   php au_module_cleanup.php [--dry-run] [--out=<report.json>]
 *
 * What it deletes, and nothing else:
 *   1. every row that carries a sentinel organisation id (99701, 99702) in ANY table that has a tenant column (sub_institute_id; school_setup.id),
 *      EXCEPT the rows recorded as BASELINE in au_module_manifest.json (rows that carried a sentinel id before the seed ran: not ours, never deleted);
 *   2. the rights rows of the sentinel profiles and the tokens of the sentinel people;
 *   3. the delivery rows of the sentinel events (g2g_event_delivery has no tenant column);
 *   4. rows the seed or an oracle run INSERTED (table + primary key, read from the binary log by the engine's own account) in tables that have no tenant column.
 *
 * REFUSES (exit 3, nothing deleted) when: the manifest is missing or names other organisations; a row the oracle recorded as inserted sits in a tenant table under a NON-sentinel
 * tenant (the run wrote into somebody else's organisation: that needs a human); a recorded table no longer exists; a planned delete would match a different number of rows than
 * planned (checked inside the transaction, which is then rolled back).
 * REPORTS (does not fix) rows the oracle UPDATED or DELETED in tables without a tenant column: they cannot be restored automatically.
 *
 * Proof printed at the end: the sentinel sweep before and after (all 490+ tenant tables), baseline rows still present, and the ENGINE's account of what this script deleted (binary log)
 * set against the plan, plus the net row balance per table over the whole session (seed + oracle runs + cleanup), which must be zero.
 */

require __DIR__ . '/au_module_common.php';
require __DIR__ . '/au_binlog.php';

au_boot();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$dryRun = in_array('--dry-run', $argv, true);
$outFile = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--out=')) {
        $outFile = substr($a, 6);
    }
}

function refuse(string $why): never
{
    fwrite(STDERR, "REFUSING TO CLEAN UP (nothing was deleted): $why\n");
    exit(3);
}

$manifest = au_read_json(au_manifest_path());
if (!$manifest) {
    refuse('au_module_manifest.json is missing, so the baseline of rows that were not ours is unknown');
}
if (array_values($manifest['organisations'] ?? []) !== AU_SENTINELS) {
    refuse('the manifest names different organisations: ' . json_encode($manifest['organisations'] ?? null));
}
$ledger = au_read_json(au_ledger_path()) ?? ['entries' => [], 'totals' => []];
$baseline = $manifest['baseline_rows'] ?? [];

$tenantTables = au_tenant_tables();

// ---------------------------------------------------------------------------------------------------------------------------------------------------- the plan
$before = au_sweep();
$sentinelProfiles = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', AU_SENTINELS)->pluck('id')->all();
$sentinelUsers = DB::table('tbluser')->whereIn('sub_institute_id', AU_SENTINELS)->pluck('id')->all();
$sentinelEvents = Schema::hasTable('g2g_event') ? DB::table('g2g_event')->whereIn('sub_institute_id', AU_SENTINELS)->pluck('id')->all() : [];

/** @var array<string, array{column:string, text:bool, pk:?string, keep:array, expected:int}> $tenantPlan */
$tenantPlan = [];
foreach ($before['counts'] as $table => $n) {
    $info = $tenantTables[$table];
    $keep = $baseline[$table]['ids'] ?? [];
    $pk = $baseline[$table]['pk'] ?? null;
    if ($keep && !$pk) {
        refuse("table $table has baseline rows but no primary key recorded");
    }
    [$column, $values] = au_tenant_predicate($info);
    $q = DB::table($table)->whereIn($column, $values);
    if ($keep) {
        $q->whereNotIn($pk, $keep);
    }
    $tenantPlan[$table] = $info + ['pk' => $pk, 'keep' => $keep, 'expected' => (int) $q->count(), 'total' => $n];
}

// rows the seed / the oracle inserted, by the engine's account
$recorded = [];
foreach (array_merge([$manifest], $ledger['entries']) as $entry) {
    if (str_starts_with((string) ($entry['source'] ?? ''), 'cleanup:')) {
        continue; // an earlier cleanup's own writes (outbox rows its deletes caused) are in the balance only
    }
    foreach ($entry['inserted'] ?? [] as $row) {
        $recorded[$row['table'] . '|' . json_encode($row['pk'])] = $row;
    }
}
$unrestored = [];
foreach ($ledger['entries'] as $entry) {
    if (str_starts_with((string) ($entry['source'] ?? ''), 'cleanup:')) {
        continue;
    }
    foreach (['updated', 'deleted'] as $kind) {
        foreach ($entry[$kind] ?? [] as $row) {
            if (!isset($tenantTables[$row['table']]) && $row['table'] !== 'personal_access_tokens') { // a sentinel person's token is deleted by this very script
                $unrestored[$row['table'] . '|' . $kind] = ($unrestored[$row['table'] . '|' . $kind] ?? 0) + 1;
            }
        }
    }
}

$extraPlan = []; // tables without a tenant column: table => [pkColumn => [values]]
foreach ($recorded as $row) {
    $table = $row['table'];
    if (!Schema::hasTable($table)) {
        refuse("the oracle recorded an insert into $table, which does not exist here");
    }
    if (isset($tenantTables[$table])) {
        // tenant table: the sweep covers it, but the row must not sit under somebody else's tenant
        $info = $tenantTables[$table];
        $q = DB::table($table);
        foreach ($row['pk'] as $c => $v) {
            $q->where($c, $v);
        }
        $found = $q->first([$info['column']]);
        if ($found !== null) {
            $tenant = (string) $found->{$info['column']};
            // The knowledge-graph TRIGGERS write an outbox row for a write into a table that has no organisation column (a talent-pool member, say), and the row's tenant is then
            // EMPTY. Such a row is a side effect of the oracle's own recorded write (the engine's binlog attributed it to this process by its exact primary key), so it is removed by
            // that key like any other recorded insert. A row with a tenant that is not a sentinel is still a refusal: that is somebody else's data.
            // The same holds for a row that a controller wrote with NO organisation at all (found 21 Dec: `s_skill_matrix` rows added through the employee-profile skills route have
            // `sub_institute_id` NULL, a real bug of that controller): a row the engine attributed to this process by its exact key is the oracle's own, whatever its tenant column says.
            if (trim($tenant) === '' && count($row['pk']) === 1) {
                $extraPlan[$table][array_key_first($row['pk'])][] = reset($row['pk']);
                continue;
            }
            if (!in_array($tenant, array_map('strval', AU_SENTINELS), true)) {
                refuse("a row the oracle inserted into $table (pk " . json_encode($row['pk']) . ") belongs to tenant '$tenant', not to a sentinel organisation: the run wrote into someone else's data");
            }
        }
        continue;
    }
    if (count($row['pk']) !== 1) {
        refuse("recorded insert into $table has a composite or missing primary key: " . json_encode($row['pk']));
    }
    $extraPlan[$table][array_key_first($row['pk'])][] = reset($row['pk']);
}
$planPk = [];
foreach (array_unique(array_merge(array_keys($tenantPlan), ['g2g_graph_outbox'])) as $table) {
    $cols = array_map(static fn ($r) => $r->COLUMN_NAME, DB::select("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_KEY = 'PRI' ORDER BY ORDINAL_POSITION", [$table]));
    $planPk[$table] = count($cols) === 1 ? $cols[0] : null;
}
$tokenCount = $sentinelUsers ? DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluserModel')->whereIn('tokenable_id', $sentinelUsers)->count() : 0;
$deliveryCount = $sentinelEvents ? DB::table('g2g_event_delivery')->whereIn('event_id', $sentinelEvents)->count() : 0;

$plan = [
    'tenant_tables' => array_map(static fn ($p) => ['rows_with_sentinel_id' => $p['total'], 'baseline_kept' => count($p['keep']), 'to_delete' => $p['expected']], $tenantPlan),
    'recorded_inserts_in_tables_without_tenant_column' => array_map(static fn ($cols) => array_map('count', $cols), $extraPlan),
    'tokens_of_sentinel_people' => $tokenCount,
    'delivery_rows_of_sentinel_events' => $deliveryCount,
    'sentinel_profiles' => count($sentinelProfiles), 'sentinel_people' => count($sentinelUsers), 'sentinel_events' => count($sentinelEvents),
    'not_restorable_changes_to_shared_tables' => $unrestored,
];
echo "PLAN\n", json_encode($plan, JSON_PRETTY_PRINT), "\n";

if ($dryRun) {
    echo "dry run: nothing deleted\n";
    exit(0);
}
if (!$tenantPlan && !$extraPlan && !$tokenCount && !$deliveryCount) {
    echo "nothing to clean: no row carries a sentinel id beyond the baseline\n";
}

// ---------------------------------------------------------------------------------------------------------------------------------------------------- execute
$attach = AuBinlog::attach();
$mark = AuBinlog::mark();

$deleted = [];
$run = function (string $label, \Closure $make, ?int $expect) use (&$deleted): bool {
    try {
        $n = $make()->delete();
    } catch (Throwable $e) {
        $deleted[$label . ' (retry)'] = substr($e->getMessage(), 0, 120);

        return false;
    }
    if ($expect !== null && $n !== $expect) {
        throw new RuntimeException("planned to delete $expect rows from $label but the delete matched $n: rolled back");
    }
    $deleted[$label] = ($deleted[$label] ?? 0) + $n;

    return true;
};

try {
    DB::transaction(function () use (&$deleted, $run, $tenantPlan, $tenantTables, $baseline, $planPk, $extraPlan, $sentinelProfiles, $sentinelUsers, $sentinelEvents) {
        if ($sentinelUsers) {
            $run('personal_access_tokens', fn () => DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluserModel')->whereIn('tokenable_id', $sentinelUsers), null);
        }
        if ($sentinelEvents) {
            foreach (array_chunk($sentinelEvents, 500) as $chunk) {
                $run('g2g_event_delivery', fn () => DB::table('g2g_event_delivery')->whereIn('event_id', $chunk), null);
            }
        }
        if ($sentinelProfiles) {
            // by profile (the rights table keeps its tenant as text, NULL or CSV: never scope a grant on it), then the tenant sweep below must find nothing more there
            $run('tblgroupwise_rights_g2g', fn () => DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $sentinelProfiles), null);
        }
        // the rows the oracle's requests inserted into tables WITHOUT an organisation column go FIRST: they can point at a sentinel person (`s_skill_matrix.user_id`), and a person
        // cannot be deleted while a row still points at them (found 21 Dec: foreign key 1451 on tbluser).
        foreach ($extraPlan as $table => $cols) {
            foreach ($cols as $column => $values) {
                foreach (array_chunk(array_values(array_unique($values)), 500) as $chunk) {
                    $run($table, fn () => DB::table($table)->whereIn($column, $chunk), null);
                }
            }
        }
        // the tenant tables, repeatedly: deleting people and organisations makes the knowledge-graph triggers write NEW outbox rows that carry the sentinel id
        $tables = array_values(array_unique(array_merge(array_keys($tenantPlan), ['g2g_graph_outbox'])));
        for ($pass = 1; $pass <= 5; $pass++) {
            $todo = false;
            foreach ($tables as $table) {
                $keep = $baseline[$table]['ids'] ?? [];
                $pk = $baseline[$table]['pk'] ?? null;
                [$column, $values] = au_tenant_predicate($tenantTables[$table]);
                $order = $planPk[$table] ?? null;
                $make = function () use ($table, $column, $values, $keep, $pk, $order) {
                    $q = DB::table($table)->whereIn($column, $values);
                    if ($keep && $pk) {
                        $q->whereNotIn($pk, $keep);
                    }
                    if ($order) {
                        $q->orderByDesc($order); // rows that point at an earlier row of the same table (a folder tree) go first
                    }

                    return $q;
                };
                if ($make()->count() === 0) {
                    continue;
                }
                $todo = true;
                $expect = ($pass === 1 && isset($tenantPlan[$table]) && $table !== 'g2g_graph_outbox' && $table !== 'tblgroupwise_rights_g2g') ? $tenantPlan[$table]['expected'] : null;
                $run($table, $make, $expect);
            }
            if (!$todo) {
                break;
            }
            if ($pass === 5) {
                throw new RuntimeException('after 5 passes some tenant rows could not be deleted (foreign keys?): ' . json_encode(array_filter($deleted, static fn ($k) => str_contains((string) $k, 'retry'), ARRAY_FILTER_USE_KEY)));
            }
        }
    });
} catch (Throwable $e) {
    fwrite(STDERR, 'CLEANUP FAILED AND WAS ROLLED BACK: ' . $e->getMessage() . "\n");
    exit(4);
}

// ---------------------------------------------------------------------------------------------------------------------------------------------------- proof
$after = au_sweep();
$remainingNotBaseline = [];
foreach ($after['counts'] as $table => $n) {
    $keep = $baseline[$table]['ids'] ?? [];
    if ($n !== count($keep)) {
        $remainingNotBaseline[$table] = ['rows_with_sentinel_id' => $n, 'baseline' => count($keep)];
    }
}
foreach ($baseline as $table => $b) {
    $present = DB::table($table)->whereIn($b['pk'], $b['ids'])->count();
    if ($present !== count($b['ids'])) {
        $remainingNotBaseline[$table . ' (baseline rows missing)'] = ['expected' => count($b['ids']), 'present' => $present];
    }
}
$leftover = [];
foreach ($extraPlan as $table => $cols) {
    foreach ($cols as $column => $values) {
        $n = DB::table($table)->whereIn($column, array_unique($values))->count();
        if ($n) {
            $leftover[$table] = $n;
        }
    }
}

$engine = ['status' => 'ok'];
try {
    $slice = AuBinlog::since($mark);
    $changes = au_changes_of($slice);
    $engine['groups'] = count($slice['transactions']);
    $engine['foreign_groups_in_slice'] = $slice['foreign']['groups'];
    $engine['warnings'] = $slice['warnings'];
    $engine['cleanup_engine_totals'] = $changes['totals'];
    au_ledger_append('cleanup:' . date('c'), $changes);
    // net balance over the whole session: everything this track's connections inserted minus deleted, in every table
    $net = [];
    foreach ([$manifest['engine_totals'] ?? [], $ledger['totals'] ?? [], $changes['totals']] as $totals) {
        foreach ($totals as $table => $ops) {
            $net[$table]['INSERT'] = ($net[$table]['INSERT'] ?? 0) + ($ops['INSERT'] ?? 0);
            $net[$table]['DELETE'] = ($net[$table]['DELETE'] ?? 0) + ($ops['DELETE'] ?? 0);
            $net[$table]['UPDATE'] = ($net[$table]['UPDATE'] ?? 0) + ($ops['UPDATE'] ?? 0);
        }
    }
    $balance = [];
    foreach ($net as $table => $ops) {
        $balance[$table] = ['inserted' => $ops['INSERT'], 'deleted' => $ops['DELETE'], 'net' => $ops['INSERT'] - $ops['DELETE'], 'updated' => $ops['UPDATE']];
    }
    ksort($balance);
    $engine['session_balance_per_table'] = $balance;
    $engine['tables_with_nonzero_net'] = array_keys(array_filter($balance, static fn ($b) => $b['net'] !== 0));
    // anything the engine says this script deleted that the plan did not name
    $planned = array_merge(array_keys($tenantPlan), array_keys($extraPlan), ['personal_access_tokens', 'g2g_event_delivery', 'tblgroupwise_rights_g2g', 'g2g_graph_outbox']);
    $engine['deleted_outside_plan'] = array_values(array_diff(array_keys(array_filter($changes['totals'], static fn ($ops) => ($ops['DELETE'] ?? 0) > 0)), $planned));
} catch (Throwable $e) {
    $engine = ['status' => 'FAILED: ' . $e->getMessage()];
}

$ok = !$remainingNotBaseline && !$leftover && ($engine['status'] ?? '') === 'ok' && !($engine['deleted_outside_plan'] ?? []);
$balanced = ($engine['status'] ?? '') === 'ok' && !($engine['tables_with_nonzero_net'] ?? []);
$report = [
    'result' => $ok ? 'BACK TO BASELINE' : 'NOT CLEAN: see the fields below',
    'engine_net_balance' => $balanced ? 'zero in every table (everything this track inserted, the engine saw deleted again)'
        : 'NONZERO in ' . implode(', ', $engine['tables_with_nonzero_net'] ?? ['?']) . ': rows that carried a sentinel id but were not inserted by a recorded transaction of this track (a deliberate late-mark proof, or another session) were deleted by the sentinel sweep',
    'sentinel_sweep' => ['before' => $before['counts'], 'after' => $after['counts'], 'tables_checked' => $after['tables_checked'], 'baseline_rows_not_ours_kept' => array_map(static fn ($b) => count($b['ids']), $baseline)],
    'rows_deleted_by_statement' => $deleted,
    'remaining_that_are_not_baseline' => $remainingNotBaseline,
    'recorded_inserts_still_present' => $leftover,
    'not_restorable_changes_to_shared_tables' => $unrestored,
    'engine_proof' => $engine,
];
echo "\nRESULT\n", json_encode($report, JSON_PRETTY_PRINT), "\n";
if ($outFile) {
    au_write_json($outFile, $report);
}
if ($ok) {
    $manifest['cleaned_at'] = date('c');
    au_write_json(au_manifest_path(), $manifest);
}
exit($ok ? 0 : 5);
