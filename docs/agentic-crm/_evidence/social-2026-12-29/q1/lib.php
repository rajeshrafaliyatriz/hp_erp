<?php
/**
 * Shared by the Q1 PHP helpers (proof.php, seed.php, cleanup.php, dbh.php). Run them ONLY through `python stack.py php <script>` (or q1env.run_php): that gives them the child
 * environment (dev database, stand-in addresses, a throw-away APP_KEY, the other database connections pointed at a dead address).
 *
 * What every helper promises:
 *   - DEV only: q1_guard() exits 2 unless the default connection is `mysql` on the dev host AND the `live` connection has been pointed at the dead sentinel 127.0.0.1:9.
 *   - Only the two sentinel tenants: 99502 (the throw-away organisation) and 99512 (ONE outsider user + ONE token, for the "another tenant" check). Nothing else is ever written.
 *   - The knowledge-graph triggers (g2g_kg_*) are switched off for the helper's own session (`SET @g2g_graph_sync_off = 1`), so inserting and deleting people queues nothing.
 *   - Nothing here prints a token, a password or a key.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const Q1_TENANT = 99502;
const Q1_OUTSIDER = 99512;
const Q1_TENANTS = [99502, 99512];
const Q1_DEV_HOST = '202.47.117.220';
const Q1_MEDIA_ROOT = 'D:\\dev\\e2e-social\\media';

/** Tables whose global row count is shown in the before / after report (whatever else happens on the shared dev database). */
const Q1_KEY_TABLES = ['tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'personal_access_tokens', 'g2g_data_connectors', 'g2g_social_posts', 'g2g_social_post_targets', 'g2g_social_post_events', 'g2g_graph_outbox'];

function q1_dir(): string
{
    return __DIR__;
}

function q1_boot(): void
{
    $root = dirname(__DIR__, 5);
    require_once $root . '/vendor/autoload.php';
    $app = require_once $root . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
}

/** Refuse unless this is the DEV database and the live connection cannot reach anything. Returns facts that are safe to print. */
function q1_guard(string $what): array
{
    $default = (string) config('database.default');
    $cfg = (array) config("database.connections.$default");
    $host = (string) ($cfg['host'] ?? '');
    $liveHost = (string) config('database.connections.live.host');
    $livePort = (string) config('database.connections.live.port');
    $refuse = null;
    if ($default !== 'mysql') {
        $refuse = "the default connection is `$default`, not `mysql`";
    } elseif (! str_contains($host, Q1_DEV_HOST)) {
        $refuse = 'the default connection does not point at the dev host';
    } elseif ($liveHost !== '127.0.0.1' || $livePort !== '9') {
        $refuse = 'the `live` connection is not pointed at the dead sentinel address (the child environment was not applied)';
    }
    if ($refuse !== null) {
        fwrite(STDERR, "REFUSED ($what): $refuse. Run helpers through `python stack.py php <script>`.\n");
        exit(2);
    }

    return ['connection' => $default, 'host' => $host, 'database' => $cfg['database'] ?? null, 'server' => (string) (DB::selectOne('select version() as v')->v ?? ''),
        'live_connection_points_at' => "$liveHost:$livePort (dead on purpose)"];
}

function q1_graph_off(): void
{
    DB::statement('SET @g2g_graph_sync_off = 1');
}

function q1_out(array $data): void
{
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
}

/** Every table that has a `sub_institute_id` column. */
function q1_tenant_tables(): array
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
 * Rows per tenant in every table that has a tenant column: ['table' => ['99502' => n, '99512' => m]] (only non-zero). The ids are compared as STRINGS (a text column such as the
 * rights table's holds '99502,6' in places: only an exact match counts).
 */
function q1_tenant_counts(array $tenants = Q1_TENANTS): array
{
    $result = [];
    $in = implode(',', array_map(fn ($t) => "'" . (int) $t . "'", $tenants));
    foreach (array_chunk(q1_tenant_tables(), 25) as $chunk) {
        $parts = array_map(fn ($t) => "(SELECT '$t' AS t, CAST(`sub_institute_id` AS CHAR) AS tenant, COUNT(*) AS n FROM `$t` WHERE `sub_institute_id` IN ($in) GROUP BY 2)", $chunk);
        try {
            $rows = DB::select(implode(' UNION ALL ', $parts));
        } catch (Throwable $e) {
            $rows = [];
            foreach ($chunk as $t) {
                try {
                    foreach (DB::select("SELECT '$t' AS t, CAST(`sub_institute_id` AS CHAR) AS tenant, COUNT(*) AS n FROM `$t` WHERE `sub_institute_id` IN ($in) GROUP BY 2") as $r) {
                        $rows[] = $r;
                    }
                } catch (Throwable $e2) {
                    // a table this account cannot read: nothing to count
                }
            }
        }
        foreach ($rows as $r) {
            if ((int) $r->n > 0) {
                $result[$r->t][(string) $r->tenant] = (int) $r->n;
            }
        }
    }
    ksort($result);

    return $result;
}

/** The numbers the before / after report compares. */
function q1_snapshot(): array
{
    $totals = [];
    foreach (Q1_KEY_TABLES as $t) {
        $totals[$t] = Schema::hasTable($t) ? (int) DB::table($t)->count() : null;
    }
    $profiles = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', Q1_TENANTS)->pluck('id')->map(fn ($v) => (int) $v)->all();
    $users = DB::table('tbluser')->whereIn('sub_institute_id', Q1_TENANTS)->pluck('id')->map(fn ($v) => (int) $v)->all();

    return [
        'taken_at' => now()->toDateTimeString() . ' UTC',
        'tenants' => Q1_TENANTS,
        'tenant_counts' => q1_tenant_counts(),
        'totals' => $totals,
        'rights_rows_of_tenant_profiles' => $profiles === [] ? 0 : (int) DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profiles)->count(),
        'tokens_of_tenant_users' => $users === [] ? 0 : (int) DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $users)->count(),
        'profiles' => $profiles,
        'users' => $users,
    ];
}

function q1_menu_ids(): array
{
    $ids = [];
    foreach (['sales' => '/module/crm', 'marketing' => '/module/crm/marketing', 'social' => '/module/crm/marketing/social-posts'] as $key => $link) {
        $ids[$key] = (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id');
    }

    return $ids;
}

/** Removes a directory below the media root and nothing else. */
function q1_rrmdir(string $dir): int
{
    $root = realpath(Q1_MEDIA_ROOT);
    $real = realpath($dir);
    if ($root === false || $real === false || ! str_starts_with($real, $root . DIRECTORY_SEPARATOR) || $real === $root) {
        return 0;
    }
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : (@unlink($item->getPathname()) ? $n++ : null);
    }
    @rmdir($real);

    return $n;
}
