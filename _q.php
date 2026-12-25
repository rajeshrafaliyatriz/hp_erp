<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$c = app(App\Http\Controllers\AI\ModuleAutomationController::class); echo "controller resolves: ", get_class($c), "\n";
$p = app(App\Services\Lms\Builder\G2gCompetencyAutopilot::class); echo "autopilot default source: ", $p->source()->key(), "\n";
$i = app(App\Domain\AI\ModuleAutomation\G2gCourseIntent::class); echo "intent resolves: ", get_class($i), "\n";
$scope = new App\Services\Ai\AiRequestScope(1, 'administrator', 1, [1], null, null, true, false);
$plan = $i->plan(App\Services\Lms\Builder\CourseSources\CourseSources::get('skill'), 'x', ['department' => '1055'], '', $scope);
echo "real plan (read only): total={$plan['total']} todo={$plan['todo']} agents=", implode(',', array_map(fn($a)=>$a['origin'], $plan['agents'])), "\n";
