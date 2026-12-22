<?php
$root = __DIR__ . '/../../../../../';
function sub($file, $pairs) { global $root; $s = file_get_contents($root . $file); foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "COUNT $n in $file: " . substr($a, 0, 70) . "\n"; continue; } $s = str_replace($a, $b, $s); } file_put_contents($root . $file, $s); }
sub('tests/Feature/Onboarding/BuildsGettingStartedWorld.php', [[
"            \$t->unsignedBigInteger('parent_id')->default(0);\n            \$t->integer('level')->default(1);\n            \$t->string('access_link')->nullable();\n            \$t->integer('status')->default(1);\n            \$t->text('sub_institute_id')->nullable();",
"            \$t->unsignedBigInteger('parent_id')->nullable()->default(0);\n            \$t->integer('level')->default(1);\n            \$t->string('access_link')->nullable();\n            \$t->integer('status')->default(1);\n            \$t->text('sub_institute_id')->nullable();"]]);
sub('tests/Feature/Onboarding/MenuChainTest.php', [[
"        \$this->grant(\$person['profile'], '/fx/editleaf', ['view'], self::T);
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', \$person['profile'])->where('menu_id', \$this->editLeaf)->where('can_view', 0)->delete();
        \$this->assertSame(['hrms.edit'], \$this->shown(\$person));",
"        DB::table('tblgroupwise_rights_g2g')->where('profile_id', \$person['profile'])->where('menu_id', \$this->editLeaf)->update(['can_view' => 1]);
        \$this->assertSame(['hrms.edit'], \$this->shown(\$person));"]]);
