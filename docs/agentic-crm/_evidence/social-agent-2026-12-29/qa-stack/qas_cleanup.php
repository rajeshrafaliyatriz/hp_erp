<?php
/**
 * QA-STACK cleanup: removes EVERYTHING the rehearsal wrote to the DEV database and the local disk, and nothing else, then prints before / after counts of every tenant-scoped table.
 * Safe to run twice and when the seed stopped half way (works from seed-manifest.json when there is one, and from the two sentinel tenants otherwise). Exit code 0 only when every
 * tenant-scoped count equals the picture before the seed.
 *
 *   1. the social + agent rows of the two sentinel tenants (events, targets, posts, agent runs, agents): all of them (the tenants were clean when the seed started);
 *   2. connectors, products and offers of the two sentinel tenants (the seed refuses unless they were empty);
 *   3. ai_usage_events written for the tenant after the seed started (the model calls of the agent);
 *   4. Sanctum tokens made by the seed, rights rows of the writer profile, rows of every table with a foreign key to tbluser that point at the throw-away users (Q2 found
 *      user_preferences.user_id), the two throw-away users and the writer profile (by id with name checks);
 *   5. a sweep of every other table that has a tenant column: a row that appeared after the seed started (created_at) in tenant 99502 / 99512 is removed too; a table without a
 *      created_at that grew is reported as LEFTOVER (never guessed at);
 *   6. the saved media files of the two tenants (below D:\dev\e2e-social-agent\media only) and every file in the agent's temp folder.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__ . '/qas_lib.php';
qas_boot();
$facts = qas_guard('cleanup');
qas_graph_off();

$dir = qas_dir();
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

// 1 + 2 ---- social, agent rows and connectors, products, offers
foreach (QAS_TENANTS as $t) {
    foreach (['g2g_social_post_events', 'g2g_social_post_targets', 'g2g_social_posts', 'g2g_social_agent_runs', 'g2g_social_agents'] as $table) {
        if (Schema::hasTable($table)) {
            $del($table, DB::table($table)->where('sub_institute_id', $t));
        }
    }
}
$beforeCounts = (array) ($before['tenant_counts'] ?? []);
foreach (['g2g_data_connectors', 'g2g_signal_products', 'g2g_product_offers'] as $table) {
    foreach (QAS_TENANTS as $t) {
        if ((int) ($beforeCounts[$table][(string) $t] ?? 0) === 0 && Schema::hasTable($table)) {
            $del($table, DB::table($table)->where('sub_institute_id', $t));
        }
    }
}
// 3 ---- the model calls of the agent
if (Schema::hasTable('ai_usage_events') && $since !== null) {
    foreach (QAS_TENANTS as $t) {
        if ((int) ($beforeCounts['ai_usage_events'][(string) $t] ?? 0) === 0) {
            $del('ai_usage_events', DB::table('ai_usage_events')->where('sub_institute_id', $t)->where('created_at', '>=', $since->toDateTimeString()));
        }
    }
}

// 4 ---- people, rights, tokens
$userIds = array_map('intval', $manifest['created_users'] ?? []);
$adminId = (int) ($manifest['admin_user_id'] ?? 0);
$profileIds = array_map('intval', $manifest['created_profiles'] ?? []);
$userIds = array_values(array_filter($userIds, fn ($id) => DB::table('tbluser')->where('id', $id)->whereIn('sub_institute_id', QAS_TENANTS)->whereIn('user_name', ['qas_writer', 'qas_outsider'])->exists()));
$profileIds = array_values(array_filter($profileIds, fn ($id) => DB::table('tbluserprofilemaster')->where('id', $id)->where('sub_institute_id', QAS_TENANT)->where('name', 'QAS Writer')->exists()));
foreach (DB::table('tbluser')->whereIn('user_name', ['qas_writer', 'qas_outsider'])->whereIn('sub_institute_id', QAS_TENANTS)->pluck('id') as $id) {
    $userIds[] = (int) $id;
}
foreach (DB::table('tbluserprofilemaster')->where('name', 'QAS Writer')->where('sub_institute_id', QAS_TENANT)->pluck('id') as $id) {
    $profileIds[] = (int) $id;
}
$userIds = array_values(array_unique($userIds));
$profileIds = array_values(array_unique($profileIds));

$tokenOwners = array_values(array_unique(array_filter(array_merge($userIds, [$adminId]))));
$tokenIds = array_map('intval', $manifest['token_ids'] ?? []);
$del('personal_access_tokens', DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->where(function ($q) use ($tokenIds, $tokenOwners) {
    $q->whereIn('id', $tokenIds ?: [0]);
    $q->orWhere(fn ($w) => $w->whereIn('tokenable_id', $tokenOwners ?: [0])->where('name', 'like', 'qas-%'));
}));
$rightsIds = array_map('intval', $manifest['rights_ids'] ?? []);
$del('tblgroupwise_rights_g2g', DB::table('tblgroupwise_rights_g2g')->where(function ($q) use ($rightsIds, $profileIds) {
    $q->whereIn('id', $rightsIds ?: [0])->orWhereIn('profile_id', $profileIds ?: [0]);
}));
// every table with a foreign key to tbluser: rows that point at the throw-away users (and the administrator's rows created after the seed started)
$fkRemoved = [];
foreach (DB::select("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'tbluser' AND REFERENCED_COLUMN_NAME = 'id'") as $fk) {
    if (! preg_match('/^[A-Za-z0-9_]+$/', $fk->t . $fk->c) || in_array($fk->t, ['personal_access_tokens'], true)) {
        continue;
    }
    $n = (int) DB::table($fk->t)->whereIn($fk->c, $userIds ?: [0])->delete();
    if ($adminId && $since !== null && Schema::hasColumn($fk->t, 'created_at')) {
        $n += (int) DB::table($fk->t)->where($fk->c, $adminId)->where('created_at', '>=', $since->toDateTimeString())->delete();
    }
    if ($n > 0) {
        $fkRemoved[$fk->t . '.' . $fk->c] = $n;
    }
}
$del('tbluser', DB::table('tbluser')->whereIn('id', $userIds ?: [0]));
$del('tbluserprofilemaster', DB::table('tbluserprofilemaster')->whereIn('id', $profileIds ?: [0]));

// 5 ---- a sweep of what else appeared in the sentinel tenants after the seed started
$swept = [];
$leftover = [];
if ($before !== null) {
    foreach (qas_tenant_counts() as $table => $perTenant) {
        foreach ($perTenant as $tenant => $n) {
            $was = (int) ($before['tenant_counts'][$table][$tenant] ?? 0);
            if ($n <= $was) {
                continue;
            }
            if ($since !== null && Schema::hasColumn($table, 'created_at')) {
                $swept[$table][$tenant] = (int) DB::table($table)->where('sub_institute_id', (string) $tenant)->where('created_at', '>=', $since->toDateTimeString())->delete();
            } else {
                $leftover[$table][$tenant] = $n - $was;
            }
        }
    }
}

// 6 ---- files
$media = 0;
foreach (QAS_TENANTS as $t) {
    $media += qas_rrmdir(QAS_MEDIA_ROOT . '\\public\\g2g_social\\' . $t);
}
$tmp = 0;
foreach (glob(QAS_TMP_DIR . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
    if (is_file($f) && @unlink($f)) {
        $tmp++;
    }
}

// ---- the picture after, compared with the picture before
$after = qas_snapshot();
file_put_contents($dir . '/snapshot-after.json', json_encode($after, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$report = [];
$differences = [];
if ($before !== null) {
    $tables = array_unique(array_merge(array_keys($before['tenant_counts']), array_keys($after['tenant_counts']), ['g2g_data_connectors', 'g2g_social_posts', 'g2g_social_post_targets', 'g2g_social_post_events', 'g2g_social_agents',
        'g2g_social_agent_runs', 'g2g_signal_products', 'g2g_product_offers', 'ai_usage_events', 'tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g']));
    sort($tables);
    foreach ($tables as $table) {
        foreach (QAS_TENANTS as $t) {
            $b = (int) ($before['tenant_counts'][$table][(string) $t] ?? 0);
            $a = (int) ($after['tenant_counts'][$table][(string) $t] ?? 0);
            $touched = isset($removed[$table]) || isset($swept[$table]) || $b !== $a || $a > 0;
            if ($touched || in_array($table, ['g2g_data_connectors', 'g2g_social_posts', 'g2g_social_agents', 'g2g_social_agent_runs', 'g2g_signal_products', 'g2g_product_offers'], true)) {
                $report[] = ['table' => $table, 'tenant' => $t, 'before' => $b, 'after' => $a, 'equal' => $a === $b];
            }
            if ($a !== $b) {
                $differences[] = "$table tenant $t: before $b, after $a";
            }
        }
    }
    foreach (['rights_rows_of_tenant_profiles', 'tokens_of_tenant_users', 'agent_temp_files', 'media_files'] as $k) {
        $report[] = ['table' => $k, 'tenant' => 'both', 'before' => $before[$k] ?? 0, 'after' => $after[$k], 'equal' => ($before[$k] ?? 0) === $after[$k]];
        if (($before[$k] ?? 0) !== $after[$k]) {
            $differences[] = "$k: before " . ($before[$k] ?? 0) . ", after {$after[$k]}";
        }
    }
    if ($before['users'] !== $after['users'] || $before['profiles'] !== $after['profiles']) {
        $differences[] = 'the user / profile id lists of the two tenants differ: before ' . json_encode([$before['users'], $before['profiles']]) . ' after ' . json_encode([$after['users'], $after['profiles']]);
    }
}
$totals = [];
foreach (QAS_KEY_TABLES as $t) {
    $totals[] = ['table' => $t, 'global_rows_before' => $before['totals'][$t] ?? null, 'global_rows_after' => $after['totals'][$t] ?? null,
        'note' => ($before['totals'][$t] ?? null) === $after['totals'][$t] ? 'equal' : 'differs (shared database: other sessions write too; the tenant-scoped rows above are the proof)'];
}
if ($differences === [] && $before !== null && is_file($manifestFile)) {
    rename($manifestFile, $dir . '/seed-manifest.cleaned.json');
}

qas_out([
    'cleanup' => $before === null ? 'done (there was no before picture)' : ($differences === [] ? 'DONE: every tenant-scoped count equals the picture before the seed' : 'INCOMPLETE'),
    'database' => $facts, 'removed_rows' => $removed, 'removed_rows_pointing_at_the_throwaway_users' => $fkRemoved, 'swept_after_the_seed' => $swept, 'leftover_not_removed' => $leftover,
    'media_files_removed' => $media, 'agent_temp_files_removed' => $tmp, 'tenant_scoped_before_after' => $report, 'global_totals_of_touched_tables' => $totals, 'differences' => $differences,
]);
exit($differences === [] && $leftover === [] ? 0 : 4);
