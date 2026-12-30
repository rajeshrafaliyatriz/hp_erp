<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Tasks and the job-role duties they are instances of (S1, 30 Dec 2026): the routes of the duty suggestions and of the "Duty links" list. Registers its one route file so that `routes/api.php` needs no
 * edit; one line in `bootstrap/providers.php` is the only shared change.
 *
 *   routes/duty_links.php   GET api/task-management/duty-suggestions, GET api/task-management/duty-link-proposals, POST .../approve and .../skip
 */
class DutyLinksRoutesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $path = base_path('routes/duty_links.php');

        if (is_file($path)) {
            $this->loadRoutesFrom($path);
        }
    }
}
