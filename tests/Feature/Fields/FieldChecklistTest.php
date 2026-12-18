<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Tests\TestCase;

/**
 * THE MODULE-BY-MODULE CHECKLIST CANNOT QUIETLY FALL BEHIND.
 *
 * `Docs/platform-services/field-settings/CHECKLIST.md` is made by `_evidence/census/make_checklist.py` from the generated census (every form and record table of the product) and the registry.
 * "Every module is connected" is only a claim a person can check if every entity of the census has a row that says DONE, NOT APPLICABLE (with the reason) or NOT REACHED (with what it
 * needs), so these tests fail when the census gains an entity with no row, when a registered record is not DONE, when a row has no reason, and when the readable file is not the one made
 * from the rows. They read the tracked, lower-case `docs/` folder and never skip: a missing file is a failure.
 */
final class FieldChecklistTest extends TestCase
{
    private const FOLDER = 'docs/platform-services/field-settings/';

    private const VERDICTS = ['DONE', 'NOT APPLICABLE', 'NOT REACHED'];

    /** @return list<array<string, string>> */
    private function csv(string $relative): array
    {
        $file = base_path(self::FOLDER . $relative);
        $this->assertFileExists($file, "{$relative} is part of the repository: re-run _evidence/census/make_checklist.py");

        $handle = fopen($file, 'rb');
        $header = fgetcsv($handle);
        $rows = [];

        while (($row = fgetcsv($handle)) !== false) {
            if (count($row) === count($header)) {
                $rows[] = array_combine($header, $row);
            }
        }

        fclose($handle);

        return $rows;
    }

    public function test_every_entity_of_the_census_has_exactly_one_row(): void
    {
        $census = array_column($this->csv('_evidence/census/entities.csv'), 'entity_key');
        $checklist = array_column($this->csv('_evidence/checklist.csv'), 'entity_key');

        $this->assertNotEmpty($census);
        $this->assertSame([], array_values(array_diff($census, $checklist)), 'these entities of the census have no row in the checklist: re-run make_checklist.py');
        $this->assertSame([], array_values(array_diff($checklist, $census)), 'these rows of the checklist name an entity the census no longer has');
        $this->assertSame(count($census), count(array_unique($checklist)), 'an entity has more than one row');
        $this->assertSame(count($census), count($checklist));
    }

    public function test_every_row_has_a_verdict_and_says_why(): void
    {
        foreach ($this->csv('_evidence/checklist.csv') as $row) {
            $this->assertContains($row['verdict'], self::VERDICTS, "{$row['entity_key']}: a row is DONE, NOT APPLICABLE or NOT REACHED, never 'not started' or blank");
            $this->assertNotSame('', trim($row['reason']), "{$row['entity_key']}: every row says why");

            if ($row['verdict'] === 'NOT APPLICABLE') {
                $this->assertMatchesRegularExpression('/^A[1-4]$/', $row['rule'], "{$row['entity_key']}: a NOT APPLICABLE row names the rule that closed it");
            }

            if ($row['verdict'] === 'NOT REACHED') {
                $this->assertSame('B', $row['rule']);
                $this->assertNotSame('', trim($row['needs']), "{$row['entity_key']}: a NOT REACHED row says what adopting it needs");
            }
        }
    }

    public function test_the_registered_records_are_exactly_the_ones_that_are_done(): void
    {
        $registered = array_keys((new EntityRegistry())->all());
        $done = array_column(array_filter($this->csv('_evidence/checklist.csv'), static fn (array $row): bool => $row['verdict'] === 'DONE'), 'record_table');

        sort($registered);
        sort($done);

        $this->assertSame($registered, $done, 'a record is DONE when, and only when, it is in config/fields.php: adopt a record, then re-run make_checklist.py (and write its surface matrix there)');
    }

    public function test_the_readable_checklist_is_the_one_made_from_the_rows(): void
    {
        $rows = $this->csv('_evidence/checklist.csv');
        $counts = array_count_values(array_column($rows, 'verdict'));
        $markdown = (string) file_get_contents(base_path(self::FOLDER . 'CHECKLIST.md'));

        $this->assertStringContainsString('**' . count($rows) . ' entities**', $markdown);

        foreach (['DONE', 'NOT APPLICABLE', 'NOT REACHED'] as $verdict) {
            $this->assertMatchesRegularExpression('/\| \*\*' . $verdict . '\*\* \| ' . ($counts[$verdict] ?? 0) . ' \|/', $markdown, "the readable file says a different number of {$verdict} rows than the rows do");
        }
    }

    public function test_the_jobrole_task_candidate_is_closed_when_no_frontend_form_or_writer_exists(): void
    {
        $row = current(array_filter($this->csv('_evidence/checklist.csv'), static fn (array $item): bool => $item['record_table'] === 's_user_jobrole_task'));

        $this->assertIsArray($row);
        $this->assertSame('NOT APPLICABLE', $row['verdict']);
        $this->assertSame('A3', $row['rule']);
        $this->assertStringContainsString('no current g2gv0 form or frontend caller', strtolower($row['reason']));
    }

    public function test_the_jobrole_candidate_is_closed_when_only_read_only_lookups_exist(): void
    {
        $row = current(array_filter($this->csv('_evidence/checklist.csv'), static fn (array $item): bool => $item['record_table'] === 's_user_jobrole'));

        $this->assertIsArray($row);
        $this->assertSame('NOT APPLICABLE', $row['verdict']);
        $this->assertSame('A3', $row['rule']);
        $this->assertStringContainsString('no current g2gv0 form or frontend caller', strtolower($row['reason']));
    }

    public function test_product_claim_candidate_is_closed_when_no_frontend_form_or_writer_exists(): void
    {
        $row = current(array_filter($this->csv('_evidence/checklist.csv'), static fn (array $item): bool => $item['record_table'] === 'g2g_product_claims'));

        $this->assertIsArray($row);
        $this->assertSame('NOT APPLICABLE', $row['verdict']);
        $this->assertSame('A3', $row['rule']);
        $this->assertStringContainsString('no current g2gv0 form or frontend caller', strtolower($row['reason']));
    }

    public function test_product_master_candidate_is_closed_when_no_frontend_form_or_writer_exists(): void
    {
        $row = current(array_filter($this->csv('_evidence/checklist.csv'), static fn (array $item): bool => $item['record_table'] === 'g2g_product_master'));

        $this->assertIsArray($row);
        $this->assertSame('NOT APPLICABLE', $row['verdict']);
        $this->assertSame('A3', $row['rule']);
        $this->assertStringContainsString('no current g2gv0 form or frontend caller', strtolower($row['reason']));
    }

    public function test_user_profile_master_is_closed_as_administration_settings(): void
    {
        $row = current(array_filter($this->csv('_evidence/checklist.csv'), static fn (array $item): bool => $item['record_table'] === 'tbluserprofilemaster'));

        $this->assertIsArray($row);
        $this->assertSame('NOT APPLICABLE', $row['verdict']);
        $this->assertSame('A4', $row['rule']);
        $this->assertStringContainsString('administration', strtolower($row['reason']));
    }

    public function test_group_delegate_pointer_is_closed_when_no_user_authored_record_form_or_writer_exists(): void
    {
        $row = current(array_filter($this->csv('_evidence/checklist.csv'), static fn (array $item): bool => $item['record_table'] === 'group_delegates'));

        $this->assertIsArray($row);
        $this->assertSame('NOT APPLICABLE', $row['verdict']);
        $this->assertSame('A3', $row['rule']);
        $this->assertStringContainsString('technical pointer', strtolower($row['reason']));
    }
}
