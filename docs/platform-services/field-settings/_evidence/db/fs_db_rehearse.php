<?php
/**
 * REHEARSAL of the five Field Settings migrations on SCRATCH COPIES, 15 Dec 2026 (DB-RULES.md: "a zz_probe_ table first").
 *
 *   php Docs/platform-services/field-settings/_evidence/db/fs_db_rehearse.php <connection> [--go]
 *
 * It runs the REAL code of each migration file, with ONE change: the table names are swapped for `zz_probe_fs_*` copies before the file is loaded
 * (so the exact statements, guards and `down()` are the ones that will run for real; only the target differs). A real table is only ever READ
 * (`CREATE TABLE zz_probe_fs_x LIKE real` + `INSERT ... SELECT`). For each file it checks: the result of `up()`, that the OLD columns of every
 * row are byte-for-byte unchanged (a CRC32 sum), that `up()` twice changes nothing, that `down()` puts the copy back exactly (same columns, same
 * checksum), and that `up()` works again after `down()`. Every scratch table is dropped at the end, also after a failure.
 *
 * The connection `live` (db3, MariaDB 10.1.48) needs `--go`: the owner allowed dev and db3 together with safeguards on 15 Dec 2026, and a rehearsal
 * is the safeguard that comes before the real run. It writes `fs_db_rehearse-<connection>-<date>.json` next to itself.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
if ($conn === 'live' && ! in_array('--go', $argv, true)) {
    fwrite(STDERR, "The connection `live` is db3. Run again with --go once the dev rehearsal is green.\n");
    exit(2);
}
$only = null;   // `--only=6` rehearses just the sixth file (used once the first five are already applied on the host)
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $only = substr($arg, 7);
    }
}
DB::setDefaultConnection($conn);   // the migration files use the DB facade: they now act on this connection
$db = DB::connection($conn);
const PROBE = 'zz_probe_fs_';

$report = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'database' => config("database.connections.$conn.database"), 'version' => $db->selectOne('SELECT VERSION() v')->v, 'started_at' => date('c'), 'steps' => []];
$created = [];
$failed = false;

$step = function (string $migration, string $what, callable $fn) use (&$report, &$failed): void {
    if ($failed) {
        return;
    }
    $t0 = microtime(true);
    try {
        $detail = $fn();
        $ok = $detail !== false;
        $detail = is_string($detail) ? $detail : '';
    } catch (Throwable $e) {
        $ok = false;
        $detail = get_class($e) . ': ' . substr($e->getMessage(), 0, 300);
    }
    $ms = (int) round((microtime(true) - $t0) * 1000);
    $report['steps'][] = ['migration' => $migration, 'step' => $what, 'ok' => $ok, 'ms' => $ms, 'detail' => $detail];
    printf("  %-4s %-8s %-72s %5d ms %s\n", $ok ? 'ok' : 'FAIL', $migration, $what, $ms, $detail);
    if (! $ok) {
        $failed = true;
    }
};

$exists = fn (string $t): bool => (int) $db->selectOne('SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n > 0;
$columns = fn (string $t): array => array_map(fn ($r) => $r->COLUMN_NAME, $db->select('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$t]));
$colInfo = fn (string $t, string $c): ?object => $db->selectOne('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c]);
$indexExists = fn (string $t, string $i): bool => (int) $db->selectOne('SELECT COUNT(*) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$t, $i])->n > 0;
$isUnique = fn (string $t, string $i): bool => (int) $db->selectOne('SELECT MIN(NON_UNIQUE) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$t, $i])->n === 0;
$count = fn (string $t, string $where = '1=1'): int => (int) $db->selectOne("SELECT COUNT(*) n FROM `$t` WHERE $where")->n;
/** CRC32 sum of every row over the named columns (all columns when null): equal before and after an additive change. */
$crc = function (string $t, ?array $cols = null, string $where = '1=1') use ($db, $columns): string {
    $cols ??= $columns($t);
    $parts = array_map(fn ($c) => "IFNULL(CAST(`$c` AS CHAR), '<NULL>')", $cols);

    return (string) ($db->selectOne("SELECT SUM(CRC32(CONCAT_WS('|', " . implode(', ', $parts) . "))) c FROM `$t` WHERE $where")->c ?? '0');
};
$clone = function (string $real) use ($db, $exists, &$created): string {
    $probe = PROBE . $real;
    if (! str_starts_with($probe, PROBE)) {
        throw new RuntimeException('refusing to touch a table that is not a scratch table');
    }
    if ($exists($probe)) {
        throw new RuntimeException("$probe already exists: a previous run did not clean up; drop it by hand after looking at it");
    }
    $db->statement("CREATE TABLE `$probe` LIKE `$real`");
    $created[] = $probe;
    $db->statement("INSERT INTO `$probe` SELECT * FROM `$real`");

    return $probe;
};
/** Loads a migration file with its table names swapped for scratch names. Refuses if a real name is still in the code afterwards. */
$load = function (string $name, array $swap) use (&$created): object {
    $src = (string) file_get_contents(__DIR__ . "/../../../../../database/migrations/$name.php");
    foreach ($swap as $real => $probe) {
        if (! str_starts_with($probe, PROBE)) {
            throw new RuntimeException('swap target must be a scratch name');
        }
        $src = str_replace($real, $probe, $src);
        if (str_contains($src, "'$real'") || str_contains($src, "`$real`")) {
            throw new RuntimeException("$real survived the swap in $name");
        }
    }
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fs_probe_' . $name . '.php';
    file_put_contents($tmp, $src);

    return require $tmp;
};
$dropScratch = function () use ($db, &$created): void {
    foreach (array_reverse($created) as $probe) {
        if (str_starts_with($probe, PROBE)) {
            $db->statement("DROP TABLE IF EXISTS `$probe`");
        }
    }
    $created = [];
};

echo "REHEARSAL on {$conn} ({$report['host']} / {$report['database']}) {$report['version']}\n";

try {
    // ---------------------------------------------------------------------------------------------------------------------------------------------
    // 1. scope, help_text, live_key on tblcustom_fields
    if ($only !== '6') {
    $m = '1/def';
    $probe = $clone('tblcustom_fields');
    $migration = $load('2027_01_16_090000_add_scope_and_help_to_tblcustom_fields', ['tblcustom_fields' => $probe]);
    $cols0 = $columns($probe);
    $crc0 = $crc($probe);
    $n0 = $count($probe);
    $step($m, "copy made: {$n0} rows, " . count($cols0) . ' columns', fn () => $n0 > 0);
    $step($m, 'up(): adds scope, help_text, live_key and the unique index', function () use ($migration, $columns, $cols0, $probe, $colInfo, $indexExists, $isUnique) {
        $migration->up();
        $added = array_values(array_diff($columns($probe), $cols0));
        if ($added !== ['scope', 'help_text', 'live_key']) {
            return false;
        }
        $s = $colInfo($probe, 'scope');
        $h = $colInfo($probe, 'help_text');
        $l = $colInfo($probe, 'live_key');
        $okTypes = $s->COLUMN_TYPE === 'varchar(12)' && $s->IS_NULLABLE === 'NO' && trim((string) $s->COLUMN_DEFAULT, "'") === 'org'
            && $h->COLUMN_TYPE === 'varchar(255)' && $h->IS_NULLABLE === 'YES' && $l->COLUMN_TYPE === 'varchar(191)' && $l->IS_NULLABLE === 'YES';

        return $okTypes && $indexExists($probe, 'uq_custom_fields_live_key') && $isUnique($probe, 'uq_custom_fields_live_key') ? "scope {$s->COLUMN_TYPE} NOT NULL default org; help_text {$h->COLUMN_TYPE}; live_key {$l->COLUMN_TYPE}; unique index present" : false;
    });
    $step($m, 'every existing row is unchanged over its OLD columns, and is scope = org', function () use ($crc, $probe, $cols0, $crc0, $count, $n0) {
        return $crc($probe, $cols0) === $crc0 && $count($probe) === $n0 && $count($probe, "scope <> 'org'") === 0 ? "{$n0} rows, crc {$crc0}" : false;
    });
    $step($m, 'up() a second time changes nothing', function () use ($migration, $columns, $probe) {
        $before = $columns($probe);
        $migration->up();

        return $columns($probe) === $before;
    });
    $step($m, 'down(): the copy is back to exactly what it was', function () use ($migration, $columns, $cols0, $probe, $crc, $crc0, $indexExists) {
        $migration->down();

        return $columns($probe) === $cols0 && $crc($probe) === $crc0 && ! $indexExists($probe, 'uq_custom_fields_live_key') ? 'same columns, same checksum, index gone' : false;
    });
    $step($m, 'up() works again after down()', function () use ($migration, $columns, $cols0, $probe) {
        $migration->up();

        return count($columns($probe)) === count($cols0) + 3;
    });
    // Last, because it UPDATEs the copy (an ON UPDATE timestamp would otherwise spoil the checksum comparisons above).
    $step($m, 'two NULL live_keys are fine, a repeated value is refused', function () use ($db, $probe) {
        $ids = $db->table($probe)->orderBy('id')->limit(2)->pluck('id')->all();
        if (count($ids) < 2) {
            return 'skipped: fewer than 2 rows in the copy';
        }
        $db->table($probe)->whereIn('id', $ids)->update(['live_key' => null]);
        $db->table($probe)->where('id', $ids[0])->update(['live_key' => 'rehearsal|tbluser|x']);
        try {
            $db->table($probe)->where('id', $ids[1])->update(['live_key' => 'rehearsal|tbluser|x']);
            $refused = false;
        } catch (Throwable $e) {
            $refused = str_contains($e->getMessage(), '23000') || str_contains(strtolower($e->getMessage()), 'duplicate');
        }

        return $refused ? 'duplicate refused (SQLSTATE 23000)' : false;
    });

    // ---------------------------------------------------------------------------------------------------------------------------------------------
    // 2. g2g_field_meta   (a NEW table: nothing to copy, the scratch name stands in for it)
    $m = '2/meta';
    $scratch = PROBE . 'meta';
    $migration = $load('2027_01_16_091000_create_g2g_field_meta', ['g2g_field_meta' => $scratch]);
    $created[] = $scratch;
    $step($m, 'up(): creates the table, InnoDB, ROW_FORMAT=DYNAMIC, utf8mb4', function () use ($migration, $db, $scratch, $columns) {
        $migration->up();
        $t = $db->selectOne('SELECT ENGINE, ROW_FORMAT, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$scratch]);
        $cols = $columns($scratch) === ['field_id', 'view_roles', 'edit_roles', 'sensitive', 'section_key', 'origin_sub_institute_id', 'created_at', 'updated_at'];

        return $cols && $t->ENGINE === 'InnoDB' && strtolower($t->ROW_FORMAT) === 'dynamic' && str_starts_with($t->TABLE_COLLATION, 'utf8mb4') ? "{$t->ENGINE} / {$t->ROW_FORMAT} / {$t->TABLE_COLLATION}" : false;
    });
    $step($m, 'one row per field: a second row for the same field is refused', function () use ($db, $scratch) {
        $db->table($scratch)->insert(['field_id' => 1]);
        try {
            $db->table($scratch)->insert(['field_id' => 1]);

            return false;
        } catch (Throwable $e) {
            return str_contains($e->getMessage(), '23000') ? 'duplicate refused' : false;
        }
    });
    $step($m, 'up() twice is a no-op; down() drops it; up() again recreates it', function () use ($migration, $exists, $scratch) {
        $migration->up();
        $twice = $exists($scratch);
        $migration->down();
        $gone = ! $exists($scratch);
        $migration->up();

        return $twice && $gone && $exists($scratch) ?: false;
    });

    // ---------------------------------------------------------------------------------------------------------------------------------------------
    // 3. g2g_field_org_state
    $m = '3/state';
    $scratch = PROBE . 'org_state';
    $migration = $load('2027_01_16_092000_create_g2g_field_org_state', ['g2g_field_org_state' => $scratch]);
    $created[] = $scratch;
    $step($m, 'up(): creates the table, InnoDB, ROW_FORMAT=DYNAMIC, utf8mb4', function () use ($migration, $db, $scratch, $columns) {
        $migration->up();
        $t = $db->selectOne('SELECT ENGINE, ROW_FORMAT, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$scratch]);
        $cols = $columns($scratch) === ['id', 'field_id', 'sub_institute_id', 'enabled', 'updated_by', 'created_at', 'updated_at'];

        return $cols && $t->ENGINE === 'InnoDB' && strtolower($t->ROW_FORMAT) === 'dynamic' ? "{$t->ENGINE} / {$t->ROW_FORMAT} / {$t->TABLE_COLLATION}" : false;
    });
    $step($m, 'one switch per organisation and field; another organisation or field is allowed', function () use ($db, $scratch, $count) {
        $db->table($scratch)->insert(['field_id' => 1, 'sub_institute_id' => 6]);
        $db->table($scratch)->insert(['field_id' => 1, 'sub_institute_id' => 8, 'enabled' => 0]);
        $db->table($scratch)->insert(['field_id' => 2, 'sub_institute_id' => 6]);
        $default = (int) $db->table($scratch)->where('sub_institute_id', 6)->where('field_id', 1)->value('enabled');
        try {
            $db->table($scratch)->insert(['field_id' => 1, 'sub_institute_id' => 6]);

            return false;
        } catch (Throwable $e) {
            return $default === 1 && str_contains($e->getMessage(), '23000') && $count($scratch) === 3 ? 'default on; duplicate refused' : false;
        }
    });
    $step($m, 'up() twice is a no-op; down() drops it', function () use ($migration, $exists, $scratch) {
        $migration->up();
        $twice = $exists($scratch);
        $migration->down();

        return $twice && ! $exists($scratch) ?: false;
    });

    // ---------------------------------------------------------------------------------------------------------------------------------------------
    // 4. tblfields_data.is_active
    $m = '4/active';
    $probe = $clone('tblfields_data');
    $migration = $load('2027_01_16_093000_add_active_flag_to_tblfields_data', ['tblfields_data' => $probe]);
    $cols0 = $columns($probe);
    $crc0 = $crc($probe);
    $n0 = $count($probe);
    $step($m, "copy made: {$n0} rows", fn () => $n0 > 0);
    $step($m, 'up(): adds is_active tinyint(1) NOT NULL DEFAULT 1; every row is active; old columns unchanged', function () use ($migration, $columns, $cols0, $probe, $colInfo, $crc, $crc0, $count, $n0) {
        $migration->up();
        $c = $colInfo($probe, 'is_active');

        return $columns($probe) === [...$cols0, 'is_active'] && $c->COLUMN_TYPE === 'tinyint(1)' && $c->IS_NULLABLE === 'NO' && (string) $c->COLUMN_DEFAULT === '1'
            && $count($probe, 'is_active = 1') === $n0 && $crc($probe, $cols0) === $crc0 ? "tinyint(1) NOT NULL default 1; {$n0} rows active; crc {$crc0}" : false;
    });
    $step($m, 'up() twice is a no-op; down() restores the copy exactly; up() works again', function () use ($migration, $columns, $cols0, $probe, $crc, $crc0) {
        $migration->up();
        $twice = count($columns($probe)) === count($cols0) + 1;
        $migration->down();
        $back = $columns($probe) === $cols0 && $crc($probe) === $crc0;
        $migration->up();

        return $twice && $back && count($columns($probe)) === count($cols0) + 1 ?: false;
    });

    // ---------------------------------------------------------------------------------------------------------------------------------------------
    // 5. the hidden menu row and the administrators' grants (data): copies of both tables, the profiles table is only READ
    $m = '5/menu';
    $menu = $clone('tblmenumaster_g2g');
    $rights = $clone('tblgroupwise_rights_g2g');
    $migration = $load('2027_01_16_094000_add_field_settings_menu_row', ['tblmenumaster_g2g' => $menu, 'tblgroupwise_rights_g2g' => $rights]);
    $menuN = $count($menu);
    $rightsN = $count($rights);
    $menuCrc = $crc($menu);
    $rightsCrc = $crc($rights);
    $maxMenuId = (int) $db->selectOne("SELECT MAX(id) m FROM `$menu`")->m;
    $maxRightsId = (int) $db->selectOne("SELECT MAX(id) m FROM `$rights`")->m;
    $nextSort = (int) $db->selectOne("SELECT MAX(sort_order) m FROM `$menu` WHERE parent_id = 1")->m + 1;
    $admins = [];
    foreach ($db->table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name']) as $p) {
        if (App\Support\RoleKey::fromProfile($p) === 'administrator') {
            $admins[] = (int) $p->id;
        }
    }
    $step($m, "copies made: {$menuN} menu rows, {$rightsN} grants; " . count($admins) . ' administrator profiles', fn () => $menuN > 0 && $admins !== []);
    $step($m, 'up(): one hidden leaf under root 1 and one grant per administrator, nobody else', function () use ($migration, $db, $menu, $rights, $admins, $nextSort, $count, $menuN, $rightsN, $maxMenuId) {
        $migration->up();
        $row = $db->table($menu)->where('access_link', '/platform-services/fields-configuration')->get();
        if ($row->count() !== 1) {
            return false;
        }
        $r = $row[0];
        $granted = $db->table($rights)->where('menu_id', $r->id)->get();
        $flags = $granted->every(fn ($g) => (int) $g->can_view === 1 && (int) $g->can_add === 1 && (int) $g->can_edit === 1 && (int) $g->can_delete === 1);
        $sameSet = $granted->pluck('profile_id')->map(fn ($v) => (int) $v)->sort()->values()->all() === collect($admins)->sort()->values()->all();

        return (int) $r->parent_id === 1 && (int) $r->level === 2 && (int) $r->status === 0 && (int) $r->sort_order === $nextSort && (int) $r->id > $maxMenuId
            && $r->menu_name === 'Field settings' && $flags && $sameSet && $count($menu) === $menuN + 1 && $count($rights) === $rightsN + count($admins)
            ? "menu id {$r->id} status 0 sort {$r->sort_order}; {$granted->count()} grants (view/add/edit/delete = 1) = the administrator profiles" : false;
    });
    $step($m, 'every existing menu row and grant is unchanged (checksum over the old ids)', function () use ($crc, $menu, $rights, $menuCrc, $rightsCrc, $maxMenuId, $maxRightsId) {
        return $crc($menu, null, "id <= {$maxMenuId}") === $menuCrc && $crc($rights, null, "id <= {$maxRightsId}") === $rightsCrc ? 'menu crc and grants crc equal' : false;
    });
    $step($m, 'up() twice adds nothing; a view-only grant that already exists is not overwritten', function () use ($migration, $db, $rights, $menu, $count, $admins) {
        $menuId = (int) $db->table($menu)->where('access_link', '/platform-services/fields-configuration')->value('id');
        $before = $count($rights);
        $migration->up();
        $twice = $count($rights) === $before && $db->table($menu)->where('access_link', '/platform-services/fields-configuration')->count() === 1;
        // make one grant deliberately view-only, run up() again: it must stay view-only
        $db->table($rights)->where('menu_id', $menuId)->where('profile_id', $admins[0])->update(['can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $migration->up();
        $kept = (int) $db->table($rights)->where('menu_id', $menuId)->where('profile_id', $admins[0])->value('can_add') === 0;

        return $twice && $kept ?: false;
    });
    $step($m, 'down(): menu row and grants are gone and both copies are exactly as they were', function () use ($migration, $count, $crc, $menu, $rights, $menuN, $rightsN, $menuCrc, $rightsCrc) {
        $migration->down();

        return $count($menu) === $menuN && $count($rights) === $rightsN && $crc($menu) === $menuCrc && $crc($rights) === $rightsCrc ? 'counts and checksums equal the starting values' : false;
    });
    $step($m, 'up() works again after down()', function () use ($migration, $count, $rights, $rightsN, $admins) {
        $migration->up();

        return $count($rights) === $rightsN + count($admins) ?: false;
    });
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------
    // 6. g2g_field_meta.preset: a copy of the real (new, still empty) table, with one row of its own put in the copy
    if ($exists('g2g_field_meta')) {
        $m = '6/preset';
        $probe = $clone('g2g_field_meta');
        $migration = $load('2027_01_16_095000_add_preset_to_g2g_field_meta', ['g2g_field_meta' => $probe]);
        $db->table($probe)->insert(['field_id' => 1, 'sensitive' => 1, 'section_key' => 'personal']);
        $cols0 = $columns($probe);
        $crc0 = $crc($probe);
        $step($m, 'copy made, one row put in it: ' . count($cols0) . ' columns', fn () => $count($probe) === 1);
        $step($m, 'up(): adds preset varchar(32) NULL; the row is unchanged over its old columns', function () use ($migration, $columns, $cols0, $probe, $colInfo, $crc, $crc0) {
            $migration->up();
            $c = $colInfo($probe, 'preset');

            return $columns($probe) === [...$cols0, 'preset'] && $c->COLUMN_TYPE === 'varchar(32)' && $c->IS_NULLABLE === 'YES' && $crc($probe, $cols0) === $crc0 ? 'varchar(32) NULL; crc ' . $crc0 : false;
        });
        $step($m, 'up() twice is a no-op; down() restores the copy exactly; up() works again', function () use ($migration, $columns, $cols0, $probe, $crc, $crc0) {
            $migration->up();
            $twice = count($columns($probe)) === count($cols0) + 1;
            $migration->down();
            $back = $columns($probe) === $cols0 && $crc($probe) === $crc0;
            $migration->up();

            return $twice && $back && count($columns($probe)) === count($cols0) + 1;
        });
    }
} catch (Throwable $e) {
    $failed = true;
    $report['steps'][] = ['migration' => '-', 'step' => 'exception outside a step', 'ok' => false, 'ms' => 0, 'detail' => get_class($e) . ': ' . substr($e->getMessage(), 0, 300)];
    echo '  FAIL  exception outside a step: ' . $e->getMessage() . "\n";
} finally {
    $dropScratch();
    $left = $db->select("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_probe\\_fs\\_%'");
    $report['scratch_tables_left'] = array_map(fn ($r) => $r->TABLE_NAME, $left);
    echo '  scratch tables dropped; left behind: ' . ($left === [] ? 'none' : implode(', ', $report['scratch_tables_left'])) . "\n";
}

$report['all_ok'] = ! $failed && $report['scratch_tables_left'] === [];
$report['finished_at'] = date('c');
file_put_contents(__DIR__ . '/fs_db_rehearse-' . $conn . '-' . date('Ymd') . ($only !== null ? '-only' . $only : '') . '.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo $report['all_ok'] ? "ALL STEPS OK on {$conn}\n" : "NOT OK on {$conn}: see the first FAIL above\n";
exit($report['all_ok'] ? 0 : 1);
