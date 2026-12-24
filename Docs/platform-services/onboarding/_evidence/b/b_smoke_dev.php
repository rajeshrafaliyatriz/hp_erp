<?php
// READ-ONLY smoke of the engine against the dev database (default connection). Writes nothing: overview, journey and people only.
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Viewer;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$service = new OnboardingService();
$out = [];

// one administrator of the organisation with the most people, and one plain employee of it
$tenant = (int) DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')->groupBy('sub_institute_id')->orderByRaw('COUNT(*) DESC')->limit(1)->value('sub_institute_id');
$people = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->get(['id', 'user_profile_id', 'first_name']);
$byRole = [];
foreach ($people as $p) {
    $role = RoleKey::forProfileId($p->user_profile_id ? (int) $p->user_profile_id : null);
    $byRole[$role ?? 'none'][] = $p;
}
$out['tenant'] = $tenant;
$out['people_by_role'] = array_map('count', $byRole);

foreach (['administrator', 'hr_manager', 'employee'] as $role) {
    $p = $byRole[$role][0] ?? null;
    if (! $p) {
        continue;
    }
    $viewer = new Viewer($tenant, (int) $p->id, (int) $p->user_profile_id, $role);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t = microtime(true);
    $overview = $service->overview($viewer);
    $ms = round((microtime(true) - $t) * 1000);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    $out[$role] = [
        'user' => (int) $p->id,
        'ms' => $ms,
        'queries' => $queries,
        'canManage' => $overview['viewer']['canManage'],
        'journeys' => array_map(fn ($j) => [$j['module'], 'setup ' . $j['setup']['done'] . '/' . $j['setup']['total'], 'mine ' . $j['mine']['done'] . '/' . $j['mine']['total'], 'isNew' => $j['isNew'], 'next' => $j['next']['key'] ?? null], $overview['journeys']),
    ];
}

$admin = $byRole['administrator'][0] ?? null;
if ($admin) {
    $viewer = new Viewer($tenant, (int) $admin->id, (int) $admin->user_profile_id, 'administrator');
    try {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = $service->people($viewer);
        $out['people'] = ['queries' => count(DB::getQueryLog()), 'total' => $page['total'], 'pages' => $page['pages'], 'first3' => array_slice($page['people'], 0, 3)];
    } catch (\Throwable $e) {
        $out['people'] = get_class($e) . ': ' . $e->getMessage();
    }
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
