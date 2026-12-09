<?php
// READ-ONLY Phase 0 capture. Only SHOW / SELECT statements are issued (guarded below).
// Usage: php Docs/lms-audit/_evidence/scripts/db_capture.php
// Writes Docs/lms-audit/_evidence/db-<connection>.json, db-<connection>-schema.sql, db-diff.txt
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$OUT = realpath(__DIR__ . '/..');

$core = ['sub_std_map', 'chapter_master', 'content_master', 'lms_course_settings', 'lms_course_prerequisites',
    'course_jobrole_map', 'course_competency_map', 'question_paper', 'lms_course_enroll', 'lms_assignments',
    'lms_content_progress', 'lms_quiz_attempt', 'lms_quiz_response', 'lms_certificates', 'lms_virtual_classroom',
    'lms_session_registrations', 'lms_course_alerts', 'lms_course_competency_effectiveness', 'lms_user_achievement',
    'lms_achievements', 'lms_content_notes', 'lms_course_discussions', 'lms_course_discussion_replies', 'lms_trainers',
    'lms_vendors', 'lms_integrations', 'ai_course_outlines', 'g2g_simulation', 'g2g_simulation_version',
    'g2g_simulation_tenant', 'g2g_simulation_progress', 'g2g_simulation_asset', 'capability_course_requests',
    'capability_course_request_subjects', 'suggested_course', 'g2g_event', 'g2g_event_delivery',
    's_competency_certifications', 's_competency_certification_requirements', 'certification_competency_map',
    'certification_type', 'tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'tblindividual_rights', 'tbluserprofilemaster'];

function ro(string $sql): string {
    if (!preg_match('/^\s*(SELECT|SHOW)\b/i', $sql)) {
        throw new RuntimeException('read-only guard refused: ' . substr($sql, 0, 60));
    }
    return $sql;
}
function q(string $c, string $sql): array {
    try {
        return array_map(fn($r) => (array)$r, DB::connection($c)->select(ro($sql)));
    } catch (Throwable $e) {
        return [['ERROR' => substr($e->getMessage(), 0, 200)]];
    }
}
function one(string $c, string $sql) {
    $r = q($c, $sql);
    return $r[0] ?? null;
}

$allCols = [];
$allMig = [];
foreach (['mysql', 'live'] as $c) {
    $R = ['connection' => $c, 'captured_at' => date('c')];
    $R['server'] = one($c, 'SELECT version() AS version, database() AS db, @@hostname AS host');

    // 1. schema
    $sql = "-- SHOW CREATE TABLE on connection $c, captured " . date('c') . "\n\n";
    $cols = [];
    foreach ($core as $t) {
        $cr = q($c, "SHOW CREATE TABLE `$t`");
        $sql .= ($cr[0]['Create Table'] ?? ('-- ' . $t . ' ' . json_encode($cr))) . ";\n\n";
        foreach (q($c, "SHOW COLUMNS FROM `$t`") as $col) {
            if (isset($col['Field'])) {
                $cols[$t][$col['Field']] = $col['Type'] . '|' . $col['Null'] . '|' . ($col['Default'] ?? 'NULL');
            }
        }
    }
    file_put_contents("$OUT/db-$c-schema.sql", $sql);
    $allCols[$c] = $cols;

    // 2. menu subtree
    $menu = q($c, "SELECT id,menu_name,parent_id,level,page_type,access_link,icon,status,sort_order,sub_institute_id,menu_type,deleted_at FROM tblmenumaster_g2g WHERE deleted_at IS NULL OR deleted_at IS NOT NULL ORDER BY parent_id, sort_order, id");
    $byId = [];
    foreach ($menu as $m) { $byId[$m['id']] = $m; }
    $kids = [];
    foreach ($menu as $m) { $kids[$m['parent_id']][] = $m['id']; }
    $roots = [];
    foreach ($menu as $m) {
        if (preg_match('#^/module/lms/?$#', (string)$m['access_link']) || strcasecmp((string)$m['menu_name'], 'LMS') === 0 && (int)$m['parent_id'] === 0) {
            $roots[] = $m['id'];
        }
    }
    $sub = [];
    $stack = $roots;
    while ($stack) {
        $id = array_pop($stack);
        if (isset($sub[$id])) continue;
        $sub[$id] = true;
        foreach ($kids[$id] ?? [] as $k) $stack[] = $k;
    }
    foreach ($menu as $m) {
        if (stripos((string)$m['access_link'], 'lms') !== false || in_array((int)$m['id'], [125, 151, 152, 153], true)) {
            $sub[$m['id']] = true;
        }
    }
    $R['menu_roots'] = $roots;
    $R['menu_lms_rows'] = array_values(array_filter($menu, fn($m) => isset($sub[$m['id']])));
    $R['menu_total_rows'] = count($menu);

    // 3. rights aggregated by profile NAME (names repeat per tenant; never scope on sub_institute_id)
    $ids = implode(',', array_map('intval', array_keys($sub))) ?: '0';
    $R['rights_by_profile_name'] = q($c, "SELECT r.menu_id, p.name AS profile_name, p.role_key, COUNT(DISTINCT r.profile_id) AS profiles_with_row, SUM(r.can_view=1) AS view_allow, SUM(r.right_view='deny') AS view_deny, SUM(r.can_add=1) AS can_add, SUM(r.can_edit=1) AS can_edit, SUM(r.can_delete=1) AS can_delete FROM tblgroupwise_rights_g2g r JOIN tbluserprofilemaster p ON p.id=r.profile_id AND p.deleted_at IS NULL WHERE r.menu_id IN ($ids) GROUP BY r.menu_id, p.name, p.role_key ORDER BY r.menu_id, p.name");
    $R['profiles_by_role_key'] = q($c, "SELECT COALESCE(role_key,'(NULL)') AS role_key, COUNT(*) AS profiles FROM tbluserprofilemaster WHERE deleted_at IS NULL AND status=1 GROUP BY role_key ORDER BY profiles DESC");
    $R['individual_rights_on_lms_menus'] = q($c, "SELECT menu_id, COUNT(*) AS rows_total, SUM(can_view=1) AS view_allow, SUM(right_view='deny') AS view_deny FROM tblindividual_rights WHERE deleted_at IS NULL AND menu_id IN ($ids) GROUP BY menu_id ORDER BY menu_id");

    // 4. counts
    $cnt = [];
    foreach ($core as $t) {
        if (in_array($t, ['tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'tblindividual_rights', 'tbluserprofilemaster'], true)) continue;
        $has = isset($cols[$t]['deleted_at']);
        $row = ['total' => (one($c, "SELECT COUNT(*) n FROM `$t`")['n'] ?? 'ERR')];
        if ($has) $row['not_deleted'] = (one($c, "SELECT COUNT(*) n FROM `$t` WHERE deleted_at IS NULL")['n'] ?? 'ERR');
        $cnt[$t] = $row;
    }
    $R['counts'] = $cnt;
    $R['enroll_by_status'] = q($c, "SELECT status, COUNT(*) n FROM lms_course_enroll WHERE deleted_at IS NULL GROUP BY status");
    $R['enroll_by_tenant_top'] = q($c, "SELECT sub_institute_id, COUNT(*) n FROM lms_course_enroll WHERE deleted_at IS NULL GROUP BY sub_institute_id ORDER BY n DESC LIMIT 10");
    $R['assignments_by_status'] = q($c, "SELECT status, approval_status, source, COUNT(*) n FROM lms_assignments WHERE deleted_at IS NULL GROUP BY status, approval_status, source ORDER BY n DESC");
    $R['quiz_attempts_by_status'] = q($c, "SELECT status, passed, COUNT(*) n FROM lms_quiz_attempt WHERE deleted_at IS NULL GROUP BY status, passed");
    $R['certificates_by_status'] = q($c, "SELECT status, COUNT(*) n FROM lms_certificates WHERE deleted_at IS NULL GROUP BY status");
    $R['sessions_registrations'] = q($c, "SELECT status, COUNT(*) n FROM lms_session_registrations WHERE deleted_at IS NULL GROUP BY status");
    $R['course_status'] = q($c, "SELECT status, COUNT(*) n FROM sub_std_map WHERE deleted_at IS NULL GROUP BY status");

    // 5. orphan / invariant checks (each expected 0 unless noted)
    $inv = [];
    $inv['enrol_course_missing_or_deleted'] = one($c, "SELECT COUNT(*) n FROM lms_course_enroll e LEFT JOIN sub_std_map s ON s.id=e.course_id WHERE e.deleted_at IS NULL AND (s.id IS NULL OR s.deleted_at IS NOT NULL)");
    $inv['enrol_foreign_tenant'] = one($c, "SELECT COUNT(*) n FROM lms_course_enroll e JOIN sub_std_map s ON s.id=e.course_id WHERE e.deleted_at IS NULL AND s.deleted_at IS NULL AND e.sub_institute_id IS NOT NULL AND s.sub_institute_id IS NOT NULL AND e.sub_institute_id <> s.sub_institute_id");
    $inv['enrol_duplicate_user_course'] = one($c, "SELECT COUNT(*) n FROM (SELECT user_id, course_id FROM lms_course_enroll WHERE deleted_at IS NULL GROUP BY user_id, course_id HAVING COUNT(*)>1) d");
    $inv['enrol_user_missing'] = one($c, "SELECT COUNT(*) n FROM lms_course_enroll e LEFT JOIN tbluser u ON u.id=e.user_id WHERE e.deleted_at IS NULL AND u.id IS NULL");
    $inv['assignment_without_enrolment'] = one($c, "SELECT COUNT(*) n FROM lms_assignments a LEFT JOIN lms_course_enroll e ON e.user_id=a.user_id AND e.course_id=a.course_id AND e.deleted_at IS NULL WHERE a.deleted_at IS NULL AND a.approval_status='approved' AND e.id IS NULL");
    $inv['assignment_course_missing_or_deleted'] = one($c, "SELECT COUNT(*) n FROM lms_assignments a LEFT JOIN sub_std_map s ON s.id=a.course_id WHERE a.deleted_at IS NULL AND (s.id IS NULL OR s.deleted_at IS NOT NULL)");
    $inv['completed_enrolment_without_any_progress_row'] = one($c, "SELECT COUNT(*) n FROM lms_course_enroll e WHERE e.deleted_at IS NULL AND e.status='completed' AND NOT EXISTS (SELECT 1 FROM lms_content_progress p WHERE p.user_id=e.user_id AND p.course_id=e.course_id AND p.deleted_at IS NULL)");
    $inv['progress_row_content_missing_or_deleted'] = one($c, "SELECT COUNT(*) n FROM lms_content_progress p LEFT JOIN content_master m ON m.id=p.content_id WHERE p.deleted_at IS NULL AND (m.id IS NULL OR m.deleted_at IS NOT NULL)");
    $inv['progress_row_course_mismatch'] = one($c, "SELECT COUNT(*) n FROM lms_content_progress p JOIN content_master m ON m.id=p.content_id WHERE p.deleted_at IS NULL AND m.subject_id <> p.course_id");
    $inv['certificate_without_completed_enrolment'] = one($c, "SELECT COUNT(*) n FROM lms_certificates c LEFT JOIN lms_course_enroll e ON e.user_id=c.user_id AND e.course_id=c.course_id AND e.deleted_at IS NULL AND e.status='completed' WHERE c.deleted_at IS NULL AND c.status<>'superseded' AND e.id IS NULL");
    $inv['active_courses_with_zero_lessons'] = one($c, "SELECT COUNT(*) n FROM sub_std_map s WHERE s.deleted_at IS NULL AND s.status=1 AND NOT EXISTS (SELECT 1 FROM content_master m WHERE m.subject_id=s.id AND m.deleted_at IS NULL)");
    $inv['active_courses_total'] = one($c, "SELECT COUNT(*) n FROM sub_std_map WHERE deleted_at IS NULL AND status=1");
    $inv['course_deleted_but_enrolments_remain'] = one($c, "SELECT COUNT(*) n FROM lms_course_enroll e JOIN sub_std_map s ON s.id=e.course_id WHERE e.deleted_at IS NULL AND s.deleted_at IS NOT NULL");
    $inv['course_inactive_but_enrolments_remain'] = one($c, "SELECT COUNT(*) n FROM lms_course_enroll e JOIN sub_std_map s ON s.id=e.course_id WHERE e.deleted_at IS NULL AND s.deleted_at IS NULL AND s.status=0");
    $inv['settings_rows_vs_courses'] = one($c, "SELECT (SELECT COUNT(*) FROM lms_course_settings WHERE deleted_at IS NULL) AS settings, (SELECT COUNT(*) FROM lms_course_prerequisites WHERE deleted_at IS NULL) AS prerequisites");
    $inv['competency_map_course_deleted'] = one($c, "SELECT COUNT(*) n FROM course_competency_map m LEFT JOIN sub_std_map s ON s.id=m.course_id WHERE s.id IS NULL OR s.deleted_at IS NOT NULL");
    $inv['sessions_without_course'] = one($c, "SELECT COUNT(*) n FROM lms_virtual_classroom v WHERE v.deleted_at IS NULL AND (v.course_id IS NULL OR v.course_id=0)");
    $inv['completion_events_vs_completed_enrolments'] = one($c, "SELECT (SELECT COUNT(*) FROM g2g_event WHERE type='course.completed') AS course_completed_events, (SELECT COUNT(*) FROM lms_course_enroll WHERE deleted_at IS NULL AND status='completed') AS completed_enrolments, (SELECT COUNT(*) FROM lms_certificates WHERE deleted_at IS NULL) AS certificates");
    $R['invariants'] = $inv;

    // 6. events (usage of the cross-screen bus)
    $R['events_by_type'] = q($c, "SELECT type, COUNT(*) n, MIN(occurred_at) first_at, MAX(occurred_at) last_at FROM g2g_event WHERE type LIKE 'course.%' OR type LIKE 'assessment.%' OR type LIKE 'certification.%' OR type LIKE 'learning%' OR type LIKE 'lms.%' OR type LIKE 'training%' OR type LIKE 'competency.course%' OR type LIKE 'course_competency%' GROUP BY type ORDER BY n DESC");
    $R['events_total'] = one($c, "SELECT COUNT(*) n, MIN(occurred_at) first_at, MAX(occurred_at) last_at FROM g2g_event");

    // 7. migrations
    $mig = array_column(q($c, "SELECT migration FROM migrations ORDER BY id"), 'migration');
    $allMig[$c] = $mig;
    $R['migrations_total'] = count($mig);

    file_put_contents("$OUT/db-$c.json", json_encode($R, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo "wrote db-$c.json (menu_lms_rows=" . count($R['menu_lms_rows']) . ", migrations=" . count($mig) . ")\n";
}

// diff: migrations and columns
$d = "== migrations only on mysql (dev, 202.47.117.220)\n" . implode("\n", array_diff($allMig['mysql'], $allMig['live'])) . "\n\n";
$d .= "== migrations only on live (db3, 128.199.17.97)\n" . implode("\n", array_diff($allMig['live'], $allMig['mysql'])) . "\n\n== column differences in core tables (mysql vs live)\n";
foreach ($allCols['mysql'] as $t => $cs) {
    $ls = $allCols['live'][$t] ?? [];
    foreach ($cs as $f => $def) {
        if (!isset($ls[$f])) $d .= "$t.$f only on mysql: $def\n";
        elseif ($ls[$f] !== $def) $d .= "$t.$f differs: mysql=$def live={$ls[$f]}\n";
    }
    foreach ($ls as $f => $def) {
        if (!isset($cs[$f])) $d .= "$t.$f only on live: $def\n";
    }
}
file_put_contents("$OUT/db-diff.txt", $d);
echo "wrote db-diff.txt\n";
