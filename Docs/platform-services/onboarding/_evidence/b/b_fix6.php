<?php
$root = __DIR__ . '/../../../../../';
$f = $root . 'tests/Feature/Onboarding/OnboardingApiTest.php';
$s = file_get_contents($f);
$a = "    public function test_the_management_right_is_its_own_row_and_other_rights_do_not_open_people(): void";
$b = "    public function test_the_service_refuses_people_on_its_own_even_when_the_route_is_not_in_the_way(): void
    {
        \$admin = \$this->person('administrator', \$this->allFixtureRights());
        \$noRole = new \App\Domain\Onboarding\Viewer(self::T, \$admin['id'], null, null);
        \$service = new \App\Domain\Onboarding\OnboardingService();

        foreach ([\$this->viewerOf(\$admin), \$noRole] as \$viewer) {
            try {
                \$service->people(\$viewer);
                \$this->fail('people were listed to somebody without the right');
            } catch (\App\Domain\Onboarding\Errors\OnboardingForbidden) {
                \$this->addToAssertionCount(1);
            }
        }

        \$this->giveManageRight(\$admin);
        \$this->assertSame(1, \$service->people(\$this->viewerOf(\$admin))['total']);
    }

" . $a;
echo substr_count($s, $a), "\n";
file_put_contents($f, str_replace($a, $b, $s));
