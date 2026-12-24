<?php
$f = __DIR__ . '/../../../../../tests/Feature/Onboarding/StatusesForTest.php';
$s = file_get_contents($f);
$a = "        \$employee = \$this->person('employee', \$this->allFixtureRights());
        [\$hidden, \$qh] = \$this->queries(fn () => \$service->statusesFor(\$this->viewerOf(\$employee), ['hrms.departments', 'hrms.shifts', 'hrms.org_profile']));";
$b = "        \$employee = \$this->person('employee', \$this->allFixtureRights());
        \$employeeViewer = \$this->viewerOf(\$employee);
        [\$hidden, \$qh] = \$this->queries(fn () => \$service->statusesFor(\$employeeViewer, ['hrms.departments', 'hrms.shifts', 'hrms.org_profile']));";
echo substr_count($s, $a), "\n";
$s = str_replace($a, $b, $s);
$a = "        \$service->statusesFor(\$this->viewerOf(\$person), ['platform.a']);

        [\$count, \$queries] = \$this->queries(fn () => \$service->statusesFor(\$this->viewerOf(\$person), ['platform.a']));

        \$this->assertSame(['platform.a'], array_keys(\$service->statusesFor(\$this->viewerOf(\$person), ['platform.a'])));";
$b = "        \$viewer = \$this->viewerOf(\$person);
        \$service->statusesFor(\$viewer, ['platform.a']);

        [\$count, \$queries] = \$this->queries(fn () => \$service->statusesFor(\$viewer, ['platform.a']));

        \$this->assertSame(['platform.a'], array_keys(\$service->statusesFor(\$viewer, ['platform.a'])));";
echo substr_count($s, $a), "\n";
$s = str_replace($a, $b, $s);
file_put_contents($f, $s);
