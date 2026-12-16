<?php

namespace App\Providers;

use App\Http\Middleware\CustomFieldsGuard;
use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldRights;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * Field settings (Platform Services > Field settings): registers its API routes and its guard, so that the shared files that list every other route and middleware
 * (`routes/platform.php`, `bootstrap/app.php`) need no edit. One line in `bootstrap/providers.php` is the only shared change.
 *
 * - `routes/fields.php`: the API under `/api/platform/field-settings`.
 * - `CustomFieldsGuard`: appended to the `api` middleware group. It does nothing for a request that is not an exact method + route match of a `guard` entry in `config/fields.php`.
 */
class FieldsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The registry and the rights read config once per request; sharing one instance keeps a request from rebuilding them for each class that asks.
        $this->app->singleton(EntityRegistry::class, fn () => new EntityRegistry());
        $this->app->singleton(FieldRights::class, fn () => FieldRights::make());
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/fields.php'));

        /** @var Router $router */
        $router = $this->app->make('router');
        $router->pushMiddlewareToGroup('api', CustomFieldsGuard::class);
    }
}
