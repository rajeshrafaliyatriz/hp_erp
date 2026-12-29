<?php
/**
 * Q1 cleanup: removes EVERYTHING the Q1 rehearsal wrote to the DEV database and nothing else, then prints before / after counts of every table it touched.
 * Safe to run twice, and safe to run when the seed stopped half way (it works from seed-manifest.json when there is one, and from the two sentinel tenants otherwise).
 *
 *   1. the social rows of the two sentinel tenants (events, targets, posts): all of them, the tenants were clean when the seed started (the seed refuses otherwise);
 *   2. the connectors of tenant 99502 (the tenant had none);
 *   3. the Sanctum tokens made by the seed (by id) and any token of the seed's users;
 *   4. the rights rows of the writer profile, the writer and outsider users, the writer profile (by id, with tenant, name and user-name checks);
 *   5. a sweep of every other table that has a tenant column: a row that appeared after the seed started (created_at) in tenant 99502 / 99512 is removed too; a table without a
 *      created_at that grew is reported as LEFTOVER (never guessed at);
 *   6. the saved media files of the two tenants (below D:\dev\e2e-social\media only).
 * The exit code is 0 only when every tenant-scoped count equals the "before" picture.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__ . '/lib.php';
q1_boot();
$facts = q1_guard('cleanup');
q1_graph_off();

$dir = q1_dir();
$manifestFile = $dir . '/seed-manifest.json';
$manifest = is_file($manifestFile) ? (json_decode((string) file_get_contents($manifestFile), true) ?: []) : [];
$beforeFile = $dir . '/snapshot-before.json';
$before = is_file($beforeFile) ? (json_decode((string) file_get_contents($beforeFile), true) ?: null) : null;
$since = isset($manifest['seeded_at']) ? \Illuminate\Support\Carbon::parse(str_replace(' UTC', '', $manifest['seeded_at']), 'UTC')->subMinutes(2) : null;

$removed = [];
$del = function (string $label, $query) use (&$removed): int {
    $n = (int) $query->delete();
    if ($n > 0) {
        $removed[$label] = ($removed[$label] ?? 0) + $n;
    }

    return $n;
};

// 1 + 2 ---- social rows and connectors
foreach (Q1_TENANTS as $t) {
    foreach (['g2g_social_post_events', 'g2g_social_post_targets', 'g2g_social_posts'] as $table) {
        if (Schema::hasTable($table)) {
            $del($table, DB::table($table)->where('sub_institute_id', $t));
        }
    }
}
$connectorIds = array_values($manifest['connector_ids'] ?? []);
$beforeConnectors = (int) ($before['tenant_counts']['g2g_data_connectors'][(string) Q1_TENANT] ?? 0);
$connectorQuery = DB::table('g2g_data_connectors')->where('sub_institute_id', Q1_TENANT);
$del('g2g_data_connectors', $beforeConnectors === 0 ? $connectorQuery : (clone $connectorQuery)->whereIn('id', $connectorIds ?: [0]));

// 3 + 4 ---- people, rights, tokens
$userIds = array_map('intval', $manifest['created_users'] ?? []);
$adminId = (int) ($manifest['admin_user_id'] ?? 0);
$profileIds = array_map('intval', $manifest['created_profiles'] ?? []);
// never trust the manifest alone for a delete: re-check what each id is
$userIds = array_values(array_filter($userIds, fn ($id) => DB::table('tbluser')->where('id', $id)->whereIn('sub_institute_id', Q1_TENANTS)->whereIn('user_name', ['q1_e2e_writer', 'q1_e2e_outsider'])->exists()));
$profileIds = array_values(array_filter($profileIds, fn ($id) => DB::table('tbluserprofilemaster')->where('id', $id)->where('sub_institute_id', Q1_TENANT)->where('name', 'E2E Writer')->exists()));
// a half-finished seed: find the rows by their fixed names too
foreach (DB::table('tbluser')->whereIn('user_name', ['q1_e2e_writer', 'q1_e2e_outsider'])->whereIn('sub_institute_id', Q1_TENANTS)->pluck('id') as $id) {
    $userIds[] = (int) $id;
}
foreach (DB::table('tbluserprofilemaster')->where('name', 'E2E Writer')->where('sub_institute_id', Q1_TENANT)->pluck('id') as $id) {
    $profileIds[] = (int) $id;
}
$userIds = array_values(array_unique($userIds));
$profileIds = array_values(array_unique($profileIds));

$tokenOwners = array_values(array_unique(array_filter(array_merge($userIds, [$adminId]))));
$tokenIds = array_map('intval', $manifest['token_ids'] ?? []);
$tokens = DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->where(function ($q) use ($tokenIds, $tokenOwners) {
    $q->whereIn('id', $tokenIds ?: [0]);
    // the existing administrator's other tokens are not mine: only ids from the manifest and tokens named q1-e2e-*
    $q->orWhere(fn ($w) => $w->whereIn('tokenable_id', $tokenOwners ?: [0])->where('name', 'like', 'q1-e2e-%'));
});
$del('personal_access_tokens', $tokens);

$rightsIds = array_map('intval', $manifest['rights_ids'] ?? []);
$rights = DB::table('tblgroupwise_rights_g2g')->where(function ($q) use ($rightsIds, $profileIds) {
    $q->whereIn('id', $rightsIds ?: [0])->orWhereIn('profile_id', $profileIds ?: [0]);
});
$del('tblgroupwise_rights_g2g', $rights);
$del('tbluser', DB::table('tbluser')->whereIn('id', $userIds ?: [0]));
$del('tbluserprofilemaster', DB::table('tbluserprofilemaster')->whereIn('id', $profileIds ?: [0]));

// 5 ---- a sweep of what else appeared in the sentinel tenants after the seed started
$swept = [];
$leftover = [];
if ($before !== null) {
    $now = q1_tenant_counts();
    foreach ($now as $table => $perTenant) {
        foreach ($perTenant as $tenant => $n) {
            $was = (int) ($before['tenant_counts'][$table][$tenant] ?? 0);
            if ($n <= $was) {
                continue;
            }
            if ($since !== null && Schema::hasColumn($table, 'created_at')) {
                $gone = (int) DB::table($table)->where('sub_institute_id', (string) $tenant)->where('created_at', '>=', $since->toDateTimeString())->delete();
                $swept[$table][$tenant] = $gone;
            } else {
                $leftover[$table][$tenant] = $n - $was;
            }
        }
    }
}

// 6 ---- saved media
$files = 0;
foreach (Q1_TENANTS as $t) {
    $files += q1_rrmdir(Q1_MEDIA_ROOT . '\\public\\g2g_social\\' . $t);
}

// ---- the picture after, compared with the picture before
$after = q1_snapshot();
file_put_contents($dir . '/snapshot-after.json', json_encode($after, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$report = [];
$differences = [];
if ($before !== null) {
    $tables = array_unique(array_merge(array_keys($before['tenant_counts']), array_keys($after['tenant_counts']), ['g2g_data_connectors', 'g2g_social_posts', 'g2g_social_post_targets', 'g2g_social_post_events', 'tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g']));
    sort($tables);
    foreach ($tables as $table) {
        foreach (Q1_TENANTS as $t) {
            $b = (int) ($before['tenant_counts'][$table][(string) $t] ?? 0);
            $a = (int) ($after['tenant_counts'][$table][(string) $t] ?? 0);
            $touched = isset($removed[$table]) || isset($swept[$table]) || $b !== $a;
            if ($touched || in_array($table, ['g2g_data_connectors', 'g2g_social_posts', 'g2g_social_post_targets', 'g2g_social_post_events'], true)) {
                $report[] = ['table' => $table, 'tenant' => $t, 'before' => $b, 'after' => $a, 'equal' => $a === $b];
            }
            if ($a !== $b) {
                $differences[] = "$table tenant $t: before $b, after $a";
            }
        }
    }
    foreach (['rights_rows_of_tenant_profiles', 'tokens_of_tenant_users'] as $k) {
        $report[] = ['table' => $k, 'tenant' => 'both profiles/users', 'before' => $before[$k], 'after' => $after[$k], 'equal' => $before[$k] === $after[$k]];
        if ($before[$k] !== $after[$k]) {
            $differences[] = "$k: before {$before[$k]}, after {$after[$k]}";
        }
    }
    if ($before['users'] !== $after['users'] || $before['profiles'] !== $after['profiles']) {
        $differences[] = 'the user / profile id lists of the two tenants differ: before ' . json_encode([$before['users'], $before['profiles']]) . ' after ' . json_encode([$after['users'], $after['profiles']]);
    }
}
$totals = [];
foreach (Q1_KEY_TABLES as $t) {
    $totals[] = ['table' => $t, 'global_rows_before' => $before['totals'][$t] ?? null, 'global_rows_after' => $after['totals'][$t] ?? null,
        'note' => ($before['totals'][$t] ?? null) === $after['totals'][$t] ? 'equal' : 'differs (this is a shared database: other sessions write too; the tenant-scoped rows above are the proof)'];
}

if ($differences === [] && $before !== null && is_file($manifestFile)) {
    rename($manifestFile, $dir . '/seed-manifest.cleaned.json');
}

q1_out([
    'cleanup' => $before === null ? 'done (there was no before picture: counts below are the after picture only)' : ($differences === [] ? 'DONE: every tenant-scoped count equals the picture before the seed' : 'INCOMPLETE'),
    'database' => $facts, 'removed_rows' => $removed, 'swept_after_the_seed' => $swept, 'leftover_not_removed' => $leftover, 'media_files_removed' => $files,
    'tenant_scoped_before_after' => $report, 'global_totals_of_touched_tables' => $totals, 'differences' => $differences,
]);
exit($differences === [] && $leftover === [] ? 0 : 4);
