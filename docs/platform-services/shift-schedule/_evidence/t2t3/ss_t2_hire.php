<?php
/**
 * T2 part 1: the REAL OfferAcceptanceService with the REAL EmployeeFactory on the DEV database, sentinel org 99904.
 * Cases (a)-(f) of the brief; every expectation is a literal written from the brief, not read back from the writer.
 */
require __DIR__ . '/ss_t23_lib.php';

use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use App\Models\auth\tbluserModel;

ss_open_log('ss_t2_hire_output.txt');
$s = ss_state();
$adminId = $s['org']['people']['admin'];
$morning = $s['org']['shifts']['morning'];
$general = $s['org']['shifts']['general'];
$today = now()->toDateString();
$yesterday = now()->subDay()->toDateString();

$svc = app(OfferAcceptanceService::class);
$factory = app(EmployeeFactory::class);
ss_say('service class ' . get_class($svc) . '; employee factory class ' . get_class($factory) . ' (not a mock: ' . (get_class($factory) === EmployeeFactory::class ? 'yes' : 'NO') . '); mailer ' . config('mail.default') . '; queue ' . config('queue.default') . '; today ' . $today);
ss_assert('real EmployeeFactory, no test double', get_class($factory) === EmployeeFactory::class);

function snap(int $uid): array
{
    $u = (array) DB::table('tbluser')->where('id', $uid)->first();
    unset($u['updated_at'], $u['last_login']);

    return $u;
}
function counts(): array
{
    return [
        'tbluser' => DB::table('tbluser')->where('sub_institute_id', SS_ORG)->count(),
        'assignments' => DB::table('hrms_shift_assignments')->where('sub_institute_id', SS_ORG)->count(),
        'provenance' => DB::table('hrms_employee_roster_provenance')->where('sub_institute_id', SS_ORG)->count(),
        'hired_events' => DB::table('g2g_event')->where('sub_institute_id', SS_ORG)->where('type', 'employee.hired')->count(),
        'acceptances' => DB::table('talent_offer_acceptances')->where('sub_institute_id', SS_ORG)->count(),
        'mobility' => DB::table('s_mobility_transfers')->where('sub_institute_id', SS_ORG)->count(),
        'reset_tokens' => DB::table('password_reset_tokens')->where('email', 'like', 'ss_99904_%')->count(),
    ];
}
function rows(int $uid): array
{
    $assign = DB::table('hrms_shift_assignments')->where('sub_institute_id', SS_ORG)->where('user_id', $uid)->orderBy('id')->get()->map(function ($r) {
        $w = json_decode($r->week, true) ?: [];

        return ['kind' => $r->kind, 'shift_id' => $r->shift_id !== null ? (int) $r->shift_id : null, 'valid_from' => substr($r->valid_from, 0, 10), 'valid_to' => $r->valid_to ? substr($r->valid_to, 0, 10) : null, 'source' => $r->source, 'set_by' => $r->set_by !== null ? (int) $r->set_by : null, 'note' => $r->note, 'week' => ss_week_str(ss_list_week($w))];
    })->all();
    $prov = DB::table('hrms_employee_roster_provenance')->where('sub_institute_id', SS_ORG)->where('user_id', $uid)->orderBy('id')->get(['weekday', 'source', 'set_by'])->map(fn ($r) => [$r->weekday, $r->source, $r->set_by !== null ? (int) $r->set_by : null])->all();
    $events = DB::table('g2g_event')->where('sub_institute_id', SS_ORG)->where('type', 'employee.hired')->where('entity_id', $uid)->get(['type', 'entity_type', 'actor_id', 'payload'])->map(fn ($r) => ['type' => $r->type, 'entity_type' => $r->entity_type, 'actor_id' => (int) $r->actor_id, 'payload' => json_decode($r->payload, true)])->all();

    return ['assignments' => $assign, 'provenance' => $prov, 'events' => $events];
}

$expect = [
    'a' => ['week' => ['monday' => '06:00-14:00', 'tuesday' => '06:00-14:00', 'wednesday' => '06:00-14:00', 'thursday' => '06:00-14:00', 'friday' => '06:00-14:00', 'saturday' => '-', 'sunday' => '-'], 'shift_id' => $morning, 'prov_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']],
    'b' => ['week' => ['monday' => '10:00-19:00', 'tuesday' => '10:00-19:00', 'wednesday' => '10:00-19:00', 'thursday' => '10:00-19:00', 'friday' => '10:00-19:00', 'saturday' => '-', 'sunday' => '-'], 'shift_id' => null, 'prov_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']],
    'c' => ['week' => ['monday' => '09:00-18:00', 'tuesday' => '09:00-18:00', 'wednesday' => '09:00-18:00', 'thursday' => '09:00-18:00', 'friday' => '09:00-18:00', 'saturday' => '09:00-14:00', 'sunday' => '-'], 'shift_id' => $general, 'prov_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday']],
    'd' => ['week' => array_fill_keys(SS_DAYS, '-'), 'shift_id' => null, 'prov_days' => []],
];

$newIds = [];
$sectionTitle = ['a' => '(a) offer hours 06:00-14:00', 'b' => '(b) offer hours 10:00-19:00, matches no shift', 'c' => '(c) no offer hours, department D1 (default General)', 'd' => '(d) no offer hours, department D2 (no default)'];
foreach (['a', 'b', 'c', 'd'] as $k) {
    ss_say('');
    ss_say('=== ' . $sectionTitle[$k]);
    $t = $s['talent'][$k];
    $before = counts();
    $offer = DB::table('talent_offers')->where('id', $t['offer'])->first();
    ss_say("offer #{$offer->id} punchintime=" . var_export($offer->punchintime, true) . ' punchouttime=' . var_export($offer->punchouttime, true) . " start_date={$offer->start_date}");
    $res = $svc->accept($offer, SS_ORG, '2026', $adminId, 'hr', 'ss probe T2');
    ss_assert("$k accept ok, created, status 200", $res['ok'] && $res['created'] && $res['status'] === 200, json_encode(['ok' => $res['ok'], 'created' => $res['created'], 'message' => $res['message'], 'invite_delivered' => $res['invite']['delivered'] ?? null]));
    ss_assert("$k invite NOT emailed (delivered != email)", ($res['invite']['delivered'] ?? '') !== 'email' && ($res['invite']['sent'] ?? false) === false, 'delivered=' . ($res['invite']['delivered'] ?? '?'));
    $uid = (int) $res['employee_id'];
    $newIds[$k] = $uid;
    $u = (object) snap($uid);
    $got = ss_raw_week($u);
    ss_say("tbluser $uid: dept={$u->department_id} shift_id=" . var_export($u->shift_id, true) . " joined={$u->joined_date} status={$u->status}");
    ss_say('  21 columns raw: ' . json_encode(array_intersect_key((array) $u, array_flip(SS_USER_COLS))));
    ss_say('  week as read: ' . ss_week_str($got));
    ss_assert("$k tbluser week equals the brief", $got === $expect[$k]['week'], ss_week_str($got));
    $off = true;
    foreach (SS_DAYS as $d) {
        if ($expect[$k]['week'][$d] === '-') {
            $off = $off && in_array($u->{$d}, [0, null], true) && in_array($u->{$d . '_in_date'}, [null, '00:00:00'], true) && in_array($u->{$d . '_out_date'}, [null, '00:00:00'], true);
        }
    }
    ss_assert("$k non-working days are flag 0/NULL with no times", $off);
    ss_assert("$k shift_id is " . var_export($expect[$k]['shift_id'], true), ($u->shift_id === null ? null : (int) $u->shift_id) === $expect[$k]['shift_id'], 'got ' . var_export($u->shift_id, true));
    ss_assert("$k tbluser belongs to 99904 and is active", (int) $u->sub_institute_id === SS_ORG && (int) $u->status === 1);

    $r = rows($uid);
    ss_say('  assignments: ' . json_encode($r['assignments']));
    ss_say('  provenance:  ' . json_encode($r['provenance']));
    ss_say('  employee.hired: ' . json_encode($r['events']));
    ss_assert("$k exactly one employee.hired event, payload offer_id={$offer->id}", count($r['events']) === 1 && (int) ($r['events'][0]['payload']['offer_id'] ?? 0) === (int) $offer->id && ($r['events'][0]['payload']['source'] ?? '') === 'offer_acceptance', json_encode($r['events'][0]['payload'] ?? null));
    $provDays = array_map(fn ($p) => $p[0], $r['provenance']);
    sort($provDays);
    $want = $expect[$k]['prov_days'];
    sort($want);
    ss_assert("$k provenance weekdays " . json_encode($want) . ' all source=hire', $provDays === $want && collect($r['provenance'])->every(fn ($p) => $p[1] === 'hire' && $p[2] === $adminId), json_encode($r['provenance']));

    $a = $r['assignments'];
    if ($k === 'd') {
        ss_assert('d no assignment row, no provenance (stays unset)', $a === [] && $r['provenance'] === []);
    } elseif ($k === 'b') {
        ss_assert('b TWO assignment rows: baseline (all off, joined 2026-12-01 .. yesterday) then the custom week from today', count($a) === 2
            && $a[0]['kind'] === 'baseline' && $a[0]['valid_from'] === '2026-12-01' && $a[0]['valid_to'] === $yesterday && $a[0]['source'] === 'baseline' && $a[0]['shift_id'] === null && $a[0]['week'] === ss_week_str(array_fill_keys(SS_DAYS, '-'))
            && $a[1]['kind'] === 'custom' && $a[1]['valid_from'] === $today && $a[1]['valid_to'] === null && $a[1]['source'] === 'hire' && $a[1]['shift_id'] === null && $a[1]['set_by'] === $adminId && $a[1]['week'] === ss_week_str($expect['b']['week']), json_encode($a));
    } else {
        ss_assert("$k ONE assignment row: kind shift, valid_from today, open (valid_to NULL), source hire, set_by admin (joined in the future => no baseline row)", count($a) === 1
            && $a[0]['kind'] === 'shift' && $a[0]['shift_id'] === $expect[$k]['shift_id'] && $a[0]['valid_from'] === $today && $a[0]['valid_to'] === null && $a[0]['source'] === 'hire' && $a[0]['set_by'] === $adminId && $a[0]['week'] === ss_week_str($expect[$k]['week']), json_encode($a));
    }
    $acc = DB::table('talent_offer_acceptances')->where('offer_id', $offer->id)->first();
    $app = DB::table('talent_job_applications')->where('id', $t['application'])->value('status');
    ss_assert("$k acceptance row = accepted -> employee $uid; application status Hired", $acc && $acc->decision === 'accepted' && (int) $acc->accepted_employee_id === $uid && $app === 'Hired', "decision={$acc->decision} app=$app");
    $after = counts();
    ss_assert("$k exactly one new person (tbluser +1)", $after['tbluser'] === $before['tbluser'] + 1, json_encode(['before' => $before['tbluser'], 'after' => $after['tbluser']]));
}

// (e) an existing employee with the same email is adopted: roster untouched.
ss_say('');
ss_say('=== (e) existing employee with the same email is adopted (offer hours 06:00-14:00 offered, which must NOT be applied)');
$adoptId = $s['org']['people']['adopt'];
$t = $s['talent']['e'];
$beforeRow = snap($adoptId);
$before = counts();
$beforeRows = rows($adoptId);
$offer = DB::table('talent_offers')->where('id', $t['offer'])->first();
$res = $svc->accept($offer, SS_ORG, '2026', $adminId, 'hr', 'ss probe T2 adopt');
ss_say('result: ' . json_encode(['ok' => $res['ok'], 'created' => $res['created'], 'employee_id' => $res['employee_id'], 'message' => $res['message']]));
ss_assert('e adopted: ok, created=false, employee_id is the existing person', $res['ok'] && $res['created'] === false && (int) $res['employee_id'] === $adoptId);
ss_assert('e all tbluser columns of the adopted person unchanged (incl. the 21 roster columns and shift_id)', snap($adoptId) === $beforeRow, 'week ' . ss_week_str(ss_raw_week((object) snap($adoptId))));
$after = counts();
$afterRows = rows($adoptId);
ss_assert('e no new person, no assignment row, no provenance row, no employee.hired event, no invite token', $after['tbluser'] === $before['tbluser'] && $after['assignments'] === $before['assignments'] && $after['provenance'] === $before['provenance'] && $after['hired_events'] === $before['hired_events'] && $after['reset_tokens'] === $before['reset_tokens'] && $afterRows === $beforeRows, json_encode(['before' => $before, 'after' => $after]));
$acc = DB::table('talent_offer_acceptances')->where('offer_id', $offer->id)->first();
ss_assert('e acceptance row recorded and linked to the adopted person', $acc && $acc->decision === 'accepted' && (int) $acc->accepted_employee_id === $adoptId);

// (f) re-accepting an accepted offer creates nothing.
ss_say('');
ss_say('=== (f) re-accepting the already accepted offer of (a) creates nothing');
$before = counts();
$rowBefore = snap($newIds['a']);
$rowsBefore = rows($newIds['a']);
$offer = DB::table('talent_offers')->where('id', $s['talent']['a']['offer'])->first();
$res = $svc->accept($offer, SS_ORG, '2026', $adminId, 'hr', 'ss probe T2 again');
ss_say('result: ' . json_encode(['ok' => $res['ok'], 'created' => $res['created'], 'employee_id' => $res['employee_id'], 'message' => $res['message']]));
$after = counts();
ss_assert('f ok, created=false, same employee id, message "already accepted"', $res['ok'] && $res['created'] === false && (int) $res['employee_id'] === $newIds['a'] && str_contains($res['message'], 'already accepted'));
ss_assert('f every counter unchanged (people, assignments, provenance, hired events, acceptances, mobility, invite tokens)', $before === $after, json_encode(['before' => $before, 'after' => $after]));
ss_assert('f the hired person row and rows unchanged', snap($newIds['a']) === $rowBefore && rows($newIds['a']) === $rowsBefore);

// What payroll reads: saturday_in_date of the people hired.
ss_say('');
ss_say('=== payroll-read column saturday_in_date (whatever the writer wrote)');
foreach (['a', 'b', 'c', 'd'] as $k) {
    $u = (object) snap($newIds[$k]);
    ss_say("hire $k (user {$newIds[$k]}): saturday={$u->saturday} saturday_in_date=" . var_export($u->saturday_in_date, true) . ' saturday_out_date=' . var_export($u->saturday_out_date, true) . " monday_in_date=" . var_export($u->monday_in_date, true));
}

// tokens for the people hired (a) and (c); scratchpad only.
$s['org']['hired'] = $newIds;
$s['org']['tokens']['hire_a'] = tbluserModel::find($newIds['a'])->createToken('ss_t23_hire_a', ['*'], now()->addHours(6))->plainTextToken;
$s['org']['tokens']['hire_c'] = tbluserModel::find($newIds['c'])->createToken('ss_t23_hire_c', ['*'], now()->addHours(6))->plainTextToken;
ss_state_save($s);
ss_say('');
ss_say("T2 hire cases: pass {$GLOBALS['ss_pass']} fail {$GLOBALS['ss_fail']}; hired ids " . json_encode($newIds));
