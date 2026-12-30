<?php
/**
 * S2 / E: WHO WOULD THE NEW GATE LOCK OUT ON THE DAY IT IS DEPLOYED? A READ-ONLY CENSUS of `tbluser.terminated_date` (and who has an exit case), per organisation.
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/e_leaving_date_census.php [--out=file.md] [--ids]
 *
 * The gate (EnsureCurrentEmployee) treats an ACTIVE person (status 1, not deleted) whose leaving date is a real date in the past as a leaver. That is right for somebody HR really let go and wrong
 * for a row where the date is stale (a re-hire, a typing slip, a legacy import). This lists, per organisation, every group of active people the gate would act on, so the numbers are read BEFORE
 * the gate is switched on. Only SELECT statements; the host is printed; the live host is only touched when the environment already points at it (it is refused unless --allow-live is given,
 * and --allow-live still only runs SELECTs in a READ ONLY session). Counts and ids only: no names, no e-mail addresses.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) {
        $opt[$m[1]] = $m[2] ?? true;
    }
}

$host = (string) config('database.connections.mysql.host');
$isLive = str_contains($host, '128.199.17.97');
if ($isLive && empty($opt['allow-live'])) {
    fwrite(STDERR, "REFUSED: this is the live host. Pass --allow-live to run the SELECT-only census there.\n");
    exit(2);
}
DB::statement('SET SESSION TRANSACTION READ ONLY');

$today = gmdate('Y-m-d');
$lines = [];
$say = function (string $t = '') use (&$lines) {
    $lines[] = $t;
    echo $t . "\n";
};

$say('# E: who would the new gate act on? (' . ($isLive ? 'LIVE, read-only' : 'dev') . ', ' . gmdate('Y-m-d H:i') . ' UTC)');
$say('');
$say('A leaver = status 1, not deleted, and a leaving date (`terminated_date`) that is a real date earlier than today (' . $today . ').');
$say('A zero date (`0000-00-00`) or an empty value is NO leaving date. "With an exit case" = the person has a live exit case in `talent_offboarding_cases`, not withdrawn.');
$say('');

$hasCase = (bool) DB::selectOne("SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'talent_offboarding_cases'")->c;

$rows = DB::select(
    "SELECT u.sub_institute_id AS org,
            COUNT(*) AS people,
            SUM(CASE WHEN u.terminated_date IS NULL THEN 1 ELSE 0 END) AS no_date,
            SUM(CASE WHEN u.terminated_date IS NOT NULL AND u.terminated_date < '1000-01-01' THEN 1 ELSE 0 END) AS zero_date,
            SUM(CASE WHEN u.terminated_date >= '1000-01-01' AND u.terminated_date >= ? THEN 1 ELSE 0 END) AS future_date,
            SUM(CASE WHEN u.terminated_date >= '1000-01-01' AND u.terminated_date < ? THEN 1 ELSE 0 END) AS past_date
       FROM tbluser u
      WHERE u.status = 1 AND u.deleted_at IS NULL
      GROUP BY u.sub_institute_id
      ORDER BY u.sub_institute_id",
    [$today, $today]
);

$say('| organisation | active people | no date | zero date | date in the future | **date in the past (the gate acts)** |');
$say('|---|---|---|---|---|---|');
$tot = ['people' => 0, 'no_date' => 0, 'zero_date' => 0, 'future_date' => 0, 'past_date' => 0];
foreach ($rows as $r) {
    $say(sprintf('| %s | %d | %d | %d | %d | %d |', $r->org, $r->people, $r->no_date, $r->zero_date, $r->future_date, $r->past_date));
    foreach ($tot as $k => $_) {
        $tot[$k] += (int) $r->$k;
    }
}
$say(sprintf('| **all** | %d | %d | %d | %d | %d |', $tot['people'], $tot['no_date'], $tot['zero_date'], $tot['future_date'], $tot['past_date']));
$say('');

if ($tot['past_date'] > 0) {
    $with = $hasCase
        ? DB::select(
            "SELECT u.sub_institute_id AS org, COUNT(*) AS n
               FROM tbluser u
              WHERE u.status = 1 AND u.deleted_at IS NULL AND u.terminated_date >= '1000-01-01' AND u.terminated_date < ?
                AND EXISTS (SELECT 1 FROM talent_offboarding_cases c WHERE c.employee_id = u.id AND c.sub_institute_id = u.sub_institute_id AND c.deleted_at IS NULL
                            AND (c.status IS NULL OR LOWER(c.status) NOT IN ('withdrawn','cancelled')))
              GROUP BY u.sub_institute_id ORDER BY u.sub_institute_id",
            [$today]
        )
        : [];
    $say('Of the people the gate would act on, those WITH a live exit case (the exit flow is in charge of them):');
    $say('');
    $say('| organisation | with an exit case |');
    $say('|---|---|');
    foreach ($with as $r) {
        $say(sprintf('| %s | %d |', $r->org, $r->n));
    }
    if ($with === []) {
        $say('| (none) | 0 |');
    }
    $say('');

    $age = DB::selectOne(
        "SELECT SUM(CASE WHEN DATEDIFF(?, terminated_date) <= 30 THEN 1 ELSE 0 END) AS d30,
                SUM(CASE WHEN DATEDIFF(?, terminated_date) > 30 AND DATEDIFF(?, terminated_date) <= 365 THEN 1 ELSE 0 END) AS y1,
                SUM(CASE WHEN DATEDIFF(?, terminated_date) > 365 THEN 1 ELSE 0 END) AS older
           FROM tbluser WHERE status = 1 AND deleted_at IS NULL AND terminated_date >= '1000-01-01' AND terminated_date < ?",
        [$today, $today, $today, $today, $today]
    );
    $say(sprintf('How long ago that date is: up to 30 days %d, 31 days to a year %d, more than a year %d. (With the default 30-day grace window, the older two groups would be treated as "login closed".)', $age->d30, $age->y1, $age->older));
    $say('');

    if (isset($opt['ids'])) {
        $ids = DB::select("SELECT id, sub_institute_id AS org, terminated_date, relieving_date FROM tbluser WHERE status = 1 AND deleted_at IS NULL AND terminated_date >= '1000-01-01' AND terminated_date < ? ORDER BY sub_institute_id, id LIMIT 200", [$today]);
        $say('First 200 (ids only):');
        $say('');
        $say('| user id | organisation | leaving date | relieving date |');
        $say('|---|---|---|---|');
        foreach ($ids as $r) {
            $say(sprintf('| %d | %s | %s | %s |', $r->id, $r->org, $r->terminated_date, $r->relieving_date ?? ''));
        }
        $say('');
    }
}

// the other direction: people with status 0 and no leaving date (switched off by hand, never through an exit)
$off = DB::select("SELECT sub_institute_id AS org, COUNT(*) AS n FROM tbluser WHERE status = 0 AND deleted_at IS NULL AND (group_home_user_id IS NULL OR group_home_user_id = 0) GROUP BY sub_institute_id ORDER BY sub_institute_id");
$say('Switched off by hand (status 0, not deleted, not a group delegate): the gate already refused these on most routes; it now refuses them on every route.');
$say('');
$say('| organisation | people |');
$say('|---|---|');
foreach ($off as $r) {
    $say(sprintf('| %s | %d |', $r->org, $r->n));
}
$say('');
$say('Read-only: ' . (DB::selectOne('SELECT @@session.tx_read_only AS ro')->ro ? 'yes (session is READ ONLY)' : 'NO'));

if (isset($opt['out'])) {
    file_put_contents((string) $opt['out'], implode("\n", $lines) . "\n");
    echo 'wrote ' . $opt['out'] . "\n";
}
