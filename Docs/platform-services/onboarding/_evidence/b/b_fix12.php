<?php
$f = __DIR__ . '/mutation/specs.php';
$s = file_get_contents($f);
$pairs = [
["\$H = 'tests/Feature/Onboarding/HiddenRightsAnchorsTest.php';\n", "\$H = 'tests/Feature/Onboarding/HiddenRightsAnchorsTest.php';\n\$C = 'tests/Feature/Onboarding/MenuChainTest.php';\n"],
["'search' => 'if (isset(\$held[\$step->gate->right][\$menuId])) {', 'replace' => 'if (true) {', 'tests' => [\$V, \$H]],",
 "'search' => 'if (! isset(\$held[\$step->gate->right][\$menuId])) {', 'replace' => 'if (false) {', 'tests' => [\$V, \$H, \$C]],"],
["'replace' => \"MenuRight::allowed(\$profileId, \$this->tenant, array_keys(\$ids), 'view')\", 'tests' => [\$V]],",
 "'replace' => \"MenuRight::allowed(\$profileId, \$this->tenant, array_keys(\$ids), 'view')\", 'tests' => [\$V, \$C]],"],
["'replace' => '', 'tests' => [\$V, \$H]],\n    'M11'", "'replace' => '', 'tests' => [\$V, \$H]],\n    'M11'"],
];
foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "COUNT $n: " . substr($a, 0, 80) . "\n"; continue; } $s = str_replace($a, $b, $s); }
// M12/M13 and M29: add the chain test
$s = str_replace("'tests' => [\$M, \$V]],", "'tests' => [\$M, \$V, \$C]],", $s, $c);
echo "M/V replaced: $c\n";
$s = str_replace("'replace' => \"\\$rows = tblmenumaster_g2gModel::withTrashed()\n\", 'tests' => [\$V, \$H]],", "'replace' => \"\\$rows = tblmenumaster_g2gModel::withTrashed()\n\", 'tests' => [\$V, \$H, \$C]],", $s);
file_put_contents($f, $s);
