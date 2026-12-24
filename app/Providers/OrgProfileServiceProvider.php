<?php

namespace App\Providers;

use App\Domain\OrgProfile\AddressPlaces;
use App\Domain\OrgProfile\GeoAddressPlaces;
use Illuminate\Support\ServiceProvider;

/**
 * Organisation Profile (23 Dec 2026): the id-based sister-company routes. Registers its route file so that `routes/api.php` needs no edit.
 * Contract: docs/organization-management/CONTRACT.md section 6.
 */
class OrgProfileServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The registered-address parser asks the geo master which words are places; a test binds a plain array in its place.
        $this->app->bind(AddressPlaces::class, GeoAddressPlaces::class);
    }

    public function boot(): void
    {
        $routes = base_path('routes/org_profile.php');

        if (is_file($routes)) {
            $this->loadRoutesFrom($routes);
        }
    }
}
