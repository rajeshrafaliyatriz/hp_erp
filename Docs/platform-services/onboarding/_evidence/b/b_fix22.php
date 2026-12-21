<?php
$f = __DIR__ . '/../../../../../tests/Feature/Onboarding/StatusesForTest.php';
$s = file_get_contents($f);
$a = "        // three derived steps: three proof queries, and no other step of the journey is proved
        [\$three, \$q3] = \$this->queries(fn () => \$service->statusesFor(\$viewer, ['hrms.departments', 'hrms.org_profile', 'hrms.shifts']));
        \$this->assertSame(\$base + 3, \$three, implode(\"\n\", \$q3));";
$b = "        // three derived steps: their proofs and no other step of the journey is proved (the organisation profile is a \"fields\" proof that is not done, so it asks twice: is it
        // filled in, then which columns are still blank)
        [\$three, \$q3] = \$this->queries(fn () => \$service->statusesFor(\$viewer, ['hrms.departments', 'hrms.org_profile', 'hrms.shifts']));
        \$this->assertSame(\$base + 1 + 2 + 1, \$three, implode(\"\n\", \$q3));";
echo substr_count($s, $a), "\n";
file_put_contents($f, str_replace($a, $b, $s));
