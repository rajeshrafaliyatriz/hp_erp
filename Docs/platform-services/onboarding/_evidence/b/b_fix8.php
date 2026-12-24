<?php
$f = __DIR__ . '/mutation/specs.php';
$s = file_get_contents($f);
$pairs = [
["\$M = 'tests/Unit/Onboarding/MenuRightAllowedTest.php';\n", "\$M = 'tests/Unit/Onboarding/MenuRightAllowedTest.php';\n\$H = 'tests/Feature/Onboarding/HiddenRightsAnchorsTest.php';\n"],
["    'M10' => ['label' => '(c3) the gate ignores status = 1 of the menu row', 'file' => 'app/Domain/Onboarding/Visibility/RightsGate.php',
        'search' => \"            ->where('status', 1)\n\", 'replace' => '', 'tests' => [\$V]],",
 "    'M10' => ['label' => '(c3) the gate ignores the status of the menu row altogether', 'file' => 'app/Domain/Onboarding/Visibility/RightsGate.php',
        'search' => \"\\$query->where('status', 1)->orWhereIn('access_link', self::HIDDEN_ANCHORS['exact']);\", 'replace' => \"\\$query->whereRaw('1 = 1');\", 'tests' => [\$V, \$H]],"],
["'search' => \"            ->visibleToTenant(\\$this->tenant)\n\", 'replace' => '', 'tests' => [\$V]],",
 "'search' => \"            ->visibleToTenant(\\$this->tenant)\n\", 'replace' => '', 'tests' => [\$V, \$H]],"],
["'search' => 'if (isset(\$held[\$step->gate->right][\$menuId])) {', 'replace' => 'if (true) {', 'tests' => [\$V]],",
 "'search' => 'if (isset(\$held[\$step->gate->right][\$menuId])) {', 'replace' => 'if (true) {', 'tests' => [\$V, \$H]],"],
];
foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "COUNT $n: " . substr($a, 0, 70) . "\n"; continue; } $s = str_replace($a, $b, $s); }
$new = <<<'PHPCODE'
    'M26' => ['label' => '(n) hidden anchors: the exact forms (/platform-services, /settings?s=audit, /documents) are not accepted at status 0', 'file' => 'app/Domain/Onboarding/Visibility/RightsGate.php',
        'search' => "\$query->where('status', 1)->orWhereIn('access_link', self::HIDDEN_ANCHORS['exact']);", 'replace' => "\$query->where('status', 1);", 'tests' => [$H]],
    'M27' => ['label' => '(o) hidden anchors: the /platform-services/ prefix is not accepted at status 0', 'file' => 'app/Domain/Onboarding/Visibility/RightsGate.php',
        'search' => "\$query->orWhere('access_link', 'like', \$prefix . '%');", 'replace' => '// mutated', 'tests' => [$H]],
    'M28' => ['label' => '(p) hidden anchors: the prefix is too wide, every link is accepted at status 0', 'file' => 'app/Domain/Onboarding/Visibility/RightsGate.php',
        'search' => "\$query->orWhere('access_link', 'like', \$prefix . '%');", 'replace' => "\$query->orWhere('access_link', 'like', '%');", 'tests' => [$H, $V]],
    'M29' => ['label' => '(q) the gate shows soft-deleted menu rows', 'file' => 'app/Domain/Onboarding/Visibility/RightsGate.php',
        'search' => "\$rows = tblmenumaster_g2gModel::query()\n", 'replace' => "\$rows = tblmenumaster_g2gModel::withTrashed()\n", 'tests' => [$V, $H]],
];

PHPCODE;
$s = preg_replace('/\n\];\s*$/', "\n" . $new, $s);
file_put_contents($f, $s);
