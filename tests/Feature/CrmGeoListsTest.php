<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsCrmGeoWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsGeoWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * The Region > State > City filter and its options on the four CRM lists (GEO-CONTRACT 2.2, T2 item 1 and 4): Leads, Organizations, Contacts and Opportunities each take `zone`, `state`,
 * `city` (comma lists, `none` = Not recorded), AND them with the search and every other filter, apply them to their CSV export as well, and answer `geo_facets` (when `geo_facets=1`)
 * with options whose counts never promise rows that are not there. The same eight records are made on each list, on the places of tests/Fixtures/geo:
 *
 *   Alpha School    Ahmedabad, Gujarat (west)     Beta School   Ahmedabad, Gujarat      Gamma Trust   Surat, Gujarat        Delta School   Pune, Maharashtra (west)
 *   Epsilon School  Patna, Bihar (east)           Zeta Trust    Delhi (north)           Eta School    Gujarat, no city      Theta Trust    no place at all
 *
 * Each rule is proved by a positive count or list of names; a host without the place columns is proved to list everything and to say `available: false`.
 */
class CrmGeoListsTest extends TestCase
{
    use BuildsCrmGeoWorld;
    use BuildsFactsWorld;
    use BuildsGeoWorld;
    use BuildsLeadsWorld;
    use BuildsPipelineWorld;

    /** @var array{id: int, h: array<string, string>} */
    private array $user;

    /** The eight records: name, state code, city. @var list<array{0: string, 1: string|null, 2: string|null}> */
    private const ROWS = [
        ['Alpha School', 'GJ', 'Ahmedabad'], ['Beta School', 'GJ', 'Ahmedabad'], ['Gamma Trust', 'GJ', 'Surat'], ['Delta School', 'MH', 'Pune'],
        ['Epsilon School', 'BR', 'Patna'], ['Zeta Trust', 'DL', 'Delhi'], ['Eta School', 'GJ', null], ['Theta Trust', null, null],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCrmGeoWorld();
        $this->user = $this->crmUser();
    }

    /** @return list<list<string>> */
    public static function lists(): array
    {
        return [['lead'], ['organization'], ['contact'], ['opportunity']];
    }

    // ── the world ────────────────────────────────────────────────────────────

    private function url(string $entity): string
    {
        return ['lead' => '/api/crm/leads', 'organization' => '/api/crm/organizations', 'contact' => '/api/crm/contacts', 'opportunity' => '/api/crm/opportunities'][$entity];
    }

    /** The eight records of one list (the eight places above, the list's own table and name column). */
    private function seedList(string $entity): void
    {
        foreach (self::ROWS as [$name, $state, $city]) {
            $place = $state === null ? [] : $this->placeOf($entity, $state, $city);
            match ($entity) {
                'lead' => $this->makeLead(self::T, ['last_name' => $name, 'company' => $name] + $place),
                'organization' => $this->makeOrganization(self::T, ['name' => $name] + $place),
                'contact' => $this->makeContact(self::T, ['last_name' => $name, 'first_name' => 'X'] + $place),
                'opportunity' => $this->makeOpportunity(self::T, ['name' => $name, 'sales_stage' => 'Prospecting'] + $place),
            };
        }
        // Something every filter must leave out whatever the place: another organisation's record, and a record in the Recycle Bin, both in Gujarat.
        $gj = $this->placeOf($entity, 'GJ', 'Ahmedabad');
        match ($entity) {
            'lead' => [$this->makeLead(self::T + 1, ['last_name' => 'Foreign School', 'company' => 'Foreign School'] + $gj), $this->makeLead(self::T, ['last_name' => 'Deleted School', 'company' => 'Deleted School', 'deleted_at' => now()] + $gj),
                $this->makeLead(self::T, ['last_name' => 'Converted School', 'company' => 'Converted School', 'converted' => true] + $gj)],
            'organization' => [$this->makeOrganization(self::T + 1, ['name' => 'Foreign School'] + $gj), $this->makeOrganization(self::T, ['name' => 'Deleted School', 'deleted_at' => now()] + $gj)],
            'contact' => [$this->makeContact(self::T + 1, ['last_name' => 'Foreign School'] + $gj), $this->makeContact(self::T, ['last_name' => 'Deleted School', 'deleted_at' => now()] + $gj)],
            'opportunity' => [$this->makeOpportunity(self::T + 1, ['name' => 'Foreign School'] + $gj), $this->makeOpportunity(self::T, ['name' => 'Deleted School', 'deleted_at' => now()] + $gj)],
        };
    }

    /** The names a list answers for a query string, sorted. @return list<string> */
    private function names(string $entity, string $query = ''): array
    {
        $items = $this->getJson($this->url($entity) . '?per_page=100' . ($query === '' ? '' : '&' . $query), $this->user['h'])->assertOk()->json('data.items');
        $key = match ($entity) {
            'lead' => 'company', 'organization' => 'name', 'contact' => 'lastName', 'opportunity' => 'name',
        };
        $names = array_column($items, $key);
        sort($names);

        return $names;
    }

    private function total(string $entity, string $query): int
    {
        return (int) $this->getJson($this->url($entity) . '?per_page=100&' . $query, $this->user['h'])->assertOk()->json('data.pagination.total');
    }

    // ── the filter ───────────────────────────────────────────────────────────

    #[DataProvider('lists')]
    public function test_zone_state_and_city_narrow_the_list_and_none_means_not_recorded(string $entity): void
    {
        $this->seedList($entity);
        $gj = $this->stateId('GJ');

        $this->assertCount(8, $this->names($entity), 'no filter: every live record of this organisation');
        $this->assertSame(['Alpha School', 'Beta School', 'Delta School', 'Eta School', 'Gamma Trust'], $this->names($entity, 'zone=west'), 'Gujarat and Maharashtra are the west');
        $this->assertSame(['Epsilon School'], $this->names($entity, 'zone=east'));
        $this->assertSame(['Alpha School', 'Beta School', 'Eta School', 'Gamma Trust'], $this->names($entity, "state={$gj}"));
        $this->assertSame(['Alpha School', 'Beta School'], $this->names($entity, "state={$gj}&city=" . $this->cityId('Ahmedabad', 'GJ')));
        $this->assertSame(['Eta School'], $this->names($entity, "state={$gj}&city=none"), 'in Gujarat, city not recorded');
        $this->assertSame(['Theta Trust'], $this->names($entity, 'state=none'));
        $this->assertSame(['Epsilon School', 'Theta Trust'], $this->names($entity, 'zone=east,none'), 'a zone and Not recorded are OR');
        $this->assertSame([], $this->names($entity, "zone=east&state={$gj}"), 'a state outside the chosen zone gives nothing, not everything');
        $this->assertCount(8, $this->names($entity, 'zone=nowhere&state=abc'), 'a stale bookmark (an unknown zone, a non-numeric id) is dropped, not an error');
    }

    #[DataProvider('lists')]
    public function test_the_place_is_anded_with_the_search(string $entity): void
    {
        $this->seedList($entity);
        $gj = $this->stateId('GJ');

        $this->assertSame(['Alpha School', 'Beta School', 'Delta School', 'Epsilon School', 'Eta School'], $this->names($entity, 'search=School'));
        $this->assertSame(['Alpha School', 'Beta School', 'Eta School'], $this->names($entity, "search=School&state={$gj}"), 'Gujarat AND "School": Gamma Trust is in Gujarat but is not a School');
        $this->assertSame(['Alpha School', 'Beta School', 'Delta School', 'Eta School'], $this->names($entity, 'search=School&zone=west'));
        $this->assertSame(['Gamma Trust'], $this->names($entity, "search=Trust&state={$gj}"));
        $this->assertSame([], $this->names($entity, 'search=Trust&zone=east'));
        $this->assertSame(['Theta Trust'], $this->names($entity, 'search=Trust&state=none'));
        $this->assertSame(3, $this->total($entity, "search=School&state={$gj}"), 'and the page total counts the same rows');
    }

    #[DataProvider('lists')]
    public function test_the_csv_export_applies_the_same_place_and_search(string $entity): void
    {
        $this->seedList($entity);
        $gj = $this->stateId('GJ');

        $csv = $this->get($this->url($entity) . "/export?search=School&state={$gj}", $this->user['h'])->assertOk()->streamedContent();

        $column = match ($entity) {
            'lead' => 'Company', 'organization' => 'Name', 'contact' => 'Last Name', 'opportunity' => 'Name',
        };
        $rows = array_map('str_getcsv', array_filter(explode("\n", str_replace("\r", '', trim($csv)))));
        $header = array_shift($rows);
        $names = array_column(array_map(fn ($r) => array_combine($header, $r), $rows), $column);
        sort($names);
        $this->assertSame(['Alpha School', 'Beta School', 'Eta School'], $names, 'the export lists exactly what the screen lists for the same filters');
        $all = array_filter(explode("\n", str_replace("\r", '', trim($this->get($this->url($entity) . '/export', $this->user['h'])->streamedContent()))));
        $this->assertCount(9, $all, 'unfiltered: the header and the eight records');
    }

    // ── the options ──────────────────────────────────────────────────────────

    #[DataProvider('lists')]
    public function test_the_options_are_only_sent_when_asked_for_and_count_each_level_with_the_choices_above_it(string $entity): void
    {
        $this->seedList($entity);
        $gj = $this->stateId('GJ');

        $plain = $this->getJson($this->url($entity), $this->user['h'])->assertOk()->json();
        $this->assertArrayNotHasKey('geo_facets', $plain, 'not asked for, not sent: the old keys of the answer are exactly as they were');

        $none = $this->getJson($this->url($entity) . '?geo_facets=1', $this->user['h'])->assertOk()->json('geo_facets');
        $this->assertTrue($none['available']);
        $this->assertEquals(['west' => 5, 'east' => 1, 'north' => 1, 'none' => 1], array_column($none['zones'], 'count', 'value'));
        $this->assertSame([], $none['cities'], 'no state chosen: no city list');

        $inGujarat = $this->getJson($this->url($entity) . "?geo_facets=1&state={$gj}", $this->user['h'])->assertOk()->json('geo_facets');
        $this->assertEquals(['Ahmedabad' => 2, 'Surat' => 1, 'Not recorded' => 1], array_column($inGujarat['cities'], 'count', 'label'));
        $this->assertEquals(['Gujarat' => 4, 'Maharashtra' => 1, 'Bihar' => 1, 'Delhi' => 1, 'Not recorded' => 1], array_column($inGujarat['states'], 'count', 'label'));
        $this->assertSame(['state' => (string) $gj], $inGujarat['selected']);

        // the options are counted over what the SEARCH leaves, so they never promise a row the search has taken away
        $searched = $this->getJson($this->url($entity) . '?geo_facets=1&search=Trust', $this->user['h'])->assertOk()->json('geo_facets');
        $this->assertEquals(['west' => 1, 'north' => 1, 'none' => 1], array_column($searched['zones'], 'count', 'value'), 'only Gamma, Zeta and Theta are Trusts');
    }

    #[DataProvider('lists')]
    public function test_every_option_of_every_level_promises_exactly_the_rows_it_gives_when_chosen(string $entity): void
    {
        $this->seedList($entity);
        $gj = (string) $this->stateId('GJ');
        $starts = [[], ['zone' => 'west'], ['state' => $gj], ['zone' => 'west', 'state' => $gj], ['state' => $gj . ',' . $this->stateId('MH')]];

        foreach ([['', ''], ['School', 'search=School&'], ['Trust', 'search=Trust&']] as [$label, $search]) {   // honest with the search and without it
            foreach ($starts as $start) {
                $facets = $this->getJson($this->url($entity) . '?geo_facets=1&' . $search . http_build_query($start), $this->user['h'])->assertOk()->json('geo_facets');
                $keepZone = array_intersect_key($start, ['zone' => 1]);
                $keepZoneState = array_intersect_key($start, ['zone' => 1, 'state' => 1]);
                foreach ($facets['zones'] as $o) {   // choosing a zone clears its children, so it is counted alone
                    $this->assertSame($o['count'], $this->total($entity, $search . http_build_query(['zone' => $o['value']])), "zone {$o['value']} after " . json_encode($start) . " {$label}");
                }
                foreach ($facets['states'] as $o) {   // a state keeps the zone above it
                    $this->assertSame($o['count'], $this->total($entity, $search . http_build_query($keepZone + ['state' => $o['value']])), "state {$o['label']} after " . json_encode($start) . " {$label}");
                }
                foreach ($facets['cities'] as $o) {   // a city keeps the zone and the state above it
                    $this->assertSame($o['count'], $this->total($entity, $search . http_build_query($keepZoneState + ['city' => $o['value']])), "city {$o['label']} after " . json_encode($start) . " {$label}");
                }
            }
        }
    }

    // ── a host that is not set up ────────────────────────────────────────────

    #[DataProvider('lists')]
    public function test_a_host_without_the_place_columns_lists_everything_and_says_the_options_are_not_available(string $entity): void
    {
        $this->seedList($entity);
        $this->dropPlaceColumns([$entity]);

        $answer = $this->getJson($this->url($entity) . '?per_page=100&state=' . $this->stateId('GJ') . '&zone=east&geo_facets=1', $this->user['h'])->assertOk();

        $this->assertSame(8, $answer->json('data.pagination.total'), 'the parameters cannot be applied here, so they are ignored: nothing is filtered, nothing fails');
        $this->assertFalse($answer->json('geo_facets.available'));
        $this->assertSame([], $answer->json('geo_facets.zones'));
        $this->getJson($this->url($entity) . '/export?state=1', $this->user['h'])->assertOk();
    }

    public function test_a_host_without_the_geography_tables_answers_the_same_way(): void
    {
        $this->seedList('lead');
        $this->dropGeography();

        $answer = $this->getJson('/api/crm/leads?per_page=100&state=1&geo_facets=1', $this->user['h'])->assertOk();

        $this->assertSame(8, $answer->json('data.pagination.total'));
        $this->assertFalse($answer->json('geo_facets.available'));
    }

    // ── the other filters still work beside the place ────────────────────────

    public function test_the_lead_place_filter_sits_beside_the_consent_and_status_filters_and_the_organisation_filter_beside_the_type(): void
    {
        $this->seedList('lead');
        DB::table('crm_leads')->where('company', 'Alpha School')->update(['lead_status' => 'Qualified']);
        DB::table('crm_leads')->where('company', 'Beta School')->update(['lead_status' => 'New']);
        $gj = $this->stateId('GJ');

        $this->assertSame(['Alpha School'], $this->names('lead', "state={$gj}&lead_status=Qualified"));

        $this->seedList('organization');
        DB::table('crm_organizations')->where('name', 'Alpha School')->update(['account_type' => 'Customer']);
        $this->assertSame(['Alpha School'], $this->names('organization', "state={$gj}&account_type=Customer"));
        $facets = $this->getJson($this->url('organization') . '?geo_facets=1&account_type=Customer', $this->user['h'])->json('geo_facets');
        $this->assertEquals(['west' => 1], array_column($facets['zones'], 'count', 'value'), 'the options follow the type filter too');
    }
}
