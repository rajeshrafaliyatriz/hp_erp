<?php
/**
 * Shared helpers of the Track C harness scripts (C1 tenant shape D, C2 performance fixture). A NEW harness file: nothing in the product and none of the lead's scripts is edited.
 *
 *   require __DIR__ . '/c2_common.php';  c2_boot();  $info = c2_guard('what this script does');
 *
 * What every script built on this file promises (the harness rules of CONTRACT section 9 and brief C):
 *   - DEV only. c2_guard() exits with code 2 when the default connection is called live / db3, or when its host is the host of the `live` connection (a connection can be renamed;
 *     a host cannot hide). It prints the host so the evidence shows where it ran.
 *   - Only the sentinel tenant ids of Track C: 99604 / 99605 / 99606 (shape D: a group and its two branches) and 99610 (the performance fixture). c2_sweep() refuses any other id and
 *     refuses 99601-99603 by name (they belong to the lead's sentinels).
 *   - Every row a seed writes carries one of those ids, or belongs to a row that does. The cleanup removes exactly those rows (and nothing else), with the lead's pattern: tokens, rights,
 *     the tables that have no tenant column of their own, a two-pass sweep of every table that has `sub_institute_id`, the people, the profiles, `school_setup`, a final sweep and a
 *     leftover check. Two things the lead's cleanup does not know are handled here:
 *       1. the group tables (`group_admins`, `group_delegates`, `group_switch_audit`) have NO `sub_institute_id` column, so a sweep by that column never reaches them;
 *       2. SEALED audit events. AuditIntegrity::verify() fails when a sealed run of `g2g_event` rows loses a row, so events at or below the newest seal (and their `g2g_audit_change`
 *          rows) are retained and reported, never deleted. (`g2g_audit_seal` is empty on dev today, so nothing is retained yet.)
 *   - The graph outbox (144 `g2g_kg_*` triggers) is switched off for the script's own session with `SET @g2g_graph_sync_off = 1`, the switch the triggers themselves test, so inserting and
 *     deleting sentinel rows queues nothing. The cleanup still sweeps `g2g_graph_outbox` in case rows from an earlier run exist.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const C2_HIER_TENANTS = [99604, 99605, 99606];
const C2_PERF_TENANTS = [99610];
const C2_ALLOWED = [99604, 99605, 99606, 99610];
const C2_LEAD_TENANTS = [99601, 99602, 99603];
const C2_SOURCE_ADMIN_PROFILE = 16;     // the real "Admin" profile whose rights are copied (as the lead's seed does)
const C2_SOURCE_EMPLOYEE_PROFILE = 3;   // the real "Employee" profile whose rights are copied

function c2_boot(): void
{
    $root = dirname(__DIR__, 4);
    require_once $root . '/vendor/autoload.php';
    $app = require_once $root . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
}

/** Refuse unless this is the DEV database. Returns facts for the evidence line. */
function c2_guard(string $what): array
{
    $default = (string) config('database.default');
    $cfg = (array) config("database.connections.$default");
    $liveHost = (string) config('database.connections.live.host');
    $host = (string) ($cfg['host'] ?? '');
    $refuse = null;
    if (in_array($default, ['live', 'db3'], true) || in_array(DB::connection()->getName(), ['live', 'db3'], true)) {
        $refuse = "the default connection is `$default`";
    } elseif ($liveHost !== '' && $host === $liveHost) {
        $refuse = 'the default connection points at the LIVE host';
    } elseif (! in_array($cfg['driver'] ?? '', ['mysql', 'mariadb'], true)) {
        $refuse = 'the driver is not MariaDB/MySQL (these scripts read information_schema)';
    }
    if ($refuse !== null) {
        fwrite(STDERR, "refusing to run ($what): $refuse. This harness writes to the DEV database only.\n");
        exit(2);
    }
    $version = (string) (DB::selectOne('select version() as v')->v ?? '');

    return ['connection' => $default, 'host' => $host, 'database' => $cfg['database'] ?? null, 'version' => $version];
}

/** The session switch the knowledge-graph triggers test: with it on, sentinel inserts and deletes queue nothing in g2g_graph_outbox. */
function c2_graph_off(): void
{
    DB::statement('SET @g2g_graph_sync_off = 1');
}

function c2_cols(string $table): array
{
    static $cache = [];

    return $cache[$table] ??= array_flip(Schema::getColumnListing($table));
}

/** Insert one row, only the columns this host really has (a migration is not a schema). */
function c2_put(string $table, array $row): int
{
    return (int) DB::table($table)->insertGetId(array_intersect_key($row, c2_cols($table)));
}

/** Insert many rows in chunks. Every row must carry the same keys (the callers build them from one template). */
function c2_put_many(string $table, array $rows, int $chunk = 100): int
{
    $n = 0;
    $cols = c2_cols($table);
    foreach (array_chunk($rows, $chunk) as $part) {
        DB::table($table)->insert(array_map(fn ($r) => array_intersect_key($r, $cols), $part));
        $n += count($part);
    }

    return $n;
}

/** A Sanctum token that expires in `$hours` hours. The plain text is returned and must never be printed or logged. */
function c2_token(\App\Models\auth\tbluserModel $user, string $name = 'sp-c2', int $hours = 3): string
{
    $new = $user->createToken($name);
    DB::table('personal_access_tokens')->where('id', $new->accessToken->id)->update(['expires_at' => now()->addHours($hours)]);

    return $new->plainTextToken;
}

/** Copy the rights rows of a real profile onto a sentinel profile, in a few statements. */
function c2_copy_rights(int $sourceProfile, int $targetProfile, int $tenant): int
{
    $rows = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $sourceProfile)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
    $out = [];
    foreach ($rows as $row) {
        $out[] = (array) $row + ['profile_id' => $targetProfile, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
    }

    return c2_put_many('tblgroupwise_rights_g2g', $out, 100);
}

/** Every table that has a `sub_institute_id` column (489 on dev on 15 Dec 2026). */
function c2_tenant_tables(): array
{
    static $tables = null;
    if ($tables === null) {
        $tables = [];
        foreach (DB::select("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'sub_institute_id' ORDER BY TABLE_NAME") as $row) {
            if (preg_match('/^[A-Za-z0-9_]+$/', $row->t) === 1) {
                $tables[] = $row->t;
            }
        }
    }

    return $tables;
}

/**
 * Which of `$tables` hold at least one row carrying one of `$ids` in `sub_institute_id`? The ids are compared as STRINGS: a text or varchar column (the Gamification_* tables, the rights
 * table) is then compared as text, not coerced to a number, so a value such as '99604,6' can never match by its numeric prefix. 40 tables per round trip.
 *
 * @param list<string> $tables
 * @param list<int>    $ids
 * @return list<string>
 */
function c2_tables_holding(array $tables, array $ids): array
{
    $in = implode(',', array_map(fn ($i) => "'" . (int) $i . "'", $ids));
    $found = [];
    foreach (array_chunk($tables, 40) as $chunk) {
        $parts = array_map(fn ($t) => "(SELECT '$t' AS t FROM `$t` WHERE `sub_institute_id` IN ($in) LIMIT 1)", $chunk);
        try {
            foreach (DB::select(implode(' UNION ALL ', $parts)) as $r) {
                $found[] = $r->t;
            }
        } catch (Throwable $e) {
            foreach ($chunk as $t) {
                try {
                    if (DB::selectOne("SELECT 1 AS x FROM `$t` WHERE `sub_institute_id` IN ($in) LIMIT 1")) {
                        $found[] = $t;
                    }
                } catch (Throwable $e2) {
                    // a table this account cannot read: nothing to find there
                }
            }
        }
    }

    return array_values(array_unique($found));
}

/** The seeds refuse to run on top of leftovers: any table that already holds one of the ids. */
function c2_assert_empty(array $ids, string $cleanupHint): void
{
    $tables = c2_tables_holding(c2_tenant_tables(), $ids);
    $extra = [];
    if (DB::table('school_setup')->whereIn('id', array_map('strval', $ids))->exists()) {
        $extra[] = 'school_setup';
    }
    foreach (['group_admins' => 'parent_sub_institute_id', 'group_delegates' => 'child_sub_institute_id', 'group_switch_audit' => 'child_sub_institute_id'] as $t => $col) {
        if (Schema::hasTable($t) && DB::table($t)->whereIn($col, array_map('strval', $ids))->exists()) {
            $extra[] = $t;
        }
    }
    $all = array_values(array_unique(array_merge($tables, $extra)));
    if ($all !== []) {
        fwrite(STDERR, 'refusing to run: rows for ' . implode(', ', $ids) . ' already exist in ' . implode(', ', array_slice($all, 0, 12)) . ". Run $cleanupHint first.\n");
        exit(3);
    }
}

/**
 * Remove EVERYTHING the Track C seeds wrote for the given sentinel tenants, and nothing else. Returns ['removed' => [...], 'retained_sealed' => [...], 'leftover' => [...], 'dry_run' => bool].
 */
function c2_sweep(array $ids, bool $dry = false): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if ($ids === [] || array_diff($ids, C2_ALLOWED) !== [] || array_intersect($ids, C2_LEAD_TENANTS) !== []) {
        fwrite(STDERR, 'refusing: the sweep accepts only ' . implode(', ', C2_ALLOWED) . " (never the lead's 99601-99603, never a real tenant).\n");
        exit(2);
    }
    c2_graph_off();
    $strIds = array_map('strval', $ids);
    $removed = [];
    $retained = [];
    $del = function (string $label, \Illuminate\Database\Query\Builder $q) use (&$removed, $dry): int {
        $n = $dry ? (int) $q->count() : (int) $q->delete();
        if ($n > 0) {
            $removed[$label] = ($removed[$label] ?? 0) + $n;
        }

        return $n;
    };

    $users = DB::table('tbluser')->whereIn('sub_institute_id', $strIds)->pluck('id')->map(fn ($v) => (int) $v)->all();
    $profiles = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', $strIds)->pluck('id')->map(fn ($v) => (int) $v)->all();
    $projects = Schema::hasTable('task_management_projects') ? DB::table('task_management_projects')->whereIn('sub_institute_id', $strIds)->pluck('id')->map(fn ($v) => (int) $v)->all() : [];

    // 1. sessions and rights
    foreach (array_chunk($users, 200) as $part) {
        $del('personal_access_tokens', DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $part));
    }
    foreach (array_chunk($profiles, 200) as $part) {
        $del('tblgroupwise_rights_g2g (profiles)', DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $part));
    }

    // 2. the group tables: no tenant column, so they are keyed by the tenants and by the sentinel people. A real group (the demo group) is never in these lists.
    if (Schema::hasTable('group_switch_audit')) {
        $del('group_switch_audit', DB::table('group_switch_audit')->where(fn ($q) => $q->whereIn('parent_sub_institute_id', $strIds)->orWhereIn('child_sub_institute_id', $strIds)
            ->orWhereIn('home_user_id', $users ?: [0])->orWhereIn('delegate_user_id', $users ?: [0])));
    }
    if (Schema::hasTable('group_delegates')) {
        $del('group_delegates', DB::table('group_delegates')->where(fn ($q) => $q->whereIn('parent_sub_institute_id', $strIds)->orWhereIn('child_sub_institute_id', $strIds)
            ->orWhereIn('home_user_id', $users ?: [0])->orWhereIn('delegate_user_id', $users ?: [0])));
    }
    if (Schema::hasTable('group_admins')) {
        $del('group_admins', DB::table('group_admins')->where(fn ($q) => $q->whereIn('parent_sub_institute_id', $strIds)->orWhereIn('user_id', $users ?: [0])));
    }

    // 3. tables with no tenant column of their own: tenancy comes through the project
    foreach (['task_management_project_tasks', 'task_management_project_members', 'task_management_project_departments', 'task_management_workstreams'] as $child) {
        if ($projects !== [] && Schema::hasTable($child)) {
            foreach (array_chunk($projects, 200) as $part) {
                $del($child, DB::table($child)->whereIn('project_id', $part));
            }
        }
    }

    // 4. the sealed-audit guard: events at or below the newest seal stay (AuditIntegrity::verify() would fail otherwise)
    $sealedTo = Schema::hasTable('g2g_audit_seal') ? (int) DB::table('g2g_audit_seal')->max('to_event_id') : 0;

    $skip = ['tbluser', 'tbluserprofilemaster', 'school_setup', 'personal_access_tokens'];
    $sweepTables = function (array $tables) use ($strIds, $del, $sealedTo, &$retained, $skip): void {
        foreach ($tables as $t) {
            if (in_array($t, $skip, true) || str_starts_with($t, 'zz_')) {
                continue;
            }
            try {
                $q = DB::table($t)->whereIn('sub_institute_id', $strIds);
                if ($sealedTo > 0 && $t === 'g2g_event') {
                    $kept = (int) (clone $q)->where('id', '<=', $sealedTo)->count();
                    if ($kept > 0) {
                        $retained[$t] = max($retained[$t] ?? 0, $kept);
                    }
                    $q->where('id', '>', $sealedTo);
                } elseif ($sealedTo > 0 && $t === 'g2g_audit_change') {
                    $kept = (int) (clone $q)->where('event_id', '<=', $sealedTo)->count();
                    if ($kept > 0) {
                        $retained[$t] = max($retained[$t] ?? 0, $kept);
                    }
                    $q->where('event_id', '>', $sealedTo);
                }
                $del($t, $q);
            } catch (Throwable $e) {
                // pass 1 may hit a foreign-key order problem; pass 2 clears it
                if (getenv('C2_VERBOSE')) {
                    fwrite(STDERR, "  $t: " . substr($e->getMessage(), 0, 100) . "\n");
                }
            }
        }
    };

    // 5. two passes over the tables that actually hold rows (found 40 tables per round trip), then the people, profiles and schools
    foreach ([1, 2] as $pass) {
        $sweepTables(c2_tables_holding(c2_tenant_tables(), $ids));
    }
    $del('tbluser', DB::table('tbluser')->whereIn('sub_institute_id', $strIds));
    $del('tbluserprofilemaster', DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', $strIds));
    $del('school_setup', DB::table('school_setup')->whereIn('id', $strIds));

    // 6. deleting people, tasks and projects can queue new rows (the graph outbox is the known one): one more sweep, then the check
    if (! $dry) {
        $sweepTables(c2_tables_holding(c2_tenant_tables(), $ids));
    }

    $leftover = [];
    foreach (c2_tables_holding(c2_tenant_tables(), $ids) as $t) {
        $n = (int) DB::table($t)->whereIn('sub_institute_id', $strIds)->count();
        $sealedRows = 0;
        if ($sealedTo > 0 && $t === 'g2g_event') {
            $sealedRows = (int) DB::table($t)->whereIn('sub_institute_id', $strIds)->where('id', '<=', $sealedTo)->count();
        } elseif ($sealedTo > 0 && $t === 'g2g_audit_change') {
            $sealedRows = (int) DB::table($t)->whereIn('sub_institute_id', $strIds)->where('event_id', '<=', $sealedTo)->count();
        }
        if ($n - $sealedRows > 0 && ! $dry) {
            $leftover[$t] = $n - $sealedRows;
        }
    }
    foreach (['group_admins' => ['parent_sub_institute_id'], 'group_delegates' => ['parent_sub_institute_id', 'child_sub_institute_id'], 'group_switch_audit' => ['parent_sub_institute_id', 'child_sub_institute_id']] as $t => $cols) {
        if (! Schema::hasTable($t) || $dry) {
            continue;
        }
        foreach ($cols as $c) {
            $n = (int) DB::table($t)->whereIn($c, $strIds)->count();
            if ($n > 0) {
                $leftover["$t.$c"] = $n;
            }
        }
    }
    if (! $dry && DB::table('school_setup')->whereIn('id', $strIds)->exists()) {
        $leftover['school_setup'] = (int) DB::table('school_setup')->whereIn('id', $strIds)->count();
    }

    return ['dry_run' => $dry, 'tenants' => $ids, 'removed' => $removed, 'retained_sealed' => $retained, 'leftover' => $leftover, 'sealed_up_to_event' => $sealedTo];
}

/** Merge keys into a manifest JSON file next to the scripts (ids only, never a secret). */
function c2_manifest_write(string $file, array $merge): array
{
    $cur = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    $new = array_replace_recursive($cur, $merge);
    file_put_contents($file, json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    return $new;
}

function c2_manifest_read(string $file): array
{
    return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
}
