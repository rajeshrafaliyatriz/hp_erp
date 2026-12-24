<?php
/**
 * Browser sign-in tokens for the Help Guide walkthroughs and end-to-end run (21 Dec 2026). Writes to the DEV database only
 * (connection `mysql`, 202.47.117.220): ONE row per person in `personal_access_tokens`, expiring after three hours. It creates no
 * person, organisation or right.
 *
 * The people are the SYNTHETIC G2G Demo people of dev organisations 19 and 20 (user names `demo.branch*@g2g-demo.example`). On db3
 * the same tenant numbers belong to REAL organisations, so the script refuses to run on any connection but the dev host and refuses
 * any user whose name is not a g2g-demo.example address.
 *
 *   php Docs/platform-services/help-guide/_evidence/hg_mint_sessions.php <session-file.json outside the repo>
 *   php Docs/platform-services/help-guide/_evidence/hg_mint_sessions.php --delete <session-file.json>
 *
 * The tokens are never printed. The session file is written in the shape the browser library reads.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;

$args = array_slice($argv, 1);
$delete = in_array('--delete', $args, true);
$args = array_values(array_filter($args, fn($a) => $a !== '--delete'));
$sessionFile = $args[0] ?? null;
if (!$sessionFile) {
    fwrite(STDERR, "usage: php hg_mint_sessions.php [--delete] <session-file.json outside the repo>\n");
    exit(2);
}
if (config('database.default') !== 'mysql' || config('database.connections.mysql.host') !== '202.47.117.220') {
    fwrite(STDERR, "refusing: this script is for the dev connection (202.47.117.220) only.\n");
    exit(2);
}

// key in the session file => dev user id (all in the synthetic G2G Demo organisations)
$people = ['demo19_admin' => 584, 'demo19_emp1' => 585, 'demo20_admin' => 591, 'demo20_emp1' => 592];
$ROLE = ['demo19_admin' => 'administrator', 'demo19_emp1' => 'employee', 'demo20_admin' => 'administrator', 'demo20_emp1' => 'employee'];

if ($delete) {
    $n = DB::table('personal_access_tokens')->whereIn('tokenable_id', array_values($people))->where('name', 'like', 'hg-e2e%')->delete();
    if (is_file($sessionFile)) {
        unlink($sessionFile);
    }
    echo "removed $n hg-e2e tokens and the session file.\n";
    exit(0);
}

$session = [];
foreach ($people as $key => $id) {
    $u = DB::table('tbluser')->where('id', $id)->first(['id', 'user_name', 'first_name', 'sub_institute_id', 'user_profile_id', 'status']);
    if (!$u || !str_ends_with((string) $u->user_name, '@g2g-demo.example') || !in_array((int) $u->sub_institute_id, [19, 20], true) || (int) $u->status !== 1) {
        fwrite(STDERR, "refusing: user $id is not an active synthetic demo person of organisation 19 or 20.\n");
        exit(3);
    }
    // ADDITIVE since 23 Dec 2026: a token that is still valid stays valid (a walk that is running keeps its sign-in); only EXPIRED tokens of this script are pruned.
    DB::table('personal_access_tokens')->where('tokenable_id', $id)->where('name', 'like', 'hg-e2e%')->where('expires_at', '<', now())->delete();
    $token = tbluserModel::findOrFail($id)->createToken('hg-e2e-' . date('Hi'));
    DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
    $session[$key] = [
        'user_id' => (int) $u->id, 'tenant' => (int) $u->sub_institute_id, 'profile_id' => (int) $u->user_profile_id,
        'token' => $token->plainTextToken, 'user_name' => $u->user_name, 'first_name' => $u->first_name, 'role_key' => $ROLE[$key],
    ];
}

@mkdir(dirname($sessionFile), 0777, true);
file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
echo 'tokens for ' . count($session) . " synthetic demo people, valid three hours; session file written (not printed).\n";
