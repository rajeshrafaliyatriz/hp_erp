<?php
/*
 * Owner decision D5 (21 Dec 2026): the Employee profile must NOT hold the menu rights of Talent Dashboard (46), Recruitment (47), Onboarding (48), Offboarding (171) and Administration (178):
 * those screens are for people who run hiring, and the data calls behind them are admin/HR only (an Employee opened them and read "data could not be loaded").
 *
 *   php employee_talent_rights.php --profile=17                 DRY RUN: prints the rows that would go
 *   php employee_talent_rights.php --profile=17 --apply         writes a before-image to --image=<file> (default: next to this script), then deletes those rows in ONE transaction
 *   php employee_talent_rights.php --undo=<before-image.json>   puts the rows back exactly as they were
 *
 * Scoped by profile_id (a profile belongs to ONE organisation), never by sub_institute_id: that column is text / NULL / CSV in this table.
 * Run it against the database you mean: with e2e_env.sh it is the LOCAL clone; without it, .env decides (dev). Live (db3) needs the owner's go and the same dry run first.
 */
chdir(dirname(__DIR__, 4));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$args = [];
foreach (array_slice($argv, 1) as $a) { if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $args[$m[1]] = $m[2] ?? true; }
$conn = DB::connection();
echo 'database: ', config('database.connections.' . config('database.default') . '.host'), ':', config('database.connections.' . config('database.default') . '.port'), ' / ', $conn->getDatabaseName(), "\n";

if (isset($args['undo'])) {
    $rows = json_decode(file_get_contents($args['undo']), true);
    DB::transaction(function () use ($rows) { foreach ($rows as $r) { DB::table('tblgroupwise_rights_g2g')->insert($r); } });
    echo 'restored ', count($rows), " row(s)\n";
    exit(0);
}

$profile = (int) ($args['profile'] ?? 0);
if ($profile <= 0) { fwrite(STDERR, "--profile=<id> is required\n"); exit(2); }
$menus = [46, 47, 48, 171, 178];   // 46 = Talent Dashboard: its data is now HR-only (route gate), so the menu item must not stay on an Employee profile either
$name = DB::table('tbluserprofilemaster')->where('id', $profile)->first(['id', 'name', 'role_key', 'sub_institute_id']);
echo 'profile: ', json_encode($name), "\n";
if (!$name || $name->role_key !== 'employee') { fwrite(STDERR, "refusing: that profile is not an Employee profile\n"); exit(3); }

$rows = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->whereIn('menu_id', $menus)->get()->map(fn ($r) => (array) $r)->all();
echo count($rows), ' right row(s) would be removed: ', json_encode(array_map(fn ($r) => ['id' => $r['id'], 'menu_id' => $r['menu_id'], 'can_view' => $r['can_view']], $rows)), "\n";

if (!isset($args['apply'])) { echo "DRY RUN - nothing changed. Add --apply to remove them.\n"; exit(0); }
if (!$rows) { echo "nothing to do\n"; exit(0); }

$image = $args['image'] ?? (__DIR__ . '/employee_talent_rights.before-' . $profile . '.json');
file_put_contents($image, json_encode($rows, JSON_PRETTY_PRINT));
DB::transaction(function () use ($profile, $menus) { DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->whereIn('menu_id', $menus)->delete(); });
echo 'removed. before-image: ', $image, "\n", 'UNDO: php ', basename(__FILE__), ' --undo=', $image, "\n";
