<?php
/**
 * Shared by the QA-STACK PHP helpers (qas_probe.php, qas_seed.php, qas_cleanup.php, qas_dbh.php). Run them ONLY through `python qas_stack.py php <script>` (or qas_env.run_php): that gives
 * them the child environment (dev database, stand-in addresses, a throw-away APP_KEY, the other database connections pointed at a dead address).
 *
 *   - DEV only: qas_guard() exits 2 unless the default connection is `mysql` on the dev host AND `live` points at the dead sentinel 127.0.0.1:9.
 *   - Only the two sentinel tenants 99502 (the organisation) and 99512 (ONE outsider user + ONE token). Nothing else is written.
 *   - The knowledge-graph triggers are switched off for the helper's own session.
 *   - Nothing here prints a token, a password or a key.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const QAS_TENANT = 99502;
const QAS_OUTSIDER = 99512;
const QAS_TENANTS = [99502, 99512];
const QAS_DEV_HOST = '202.47.117.220';
const QAS_MEDIA_ROOT = 'D:\\dev\\e2e-social-agent\\media';
const QAS_TMP_DIR = 'D:\\dev\\e2e-social-agent\\tmp';

/** Tables whose global row count is shown in the before / after report. */
const QAS_KEY_TABLES = ['tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'personal_access_tokens', 'g2g_data_connectors', 'g2g_social_posts', 'g2g_social_post_targets',
    'g2g_social_post_events', 'g2g_social_agents', 'g2g_social_agent_runs', 'g2g_signal_products', 'g2g_product_offers', 'ai_usage_events', 'g2g_graph_outbox'];

function qas_dir(): string
{
    return __DIR__;
}

function qas_boot(): void
{
    $root = dirname(__DIR__, 5);
    require_once $root . '/vendor/autoload.php';
    $app = require_once $root . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
}

function qas_guard(string $what): array
{
    $default = (string) config('database.default');
    $cfg = (array) config("database.connections.$default");
    $host = (string) ($cfg['host'] ?? '');
    $liveHost = (string) config('database.connections.live.host');
    $livePort = (string) config('database.connections.live.port');
    $refuse = null;
    if ($default !== 'mysql') {
        $refuse = "the default connection is `$default`, not `mysql`";
    } elseif (! str_contains($host, QAS_DEV_HOST)) {
        $refuse = 'the default connection does not point at the dev host';
    } elseif ($liveHost !== '127.0.0.1' || $livePort !== '9') {
        $refuse = 'the `live` connection is not pointed at the dead sentinel address (the child environment was not applied)';
    } elseif (! str_starts_with((string) config('deepseek.base_url'), 'http://127.0.0.1:8420') || ! str_starts_with((string) config('ai.provider.gemini.base_url'), 'http://127.0.0.1:8420')) {
        $refuse = 'the model base URLs do not point at the local stand-in';
    }
    if ($refuse !== null) {
        fwrite(STDERR, "REFUSED ($what): $refuse. Run helpers through `python qas_stack.py php <script>`.\n");
        exit(2);
    }

    return ['connection' => $default, 'host' => $host, 'database' => $cfg['database'] ?? null, 'server' => (string) (DB::selectOne('select version() as v')->v ?? ''),
        'live_connection_points_at' => "$liveHost:$livePort (dead on purpose)"];
}

function qas_graph_off(): void
{
    DB::statement('SET @g2g_graph_sync_off = 1');
}

function qas_out(array $data): void
{
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
}

/** Every table that has a `sub_institute_id` column. */
function qas_tenant_tables(): array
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

/** Rows per tenant in every table that has a tenant column: ['table' => ['99502' => n, '99512' => m]] (only non-zero). Ids compared as STRINGS. */
function qas_tenant_counts(array $tenants = QAS_TENANTS): array
{
    $result = [];
    $in = implode(',', array_map(fn ($t) => "'" . (int) $t . "'", $tenants));
    foreach (array_chunk(qas_tenant_tables(), 25) as $chunk) {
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

/** How many files of a folder match a glob (the temp folder of the agent). */
function qas_count_files(string $dir, string $glob = '*'): int
{
    $found = glob(rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $glob) ?: [];

    return count(array_filter($found, 'is_file'));
}

function qas_snapshot(): array
{
    $totals = [];
    foreach (QAS_KEY_TABLES as $t) {
        $totals[$t] = Schema::hasTable($t) ? (int) DB::table($t)->count() : null;
    }
    $profiles = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', QAS_TENANTS)->pluck('id')->map(fn ($v) => (int) $v)->all();
    $users = DB::table('tbluser')->whereIn('sub_institute_id', QAS_TENANTS)->pluck('id')->map(fn ($v) => (int) $v)->all();

    return [
        'taken_at' => now()->toDateTimeString() . ' UTC',
        'tenants' => QAS_TENANTS,
        'tenant_counts' => qas_tenant_counts(),
        'totals' => $totals,
        'rights_rows_of_tenant_profiles' => $profiles === [] ? 0 : (int) DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profiles)->count(),
        'tokens_of_tenant_users' => $users === [] ? 0 : (int) DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $users)->count(),
        'profiles' => $profiles,
        'users' => $users,
        'agent_temp_files' => qas_count_files(QAS_TMP_DIR),
        'media_files' => qas_count_media(),
    ];
}

function qas_count_media(): int
{
    $n = 0;
    foreach (QAS_TENANTS as $t) {
        $dir = QAS_MEDIA_ROOT . '\\public\\g2g_social\\' . $t;
        if (is_dir($dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $f->isFile() && $n++;
            }
        }
    }

    return $n;
}

function qas_menu_ids(): array
{
    $ids = [];
    foreach (['sales' => '/module/crm', 'marketing' => '/module/crm/marketing', 'social' => '/module/crm/marketing/social-posts'] as $key => $link) {
        $ids[$key] = (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id');
    }

    return $ids;
}

/** Removes a directory below the media root and nothing else. */
function qas_rrmdir(string $dir): int
{
    $root = realpath(QAS_MEDIA_ROOT);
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
