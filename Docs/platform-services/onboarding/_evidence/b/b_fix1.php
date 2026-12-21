<?php
$p = __DIR__ . '/../../../../../tests/Unit/Onboarding/ProofsTest.php';
$s = file_get_contents($p);
// people test
$s = str_replace("        \$base = ['sub_institute_id' => 1, 'status' => 1];
        DB::table('tbluser')->insert([
            \$base + ['user_name' => 'real1'],
            \$base + ['user_name' => 'real2'],
            ['sub_institute_id' => 1, 'status' => 0, 'user_name' => 'suspended'],
            \$base + ['user_name' => 'deleted', 'deleted_at' => '2026-12-01 10:00:00'],
            \$base + ['user_name' => 'delegate', 'group_home_user_id' => 77],
            ['sub_institute_id' => 2, 'status' => 1, 'user_name' => 'other-org-1'],
            ['sub_institute_id' => 2, 'status' => 1, 'user_name' => 'other-org-2'],
        ]);",
"        \$base = ['sub_institute_id' => 1, 'status' => 1];
        foreach ([
            \$base + ['user_name' => 'real1'],
            \$base + ['user_name' => 'real2'],
            ['sub_institute_id' => 1, 'status' => 0, 'user_name' => 'suspended'],
            \$base + ['user_name' => 'deleted', 'deleted_at' => '2026-12-01 10:00:00'],
            \$base + ['user_name' => 'delegate', 'group_home_user_id' => 77],
            ['sub_institute_id' => 2, 'status' => 1, 'user_name' => 'other-org-1'],
            ['sub_institute_id' => 2, 'status' => 1, 'user_name' => 'other-org-2'],
        ] as \$row) {
            DB::table('tbluser')->insert(\$row);
        }", $s, $c1);
$s = str_replace("        DB::table('tbluser')->insert([
            \$base + ['user_name' => 'boss'],
            \$base + ['user_name' => 'null-manager', 'reporting_manager_id' => null],
            \$base + ['user_name' => 'zero-manager', 'reporting_manager_id' => 0],
        ]);",
"        foreach ([
            \$base + ['user_name' => 'boss'],
            \$base + ['user_name' => 'null-manager', 'reporting_manager_id' => null],
            \$base + ['user_name' => 'zero-manager', 'reporting_manager_id' => 0],
        ] as \$row) {
            DB::table('tbluser')->insert(\$row);
        }", $s, $c2);
file_put_contents($p, $s);
echo "$c1 $c2\n";
