<?php
/**
 * Browser sessions for the seeded people (for track Q2): the exact object a real sign-in hands the front end, built with the application's own LoginContextBuilder (it only READS the database),
 * plus the token the seed already made.  Writes  session-admin.secret  and  session-writer.secret  next to this file: each is JSON {"userData": {...}, "gtgSession": {...}} to be injected
 * the way the memory note g2gv0-browser-test-auth.md says (localStorage.userData, localStorage['gtg-session'], cookie gtg-session=1) BEFORE the first navigation.
 * The files hold a token: they are git-ignored and deleted by `python stack.py cleanup`.  Nothing secret is printed.
 *
 *   python stack.py session
 */

use App\Models\auth\tbluserModel;
use App\Services\Auth\LoginContextBuilder;

require __DIR__ . '/lib.php';
q1_boot();
q1_guard('session');

$manifestFile = q1_dir() . '/seed-manifest.json';
if (! is_file($manifestFile)) {
    fwrite(STDERR, "no seed-manifest.json: run `python stack.py seed` first\n");
    exit(3);
}
$manifest = json_decode((string) file_get_contents($manifestFile), true) ?: [];
$who = ['admin' => (int) ($manifest['admin_user_id'] ?? 0), 'writer' => (int) (($manifest['created_users'][0] ?? 0))];
$report = [];
foreach ($who as $label => $id) {
    $tokenFile = q1_dir() . "/token-$label.secret";
    $user = $id > 0 ? tbluserModel::find($id) : null;
    if (! $user || (int) $user->sub_institute_id !== Q1_TENANT || ! is_file($tokenFile)) {
        $report[$label] = 'skipped: the user or its token file is missing';
        continue;
    }
    $store = new Illuminate\Session\Store('q1-session', new Illuminate\Session\ArraySessionHandler(10));   // in memory: nothing is written anywhere
    $ctx = (new LoginContextBuilder())->forUser($user, $store);
    if ($ctx->termExpired) {
        $report[$label] = 'refused: no academic term covers today for this organisation (a real sign-in would be refused too)';
        continue;
    }
    $sd = $ctx->sessionData;
    $sd['APP_URL'] = 'http://127.0.0.1:8100';
    $sd['token'] = trim((string) file_get_contents($tokenFile));
    $role = ($sd['role_key'] ?? null) ?: strtolower((string) ($sd['user_profile_name'] ?? 'employee'));
    $gtg = ['user' => [
        'id' => (string) $sd['user_id'], 'email' => $sd['user_email'] ?? '', 'name' => trim(($sd['first_name'] ?? '') . ' ' . ($sd['last_name'] ?? '')), 'role' => $role,
        'profileName' => $sd['user_profile_name'] ?? null, 'profileId' => isset($sd['user_profile_id']) ? (string) $sd['user_profile_id'] : null, 'employeeNo' => $sd['employee_no'] ?? null,
        'subInstituteId' => (string) $sd['sub_institute_id'], 'syear' => isset($sd['syear']) ? (string) $sd['syear'] : null, 'orgName' => $sd['org_name'] ?? null,
        'orgId' => isset($sd['org_id']) ? (string) $sd['org_id'] : null, 'orgShortCode' => $sd['org_short_code'] ?? null, 'orgType' => $sd['org_type'] ?? null,
        'initials' => $sd['org_user'] ?? null, 'image' => $sd['user_image'] ?? null,
    ], 'isAuthenticated' => true, 'isLoading' => false];
    file_put_contents(q1_dir() . "/session-$label.secret", json_encode(['userData' => $sd, 'gtgSession' => $gtg], JSON_UNESCAPED_SLASHES));
    $report[$label] = ['user_id' => $id, 'profile' => $sd['user_profile_name'] ?? null, 'role_key' => $sd['role_key'] ?? null, 'organisation' => $sd['org_name'] ?? null,
        'sub_institute_id' => $sd['sub_institute_id'], 'syear' => $sd['syear'] ?? null, 'file' => "session-$label.secret (holds the token: not shown)"];
}
q1_out($report);
