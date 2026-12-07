<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoBackfiller;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * geo:backfill / GeoBackfiller: certain matches only, NULL ids only, nothing overwritten, a dry run writes nothing, a re-run writes nothing new, and undo puts back exactly what was written.
 */
class GeoBackfillTest extends TestCase
{
    use BuildsGeoWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGeoWorld();
        $this->buildGeoHostTable('company');
        $this->buildGeoHostTable('lead');
        $this->buildGeoHostTable('signal', ['company_id']);
        $this->insertRows('g2g_companies', [
            ['id' => 1, 'name' => 'A', 'state' => 'Gujarat', 'location' => 'Navrangpura, Ahmedabad - 380009'],
            ['id' => 2, 'name' => 'B', 'state' => null, 'location' => 'Pune, Maharashtra'],
            ['id' => 3, 'name' => 'C', 'state' => 'Atlantis', 'location' => null],
            ['id' => 4, 'name' => 'D', 'state' => null, 'location' => null],
            ['id' => 5, 'name' => 'E', 'state' => null, 'location' => 'Aurangabad'],
            ['id' => 6, 'name' => 'F', 'state' => 'Karnataka', 'location' => 'Bengaluru', 'state_id' => $this->stateId('KA'), 'city_id' => $this->cityId('Bengaluru', 'KA')],
        ]);
        $this->insertRows('g2g_company_opportunities', [
            ['id' => 1, 'name' => 'S1', 'company_id' => 1], ['id' => 2, 'name' => 'S2', 'company_id' => 3], ['id' => 3, 'name' => 'S3', 'company_id' => 6],
        ]);
        $this->insertRows('crm_leads', [
            ['id' => 1, 'name' => 'L1', 'state' => 'Gujarat', 'city' => 'Surat', 'country' => null],
            ['id' => 2, 'name' => 'L2', 'state' => 'Orissa', 'city' => null, 'country' => null],
            ['id' => 3, 'name' => 'L3', 'state' => null, 'city' => 'Salem', 'country' => null],
            ['id' => 4, 'name' => 'L4', 'state' => null, 'city' => 'Ahmedabad', 'country' => 'India'],
            ['id' => 5, 'name' => 'L5', 'state' => 'Maharashtra', 'city' => 'Pune', 'country' => 'India', 'state_id' => $this->stateId('GJ'), 'city_id' => null],
            ['id' => 6, 'name' => 'L6', 'state' => null, 'city' => null, 'country' => null, 'postal_code' => '380009'],
        ]);
    }

    /** One insert per row: the rows do not all carry the same columns. @param list<array<string, mixed>> $rows */
    private function insertRows(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            DB::table($table)->insert($row);
        }
    }

    private function backfiller(): GeoBackfiller
    {
        return new GeoBackfiller($this->geoResolver());
    }

    private function row(string $table, int $id): object
    {
        return DB::table($table)->find($id);
    }

    public function test_a_dry_run_counts_what_it_would_write_and_writes_nothing(): void
    {
        $before = [DB::table('g2g_companies')->orderBy('id')->get()->toArray(), DB::table('crm_leads')->orderBy('id')->get()->toArray()];

        $r = $this->backfiller()->run(['company', 'lead'], false);

        // companies: A and B match; C (Atlantis) and E (Aurangabad is in two states) do not; D has no words; F already has ids and is not even looked at
        $this->assertSame(['checked' => 5, 'matched_city' => 2, 'matched_state' => 0, 'unmatched' => 2, 'no_text' => 1, 'written' => 2],
            array_intersect_key($r['company'], array_flip(['checked', 'matched_city', 'matched_state', 'unmatched', 'no_text', 'written'])));
        // leads: L1 and L4 city; L2 state through the alias Orissa; L3 "Salem" alone, no country: not guessed; L6 only a PIN; L5 already has a state id
        $this->assertSame(['checked' => 5, 'matched_city' => 2, 'matched_state' => 1, 'unmatched' => 1, 'no_text' => 1, 'written' => 3],
            array_intersect_key($r['lead'], array_flip(['checked', 'matched_city', 'matched_state', 'unmatched', 'no_text', 'written'])));
        $this->assertEqualsCanonicalizing(['state: Atlantis', 'location: Aurangabad'], array_column($r['company']['samples'], 'text'), 'the unmatched words are listed so a person can read them');
        $this->assertSame([], $r['company']['ids'], 'a dry run has written no ids');
        $this->assertEquals($before, [DB::table('g2g_companies')->orderBy('id')->get()->toArray(), DB::table('crm_leads')->orderBy('id')->get()->toArray()], 'not one cell changed');
    }

    public function test_apply_writes_only_certain_matches_into_null_ids_and_says_backfill(): void
    {
        $r = $this->backfiller()->run(['company', 'lead'], true);

        $a = $this->row('g2g_companies', 1);
        $this->assertSame($this->stateId('GJ'), (int) $a->state_id);
        $this->assertSame($this->cityId('Ahmedabad', 'GJ'), (int) $a->city_id);
        $this->assertSame('backfill', $a->geo_source);
        $this->assertSame('380009', $a->postal_code, 'the PIN of the words is kept as the postal code');
        $this->assertSame('Gujarat', $a->state, 'the words that were there are untouched');

        $b = $this->row('g2g_companies', 2);
        $this->assertSame($this->cityId('Pune', 'MH'), (int) $b->city_id);
        $this->assertSame('Maharashtra', $b->state, 'an EMPTY word is filled with the catalogue name');

        foreach ([3, 4, 5] as $id) {
            $this->assertNull($this->row('g2g_companies', $id)->state_id, "company {$id} could not be matched with certainty and stays as it was");
        }
        $f = $this->row('g2g_companies', 6);
        $this->assertSame($this->cityId('Bengaluru', 'KA'), (int) $f->city_id);
        $this->assertNull($f->geo_source, 'a row that already had ids is not touched');

        $l2 = $this->row('crm_leads', 2);
        $this->assertSame($this->stateId('OR'), (int) $l2->state_id);
        $this->assertNull($l2->city_id);
        $this->assertSame($this->cityId('Surat', 'GJ'), (int) $this->row('crm_leads', 1)->city_id);
        $this->assertSame($this->cityId('Ahmedabad', 'GJ'), (int) $this->row('crm_leads', 4)->city_id, 'a country box that says India lets a lone city resolve');
        $this->assertNull($this->row('crm_leads', 3)->state_id, 'Salem with no country is not guessed');
        $l5 = $this->row('crm_leads', 5);
        $this->assertSame($this->stateId('GJ'), (int) $l5->state_id, 'an id that was there is never replaced, even when the words disagree');
        $this->assertNull($l5->city_id, 'and a city of ANOTHER state is not attached to it');
        $this->assertSame([1, 2], $r['company']['ids']);
        $this->assertSame([1, 2, 4], $r['lead']['ids']);
    }

    public function test_a_child_takes_its_parents_place_and_a_second_run_writes_nothing(): void
    {
        $first = $this->backfiller()->run(['company', 'signal'], true);

        $this->assertSame(2, $first['signal']['from_parent'], 'S1 (company A, filled a moment ago) and S3 (company F, already placed)');
        $this->assertSame($this->cityId('Ahmedabad', 'GJ'), (int) $this->row('g2g_company_opportunities', 1)->city_id);
        $this->assertSame($this->cityId('Bengaluru', 'KA'), (int) $this->row('g2g_company_opportunities', 3)->city_id);
        $this->assertNull($this->row('g2g_company_opportunities', 2)->state_id, 'S2: its company has no place, so the signal has none either (its run scope is not evidence)');

        $second = $this->backfiller()->run(['company', 'signal', 'lead'], true);
        $this->assertSame(0, $second['company']['written']);
        $this->assertSame(0, $second['signal']['written']);
        $this->assertSame(['checked' => 3, 'unmatched' => 2, 'no_text' => 1], array_intersect_key($second['company'], array_flip(['checked', 'unmatched', 'no_text'])), 'only the three that could not be matched are looked at again');
    }

    public function test_undo_puts_back_exactly_the_rows_a_backfill_wrote_and_only_while_they_say_backfill(): void
    {
        $applied = $this->backfiller()->run(['company'], true);
        DB::table('g2g_companies')->where('id', 2)->update(['geo_source' => 'selected']);   // a person has since confirmed company 2

        $undone = $this->backfiller()->undo(['company' => ['ids' => $applied['company']['ids']]]);

        $this->assertSame(['company' => 1], $undone, 'company 2 is a person\'s now and stays');
        $a = $this->row('g2g_companies', 1);
        $this->assertNull($a->state_id);
        $this->assertNull($a->city_id);
        $this->assertNull($a->geo_source);
        $this->assertSame($this->cityId('Pune', 'MH'), (int) $this->row('g2g_companies', 2)->city_id);
    }

    public function test_a_kind_whose_columns_are_not_on_the_host_is_skipped_not_failed(): void
    {
        $r = $this->backfiller()->run(['organization'], false);

        $this->assertFalse($r['organization']['ready']);
        $this->assertSame(0, $r['organization']['checked']);
    }

    public function test_the_command_defaults_to_a_dry_run_validates_its_options_and_saves_a_summary(): void
    {
        $file = sys_get_temp_dir() . '/geo-backfill-' . bin2hex(random_bytes(3)) . '.json';

        $this->artisan('geo:backfill', ['--entity' => 'lead', '--save' => $file])->expectsOutputToContain('DRY RUN')->assertExitCode(0);
        $this->assertNull($this->row('crm_leads', 1)->state_id);
        $this->assertFalse(json_decode((string) file_get_contents($file), true)['applied']);

        $this->artisan('geo:backfill', ['--entity' => 'lead', '--apply' => true, '--save' => $file])->expectsOutputToContain('APPLIED')->assertExitCode(0);
        $this->assertNotNull($this->row('crm_leads', 1)->state_id);

        $this->artisan('geo:backfill', ['--undo' => $file])->assertExitCode(0);
        $this->assertNull($this->row('crm_leads', 1)->state_id, 'undo from the saved file');

        $this->artisan('geo:backfill', ['--entity' => 'nope'])->assertExitCode(2);
        $this->artisan('geo:backfill', ['--limit' => '0'])->assertExitCode(2);
        $this->artisan('geo:backfill', ['--undo' => '/no/such/file.json'])->assertExitCode(2);
        @unlink($file);
    }
}
