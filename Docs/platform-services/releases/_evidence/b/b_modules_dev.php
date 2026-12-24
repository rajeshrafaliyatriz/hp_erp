<?php

// Track B evidence (read-only, default connection = dev): what GET /api/platform/releases/modules answers on dev today, from the same class the route uses.
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Releases\ModuleCatalogue;

foreach (ModuleCatalogue::selectable() as $position => $module) {
    printf("%2d  %-34s %s\n", $position + 1, $module['link'], $module['label']);
}
