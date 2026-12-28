<?php
/**
 * Lead's real-MariaDB check of the erasure (28 Dec 2026). Runs ONLY against the local clone (the env of smoke_env.sh), on ONE synthetic application it makes itself
 * (e-mail zz-erase-probe@example.invalid, tenant 6). usage: php erase_probe.php seed | show | cleanup   (cwd = the scratch back-end tree)
 */
$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Talent\ResumeStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

$mode = $argv[1] ?? 'show';
$tenant = 6;
$email = 'zz-erase-probe@example.invalid';

if (DB::connection()->getDatabaseName() !== 'hp_erp_e2e' || (string) config('database.connections.' . config('database.default') . '.port') !== '3307') {
    fwrite(STDERR, "NOT the local clone: stopping\n");
    exit(2);
}

// the probe is found ONLY by the id it wrote to its own file (a lookup by a shared field once deleted a smoke fixture of the clone)
$idFile = __DIR__ . '/erase_probe_id.txt';
$find = fn () => is_file($idFile) ? DB::table('talent_job_applications')->where('sub_institute_id', $tenant)->where('id', (int) trim((string) file_get_contents($idFile)))->first() : null;

if ($mode === 'seed') {
    $tmp = sys_get_temp_dir() . '/zz-erase-probe-cv.pdf';
    file_put_contents($tmp, "%PDF-1.4 zz erase probe resume of Zzprobe Person\n");
    $upload = new UploadedFile($tmp, 'cv.pdf', 'application/pdf', null, true);
    $url = app(ResumeStore::class)->put($upload, $tenant, ['Zzprobe', 'Erase', 'Person']);

    $person = DB::table('talent_candidates')->insertGetId([
        'sub_institute_id' => $tenant, 'syear' => '2026', 'email' => $email, 'email_key' => hash('sha256', $email), 'first_name' => 'Zzprobe', 'middle_name' => 'Erase', 'last_name' => 'Person',
        'mobile' => '9000000001', 'current_location' => 'Probeville', 'experience' => '3 years', 'education' => 'B.Sc', 'expected_salary' => 500000, 'skills' => 'zz-skill', 'certifications' => 'zz-cert',
        'resume_path' => $url, 'consent_to_retain' => 0, 'source' => 'careers', 'applications_count' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $id = DB::table('talent_job_applications')->insertGetId([
        'job_id' => 382, 'candidate_id' => $person, 'first_name' => 'Zzprobe', 'middle_name' => 'Erase', 'last_name' => 'Person', 'email' => $email, 'mobile' => '9000000001',
        'current_location' => 'Probeville', 'experience' => '3 years', 'education' => 'B.Sc', 'expected_salary' => 500000, 'skills' => 'zz-skill', 'certifications' => 'zz-cert',
        'resume_path' => $url, 'applied_date' => now(), 'status' => 'Rejected', 'sub_institute_id' => $tenant, 'shortlist_reason' => 'Zzprobe Person is fine',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    DB::table('talent_evaluation_form')->insert([
        'candidate_id' => $id, 'sub_institute_id' => $tenant, 'additional_comments' => 'zz comment about Zzprobe', 'key_strengths' => 'zz strengths', 'areas_of_concern' => 'zz concern', 'notes' => 'zz notes',
        'evaluation_criteria' => json_encode([['key' => 'a', 'name' => 'Role knowledge', 'level' => 3, 'note' => 'zz note about Zzprobe']]), 'recommendation' => 'yes', 'status' => 'submitted', 'created_at' => now(), 'updated_at' => now(),
    ]);

    file_put_contents($idFile, (string) $id);
    echo "seeded application $id, person $person\n";
    echo 'resume key exists in the store: ' . (ResumeStore::keyOf($url) && app(ResumeStore::class)->exists(ResumeStore::keyOf($url)) ? 'yes' : 'NO') . "\n";
    echo 'file name has the random end: ' . (preg_match('/^resume_6_Zzprobe_Erase_Person_[a-z0-9]{8}\.pdf$/', basename(ResumeStore::keyOf($url))) === 1 ? 'yes' : 'NO (' . basename((string) ResumeStore::keyOf($url)) . ')') . "\n";
    exit(0);
}

$row = $find();

if ($mode === 'show') {
    if (! $row) {
        echo "no probe application\n";
        exit(0);
    }
    $person = DB::table('talent_candidates')->where('id', $row->candidate_id)->first();
    $card = DB::table('talent_evaluation_form')->where('candidate_id', $row->id)->first();
    $key = ResumeStore::keyOf($row->resume_path ?? null);
    $audit = DB::table('g2g_event')->where('type', 'recruitment.candidate_erased')->where('entity_id', $row->id)->orderByDesc('id')->first(['type', 'entity_type', 'entity_id', 'actor_label', 'subject_label', 'summary', 'payload']);
    echo json_encode(['audit_line' => $audit, 'application' => collect((array) $row)->only(['id', 'first_name', 'middle_name', 'last_name', 'email', 'mobile', 'expected_salary', 'resume_path', 'status', 'shortlist_reason', 'erased_at'])->all(),
        'person' => $person ? collect((array) $person)->only(['id', 'first_name', 'last_name', 'email', 'email_key', 'resume_path', 'consent_to_retain', 'deleted_at'])->all() : null,
        'scorecard' => $card ? collect((array) $card)->only(['additional_comments', 'key_strengths', 'areas_of_concern', 'notes', 'evaluation_criteria', 'recommendation'])->all() : null,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

if ($mode === 'cleanup') {
    if ($row) {
        DB::table('talent_evaluation_form')->where('candidate_id', $row->id)->delete();
        DB::table('talent_job_applications')->where('id', $row->id)->delete();
        if ($row->candidate_id) {
            DB::table('talent_candidates')->where('id', $row->candidate_id)->delete();
        }
    }
    DB::table('talent_candidates')->where('email', $email)->delete();
    if (is_file($idFile)) {
        unlink($idFile);
    }
    echo "cleaned\n";
    exit(0);
}
