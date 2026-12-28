<?php

namespace App\Providers;

use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\SubjectFacts;
use App\Services\Competency\CredentialWindows;
use App\Services\Talent\HiringStages;
use App\Services\Talent\InterviewPolicy;
use App\Services\TaskManagement\TaskSla;
use Illuminate\Support\ServiceProvider;

/**
 * Platform Services > Master Setup: registers its API routes and its singletons, so that the shared route files (`routes/platform.php`, `bootstrap/app.php`) need no edit.
 * One line in `bootstrap/providers.php` is the only shared change.
 */
class MasterSetupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AreaRegistry::class, fn () => new AreaRegistry());
        $this->app->singleton(PolicyStore::class, fn () => new PolicyStore());
        $this->app->bind(SubjectFacts::class, DbSubjectFacts::class);
        $this->app->singleton(Resolver::class, fn ($app) => new Resolver($app->make(PolicyStore::class), $app->make(SubjectFacts::class)));
        // one per request (and per queued job): a register page of 200 credentials asks the organisation's windows once, and a long-running worker never keeps yesterday's answer
        $this->app->scoped(CredentialWindows::class, fn ($app) => new CredentialWindows($app->make(Resolver::class)));
        // the same for the words of the hiring stages: a dashboard that names four funnel steps asks the organisation's words once
        $this->app->scoped(HiringStages::class, fn ($app) => new HiringStages($app->make(Resolver::class)));
        // and for the interview rules (Talent > Interview rules): a sweep that judges hundreds of interviews of a few organisations asks each organisation's rules once
        $this->app->scoped(InterviewPolicy::class, fn ($app) => new InterviewPolicy($app->make(Resolver::class)));
        // and for the words of the four task priorities (Urgent can be "P1"): a task list, its filters, a report and a chart ask the organisation's words once per request. No closure: the
        // container builds it exactly as it always did (the same Resolver, the same calendar), only now once per request
        $this->app->scoped(TaskSla::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/master_setup.php'));
    }
}
