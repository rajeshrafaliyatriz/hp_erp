<?php

namespace App\Console\Commands;

use App\Services\Lms\Builder\CourseSources\CourseSources;
use App\Services\Lms\Builder\G2gCompetencyAutopilot;
use Illuminate\Console\Command;

/**
 * Prepares draft courses for the items (competencies, skills, ...) that no course covers yet, for every organisation whose
 * autopilot is switched on. One source after another, one organisation after another, one course at a time. The command keeps
 * its old name so the schedule and the competency autopilot that was already switched on carry on unchanged.
 */
class CompetencyCourseAutopilot extends Command
{
    protected $signature = 'ai:competency-course-autopilot {--institute= : only this organisation} {--source= : only this source (competency, skill); default: all} {--force : run even if switched off (an administrator pressed Run now)}';

    protected $description = 'Prepare a draft course for each competency / skill that no course covers yet (organisations that switched the autopilot on)';

    public function handle(): int
    {
        $only = (int) $this->option('institute');
        $sources = $this->option('source') ? [CourseSources::get((string) $this->option('source'))] : array_values(CourseSources::all());
        foreach ($sources as $source) {
            $autopilot = new G2gCompetencyAutopilot(null, null, $source);
            $insts = $only > 0 ? [$only] : $autopilot->enabledInstitutes();
            foreach ($insts as $inst) {
                $r = $autopilot->runOnce($inst, (bool) $this->option('force') && $only > 0);
                $this->line("{$source->key()} / institute {$inst}: " . ($r['ran'] ? count($r['created']) . ' course(s) created' . ($r['stopped'] ? ' — ' . $r['stopped'] : '') : $r['reason']));
            }
        }

        return self::SUCCESS;
    }
}
