<?php
/*
 * BE-T, the real-route check on the LOCAL CLONE ONLY (refuses any other database). Written 24 Dec 2026.
 *
 *   php bet_real_world.php seed      gives nine people of organisation 6 the profile of a line-management / HR-level role (the clone has none: everybody is an Employee), one review and one goal
 *                                    for everybody of organisation 6, and writes a ledger of every change (before-images, the highest id of every table the routes write)
 *   php bet_real_world.php oracle    works out, from the raw rows and with its OWN algorithm (a fixpoint over the whole organisation: NOT App\Support\Performance\PerformanceTeam), whom each caller
 *                                    reaches -> bet_oracle.json
 *   php bet_real_world.php tokens    mints a 3-hour token for every caller (never printed) -> session_bet_<id>.json
 *   php bet_real_world.php undo      restores the profiles, deletes the seeded rows and EVERY row the check wrote (every id above the recorded maximum of the tables below, in organisation 6),
 *                                    deletes the tokens and the session files, then verifies the clone is back to the ledger
 *   php bet_real_world.php show      prints the ledger and what is there now
 *
 * No password, no token is ever printed or written to a file that is committed (the session files live in the scratchpad and are deleted by `undo`).
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use App\Services\Auth\LoginContextBuilder;
use Illuminate\Support\Facades\DB;

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: default DB is not the local clone. source e2e_env.sh first.\n");
    exit(2);
}

$S = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad';
$LEDGER = "$S/bet_ledger_real.json";
$ORACLE = "$S/bet_oracle.json";
$TOKEN_NAME = 'bet-e2e-2026-12-24';
$TENANT = 6;
$CYCLE = 15;          // the clone's only cycle of organisation 6
$OTHER_ORG_REVIEW = 41; // a review of organisation 3 (the "another organisation" target)

// user id => [profile id, role the profile gives]  (profiles of organisation 6: 46 Reporting Manager, 47 Department Head, 48 HR Executive, 49 Executive, 50 Auditor)
$ASSIGN = [
    49 => [46, 'reporting_manager'],   // Kalpesh Sheth: reports 43, 42, 384; 42 -> 29, 61, 63; 29 -> 33, 34; 63 -> 35, 1318..1321; heads departments 131 and 2198
    63 => [46, 'reporting_manager'],   // Milan Baldaniya: reports 35, 1318..1321
    29 => [46, 'reporting_manager'],   // Vivek Gajera: reports 33, 34
    61 => [46, 'reporting_manager'],   // Harshit: nobody reports to him, heads nothing: a team of one (and the named manager of ONE review)
    43 => [47, 'department_head'],     // Abhi Raval: heads department 123 (only he is in it)
    42 => [47, 'department_head'],     // Rajesh Rafaliya: heads departments 117 (nearly everybody) and 125, and has a reporting line below him
    34 => [49, 'executive'],
    35 => [50, 'auditor'],
    33 => [48, 'hr_executive'],
];
$CALLERS = [28, 384, 49, 63, 29, 61, 43, 42, 34, 35, 33, 1318];   // + 28 / 384 administrators, 1318 an ordinary employee
$NAMED = [43 => 29, 1321 => 61];  // person => the manager named on that person's seeded review (HR named them)
$TABLES = ['s_performance_reviews', 's_performance_goals', 's_performance_notes', 's_performance_attachments', 's_performance_activity_log', 's_performance_compensation_revisions',
    's_performance_bonus_awards', 's_performance_appraisals', 's_performance_saved_views', 's_performance_calibration_sessions', 's_performance_cycles', 'g2g_event', 'g2g_event_delivery', 'g2g_audit_log', 'g2g_audit_change', 'g2g_audit_seal'];

$mode = $argv[1] ?? 'show';
$maxId = fn (string $t) => (int) DB::table($t)->max('id');
$hasId = fn (string $t) => \Illuminate\Support\Facades\Schema::hasTable($t) && \Illuminate\Support\Facades\Schema::hasColumn($t, 'id');
$ledger = is_file($LEDGER) ? json_decode(file_get_contents($LEDGER), true) : null;

if ($mode === 'seed') {
    if ($ledger !== null) {
        fwrite(STDERR, "A ledger already exists ($LEDGER): run `undo` first.\n");
        exit(3);
    }
    $ledger = ['profiles' => [], 'maxIds' => [], 'seededReviews' => [], 'seededGoals' => []];
    foreach ($TABLES as $t) {
        if ($hasId($t)) {
            $ledger['maxIds'][$t] = $maxId($t);
        }
    }
    foreach ($ASSIGN as $uid => [$profile]) {
        $row = DB::table('tbluser')->where('id', $uid)->where('sub_institute_id', $TENANT)->first(['user_profile_id']);
        if ($row === null) {
            fwrite(STDERR, "user $uid is not in organisation $TENANT\n");
            exit(4);
        }
        $ledger['profiles'][$uid] = $row->user_profile_id;
    }
    file_put_contents($LEDGER, json_encode($ledger, JSON_PRETTY_PRINT));   // ledger FIRST: if anything below fails, `undo` can still restore

    foreach ($ASSIGN as $uid => [$profile]) {
        DB::table('tbluser')->where('id', $uid)->update(['user_profile_id' => $profile]);
    }
    $now = now();
    $users = DB::table('tbluser')->where('sub_institute_id', $TENANT)->whereNull('deleted_at')->orderBy('id')->get(['id', 'department_id']);
    foreach ($users as $u) {
        if ((int) $u->id === 63) {
            continue;   // already has review 161 in this cycle
        }
        $ledger['seededReviews'][$u->id] = DB::table('s_performance_reviews')->insertGetId([
            'sub_institute_id' => $TENANT, 'cycle_id' => $CYCLE, 'user_id' => $u->id, 'manager_id' => $NAMED[$u->id] ?? null, 'department_id' => $u->department_id ?: null,
            'jobrole' => 'E2E', 'stage' => 'manager_review', 'status' => 'pending', 'is_draft' => 0, 'created_by' => 28, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $ledger['seededReviews'][63] = 161;
    foreach ($users as $u) {
        $ledger['seededGoals'][$u->id] = DB::table('s_performance_goals')->insertGetId([
            'sub_institute_id' => $TENANT, 'cycle_id' => $CYCLE, 'user_id' => $u->id, 'title' => 'E2E goal of ' . $u->id, 'category' => 'kpi', 'weightage' => 10, 'progress' => 0,
            'status' => 'active', 'created_by' => 28, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    file_put_contents($LEDGER, json_encode($ledger, JSON_PRETTY_PRINT));
    echo 'seeded: ' . count($ASSIGN) . ' profiles, ' . (count($ledger['seededReviews']) - 1) . ' reviews, ' . count($ledger['seededGoals']) . " goals\n";
    exit(0);
}

if ($mode === 'oracle') {
    if ($ledger === null) {
        fwrite(STDERR, "seed first\n");
        exit(3);
    }
    // THE ORACLE: a fixpoint over the whole organisation held in memory. Different algorithm and different code from PerformanceTeam (which walks breadth-first, one query per level).
    $people = DB::table('tbluser')->where('sub_institute_id', $TENANT)->get(['id', 'reporting_manager_id', 'department_id', 'user_profile_id'])->all();
    $depts = DB::table('hrms_departments')->where('sub_institute_id', $TENANT)->get(['id', 'head_user_id', 'parent_id', 'deleted_at'])->all();
    $allIds = array_map(fn ($p) => (int) $p->id, $people);
    $teamOf = function (int $caller) use ($people, $depts) {
        $team = [$caller => true];
        $scope = [];
        do {
            $changed = false;
            foreach ($depts as $d) {
                if ($d->deleted_at !== null || isset($scope[$d->id])) {
                    continue;
                }
                if ((int) $d->head_user_id === $caller || ($d->parent_id !== null && isset($scope[(int) $d->parent_id]))) {
                    $scope[(int) $d->id] = true;
                    $changed = true;
                }
            }
            foreach ($people as $p) {
                $pid = (int) $p->id;
                if (isset($team[$pid])) {
                    continue;
                }
                if (($p->reporting_manager_id !== null && isset($team[(int) $p->reporting_manager_id])) || ($p->department_id !== null && isset($scope[(int) $p->department_id]))) {
                    $team[$pid] = true;
                    $changed = true;
                }
            }
        } while ($changed);
        $ids = array_keys($team);
        sort($ids);

        return $ids;
    };
    $profileRole = [46 => 'reporting_manager', 47 => 'department_head', 48 => 'hr_executive', 49 => 'executive', 50 => 'auditor', 16 => 'administrator', 17 => 'employee', 18 => 'hr_manager'];
    $out = ['orgUsers' => $allIds, 'callers' => [], 'reviewOfUser' => $ledger['seededReviews'], 'goalOfUser' => $ledger['seededGoals'], 'named' => $NAMED, 'otherOrgReview' => $OTHER_ORG_REVIEW,
        'reviewNamed' => [], 'maxIds' => $ledger['maxIds']];
    foreach ($NAMED as $person => $manager) {
        $out['reviewNamed'][$manager][] = $ledger['seededReviews'][$person];
    }
    foreach ($CALLERS as $c) {
        $profile = (int) DB::table('tbluser')->where('id', $c)->value('user_profile_id');
        $role = $profileRole[$profile] ?? 'other';
        $isHr = in_array($role, ['administrator', 'hr_manager', 'hr_executive', 'executive', 'auditor'], true);
        $isLine = in_array($role, ['reporting_manager', 'department_head'], true);
        $out['callers'][$c] = ['role' => $role, 'reach' => $isHr ? 'all' : ($isLine ? $teamOf($c) : [$c])];
    }
    file_put_contents($ORACLE, json_encode($out, JSON_PRETTY_PRINT));
    foreach ($out['callers'] as $c => $info) {
        echo str_pad((string) $c, 5) . str_pad($info['role'], 18) . (is_array($info['reach']) ? count($info['reach']) . ' people: ' . implode(',', $info['reach']) : 'everybody of the organisation') . "\n";
    }
    exit(0);
}

if ($mode === 'tokens') {
    foreach ($CALLERS as $id) {
        $user = tbluserModel::find($id);
        if (!$user || (int) $user->sub_institute_id !== $TENANT) {
            echo "$id: not in organisation $TENANT\n";
            continue;
        }
        $store = new Illuminate\Session\Store('bet-e2e', new Illuminate\Session\ArraySessionHandler(10));
        $ctx = (new LoginContextBuilder())->forUser($user, $store);
        if ($ctx->termExpired) {
            echo "$id: academic term expired - sign-in would be refused\n";
            continue;
        }
        $token = $user->createToken($TOKEN_NAME, ['*'], now()->addHours(3));
        $sd = $ctx->sessionData;
        $sd['token'] = $token->plainTextToken;
        file_put_contents("$S/session_bet_$id.json", json_encode(['userData' => $sd], JSON_UNESCAPED_SLASHES));
        echo "$id: ok profile=" . ($sd['user_profile_name'] ?? '?') . ' role_key=' . var_export($sd['role_key'] ?? null, true) . "\n";
    }
    exit(0);
}

if ($mode === 'undo' || $mode === 'show') {
    if ($ledger === null) {
        echo "no ledger: nothing to " . $mode . "\n";
        if ($mode === 'undo') {
            // still remove tokens and session files if any
            DB::table('personal_access_tokens')->where('name', $TOKEN_NAME)->delete();
            foreach (glob("$S/session_bet_*.json") ?: [] as $f) {
                @unlink($f);
            }
        }
        exit(0);
    }
    if ($mode === 'show') {
        echo json_encode(['profiles' => $ledger['profiles'], 'seededReviews' => count($ledger['seededReviews']), 'seededGoals' => count($ledger['seededGoals'])]) . "\n";
        foreach ($ledger['maxIds'] as $t => $max) {
            echo str_pad($t, 40) . 'baseline max id ' . str_pad((string) $max, 8) . ' now ' . $maxId($t) . "\n";
        }
        exit(0);
    }
    foreach ($ledger['profiles'] as $uid => $profile) {
        DB::table('tbluser')->where('id', $uid)->update(['user_profile_id' => $profile]);
    }
    foreach ($ledger['maxIds'] as $t => $max) {
        $q = DB::table($t)->where('id', '>', $max);
        if (\Illuminate\Support\Facades\Schema::hasColumn($t, 'sub_institute_id')) {
            $q->where('sub_institute_id', $TENANT);
        }
        $n = $q->delete();
        if ($n > 0) {
            echo "deleted $n row(s) of $t\n";
        }
    }
    DB::table('personal_access_tokens')->where('name', $TOKEN_NAME)->delete();
    foreach (glob("$S/session_bet_*.json") ?: [] as $f) {
        @unlink($f);
    }
    // verify
    $bad = [];
    foreach ($ledger['profiles'] as $uid => $profile) {
        if ((string) DB::table('tbluser')->where('id', $uid)->value('user_profile_id') !== (string) $profile) {
            $bad[] = "profile of $uid";
        }
    }
    foreach ($ledger['maxIds'] as $t => $max) {
        if ($maxId($t) > $max) {
            $bad[] = "$t has ids above $max";
        }
    }
    if ((int) DB::table('personal_access_tokens')->where('name', $TOKEN_NAME)->count() !== 0) {
        $bad[] = 'tokens left';
    }
    if ($bad === []) {
        @unlink($LEDGER);
        @unlink($ORACLE);
        echo "undo verified: profiles restored, every table back at its recorded maximum id, no token left; ledger removed\n";
        exit(0);
    }
    echo 'UNDO INCOMPLETE: ' . implode('; ', $bad) . "\n";
    exit(5);
}

echo "unknown mode\n";
exit(1);
