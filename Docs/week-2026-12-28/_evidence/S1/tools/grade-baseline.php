<?php
/**
 * S1 / D1: THE PROBATION AND NOTICE ANSWER OF EVERY PERSON of one organisation, as the REAL engine gives it (ProbationNoticePolicy::forPerson through the Master Setup resolver, which reads each
 * person's grade through DbSubjectFacts), written as a CSV of ids and numbers: the "before" of a grade being given to one person, to be compared with the same file after.
 *
 *   python -I docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools/w4db.py dev -- php Docs/week-2026-12-28/_evidence/S1/tools/grade-baseline.php <org> [<day>] [--out=<file.csv>]
 *
 * READ-ONLY BY CONSTRUCTION: the session is put in read-only mode before anything is asked, the live host is refused, only SELECTs are issued. A person is a number: no name, e-mail or any
 * other personal detail is written. `level_text` is the text on the person's grade row (a grade word such as G2, or something an import left behind).
 */
$root = dirname(__DIR__, 5);
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
// the HTTP kernel, not the console one: it does not load every artisan command, so another session's unfinished command cannot stop this tool
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Services\People\DesignationGrades;
use App\Services\People\EmployeeGrade;
use App\Services\People\ProbationNoticePolicy;
use Illuminate\Support\Facades\DB;

$host = (string) config('database.connections.mysql.host');
if (! str_contains($host, '202.47.117.220')) {
    fwrite(STDERR, "REFUSED: this tool reads the development database only (the host is not the development host).\n");
    exit(2);
}
DB::statement('SET SESSION TRANSACTION READ ONLY');

$org = (int) ($argv[1] ?? 0);
$day = (isset($argv[2]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $argv[2]) === 1) ? $argv[2] : date('Y-m-d');
$out = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--out=')) {
        $out = substr($a, 6);
    }
}
if ($org <= 0) {
    fwrite(STDERR, "usage: php grade-baseline.php <organisation id> [<day>] [--out=file.csv]\n");
    exit(2);
}

$steps = app(DesignationGrades::class)->steps($org);
$people = DB::table('tbluser')->where('sub_institute_id', $org)->whereNull('deleted_at')->orderBy('id')->get(['id', 'status']);
$grader = app(EmployeeGrade::class);

$lines = ['user_id,status,probation_months,notice_days,source,grade_code,level_text'];
$bySource = [];
$holding = 0;
foreach ($people as $p) {
    $answer = (new ProbationNoticePolicy())->forPerson($org, (int) $p->id, $day);
    $grade = $grader->current($org, (int) $p->id);
    $bySource[$answer['source']] = ($bySource[$answer['source']] ?? 0) + 1;
    $holding += $grade['code'] !== null ? 1 : 0;
    $lines[] = implode(',', [
        (int) $p->id, (int) $p->status, $answer['probation_months'] ?? '', $answer['notice_days'], $answer['source'],
        $grade['code'] ?? '', '"' . str_replace('"', '""', (string) ($grade['text'] ?? '')) . '"',
    ]);
}

$csv = implode("\n", $lines) . "\n";
if ($out !== null) {
    file_put_contents($out, $csv);
}
echo "organisation $org on $day: " . count($people) . " people; grade ladder: " . count($steps) . " step(s); answers by source: " . json_encode($bySource) . "\n";
echo "people holding a grade the ladder knows: $holding\n";
echo 'sha256 of the CSV: ' . hash('sha256', $csv) . "\n";
if ($out === null) {
    echo $csv;
}
