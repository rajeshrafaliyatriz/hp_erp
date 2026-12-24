<?php
/*
 * STEP 1 of "does the new SQL run on the live MariaDB 10.1?" (23 Dec 2026): record the SELECT statements the Talent and Performance code of 23 Dec really sends.
 *
 *   source Docs/talent-management/_evidence/e2e/e2e_env.sh && php Docs/talent-management/_evidence/e2e/sql_capture_for_live_check.php <out.json>
 *
 * It runs against the LOCAL clone only (it refuses any other host) and calls the real controllers the way the tests do, as the clone's Employee (user 63) and Admin (user 28),
 * with the query log on. Only SELECT statements are kept, with their bindings, deduplicated. A token is minted for each of the two people for the run and deleted at the end.
 * STEP 2 (replay_on_live_readonly.php) replays the file on live inside a READ ONLY transaction.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: the default DB is not the local clone. source e2e_env.sh first.\n");
    exit(2);
}

$out = $argv[1] ?? '';
if ($out === '') {
    fwrite(STDERR, "usage: php sql_capture_for_live_check.php <out.json>\n");
    exit(2);
}

$tokenName = 'sqlcapture-2026-12-23';
$people = ['employee' => 63, 'admin' => 28];
$tokens = [];
foreach ($people as $label => $id) {
    $user = tbluserModel::findOrFail($id);
    $tokens[$label] = $user->createToken($tokenName)->plainTextToken;
}

$reviewId = (int) DB::table('s_performance_reviews')->where('user_id', 63)->whereNull('deleted_at')->value('id');
$promotionId = (int) DB::table('s_mobility_promotions')->where('sub_institute_id', 6)->value('id');

use App\Http\Controllers\Api\Dashboard\MeDashboardController;
use App\Http\Controllers\Api\Mobility\MobilityPromotionController;
use App\Http\Controllers\Api\Performance\PerformanceActivityController as Activity;
use App\Http\Controllers\Api\Performance\PerformanceAppraisalController as Appraisals;
use App\Http\Controllers\Api\Performance\PerformanceBonusController as Bonus;
use App\Http\Controllers\Api\Performance\PerformanceCompensationController as Pay;
use App\Http\Controllers\Api\Performance\PerformanceGoalController as Goals;
use App\Http\Controllers\Api\Performance\PerformanceOverviewController as Overview;
use App\Http\Controllers\Api\Performance\PerformanceReviewController as Reviews;
use App\Http\Controllers\Api\TalentDashboardController as TalentDashboard;

// [controller, method, caller, verb, params, route arguments]
$calls = [];
foreach (['employee', 'admin'] as $who) {
    $calls[] = [Reviews::class, 'index', $who, 'GET', ['per_page' => 50], []];
    $calls[] = [Reviews::class, 'index', $who, 'GET', ['rating_min' => 2, 'rating_max' => 5, 'per_page' => 50], []];
    $calls[] = [Reviews::class, 'index', $who, 'GET', ['sort_by' => 'overall_rating', 'sort_dir' => 'desc', 'per_page' => 50], []];
    $calls[] = [Reviews::class, 'board', $who, 'GET', ['rating_min' => 1], []];
    $calls[] = [Reviews::class, 'show', $who, 'GET', [], ['id' => $reviewId]];
    $calls[] = [Activity::class, 'index', $who, 'GET', ['tab' => 'audit', 'review_id' => $reviewId], []];
    $calls[] = [Activity::class, 'index', $who, 'GET', ['per_page' => 20], []];
    $calls[] = [Activity::class, 'filters', $who, 'GET', [], []];
    $calls[] = [Activity::class, 'notes', $who, 'GET', [], ['reviewId' => $reviewId]];
    $calls[] = [Activity::class, 'attachments', $who, 'GET', [], ['reviewId' => $reviewId]];
    $calls[] = [Appraisals::class, 'index', $who, 'GET', ['per_page' => 50], []];
    $calls[] = [Pay::class, 'index', $who, 'GET', ['per_page' => 50], []];
    $calls[] = [Bonus::class, 'index', $who, 'GET', ['per_page' => 50], []];
    $calls[] = [Goals::class, 'index', $who, 'GET', ['per_page' => 50], []];
    $calls[] = [Overview::class, 'index', $who, 'GET', [], []];
    $calls[] = [Overview::class, 'teamComparison', $who, 'GET', ['department_id' => (int) DB::table('tbluser')->where('id', 63)->value('department_id')], []];
    $calls[] = [MeDashboardController::class, 'growth', $who, 'GET', [], []];
}
if ($promotionId > 0) {
    foreach (['employee', 'admin'] as $who) {
        $calls[] = [MobilityPromotionController::class, 'readiness', $who, 'GET', [], ['id' => $promotionId]];
    }
}
$calls[] = [TalentDashboard::class, 'index', 'admin', 'GET', [], []];

$captured = [];
$errors = [];
foreach ($calls as [$controller, $method, $who, $verb, $params, $arguments]) {
    $request = Request::create('/api/x', $verb, $params);
    $request->headers->set('Accept', 'application/json');
    $request->headers->set('Authorization', 'Bearer ' . $tokens[$who]);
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

foreach ($people as $label => $id) {
    DB::table('personal_access_tokens')->where('tokenable_id', $id)->where('name', $tokenName)->delete();
}

file_put_contents($out, json_encode(array_values($captured), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo count($calls), ' calls, ', count($captured), " distinct SELECT statements written to $out\n";
echo count($errors), " call(s) raised:\n";
foreach ($errors as $line) {
    echo '  ', $line, "\n";
}
