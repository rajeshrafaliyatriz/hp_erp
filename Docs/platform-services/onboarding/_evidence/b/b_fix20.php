<?php
$f = __DIR__ . '/../../../../../tests/Unit/Onboarding/ProofsTest.php';
$s = file_get_contents($f);
$pairs = [
["        \$none = \$proof->evaluate(\$this->ctx());
        \$this->assertSame([false, null, null, null], [\$none->done, \$none->detail, \$none->have, \$none->need], 'nothing measured: no line at all, never \"0 of 1\"');
",
"        \$none = \$proof->evaluate(\$this->ctx());
        \$this->assertSame([true, null, null, null], [\$none->done, \$none->detail, \$none->have, \$none->need], 'no gate rows yet: nothing is held back, and no line at all, never \"0 of 1\"');
"],
["    public function test_readiness_is_not_done_for_an_organisation_with_no_gates_and_not_while_one_is_held_back(): void",
 "    public function test_readiness_is_done_with_no_gate_rows_not_done_while_one_is_held_back_and_done_when_all_are_present_and_none_is_held_back(): void"],
["        \$this->assertFalse(\$proof->evaluate(\$this->ctx())->done, 'nothing computed yet is not \"nothing held back\"');
",
"        // 1. no gate rows for the organisation: the scheduled job has not run, no screen can make a row, so nothing is held back: done
        \$none = \$proof->evaluate(\$this->ctx());
        \$this->assertSame([true, null, null, null], [\$none->done, \$none->detail, \$none->have, \$none->need]);
"],
["        \$this->assertFalse(\$proof->evaluate(\$this->ctx(self::T))->done);
        \$this->assertSame([1, 2], [\$proof->evaluate(\$this->ctx(self::T))->have, \$proof->evaluate(\$this->ctx(self::T))->need]);
        \$this->assertTrue(\$proof->evaluate(\$this->ctx(self::T2))->done);",
"        // 2. a gate is held back: not done, with the counts and the words it always had
        \$held = \$proof->evaluate(\$this->ctx(self::T));
        \$this->assertSame([false, '1 capability waiting on your data', 1, 2], [\$held->done, \$held->detail, \$held->have, \$held->need]);

        // 3. rows present and none held back: done (organisation 2); another organisation's blocked gate never counts against this one
        \$ready = \$proof->evaluate(\$this->ctx(self::T2));
        \$this->assertSame([true, '1 capability ready', 1, 1], [\$ready->done, \$ready->detail, \$ready->have, \$ready->need]);

        // a blocked gate with no measured value yet, or one already over its threshold, is not held back
        DB::table('tenant_readiness_gate')->where('sub_institute_id', 1)->where('state', 'blocked')->update(['value' => null]);
        \$this->assertTrue(\$proof->evaluate(\$this->ctx(self::T))->done, 'blocked, but nothing measured yet: not held back');
        DB::table('tenant_readiness_gate')->where('sub_institute_id', 1)->where('state', 'blocked')->update(['value' => 70]);
        \$this->assertTrue(\$proof->evaluate(\$this->ctx(self::T))->done, 'blocked, but over the threshold: not held back');"],
];
foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "COUNT $n: " . substr($a, 0, 90) . "\n"; continue; } $s = str_replace($a, $b, $s); }
file_put_contents($f, $s);
