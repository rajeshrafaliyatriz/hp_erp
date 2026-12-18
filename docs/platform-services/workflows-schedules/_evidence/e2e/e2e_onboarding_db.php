<?php
/**
 * The few things the real-stack pass of "Start onboarding for the new hire" (Stage B, step S2) has to do to the DEV database that no API does, and the reads it checks with.
 * Every write refuses anything that is not in a sentinel organisation (99201 or 99202). It runs the OLD reactor for ONE sentinel event at a time and NEVER `events:react`
 * (which would sweep the pending events of every organisation).
 *
 *   php e2e_onboarding_db.php seed                                          a posting, applications and ACCEPTED offers: A1 and A2 in 99201, B1 in 99202
 *   php e2e_onboarding_db.php seed_offers <n>                               N more accepted offers R1..RN in 99201 (for the parallel-process proof)
 *   php e2e_onboarding_db.php hire <tenant> <userkey> <A1|A2|B1|none> [department_id]    ONE real `employee.hired` event, as OfferAcceptanceService records it
 *   php e2e_onboarding_db.php reactor <event_id>                            the older reactor `onboarding_launcher` dispatches that one sentinel event (JSON: its ledger row)
 *   php e2e_onboarding_db.php state                                         JSON: the journeys of the sentinel organisations with their stage and task counts, the reactor's ledger
 *   php e2e_onboarding_db.php runs <automation_id>                          JSON: the runs of one sentinel workflow (id, status, the event that started it)
 *   php e2e_onboarding_db.php clean                                         removes exactly what `seed` made and every onboarding journey of the sentinel organisations
 *
 * Run `clean` BEFORE sentinel_cleanup.php: the offers point at sentinel people (a foreign key), so the people cannot go first.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Events\EventRecorder;
use App\Services\Events\OnboardingLauncher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SENT = [99201, 99202];
$here = __DIR__;
$manifestFile = $here . '/e2e_onboarding_manifest.json';
$people = json_decode((string) file_get_contents($here . '/sentinel_manifest.json'), true)['users'] ?? [];
$cmd = $argv[1] ?? '';
$manifest = is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : null;

// A row for `$table` with only the columns the table really has (the dev schema is the judge, not my memory of it).
$only = fn (string $table, array $row): array => array_intersect_key($row, array_flip(Schema::getColumnListing($table)));

$sentinelUser = function (string $key) use ($people): int {
    $id = (int) ($people[$key] ?? 0);
    $tenant = (int) DB::table('tbluser')->where('id', $id)->value('sub_institute_id');
    if (! in_array($tenant, SENT, true)) {
        fwrite(STDERR, "REFUSED: $key is not a sentinel person (run sentinel_seed.php first)\n");
        exit(3);
    }

    return $id;
};

switch ($cmd) {
    case 'seed':
        if ($manifest !== null) {
            fwrite(STDERR, "a manifest already exists: run `clean` first\n");
            exit(3);
        }
        $now = gmdate('Y-m-d H:i:s');
        $made = ['postings' => [], 'applications' => [], 'offers' => [], 'acceptances' => []];
        $offers = [];
        foreach ([99201 => ['A1', 'A2'], 99202 => ['B1']] as $tenant => $keys) {
            $creator = $sentinelUser($tenant === 99201 ? 'a_admin' : 'b_admin');
            $manager = $sentinelUser($tenant === 99201 ? 'a_head' : 'b_admin');
            $employee = $sentinelUser($tenant === 99201 ? 'a_emp1' : 'b_emp');
            $posting = DB::table('talent_job_postings')->insertGetId($only('talent_job_postings', ['sub_institute_id' => $tenant, 'title' => 'WF e2e posting ' . $tenant, 'created_at' => $now, 'updated_at' => $now]));
            $made['postings'][] = $posting;
            foreach ($keys as $key) {
                $application = DB::table('talent_job_applications')->insertGetId($only('talent_job_applications', ['job_id' => $posting, 'sub_institute_id' => $tenant, 'first_name' => 'Meera', 'last_name' => 'Joshi ' . $key,
                    'email' => strtolower($key) . '@wf-e2e.invalid', 'mobile' => '9876543210', 'current_location' => 'Ahmedabad', 'created_at' => $now, 'updated_at' => $now]));
                $offer = DB::table('talent_offers')->insertGetId(['application_id' => $application, 'job_id' => $posting, 'position' => 'Senior Accountant (' . $key . ')', 'status' => 'sent',
                    'start_date' => '2027-01-05', 'sub_institute_id' => $tenant, 'created_by' => $creator, 'reportmanager' => $manager, 'created_at' => $now, 'updated_at' => $now]);
                $acceptance = DB::table('talent_offer_acceptances')->insertGetId(['sub_institute_id' => $tenant, 'syear' => '2026', 'offer_id' => $offer, 'application_id' => $application,
                    'decision' => 'accepted', 'decided_at' => $now, 'decided_via' => 'hr', 'accepted_employee_id' => $employee, 'candidate_email' => strtolower($key) . '@wf-e2e.invalid',
                    'created_by' => $creator, 'created_at' => $now, 'updated_at' => $now]);
                $made['applications'][] = $application;
                $made['offers'][] = $offer;
                $made['acceptances'][] = $acceptance;
                $offers[$key] = ['tenant' => $tenant, 'offer' => $offer, 'application' => $application, 'employee' => $employee, 'manager' => $manager];
            }
        }
        file_put_contents($manifestFile, json_encode(['written_at' => $now . ' UTC', 'ids' => $made, 'offers' => $offers], JSON_PRETTY_PRINT));
        echo json_encode(['seeded' => array_map('count', $made), 'offers' => array_map(fn ($o) => $o['offer'], $offers)]), "\n";
        break;

    case 'seed_offers':
        // N more accepted offers R1..RN in organisation 99201 (for the parallel-process proof), recorded in the same manifest so `clean` removes them
        $n = max(1, min(20, (int) ($argv[2] ?? 8)));
        if ($manifest === null) {
            fwrite(STDERR, "run `seed` first
");
            exit(2);
        }
        $now = gmdate('Y-m-d H:i:s');
        $posting = (int) $manifest['ids']['postings'][0];
        $creator = $sentinelUser('a_admin');
        $managerId = $sentinelUser('a_head');
        $employeeId = $sentinelUser('a_emp1');
        for ($i = 1; $i <= $n; $i++) {
            $key = 'R' . $i;
            $application = DB::table('talent_job_applications')->insertGetId($only('talent_job_applications', ['job_id' => $posting, 'sub_institute_id' => 99201, 'first_name' => 'Race', 'last_name' => $key,
                'email' => strtolower($key) . '@wf-e2e.invalid', 'mobile' => '9876543210', 'current_location' => 'Ahmedabad', 'created_at' => $now, 'updated_at' => $now]));
            $offer = DB::table('talent_offers')->insertGetId(['application_id' => $application, 'job_id' => $posting, 'position' => 'Race (' . $key . ')', 'status' => 'sent', 'start_date' => '2027-01-05',
                'sub_institute_id' => 99201, 'created_by' => $creator, 'reportmanager' => $managerId, 'created_at' => $now, 'updated_at' => $now]);
            $acceptance = DB::table('talent_offer_acceptances')->insertGetId(['sub_institute_id' => 99201, 'syear' => '2026', 'offer_id' => $offer, 'application_id' => $application, 'decision' => 'accepted',
                'decided_at' => $now, 'decided_via' => 'hr', 'accepted_employee_id' => $employeeId, 'candidate_email' => strtolower($key) . '@wf-e2e.invalid', 'created_by' => $creator, 'created_at' => $now, 'updated_at' => $now]);
            $manifest['ids']['applications'][] = $application;
            $manifest['ids']['offers'][] = $offer;
            $manifest['ids']['acceptances'][] = $acceptance;
            $manifest['offers'][$key] = ['tenant' => 99201, 'offer' => $offer, 'application' => $application, 'employee' => $employeeId, 'manager' => $managerId];
        }
        file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT));
        echo json_encode(['seeded_offers' => array_map(fn ($k) => $manifest['offers'][$k]['offer'], array_values(array_filter(array_keys($manifest['offers']), fn ($k) => $k[0] === 'R')))]), "
";
        break;

    case 'hire':
        [$tenant, $userKey, $offerKey] = [(int) ($argv[2] ?? 0), (string) ($argv[3] ?? ''), (string) ($argv[4] ?? '')];
        $department = isset($argv[5]) ? (int) $argv[5] : null;
        if (! in_array($tenant, SENT, true) || $manifest === null) {
            fwrite(STDERR, "usage: hire <99201|99202> <userkey> <A1|A2|B1|none> [department_id] (after `seed`)\n");
            exit(2);
        }
        $userId = $sentinelUser($userKey);
        $payload = ['email' => 'wf_e2e@wf-test.invalid', 'department_id' => $department, 'jobrole_id' => null];
        if ($offerKey !== 'none') {
            if (! isset($manifest['offers'][$offerKey])) {
                fwrite(STDERR, "no such offer key: $offerKey\n");
                exit(2);
            }
            // The payload `OfferAcceptanceService` gives EmployeeFactory when a hire comes from an accepted offer.
            $payload += ['offer_id' => $manifest['offers'][$offerKey]['offer'], 'source' => 'offer_acceptance', 'via' => 'hr', 'jobrole_resolved' => false];
        }
        $id = app(EventRecorder::class)->record('employee.hired', $tenant, 'employee', $userId, null, $payload);
        echo json_encode(['event_id' => $id, 'tenant' => $tenant, 'about' => $userId, 'offer' => $offerKey]), "\n";
        break;

    case 'reactor':
        $event = DB::table('g2g_event')->where('id', (int) ($argv[2] ?? 0))->first();
        if ($event === null || $event->type !== 'employee.hired' || ! in_array((int) $event->sub_institute_id, SENT, true)) {
            fwrite(STDERR, "REFUSED: that is not a sentinel employee.hired event\n");
            exit(3);
        }
        app(OnboardingLauncher::class)->dispatch($event);
        $row = DB::table('g2g_event_delivery')->where('event_id', $event->id)->where('consumer', OnboardingLauncher::CONSUMER)->first(['status', 'attempts', 'last_error', 'completed_at']);
        echo json_encode(['event_id' => (int) $event->id, 'ledger' => $row]), "\n";
        break;

    case 'state':
        $journeys = DB::table('talent_onboarding_journeys')->whereIn('sub_institute_id', SENT)->whereNull('deleted_at')->orderBy('id')->get(['id', 'sub_institute_id', 'offer_id', 'department_id', 'manager_id', 'employee_id', 'created_by', 'candidate_name', 'journey_code']);
        $out = [];
        foreach ($journeys as $j) {
            $out[] = ['id' => (int) $j->id, 'tenant' => (int) $j->sub_institute_id, 'offer' => (int) $j->offer_id, 'department' => $j->department_id === null ? null : (int) $j->department_id,
                'manager' => $j->manager_id === null ? null : (int) $j->manager_id, 'employee' => $j->employee_id === null ? null : (int) $j->employee_id, 'created_by' => $j->created_by,
                'name' => $j->candidate_name, 'stages' => DB::table('talent_onboarding_journey_stages')->where('journey_id', $j->id)->count(), 'tasks' => DB::table('talent_onboarding_tasks')->where('journey_id', $j->id)->count()];
        }
        $ledger = DB::table('g2g_event_delivery as d')->join('g2g_event as e', 'e.id', '=', 'd.event_id')->whereIn('e.sub_institute_id', SENT)->where('d.consumer', OnboardingLauncher::CONSUMER)
            ->orderBy('d.event_id')->get(['d.event_id', 'd.status', 'd.attempts', 'd.last_error'])->map(fn ($r) => (array) $r)->all();
        echo json_encode(['journeys' => $out, 'reactor_ledger' => $ledger, 'started_events' => DB::table('g2g_event')->whereIn('sub_institute_id', SENT)->where('type', 'onboarding.journey_started')->count()]), "\n";
        break;

    case 'runs':
        // the runs of one workflow of a sentinel organisation, oldest first: id, status, the event that started it
        $rows = DB::table('g2g_automation_run')->where('automation_id', (int) ($argv[2] ?? 0))->whereIn('sub_institute_id', SENT)->orderBy('id')->get(['id', 'status', 'event_id']);
        echo json_encode($rows->map(fn ($r) => ['id' => (int) $r->id, 'status' => $r->status, 'event_id' => $r->event_id === null ? null : (int) $r->event_id])->all()), "
";
        break;

    case 'clean':
        $out = [];
        // children before parents; every delete is limited to the sentinel organisations
        foreach (['talent_onboarding_journey_stages', 'talent_onboarding_tasks', 'talent_onboarding_documents', 'talent_onboarding_activity_log', 'talent_onboarding_journeys'] as $table) {
            $out[$table] = DB::table($table)->whereIn('sub_institute_id', SENT)->delete();
        }
        if ($manifest !== null) {
            foreach (['acceptances' => 'talent_offer_acceptances', 'offers' => 'talent_offers', 'applications' => 'talent_job_applications', 'postings' => 'talent_job_postings'] as $key => $table) {
                $out[$table] = $manifest['ids'][$key] === [] ? 0 : DB::table($table)->whereIn('id', $manifest['ids'][$key])->whereIn('sub_institute_id', SENT)->delete();
            }
            unlink($manifestFile);
        }
        echo json_encode(['cleaned' => $out]), "\n";
        $left = [];
        foreach (['talent_onboarding_journeys', 'talent_onboarding_journey_stages', 'talent_onboarding_tasks', 'talent_onboarding_activity_log', 'talent_offers', 'talent_job_applications', 'talent_offer_acceptances', 'talent_job_postings'] as $table) {
            $left[$table] = DB::table($table)->whereIn('sub_institute_id', SENT)->count();
        }
        echo json_encode(['left_for_sentinels' => $left]), "\n";
        break;

    default:
        fwrite(STDERR, "usage: e2e_onboarding_db.php seed|hire|reactor|state|clean\n");
        exit(2);
}
