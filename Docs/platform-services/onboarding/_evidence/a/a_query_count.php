<?php
/** TRACK A: how many queries one dashboard call costs, old against new, for typical people. READ-ONLY on dev. */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Services\Onboarding\NextStepsService;
use Illuminate\Support\Facades\DB;

$root = realpath(__DIR__ . '/../../../../..');
$src = shell_exec('git -C ' . escapeshellarg($root) . ' show HEAD:app/Services/Onboarding/NextStepsService.php');
$src = str_replace(['namespace App\Services\Onboarding;', 'class NextStepsService'], ['namespace TrackA\Old3;', 'class OldNextStepsService'], preg_replace('/^<\?php\s*/', '', $src));
eval($src);
$old = new \TrackA\Old3\OldNextStepsService();
$new = new NextStepsService();
$count = 0; $ms = 0.0;
DB::listen(function ($q) use (&$count, &$ms) { $count++; $ms += $q->time; });
foreach ([['administrator t3', 3, 6], ['hr_manager t3', 3, 67], ['employee t3', 3, 7], ['recruiter t7', 7, 454], ['executive t7', 7, 476], ['administrator t15', 15, 479]] as [$label, $t, $u]) {
    $count = 0; $ms = 0.0; $old->forUser($t, $u); $oc = $count; $om = $ms;
    $count = 0; $ms = 0.0; $new->forUser($t, $u); $nc = $count; $nm = $ms;
    $count = 0; $ms = 0.0; $new->forUser($t, $u); $nc2 = $count; // second call in the same process (RoleKey cache warm)
    printf("%-20s old %2d queries %6.0f ms   new %2d queries %6.0f ms   (2nd call %2d queries)\n", $label, $oc, $om, $nc, $nm, $nc2);
}
