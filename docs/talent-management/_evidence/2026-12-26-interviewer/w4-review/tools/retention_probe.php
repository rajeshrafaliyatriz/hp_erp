<?php
/**
 * Lead's real-MariaDB check of the retention command (28 Dec 2026). Runs ONLY against the local clone, on rows it makes itself and finds again ONLY by the ids it wrote to its own file.
 * usage: php retention_probe.php seed | show | cleanup   (cwd = the scratch back-end tree)
 */
$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Talent\ResumeStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

if (DB::connection()->getDatabaseName() !== 'hp_erp_e2e' || (string) config('database.connections.' . config('database.default') . '.port') !== '3307') {
    fwrite(STDERR, "NOT the local clone: stopping\n");
    exit(2);
}

$mode = $argv[1] ?? 'show';
$tenant = 6;
$file = __DIR__ . '/retention_probe_ids.json';
$ids = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

if ($mode === 'seed') {
    $closed = DB::table('talent_job_postings')->insertGetId(['title' => 'ZZ retention probe (closed)', 'status' => 'Closed', 'deadline' => '2024-01-01', 'sub_institute_id' => $tenant, 'created_at' => '2023-12-01 10:00:00', 'updated_at' => '2024-01-15 10:00:00']);
    $recent = DB::table('talent_job_postings')->insertGetId(['title' => 'ZZ retention probe (closed last month)', 'status' => 'Closed', 'deadline' => '2026-11-01', 'sub_institute_id' => $tenant, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-11-20 10:00:00']);

    $make = function (string $first, int $job, int $consent, string $status) use ($tenant) {
        $tmp = sys_get_temp_dir() . '/zz-retention-probe-cv.pdf';
        file_put_contents($tmp, "%PDF-1.4 zz retention probe $first\n");
        $url = app(ResumeStore::class)->put(new UploadedFile($tmp, 'cv.pdf', 'application/pdf', null, true), $tenant, ['Zzret', $first]);
        $email = 'zz-ret-' . strtolower($first) . '@example.invalid';
        $person = DB::table('talent_candidates')->insertGetId([
            'sub_institute_id' => $tenant, 'syear' => '2026', 'email' => $email, 'email_key' => hash('sha256', $email), 'first_name' => 'Zzret' . $first, 'last_name' => 'Probe', 'mobile' => '9000000002',
            'resume_path' => $url, 'consent_to_retain' => $consent, 'source' => 'careers', 'applications_count' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $app = DB::table('talent_job_applications')->insertGetId([
            'job_id' => $job, 'candidate_id' => $person, 'first_name' => 'Zzret' . $first, 'last_name' => 'Probe', 'email' => $email, 'mobile' => '9000000002', 'resume_path' => $url,
            'applied_date' => now(), 'status' => $status, 'sub_institute_id' => $tenant, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['app' => $app, 'person' => $person];
    };

    $rows = [
        'old_no_consent' => $make('Old', $closed, 0, 'Rejected'),
        'old_consent' => $make('Kept', $closed, 1, 'Rejected'),
        'old_hired' => $make('Hired', $closed, 0, 'Hired'),
        'recent' => $make('Recent', $recent, 0, 'Rejected'),
        'active' => $make('Active', 382, 0, 'Rejected'),
    ];

    file_put_contents($file, json_encode(['postings' => [$closed, $recent], 'rows' => $rows]));
    echo json_encode(['postings' => [$closed, $recent], 'rows' => $rows]) . "\n";
    exit(0);
}

if ($ids === null) {
    echo "no probe rows\n";
    exit(0);
}

$appIds = array_map(fn ($r) => $r['app'], $ids['rows']);

if ($mode === 'show') {
    foreach ($ids['rows'] as $name => $r) {
        $a = DB::table('talent_job_applications')->where('id', $r['app'])->first(['id', 'first_name', 'last_name', 'email', 'resume_path', 'erased_at', 'status']);
        $p = DB::table('talent_candidates')->where('id', $r['person'])->first(['first_name', 'consent_to_retain', 'deleted_at']);
        $key = ResumeStore::keyOf($a->resume_path ?? null);
        echo str_pad($name, 16) . ' app ' . $a->id . ' first=' . $a->first_name . ' erased_at=' . ($a->erased_at ?? 'null') . ' resume=' . ($a->resume_path ? 'kept' : 'null') . ' person=' . $p->first_name . ' deleted=' . ($p->deleted_at ?? 'null') . "\n";
    }
    $audit = DB::table('g2g_event')->where('type', 'recruitment.candidate_erased')->whereIn('entity_id', $appIds)->orderBy('id')->get(['entity_id', 'summary']);
    foreach ($audit as $line) {
        echo 'audit ' . $line->entity_id . ': ' . $line->summary . "\n";
    }
    exit(0);
}

if ($mode === 'cleanup') {
    DB::table('talent_job_applications')->whereIn('id', $appIds)->delete();
    DB::table('talent_candidates')->whereIn('id', array_map(fn ($r) => $r['person'], $ids['rows']))->delete();
    DB::table('talent_job_postings')->whereIn('id', $ids['postings'])->delete();
    unlink($file);
    echo "cleaned\n";
}
