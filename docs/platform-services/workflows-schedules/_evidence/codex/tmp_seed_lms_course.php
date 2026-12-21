<?php
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$tenant = 99201;
$adminId = (int) DB::table('tbluser')->where('user_name', 'wf_e2e_a_admin')->where('sub_institute_id', $tenant)->value('id');
if ($adminId <= 0) {
    fwrite(STDERR, "sentinel admin is missing\n");
    exit(3);
}
if (DB::table('sub_std_map')->where('sub_institute_id', $tenant)->exists()) {
    fwrite(STDERR, "refusing to add a second sentinel LMS course\n");
    exit(2);
}

$id = DB::table('sub_std_map')->insertGetId([
    'subject_id' => 1,
    'standard_id' => 1,
    'allow_grades' => 'No',
    'elective_subject' => 'No',
    'add_content' => 'chapterwise',
    'allow_content' => 'Yes',
    'subject_category' => 'Technical',
    'sort_order' => 1,
    'display_name' => 'WF LMS Sentinel Course',
    'sub_institute_id' => $tenant,
    'status' => 1,
    'created_by' => $adminId,
    'created_at' => now(),
    'content_version' => 1,
]);

echo json_encode(['status' => 'seeded', 'course_id' => $id, 'tenant' => $tenant, 'display_name' => 'WF LMS Sentinel Course']), "\n";
