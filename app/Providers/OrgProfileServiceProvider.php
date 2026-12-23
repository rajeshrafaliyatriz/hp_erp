<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Organisation Profile (23 Dec 2026): the id-based sister-company routes. Registers its route file so that `routes/api.php` needs no edit.
 * Contract: docs/organization-management/CONTRACT.md section 6.
 */
class OrgProfileServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $routes = base_path('routes/org_profile.php');

        if (is_file($routes)) {
            $this->loadRoutesFrom($routes);
        }
    }
}
