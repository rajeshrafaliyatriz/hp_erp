<?php
// READ-ONLY: replicate CourseAssessmentGate::assess() set-wise. For every active course WITH lessons, why can / can't a learner certify?
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$out = [];
foreach (['live', 'mysql'] as $c) {
    $db = DB::connection($c);
    $courses = $db->select("SELECT s.id, s.sub_institute_id t FROM sub_std_map s WHERE s.deleted_at IS NULL AND s.status=1 AND EXISTS (SELECT 1 FROM content_master m WHERE m.subject_id=s.id AND m.deleted_at IS NULL)");
    $reasons = ['valid' => 0, 'no_paper' => 0, 'hidden' => 0, 'no_questions' => 0, 'no_pass_mark' => 0, 'other_organisation' => 0];
    foreach ($courses as $co) {
        $paper = $db->selectOne("SELECT id, show_hide, question_ids FROM question_paper WHERE subject_id=? AND sub_institute_id=? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1", [$co->id, $co->t]);
        if (!$paper) {
            $else = $db->selectOne("SELECT 1 x FROM question_paper WHERE subject_id=? AND sub_institute_id<>? AND deleted_at IS NULL LIMIT 1", [$co->id, $co->t]);
            $reasons[$else ? 'other_organisation' : 'no_paper']++;
            continue;
        }
        $pm = $db->selectOne("SELECT passing_score FROM lms_course_settings WHERE course_id=? LIMIT 1", [$co->id]);
        $pass = ($pm && (int)$pm->passing_score > 0);
        if ((int)$paper->show_hide !== 1) { $reasons['hidden']++; continue; }
        $ids = array_values(array_unique(array_filter(array_map('intval', array_map('trim', explode(',', (string)$paper->question_ids))))));
        $live = 0;
        if ($ids) { $in = implode(',', $ids); $live = (int)$db->selectOne("SELECT COUNT(*) n FROM lms_question_master WHERE id IN ($in) AND sub_institute_id=? AND deleted_at IS NULL", [$co->t])->n; }
        if ($live < 1) { $reasons['no_questions']++; continue; }
        if (!$pass) { $reasons['no_pass_mark']++; continue; }
        $reasons['valid']++;
    }
    $out[$c] = ['active_courses_with_lessons' => count($courses), 'assessment_state' => $reasons];
    echo "$c: courses with lessons = " . count($courses) . "  " . json_encode($reasons) . "\n";
}
file_put_contents(__DIR__ . '/../db-assessment-validity.json', json_encode($out, JSON_PRETTY_PRINT));
