<?php
// READ-ONLY: do the Assignments screen (lms_assignments) and My Learning (lms_course_enroll) tell the same story?
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$out = [];
foreach (['live', 'mysql'] as $c) {
    $q = fn($sql) => array_map(fn($r) => (array)$r, DB::connection($c)->select($sql));
    $o = [];
    $o['assignment_status_vs_enrolment_status'] = $q("SELECT a.status AS assignment_status, e.status AS enrolment_status, COUNT(*) n FROM lms_assignments a LEFT JOIN lms_course_enroll e ON e.user_id=a.user_id AND e.course_id=a.course_id AND e.deleted_at IS NULL WHERE a.deleted_at IS NULL GROUP BY a.status, e.status ORDER BY n DESC");
    $o['assignment_progress_buckets'] = $q("SELECT CASE WHEN progress IS NULL THEN 'null' WHEN progress=0 THEN '0' WHEN progress<100 THEN '1-99' ELSE '100' END AS bucket, COUNT(*) n FROM lms_assignments WHERE deleted_at IS NULL GROUP BY bucket");
    $o['assignment_overdue_still_open'] = $q("SELECT COUNT(*) n FROM lms_assignments WHERE deleted_at IS NULL AND due_date IS NOT NULL AND due_date < CURDATE() AND (status IS NULL OR status NOT IN ('Completed','completed'))");
    $o['assignments_by_source'] = $q("SELECT source, assignment_type, COUNT(*) n FROM lms_assignments WHERE deleted_at IS NULL GROUP BY source, assignment_type");
    $out[$c] = $o;
    echo "\n== $c\n";
    foreach ($o as $k => $v) echo "$k: " . json_encode($v) . "\n";
}
file_put_contents(__DIR__ . '/../db-two-screens-disagree.json', json_encode($out, JSON_PRETTY_PRINT));
