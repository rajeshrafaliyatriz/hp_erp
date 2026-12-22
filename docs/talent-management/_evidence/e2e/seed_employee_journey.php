<?php
/*
 * LOCAL CLONE ONLY (refuses anything else): gives the owner's Employee test login (user 63, tenant 6) an onboarding journey to look at, by copying the shape of the hire
 * that already has one. Idempotent: does nothing when user 63 already has a journey. `--undo` removes exactly what this script created (rows are tagged by journey_code OHB-E2E-EMP).
 */
chdir(dirname(__DIR__, 4));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: not the local clone\n");
    exit(2);
}

$undo = in_array('--undo', $argv, true);
$code = 'OHB-E2E-EMP';
$existing = DB::table('talent_onboarding_journeys')->where('journey_code', $code)->first();

if ($undo) {
    if ($existing) {
        foreach (['talent_onboarding_tasks', 'talent_onboarding_journey_stages', 'talent_onboarding_documents'] as $t) {
            DB::table($t)->where('journey_id', $existing->id)->delete();
        }
        DB::table('talent_onboarding_journeys')->where('id', $existing->id)->delete();
    }
    echo "undone\n";
    exit(0);
}

if ($existing) { echo "already there: journey {$existing->id}\n"; exit(0); }

$source = DB::table('talent_onboarding_journeys')->where('sub_institute_id', 6)->whereNotNull('employee_id')->where('employee_id', '!=', 63)->orderBy('id')->first();
if (!$source) { fwrite(STDERR, "no source journey in tenant 6\n"); exit(3); }

DB::transaction(function () use ($source, $code) {
    $row = (array) $source;
    unset($row['id']);
    $row['journey_code'] = $code;
    $row['employee_id'] = 63;
    $row['status'] = 'in-progress';
    $row['stage'] = 'orientation';
    $row['joining_date'] = date('Y-m-d', strtotime('-9 days'));
    $row['probation_start'] = $row['joining_date'];
    $row['probation_end'] = date('Y-m-d', strtotime('+80 days'));
    $row['created_at'] = $row['updated_at'] = now();
    $journeyId = DB::table('talent_onboarding_journeys')->insertGetId($row);

    foreach (DB::table('talent_onboarding_journey_stages')->where('journey_id', $source->id)->get() as $i => $s) {
        $r = (array) $s; unset($r['id']);
        $r['journey_id'] = $journeyId;
        $r['status'] = $i < 2 ? 'completed' : ($i === 2 ? 'in-progress' : 'pending');
        $r['completed_at'] = $i < 2 ? now() : null;
        DB::table('talent_onboarding_journey_stages')->insert($r);
    }

    $n = 0;
    foreach (DB::table('talent_onboarding_tasks')->where('journey_id', $source->id)->orderBy('id')->limit(8)->get() as $t) {
        $r = (array) $t; unset($r['id']);
        $r['journey_id'] = $journeyId;
        $n++;
        // 1-3 belong to the person (one of them overdue), the rest are HR's or a team's
        $r['owner_id'] = $n <= 3 ? 63 : null;
        $r['status'] = $n === 4 ? 'completed' : 'pending';
        $r['due_date'] = $n === 1 ? date('Y-m-d', strtotime('-2 days')) : date('Y-m-d', strtotime('+' . (2 + $n) . ' days'));
        DB::table('talent_onboarding_tasks')->insert($r);
    }

    foreach (DB::table('talent_onboarding_documents')->where('journey_id', $source->id)->limit(3)->get() as $d) {
        $r = (array) $d; unset($r['id']);
        $r['journey_id'] = $journeyId;
        DB::table('talent_onboarding_documents')->insert($r);
    }
    echo "created journey $journeyId for user 63\n";
});
