<?php
$root = __DIR__ . '/../../../../../';
function sub($file, $pairs) { global $root; $s = file_get_contents($root . $file); foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "COUNT $n in $file: " . substr($a, 0, 70) . "\n"; continue; } $s = str_replace($a, $b, $s); } file_put_contents($root . $file, $s); }

sub('tests/Feature/Onboarding/BuildsGettingStartedWorld.php', [[
"            \$rights[\$step->gate->link] = array_values(array_unique([...(\$rights[\$step->gate->link] ?? []), \$step->gate->right]));",
"            // the verb of the step and view with it: a screen is only in somebody's menu when they can view it, which the Roles and Permissions screen ticks together with add and edit
            \$rights[\$step->gate->link] = array_values(array_unique([...(\$rights[\$step->gate->link] ?? []), 'view', \$step->gate->right]));"]]);

sub('tests/Feature/Onboarding/LifecycleTest.php', [
["        \$this->grant(\$person['profile'], '/fx/crm/leads', ['add'], self::T);", "        \$this->grant(\$person['profile'], '/fx/crm/leads', ['view', 'add'], self::T);"],
["['/fx/departments' => ['edit'], '/fx/people' => ['add'], '/fx/leave' => ['view']]", "['/fx/departments' => ['view', 'edit'], '/fx/people' => ['view', 'add'], '/fx/leave' => ['view']]"],
["\$this->person('hr_manager', ['/fx/people' => ['add']]);", "\$this->person('hr_manager', ['/fx/people' => ['view', 'add']]);"],
]);
sub('tests/Feature/Onboarding/VisibilityMatrixTest.php', [
["\$editor = \$this->person('hr_manager', ['/fx/departments' => ['edit']]);", "\$editor = \$this->person('hr_manager', ['/fx/departments' => ['view', 'edit']]);"],
["['/fx/people' => ['add'], '/fx/crm/leads' => ['view']]", "['/fx/people' => ['view', 'add'], '/fx/crm/leads' => ['view']]"],
["\$this->grant(\$a['profile'], '/fx/departments', ['edit'], null);", "\$this->grant(\$a['profile'], '/fx/departments', ['view', 'edit'], null);"],
["\$this->grant(\$b['profile'], '/fx/departments', ['edit'], self::T);", "\$this->grant(\$b['profile'], '/fx/departments', ['view', 'edit'], self::T);"],
["\$this->grant(\$c['profile'], '/fx/departments', ['edit'], null);", "\$this->grant(\$c['profile'], '/fx/departments', ['view', 'edit'], null);"],
["\$this->grant(\$d['profile'], '/fx/departments', ['edit'], self::T, ['right_edit' => 'deny']);", "\$this->grant(\$d['profile'], '/fx/departments', ['view', 'edit'], self::T, ['right_edit' => 'deny']);"],
["\$this->grant(\$e['profile'], '/fx/departments', ['edit'], self::T, ['right_edit' => 'allow']);", "\$this->grant(\$e['profile'], '/fx/departments', ['view', 'edit'], self::T, ['right_edit' => 'allow']);"],
["'profile_id' => \$person['profile'], 'can_edit' => 1]);", "'profile_id' => \$person['profile'], 'can_view' => 1, 'can_edit' => 1]);"],
]);
