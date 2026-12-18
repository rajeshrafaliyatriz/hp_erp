<?php
/**
 * ONE worker of the parallel-process proof (see e2e_onboarding_race.py): boots the application, waits until a shared start time, then asks the journey factory to start the
 * onboarding of ONE accepted offer of a sentinel organisation, exactly as the workflow step does. Many workers are started at once for the same offer; the database's own
 * final counts decide whether one journey or several were made.
 *
 *   php e2e_onboarding_race_worker.php <tenant 99201|99202> <offer id> <start at, seconds since the epoch, with decimals>
 *
 * Prints ONE line of JSON: the outcome the factory gave, or the exception it threw, and how long the call took. Sentinel organisations only.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Talent\OnboardingJourneyFactory;

[$tenant, $offer, $startAt] = [(int) ($argv[1] ?? 0), (int) ($argv[2] ?? 0), (float) ($argv[3] ?? 0)];
if (! in_array($tenant, [99201, 99202], true) || $offer <= 0) {
    fwrite(STDERR, "REFUSED: sentinel organisations only\n");
    exit(3);
}

$factory = app(OnboardingJourneyFactory::class);   // resolved BEFORE the barrier, so the wait below is the only thing between the workers and the call
while (microtime(true) < $startAt) {
    usleep(100);
}
$began = microtime(true);
try {
    $result = $factory->fromHire($tenant, $offer, null);
    echo json_encode(['outcome' => $result['outcome'], 'ms' => (int) round((microtime(true) - $began) * 1000)]), "\n";
} catch (Throwable $e) {
    echo json_encode(['error' => get_class($e), 'message' => substr($e->getMessage(), 0, 140), 'ms' => (int) round((microtime(true) - $began) * 1000)]), "\n";
}
