<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Talent hiring (26 Dec 2026): the routes of the interviewer portal, the round-wise tests and the candidate report.
 * Registers its two route files so that `routes/api.php` needs no edit; one line in `bootstrap/providers.php` is the only shared change.
 * Plan: docs/talent-management/_evidence/2026-12-26-interviewer/PLAN-approved-2026-12-26.md
 *
 *   routes/talent_assessment.php   the candidate report, the shortlist decision, the round-wise tests and papers
 *   routes/talent_interviews.php   "My interviews" (employees), the outside-guest door, the HR side of the interview participants
 *   routes/talent_exit.php         the two doors of an exit (close work access, switch off the login, restore) and the handover list (S2 / E, 30 Dec 2026)
 */
class TalentHiringRoutesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach (['routes/talent_assessment.php', 'routes/talent_interviews.php', 'routes/talent_exit.php'] as $file) {
            $path = base_path($file);

            if (is_file($path)) {
                $this->loadRoutesFrom($path);
            }
        }
    }
}
