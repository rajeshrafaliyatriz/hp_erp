<?php
$root = __DIR__ . '/../../../../../';
$f = $root . 'tests/Feature/Onboarding/LifecycleTest.php';
$s = file_get_contents($f);
$a = "        foreach ([\$noKey, \$noProfile] as \$person) {
            \$viewer = new Viewer(\$person['tenant'], \$person['id'], \$person['profile'], \App\Support\RoleKey::forProfileId(\$person['profile']));
            \$overview";
$b = "        // the way the controller builds them: from the token's own user, so a user with no profile has none
        \$scope = fn (array \$person, ?int \$profile) => new \App\Services\Ai\AiRequestScope(\$person['id'], 'staff', \$person['tenant'], [\$person['tenant']], \$profile, null, false, false);

        foreach ([Viewer::fromScope(\$scope(\$noKey, \$noKey['profile'])), Viewer::fromScope(\$scope(\$noProfile, null))] as \$viewer) {
            \$overview";
echo substr_count($s, $a), "\n";
file_put_contents($f, str_replace($a, $b, $s));
$g = $root . 'tests/Unit/Onboarding/CatalogueStructureTest.php';
$t = file_get_contents($g);
file_put_contents($g, str_replace("use PHPUnit\Framework\TestCase;", "use Tests\TestCase;", $t));
