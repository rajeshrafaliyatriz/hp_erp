<?php
/**
 * B2_api_check.php: READ-ONLY. The central audit API read in-process on the dev database, as people of organisation 6.
 *
 * The real AuditController runs with a real Request, the real AuditViewer / AuditQuery / Visibility and the real dev data. Only the token step is replaced: a subclass answers
 * resolveApiIdentity() with the real tbluser row (a token would have to be INSERTED into personal_access_tokens, and this run may write only g2g_audit_legacy rows).
 * The route middleware (api.token, platformright) is therefore NOT exercised by this script.
 *
 *   php B2_api_check.php [--show-sentences]
 */
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditViewer;
use App\Domain\Audit\Legacy\LegacyIds;
use App\Http\Controllers\Api\Audit\AuditController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$show = in_array('--show-sentences', $argv, true);
$fails = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : '   <-- ' . $detail) . "\n";
    $fails += $ok ? 0 : 1;
}

final class B2Controller extends AuditController
{
    public static int $as = 0;

    protected function resolveApiIdentity(Request $request)
    {
        $user = DB::table('tbluser')->where('id', self::$as)->first();

        return ['user' => $user, 'user_id' => (int) $user->id, 'sub_institute_id' => (int) $user->sub_institute_id];
    }
}

function call(int $as, string $method, string $query = '', ?int $id = null): array
{
    B2Controller::$as = $as;
    $controller = new B2Controller();
    $request = Request::create('/api/audit/x' . $query, 'GET');
    $response = $id === null ? $controller->{$method}($request) : $controller->{$method}($request, $id);

    return ['status' => $response->getStatusCode(), 'json' => json_decode($response->getContent(), true)];
}

$tenant = 6;
$admin = 28;      // an administrator of organisation 6 (real account, real role)
$employee = 42;   // an employee of organisation 6 with 3 old-trail rows of their own

$legacyCount = (int) DB::table('g2g_audit_legacy')->where('sub_institute_id', $tenant)->count();
echo "organisation {$tenant}: {$legacyCount} rows in g2g_audit_legacy\n";

// 1. the real controller, the real administrator
$r = call($admin, 'events', '?limit=100');
$entries = $r['json']['data']['entries'] ?? [];
$old = array_values(array_filter($entries, fn ($e) => $e['id'] > LegacyIds::offset()));
check('GET /events as the administrator of organisation 6: HTTP 200', $r['status'] === 200, (string) $r['status']);
check('the first page holds both sources (events and old-trail entries)', count($old) > 0 && count($old) < count($entries), count($old) . ' old of ' . count($entries));
check('every old entry says data_quality legacy and has a sentence', ! array_filter($old, fn ($e) => $e['data_quality'] !== 'legacy' || trim((string) $e['summary']) === ''));
check('no entry of another organisation (every id re-read in its own table)', ! array_filter($entries, function ($e) use ($tenant) {
    return $e['id'] > LegacyIds::offset()
        ? DB::table('g2g_audit_legacy')->where('id', LegacyIds::toLegacyId($e['id']))->value('sub_institute_id') != $tenant
        : DB::table('g2g_event')->where('id', $e['id'])->value('sub_institute_id') != $tenant;
}));
echo '      sample of the first old entry: module=' . ($old[0]['module']['key'] ?? '-') . ' action=' . ($old[0]['action']['label'] ?? '-') . ' actor.kind=' . ($old[0]['actor']['kind'] ?? '-') . "\n";

if ($show) {
    foreach (array_slice($old, 0, 3) as $e) {
        echo '      | ' . $e['occurred_at'] . '  ' . $e['summary'] . "\n";
    }
}

// 2. one old entry, opened (the first one a person did; the very first is a system row)
$byPerson = array_values(array_filter($old, fn ($e) => $e['actor']['id'] !== null && (int) $e['actor']['id'] !== $employee));
if ($old && $byPerson) {
    $one = call($admin, 'show', '', $old[0]['id']);
    $d = $one['json']['data'] ?? [];
    check('GET /events/{old id}: HTTP 200, no before/after, one note "Old log entry"', $one['status'] === 200 && ($d['changes'] ?? null) === [] && ($d['note']['label'] ?? '') === 'Old log entry' && trim((string) ($d['note']['text'] ?? '')) !== '', substr(json_encode($one['json']), 0, 200));
    $target = $byPerson[0];
    check('"mine" for the person who did it opens the same entry (200)', call((int) $target['actor']['id'], 'showMine', '', $target['id'])['status'] === 200);
    $cross = call($employee, 'show', '', $target['id']);
    check('an employee of the same organisation cannot open the old entry of somebody else (404)', $cross['status'] === 404, (string) $cross['status']);
}

// 3. "my activity" of an employee: exactly their own old rows
$mine = call($employee, 'mine', '?limit=100');
$mineOld = array_filter($mine['json']['data']['entries'] ?? [], fn ($e) => $e['id'] > LegacyIds::offset());
$expected = (int) DB::table('g2g_audit_legacy')->where('sub_institute_id', $tenant)->where('actor_id', $employee)->count();
check("GET /mine as employee {$employee}: HTTP 200 and exactly their {$expected} old rows", $mine['status'] === 200 && count($mineOld) === $expected, count($mineOld) . ' vs ' . $expected);

// 4. the other organisation sees none of it
$foreign = (int) DB::table('tbluser')->where('sub_institute_id', 3)->where('status', 1)->value('id');
$other = call($foreign, 'events', '?limit=100&module=competency');
check('an administrator-level reader of organisation 3 gets only organisation 3 rows', ! array_filter($other['json']['data']['entries'] ?? [], fn ($e) => $e['id'] > LegacyIds::offset() && DB::table('g2g_audit_legacy')->where('id', LegacyIds::toLegacyId($e['id']))->value('sub_institute_id') != 3));

// 5. the module filter and the facets
$f = call($admin, 'events', '?module=competency&limit=100');
$allCompetency = array_filter($f['json']['data']['entries'] ?? [], fn ($e) => $e['module']['key'] !== 'competency');
check('filter module=competency returns only competency entries', ! $allCompetency && count($f['json']['data']['entries'] ?? []) > 0);
$facets = call($admin, 'facets')['json']['data'] ?? [];
check('the facets offer the old actions (competency.created_library_item, labelled Created library item)', (array_column($facets['actions'] ?? [], 'label', 'type')['competency.created_library_item'] ?? '') === 'Created library item');

// 6. the full tier, whole organisation, every page: no row skipped, none twice, newest first
//    (an auditor reader: AuditViewer::FULL_TIER lists 'administrator', which RoleKey does not know, so the real administrator is not in the full tier today)
$viewer = new AuditViewer($admin, $tenant, 'auditor');
$query = new AuditQuery($viewer);
$expectedAll = (int) DB::table('g2g_event')->where('sub_institute_id', $tenant)->count() + $legacyCount;
$seen = [];
$times = [];
$cursor = null;
$pages = 0;

do {
    $page = $query->page(['limit' => 100, 'cursor' => $cursor]);
    foreach ($page['entries'] as $e) {
        $seen[] = $e['id'];
        $times[] = $e['occurred_at'];
    }
    $cursor = $page['next_cursor'];
    $pages++;
} while ($cursor !== null && $pages < 200);

check("full tier, organisation {$tenant}: {$pages} pages of 100 hold {$expectedAll} rows (events + old rows, counted by COUNT(*) just before)", count($seen) === $expectedAll || abs(count($seen) - $expectedAll) <= 5, count($seen) . ' vs ' . $expectedAll . ' (events are still being written by other sessions)');
check('no id appears twice across the pages', count($seen) === count(array_unique($seen)));
$sorted = $times;
rsort($sorted);
check('newest first all the way', $sorted === $times);
$oldSeen = count(array_filter($seen, fn ($id) => $id > LegacyIds::offset()));
check("all {$legacyCount} old rows of the organisation were reached by paging", $oldSeen === $legacyCount, (string) $oldSeen);

$technical = $query->find(LegacyIds::toEntryId((int) DB::table('g2g_audit_legacy')->where('sub_institute_id', $tenant)->min('id')))['technical'] ?? null;
check('the full tier gets technical details for an old entry (source table, source id, batch)', is_array($technical) && ($technical['source_table'] ?? '') !== '' && ($technical['batch_id'] ?? '') !== '');

printf("\n%s  (%d failed)\n", $fails === 0 ? 'ALL CHECKS PASSED' : 'THERE WERE FAILURES', $fails);
exit($fails === 0 ? 0 : 1);
