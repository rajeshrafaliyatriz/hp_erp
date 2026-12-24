<?php

namespace App\Console\Commands;

use App\Services\Lms\Builder\G2gCompetencyAutopilot;
use Illuminate\Console\Command;

/** Prepares draft courses for competencies that have none, for every organisation whose autopilot is switched on. */
class CompetencyCourseAutopilot extends Command
{
    protected $signature = 'ai:competency-course-autopilot {--institute= : only this organisation} {--force : run even if switched off (an administrator pressed Run now)}';

    protected $description = 'Prepare a draft course for each competency that no course develops yet (organisations that switched the autopilot on)';

    public function handle(G2gCompetencyAutopilot $autopilot): int
    {
        $only = (int) $this->option('institute');
        $insts = $only > 0 ? [$only] : $autopilot->enabledInstitutes();
        foreach ($insts as $inst) {
            $r = $autopilot->runOnce($inst, (bool) $this->option('force') && $only > 0);
            $this->line("institute {$inst}: " . ($r['ran'] ? count($r['created']) . ' course(s) created' . ($r['stopped'] ? ' — ' . $r['stopped'] : '') : $r['reason']));
        }

        return self::SUCCESS;
    }
}
