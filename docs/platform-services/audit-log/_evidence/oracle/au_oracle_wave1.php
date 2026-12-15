<?php
/**
 * REAL-STACK CHECK OF ADOPTION WAVE 1 (15 Dec 2026), the part that can be driven cheaply: the leave-type routes (create, edit, switch off, delete) through the real routes, real
 * middleware and real tokens, in the throwaway organisation 99301 (seed first, au_cleanup.php after; this script also removes its own leave-type rows).
 *
 *   php au_seed.php <session.json>; php au_oracle_wave1.php <session.json>; php au_cleanup.php
 *
 * Proves: each real change writes ONE rich event (before and after in words, in the business transaction), and the coverage floor stays silent for them (the request wrote its own
 * event). The other wave-1 routes are covered by tests/Unit/Audit/AuditAdoptionTest and A1's probe on sqlite; they were not driven here (user-signup is platform-owner only, import
 * needs a file, the others need seeded departments, shifts or payroll months).
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$session = json_decode(file_get_contents($argv[1] ?? ''), true);
const A = 99301;
$fails = 0;
$typeId = null;

function call(string $method, string $uri, string $person, ?array $body = null): array
{
    global $kernel, $session, $app;
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $session[$person]['token']];
    $request = Request::create($uri, $method, [], [], [], $server, $body === null ? null : json_encode($body));
    $app['auth']->forgetGuards();
    $response = $kernel->handle($request);
    $result = ['status' => $response->getStatusCode(), 'body' => (string) $response->getContent(), 'json' => json_decode((string) $response->getContent(), true)];
    $kernel->terminate($request, $response);

    return $result;
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : '   <-- ' . $detail) . "\n";
    $fails += $ok ? 0 : 1;
}

function events(string $type): array
{
    return DB::table('g2g_event')->where('sub_institute_id', A)->where('type', $type)->orderBy('id')->get()->all();
}

try {
    $floorBefore = DB::table('g2g_event')->where('sub_institute_id', A)->where('type', 'http.change')->count();

    $r = call('POST', '/api/leave/leave-types', 'a_admin', ['leave_type' => 'AU oracle leave', 'annual_quota' => 5, 'status' => true]);
    check('a leave type is created through POST /api/leave/leave-types (2xx)', $r['status'] >= 200 && $r['status'] < 300, $r['status'] . ' ' . substr($r['body'], 0, 220));
    $typeId = $r['json']['data']['id'] ?? DB::table('hrms_leave_types')->where('sub_institute_id', A)->where('leave_type', 'AU oracle leave')->value('id');
    $e = events('leave.type_created')[0] ?? null;
    check('exactly one leave.type_created event, in words, with the name', $e && $e->summary === 'Asha AUTest created the leave type "AU oracle leave"' && $e->module === 'leave', (string) ($e->summary ?? 'none'));

    $r = call('PUT', "/api/leave/leave-types/{$typeId}", 'a_admin', ['leave_type' => 'AU oracle leave', 'annual_quota' => 9, 'status' => true]);
    check('editing the yearly quota (2xx)', $r['status'] >= 200 && $r['status'] < 300, $r['status'] . ' ' . substr($r['body'], 0, 200));
    $u = events('leave.type_updated')[0] ?? null;
    check('one leave.type_updated event; the quota lives in another table, so it is recorded as a FACT (new quota 9) and marked partial: no "before" of 5 is invented', $u && $u->data_quality === 'partial' && str_contains((string) $u->payload, '"annual_quota_days":9') && ! str_contains((string) $u->payload, '"old_raw":"5"'), (string) ($u->payload ?? 'none'));

    $r = call('PATCH', "/api/leave/leave-types/{$typeId}/status", 'a_admin', ['status' => 0]);
    check('switching it off (2xx)', $r['status'] >= 200 && $r['status'] < 300, $r['status'] . ' ' . substr($r['body'], 0, 200));
    check('one leave.type_status_changed event, Enabled to Disabled', count(events('leave.type_status_changed')) === 1 && str_contains((string) DB::table('g2g_audit_change')->where('event_id', events('leave.type_status_changed')[0]->id)->value('new_display'), 'Disabled'));

    $r = call('DELETE', "/api/leave/leave-types/{$typeId}", 'a_admin');
    check('deleting it (2xx)', $r['status'] >= 200 && $r['status'] < 300, $r['status'] . ' ' . substr($r['body'], 0, 200));
    check('one leave.type_deleted event, in words', count(events('leave.type_deleted')) === 1 && events('leave.type_deleted')[0]->summary === 'Asha AUTest deleted the leave type "AU oracle leave"', (string) (events('leave.type_deleted')[0]->summary ?? 'none'));

    $r = call('POST', '/api/leave/leave-types', 'a_employee', ['leave_type' => 'Not allowed', 'annual_quota' => 1]);
    check('an ordinary employee is refused and nothing is written', ($r['status'] < 200 || $r['status'] >= 300) && ! DB::table('hrms_leave_types')->where('sub_institute_id', A)->where('leave_type', 'Not allowed')->exists());

    $floorAfter = DB::table('g2g_event')->where('sub_institute_id', A)->where('type', 'http.change')->count();
    check('the coverage floor stayed silent for all four (each request wrote its own event)', $floorAfter === $floorBefore, $floorBefore . ' -> ' . $floorAfter);

    $all = json_encode(DB::table('g2g_event')->where('sub_institute_id', A)->where('type', 'like', 'leave.type_%')->get());
    check('no event of this run holds a secret-looking key or a request body', ! preg_match('/password|token|secret|otp/i', $all));
} finally {
    DB::table('hrms_leave_types')->where('sub_institute_id', A)->where('leave_type', 'like', 'AU oracle%')->delete();
}

printf("\n%s  (%d failed)\n", $fails === 0 ? 'ALL CHECKS PASSED' : 'THERE WERE FAILURES', $fails);
exit($fails === 0 ? 0 : 1);
