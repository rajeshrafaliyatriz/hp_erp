<?php
/*
 * READ-ONLY (S4, 30 Dec 2026): what the DRY RUN of `automations:switch-on-template competency.plan_overdue_follow_up --tenant=N` says for one organisation of the chosen host.
 * The host is guarded, and the database session is made READ ONLY before the command runs, so even a bug in the command could not write a row. The command is run WITHOUT --apply.
 *   python -I s4_run.py <dev|live> <absolute path>/s4_read6.php <tenant>
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$tenant = (int) ($argv[2] ?? 0);
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label]) || $tenant <= 0) { fwrite(STDERR, "usage: <dev|live> <tenant>\n"); exit(2); }
$cfg = config('database.connections.' . config('database.default'));
if (! str_contains((string) $cfg['host'], $expect[$label])) { fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n"); exit(2); }
DB::statement('SET SESSION TRANSACTION READ ONLY');
echo "label {$label}, host {$cfg['host']}, organisation {$tenant}; the session is READ ONLY\n";

// An active administrator of the organisation (ids only; the command needs one as the owner).
$admins = [];
foreach (DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->pluck('id') as $id) {
    if (RoleKey::forUserId((int) $id) === 'administrator') {
        $admins[] = (int) $id;
    }
}
echo 'active administrators of the organisation (ids): ' . ($admins === [] ? '(none)' : implode(', ', $admins)) . "\n";
if ($admins === []) { echo "no owner to name, so the dry run cannot be shown\n"; exit(0); }

echo "\n===== the dry run, owner " . $admins[0] . " =====\n";
$code = Artisan::call('automations:switch-on-template', ['template' => 'competency.plan_overdue_follow_up', '--tenant' => (string) $tenant, '--owner' => (string) $admins[0]]);
echo preg_replace('/\x1b\[[0-9;]*m/', '', Artisan::output());
echo "exit code {$code}\n";
echo "\n(done; read only)\n";
