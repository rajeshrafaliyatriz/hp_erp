<?php
/**
 * S2 / E and D: SEEDS the development database for ONE real-browser pass (Playwright as HR, then as the person who left), and CLEANS UP afterwards.
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/browser_seed.php seed  <out.json>     creates the exit case and the tokens; writes the ids and tokens to <out.json> (never printed)
 *   php Docs/week-2026-12-28/evidence-s2/tools/browser_seed.php clean <out.json>     puts everything back and deletes the tokens
 *
 * This is the one place the pass needs COMMITTED rows (a browser is another process, so a rolled-back transaction would not do). What it writes, and how it is undone:
 *   - one exit case for an ordinary person of an organisation, last working day 3 days ago, notice 33 days ago (soft-deleted by `clean`);
 *   - one sign-in token for an HR person and one for that person (deleted by `clean`; the token text goes only into the out file, which the pass deletes);
 *   - whatever the pass itself does through the screens: close the work access (the person's leaving date and relieving date) and switch the login off (status 0, tokens ended); `clean` puts the
 *     person's row back from the before-image the doors recorded (status 1, no leaving date), the way "Restore access" does, and withdraws then soft-deletes the case.
 * The audit lines the doors write stay (the audit log is append-only); nothing else is left. The live host is refused.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Domain\MasterSetup\TenantClock;
use App\Models\auth\tbluserModel;
use App\Services\Talent\ExitAccessService;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: never the live host.\n");
    exit(2);
}

[$script, $mode, $file, $daysAgo] = array_pad($argv, 4, null);
if (! in_array($mode, ['seed', 'clean'], true) || ! $file) {
    fwrite(STDERR, "usage: browser_seed.php seed|clean <out.json> [days ago the last working day was, default 3]\n");
    exit(2);
}

if ($mode === 'seed') {
    $roleOf = [];
    foreach (DB::table('tbluserprofilemaster')->get(['id', 'role_key', 'name']) as $p) {
        $roleOf[(int) $p->id] = RoleKey::fromProfile($p);
    }
    $org = 1;
    $people = DB::table('tbluser')->where('sub_institute_id', $org)->where('status', 1)->whereNull('deleted_at')->whereNull('group_home_user_id')->orderBy('id')->get(['id', 'user_profile_id', 'first_name', 'last_name', 'terminated_date']);
    $hr = $people->first(fn ($u) => in_array($roleOf[(int) $u->user_profile_id] ?? null, ['administrator', 'hr_manager'], true));
    $leaver = $people->first(fn ($u) => ($roleOf[(int) $u->user_profile_id] ?? null) === 'employee' && CurrentEmployeeFree($u));
    if (! $hr || ! $leaver) {
        fwrite(STDERR, "no HR person and ordinary employee in organisation $org\n");
        exit(2);
    }
    $today = TenantClock::today($org);
    $lastAgo = is_numeric($daysAgo) && (int) $daysAgo > 0 ? (int) $daysAgo : 3;   // a last working day early in the month shows the payroll note on the card
    $ago = fn (int $d) => gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC') - $d * 86400);

    $caseId = (int) DB::table('talent_offboarding_cases')->insertGetId([
        'sub_institute_id' => $org, 'employee_id' => (int) $leaver->id, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'exit_reason' => 'Browser pass',
        'notice_date' => $ago($lastAgo + 30), 'last_working_day' => $ago($lastAgo), 'created_by' => (int) $hr->id, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
    ]);

    $session = fn ($u, string $role) => (function () use ($u, $org, $role) {
        $row = DB::table('tbluser')->where('id', $u->id)->first(['id', 'user_name', 'first_name', 'last_name', 'email', 'user_profile_id', 'sub_institute_id', 'employee_no']);
        $profile = DB::table('tbluserprofilemaster')->where('id', $row->user_profile_id)->first(['name', 'role_key']);

        return [
            'user_id' => (int) $row->id, 'user_name' => $row->user_name, 'first_name' => $row->first_name, 'last_name' => $row->last_name, 'user_email' => $row->email, 'user_image' => null,
            'user_profile_name' => $profile->name ?? null, 'user_profile_id' => (int) $row->user_profile_id, 'role_key' => $profile->role_key ?? $role, 'sub_institute_id' => (int) $row->sub_institute_id,
            'birthdate' => null, 'employee_no' => $row->employee_no, 'org_name' => 'Browser pass', 'org_id' => $org, 'org_short_code' => 'BP', 'org_logo' => null, 'org_type' => null,
            'year_title' => null, 'syear' => (int) gmdate('Y'), 'start_date' => null, 'end_date' => null, 'org_user' => null,
            'token' => tbluserModel::find((int) $row->id)->createToken('s2-browser', ['*'])->plainTextToken,
        ];
    })();

    file_put_contents($file, json_encode(['org' => $org, 'case_id' => $caseId, 'hr' => $session($hr, 'hr_manager'), 'leaver' => $session($leaver, 'employee'), 'last_working_day' => $ago($lastAgo)], JSON_PRETTY_PRINT));
    echo "seeded: exit case $caseId of organisation $org for person {$leaver->id}, HR person {$hr->id}; tokens written to the out file only\n";
    exit(0);
}

// ── clean
$d = json_decode((string) file_get_contents($file), true);
$caseId = (int) $d['case_id'];
$org = (int) $d['org'];
$personId = (int) $d['leaver']['user_id'];

DB::table('talent_offboarding_cases')->where('id', $caseId)->update(['status' => 'Withdrawn']);
$service = app(ExitAccessService::class);
$result = $service->restore($org, $caseId, (int) $d['hr']['user_id']);
echo 'restore: ' . $result['message'] . "\n";

// belt and braces, for a case whose doors were closed by a path that left no before-image
DB::table('tbluser')->where('id', $personId)->update(['status' => 1, 'terminated_date' => null, 'relieving_date' => null]);
DB::table('talent_offboarding_cases')->where('id', $caseId)->update(['deleted_at' => date('Y-m-d H:i:s')]);
$ended = DB::table('personal_access_tokens')->where('name', 's2-browser')->delete();
$row = DB::table('tbluser')->where('id', $personId)->first(['status', 'terminated_date', 'relieving_date', 'deleted_at']);
echo 'cleaned: person ' . $personId . ' status ' . $row->status . ', leaving date ' . json_encode($row->terminated_date) . ', relieving date ' . json_encode($row->relieving_date) . ', deleted ' . json_encode($row->deleted_at) . "; case $caseId soft-deleted; $ended browser token(s) deleted\n";

/** An ordinary person with no leaving date at all (so the pass starts from "works here"). */
function CurrentEmployeeFree(object $u): bool
{
    return App\Support\CurrentEmployee::leavingDate($u->terminated_date) === null;
}
