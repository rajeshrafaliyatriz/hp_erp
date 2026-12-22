<?php
/**
 * Capability scale and scoring: what the READERS answer for a sentinel organisation after its scale was saved through the screen (22 Dec 2026). Dev only; reads only.
 *
 *   php ms_capability_check.php <tenant> <expected bands "5:85,4:70,3:55,2:35"> <expected min questions> [expected source: organisation (default) | default]
 *
 * It asks the real classes the real database: `CapabilityScale` (bands, minimum), `AssessmentScoringService::ratingFor` with the tenant (what a proposal uses), `publishedBands`
 * (what the Assessment screens are given) and `EvidenceRules::scoreBand` with the scale (what an automatic course level uses), for percents on both sides of every start. The expected
 * answers are worked out here from the numbers on the command line, not from the engine. Prints PASS / FAIL lines and exits 1 on any FAIL.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Competency\AssessmentScoringService;
use App\Services\Competency\CapabilityScale;
use App\Services\Competency\EvidenceRules;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) { fwrite(STDERR, "REFUSED\n"); exit(2); }
$tenant = (int) ($argv[1] ?? 0);
if ($tenant < 99000) { fwrite(STDERR, "not a sentinel tenant\n"); exit(2); }
$want = [];
foreach (explode(',', (string) ($argv[2] ?? '')) as $pair) {
    [$level, $from] = array_map('floatval', explode(':', $pair));
    $want[(int) $level] = $from;
}
$wantMin = (int) ($argv[3] ?? 2);
$wantSource = (string) ($argv[4] ?? 'organisation');
$fail = 0;
$check = function (string $name, $got, $expected) use (&$fail): void {
    $ok = $got == $expected;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '  got ' . json_encode($got) . '  want ' . json_encode($expected)) . "\n";
    $fail += $ok ? 0 : 1;
};

$scale = new CapabilityScale();
$for = $scale->for($tenant);
$check('the reader finds the bands (source ' . $wantSource . ')', [array_map('floatval', $for['bands']), $for['source']], [$want, $wantSource]);
$check('the reader finds the saved minimum of scored questions', $for['min_questions'], $wantMin);

// independent expectation: the highest level whose start the percent reaches, else level 1
$expect = function (float $percent) use ($want): int {
    krsort($want);
    foreach ($want as $level => $from) {
        if ($percent >= $from) { return (int) $level; }
    }
    return 1;
};
$service = app(AssessmentScoringService::class);
$probes = [];
foreach ($want as $from) {
    $probes[] = $from;
    $probes[] = $from - 0.5;
}
$probes = array_merge($probes, [100.0, 0.0]);
sort($probes);
foreach (array_unique($probes) as $p) {
    $p = (float) $p;
    $check("ratingFor($p) with the tenant (proposals)", $service->ratingFor($p, $tenant), $expect($p));
    $check("EvidenceRules::scoreBand($p) with the scale (automatic course level)", EvidenceRules::scoreBand($p, $for['bands']), $expect($p));
}
$published = $service->publishedBands($tenant);
$check('the bands a screen is given carry the organisation\'s starts', array_map(fn ($b) => (float) $b['min'], array_filter($published, fn ($_, $level) => $level >= 2, ARRAY_FILTER_USE_BOTH)), $want);
$check('an organisation with nothing saved still gets today\'s 90 / 75 / 60 / 40 and 2 questions (control: the default scale)', [CapabilityScale::defaults()['bands'], CapabilityScale::defaults()['min_questions']], [[5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 2]);
echo $fail === 0 ? "ALL PASS\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
