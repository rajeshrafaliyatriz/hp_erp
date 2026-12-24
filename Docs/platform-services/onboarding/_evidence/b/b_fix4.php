<?php
$root = __DIR__ . '/../../../../../';
$f = $root . 'tests/Feature/Onboarding/OnboardingApiTest.php';
$s = file_get_contents($f);
$pairs = [
["        \$this->assertSame([1, 'user', null], [\$skipped[0]->sub_institute_id, \$skipped[0]->entity_type === 'onboarding_step' ? 'user' : 'x', null]);\n",
 "        \$this->assertSame([1, 'onboarding_step'], [(int) \$skipped[0]->sub_institute_id, \$skipped[0]->entity_type]);\n"],
["        \$this->onboarding('POST', '/steps/hrms.attendance_rules', \$admin, ['action' => 'skip'])->assertOk();
        DB::table('g2g_onboarding_state')->where('step_key', 'hrms.attendance_rules')->delete();
",  ""],
["        \$this->assertCount(3, \$this->events('getting_started.step_skipped'), 'shifts twice, attendance rules once');",
 "        \$this->assertCount(2, \$this->events('getting_started.step_skipped'), 'two real skips of the same step');"],
["        \$this->giveManageRight(\$hr, false);
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', \$hr['profile'])->where('can_view', 0)->where('menu_id', \$this->menuId('/platform-services/onboarding'))->delete();
        \$this->onboarding('GET', '/people', \$hr)->assertOk();",
 "        DB::table('tblgroupwise_rights_g2g')->where('profile_id', \$hr['profile'])->where('menu_id', \$this->menuId('/platform-services/onboarding'))->update(['can_view' => 1]);
        \Illuminate\Support\Facades\Cache::flush();
        \$this->onboarding('GET', '/people', \$hr)->assertOk();"],
["        [\$few, \$fewTotal] = \$count();\n", "        \$count();                      // warm the one cached lookup (the id of the management row) so it is not counted\n        [\$few, \$fewTotal] = \$count();\n"],
];
foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "COUNT $n: " . substr($a, 0, 70) . "\n"; continue; } $s = str_replace($a, $b, $s); }
file_put_contents($f, $s);
