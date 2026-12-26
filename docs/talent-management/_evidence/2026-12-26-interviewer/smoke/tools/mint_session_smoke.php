<?php
/*
 * Talent E2E sessions for the two logins the owner named (tenant 6, dev DB).
 *   php mint_session.php              -> mints a 3-hour Sanctum token per user, writes session json files (never prints a token)
 *   php mint_session.php --delete     -> deletes the minted tokens (by name) and the session files
 * Uses the app's own LoginContextBuilder so the session shape is the real login shape. No password is used or stored.
 */
chdir('D:/dev/w1-scratch/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use App\Models\auth\tbluserModel;
use App\Services\Auth\LoginContextBuilder;


// SAFETY: refuse to run unless the default connection is the LOCAL clone (127.0.0.1:3307) - never mint into a shared host.
if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: default DB is not the local clone. source e2e_env.sh first.
");
    exit(2);
}

$out = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke';
$who = ['admin' => 28, 'employee' => 63];           // confirmed by whois.php: tenant 6, profiles Admin(16) / Employee(17)
$tokenName = 'interviewer-smoke-2026-12-26';

if (in_array('--delete', $argv, true)) {
    foreach ($who as $label => $id) {
        $n = DB::table('personal_access_tokens')->where('tokenable_id', $id)->where('name', $tokenName)->delete();
        @unlink("$out/session_$label.json");
        echo "$label: deleted $n token row(s) + session file\n";
    }
    exit(0);
}

foreach ($who as $label => $id) {
    fwrite(STDERR, microtime(true)." $label: find user
");
    $user = tbluserModel::find($id);
    fwrite(STDERR, microtime(true)." $label: found
");
    if (!$user || (int) $user->sub_institute_id !== 6) { echo "$label: refusing (user missing or not tenant 6)\n"; continue; }

    $store = new Illuminate\Session\Store('talent-e2e', new Illuminate\Session\ArraySessionHandler(10));
    fwrite(STDERR, microtime(true)." $label: building context
");
    $ctx = (new LoginContextBuilder())->forUser($user, $store);
    fwrite(STDERR, microtime(true)." $label: context built
");
    if ($ctx->termExpired) { echo "$label: academic term expired for this tenant - sign-in would be refused\n"; continue; }

    $newToken = $user->createToken($tokenName, ['*'], now()->addHours(3));
    $sd = $ctx->sessionData;
    $sd['APP_URL'] = env('APP_URL');
    $sd['token'] = $newToken->plainTextToken;

    $roleKey = $sd['role_key'] ?? null;
    $role = $roleKey ?: strtolower((string) ($sd['user_profile_name'] ?? 'employee'));
    $gtg = [
        'user' => [
            'id' => (string) $sd['user_id'],
            'email' => $sd['user_email'] ?? '',
            'name' => trim(($sd['first_name'] ?? '') . ' ' . ($sd['last_name'] ?? '')),
            'role' => $role,
            'profileName' => $sd['user_profile_name'] ?? null,
            'profileId' => isset($sd['user_profile_id']) ? (string) $sd['user_profile_id'] : null,
            'employeeNo' => $sd['employee_no'] ?? null,
            'subInstituteId' => (string) $sd['sub_institute_id'],
            'syear' => isset($sd['syear']) ? (string) $sd['syear'] : null,
            'orgName' => $sd['org_name'] ?? null,
            'orgId' => isset($sd['org_id']) ? (string) $sd['org_id'] : null,
            'orgShortCode' => $sd['org_short_code'] ?? null,
            'orgType' => $sd['org_type'] ?? null,
            'initials' => $sd['org_user'] ?? null,
            'image' => $sd['user_image'] ?? null,
        ],
        'isAuthenticated' => true,
        'isLoading' => false,
    ];
    file_put_contents("$out/session_$label.json", json_encode(['userData' => $sd, 'gtgSession' => $gtg], JSON_UNESCAPED_SLASHES));
    echo "$label: ok user_id=$id tenant={$sd['sub_institute_id']} profile={$sd['user_profile_name']} role_key=" . var_export($roleKey, true) . " syear=" . var_export($sd['syear'] ?? null, true) . " token=(written to file, not printed)\n";
}
