<?php

use App\Http\Controllers\user\tblmenumasterG2gController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Organization sidebar: proves that the replay the migration and sidebar_plan.php use equals what the REAL controller serves.
 *
 * For every role that holds a right, in every organisation of the data (its own stamps, the organisations named by restricted rows, and none), it calls
 * App\Http\Controllers\user\tblmenumasterG2gController::displaySidebarMenu (the call the shell makes, with the token step stood in for) and compares the whole tree it answers with the
 * replay built from the rows in the database (the migration's served()). It only reads: the controller's method is a series of selects.
 *
 *   php served_oracle.php
 *
 * It boots the application, so the connection is the application's own: give it in the environment of the command (APP_ENV, APP_KEY, DB_CONNECTION, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME,
 * DB_PASSWORD, CACHE_STORE=array, SESSION_DRIVER=array), as for php artisan. Only a local database is accepted unless OM_ALLOW_REMOTE=1.
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$host = (string) config('database.connections.'.config('database.default').'.host');
if (! in_array($host, ['127.0.0.1', 'localhost'], true) && getenv('OM_ALLOW_REMOTE') !== '1') {
    fwrite(STDERR, "Refusing to connect to '$host': only a local database is allowed unless OM_ALLOW_REMOTE=1 is set on purpose.\n");
    exit(2);
}

$migration = require $root.'/database/migrations/2027_01_27_110000_reorder_organisation_sidebar_rows.php';

$db = DB::connection();
echo 'database='.$db->getDatabaseName().' server='.$db->selectOne('SELECT VERSION() v')->v."\n";

$menu = $db->table('tblmenumaster_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
$rights = $db->table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

$set = ['' => true];
foreach ($rights as $right) {
    $stamp = (string) ($right['sub_institute_id'] ?? '');
    if ($stamp !== '') {
        $set[$stamp] = true;
    }
}
foreach ($menu as $row) {
    foreach (array_filter(explode(',', (string) ($row['sub_institute_id'] ?? ''))) as $id) {
        $set[trim($id)] = true;
    }
}
$organisations = array_map('strval', array_keys($set));

$profiles = array_values(array_unique(array_map(fn ($r) => (int) $r['profile_id'], $rights)));
sort($profiles);
$profiles[] = 99999;   // a role that holds nothing

$normalise = function ($value) use (&$normalise) {
    if (is_array($value)) {
        return array_map($normalise, $value);
    }

    return $value === null ? null : (string) $value;
};

$same = 0;
$different = [];
$served = 0;
foreach ($profiles as $profile) {
    foreach ($organisations as $organisation) {
        $controller = new class($profile, $organisation) extends tblmenumasterG2gController
        {
            public function __construct(private int $profileId, private string $organisation) {}

            protected function resolveApiIdentity(Request $request)
            {
                return ['user' => (object) ['user_profile_id' => $this->profileId], 'user_id' => 1, 'sub_institute_id' => $this->organisation];
            }
        };
        $real = json_decode($controller->displaySidebarMenu(new Request)->getContent(), true)['data'];
        $mine = $migration->served($menu, array_values(array_filter($rights, fn ($r) => (int) $r['profile_id'] === $profile)), $organisation);

        if ($normalise($real) === $normalise($mine)) {
            $same++;
            $served += count($migration->moduleLinks($real)) > 0 ? 1 : 0;
        } else {
            $different[] = "role $profile, organisation '".$organisation."'";
        }
    }
}

echo 'role and organisation pairs compared: '.($same + count($different)).' | identical: '.$same.' | different: '.count($different).' | pairs that are served the Organization module: '.$served."\n";
foreach ($different as $line) {
    echo "  DIFFERENT: $line\n";
}
echo $different === [] ? "ORACLE PASS: the replay equals the real controller for every pair\n" : "ORACLE FAIL\n";
exit($different === [] ? 0 : 1);
