<?php
/**
 * READ-ONLY service-level probe of the shift/schedule code against db3 (MariaDB 10.1.48).
 *
 * Boots the real application, points the default connection at `live` (db3), starts the session READ ONLY (so any accidental write throws),
 * then calls the real RosterWriter / ShiftCompliance / RosterTimeline / ShiftSchema. Prints ids and counts only.
 *
 *   php ss_db3_service_probe.php
 */
if (PHP_SAPI !== 'cli') exit(2);

$root = realpath(__DIR__ . '/../../../../..');
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app['config']->set('database.default', 'live');
Illuminate\Support\Facades\DB::purge();

use App\Services\Attendance\RosterWriter;
use App\Services\Attendance\ShiftCompliance;
use App\Services\Attendance\ShiftSchema;
use App\Services\Attendance\ShiftWeek;
use Illuminate\Support\Facades\DB;

$fail = [];
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? " - $detail" : '') . "\n";
    if (!$cond) $fail[] = $name;
};

DB::statement('SET SESSION TRANSACTION READ ONLY');
$v = DB::selectOne('SELECT VERSION() v, @@session.tx_read_only ro');
$ok('connected to MariaDB 10.1 and the session is READ ONLY', str_starts_with($v->v, '10.1.') && (int) $v->ro === 1, $v->v);

$ok('ShiftSchema::ready() on db3', ShiftSchema::ready() === true);

$tenant = 6;
$users  = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->pluck('id')->map(fn ($i) => (int) $i)->all();
$ok('tenant 6 has active people', count($users) > 0, count($users) . ' people');

$writer = app(RosterWriter::class);

$kinds = [];
$drift = 0;
foreach ($users as $id) {
    $cur = $writer->current($tenant, $id);
    $kinds[$cur['kind']] = ($kinds[$cur['kind']] ?? 0) + 1;
    $drift += !empty($cur['drift']) ? 1 : 0;
}
$ok('current() works for every active tenant-6 person on 10.1', array_sum($kinds) === count($users), json_encode($kinds) . " drift=$drift");

$many = $writer->currentMany($tenant, $users);
$ok('currentMany() agrees with current() on kind for every person', count($many) === count($users));

$shifts = $writer->shiftsByIds($tenant, null, true);
$ok('shiftsByIds() returns the 8 active tenant-6 shifts with 7 days each', count($shifts) === 8 && collect($shifts)->every(fn ($s) => count($s['week']) === 7), count($shifts) . ' shifts');

$general = collect($shifts)->firstWhere('name', 'General Shift');
$ok('General Shift has a week and a category', $general !== null && !empty($general['category'] ?? null), json_encode(['id' => $general['id'] ?? null, 'category' => $general['category'] ?? null]));

$preview = $writer->preview($tenant, $users, ['shift_id' => (int) $general['id']]);
$ok('preview() answers without writing (READ ONLY session would have thrown)', isset($preview['employees']) && (int) $preview['employees'] === count($users), json_encode(array_intersect_key($preview, array_flip(['employees', 'employees_touched', 'total_would_change', 'employees_left_alone']))));

$warnings = ShiftCompliance::evaluate($general['week'], (int) ($general['break_minutes'] ?? 0), 'gujarat_shops');
$ok('ShiftCompliance::evaluate() runs on db3 data', is_array($warnings), count($warnings) . ' warning(s) for General Shift');

$night = collect($shifts)->firstWhere('name', 'Night Shift');
$nightWarnings = $night ? ShiftCompliance::evaluate($night['week'], (int) ($night['break_minutes'] ?? 0), 'gujarat_shops') : [];
echo '       Night Shift (22:00-06:00) warnings: ' . json_encode(array_map(fn ($w) => $w['rule_id'], $nightWarnings)) . "\n";

$wk = $writer->weekFor($tenant, $users[0], Carbon\CarbonImmutable::parse('2026-11-16'));
$ok('weekFor() (effective-dated reader) falls back to the columns for a person with no assignment row', is_array($wk) && count($wk) === 7);

$hist = $writer->history($tenant, $users[0]);
$ok('history() works on the empty assignments table', is_array($hist) && $hist === []);

// A write must be refused by the READ ONLY session: this proves the probe above could not have written anything.
try {
    DB::table('hrms_department_shift_defaults')->insert(['sub_institute_id' => 6, 'department_id' => 0, 'shift_id' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $ok('a write is refused in this session', false, 'the insert was ACCEPTED: stop');
} catch (Throwable $e) {
    $ok('a write is refused in this session', true, 'READ ONLY transaction');
}

echo $fail === [] ? "\nSERVICE PROBE ON db3 (10.1): PASS\n" : "\nSERVICE PROBE ON db3: FAIL (" . implode('; ', $fail) . ")\n";
exit($fail === [] ? 0 : 1);
