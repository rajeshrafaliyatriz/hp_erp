<?php
/*
 * LOCAL CLONE ONLY (refuses anything else): gives the owner's Employee test login (user 63, tenant 6) two reviews that are at the SELF-REVIEW stage, so the real "Write your self-review"
 * sheet of My performance can be looked at in a browser (the clone's only review of user 63 is already at the manager's stage).
 *
 *   php seed_self_review.php            creates, idempotently: cycle E2E-SELF-10 (10 points) with an empty review; cycle E2E-SELF-3 (3 points) with a review whose saved rating is 2.4
 *                                       (a rating HR keyed that is not a whole point) and some comments
 *   php seed_self_review.php --undo     removes exactly those cycles and reviews, and every row of any table that points at those reviews
 *   php seed_self_review.php --show     prints what is there now (the two reviews, and whether anything points at them)
 *   php seed_self_review.php --stage <review-id> <stage>   moves ONE of the two seeded reviews to a stage (self_review, manager_review ...): what the manager's move would do, for a browser run of the 403
 *
 * The rows are tagged by the cycle code (E2E-SELF-*): nothing else is ever touched. Prints no password, no address.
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

$tenant = 6;
$person = 63;
$codes = ['E2E-SELF-10', 'E2E-SELF-3'];

$cycleIds = fn () => DB::table('s_performance_cycles')->where('sub_institute_id', $tenant)->whereIn('code', $codes)->pluck('id')->all();
$reviewIds = fn () => DB::table('s_performance_reviews')->where('sub_institute_id', $tenant)->whereIn('cycle_id', $cycleIds() ?: [0])->pluck('id')->all();

/** Every table with a review_id column, and how many rows of it point at these reviews. */
$pointers = function (array $ids) {
    $found = [];
    if ($ids === []) {
        return $found;
    }
    $tables = DB::select("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'review_id'");
    foreach ($tables as $t) {
        $n = DB::table($t->TABLE_NAME)->whereIn('review_id', $ids)->count();
        if ($n > 0) {
            $found[$t->TABLE_NAME] = $n;
        }
    }

    return $found;
};

$mode = $argv[1] ?? '';

if ($mode === '--show') {
    foreach (DB::table('s_performance_cycles')->whereIn('id', $cycleIds() ?: [0])->get() as $c) {
        echo "cycle {$c->id} {$c->code} scale {$c->rating_scale_max} status {$c->status}\n";
    }
    foreach (DB::table('s_performance_reviews')->whereIn('id', $reviewIds() ?: [0])->get() as $r) {
        echo "review {$r->id} cycle {$r->cycle_id} stage {$r->stage} self_rating " . var_export($r->self_rating, true) . ' comments ' . strlen((string) $r->self_comments) . " chars, draft {$r->is_draft}\n";
    }
    echo 'rows pointing at them: ' . json_encode($pointers($reviewIds())) . "\n";
    exit(0);
}

if ($mode === '--stage') {
    $id = (int) ($argv[2] ?? 0);
    $stage = (string) ($argv[3] ?? '');
    if (!in_array($id, $reviewIds(), true) || !in_array($stage, ['self_review', 'manager_review', 'calibration', 'final_review', 'completed'], true)) {
        fwrite(STDERR, "REFUSED: not one of the two seeded reviews, or not a stage
");
        exit(2);
    }
    DB::table('s_performance_reviews')->where('id', $id)->update(['stage' => $stage, 'updated_at' => now()]);
    echo "review $id is now at stage $stage
";
    exit(0);
}

if ($mode === '--undo') {
    $ids = $reviewIds();
    DB::transaction(function () use ($ids, $pointers, $cycleIds) {
        foreach (array_keys($pointers($ids)) as $table) {
            DB::table($table)->whereIn('review_id', $ids)->delete();
        }
        DB::table('s_performance_reviews')->whereIn('id', $ids ?: [0])->delete();
        DB::table('s_performance_cycles')->whereIn('id', $cycleIds() ?: [0])->delete();
    });
    echo 'undone: ' . count($ids) . " review(s) and their cycles removed\n";
    exit(0);
}

if ($cycleIds() !== []) {
    echo "already there (use --show, or --undo first)\n";
    exit(0);
}

$template = DB::table('s_performance_reviews')->where('sub_institute_id', $tenant)->where('user_id', $person)->orderBy('id')->first();
if (!$template) {
    fwrite(STDERR, "user $person has no review to copy the department and job role from\n");
    exit(3);
}

DB::transaction(function () use ($tenant, $person, $template) {
    $now = now();
    $make = function (string $code, string $name, int $points, ?float $rating, ?string $comments) use ($tenant, $person, $template, $now) {
        $cycle = DB::table('s_performance_cycles')->insertGetId([
            'sub_institute_id' => $tenant, 'name' => $name, 'code' => $code, 'cycle_type' => 'annual', 'status' => 'active', 'rating_scale_max' => $points,
            'period_start' => date('Y-m-d', strtotime('-60 days')), 'period_end' => date('Y-m-d', strtotime('+30 days')),
            'self_review_due' => date('Y-m-d', strtotime('+10 days')), 'launched_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return DB::table('s_performance_reviews')->insertGetId([
            'sub_institute_id' => $tenant, 'cycle_id' => $cycle, 'user_id' => $person, 'manager_id' => $template->manager_id,
            'department_id' => $template->department_id, 'jobrole' => $template->jobrole, 'jobrole_id' => $template->jobrole_id,
            'stage' => 'self_review', 'status' => $rating === null ? 'pending' : 'in_progress', 'self_rating' => $rating, 'self_comments' => $comments, 'is_draft' => 1,
            'due_date' => date('Y-m-d', strtotime('+10 days')), 'created_at' => $now, 'updated_at' => $now,
        ]);
    };
    $a = $make('E2E-SELF-10', 'E2E self-review check (10 points)', 10, null, null);
    $b = $make('E2E-SELF-3', 'E2E self-review check (3 points)', 3, 2.4, 'Written by HR from a paper form.');
    echo "created review $a (10 points, empty) and review $b (3 points, saved rating 2.4)\n";
});
