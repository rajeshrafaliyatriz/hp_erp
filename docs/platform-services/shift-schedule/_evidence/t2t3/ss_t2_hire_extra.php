<?php
/**
 * T2 extra case (g), beyond the brief: an offer for 09:00-18:00, the hours of the "General" shift's weekdays, in an organisation whose General also works Saturday 09:00-14:00.
 * The contract says a shift matches only when EVERY working weekday has exactly the offered times, so General (Saturday 09:00-14:00) cannot match. What happens?
 */
require __DIR__ . '/ss_t23_lib.php';

use App\Services\Talent\OfferAcceptanceService;

ss_open_log('ss_t2_hire_extra_output.txt');
$s = ss_state();
$admin = $s['org']['people']['admin'];
$general = $s['org']['shifts']['general'];
$app = ss_put('talent_job_applications', ['job_id' => $s['talent']['d']['posting'], 'first_name' => 'Hire', 'last_name' => 'GolfGeneralHours', 'email' => 'ss_99904_hire_g@example.test', 'mobile' => '0000000000', 'status' => 'Offer', 'sub_institute_id' => SS_ORG, 'created_by' => $admin]);
$offer = ss_put('talent_offers', ['application_id' => $app, 'job_id' => $s['talent']['d']['posting'], 'position' => 'ss4 position g', 'status' => 'sent', 'start_date' => now()->addDays(14)->toDateString(), 'sub_institute_id' => SS_ORG, 'created_by' => $admin, 'punchintime' => '09:00:00', 'punchouttime' => '18:00:00', 'sent_at' => now()]);
$res = app(OfferAcceptanceService::class)->accept(DB::table('talent_offers')->where('id', $offer)->first(), SS_ORG, '2026', $admin, 'hr', 'ss probe extra');
$uid = (int) $res['employee_id'];
$u = DB::table('tbluser')->where('id', $uid)->first();
ss_say('result: ' . json_encode(['ok' => $res['ok'], 'created' => $res['created']]) . " user $uid dept {$u->department_id} shift_id=" . var_export($u->shift_id, true));
ss_say('week: ' . ss_week_str(ss_raw_week($u)));
$gen = DB::table('hrms_shift_days')->where('shift_id', $general)->get()->keyBy('weekday');
ss_say('the General shift of 99904: ' . implode(' | ', array_map(fn ($d) => ucfirst(substr($d, 0, 3)) . ' ' . ($gen[$d]->is_working ? substr($gen[$d]->start_time, 0, 5) . '-' . substr($gen[$d]->end_time, 0, 5) : '-'), SS_DAYS)));
$a = DB::table('hrms_shift_assignments')->where('user_id', $uid)->get(['kind', 'shift_id', 'source', 'note'])->all();
ss_say('assignment: ' . json_encode($a));
ss_say('=> an offer for 09:00-18:00 does NOT land on General (its Saturday is 09:00-14:00): the person gets a CUSTOM Mon-Fri 09:00-18:00 week with no shift label. Per the contract wording ("every working weekday has exactly these times"); recorded as a design limitation, not asserted as a defect.');
ss_assert('g: custom week on the usual days, no shift label (documents the behaviour)', $u->shift_id === null && ss_raw_week($u)['monday'] === '09:00-18:00' && ss_raw_week($u)['saturday'] === '-');
$s['org']['hired']['g'] = $uid;
ss_state_save($s);
