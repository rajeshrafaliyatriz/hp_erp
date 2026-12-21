<?php
/**
 * LEAD: READ-ONLY smoke of the Onboarding engine against the LIVE database (128.199.17.97, MariaDB 10.1.48) as real live people. Nothing is written: only overview() / journey() /
 * the dashboard checklist's forUser() are called (none of them writes), and the independent raw-SQL rule of onb_oracle.php (including the parent chain) is run on the same data.
 *
 *   php Docs/platform-services/onboarding/_evidence/lead/onb_live_smoke.php
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Viewer;
use App\Services\Onboarding\NextStepsService;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

DB::setDefaultConnection('live');
DB::purge('mysql');
$live = DB::connection('live');
echo 'default connection: ', DB::getDefaultConnection(), '  host ', config('database.connections.live.host'), '  ', $live->selectOne('SELECT VERSION() v')->v, "\n";

function isAnchor(string $link): bool
{
    return str_starts_with($link, '/platform-services/') || in_array($link, ['/platform-services', '/settings?s=audit', '/documents'], true);
}
function holds(int $profile, int $menuId, int $tenant, string $right): bool
{
    $rights = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menuId)->get();
    $row = $rights->first(fn ($r) => (string) $r->sub_institute_id === (string) $tenant) ?? $rights->first();
    $col = 'can_' . $right;
    $ind = 'right_' . $right;

    return $row && (int) $row->$col === 1 && (! property_exists($row, $ind) || $row->$ind !== 'deny');
}
function chainOpen(int $menuId, int $profile, int $tenant): bool
{
    $seen = [];
    $id = $menuId;
    while (true) {
        if (isset($seen[$id])) {
            return false;
        }
        $seen[$id] = true;
        $row = DB::selectOne("SELECT id, parent_id FROM tblmenumaster_g2g WHERE id = ? AND deleted_at IS NULL AND status = 1 AND (sub_institute_id IS NULL OR sub_institute_id = '' OR FIND_IN_SET(?, sub_institute_id))", [$id, $tenant]);
        if (! $row || ! holds($profile, $id, $tenant, 'view')) {
            return false;
        }
        if ($row->parent_id === null) {
            return false;
        }
        if ((int) $row->parent_id === 0) {
            return true;
        }
        $id = (int) $row->parent_id;
    }
}
function expectedKeys(Viewer $v, array $steps): array
{
    $out = [];
    foreach ($steps as $key => $s) {
        if (! in_array('*', $s['audience'], true) && ! in_array($v->roleKey, $s['audience'], true)) {
            continue;
        }
        $rows = DB::select("SELECT id FROM tblmenumaster_g2g WHERE access_link = ? AND deleted_at IS NULL AND (status = 1 OR ?) AND (sub_institute_id IS NULL OR sub_institute_id = '' OR FIND_IN_SET(?, sub_institute_id))", [$s['link'], isAnchor($s['link']) ? 1 : 0, $v->tenant]);
        foreach ($rows as $menu) {
            if (holds($v->profileId, (int) $menu->id, $v->tenant, $s['right']) && (isAnchor($s['link']) || chainOpen((int) $menu->id, $v->profileId, $v->tenant))) {
                $out[$key] = true;
                break;
            }
        }
    }

    return $out;
}

$steps = [];
foreach (CatalogueRegistry::default()->steps() as $s) {
    $steps[$s->key] = ['link' => $s->gate->link, 'right' => $s->gate->right, 'audience' => $s->audience];
}

// A sample of real, active live people: the first of each role in each of the busiest organisations.
$people = DB::table('tbluser as u')->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
    ->where('u.status', 1)->whereNull('u.deleted_at')->whereIn('u.sub_institute_id', [1, 3, 6, 7, 13])
    ->orderBy('u.sub_institute_id')->orderBy('u.id')->get(['u.id as uid', 'u.sub_institute_id as tenant', 'u.user_profile_id as profile', 'p.role_key', 'p.name']);
$picked = [];
foreach ($people as $p) {
    $role = RoleKey::forUserId((int) $p->uid);
    if ($role === null) {
        continue;
    }
    $k = $p->tenant . ':' . $role;
    if (! isset($picked[$k])) {
        $picked[$k] = new Viewer((int) $p->tenant, (int) $p->uid, (int) $p->profile, $role);
    }
}
echo 'sample: ', count($picked), " real live people (tenant:role)\n\n";

$service = new OnboardingService();
$fails = 0;
$live->enableQueryLog();
foreach ($picked as $k => $viewer) {
    $live->flushQueryLog();
    $t0 = microtime(true);
    $got = [];
    try {
        $overview = $service->overview($viewer, null);
        foreach ($overview['journeys'] as $j) {
            foreach ($service->journey($viewer, $j['module'])['steps'] as $s) {
                $got[$s['key']] = $s['status'];
            }
        }
        $dash = (new NextStepsService())->forUser($viewer->tenant, $viewer->userId);
    } catch (Throwable $e) {
        echo str_pad($k, 22), 'THREW ', get_class($e), ': ', substr($e->getMessage(), 0, 160), "\n";
        $fails++;
        continue;
    }
    $queries = count($live->getQueryLog());
    $want = expectedKeys($viewer, $steps);
    $extra = array_values(array_diff(array_keys($got), array_keys($want)));
    $missing = array_values(array_diff(array_keys($want), array_keys($got)));
    $ok = $extra === [] && $missing === [];
    if (! $ok) {
        $fails++;
    }
    $counts = array_count_values($got);
    echo str_pad($k, 22), $ok ? 'OK   ' : 'DIFF ', str_pad((string) count($overview['journeys']) . ' journeys', 12), str_pad(count($got) . ' steps', 10),
        ' done=', $counts['done'] ?? 0, ' todo=', $counts['todo'] ?? 0, ' waiting=', $counts['waiting'] ?? 0, '  dashboard=', count($dash['steps']), ' steps  ',
        $queries, ' queries ', round((microtime(true) - $t0) * 1000), " ms\n";
    if (! $ok) {
        echo '      EXTRA ', json_encode($extra), ' MISSING ', json_encode($missing), "\n";
    }
}
echo "\n", $fails === 0 ? 'ALL OK: the engine and the independent SQL rule agree for every sampled live person' : "$fails problem(s)", "\n";
echo 'writes made by this script: 0 (it calls overview(), journey() and forUser() only)', "\n";
exit($fails === 0 ? 0 : 1);
