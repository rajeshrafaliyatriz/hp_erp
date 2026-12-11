<?php

namespace App\Console\Commands;

use App\Services\Competency\AssessmentOptionNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reports legacy assessment option shapes and, only with --apply, converts one
 * explicitly named tenant inside a transaction.
 *
 * The default is deliberately dry-run. A live write additionally requires an
 * explicit --connection=live, so an operator cannot accidentally apply a repair
 * to the wrong database by relying on the application's default connection.
 */
class NormalizeLegacyAssessmentOptionsCommand extends Command
{
    protected $signature = 'competency:normalize-assessment-options
        {--tenant= : Exactly one organisation id (required)}
        {--connection= : Database connection; required with --apply}
        {--apply : Convert the reported rows; omitted means read-only dry-run}';

    protected $description = 'Read-only by default: find legacy assessment option maps and show the safe conversion to the current list/text shape.';

    public function handle(): int
    {
        $tenant = $this->tenant();
        if ($tenant === null) {
            $this->error('--tenant must name exactly one positive organisation id.');

            return self::INVALID;
        }

        $connection = $this->option('connection');
        $connection = is_string($connection) && $connection !== ''
            ? $connection
            : (string) config('database.default');

        if (!is_array(config('database.connections.' . $connection))) {
            $this->error("There is no database connection named '{$connection}'.");

            return self::INVALID;
        }

        if ($this->option('apply') && !$this->option('connection')) {
            $this->error('--apply requires an explicit --connection=<name>; dry-run first, then name the intended database.');

            return self::INVALID;
        }

        $db = DB::connection($connection);
        $rows = $db->table('competency_assessment_question')
            ->where('sub_institute_id', $tenant)
            ->where('format', 'mcq')
            ->whereNotNull('options')
            ->get(['id', 'test_id', 'options', 'correct_option']);

        $repairs = [];
        foreach ($rows as $row) {
            $raw = json_decode((string) $row->options, true);
            $normalized = AssessmentOptionNormalizer::question($row->options, $row->correct_option);
            if (!$this->needsRepair($raw, $row->correct_option, $normalized['options'], $normalized['correct'])) {
                continue;
            }

            $responses = $db->table('competency_assessment_response')
                ->where('question_id', $row->id)
                ->get(['id', 'selected_option']);

            $repairs[] = [
                'row' => $row,
                'options' => $normalized['options'],
                'correct' => $normalized['correct'],
                'responses' => $responses,
            ];
        }

        $this->line(sprintf(
            'competency:normalize-assessment-options - %s - connection %s - tenant %d',
            $this->option('apply') ? 'APPLY' : 'DRY RUN (read only)',
            $connection,
            $tenant,
        ));
        $this->line(sprintf('Legacy questions found: %d', count($repairs)));

        foreach ($repairs as $repair) {
            $row = $repair['row'];
            $this->line(sprintf(
                '  question %d (test %d): options %s -> %s; correct %s -> %s',
                $row->id,
                $row->test_id,
                (string) $row->options,
                json_encode($repair['options'], JSON_UNESCAPED_UNICODE),
                (string) $row->correct_option,
                (string) $repair['correct'],
            ));

            foreach ($repair['responses'] as $response) {
                $selected = AssessmentOptionNormalizer::answerText($response->selected_option, $row->options);
                if ($selected !== $response->selected_option) {
                    $this->line(sprintf('    response %d: selected_option %s -> %s', $response->id, (string) $response->selected_option, (string) $selected));
                }
            }
        }

        if (!$this->option('apply')) {
            $this->line('Nothing was changed. Re-run with the same tenant and an explicit connection plus --apply only after reviewing this before-image.');

            return self::SUCCESS;
        }

        $questionUpdates = 0;
        $responseUpdates = 0;
        $db->transaction(function () use ($db, $repairs, &$questionUpdates, &$responseUpdates): void {
            foreach ($repairs as $repair) {
                $row = $repair['row'];
                $changed = $db->table('competency_assessment_question')->where('id', $row->id)->update([
                    'options' => json_encode($repair['options'], JSON_UNESCAPED_UNICODE),
                    'correct_option' => $repair['correct'],
                    'updated_at' => now(),
                ]);
                if ($changed !== 1) {
                    throw new \RuntimeException("Expected exactly one question row to update; question {$row->id} affected {$changed} rows.");
                }
                $questionUpdates++;

                foreach ($repair['responses'] as $response) {
                    $selected = AssessmentOptionNormalizer::answerText($response->selected_option, $row->options);
                    if ($selected === $response->selected_option) {
                        continue;
                    }
                    $changed = $db->table('competency_assessment_response')->where('id', $response->id)->update([
                        'selected_option' => $selected,
                        'updated_at' => now(),
                    ]);
                    if ($changed !== 1) {
                        throw new \RuntimeException("Expected exactly one response row to update; response {$response->id} affected {$changed} rows.");
                    }
                    $responseUpdates++;
                }
            }
        });

        $this->line("Applied {$questionUpdates} question repair(s) and {$responseUpdates} answer repair(s) in one transaction.");

        return self::SUCCESS;
    }

    private function tenant(): ?int
    {
        $value = $this->option('tenant');
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
            return null;
        }

        return (int) $value;
    }

    /** @param mixed $raw */
    private function needsRepair(mixed $raw, mixed $correct, ?array $options, ?string $normalizedCorrect): bool
    {
        if ($options === null) {
            return false;
        }

        $legacyMap = is_array($raw) && !array_is_list($raw);
        $legacyCorrect = $correct !== null
            && !in_array((string) $correct, $options, true)
            && $normalizedCorrect !== null
            && in_array($normalizedCorrect, $options, true);

        return $legacyMap || $legacyCorrect;
    }
}
