<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Employee record (23 Dec 2026): the new routes behind the Employee Details drawer (emergency contacts, level of responsibility and responsibilities, reporting, certificates, history, options).
 * Registers its route file so that `routes/api.php` needs no edit; one line in `bootstrap/providers.php` is the only shared change. Contract: docs/organization-management/CONTRACT.md.
 */
class EmployeeRecordServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $routes = base_path('routes/employee_record.php');

        if (is_file($routes)) {
            $this->loadRoutesFrom($routes);
        }
    }
}
