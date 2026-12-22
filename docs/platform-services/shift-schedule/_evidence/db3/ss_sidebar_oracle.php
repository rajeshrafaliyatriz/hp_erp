<?php
/**
 * The REAL sidebar endpoint (tblmenumasterG2gController::displaySidebarMenu), called as one real administrator, DEV database only.
 * Saves the list of access_links that administrator receives, so a before and an after can be diffed. It mints one short-lived token for that call and deletes it again.
 *
 *   php ss_sidebar_oracle.php <out.json>
 *
 * Refuses to run on the deployed host (128.199.17.97) or APP_ENV=production. Prints no token and no personal data.
 */
$root = 'C:/Users/MILAN/Downloads/hp_erp';
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\user\tblmenumasterG2gController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97') || config('app.env') === 'production') { fwrite(STDERR, "REFUSED: dev only\n"); exit(3); }
$out = $argv[1] ?? '';
if ($out === '') { fwrite(STDERR, "usage: php ss_sidebar_oracle.php <out.json>\n"); exit(2); }

// An active administrator whose profile holds a right on all three rows (so the diff has something to show).
// Before the migration the rights are in the table; AFTER it they are gone, so the second argument (the before-image written by ss_menu_retire.php) names the same profiles.
$profiles = null;
if (isset($argv[2]) && is_file($argv[2])) {
    $image = json_decode(file_get_contents($argv[2]), true);
    $byMenu = [];
    foreach ($image['rights_rows'] as $r) $byMenu[(int) $r['menu_id']][(int) $r['profile_id']] = true;
    // the profiles that held a right on ALL the rows of the image (three for the organisation set, one for the enterprise-brain set)
    $profiles = $byMenu !== [] ? array_keys(array_intersect_key(...array_values($byMenu))) : [];
}
if ($profiles !== null && $profiles !== []) {
    $in = implode(',', array_map('intval', $profiles));
    $row = DB::selectOne("SELECT u.id, u.user_profile_id, u.sub_institute_id FROM tbluser u WHERE u.user_profile_id IN ($in) AND u.status = 1 AND u.deleted_at IS NULL AND u.sub_institute_id < 99000 ORDER BY u.sub_institute_id = 6 DESC, u.id LIMIT 1");
} else {
    $row = DB::selectOne(
        "SELECT u.id, u.user_profile_id, u.sub_institute_id FROM tbluser u
           JOIN tblgroupwise_rights_g2g a ON a.profile_id = u.user_profile_id AND a.menu_id = 306
           JOIN tblgroupwise_rights_g2g b ON b.profile_id = u.user_profile_id AND b.menu_id = 304
           JOIN tblgroupwise_rights_g2g c ON c.profile_id = u.user_profile_id AND c.menu_id = 489
          WHERE u.status = 1 AND u.deleted_at IS NULL AND u.sub_institute_id < 99000
          ORDER BY u.sub_institute_id = 6 DESC, u.id LIMIT 1"
    );
}
if (!$row) { fwrite(STDERR, "no user holds all three rights on dev: nothing to compare\n"); exit(4); }
echo "(compared as user #{$row->id}, profile {$row->user_profile_id}, organisation {$row->sub_institute_id})\n";

$user = tbluserModel::find($row->id);
$token = $user->createToken('ss_menu_oracle', ['*'], now()->addMinutes(20))->plainTextToken;
try {
    $request = Request::create('/api/user/ajax_sidebar_menu_g2g', 'GET', [
        'sub_institute_id' => $row->sub_institute_id, 'profile_id' => $row->user_profile_id, 'user_profile_id' => $row->user_profile_id, 'type' => 'api',
    ]);
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $response = app(tblmenumasterG2gController::class)->displaySidebarMenu($request);
    $json = json_decode($response->getContent(), true);
} finally {
    DB::table('personal_access_tokens')->where('name', 'ss_menu_oracle')->where('tokenable_id', $row->id)->delete();
}

$links = [];
$walk = function ($node) use (&$walk, &$links) {
    if (!is_array($node)) return;
    if (isset($node['access_link']) && $node['access_link'] !== null && $node['access_link'] !== '') $links[] = $node['access_link'];
    foreach ($node as $v) if (is_array($v)) $walk($v);
};
$walk($json['data'] ?? []);
$links = array_values(array_unique($links));
sort($links);
file_put_contents($out, json_encode(['status' => $json['status_code'] ?? $json['status'] ?? null, 'count' => count($links), 'access_links' => $links], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
// the addresses to report on: those of the before-image when given, else the original three plus the Enterprise Brain row
$watch = isset($image['links']) ? array_keys($image['links']) : ['/organization/setup', '/module/organizational-management/organization-setup/shift-master', '/module/organizational-management/readiness-gates', '/ai/knowledge-graph/enterprise-brain'];
$report = [];
foreach ($watch as $w) $report[] = $w . ' ' . (in_array($w, $links, true) ? 'PRESENT' : 'absent');
printf("status=%s access_links received=%d | %s\n", json_encode($json['status_code'] ?? $json['status'] ?? null), count($links), implode(' | ', $report));
$left = DB::table('personal_access_tokens')->where('name', 'ss_menu_oracle')->count();
echo "tokens left behind: $left\n";
