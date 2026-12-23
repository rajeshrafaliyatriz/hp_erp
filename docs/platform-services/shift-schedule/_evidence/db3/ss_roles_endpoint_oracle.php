<?php
/**
 * The REAL Role & Permissions list (tblmenumasterG2gController::displayUserProfilesG2g, the route /api/user/ajax_user_profiles_g2g), called as one real administrator of organisation 6 and
 * one of organisation 7, DEV database only. Saves the roles each of them receives, so a before and an after can be compared. It mints one short-lived token per call and deletes it again.
 *
 *   php ss_roles_endpoint_oracle.php <out.json>
 *
 * Boots THIS checkout's application (the scratch tree it lives in), with the database settings of hp_erp/.env passed in through the process environment (nothing is copied or printed).
 * Refuses to run against the deployed host (128.199.17.97) or APP_ENV=production. Prints no token and no personal data (user ids only).
 */
$out = $argv[1] ?? '';
if ($out === '') { fwrite(STDERR, "usage: php ss_roles_endpoint_oracle.php <out.json>\n"); exit(2); }
if (is_file($out)) { fwrite(STDERR, "REFUSED: $out exists (never overwritten)\n"); exit(2); }

foreach (file(getenv('SS_ENV_FILE') ?: 'C:/Users/MILAN/Downloads/hp_erp/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
    if ($l === '' || $l[0] === '#' || !str_contains($l, '=')) continue;
    [$k, $v] = explode('=', $l, 2);
    $k = trim($k); $v = trim($v, " \t\"'");
    putenv("$k=$v"); $_ENV[$k] = $v; $_SERVER[$k] = $v;
}

$root = realpath(__DIR__ . '/../../../../..');           // the scratch tree: docs/platform-services/shift-schedule/_evidence/db3 -> repo root
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\user\tblmenumasterG2gController;
use App\Models\auth\tbluserModel;
use App\Services\Rbac\RoleRightsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97') || config('app.env') === 'production') { fwrite(STDERR, "REFUSED: dev only\n"); exit(3); }
echo "app root: $root\n";
echo 'host: ' . (str_contains((string) config('database.connections.mysql.host'), '202.47.117.220') ? 'dev' : 'NOT dev?!') . ' / ' . DB::selectOne('SELECT VERSION() v')->v . "\n";

$result = [];
foreach ([6, 7] as $tenant) {
    // an active administrator of this organisation
    $row = DB::selectOne(
        "SELECT u.id, u.user_profile_id FROM tbluser u JOIN tbluserprofilemaster p ON p.id = u.user_profile_id
          WHERE u.sub_institute_id = ? AND u.status = 1 AND u.deleted_at IS NULL AND p.role_key = 'administrator' AND p.deleted_at IS NULL ORDER BY u.id LIMIT 1",
        [$tenant]
    );
    if (!$row) { fwrite(STDERR, "no active administrator in organisation $tenant\n"); exit(4); }
    $user = tbluserModel::find($row->id);
    $token = $user->createToken('ss_roles_oracle', ['*'], now()->addMinutes(20))->plainTextToken;
    try {
        $request = Request::create('/api/user/ajax_user_profiles_g2g', 'GET', ['type' => 'api']);
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $response = app(tblmenumasterG2gController::class)->displayUserProfilesG2g($request, app(RoleRightsService::class));
        $http = $response->getStatusCode();
        $json = json_decode($response->getContent(), true);
    } finally {
        DB::table('personal_access_tokens')->where('name', 'ss_roles_oracle')->where('tokenable_id', $row->id)->delete();
    }
    $roles = $http === 200 ? array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['name'], 'user_count' => $r['user_count'], 'granted_screens' => $r['granted_screens']], $json['data'] ?? []) : [];
    usort($roles, fn ($a, $b) => $a['id'] <=> $b['id']);
    $result[(string) $tenant] = ['called_as_user_id' => (int) $row->id, 'http' => $http, 'role_count' => count($roles), 'roles' => $roles, 'message' => $http === 200 ? null : ($json['message'] ?? null)];
    echo "organisation $tenant (as user #{$row->id}): HTTP $http, " . count($roles) . ' roles: ' . implode(', ', array_map(fn ($r) => $r['name'], $roles)) . "\n";
}
$left = DB::table('personal_access_tokens')->where('name', 'ss_roles_oracle')->count();
echo "oracle tokens left behind: $left\n";
file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "saved: $out\n";
