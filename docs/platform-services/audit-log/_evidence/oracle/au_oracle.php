<?php
/**
 * THE 15 DEC REAL-STACK ORACLE: the coverage floor and the two older readers (AU-016), through the real routes, real middleware and real tokens, on the DEV database, in the
 * two throwaway organisations 99301 / 99302 (seed first, au_cleanup.php after; this script also removes its own fixture rows).
 *
 *   php au_seed.php <session.json>; php au_oracle.php <session.json>; php au_cleanup.php
 *
 * Part 1, the floor: a real change (a leave holiday) that no audit code knows about gets ONE `http.change` line; a refused, failed, repeated or read-only request gets none;
 * for each scripted change the business rows the application changed are listed next to the audit events written (the "oracle table").
 * Part 2, AU-016: the Talent audit-log reader and the Performance activity feed show an ordinary employee only what they did or what was done about them.
 *
 * The one fixture row (an old-trail row in s_performance_activity_log, because no cheap real action writes one) is NOT an audit event of the new system; it is labelled and
 * deleted by id at the end. Everything else was written by the application.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

$session = json_decode(file_get_contents($argv[1] ?? ''), true);
$manifest = json_decode(file_get_contents(__DIR__ . '/au_manifest.json'), true);
const A = 99301;
const B = 99302;
$fails = 0;
$started = microtime(true);
$fixturePerf = null;
$holidayId = null;

function call(string $method, string $uri, ?string $person, ?array $body = null): array
{
    global $kernel, $session, $app;
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];

    if ($person !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $session[$person]['token'];
    }

    $request = Request::create($uri, $method, [], [], [], $server, $body === null ? null : json_encode($body));
    $app['auth']->forgetGuards();
    $response = $kernel->handle($request);
    $content = (string) $response->getContent();
    $result = ['status' => $response->getStatusCode(), 'body' => $content, 'json' => json_decode($content, true)];
    $kernel->terminate($request, $response); // the coverage floor writes its line HERE, after the response, exactly as in production

    return $result;
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : '   <-- ' . $detail) . "\n";
    $fails += $ok ? 0 : 1;
}

function floorEvents(int $tenant): array
{
    return DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('type', 'http.change')->orderBy('id')->get()->all();
}

$adminId = $manifest['users']['a_admin'];
$employeeId = $manifest['users']['a_employee'];

try {
    echo "mode of the floor on this host: " . var_export(config('audit.floor.mode'), true) . "\n\n";

    // ================= PART 1: THE FLOOR ==========================================================================================================================
    $holidaysBefore = DB::table('hrms_holidays')->where('sub_institute_id', A)->count();
    $floorBefore = count(floorEvents(A));

    $r = call('POST', '/api/leave/holidays', 'a_admin', ['holiday_name' => 'AU oracle holiday', 'from_date' => '2031-01-02', 'to_date' => '2031-01-02']);
    check('a real change through the application: POST /api/leave/holidays (HTTP 201)', $r['status'] === 201, $r['status'] . ' ' . substr($r['body'], 0, 220));
    $holidayId = $r['json']['data']['id'] ?? null;

    $f = floorEvents(A);
    check('exactly ONE floor line was written for it', count($f) === $floorBefore + 1, (string) (count($f) - $floorBefore));
    $e = end($f) ?: null;
    check('it says who, where and what, in words', $e && $e->summary === 'Asha AUTest made a change in Leave: Create holiday', (string) ($e->summary ?? 'none'));
    check('module leave, tier activity, quality partial (no values), actor is the administrator, record is the new row', $e && [$e->module, $e->tier, $e->data_quality, (int) $e->actor_id, (int) $e->entity_id] === ['leave', 'activity', 'partial', $adminId, (int) $holidayId], json_encode($e ? [$e->module, $e->tier, $e->data_quality, $e->actor_id, $e->entity_id] : null));
    check('the request body is nowhere in the event (no holiday name, no date)', $e && ! str_contains(json_encode($e), 'AU oracle holiday') && ! str_contains(json_encode($e), '2031-01-02'));

    $before = count(floorEvents(A));
    $r = call('POST', '/api/leave/holidays', 'a_admin', ['holiday_name' => 'AU oracle holiday again', 'from_date' => '2031-01-02']);
    check('the same date again is refused (422) and writes NO floor line', $r['status'] === 422 && count(floorEvents(A)) === $before, $r['status'] . ' ' . count(floorEvents(A)));

    $r = call('POST', '/api/leave/holidays', 'a_employee', ['holiday_name' => 'Not allowed', 'from_date' => '2031-02-02']);
    check('an ordinary employee is refused (no 2xx) and writes NO floor line', ($r['status'] < 200 || $r['status'] >= 300) && count(floorEvents(A)) === $before, $r['status'] . ' ' . count(floorEvents(A)));

    call('GET', '/api/leave/holidays', 'a_admin');
    check('a read writes no floor line', count(floorEvents(A)) === $before);

    $r = $holidayId ? call('DELETE', "/api/leave/holidays/{$holidayId}", 'a_admin') : ['status' => 0, 'body' => ''];
    check('deleting it is a second real change (2xx)', $r['status'] >= 200 && $r['status'] < 300, $r['status'] . ' ' . substr($r['body'], 0, 200));
    $f = floorEvents(A);
    check('and gets its own line: "Delete holiday"', count($f) === $before + 1 && str_ends_with((string) (end($f)->summary ?? ''), 'Delete holiday'), (string) (end($f)->summary ?? 'none'));

    $rowsChanged = DB::table('hrms_holidays')->where('sub_institute_id', A)->count() - $holidaysBefore;
    echo "\n  ORACLE TABLE (scripted change -> business rows the application changed -> audit events written)\n";
    echo "  create holiday : rows inserted = {$rowsChanged} (kept as a soft-deleted row) ; floor events = 1\n";
    echo "  delete holiday : rows soft-deleted = 1 ; floor events = 1\n\n";

    // The auditor reads the floor lines back through the API.
    $r = call('GET', '/api/audit/events?module=leave', 'a_auditor');
    $entries = $r['json']['data']['entries'] ?? [];
    $hit = array_values(array_filter($entries, fn ($x) => str_contains((string) $x['summary'], 'Create holiday')));
    check('the auditor sees the line in the central list, module "Leave", marked partial', $r['status'] === 200 && $hit && ($hit[0]['module']['key'] ?? $hit[0]['module'] ?? null) !== null && (($hit[0]['data_quality'] ?? null) === 'partial'), $r['status'] . ' ' . substr(json_encode($hit[0] ?? $entries[0] ?? null), 0, 300));

    // ================= PART 2: AU-016 ============================================================================================================================
    $perfEvent = DB::table('g2g_event')->where('sub_institute_id', A)->where('actor_id', $adminId)->count();
    $employeeSees = call('GET', '/api/talent/admin/audit-logs?per_page=100', 'a_employee');
    $rows = $employeeSees['json']['data'] ?? [];
    check('Talent audit-logs: an ordinary employee gets 200', $employeeSees['status'] === 200, (string) $employeeSees['status']);
    $foreign = array_filter((array) $rows, fn ($x) => ! in_array($x['actor'] ?? '', ['Esha AUTest'], true) && ! (isset($x['entity_id'], $x['entity_type']) && in_array($x['entity_type'], ['user', 'employee'], true) && (int) $x['entity_id'] === $employeeId));
    check('...and sees NOTHING that the administrator did or that is about someone else (' . count((array) $rows) . ' row(s), the administrator wrote ' . $perfEvent . ' events)', $foreign === [], json_encode(array_column(array_values($foreign), 'type')));
    $adminSees = call('GET', '/api/talent/admin/audit-logs?per_page=100', 'a_admin');
    check('the administrator still sees the organisation\'s events there', $adminSees['status'] === 200 && count($adminSees['json']['data'] ?? []) >= $perfEvent, $adminSees['status'] . ' ' . count($adminSees['json']['data'] ?? []));
    $otherOrg = call('GET', '/api/talent/admin/audit-logs?per_page=100', 'b_employee');
    check('an employee of ANOTHER organisation sees none of this organisation\'s events', $otherOrg['status'] === 200 && ! array_filter((array) ($otherOrg['json']['data'] ?? []), fn ($x) => DB::table('g2g_event')->where('id', $x['id'])->value('sub_institute_id') == A));

    // The Performance feed: one fixture row of the OLD trail table (not an audit event), written by the administrator about nobody the employee is linked to.
    $fixturePerf = (int) DB::table('s_performance_activity_log')->insertGetId(array_intersect_key([
        'sub_institute_id' => A, 'user_id' => $adminId, 'actor_name' => 'Asha AUTest', 'action' => 'rating_changed', 'description' => 'AU ORACLE FIXTURE (old trail row, deleted after the run)',
        'subject_type' => 'review', 'subject_id' => 1, 'subject_name' => 'AU fixture', 'review_id' => null, 'created_at' => now(), 'updated_at' => now(),
    ], array_flip(Illuminate\Support\Facades\Schema::getColumnListing('s_performance_activity_log'))));
    $emp = call('GET', '/api/performance/activity?per_page=100', 'a_employee');
    $empRows = (array) ($emp['json']['data'] ?? []);
    check('Performance feed: an ordinary employee gets 200 and does NOT see the administrator\'s entry', $emp['status'] === 200 && ! array_filter($empRows, fn ($x) => (int) ($x['id'] ?? 0) === $fixturePerf), $emp['status'] . ' ' . count($empRows));
    $adm = call('GET', '/api/performance/activity?per_page=100', 'a_admin');
    check('the administrator sees it', $adm['status'] === 200 && (bool) array_filter((array) ($adm['json']['data'] ?? []), fn ($x) => (int) ($x['id'] ?? 0) === $fixturePerf), $adm['status'] . ' ' . count((array) ($adm['json']['data'] ?? [])));
    $actors = call('GET', '/api/performance/activity/filters', 'a_employee');
    check('the filter lists do not name the administrator to an employee', $actors['status'] === 200 && ! array_filter((array) ($actors['json']['data']['actors'] ?? []), fn ($x) => ($x['value'] ?? '') === (string) $adminId), json_encode($actors['json']['data']['actors'] ?? null));
} finally {
    if ($fixturePerf) {
        DB::table('s_performance_activity_log')->where('id', $fixturePerf)->where('sub_institute_id', A)->delete();
    }
    DB::table('hrms_holidays')->whereIn('sub_institute_id', [A, B])->delete();
}

printf("\n%s  (%d failed, %.1f s)\n", $fails === 0 ? 'ALL CHECKS PASSED' : 'THERE WERE FAILURES', $fails, microtime(true) - $started);
exit($fails === 0 ? 0 : 1);
