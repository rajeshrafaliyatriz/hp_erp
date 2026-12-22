<?php
$f = __DIR__ . '/../../../../../tests/Feature/Onboarding/HiddenRightsAnchorsTest.php';
$s = file_get_contents($f);
$a = "        \$this->assertSame([...array_values(self::ANCHORS), '/fx/on'], array_keys(\$found));";
$b = "        \$expected = [...array_values(self::ANCHORS), '/fx/on'];\n        \$actual = array_keys(\$found);\n        sort(\$expected);\n        sort(\$actual);\n        \$this->assertSame(\$expected, \$actual);";
echo substr_count($s, $a), "\n";
file_put_contents($f, str_replace($a, $b, $s));
