<?php

namespace App\Console\Commands;

use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use Illuminate\Console\Command;

/**
 * The Master Setup wiring ledger: for every setting of every area, the code that obeys it and whether that code exists. Read only; it prints, it never writes.
 *
 *   php artisan master-setup:wiring           a table
 *   php artisan master-setup:wiring --csv     comma separated, one line per setting and reader (for a spreadsheet or the evidence folder)
 *
 * The exit code is 1 when any setting has no reader or names one that does not exist, so a build can fail on it. That the reader REALLY changes behaviour is proved by
 * tests/Unit/MasterSetup/WiringLedgerTest.php, which sets each setting to two values and asks the reader the same question twice; the last column names its test.
 */
class MasterSetupWiringCommand extends Command
{
    /** The test class that holds an area's flip cases (an area added after Leave policy has a file of its own). */
    private const FLIP_TESTS = [
        'leave.policy' => 'WiringLedgerTest',
        'people.probation_notice' => 'WiringLedgerProbationNoticeTest',
        'capability.scale' => 'WiringLedgerCapabilityScaleTest',
        'task.priority_sla' => 'WiringLedgerTaskSlaTest',
        'performance.rating_scale' => 'WiringLedgerRatingScaleTest',
        'capability.credential_reminders' => 'WiringLedgerCredentialRemindersTest',
        'talent.hiring_stages' => 'WiringLedgerHiringStagesTest',
        'talent.interview_rules' => 'WiringLedgerInterviewRulesTest',
        'crm.outreach_limits' => 'WiringLedgerOutreachLimitsTest',
        'crm.document_numbers' => 'WiringLedgerDocumentNumbersTest',
        'crm.sales_terms' => 'WiringLedgerSalesTermsTest',
        'crm.loss_reasons' => 'WiringLedgerLossReasonsTest',
        'crm.deal_outcomes' => 'WiringLedgerDealOutcomesTest',
        'org.grades' => 'WiringLedgerDesignationGradesTest',
        'documents.retention' => 'WiringLedgerDocumentRetentionTest',
    ];

    protected $signature = 'master-setup:wiring {--csv : Print comma separated lines instead of a table}';

    protected $description = 'Print the Master Setup wiring ledger: each setting, the code that reads it, and whether that code exists';

    public function handle(AreaRegistry $registry): int
    {
        $lines = [];
        $bad = 0;

        foreach ($registry->all() as $areaKey => $area) {
            /** @var Area $area */
            foreach ($area->settings() as $setting) {
                $readers = $setting->readers === [] ? [''] : $setting->readers;
                foreach ($readers as $reader) {
                    $exists = $reader !== '' && Area::readerExists($reader);
                    if (! $exists) {
                        $bad++;
                    }
                    $lines[] = [$areaKey, $setting->key, $reader === '' ? '(none declared)' : $reader, $exists ? 'yes' : 'NO', (self::FLIP_TESTS[$areaKey] ?? 'WiringLedgerTest') . '::test_flipping_a_setting_changes_what_its_reader_does with data set "' . $setting->key . '"'];
                }
            }
        }

        $head = ['area', 'setting', 'reader', 'reader exists', 'flip test'];
        if ($this->option('csv')) {
            $this->line(implode(',', $head));
            foreach ($lines as $line) {
                $this->line(implode(',', array_map(static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"', $line)));
            }
        } else {
            $this->table($head, $lines);
        }

        $summary = $bad === 0 ? count($lines) . ' setting-reader pairs, every reader exists.' : $bad . ' setting-reader pair(s) have no reader or a missing one.';
        // in csv mode the summary goes to the error stream, so a redirect to a file holds only the lines
        $this->option('csv') ? $this->getOutput()->getErrorStyle()->writeln($summary) : $this->line($summary);

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }
}
