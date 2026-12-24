<?php
/**
 * MASTER SETUP > Hiring stages: the talent rows the end-to-end proof reads, written into ONE sentinel organisation of ms_sentinel_seed.php. DEV database only.
 *
 *   php Docs/platform-services/master-setup/_evidence/e2e/ms_hiring_stages_seed.php <sentinel organisation id>            # dry run: says what it would write
 *   php Docs/platform-services/master-setup/_evidence/e2e/ms_hiring_stages_seed.php <sentinel organisation id> --apply    # writes
 *
 * One job posting and fourteen applications, one or more in each of the nine stored statuses, and ONE candidate tracking link (for a Shortlisted application). The link's raw token goes
 * to D:/dev/ms-sessions/hiring_stages.json (outside the repository, never printed). Every row carries the sentinel organisation's own `sub_institute_id`, so ms_sentinel_cleanup.php (which
 * sweeps every table with that column) removes all of it again; nothing here needs its own cleanup.
 *
 * Refuses: the deployed database or production; an organisation that is not in ms_sentinel_manifest.json and still named "MS TEST ORG ..."; a second run into the same organisation.
 * Nothing here sends a message: the applications are rows, the link is a hash.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Talent\ApplicationTrackingService;
use Illuminate\Support\Facades\DB;

const BLOCKED_HOSTS = ['128.199.17.97'];
const TOKEN_FILE = 'D:/dev/ms-sessions/hiring_stages.json';

/** status => how many applications in it. The expected counts per stage are derived from `HiringStages::STATUS_STAGE`: Applied 3, Screened 3, Assessment 1, Interview 2, Offer 1, Hired 3, Rejected 1. */
const COUNTS = ['Pending Review' => 3, 'Under Review' => 1, 'Shortlisted' => 2, 'Assessment' => 1, 'Interview Scheduled' => 2, 'Offered' => 1, 'Hired' => 2, 'Rejected' => 1, 'Completed' => 1];

$tenant = (int) ($argv[1] ?? 0);
$apply = in_array('--apply', $argv, true);

$host = (string) config('database.connections.' . config('database.default') . '.host', '');
if (in_array($host, BLOCKED_HOSTS, true) || app()->environment('production')) {
    fwrite(STDERR, "refusing: this is the deployed database or a production environment (host $host)\n");
    exit(2);
}

$manifest = json_decode((string) @file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true);
$known = array_map('intval', $manifest['organisations'] ?? []);
if ($tenant <= 0 || ! in_array($tenant, $known, true)) {
    fwrite(STDERR, "refusing: give the id of an organisation of ms_sentinel_seed.php (in ms_sentinel_manifest.json)\n");
    exit(2);
}
if (! DB::table('school_setup')->where('id', $tenant)->where('SchoolName', 'like', 'MS TEST ORG %')->exists()) {
    fwrite(STDERR, "refusing: organisation $tenant is not named MS TEST ORG ...\n");
    exit(2);
}
if (DB::table('talent_job_postings')->where('sub_institute_id', $tenant)->exists()) {
    fwrite(STDERR, "refusing: organisation $tenant already has talent rows (clean up first)\n");
    exit(2);
}

$total = array_sum(COUNTS);
echo "organisation $tenant: would write 1 job posting, $total applications (" . json_encode(COUNTS) . ") and 1 tracking link\n";
if (! $apply) {
    echo "DRY RUN: nothing written (add --apply)\n";
    exit(0);
}

$now = now();
$jobId = (int) DB::table('talent_job_postings')->insertGetId([
    'sub_institute_id' => $tenant, 'title' => 'MS proof Accountant', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
]);

$shortlisted = null;
$n = 0;
foreach (COUNTS as $status => $howMany) {
    for ($i = 0; $i < $howMany; $i++) {
        $n++;
        $id = (int) DB::table('talent_job_applications')->insertGetId([
            'job_id' => $jobId, 'first_name' => 'Proof' . $n, 'last_name' => 'Candidate', 'email' => 'proof' . $n . '@candidates.invalid', 'status' => $status,
            'sub_institute_id' => $tenant, 'applied_date' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($status === 'Shortlisted' && $shortlisted === null) {
            $shortlisted = $id;
        }
    }
}

$link = app(ApplicationTrackingService::class)->mint((int) $shortlisted, $tenant, null, null);
@mkdir(dirname(TOKEN_FILE), 0777, true);
file_put_contents(TOKEN_FILE, json_encode(['tenant' => $tenant, 'job_id' => $jobId, 'shortlisted_application' => $shortlisted, 'tracking_token' => $link['token']]));

echo "written: job $jobId, $n applications, the link of application $shortlisted (token in " . TOKEN_FILE . ")\n";
echo "expected per stage: " . json_encode(['applied' => 3, 'screened' => 3, 'assessment' => 1, 'interview' => 2, 'offer' => 1, 'hired' => 3, 'rejected' => 1]) . "\n";
