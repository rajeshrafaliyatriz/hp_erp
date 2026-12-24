<?php
require __DIR__ . '/../../../../../vendor/autoload.php';
use App\Domain\Onboarding\Catalogue\{CatalogueRegistry, Gate, Journey, Step};
use App\Domain\Onboarding\Proof\Proof;
$s = new Step('hrms.holidays', 'setup', 'org', 'Add your holidays', 'why', 'done when', Gate::edit('/x/y'), 'Open', '/x/y', ['hr_manager'], Proof::rows('hrms_holidays', 1, noun: 'holiday'), [], true);
$j = new Journey('hrms', 'HRMS', 'Leave', [$s]);
$r = CatalogueRegistry::using([$j]);
echo count($r->steps()), ' ', json_encode($s->proof->describe()), ' ', json_encode(CatalogueRegistry::default()->journeys()), "\n";
