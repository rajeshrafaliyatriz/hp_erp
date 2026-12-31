<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * "Needs your attention" (30 Dec 2026): the route that tells the card which findings already have a task. Registers its one route file so that `routes/api.php` needs no edit; one line in
 * `bootstrap/providers.php` is the only shared change.
 *
 *   routes/finding_tasks.php   GET api/task-management/finding-tasks
 */
class FindingTasksRoutesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $path = base_path('routes/finding_tasks.php');

        if (is_file($path)) {
            $this->loadRoutesFrom($path);
        }
    }
}
