<?php

namespace App\Console\Commands;

use App\Services\TaskManagement\DutyLinks;
use Illuminate\Console\Command;

/**
 * DRY RUN ONLY: which of an organisation's tasks that carry no job-role duty look like one, and which (S1, 30 Dec 2026, item B).
 *
 * This command never writes a link and has no option to. It reads the tasks with no duty and the duties of their assignees' roles, ranks them with the same matcher the Assign Task suggestions use
 * (`DutyMatcher`, at `DutyLinks::PROPOSAL_THRESHOLD`) and says how many it would propose. A link is written only when a manager says yes in Task Management > Duty links (`POST api/task-management/duty-link-proposals/approve`),
 * one task at a time, with an audit entry. The optional CSV holds ids and scores only (no task text, no name), so it can sit in an evidence folder.
 *
 *   php artisan tasks:duty-link-proposals --org=6 [--csv=path/to/file.csv] [--limit=5000]
 */
class TasksDutyLinkProposals extends Command
{
    protected $signature = 'tasks:duty-link-proposals
                            {--org= : The organisation (sub_institute_id)}
                            {--csv= : Write the proposals (task id, assignee id, duty id, score; no text) to this file}
                            {--limit=5000 : The most tasks to read}';

    protected $description = 'DRY RUN ONLY: list the tasks with no job-role duty and the duty each looks like. Writes nothing to the database.';

    public function handle(DutyLinks $links): int
    {
        $org = (int) $this->option('org');
        if ($org <= 0) {
            $this->error('Give the organisation: --org=<sub_institute_id>.');

            return self::FAILURE;
        }

        $limit = max(1, (int) $this->option('limit'));
        $out = $links->proposals($org, null, PHP_INT_MAX >> 8, 0, $limit);

        $bands = ['0.90 and over' => 0, '0.70 to 0.90' => 0, '0.50 to 0.70' => 0];
        foreach ($out['items'] as $item) {
            $bands[$item['score'] >= 0.9 ? '0.90 and over' : ($item['score'] >= 0.7 ? '0.70 to 0.90' : '0.50 to 0.70')]++;
        }

        $this->info('Organisation ' . $org . ': ' . $out['scanned'] . ' task(s) with no duty read, ' . count($out['items']) . ' with a proposal at or above ' . DutyLinks::PROPOSAL_THRESHOLD . '.');
        foreach ($bands as $band => $count) {
            $this->line(sprintf('  %-14s %d', $band, $count));
        }

        $csv = (string) $this->option('csv');
        if ($csv !== '') {
            $lines = ['task_id,assignee_id,duty_id,score'];
            foreach ($out['items'] as $item) {
                $lines[] = $item['task_id'] . ',' . $item['assignee_id'] . ',' . $item['duty_id'] . ',' . $item['score'];
            }
            file_put_contents($csv, implode("\n", $lines) . "\n");
            $this->line('Wrote ' . count($out['items']) . ' row(s) to ' . $csv . '.');
        }

        $this->comment('Nothing was written. A manager approves each link in Task Management > Duty links.');

        return self::SUCCESS;
    }
}
