<?php
/**
 * FRESH TOKENS for the sentinel people of the Field Settings passes (15 Dec 2026). Writes to the DEV database only (the app's own connection).
 *
 *   php Docs/platform-services/field-settings/_evidence/e2e/fs_e2e_tokens.php <session-file.json outside the repo>
 *
 * The seed (`fs_e2e_seed.php`) mints tokens that expire after three hours; a long session outlives them. This script mints new ones for the SAME sentinel people (user names
 * `fs_e2e_*` in the four sentinel organisations 99501-99504), after removing their old `fs-e2e` tokens, and rewrites the session file in the shape the browser library reads. It creates
 * no person, no organisation, no right and no field. The tokens are never printed. `fs_e2e_cleanup.php` removes every `fs-e2e` token with the people.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;

$sessionFile = $argv[1] ?? null;
if (! $sessionFile) {
    fwrite(STDERR, "usage: php fs_e2e_tokens.php <session-file.json outside the repo>\n");
    exit(2);
}
if (config('database.default') !== 'mysql') {
    fwrite(STDERR, "refusing to run: the default connection is " . config('database.default') . ", this script is for the dev connection only.\n");
    exit(2);
}

$sentinels = [99501, 99502, 99503, 99504];
$people = DB::table('tbluser')->whereIn('sub_institute_id', $sentinels)->where('user_name', 'like', 'fs\\_e2e\\_%')->get(['id', 'user_name', 'first_name', 'sub_institute_id', 'user_profile_id']);

if ($people->isEmpty()) {
    fwrite(STDERR, "no sentinel people found: seed first (fs_e2e_seed.php).\n");
    exit(3);
}

$session = [];

foreach ($people as $row) {
    DB::table('personal_access_tokens')->where('tokenable_id', $row->id)->where('name', 'fs-e2e')->delete();
    $token = tbluserModel::findOrFail($row->id)->createToken('fs-e2e');
    DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
    $key = substr((string) $row->user_name, strlen('fs_e2e_'));
    $session[$key] = ['user_id' => (int) $row->id, 'tenant' => (int) $row->sub_institute_id, 'profile_id' => (int) $row->user_profile_id, 'token' => $token->plainTextToken, 'user_name' => $row->user_name, 'first_name' => $row->first_name];
}

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
echo 'fresh tokens for ' . count($session) . " sentinel people, valid three hours; session file rewritten (not printed).\n";
