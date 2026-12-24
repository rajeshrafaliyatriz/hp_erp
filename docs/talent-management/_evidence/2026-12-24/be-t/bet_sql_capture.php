<?php
/*
 * BE-T, STEP 1 of "does the new SQL run on the live MariaDB 10.1?" (24 Dec 2026): record the SELECT statements the team rule really sends, for line managers of the local clone's world
 * (bet_real_world.php seed): the team class's walks and every list, board, filter, figure, feed and Mobility call that BE-T narrowed.
 *
 *   source docs/talent-management/_evidence/e2e/e2e_env.sh && php bet_sql_capture.php <out.json>
 *
 * LOCAL CLONE ONLY (refuses any other host). Uses the bearer tokens of the check's callers (session_bet_<id>.json); mints nothing. Only SELECT statements are kept, with their bindings, deduplicated.
 * STEP 2 is docs/talent-management/_evidence/e2e/replay_on_live_readonly.php <out.json> live (READ ONLY transaction, counts and error codes only).
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Api\Mobility\MobilityJobController as Jobs;
use App\Http\Controllers\Api\Mobility\MobilityOverviewController as MobOverview;
use App\Http\Controllers\Api\Mobility\MobilityPromotionController as Promotions;
use App\Http\Controllers\Api\Performance\PerformanceActivityController as Activity;
use App\Http\Controllers\Api\Performance\PerformanceCycleController as Cycles;
use App\Http\Controllers\Api\Performance\PerformanceGoalController as Goals;
use App\Http\Controllers\Api\Performance\PerformanceOverviewController as Overview;
use App\Http\Controllers\Api\Performance\PerformanceReviewController as Reviews;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: the default DB is not the local clone. source e2e_env.sh first.\n");
    exit(2);
}
$out = $argv[1] ?? '';
if ($out === '') {
    fwrite(STDERR, "usage: php bet_sql_capture.php <out.json>\n");
    exit(2);
}

$S = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad';
$oracle = json_decode(file_get_contents("$S/bet_oracle.json"), true);
$token = fn (int $id) => json_decode(file_get_contents("$S/session_bet_$id.json"), true)['userData']['token'];
$reviewOf = $oracle['reviewOfUser'];
$promotionId = (int) DB::table('s_mobility_promotions')->where('sub_institute_id', 6)->value('id');
$jobId = (int) (DB::table('s_mobility_jobs')->where('sub_institute_id', 6)->value('id') ?? 0);

// [controller, method, caller, verb, params, route arguments]
$calls = [];
foreach ([49, 42, 61, 43, 63, 28] as $who) {
    $calls[] = [Reviews::class, 'index', $who, 'GET', ['per_page' => 50], []];
    $calls[] = [Reviews::class, 'index', $who, 'GET', ['sort_by' => 'overall_rating', 'sort_dir' => 'desc', 'per_page' => 50], []];
    $calls[] = [Reviews::class, 'board', $who, 'GET', [], []];
    $calls[] = [Reviews::class, 'show', $who, 'GET', [], ['id' => (int) $reviewOf['43']]];
    $calls[] = [Reviews::class, 'show', $who, 'GET', [], ['id' => (int) $reviewOf['30']]];
    $calls[] = [Activity::class, 'index', $who, 'GET', ['tab' => 'feed', 'per_page' => 50], []];
    $calls[] = [Activity::class, 'index', $who, 'GET', ['tab' => 'audit', 'per_page' => 50], []];
    $calls[] = [Activity::class, 'filters', $who, 'GET', [], []];
    $calls[] = [Activity::class, 'notes', $who, 'GET', [], ['reviewId' => (int) $reviewOf['43']]];
    $calls[] = [Activity::class, 'attachments', $who, 'GET', [], ['reviewId' => (int) $reviewOf['43']]];
    $calls[] = [Goals::class, 'index', $who, 'GET', ['per_page' => 50], []];
    $calls[] = [Overview::class, 'index', $who, 'GET', [], []];
    $calls[] = [Overview::class, 'filters', $who, 'GET', [], []];
    $calls[] = [Overview::class, 'timeline', $who, 'GET', [], []];
    $calls[] = [Overview::class, 'teamComparison', $who, 'GET', ['department_id' => 117], []];
    $calls[] = [Cycles::class, 'index', $who, 'GET', [], []];
    $calls[] = [Cycles::class, 'show', $who, 'GET', [], ['id' => 15]];
    $calls[] = [MobOverview::class, 'filters', $who, 'GET', [], []];
    $calls[] = [Jobs::class, 'index', $who, 'GET', [], []];
    if ($jobId > 0) {
        $calls[] = [Jobs::class, 'show', $who, 'GET', [], ['id' => $jobId]];
    }
    if ($promotionId > 0) {
        $calls[] = [Promotions::class, 'readiness', $who, 'GET', [], ['id' => $promotionId]];
    }
}

$captured = [];
$errors = [];
foreach ($calls as [$controller, $method, $who, $verb, $params, $arguments]) {
    $request = Request::create('/api/x', $verb, $params);
    $request->headers->set('Accept', 'application/json');
    $request->headers->set('Authorization', 'Bearer ' . $token($who));
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        app()->call([app($controller), $method], ['request' => $request] + $arguments);
    } catch (Throwable $e) {
        $errors[] = class_basename($controller) . '::' . $method . ' as ' . $who . ': ' . get_class($e) . ' ' . substr($e->getMessage(), 0, 120);
    }
    foreach (DB::getQueryLog() as $entry) {
        $sql = trim($entry['query']);
        if (stripos($sql, 'select') !== 0) {
            continue;
        }
        $key = md5($sql . json_encode($entry['bindings']));
        $captured[$key] ??= ['from' => class_basename($controller) . '::' . $method . ' as ' . $who, 'sql' => $sql, 'bindings' => $entry['bindings']];
    }
    DB::disableQueryLog();
}

file_put_contents($out, json_encode(array_values($captured), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo count($calls), ' calls, ', count($captured), " distinct SELECT statements written to $out\n";
echo count($errors), " call(s) raised:\n";
foreach (array_slice($errors, 0, 12) as $line) {
    echo '  ', $line, "\n";
}
