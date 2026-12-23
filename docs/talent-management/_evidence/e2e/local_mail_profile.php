<?php
/*
 * LOCAL CLONE ONLY. Points tenant 6's mail profile at a loopback sink for a test of the real send path, and puts it back.
 *   php local_mail_profile.php show
 *   php local_mail_profile.php backup <file>      saves the original profile row (it holds an ENCRYPTED password: keep the file outside the repository)
 *   php local_mail_profile.php sink <port>        host 127.0.0.1, that port, a made-up sender and password (encrypted by the app like a real one)
 *   php local_mail_profile.php restore <file>     puts the saved row back exactly
 *   php local_mail_profile.php gate <open|close>  school_setup.outbound_email_enabled for organisation 6
 * Refuses to run unless the default database is the local clone (127.0.0.1:3307). Prints no password and no address of a person.
 * Why it exists: the clone is a copy of dev, so its organisation gate was OPEN and its profile was the company's real smtp.gmail.com (23 Dec 2026): a Send in a local test was a
 * real send attempt. The gate is closed again after every test; a test of the real path first moves the profile to the sink, THEN opens the gate.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: the default database is not the local clone. source e2e_env.sh first.\n");
    exit(2);
}

$tenant = 6;
$action = $argv[1] ?? '';
$row = fn () => DB::table('smtp_details')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('id')->get();

switch ($action) {
    case 'show':
        foreach ($row() as $r) {
            echo "profile {$r->id}: module {$r->module_key}, server {$r->server_address}:{$r->port}, sender " . (str_ends_with((string) $r->gmail, '@local.test') ? $r->gmail : '(a real address: hidden)') . "\n";
        }
        echo 'gate: ' . DB::table('school_setup')->where('id', $tenant)->value('outbound_email_enabled') . "\n";
        break;

    case 'backup':
        $file = $argv[2] ?? '';
        if ($file === '') {
            fwrite(STDERR, "usage: backup <file>\n");
            exit(2);
        }
        file_put_contents($file, json_encode($row(), JSON_PRETTY_PRINT));
        echo 'saved ' . count($row()) . " profile row(s) to $file\n";
        break;

    case 'sink':
        $port = (int) ($argv[2] ?? 0);
        if ($port < 1024 || $port > 65535) {
            fwrite(STDERR, "usage: sink <port 1024-65535>\n");
            exit(2);
        }
        $n = DB::table('smtp_details')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->update([
            'server_address' => '127.0.0.1', 'port' => (string) $port, 'gmail' => 'sink@local.test', 'from_name' => 'Local sink', 'password' => Crypt::encryptString('sink-is-not-a-secret'),
        ]);
        echo "$n profile row(s) now point at 127.0.0.1:$port\n";
        break;

    case 'restore':
        $saved = json_decode((string) @file_get_contents($argv[2] ?? ''), true);
        if (!is_array($saved) || $saved === []) {
            fwrite(STDERR, "nothing to restore from that file\n");
            exit(2);
        }
        foreach ($saved as $r) {
            DB::table('smtp_details')->where('id', $r['id'])->update(array_diff_key($r, ['id' => 1]));
        }
        echo 'restored ' . count($saved) . " profile row(s)\n";
        break;

    case 'gate':
        $state = $argv[2] ?? '';
        if (!in_array($state, ['open', 'close'], true)) {
            fwrite(STDERR, "usage: gate <open|close>\n");
            exit(2);
        }
        if ($state === 'open') {
            // the gate is opened ONLY when every profile of the organisation points at the loopback sink
            $bad = $row()->filter(fn ($r) => $r->server_address !== '127.0.0.1')->count();
            if ($bad > 0 || $row()->isEmpty()) {
                fwrite(STDERR, "REFUSED: a profile of the organisation does not point at 127.0.0.1 (or there is none). Move it to the sink first.\n");
                exit(3);
            }
        }
        DB::table('school_setup')->where('id', $tenant)->update(['outbound_email_enabled' => $state === 'open' ? 1 : 0]);
        echo "gate $state\n";
        break;

    default:
        fwrite(STDERR, "usage: show | backup <file> | sink <port> | restore <file> | gate <open|close>\n");
        exit(2);
}
