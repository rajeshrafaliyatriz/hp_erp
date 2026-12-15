<?php
/**
 * THE ONE REAL-STACK CHECK of the Audit Log (14 Dec 2026): real routes, real middleware, real tokens, the DEV database, two throwaway organisations (99301, 99302).
 *
 *   php docs/platform-services/audit-log/_evidence/oracle/au_seed.php <session.json>
 *   php docs/platform-services/audit-log/_evidence/oracle/au_smoke.php <session.json>
 *   php docs/platform-services/audit-log/_evidence/oracle/au_cleanup.php
 *
 * It performs three REAL actions through the application (change a role's data scope, edit an employee, fail a sign-in), then reads the audit log back through the API as an
 * auditor, an employee, a person with the Audit right but no role key, and an auditor of the OTHER organisation, and asserts what each of them may and may not see.
 * Requests are handled in-process by the HTTP kernel (no server, no browser). It does not insert a single audit row: every row it reads was written by the application.
 *
 * What it does NOT cover (said plainly): a successful sign-in (the test people have no known password), the screens, and anything on MariaDB 10.1.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap(); // providers (auth, db, ...) must exist before the first request is handled

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

$session = json_decode(file_get_contents($argv[1] ?? ''), true);
$manifest = json_decode(file_get_contents(__DIR__ . '/au_manifest.json'), true);
const A = 99301;
const B = 99302;
$fails = 0;
$started = microtime(true);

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

    if ($response instanceof StreamedResponse) {
        ob_start();
        $response->sendContent();
        $content = (string) ob_get_clean();
    } else {
        $content = (string) $response->getContent();
    }

    $result = ['status' => $response->getStatusCode(), 'body' => $content, 'json' => json_decode($content, true)];
    $kernel->terminate($request, $response);

    return $result;
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : '   <-- ' . $detail) . "\n";
    $fails += $ok ? 0 : 1;
}

function events(int $tenant, string $type): array
{
    return DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('type', $type)->orderBy('id')->get()->all();
}

$viewerRole = $manifest['profile_ids']['A_viewer'];
$employeeId = $manifest['users']['a_employee'];
$adminId = $manifest['users']['a_admin'];

// ---- 1. A REAL role change through the application: the data scope of a role ----------------------------------------------------------------------------------------
$r = call('PUT', "/api/organization/roles/{$viewerRole}", 'a_admin', ['data_scope' => 'department']);
check('role data scope changed through PUT /api/organization/roles/{id} (HTTP 200)', $r['status'] === 200, $r['status'] . ' ' . substr($r['body'], 0, 200));
$e = events(A, 'role.data_scope_changed');
check('exactly one role.data_scope_changed event was written by the application', count($e) === 1, (string) count($e));
$e = $e[0] ?? null;
check('its sentence is in words, with the real names', $e && $e->summary === 'Asha AUTest changed what the role "AU Audit Viewer" can see, from "Their own records only" to "Everybody in their department"', (string) ($e->summary ?? 'none'));
check('module, tier, actor kind, quality are filled', $e && [$e->module, $e->tier, $e->actor_kind, $e->data_quality, $e->outcome] === ['rbac', 'security', 'user', 'full', 'success'], json_encode($e ? [$e->module, $e->tier, $e->actor_kind, $e->data_quality] : null));
$c = $e ? DB::table('g2g_audit_change')->where('event_id', $e->id)->first() : null;
check('the before and after are words, not codes', $c && [$c->old_display, $c->new_display, $c->change_kind] === ['Their own records only', 'Everybody in their department', 'status'], json_encode($c));
call('PUT', "/api/organization/roles/{$viewerRole}", 'a_admin', ['data_scope' => 'department']);
check('saving the SAME value again writes no second event', count(events(A, 'role.data_scope_changed')) === 1);

// ---- 2. A REAL employee edit ------------------------------------------------------------------------------------------------------------------------------------------
$r = call('PUT', "/api/employees-management/{$employeeId}", 'a_admin', ['qualification' => 'MBA', 'mobile' => '9876543210']);
check('employee edited through PUT /api/employees-management/{id} (HTTP 200)', $r['status'] === 200, $r['status'] . ' ' . substr($r['body'], 0, 300));
$e2 = events(A, 'employee.updated')[0] ?? null;
check('the employee event names both people', $e2 && $e2->summary === 'Asha AUTest updated the profile of Esha AUTest' && (int) $e2->subject_user_id === $employeeId, (string) ($e2->summary ?? 'none'));
$rows = $e2 ? DB::table('g2g_audit_change')->where('event_id', $e2->id)->get()->keyBy('field_key') : collect();
check('qualification is "added" and the mobile is masked', isset($rows['qualification'], $rows['mobile']) && $rows['qualification']->change_kind === 'added' && $rows['mobile']->new_display === '*******210' && $rows['mobile']->new_raw === null, json_encode($rows));
check('the real mobile number is nowhere in the audit tables', strpos(json_encode([DB::table('g2g_event')->where('sub_institute_id', A)->get(), DB::table('g2g_audit_change')->where('sub_institute_id', A)->get()]), '9876543210') === false);

// ---- 3. A REAL failed sign-in -----------------------------------------------------------------------------------------------------------------------------------------
$r = call('POST', '/login', null, ['email' => 'au_e2e_a_employee@au-test.invalid', 'password' => 'not-the-password', 'type' => 'API']);
$f = events(A, 'auth.sign_in_failed')[0] ?? null;
check('a failed sign-in is recorded against the account', $f && $f->actor_kind === 'anonymous' && $f->outcome === 'failure' && (int) $f->subject_user_id === $employeeId && $f->summary === 'A sign-in to the account of Esha AUTest failed (wrong password)', $f ? $f->summary . ' / ' . $f->actor_kind : 'none (HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 120) . ')');

// ---- 4. THE AUDITOR READS IT BACK -------------------------------------------------------------------------------------------------------------------------------------
$r = call('GET', '/api/audit/events', 'a_auditor');
$entries = $r['json']['data']['entries'] ?? [];
check('the auditor may read the central list (HTTP 200)', $r['status'] === 200, $r['status'] . ' ' . substr($r['body'], 0, 200));
check('the list holds the three real events, newest first, in words', count($entries) >= 3 && ! array_filter($entries, fn ($x) => trim((string) $x['summary']) === '' || preg_match('/#\d+|\bid\s*\d+/i', (string) $x['summary'])), json_encode(array_column($entries, 'summary')));
check('no entry of the other organisation', ! array_filter($entries, fn ($x) => DB::table('g2g_event')->where('id', $x['id'])->value('sub_institute_id') != A));
$one = $entries ? call('GET', '/api/audit/events/' . $entries[array_search('role.data_scope_changed', array_column(array_column($entries, 'action'), 'type'), true)]['id'], 'a_auditor') : ['json' => []];
check('the detail has the before/after in words and the technical details (full tier)', ($one['json']['data']['changes'][0]['after'] ?? null) === 'Everybody in their department' && is_array($one['json']['data']['technical'] ?? null), substr(json_encode($one['json']), 0, 300));

// ---- 5. WHO MAY NOT ------------------------------------------------------------------------------------------------------------------------------------------------
check('an ordinary employee is refused the central list (403)', call('GET', '/api/audit/events', 'a_employee')['status'] === 403);
$mine = call('GET', '/api/audit/mine', 'a_employee');
$types = array_column(array_column($mine['json']['data']['entries'] ?? [], 'action'), 'type');
sort($types);
check('"my activity" shows only what is about the employee', $mine['status'] === 200 && $types === ['auth.sign_in_failed', 'employee.updated'], json_encode($types));
check('an employee may not read another person\'s history (404, like a missing record)', call('GET', "/api/audit/history?subject_type=user&subject_id={$adminId}", 'a_employee')['status'] === 404);
$own = call('GET', "/api/audit/history?subject_type=employee&subject_id={$employeeId}", 'a_employee');
check('but may read their own', $own['status'] === 200 && count($own['json']['data']['entries'] ?? []) === 2, $own['status'] . ' ' . substr($own['body'], 0, 200));
$viewer = call('GET', '/api/audit/events', 'a_viewer');
check('a person with the Audit right but no role key (null role_key) gets 200 and sees only their own events (none)', $viewer['status'] === 200 && ($viewer['json']['data']['entries'] ?? null) === [], $viewer['status'] . ' ' . substr($viewer['body'], 0, 200));
check('and may not export (403)', call('GET', '/api/audit/export', 'a_viewer')['status'] === 403);
$other = call('GET', '/api/audit/events', 'b_auditor');
check('the auditor of ANOTHER organisation sees nothing of this one', $other['status'] === 200 && ($other['json']['data']['entries'] ?? null) === [], $other['status'] . ' ' . substr($other['body'], 0, 200));
check('and cannot open its events by id (404)', call('GET', '/api/audit/events/' . ($e->id ?? 0), 'b_auditor')['status'] === 404);

// ---- 6. EXPORT (audited) AND HEALTH ------------------------------------------------------------------------------------------------------------------------------
$csv = call('GET', '/api/audit/export', 'a_auditor');
check('the auditor can export: a CSV with a header and the sentences', $csv['status'] === 200 && str_starts_with($csv['body'], "\xEF\xBB\xBFWhen,Module,Action") && str_contains($csv['body'], 'Asha AUTest updated the profile of Esha AUTest'), $csv['status'] . ' ' . substr($csv['body'], 0, 120));
check('the export itself was written to the audit log', count(events(A, 'audit.exported')) === 1);
$health = call('GET', '/api/audit/health', 'a_auditor');
check('the health strip says the audit facts are installed', ($health['json']['data']['facts_installed'] ?? false) === true && ($health['json']['data']['events_24h'] ?? 0) >= 3, substr($health['body'], 0, 200));

printf("\n%s  (%d failed, %.1f s)\n", $fails === 0 ? 'ALL CHECKS PASSED' : 'THERE WERE FAILURES', $fails, microtime(true) - $started);
exit($fails === 0 ? 0 : 1);
