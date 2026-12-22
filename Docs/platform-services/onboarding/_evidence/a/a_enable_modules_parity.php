<?php
/** TRACK A: the one rule kept locally (enable_modules) counts the screens a profile may open. Old `viewableMenus` against new `openableScreens`, for EVERY profile on dev. READ-ONLY. */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Services\Onboarding\NextStepsService;
use Illuminate\Support\Facades\DB;

$root = realpath(__DIR__ . '/../../../../..');
$src = shell_exec('git -C ' . escapeshellarg($root) . ' show HEAD:app/Services/Onboarding/NextStepsService.php');
$src = str_replace(['namespace App\Services\Onboarding;', 'class NextStepsService'], ['namespace TrackA\Old2;', 'class OldNextStepsService'], preg_replace('/^<\?php\s*/', '', $src));
eval($src);
$old = new \TrackA\Old2\OldNextStepsService();
$new = new NextStepsService();
$call = function (object $o, string $m, array $a) { $r = new ReflectionMethod($o, $m); $r->setAccessible(true); return $r->invokeArgs($o, $a); };

$profiles = DB::table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'name']);
$mismatch = 0; $zero = 0; $n = 0;
foreach ($profiles as $p) {
    $tenant = (int) $p->sub_institute_id;
    $o = count($call($old, 'viewableMenus', [(int) $p->id, $tenant]));
    $w = $call($new, 'openableScreens', [(int) $p->id, $tenant]);
    $n++;
    if ($o !== $w) { $mismatch++; echo "MISMATCH profile {$p->id} tenant {$tenant}: old {$o} new {$w}\n"; }
    if ($w === 0) { $zero++; }
}
echo "profiles compared: $n   mismatches: $mismatch   profiles that can open no screen (enable_modules would fire for an administrator): $zero\n";
// and the profile id 0 / unknown
echo "profile 0: old ", count($call($old, 'viewableMenus', [0, 1])), " new ", $call($new, 'openableScreens', [0, 1]), "\n";
