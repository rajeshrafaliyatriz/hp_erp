<?php
// Where each framework member level of the IT pack comes from in tenant 6. Read only.
// Run: php Docs/industry-packs/_evidence/trace-framework-levels.php   (reads the `live` connection; nothing is written)
require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection('live');

$P = (int) $db->selectOne("SELECT id FROM industry_packs WHERE industry = 'Information Technology' AND status = 'published' ORDER BY version DESC LIMIT 1")->id;
$rows = $db->select("SELECT f.name AS fw, f.jobrole AS fwrole, m.competency_code AS code, m.required_proficiency AS packlvl,
        (SELECT i.required_proficiency FROM s_competency_framework_items i JOIN competency c ON c.id = i.competency_id JOIN s_competency_frameworks tf ON tf.id = i.framework_id
          WHERE i.sub_institute_id = 6 AND c.code = m.competency_code AND LOWER(TRIM(tf.name)) = LOWER(TRIM(f.name)) AND i.deleted_at IS NULL LIMIT 1) AS t6_member_lvl,
        (SELECT jm.required_proficiency FROM jobrole_competency_map jm JOIN competency c ON c.id = jm.competency_id JOIN s_user_jobrole j ON j.id = jm.jobrole_id
          WHERE jm.sub_institute_id = 6 AND c.code = m.competency_code AND LOWER(TRIM(j.jobrole)) = LOWER(TRIM(f.jobrole)) LIMIT 1) AS t6_requirement_lvl
    FROM industry_pack_framework_items m JOIN industry_pack_frameworks f ON f.pack_id = m.pack_id AND f.ref = m.framework_ref WHERE m.pack_id = $P ORDER BY f.sort_order, m.id");

$bySource = ['t6 framework row' => 0, 't6 role requirement' => 0, 'neither (set when the pack was written)' => 0];
$mismatch = 0;
printf("%-52s %-9s %-5s %-9s %-9s\n", 'framework / competency', 'pack lvl', '', 't6 member', 't6 role req');
foreach ($rows as $r) {
    $src = $r->t6_member_lvl !== null ? 't6 framework row' : ($r->t6_requirement_lvl !== null ? 't6 role requirement' : 'neither (set when the pack was written)');
    $bySource[$src]++;
    $t6 = $r->t6_member_lvl ?? $r->t6_requirement_lvl;
    if ($t6 !== null && (int) $t6 !== (int) $r->packlvl) $mismatch++;
    printf("%-52s %-9s %-5s %-9s %-9s\n", substr($r->fw, 0, 30) . ' / ' . $r->code, $r->packlvl, '', $r->t6_member_lvl ?? '-', $r->t6_requirement_lvl ?? '-');
}
echo "\nsource of each pack member level: " . json_encode($bySource) . "\nlevels that differ from tenant 6 where tenant 6 has one: $mismatch\n";
echo "\ntenant 6 competency.framework_id set on: " . $db->selectOne("SELECT COUNT(*) AS n FROM competency WHERE sub_institute_id = 6 AND framework_id IS NOT NULL")->n . " of 30; tenant 6 framework member rows: " . $db->selectOne("SELECT COUNT(*) AS n FROM s_competency_framework_items WHERE sub_institute_id = 6 AND deleted_at IS NULL")->n . "\n";
