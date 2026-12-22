<?php
/**
 * TRACK A: is /api/organization/setup-status the SAME concept as the engine's `organization` journey? READ-ONLY on dev.
 * For every organisation it runs the controller's own six measurements (by reflection, no HTTP) next to the engine's proofs for the steps that look alike.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Proof\ProofContext;
use App\Http\Controllers\Api\Organization\OrganizationSetupController;
use Illuminate\Support\Facades\DB;

$controller = new OrganizationSetupController();
$call = function (string $method, int $tenant) use ($controller) {
    $m = new ReflectionMethod($controller, $method);
    $m->setAccessible(true);

    return $m->invoke($controller, $tenant);
};
$registry = CatalogueRegistry::current();
$engine = function (string $key, int $tenant) use ($registry) {
    return $registry->step($key)->proof->evaluate(new ProofContext($tenant, 0))->done;
};

$pairs = [   // wizard key => [controller method, engine step keys that must ALL be done for the same sentence]
    'profile' => ['profileStep', ['organization.profile']],
    'roles' => ['rolesStep', ['organization.roles']],
    'modules' => ['modulesStep', []],
    'departments' => ['departmentsStep', ['organization.departments']],
    'people' => ['peopleStep', ['organization.people']],
    'capability' => ['capabilityStep', ['competency.competencies', 'competency.good_looks_like']],
];

$tenants = DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($t) => (int) $t)->all();
$agree = array_fill_keys(array_keys($pairs), 0);
$disagree = array_fill_keys(array_keys($pairs), []);
printf("%-8s %s\n", 'tenant', implode('  ', array_map(fn ($k) => str_pad($k, 22), array_keys($pairs))));
foreach ($tenants as $tenant) {
    $row = [];
    foreach ($pairs as $key => [$method, $stepKeys]) {
        $wizard = $call($method, $tenant)['done'];
        if ($stepKeys === []) {
            $row[] = str_pad('wizard=' . ($wizard ? 'done' : 'todo') . ' engine=n/a', 22);
            continue;
        }
        $eng = true;
        foreach ($stepKeys as $k) {
            $eng = $eng && $engine($k, $tenant);
        }
        $row[] = str_pad('w=' . ($wizard ? 'done' : 'todo') . ' e=' . ($eng ? 'done' : 'todo') . ($wizard === $eng ? '' : ' DIFF'), 22);
        if ($wizard === $eng) {
            $agree[$key]++;
        } else {
            $disagree[$key][] = $tenant;
        }
    }
    printf("%-8s %s\n", $tenant, implode('  ', $row));
}
echo "\norganisations compared: ", count($tenants), "\n";
foreach ($pairs as $key => [$m, $stepKeys]) {
    if ($stepKeys === []) {
        echo str_pad($key, 12), "no engine step (the catalogue rejected it: it is a module switch, not a measured action)\n";
        continue;
    }
    echo str_pad($key, 12), "agree ", $agree[$key], " / ", count($tenants), "   disagree on tenants: ", json_encode($disagree[$key]), "\n";
}
