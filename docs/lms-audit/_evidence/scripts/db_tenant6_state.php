<?php
// READ-ONLY: what is wrong in tenant 6 specifically (D4: repair authorised on db3, tenant 6 only)
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$T = 6;
foreach (['live', 'mysql'] as $c) {
    $db = DB::connection($c);
    $q = fn($sql, $b = []) => $db->selectOne($sql, $b);
    $out = [];
    $out['courses_active'] = $q("SELECT COUNT(*) n FROM sub_std_map WHERE sub_institute_id=? AND deleted_at IS NULL AND status=1", [$T])->n;
    $out['courses_zero_lessons'] = $q("SELECT COUNT(*) n FROM sub_std_map s WHERE s.sub_institute_id=? AND s.deleted_at IS NULL AND s.status=1 AND NOT EXISTS (SELECT 1 FROM content_master m WHERE m.subject_id=s.id AND m.deleted_at IS NULL)", [$T])->n;
    $out['enrolments'] = $q("SELECT COUNT(*) n FROM lms_course_enroll WHERE sub_institute_id=? AND deleted_at IS NULL", [$T])->n;
    $out['enrolments_by_status'] = array_map(fn($r)=>[$r->status,$r->n], $db->select("SELECT status, COUNT(*) n FROM lms_course_enroll WHERE sub_institute_id=? AND deleted_at IS NULL GROUP BY status", [$T]));
    $out['completed_without_any_progress'] = $q("SELECT COUNT(*) n FROM lms_course_enroll e WHERE e.sub_institute_id=? AND e.deleted_at IS NULL AND e.status='completed' AND NOT EXISTS (SELECT 1 FROM lms_content_progress p WHERE p.user_id=e.user_id AND p.course_id=e.course_id AND p.deleted_at IS NULL)", [$T])->n;
    $out['duplicate_user_course'] = $q("SELECT COUNT(*) n FROM (SELECT user_id, course_id FROM lms_course_enroll WHERE sub_institute_id=? AND deleted_at IS NULL GROUP BY user_id, course_id HAVING COUNT(*)>1) d", [$T])->n;
    $out['enrol_on_deleted_course'] = $q("SELECT COUNT(*) n FROM lms_course_enroll e JOIN sub_std_map s ON s.id=e.course_id WHERE e.sub_institute_id=? AND e.deleted_at IS NULL AND s.deleted_at IS NOT NULL", [$T])->n;
    $out['progress_on_deleted_lessons'] = $q("SELECT COUNT(*) n FROM lms_content_progress p JOIN content_master m ON m.id=p.content_id JOIN sub_std_map s ON s.id=p.course_id WHERE s.sub_institute_id=? AND p.deleted_at IS NULL AND m.deleted_at IS NOT NULL", [$T])->n;
    $out['assignments'] = $q("SELECT COUNT(*) n FROM lms_assignments WHERE sub_institute_id=? AND deleted_at IS NULL", [$T])->n;
    $out['assignment_vs_enrolment_mismatch'] = $q("SELECT COUNT(*) n FROM lms_assignments a JOIN lms_course_enroll e ON e.user_id=a.user_id AND e.course_id=a.course_id AND e.deleted_at IS NULL WHERE a.sub_institute_id=? AND a.deleted_at IS NULL AND ((a.status='Completed' AND e.status<>'completed') OR (a.status='In Progress' AND e.status='enrolled'))", [$T])->n;
    $out['assignment_without_enrolment'] = $q("SELECT COUNT(*) n FROM lms_assignments a LEFT JOIN lms_course_enroll e ON e.user_id=a.user_id AND e.course_id=a.course_id AND e.deleted_at IS NULL WHERE a.sub_institute_id=? AND a.deleted_at IS NULL AND a.approval_status='approved' AND e.id IS NULL", [$T])->n;
    $out['assignments_overdue_open'] = $q("SELECT COUNT(*) n FROM lms_assignments WHERE sub_institute_id=? AND deleted_at IS NULL AND due_date < CURDATE() AND status NOT IN ('Completed','Overdue')", [$T])->n;
    $out['stale_competency_map'] = $q("SELECT COUNT(*) n FROM course_competency_map m LEFT JOIN sub_std_map s ON s.id=m.course_id WHERE (s.sub_institute_id=? OR m.sub_institute_id=?) AND (s.id IS NULL OR s.deleted_at IS NOT NULL)", [$T, $T])->n;
    $out['certificates'] = $q("SELECT COUNT(*) n FROM lms_certificates WHERE sub_institute_id=? AND deleted_at IS NULL", [$T])->n;
    $out['sessions_without_course'] = $q("SELECT COUNT(*) n FROM lms_virtual_classroom WHERE sub_institute_id=? AND deleted_at IS NULL AND (course_id IS NULL OR course_id=0)", [$T])->n;
    echo "== $c tenant $T\n" . json_encode($out, JSON_PRETTY_PRINT) . "\n";
}
