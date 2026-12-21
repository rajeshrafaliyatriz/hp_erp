<?php
$root = __DIR__ . '/../../../../../';
function sub($file, $pairs) { global $root; $s = file_get_contents($root . $file); foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "MATCH COUNT $n for: " . substr($a, 0, 60) . "\n"; continue; } $s = str_replace($a, $b, $s); } file_put_contents($root . $file, $s); }

sub('tests/Feature/Onboarding/BuildsGettingStartedWorld.php', [[
"                new Step('hrms.read_policy', 'use', 'user', 'Read how leave works',",
"                new Step('hrms.attendance_rules', 'setup', 'org', 'Check your attendance rules', 'Late marks follow these.', 'You have read and confirmed them',
                    Gate::edit('/fx/attendance'), 'Open attendance', '/fx/attendance', ['administrator'], Proof::manual(), ['hrms.shifts'], true),
                new Step('hrms.read_policy', 'use', 'user', 'Read how leave works',"]]);

sub('tests/Feature/Onboarding/VisibilityMatrixTest.php', [[
"'hrms.org_profile', 'hrms.departments', 'hrms.people', 'hrms.shifts', 'hrms.read_policy', 'hrms.first_leave',",
"'hrms.org_profile', 'hrms.departments', 'hrms.people', 'hrms.shifts', 'hrms.attendance_rules', 'hrms.read_policy', 'hrms.first_leave',"]]);

sub('tests/Feature/Onboarding/LifecycleTest.php', [
["'hrms.org_profile' => 'todo', 'hrms.departments' => 'todo', 'hrms.people' => 'waiting', 'hrms.shifts' => 'todo', 'hrms.read_policy' => 'todo', 'hrms.first_leave' => 'todo',",
 "'hrms.org_profile' => 'todo', 'hrms.departments' => 'todo', 'hrms.people' => 'waiting', 'hrms.shifts' => 'todo', 'hrms.attendance_rules' => 'waiting', 'hrms.read_policy' => 'todo', 'hrms.first_leave' => 'todo',"],
["        \$this->assertSame(['done' => 0, 'total' => 4, 'skipped' => 0], \$card['setup']);",
 "        \$this->assertSame(['done' => 0, 'total' => 5, 'skipped' => 0], \$card['setup']);"],
["        \$this->assertSame(['done' => 0, 'total' => 4, 'skipped' => 0], \$before['setup']);",
 "        \$this->assertSame(['done' => 0, 'total' => 5, 'skipped' => 0], \$before['setup']);"],
["        \$this->assertSame(['done' => 0, 'total' => 3, 'skipped' => 1], \$after['setup'], 'skipped leaves the total, is reported on its own, and is not done');",
 "        \$this->assertSame(['done' => 0, 'total' => 4, 'skipped' => 1], \$after['setup'], 'skipped leaves the total, is reported on its own, and is not done');"],
]);
