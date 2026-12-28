<?php
// The IT pack's mappings against tenant 6's own, mapping by mapping. Read only.
// Run: php Docs/industry-packs/_evidence/compare-it-pack-with-tenant6.php   (reads the `live` connection; nothing is written)
require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection('live');

$pack = $db->selectOne("SELECT id, version FROM industry_packs WHERE industry = 'Information Technology' AND status = 'published' ORDER BY version DESC LIMIT 1");
$P = (int) $pack->id;
echo "IT pack #{$P} v{$pack->version}, against tenant 6\n";

$set = fn (array $rows, callable $key) => array_reduce($rows, function ($c, $r) use ($key) { $c[$key($r)] = $r; return $c; }, []);
$diff = function (string $label, array $t6, array $pk, ?callable $show = null) {
    $only6 = array_diff_key($t6, $pk);
    $onlyP = array_diff_key($pk, $t6);
    printf("\n%s\n   tenant 6: %d   pack: %d   in both: %d   only tenant 6: %d   only pack: %d\n", $label, count($t6), count($pk), count(array_intersect_key($t6, $pk)), count($only6), count($onlyP));
    foreach (array_slice(array_keys($only6), 0, 6) as $k) echo "      only in tenant 6: $k\n";
    foreach (array_slice(array_keys($onlyP), 0, 6) as $k) echo "      only in the pack: $k\n";
};

// 1. role requirements
$t6 = $set($db->select("SELECT j.jobrole, c.code, m.required_proficiency AS lvl, m.is_mandatory AS mand, m.remediation_days AS rem FROM jobrole_competency_map m JOIN s_user_jobrole j ON j.id = m.jobrole_id JOIN competency c ON c.id = m.competency_id WHERE m.sub_institute_id = 6"), fn ($r) => strtolower($r->jobrole) . ' | ' . $r->code);
$pk = $set($db->select("SELECT r.jobrole, x.competency_code AS code, x.required_proficiency AS lvl, x.is_mandatory AS mand, x.remediation_days AS rem FROM industry_pack_role_competencies x JOIN industry_pack_roles r ON r.pack_id = x.pack_id AND r.ref = x.role_ref WHERE x.pack_id = $P"), fn ($r) => strtolower($r->jobrole) . ' | ' . $r->code);
$diff('1. role <-> competency requirements', $t6, $pk);
$mism = 0;
foreach (array_intersect_key($t6, $pk) as $k => $r) if ((int) $r->lvl !== (int) $pk[$k]->lvl || (int) $r->mand !== (int) $pk[$k]->mand || (int) $r->rem !== (int) $pk[$k]->rem) { $mism++; echo "      level/mandatory/days differ: $k  t6=" . json_encode([$r->lvl, $r->mand, $r->rem]) . " pack=" . json_encode([$pk[$k]->lvl, $pk[$k]->mand, $pk[$k]->rem]) . "\n"; }
echo "   of those in both, differing in level / mandatory / remediation days: $mism\n";

// 2. competency <-> KASBA item
$t6 = $set($db->select("SELECT c.code, i.kasba_type AS t, i.item_label AS l, i.weight AS w FROM competency_kasba_item i JOIN competency c ON c.id = i.competency_id WHERE i.sub_institute_id = 6"), fn ($r) => $r->code . ' | ' . $r->t . ' | ' . strtolower(trim($r->l)));
$pk = $set($db->select("SELECT competency_code AS code, kasba_type AS t, item_label AS l, weight AS w FROM industry_pack_competency_items WHERE pack_id = $P"), fn ($r) => $r->code . ' | ' . $r->t . ' | ' . strtolower(trim($r->l)));
$diff('2. competency <-> KASBA item', $t6, $pk);

// 3. frameworks (name + role), and competency -> framework
$f6 = $set($db->select("SELECT f.name, f.jobrole FROM s_competency_frameworks f WHERE f.sub_institute_id = 6 AND f.deleted_at IS NULL"), fn ($r) => strtolower(trim($r->name)));
$fp = $set($db->select("SELECT name, jobrole FROM industry_pack_frameworks WHERE pack_id = $P"), fn ($r) => strtolower(trim($r->name)));
$diff('3a. frameworks (name)', $f6, $fp);
foreach ($fp as $k => $r) if (isset($f6[$k]) && strtolower(trim((string) $f6[$k]->jobrole)) !== strtolower(trim((string) $r->jobrole))) echo "      role differs: $k  t6=[{$f6[$k]->jobrole}] pack=[{$r->jobrole}]\n";

$t6 = $set($db->select("SELECT c.code, f.name AS fw FROM competency c JOIN s_competency_frameworks f ON f.id = c.framework_id WHERE c.sub_institute_id = 6 AND f.deleted_at IS NULL"), fn ($r) => $r->code . ' -> ' . strtolower(trim($r->fw)));
$pk = $set($db->select("SELECT m.competency_code AS code, f.name AS fw FROM industry_pack_framework_items m JOIN industry_pack_frameworks f ON f.pack_id = m.pack_id AND f.ref = m.framework_ref WHERE m.pack_id = $P"), fn ($r) => $r->code . ' -> ' . strtolower(trim($r->fw)));
$diff('3b. competency -> its framework (competency.framework_id)', $t6, $pk);

$t6 = $set($db->select("SELECT c.code, f.name AS fw, i.required_proficiency AS lvl FROM s_competency_framework_items i JOIN competency c ON c.id = i.competency_id JOIN s_competency_frameworks f ON f.id = i.framework_id WHERE i.sub_institute_id = 6 AND i.deleted_at IS NULL"), fn ($r) => $r->code . ' -> ' . strtolower(trim($r->fw)));
$pk = $set($db->select("SELECT m.competency_code AS code, f.name AS fw, m.required_proficiency AS lvl FROM industry_pack_framework_items m JOIN industry_pack_frameworks f ON f.pack_id = m.pack_id AND f.ref = m.framework_ref WHERE m.pack_id = $P"), fn ($r) => $r->code . ' -> ' . strtolower(trim($r->fw)));
$diff('3c. framework member rows (s_competency_framework_items), with required level', $t6, $pk);
$nul = 0; foreach ($pk as $r) if ($r->lvl === null) $nul++;
echo "   pack member rows with no required level: $nul of " . count($pk) . "; tenant 6 member rows with no required level: " . count(array_filter($t6, fn ($r) => $r->lvl === null)) . " of " . count($t6) . "\n";

// 4. competency -> category -> group
$t6 = $set($db->select("SELECT c.code, n.name AS cat, g.name AS grp FROM competency_taxonomy_link l JOIN competency c ON c.id = l.competency_id JOIN competency_taxonomy n ON n.id = l.taxonomy_id LEFT JOIN competency_taxonomy g ON g.id = n.parent_id WHERE l.sub_institute_id = 6"), fn ($r) => $r->code . ' -> ' . strtolower(trim((string) $r->grp)) . ' / ' . strtolower(trim($r->cat)));
$pk = $set($db->select("SELECT c.code, n.name AS cat, g.name AS grp FROM industry_pack_competencies c JOIN industry_pack_taxonomy n ON n.pack_id = c.pack_id AND n.ref = c.taxonomy_ref LEFT JOIN industry_pack_taxonomy g ON g.pack_id = n.pack_id AND g.ref = n.parent_ref WHERE c.pack_id = $P"), fn ($r) => $r->code . ' -> ' . strtolower(trim((string) $r->grp)) . ' / ' . strtolower(trim($r->cat)));
$diff('4. competency -> group / category', $t6, $pk);

// 5. competencies themselves
$t6 = $set($db->select("SELECT code, name FROM competency WHERE sub_institute_id = 6"), fn ($r) => $r->code);
$pk = $set($db->select("SELECT code, name FROM industry_pack_competencies WHERE pack_id = $P"), fn ($r) => $r->code);
$diff('5. competencies (the owner dropped 2 of 30)', $t6, $pk);
