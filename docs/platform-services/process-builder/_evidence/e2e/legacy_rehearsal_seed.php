<?php
/**
 * G2 REHEARSAL SEED (Process Builder, 15 Dec 2026): copy the REAL process rows of live's tenant 6 (read only) into the sentinel organisation 99401 on DEV, so that
 * `process:migrate-legacy` is rehearsed on real-shaped data (real text, real step graphs, real run, real raised tasks) before it ever touches live.
 *
 *   php legacy_rehearsal_seed.php            dry run: reads live, prints what it would copy, writes nothing
 *   php legacy_rehearsal_seed.php --apply    writes to DEV only
 *   php legacy_rehearsal_seed.php --remove   removes exactly the rows this script wrote (by the id map it saved), nothing else
 *
 * Safety: live is opened with `SET SESSION TRANSACTION READ ONLY` and only ever SELECTed; the write connection is checked to be the dev host (never the live host) before
 * the first write; every copied row gets a NEW id (the maps are saved in rehearsal-idmap.json, outside nothing else) and `sub_institute_id = 99401`; people are remapped to
 * the sentinel cast; links to SOPs, policies and rules are cleared (they are not copied). Printed output: counts only, never a name or a text.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const SOURCE_TENANT = 6;
const TARGET_TENANT = 99401;
const LIVE_HOST = '128.199.17.97';
const MAP_FILE = __DIR__ . '/rehearsal-idmap.json';
// the sentinel cast (sentinel_manifest.json): a_head, a_admin, a_emp1, a_emp2 and the departments A1/A2
// The sentinel people of the LAST seed (their ids change with every seed: 16 Dec 2026 the hard-coded ones of 15 Dec no longer existed, and the foreign key task.created_by refused the copy).
$sentinel = json_decode((string) @file_get_contents(__DIR__ . '/sentinel_manifest.json'), true)['users'] ?? [];
if (! isset($sentinel['a_admin'], $sentinel['a_head'], $sentinel['a_emp1'], $sentinel['a_emp2'])) {
    fwrite(STDERR, "REFUSED: sentinel_manifest.json does not name the sentinel people: run sentinel_seed.php first.
");
    exit(2);
}
define('PEOPLE', [(int) $sentinel['a_head'], (int) $sentinel['a_admin'], (int) $sentinel['a_emp1'], (int) $sentinel['a_emp2']]);
define('ADMIN', (int) $sentinel['a_admin']);
const DEPARTMENTS = [2336, 2337];

$apply = in_array('--apply', $argv, true);
$remove = in_array('--remove', $argv, true);

$live = DB::connection('live');
$dev = DB::connection(config('database.default'));
$liveHost = (string) config('database.connections.live.host');
$devHost = (string) config('database.connections.' . config('database.default') . '.host');
if (config('database.default') === 'live' || $devHost === '' || $devHost === $liveHost || $devHost === LIVE_HOST) {
    fwrite(STDERR, "REFUSED: the write connection is (or may be) the live host. This script writes to dev only.\n");
    exit(2);
}
$live->statement('SET SESSION TRANSACTION READ ONLY');

if ($remove) {
    $map = is_file(MAP_FILE) ? json_decode(file_get_contents(MAP_FILE), true) : null;
    if (! $map) {
        fwrite(STDERR, "nothing to remove: no id map\n");
        exit(1);
    }
    $removed = [];
    foreach (array_reverse(array_keys($map)) as $table) {
        $ids = array_values($map[$table]);
        foreach (array_chunk($ids, 200) as $chunk) {
            $removed[$table] = ($removed[$table] ?? 0) + $dev->table($table)->whereIn('id', $chunk)->where('sub_institute_id', TARGET_TENANT)->delete();
        }
    }
    unlink(MAP_FILE);
    echo json_encode(['removed' => $removed], JSON_PRETTY_PRINT), "\n";
    exit(0);
}

$columns = fn ($conn, string $table): array => array_map(fn ($c) => $c->Field, $conn->select("SHOW COLUMNS FROM `$table`"));
$map = [];                     // table => [old id => new id]
$counts = [];
$people = PEOPLE;
$person = function ($old) use (&$people) {
    static $seen = [];
    if ($old === null || $old === '') {
        return null;
    }
    $seen[$old] ??= $people[count($seen) % count($people)];

    return $seen[$old];
};
$dept = function ($old) {
    static $seen = [];
    $seen[$old] ??= DEPARTMENTS[count($seen) % count(DEPARTMENTS)];

    return $seen[$old];
};

/** Copy every row of $table where $where, with a new id; $fix may change the row (and must clear what must not travel). */
$copy = function (string $table, string $where, array $bindings, callable $fix) use ($live, $dev, $columns, &$map, &$counts, $apply) {
    $devCols = $columns($dev, $table);
    $rows = $live->select("SELECT * FROM `$table` WHERE $where ORDER BY id", $bindings);
    $counts[$table] = count($rows);
    $map[$table] = [];
    foreach ($rows as $r) {
        $row = (array) $r;
        $old = (int) $row['id'];
        unset($row['id']);
        $row = $fix($row, $old);
        if ($row === null) {
            continue;
        }
        $row = array_intersect_key($row, array_flip($devCols));
        if (array_key_exists('sub_institute_id', $row)) {
            $row['sub_institute_id'] = TARGET_TENANT;
        }
        if ($apply) {
            $map[$table][$old] = (int) $dev->table($table)->insertGetId($row);
        } else {
            $map[$table][$old] = -1;
        }
    }
};

$processTaskIds = array_map(fn ($r) => (int) $r->task_id, $live->select('SELECT task_id FROM g2g_process_task WHERE sub_institute_id = ?', [SOURCE_TENANT]));
$runTaskIds = array_map(fn ($r) => (int) $r->task_id, $live->select('SELECT task_id FROM department_process_run_steps WHERE sub_institute_id = ? AND task_id IS NOT NULL', [SOURCE_TENANT]));
$taskIds = array_values(array_unique(array_merge($processTaskIds, $runTaskIds)));

DB::beginTransaction();
try {
    // the tasks first (the S1 task rows and the S2 run step carry their ids)
    if ($taskIds) {
        $in = implode(',', array_map('intval', $taskIds));
        $copy('task', "id IN ($in)", [], function (array $r, int $old) use ($person) {
            foreach (['task_allocated_to', 'task_allocated', 'created_by', 'updated_by'] as $k) {
                if (array_key_exists($k, $r) && $r[$k] !== null) {
                    $r[$k] = $k === 'task_allocated' || $k === 'created_by' ? ADMIN : $person($r[$k]);
                }
            }
            if (array_key_exists('idempotency_key', $r) && $r['idempotency_key'] !== null) {
                $r['idempotency_key'] = 'rehearsal-' . $r['idempotency_key'];
            }

            return $r;
        });
    }
    $copy('g2g_process', 'sub_institute_id = ?', [SOURCE_TENANT], fn (array $r) => $r);
    $copy('g2g_process_task', 'sub_institute_id = ?', [SOURCE_TENANT], function (array $r) use (&$map, $person) {
        $r['process_id'] = $map['g2g_process'][(int) $r['process_id']] ?? 0;
        $r['task_id'] = $map['task'][(int) $r['task_id']] ?? 0;
        $r['assignee_id'] = $person($r['assignee_id']);
        $r['idempotency_key'] = 'rehearsal-' . $r['idempotency_key'];

        return $r;
    });
    $copy('g2g_process_version', 'sub_institute_id = ?', [SOURCE_TENANT], function (array $r) use (&$map) {
        $r['process_id'] = $map['g2g_process'][(int) $r['process_id']] ?? 0;

        return $r;
    });

    $copy('department_processes', 'sub_institute_id = ?', [SOURCE_TENANT], function (array $r) use ($dept, $person) {
        $r['department_id'] = $dept($r['department_id']);
        foreach (['created_by', 'updated_by', 'deleted_by', 'owner_user_id'] as $k) {
            if (array_key_exists($k, $r) && $r[$k] !== null) {
                $r[$k] = $person($r[$k]);
            }
        }
        foreach (['linked_sop_id', 'source_sop_id', 'source_id'] as $k) {
            if (array_key_exists($k, $r)) {
                $r[$k] = null;
            }
        }

        return $r;
    });
    $byProcess = function (string $table) use ($copy, &$map, $person) {
        $copy($table, 'sub_institute_id = ?', [SOURCE_TENANT], function (array $r) use (&$map, $person, $table) {
            $r['process_id'] = $map['department_processes'][(int) $r['process_id']] ?? 0;
            if ($r['process_id'] === 0) {
                return null;
            }
            if (isset($r['assignee_type'], $r['assignee_value']) && $r['assignee_type'] === 'specific_user') {
                $r['assignee_value'] = (string) $person($r['assignee_value']);
            }
            foreach (['linked_sop_id', 'linked_policy_id', 'linked_rule_id'] as $k) {
                if (array_key_exists($k, $r)) {
                    $r[$k] = null;
                }
            }
            foreach (['created_by', 'updated_by', 'published_by'] as $k) {
                if (array_key_exists($k, $r) && $r[$k] !== null) {
                    $r[$k] = $person($r[$k]);
                }
            }

            return $r;
        });
    };
    $byProcess('department_process_steps');
    $byProcess('department_process_edges');
    $byProcess('department_process_versions');
    $copy('department_process_runs', 'sub_institute_id = ?', [SOURCE_TENANT], function (array $r) use (&$map, $dept, $person) {
        $r['process_id'] = $map['department_processes'][(int) $r['process_id']] ?? 0;
        if ($r['process_id'] === 0) {
            return null;
        }
        $r['department_id'] = $dept($r['department_id']);
        foreach (['started_by', 'created_by', 'updated_by'] as $k) {
            if (array_key_exists($k, $r) && $r[$k] !== null) {
                $r[$k] = $person($r[$k]);
            }
        }

        return $r;
    });
    $copy('department_process_run_steps', 'sub_institute_id = ?', [SOURCE_TENANT], function (array $r) use (&$map, $person) {
        $r['run_id'] = $map['department_process_runs'][(int) $r['run_id']] ?? 0;
        if ($r['run_id'] === 0) {
            return null;
        }
        $r['task_id'] = $r['task_id'] === null ? null : ($map['task'][(int) $r['task_id']] ?? null);
        $r['assignee_user_id'] = $person($r['assignee_user_id']);
        $r['completed_by'] = $r['completed_by'] === null ? null : $person($r['completed_by']);

        return $r;
    });
    $copy('department_process_run_events', 'sub_institute_id = ?', [SOURCE_TENANT], function (array $r) use (&$map, $person) {
        $r['run_id'] = $map['department_process_runs'][(int) $r['run_id']] ?? 0;
        if ($r['run_id'] === 0) {
            return null;
        }
        $r['run_step_id'] = $r['run_step_id'] === null ? null : ($map['department_process_run_steps'][(int) $r['run_step_id']] ?? null);
        $r['actor_user_id'] = $r['actor_user_id'] === null ? null : $person($r['actor_user_id']);

        return $r;
    });

    if ($apply) {
        DB::commit();
        file_put_contents(MAP_FILE, json_encode($map, JSON_PRETTY_PRINT));
    } else {
        DB::rollBack();
    }
} catch (Throwable $e) {
    DB::rollBack();
    fwrite(STDERR, 'FAILED, nothing written: ' . $e->getMessage() . "\n");
    exit(1);
}

echo json_encode(['mode' => $apply ? 'APPLIED to dev (sentinel 99401)' : 'dry run (nothing written)', 'source_rows_read_from_live' => $counts,
    'new_ids_saved_in' => $apply ? basename(MAP_FILE) : null], JSON_PRETTY_PRINT), "\n";
