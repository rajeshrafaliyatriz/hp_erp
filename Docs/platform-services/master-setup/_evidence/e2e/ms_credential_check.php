<?php
/**
 * Credential reminders: what the REAL expiry sweep and the compliance reader do for a sentinel organisation after its reminder days were saved through the screen (22 Dec 2026).
 * Dev database, sentinel tenants only. It inserts three credentials of a sentinel person that lapse in 100, 50 and 10 days, asks the real command for a DRY RUN (the command's own
 * --dry-run writes nothing and sends nothing), asks the real compliance reader, then removes exactly the three rows it made.
 *
 *   php ms_credential_check.php <tenant> <person user id> <expected expiring days> <expected reminders e.g. 60,14> [control tenant]
 *
 * The expected answers are worked out here from the numbers on the command line (the tightest reminder day a credential has already crossed; "expiring soon" when it lapses inside
 * the expiring days), not from the engine. With a control tenant (an organisation that saved nothing) the same three credentials are checked against 90 / 60 / 30 and 90 days.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Competency\CertificationCompliance;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) { fwrite(STDERR, "REFUSED\n"); exit(2); }
$tenant = (int) ($argv[1] ?? 0);
$person = (int) ($argv[2] ?? 0);
$wantExpiring = (int) ($argv[3] ?? 90);
$wantReminders = array_map('intval', explode(',', (string) ($argv[4] ?? '90,60,30')));
$control = isset($argv[5]) ? (int) $argv[5] : null;
if ($tenant < 99000 || ($control !== null && $control < 99000)) { fwrite(STDERR, "not a sentinel tenant\n"); exit(2); }
$fail = 0;
$check = function (string $name, $got, $expected) use (&$fail): void {
    $ok = $got == $expected;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '  got ' . json_encode($got) . '  want ' . json_encode($expected)) . "\n";
    $fail += $ok ? 0 : 1;
};

$run = function (int $t, int $expiring, array $reminders, string $label) use ($person, $check): void {
    $cols = array_flip(array_column(DB::select('SHOW COLUMNS FROM s_competency_certifications'), 'Field'));
    $ids = [];
    foreach ([100, 50, 10] as $days) {
        $row = ['sub_institute_id' => $t, 'name' => 'MS credential proof ' . $days . 'd (delete me)', 'user_id' => $person, 'status' => 'valid', 'expiry_date' => now()->addDays($days)->toDateString()];
        foreach (['created_at', 'updated_at'] as $c) { if (isset($cols[$c])) { $row[$c] = now(); } }
        $ids[$days] = DB::table('s_competency_certifications')->insertGetId($row);
    }
    try {
        Artisan::call('certifications:scan-expiry', ['--dry-run' => true, '--tenant' => (string) $t, '--no-expired' => true]);
        $out = Artisan::output();
        foreach ([100, 50, 10] as $days) {
            // the tightest reminder day this credential has already crossed, worked out here
            $crossed = array_values(array_filter($reminders, fn ($w) => $days <= $w));
            $expect = $crossed === [] ? null : min($crossed);
            $line = null;
            foreach (explode("\n", $out) as $l) {
                if (preg_match('/cert #' . $ids[$days] . '\s+T-(\d+)/', $l, $m)) { $line = (int) $m[1]; }
            }
            $check("$label: a credential with $days days left: the dry run would remind at " . ($expect ?? 'nothing'), $line, $expect);
            $row = DB::table('s_competency_certifications')->where('id', $ids[$days])->first();
            $state = CertificationCompliance::state($row, $t)['key'];
            $check("$label: ... and it reads as " . ($days <= $expiring ? 'expiring' : 'compliant'), $state, $days <= $expiring ? 'expiring' : 'compliant');
        }
    } finally {
        DB::table('s_competency_certifications')->whereIn('id', array_values($ids))->where('sub_institute_id', $t)->delete();
    }
};

$run($tenant, $wantExpiring, $wantReminders, 'saved scale');
if ($control !== null) {
    $run($control, 90, [90, 60, 30], 'control (nothing saved)');
}
echo $fail === 0 ? "ALL PASS\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
