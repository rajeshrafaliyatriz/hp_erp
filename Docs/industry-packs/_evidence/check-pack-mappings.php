<?php
// Orphans, duplicates and coverage of every mapping inside the latest published pack of each industry. Read only.
// Run: php Docs/industry-packs/_evidence/check-pack-mappings.php   (reads the `live` connection; nothing is written)
require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection('live');

$packs = $db->select("SELECT p.id, p.industry, p.version FROM industry_packs p WHERE p.status = 'published' AND p.version = (SELECT MAX(q.version) FROM industry_packs q WHERE q.industry = p.industry AND q.status = 'published') ORDER BY p.industry");
$ids = implode(',', array_map(fn ($p) => (int) $p->id, $packs));
printf("latest published packs: %d (versions %s)\n\n", count($packs), implode(',', array_unique(array_map(fn ($p) => $p->version, $packs))));

$n = fn (string $sql) => (int) $db->selectOne("SELECT COUNT(*) AS n FROM ($sql) x")->n;

echo "A. ORPHANS: a mapping row that points at something the pack does not hold (every figure must be 0)\n";
$orphans = [
    'role <-> skill: role missing' => "SELECT 1 FROM industry_pack_role_skills m LEFT JOIN industry_pack_roles r ON r.pack_id = m.pack_id AND r.ref = m.role_ref WHERE m.pack_id IN ($ids) AND r.id IS NULL",
    'role <-> skill: skill missing' => "SELECT 1 FROM industry_pack_role_skills m LEFT JOIN industry_pack_skills s ON s.pack_id = m.pack_id AND s.ref = m.skill_ref WHERE m.pack_id IN ($ids) AND s.id IS NULL",
    'task -> role: role missing' => "SELECT 1 FROM industry_pack_tasks m LEFT JOIN industry_pack_roles r ON r.pack_id = m.pack_id AND r.ref = m.role_ref WHERE m.pack_id IN ($ids) AND r.id IS NULL",
    'role -> department: department missing' => "SELECT 1 FROM industry_pack_roles m LEFT JOIN industry_pack_departments d ON d.pack_id = m.pack_id AND d.ref = m.department_ref WHERE m.pack_id IN ($ids) AND m.department_ref IS NOT NULL AND d.id IS NULL",
    'competency <-> KASBA item: competency missing' => "SELECT 1 FROM industry_pack_competency_items m LEFT JOIN industry_pack_competencies c ON c.pack_id = m.pack_id AND c.code = m.competency_code WHERE m.pack_id IN ($ids) AND c.id IS NULL",
    'competency <-> KASBA item: item_ref points at no pack item' => "SELECT 1 FROM industry_pack_competency_items m LEFT JOIN industry_pack_items i ON i.pack_id = m.pack_id AND i.ref = m.item_ref WHERE m.pack_id IN ($ids) AND m.item_ref IS NOT NULL AND i.id IS NULL",
    'role requirement: role missing' => "SELECT 1 FROM industry_pack_role_competencies m LEFT JOIN industry_pack_roles r ON r.pack_id = m.pack_id AND r.ref = m.role_ref WHERE m.pack_id IN ($ids) AND r.id IS NULL",
    'role requirement: competency missing' => "SELECT 1 FROM industry_pack_role_competencies m LEFT JOIN industry_pack_competencies c ON c.pack_id = m.pack_id AND c.code = m.competency_code WHERE m.pack_id IN ($ids) AND c.id IS NULL",
    'framework member: framework missing' => "SELECT 1 FROM industry_pack_framework_items m LEFT JOIN industry_pack_frameworks f ON f.pack_id = m.pack_id AND f.ref = m.framework_ref WHERE m.pack_id IN ($ids) AND f.id IS NULL",
    'framework member: competency missing' => "SELECT 1 FROM industry_pack_framework_items m LEFT JOIN industry_pack_competencies c ON c.pack_id = m.pack_id AND c.code = m.competency_code WHERE m.pack_id IN ($ids) AND c.id IS NULL",
    'framework -> role: role missing' => "SELECT 1 FROM industry_pack_frameworks m LEFT JOIN industry_pack_roles r ON r.pack_id = m.pack_id AND r.ref = m.role_ref WHERE m.pack_id IN ($ids) AND m.role_ref IS NOT NULL AND r.id IS NULL",
    'competency -> category: category missing' => "SELECT 1 FROM industry_pack_competencies m LEFT JOIN industry_pack_taxonomy t ON t.pack_id = m.pack_id AND t.ref = m.taxonomy_ref WHERE m.pack_id IN ($ids) AND m.taxonomy_ref IS NOT NULL AND t.id IS NULL",
    'category -> group: group missing' => "SELECT 1 FROM industry_pack_taxonomy m LEFT JOIN industry_pack_taxonomy t ON t.pack_id = m.pack_id AND t.ref = m.parent_ref WHERE m.pack_id IN ($ids) AND m.parent_ref IS NOT NULL AND t.id IS NULL",
];
foreach ($orphans as $label => $sql) printf("   %-62s %d\n", $label, $n($sql));

echo "\nB. DUPLICATES inside a pack (every figure must be 0)\n";
$dups = [
    'same role + skill linked twice' => "SELECT 1 FROM industry_pack_role_skills WHERE pack_id IN ($ids) GROUP BY pack_id, role_ref, skill_ref HAVING COUNT(*) > 1",
    'same role + competency required twice' => "SELECT 1 FROM industry_pack_role_competencies WHERE pack_id IN ($ids) GROUP BY pack_id, role_ref, competency_code HAVING COUNT(*) > 1",
    'same competency + KASBA item twice' => "SELECT 1 FROM industry_pack_competency_items WHERE pack_id IN ($ids) GROUP BY pack_id, competency_code, kasba_type, item_label HAVING COUNT(*) > 1",
    'a competency in more than one framework' => "SELECT 1 FROM industry_pack_framework_items WHERE pack_id IN ($ids) GROUP BY pack_id, competency_code HAVING COUNT(*) > 1",
    'same task twice in one role' => "SELECT 1 FROM industry_pack_tasks WHERE pack_id IN ($ids) GROUP BY pack_id, role_ref, task HAVING COUNT(*) > 1",
    'same role name twice' => "SELECT 1 FROM industry_pack_roles WHERE pack_id IN ($ids) GROUP BY pack_id, LOWER(TRIM(jobrole)) HAVING COUNT(*) > 1",
    'same skill title twice' => "SELECT 1 FROM industry_pack_skills WHERE pack_id IN ($ids) GROUP BY pack_id, LOWER(TRIM(title)) HAVING COUNT(*) > 1",
];
foreach ($dups as $label => $sql) printf("   %-62s %d\n", $label, $n($sql));

echo "\nC. COVERAGE per industry (only industries with something to say about competencies are shown for C2)\n";
printf("   %-34s %6s %7s %7s %8s | %5s %6s %6s %6s %6s %5s %5s %5s\n", 'industry', 'roles', 'w/task', 'w/skill', 'rs-links', 'comp', 'w/item', 'items', 'reqs', 'w/req', 'fw', 'fwmem', 'cat');
foreach ($packs as $p) {
    $id = (int) $p->id;
    $q = fn (string $sql) => (int) $db->selectOne($sql)->n;
    $roles = $q("SELECT COUNT(*) AS n FROM industry_pack_roles WHERE pack_id = $id");
    $wt = $q("SELECT COUNT(DISTINCT role_ref) AS n FROM industry_pack_tasks WHERE pack_id = $id");
    $ws = $q("SELECT COUNT(DISTINCT role_ref) AS n FROM industry_pack_role_skills WHERE pack_id = $id");
    $rsl = $q("SELECT COUNT(*) AS n FROM industry_pack_role_skills WHERE pack_id = $id");
    $comp = $q("SELECT COUNT(*) AS n FROM industry_pack_competencies WHERE pack_id = $id");
    $wi = $q("SELECT COUNT(DISTINCT competency_code) AS n FROM industry_pack_competency_items WHERE pack_id = $id");
    $it = $q("SELECT COUNT(*) AS n FROM industry_pack_competency_items WHERE pack_id = $id");
    $rq = $q("SELECT COUNT(*) AS n FROM industry_pack_role_competencies WHERE pack_id = $id");
    $wrq = $q("SELECT COUNT(DISTINCT role_ref) AS n FROM industry_pack_role_competencies WHERE pack_id = $id");
    $fw = $q("SELECT COUNT(*) AS n FROM industry_pack_frameworks WHERE pack_id = $id");
    $fm = $q("SELECT COUNT(*) AS n FROM industry_pack_framework_items WHERE pack_id = $id");
    $cat = $q("SELECT COUNT(*) AS n FROM industry_pack_taxonomy WHERE pack_id = $id");
    printf("   %-34s %6d %7d %7d %8d | %5d %6d %6d %6d %6d %5d %5d %5d\n", substr($p->industry, 0, 34), $roles, $wt, $ws, $rsl, $comp, $wi, $it, $rq, $wrq, $fw, $fm, $cat);
}

echo "\nD. WHAT A PACK HOLDS THAT NOTHING USES (information, not an error)\n";
foreach ([
    'skills no role links to' => "SELECT 1 FROM industry_pack_skills s LEFT JOIN industry_pack_role_skills m ON m.pack_id = s.pack_id AND m.skill_ref = s.ref WHERE s.pack_id IN ($ids) AND m.id IS NULL",
    'KASBA items no competency uses' => "SELECT 1 FROM industry_pack_items i LEFT JOIN industry_pack_competency_items m ON m.pack_id = i.pack_id AND m.item_ref = i.ref WHERE i.pack_id IN ($ids) AND m.id IS NULL",
    'competencies with no KASBA item' => "SELECT 1 FROM industry_pack_competencies c LEFT JOIN industry_pack_competency_items m ON m.pack_id = c.pack_id AND m.competency_code = c.code WHERE c.pack_id IN ($ids) AND m.id IS NULL",
    'competencies no role requires' => "SELECT 1 FROM industry_pack_competencies c LEFT JOIN industry_pack_role_competencies m ON m.pack_id = c.pack_id AND m.competency_code = c.code WHERE c.pack_id IN ($ids) AND m.id IS NULL",
    'competencies in no framework' => "SELECT 1 FROM industry_pack_competencies c LEFT JOIN industry_pack_framework_items m ON m.pack_id = c.pack_id AND m.competency_code = c.code WHERE c.pack_id IN ($ids) AND m.id IS NULL",
    'competencies with no category' => "SELECT 1 FROM industry_pack_competencies WHERE pack_id IN ($ids) AND taxonomy_ref IS NULL",
    'roles with no department' => "SELECT 1 FROM industry_pack_roles WHERE pack_id IN ($ids) AND department_ref IS NULL",
    'departments with no role' => "SELECT 1 FROM industry_pack_departments d LEFT JOIN industry_pack_roles r ON r.pack_id = d.pack_id AND r.department_ref = d.ref WHERE d.pack_id IN ($ids) AND r.id IS NULL",
    'role-skill links with no proficiency level' => "SELECT 1 FROM industry_pack_role_skills WHERE pack_id IN ($ids) AND (proficiency_level IS NULL OR proficiency_level = '')",
    'competency level texts (per competency)' => "SELECT 1 FROM industry_pack_competency_levels WHERE pack_id IN ($ids)",
    'role requirements with no required level' => "SELECT 1 FROM industry_pack_role_competencies WHERE pack_id IN ($ids) AND (required_proficiency IS NULL OR required_proficiency = 0)",
] as $label => $sql) printf("   %-62s %d\n", $label, $n($sql));
