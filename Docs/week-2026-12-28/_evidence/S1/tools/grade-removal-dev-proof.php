<?php
/**
 * S1 / the grade system is removed: THE REAL ROUTES, ON THE REAL DEVELOPMENT DATA AND SCHEMA (real MariaDB with the grade columns gone, real middleware), ROLLED BACK.
 *
 * Every screen and cycle the grade used to touch is asked through its real route in-process, with the real token of a real person of one organisation (an administrator, a plain employee), and the
 * answer is checked: no 5xx, no grade key left in any answer, the removed area is gone from Master Setup, the old audit rows of the removed area still show, and a grade an OLD screen still sends
 * changes nothing and breaks nothing.
 *
 *   python -I docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools/w4db.py dev -- php <absolute path of this file> <organisation id>
 *
 * SAFE BY CONSTRUCTION: everything this writes (a job, a promotion and its completion, an appraisal, a posting, the tokens) happens inside ONE database transaction that is ROLLED BACK at the end, the
 * counts are compared before and after, the live host is refused, the child's mail driver is `array` and its queue is `sync` (w4db.py), no password or token is printed, a person is a number.
 */
$root = dirname(__DIR__, 5);
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

if (! str_contains((string) config('database.connections.mysql.host'), '202.47.117.220')) {
    fwrite(STDERR, "REFUSED: this tool runs against the development database only.\n");
    exit(2);
}
$org = (int) ($argv[1] ?? 6);

$fails = [];
$say = function (string $t): void {
    echo $t . "\n";
};
$check = function (string $label, bool $ok, string $detail = '') use (&$fails, $say): void {
    $say(($ok ? 'PASS  ' : 'FAIL  ') . $label . ($detail !== '' ? '  [' . $detail . ']' : ''));
    if (! $ok) {
        $fails[] = $label;
    }
};
$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$send = function (string $method, string $uri, string $token, array $body = []) use ($kernel): array {
    Auth::forgetGuards();
    $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    $request = $method === 'GET'
        ? Request::create($uri, 'GET', $body, [], [], $server)
        : Request::create($uri, $method, [], [], [], $server, json_encode($body));
    try {
        $response = $kernel->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?: []];
    } catch (Throwable $e) {
        return [-1, ['exception' => class_basename($e), 'message' => mb_substr($e->getMessage(), 0, 160)]];
    }
};
/** The keys of an answer (any depth) whose name carries the grade system's words. */
$gradeKeys = function (mixed $data) use (&$gradeKeys): array {
    $found = [];
    if (is_array($data)) {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/^(grade|grades|grade_code|grade_words|grade_text|grade_saved|grade_filter|grade_ladder|grade_id|grade_name|current_grade|proposed_grade|designation_id|designation_name)$/', $key)) {
                $found[] = $key;
            }
            $found = array_merge($found, $gradeKeys($value));
        }
    }

    return array_values(array_unique($found));
};

$say('# the grade system is gone: the real routes on dev data, rolled back (organisation ' . $org . ')');
foreach (['s_mobility_jobs' => 'grade', 's_mobility_promotions' => 'proposed_grade', 's_performance_appraisals' => 'current_grade', 'org_designation' => 'level', 'talent_job_postings' => 'grade_id'] as $table => $column) {
    $has = count(DB::select("SHOW COLUMNS FROM `$table` LIKE '$column'")) > 0;
    $check("the column $table.$column is gone on this host", ! $has);
}

$active = DB::table('tbluser')->where('sub_institute_id', $org)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
$admin = 0;
$plain = 0;
foreach ($active as $id) {
    $role = \App\Support\RoleKey::forUserId($id);
    if ($admin === 0 && $role === 'administrator') {
        $admin = $id;
    }
    if ($plain === 0 && $role === 'employee') {
        $plain = $id;
    }
}
$target = 0;
foreach ($active as $id) {
    if ($id !== $admin && $id !== $plain) {
        $target = $id;
        break;
    }
}
if ($admin === 0 || $plain === 0 || $target === 0) {
    $say('Not enough people in this organisation (an administrator, a plain employee and a third person).');
    exit(3);
}
$say("Actors: administrator $admin, plain employee $plain, the person the writes are about $target.");

$count = fn (string $table) => (int) DB::table($table)->count();
$before = ['org_designation' => $count('org_designation'), 's_mobility_jobs' => $count('s_mobility_jobs'), 's_mobility_promotions' => $count('s_mobility_promotions'),
    's_performance_appraisals' => $count('s_performance_appraisals'), 'talent_job_postings' => $count('talent_job_postings'), 'personal_access_tokens' => $count('personal_access_tokens'),
    'g2g_event' => $count('g2g_event'), 'tbluser' => $count('tbluser')];
$targetRow = (array) DB::table('tbluser')->where('id', $target)->first();
$designationsBefore = DB::table('org_designation')->where('user_id', $target)->orderBy('id')->get(['id', 'designation', 'deleted_at'])->map(fn ($r) => (array) $r)->all();

DB::beginTransaction();
try {
    $at = tbluserModel::find($admin)->createToken('s1-grade-removal-proof', ['*'])->plainTextToken;
    $et = tbluserModel::find($plain)->createToken('s1-grade-removal-proof', ['*'])->plainTextToken;

    // ── the Employee Directory ───────────────────────────────────────────────────────────────────────────────────────────────────────
    [$st, $list] = $send('GET', '/api/employees-management', $at);
    $check('Employee Directory list (administrator)', $st === 200 && ! empty($list['data']), "HTTP $st, " . count($list['data'] ?? []) . ' rows');
    $check('  no grade key anywhere in the list answer', $gradeKeys($list) === [], implode(',', $gradeKeys($list)));
    $ids = collect($list['data'] ?? [])->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
    foreach (['g1', '_none', 'nonsense'] as $word) {
        [$st, $filtered] = $send('GET', '/api/employees-management', $at, ['grade' => $word]);
        $same = collect($filtered['data'] ?? [])->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all() === $ids;
        $check("  an old screen's ?grade=$word keeps everybody and breaks nothing", $st === 200 && $same, "HTTP $st");
    }
    [$st, $ref] = $send('GET', '/api/employees-management/reference-data', $at);
    $check('Employee reference data', $st === 200 && $gradeKeys($ref) === [], "HTTP $st, grade keys: " . implode(',', $gradeKeys($ref)));
    [$st, $one] = $send('GET', '/api/employees-management/' . $target, $at);
    $check('One employee', $st === 200 && $gradeKeys($one) === [], "HTTP $st, grade keys: " . implode(',', $gradeKeys($one)));
    [$st, $terms] = $send('GET', '/api/employees-management/' . $target . '/hire-terms', $at);
    $check('Hired on (hire terms)', $st === 200 && $gradeKeys($terms) === [] && array_key_exists('designation', $terms['data'] ?? []), "HTTP $st, keys: " . implode(',', array_keys($terms['data'] ?? [])));
    [$st, $put] = $send('PUT', '/api/employees-management/' . $target, $at, ['grade' => 'g2']);
    $check("an old screen's grade on an edit breaks nothing", $st < 500 && $st > 0, "HTTP $st");
    [$st] = $send('GET', '/api/employee-record/' . $target . '/history', $at);
    $check("the Employee record's History", $st === 200, "HTTP $st");

    // ── Mobility ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    [$st, $filters] = $send('GET', '/api/mobility/filters', $at);
    $check('Mobility filters have no grade list', $st === 200 && $gradeKeys($filters) === [], "HTTP $st, keys: " . implode(',', array_keys($filters['data'] ?? [])));
    [$st, $jobs] = $send('GET', '/api/mobility/jobs', $at, ['grade' => 'G5']);
    $check('Internal jobs list (an old screen still filters by grade)', $st === 200 && $gradeKeys($jobs) === [], "HTTP $st, " . count($jobs['data'] ?? []) . ' rows');
    [$st, $created] = $send('POST', '/api/mobility/jobs', $at, ['title' => 'S1 grade-removal proof job', 'grade' => 'G7']);
    $check('Create an internal job (no grade; an old screen sends one)', $st === 201 && $gradeKeys($created) === [], "HTTP $st");
    $jobId = (int) ($created['data']['id'] ?? 0);
    [$st] = $send('PUT', '/api/mobility/jobs/' . $jobId, $at, ['location' => 'Surat', 'grade' => 'G8']);
    $check('Edit an internal job', $st === 200, "HTTP $st");
    [$st, $over] = $send('GET', '/api/mobility/overview', $at);
    $check('Mobility overview', $st === 200, "HTTP $st");
    [$st, $promo] = $send('POST', '/api/mobility/promotions', $at, ['user_id' => $target, 'current_designation' => 'Before', 'proposed_designation' => 'S1 proof role', 'effective_date' => '2027-01-15', 'proposed_grade' => 'G9']);
    $check('Record a promotion (no grade; an old screen sends one)', $st === 201 && $gradeKeys($promo) === [], "HTTP $st");
    $promoId = (int) ($promo['data']['id'] ?? 0);
    [$st] = $send('PUT', '/api/mobility/promotions/' . $promoId, $at, ['status' => 'Completed']);
    $check('Complete the promotion (writes the person\'s designation)', $st === 200, "HTTP $st");
    $live = DB::table('org_designation')->where('user_id', $target)->whereNull('deleted_at')->orderBy('id')->pluck('designation')->all();
    $check('  the first live designation row now says the promotion\'s role', ($live[0] ?? null) === 'S1 proof role', 'live rows: ' . count($live));
    [$st] = $send('GET', '/api/mobility/promotions', $at);
    $check('Promotions list', $st === 200, "HTTP $st");
    [$st] = $send('GET', '/api/mobility/promotions/' . $promoId . '/readiness', $at);
    $check('Promotion readiness', $st === 200, "HTTP $st");

    // ── Performance ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    [$st, $appraisals] = $send('GET', '/api/performance/appraisals', $at);
    $check('Appraisals list', $st === 200 && $gradeKeys($appraisals) === [], "HTTP $st, grade keys: " . implode(',', $gradeKeys($appraisals)));
    [$st, $newAppraisal] = $send('POST', '/api/performance/appraisals', $at, ['user_id_target' => $target, 'recommendation' => 'retain', 'current_grade' => 'G3', 'proposed_grade' => 'G4']);
    $check('Create an appraisal (an old screen sends grades)', $st === 201 && $gradeKeys($newAppraisal) === [], "HTTP $st");

    // ── Recruitment ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    [$st, $postings] = $send('GET', '/api/job-postings', $at, ['type' => 'API', 'sub_institute_id' => $org, 'user_id' => $admin, 'token' => $at]);   // the legacy controller answers JSON only when the screen says type=API, as the front end does
    $check('Requisitions list', $st === 200 && $gradeKeys($postings) === [], "HTTP $st, grade keys: " . implode(',', $gradeKeys($postings)) . ($st >= 400 ? ' ' . mb_substr(json_encode($postings['message'] ?? $postings), 0, 300) : ''));
    [$st, $posting] = $send('POST', '/api/job-postings', $at, ['type' => 'API', 'sub_institute_id' => $org, 'user_id' => $admin, 'token' => $at, 'title' => 'S1 grade-removal proof posting', 'designation_id' => 'g2', 'grade_id' => 'g2']);
    $check('Create a requisition (an old screen sends ladder codes)', in_array($st, [200, 201], true) && $gradeKeys($posting) === [], "HTTP $st " . ($st >= 400 ? json_encode($posting['message'] ?? $posting['errors'] ?? '') : ''));

    // ── Master Setup ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    [$st, $areas] = $send('GET', '/api/platform/master-setup/areas', $at);
    $keys = collect($areas['data']['areas'] ?? $areas['data'] ?? [])->pluck('key')->all();
    $check('Master Setup areas list', $st === 200 && $keys !== [], "HTTP $st, " . count($keys) . ' areas');
    $check('  "Designations and grades" (org.grades) is not among them', ! in_array('org.grades', $keys, true));
    [$st] = $send('GET', '/api/platform/master-setup/areas/org.grades', $at);
    $check('  asking for org.grades is a plain 404', $st === 404, "HTTP $st");
    $notOpen = [];
    foreach ($keys as $key) {
        [$st] = $send('GET', '/api/platform/master-setup/areas/' . $key, $at);
        if ($st !== 200) {
            $notOpen[] = $key . ' (HTTP ' . $st . ')';
        }
    }
    $check('Every Master Setup area opens (' . count($keys) . ')', $notOpen === [], implode(', ', $notOpen));
    [$st, $pn] = $send('GET', '/api/platform/master-setup/areas/people.probation_notice', $at);
    $scopes = $pn['data']['scopes'] ?? $pn['scopes'] ?? null;
    $check('Probation and notice area: scope levels have no grade', $st === 200 && is_array($scopes) && ! in_array('grade', $scopes, true), 'scopes: ' . json_encode($scopes));
    [$st, $res] = $send('GET', '/api/platform/master-setup/areas/people.probation_notice/resolve', $at, ['user_id' => $target]);
    $check('Probation and notice for one person (the resolver)', $st === 200, "HTTP $st");
    [$st] = $send('GET', '/api/platform/master-setup/areas/people.probation_notice/history', $at);
    $check('Probation and notice history', $st === 200, "HTTP $st");
    [$st] = $send('GET', '/api/platform/master-setup/areas/people.probation_notice/impact', $at);
    $check('Probation and notice impact', $st === 200, "HTTP $st");
    [$st] = $send('GET', '/api/platform/master-setup/people', $at, ['q' => 'a']);
    $check('Master Setup people picker', $st === 200, "HTTP $st");

    // ── onboarding probation, offboarding notice default, the Talent dashboard ──────────────────────────────────────────────────────────
    [$st] = $send('GET', '/api/onboarding/probation', $at);
    $check('Onboarding probation list', $st === 200, "HTTP $st");
    [$st] = $send('GET', '/api/offboarding/notice-default', $at, ['user_id' => $target, 'notice_date' => '2027-01-20']);
    $check('Offboarding notice default', $st === 200, "HTTP $st");
    [$st] = $send('GET', '/api/talent/dashboard', $at);
    $check('Talent dashboard', $st === 200, "HTTP $st");

    // ── the Audit Log still shows the old rows of the removed area ─────────────────────────────────────────────────────────────────────────
    [$st, $audit] = $send('GET', '/api/audit/events', $at, ['per_page' => 50]);
    $check('Audit Log list', $st === 200, "HTTP $st");
    // the entries of the versions that are gone (their policy rows were deleted with the area): the audit log is sealed, so these stay and must still open
    $old = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->where('sub_institute_id', $org)->whereNotIn('entity_id', DB::table('g2g_ms_policy_version')->select('id'))->orderBy('id')->limit(8)->pluck('id')->all();
    $shown = 0;
    foreach ($old as $id) {
        [$st] = $send('GET', '/api/audit/events/' . $id, $at);
        $shown += $st === 200 ? 1 : 0;
    }
    $check('Audit Log: the old "saved Designations and grades" entries (of versions that are gone) still open', $old !== [] && count($old) === $shown, count($old) . ' entries, ' . $shown . ' opened');

    // ── a plain employee still gets the same refusals ────────────────────────────────────────────────────────────────────────────────────
    [$st] = $send('POST', '/api/mobility/promotions', $et, ['user_id' => $target, 'proposed_designation' => 'x', 'effective_date' => '2027-01-15']);
    $check('A plain employee still cannot record a promotion', $st === 403, "HTTP $st");
    [$st] = $send('GET', '/api/mobility/filters', $et);
    $check('A plain employee still reads the filters', $st === 200 && $gradeKeys($send('GET', '/api/mobility/filters', $et)[1]) === [], "HTTP $st");
} finally {
    DB::rollBack();
}

$after = ['org_designation' => $count('org_designation'), 's_mobility_jobs' => $count('s_mobility_jobs'), 's_mobility_promotions' => $count('s_mobility_promotions'),
    's_performance_appraisals' => $count('s_performance_appraisals'), 'talent_job_postings' => $count('talent_job_postings'), 'personal_access_tokens' => $count('personal_access_tokens'),
    'g2g_event' => $count('g2g_event'), 'tbluser' => $count('tbluser')];
$say('');
$check('NOTHING IS LEFT: every count is the same after the rollback', $before === $after, json_encode($before === $after ? $after : ['before' => $before, 'after' => $after]));
$designationsAfter = DB::table('org_designation')->where('user_id', $target)->orderBy('id')->get(['id', 'designation', 'deleted_at'])->map(fn ($r) => (array) $r)->all();
$check('the person\'s designation rows are exactly as before', $designationsBefore === $designationsAfter);
$check('the person\'s own record is exactly as before', $targetRow === (array) DB::table('tbluser')->where('id', $target)->first());

$say('');
$say($fails === [] ? 'ALL PASSED' : count($fails) . ' FAILED: ' . implode(' | ', $fails));
exit($fails === [] ? 0 : 1);
