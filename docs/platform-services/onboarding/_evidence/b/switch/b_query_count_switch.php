<?php
/**
 * READ-ONLY on the dev database. The dashboard checklist's cost before and after it asked the engine through one `statusesFor` instead of one `journey()` per journey, for the
 * same people at the same moment (so the same data): the engine part measured both ways, the whole `forUser()` now, and the original class from git for reference.
 *
 * usage: php Docs/platform-services/onboarding/_evidence/b/switch/b_query_count_switch.php
 */
require __DIR__ . '/../../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Errors\OnboardingNotFound;
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Viewer;
use App\Services\Onboarding\NextStepsService;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$root = realpath(__DIR__ . '/../../../../../..');
$src = shell_exec('git -C ' . escapeshellarg($root) . ' show HEAD:app/Services/Onboarding/NextStepsService.php');
$src = str_replace(['namespace App\Services\Onboarding;', 'class NextStepsService'], ['namespace TrackB\Old;', 'class OldNextStepsService'], preg_replace('/^<\?php\s*/', '', $src));
eval($src);
$original = new \TrackB\Old\OldNextStepsService();
$adapter = new NextStepsService();
$engine = new OnboardingService();

$steps = (new ReflectionClassConstant(NextStepsService::class, 'STEPS'))->getValue();
$count = 0;
$ms = 0.0;
DB::listen(function ($q) use (&$count, &$ms) {
    $count++;
    $ms += $q->time;
});
$measure = function (callable $call) use (&$count, &$ms): array {
    $count = 0;
    $ms = 0.0;
    $started = microtime(true);
    $call();

    return [$count, (int) round((microtime(true) - $started) * 1000)];
};

printf("%-20s | %-28s | %-28s | %-24s | %s\n", 'viewer', 'engine part, per journey()', 'engine part, statusesFor()', 'forUser() now (cold/warm)', 'original class (git HEAD)');

foreach ([['administrator t3', 3, 6], ['hr_manager t3', 3, 67], ['employee t3', 3, 7], ['recruiter t7', 7, 454], ['executive t7', 7, 476], ['administrator t15', 15, 479]] as [$label, $tenant, $userId]) {
    $profileId = (int) DB::table('tbluser')->where('id', $userId)->value('user_profile_id');
    $roleKey = RoleKey::forProfileId($profileId);
    $viewer = new Viewer($tenant, $userId, $profileId, $roleKey);

    // the keys and journeys the adapter asks for this role
    $catalogue = CatalogueRegistry::current();
    $keys = [];
    $modules = [];
    foreach ($steps as $old) {
        $step = $old['step'] === null ? null : $catalogue->step($old['step']);
        if ($step !== null && $step->isForRole((string) $roleKey)) {
            $keys[] = $step->key;
            $modules[$step->module()] = true;
        }
    }

    $engine->statusesFor($viewer, $keys);   // warm anything remembered between calls, for both ways
    [$perJourney, $perJourneyMs] = $measure(function () use ($engine, $viewer, $modules) {
        foreach (array_keys($modules) as $module) {
            try {
                $engine->journey($viewer, (string) $module);
            } catch (OnboardingNotFound) {
            }
        }
    });
    [$batched, $batchedMs] = $measure(fn () => $engine->statusesFor($viewer, $keys));
    [$cold, $coldMs] = $measure(fn () => $adapter->forUser($tenant, $userId));
    [$warm, $warmMs] = $measure(fn () => $adapter->forUser($tenant, $userId));
    [$orig, $origMs] = $measure(fn () => $original->forUser($tenant, $userId));

    printf(
        "%-20s | %2d queries %5d ms (%d journeys) | %2d queries %5d ms (%2d keys)   | %2d / %2d queries %4d ms | %2d queries %4d ms\n",
        $label, $perJourney, $perJourneyMs, count($modules), $batched, $batchedMs, count($keys), $cold, $warm, $warmMs, $orig, $origMs
    );
}
