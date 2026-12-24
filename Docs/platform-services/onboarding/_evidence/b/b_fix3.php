<?php
$root = __DIR__ . '/../../../../../';
$f = $root . 'tests/Feature/Onboarding/LifecycleTest.php';
$s = file_get_contents($f);
$a = "        \$this->assertFalse(\$this->card(\$person, 'hrms')['isNew'] === false, 'hrms is also still unopened');\n";
$b = "        \$this->assertTrue(\$this->card(\$person, 'hrms')['isNew'], 'hrms is also still unopened');\n";
echo substr_count($s, $a), "\n";
file_put_contents($f, str_replace($a, $b, $s));
