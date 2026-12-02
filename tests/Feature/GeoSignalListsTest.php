<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoColumnsMigration;
use App\Domain\Geo\GeoWriter;
use App\Domain\Signals\Support\SignalPlace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsGeoWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * The Region > State > City filter and its options on the lists of the signals flow (GEO-CONTRACT 2.2, T1 item 4): the signals feed, and the Outreach Companies, People and Messages.
 * Each list takes `zone`, `state`, `city` (comma lists, `none` = Not recorded) ANDed with every other filter, and `geo_facets=1` adds the options with counts. On the geography of
 * tests/Fixtures/geo (Gujarat and Maharashtra are the west, Bihar the east, Delhi the north).
 *
 *   - HONEST OPTIONS: for every option of every level, choosing it (with the choices above it kept) lists exactly the number it promised;
 *   - the options are only sent when asked for, and `available: false` on a host that has not run the database step, where the filter is simply not applied;
 *   - the old Outreach Region filter (`region`, `facets.regions`) is untouched.
 */
class GeoSignalListsTest extends TestCase
{
    use BuildsFactsWorld;
    use BuildsGeoWorld;
    use BuildsLeadsWorld;

    private array $admin;

    /** @var array<string, int> signal id by letter */
    private array $sig = [];

    /** @var array<string, int> company id by letter */
    private array $co = [];

    /** @var array<string, int> person id by name */
    private array $who = [];

    /** @var array<string, int> message id by name */
    private array $msg = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();
        $this->buildSignalsWorld();
        foreach (['2026_12_28_100000_create_g2g_signal_contacts_table', '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies', '2026_12_11_150300_add_product_master_id_to_gtm_outreach_messages'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        Mail::fake();
        $this->admin = $this->signalsAdmin();
        $this->buildGeoWorld();
        SignalPlace::flush();
    }

    protected function tearDown(): void
    {
        GeoCatalog::flush();
        GeoWriter::flush();
        SignalPlace::flush();
        parent::tearDown();
    }

    // ── the world ────────────────────────────────────────────────────────────

    private function columns(): void
    {
        foreach (['signal', 'company', 'signal_contact'] as $entity) {
            GeoColumnsMigration::up($entity);
        }
        GeoWriter::flush();
        SignalPlace::flush();
    }

    /**
     * A Riverdale School   Ahmedabad, Gujarat (west)    people Meera (no place of her own), Kiran (Pune, Maharashtra)
     * B Sunrise Academy    Gujarat, no city             nobody
     * C Education Dept     Delhi (north)                person Ravi
     * D Mystery Co         no place at all              person Anita
     * E Greenfield         Patna, Bihar (east), by hand person Asha
     * F Salem Trust        Surat, Gujarat               nobody
     */
    private function world(bool $withPlaces = true): void
    {
        $at = fn (string $city, string $state) => $withPlaces ? ['state_id' => $this->stateId($state), 'city_id' => $this->cityId($city, $state), 'country_code' => 'IN', 'geo_source' => 'evidence'] : [];
        $only = fn (string $state) => $withPlaces ? ['state_id' => $this->stateId($state), 'country_code' => 'IN', 'geo_source' => 'evidence'] : [];
        $make = function (string $letter, string $name, array $place) {
            $signal = $this->makeSignal(self::T, [], ['name' => $name, 'normalized_name' => strtolower($name), 'domain' => strtolower(str_replace(' ', '', $name)) . '.org']);
            if ($place !== []) {
                DB::table('g2g_company_opportunities')->where('id', $signal->id)->update($place);
                DB::table('g2g_companies')->where('id', $signal->company_id)->update($place);
            }
            $this->sig[$letter] = (int) $signal->id;
            $this->co[$letter] = (int) $signal->company_id;
        };
        $make('A', 'Riverdale School', $at('Ahmedabad', 'GJ'));
        $make('B', 'Sunrise Academy', $only('GJ'));
        $make('C', 'Education Dept', $only('DL'));
        $make('D', 'Mystery Co', []);
        $make('F', 'Salem Trust', $at('Surat', 'GJ'));
        $this->co['E'] = (int) DB::table('g2g_companies')->insertGetId(['sub_institute_id' => self::T, 'name' => 'Greenfield Traders', 'normalized_name' => 'greenfield traders', 'source' => 'manual',
            'created_at' => now(), 'updated_at' => now()] + $at('Patna', 'BR'));

        $person = fn (string $who, string $company, array $over = []) => $this->who[$who] = (int) DB::table('g2g_signal_contacts')->insertGetId($over + [
            'sub_institute_id' => self::T, 'company_id' => $this->co[$company], 'full_name' => $who, 'designation' => 'Principal', 'email' => strtolower($who) . '@riverdale-school.org', 'phone' => null,
            'verification_status' => 'unverified', 'source' => 'found', 'consent_status' => 'unknown', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $person('Meera', 'A', ['phone' => '+919876543210']);
        $person('Kiran', 'A', $withPlaces ? ['state_id' => $this->stateId('MH'), 'city_id' => $this->cityId('Pune', 'MH'), 'country_code' => 'IN'] : []);
        $person('Ravi', 'C');
        $person('Anita', 'D', ['email' => null]);
        $person('Asha', 'E', ['source' => 'manual']);
    }

    private function gtm(string $personName): int
    {
        $account = (int) DB::table('gtm_accounts')->insertGetId(['sub_institute_id' => self::T, 'name' => 'Acct ' . uniqid(), 'stage' => 'target', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $contact = (int) DB::table('gtm_contacts')->insertGetId(['sub_institute_id' => self::T, 'account_id' => $account, 'full_name' => $personName, 'email' => uniqid() . '@riverdale-school.org', 'status' => 'active',
            'source' => 'research', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('g2g_signal_contacts')->where('id', $this->who[$personName])->update(['gtm_contact_id' => $contact]);
        $this->msg[$personName] = (int) DB::table('gtm_outreach_messages')->insertGetId(['sub_institute_id' => self::T, 'account_id' => $account, 'contact_id' => $contact, 'subject' => "To {$personName}",
            'body' => 'A body long enough to be written down here.', 'status' => 'draft', 'step' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $this->msg[$personName];
    }

    private function messagesWorld(): void
    {
        foreach (['Meera', 'Kiran', 'Ravi', 'Anita', 'Asha'] as $name) {
            $this->gtm($name);
        }
    }

    private function api(string $url)
    {
        return $this->getJson($url, $this->admin['h']);
    }

    /** @return list<int> */
    private function ids($response, string $key = 'data'): array
    {
        $ids = array_map('intval', array_column($response->json($key), 'id'));
        sort($ids);

        return $ids;
    }

    private function signalIds(string $query = ''): array
    {
        return $this->ids($this->api('/api/signals/opportunities?per_page=50&expired=include&' . $query)->assertOk());
    }

    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    // ── the signals feed ─────────────────────────────────────────────────────

    public function test_the_signals_feed_filters_by_zone_state_and_city_with_none_and_ands_with_the_other_filters(): void
    {
        $this->columns();
        $this->world();
        $gj = $this->stateId('GJ');

        $this->assertSame($this->sorted([$this->sig['A'], $this->sig['B'], $this->sig['C'], $this->sig['D'], $this->sig['F']]), $this->signalIds(), 'no place filter: every signal, as before');
        $this->assertSame($this->sorted([$this->sig['A'], $this->sig['B'], $this->sig['F']]), $this->signalIds('zone=west'), 'Gujarat is the west');
        $this->assertSame([$this->sig['C']], $this->signalIds('zone=north'));
        $this->assertSame($this->sorted([$this->sig['A'], $this->sig['B'], $this->sig['F']]), $this->signalIds("state={$gj}"));
        $this->assertSame($this->sorted([$this->sig['A'], $this->sig['F']]), $this->signalIds("state={$gj}&city=" . $this->cityId('Ahmedabad', 'GJ') . ',' . $this->cityId('Surat', 'GJ')));
        $this->assertSame([$this->sig['A']], $this->signalIds("state={$gj}&city=" . $this->cityId('Ahmedabad', 'GJ')));
        $this->assertSame([$this->sig['B']], $this->signalIds("state={$gj}&city=none"), 'in Gujarat, city not recorded');
        $this->assertSame([$this->sig['D']], $this->signalIds('state=none'), 'Not recorded');
        $this->assertSame($this->sorted([$this->sig['C'], $this->sig['D']]), $this->signalIds('zone=north,none'));
        $this->assertSame([], $this->signalIds("zone=north&state={$gj}"), 'a state outside the chosen zone: nothing, not everything');
        // ANDed with the other filters of the list: a place AND a search AND a review status.
        DB::table('g2g_company_opportunities')->where('id', $this->sig['F'])->update(['review_status' => 'Reviewed']);
        $this->assertSame($this->sorted([$this->sig['A'], $this->sig['B']]), $this->signalIds("zone=west&review_status=New"));
        $this->assertSame([$this->sig['F']], $this->signalIds('zone=west&review_status=Reviewed'));
        $this->assertSame([$this->sig['A']], $this->signalIds('zone=west&search=Riverdale'));
        $total = $this->api('/api/signals/opportunities?per_page=50&expired=include&zone=west')->json('meta.total');
        $this->assertSame(3, $total, 'the page total follows the place filter');
    }

    public function test_the_signals_feed_carries_each_signals_place_and_only_after_the_database_step(): void
    {
        $this->world(false);
        $before = $this->api('/api/signals/opportunities?per_page=50&expired=include')->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('state_id', $before, 'before the database step a signal is exactly what it was');
        $this->assertArrayNotHasKey('place', $before);
    }

    public function test_each_signal_shows_its_place_by_ids_and_words(): void
    {
        $this->columns();
        $this->world();

        $rows = collect($this->api('/api/signals/opportunities?per_page=50&expired=include')->assertOk()->json('data'))->keyBy('id');

        $a = $rows[$this->sig['A']];
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Ahmedabad', 'GJ'), 'IN', 'Ahmedabad, Gujarat', 'Gujarat', 'Ahmedabad'], [$a['state_id'], $a['city_id'], $a['country_code'], $a['place'], $a['place_state'], $a['place_city']]);
        $b = $rows[$this->sig['B']];
        $this->assertSame([$this->stateId('GJ'), null, 'Gujarat', null], [$b['state_id'], $b['city_id'], $b['place'], $b['place_city']]);
        $d = $rows[$this->sig['D']];
        $this->assertSame([null, null, null, null], [$d['state_id'], $d['city_id'], $d['place'], $d['place_state']], 'no place: null, not an invented one');
    }

    public function test_the_signals_options_are_only_sent_when_asked_and_are_unavailable_on_a_host_without_the_columns(): void
    {
        $this->columns();
        $this->world();
        $this->assertArrayNotHasKey('geo_facets', $this->api('/api/signals/opportunities?per_page=50&expired=include')->json(), 'not requested = not sent');
        $asked = $this->api('/api/signals/opportunities?per_page=50&expired=include&geo_facets=1')->assertOk()->json('geo_facets');
        $this->assertTrue($asked['available']);
        $this->assertEquals(['west' => 3, 'north' => 1, 'none' => 1], array_column($asked['zones'], 'count', 'value'));
    }

    public function test_the_signals_options_never_promise_rows_that_are_not_there(): void
    {
        $this->columns();
        $this->world();
        DB::table('g2g_company_opportunities')->where('id', $this->sig['F'])->update(['review_status' => 'Reviewed']);
        $gj = (string) $this->stateId('GJ');
        $starts = ['', 'zone=west', "state={$gj}", "zone=west&state={$gj}", "state={$gj}," . $this->stateId('DL'), 'review_status=New', 'search=School', 'zone=west&review_status=New'];

        foreach ($starts as $start) {
            $f = $this->api('/api/signals/opportunities?per_page=50&expired=include&geo_facets=1&' . $start)->assertOk()->json('geo_facets');
            parse_str($start, $given);
            $others = http_build_query(array_diff_key($given, ['zone' => 1, 'state' => 1, 'city' => 1]));
            foreach ($f['zones'] as $o) {
                $this->assertSame($o['count'], count($this->signalIds($others . '&zone=' . $o['value'])), "zone {$o['label']} after '{$start}'");
            }
            foreach ($f['states'] as $o) {
                $keep = isset($given['zone']) ? '&zone=' . $given['zone'] : '';
                $this->assertSame($o['count'], count($this->signalIds($others . $keep . '&state=' . $o['value'])), "state {$o['label']} after '{$start}'");
            }
            foreach ($f['cities'] as $o) {
                $keep = (isset($given['zone']) ? '&zone=' . $given['zone'] : '') . (isset($given['state']) ? '&state=' . $given['state'] : '');
                $this->assertSame($o['count'], count($this->signalIds($others . $keep . '&city=' . $o['value'])), "city {$o['label']} after '{$start}'");
            }
        }
        $withState = $this->api("/api/signals/opportunities?per_page=50&expired=include&geo_facets=1&state={$gj}")->json('geo_facets');
        $this->assertSame(['Ahmedabad' => 1, 'Surat' => 1, 'Not recorded' => 1], array_column($withState['cities'], 'count', 'label'), 'cities are listed once a state is chosen');
    }

    public function test_a_host_without_the_columns_ignores_the_place_filter_and_says_unavailable(): void
    {
        $this->world(false);
        $all = $this->signalIds();

        $this->assertSame($all, $this->signalIds('state=1&zone=west'), 'not filtered: the bar is hidden by the unavailable answer');
        $this->assertSame(['available' => false], array_intersect_key($this->api('/api/signals/opportunities?per_page=50&expired=include&geo_facets=1')->json('geo_facets'), ['available' => 1]));
    }

    // ── Outreach: companies and people ───────────────────────────────────────

    private function companyIds(string $query = ''): array
    {
        return $this->ids($this->api('/api/signals/outreach/companies?per_page=100&' . $query)->assertOk());
    }

    private function peopleIds(string $query = ''): array
    {
        return $this->ids($this->api('/api/signals/outreach/people?per_page=100&' . $query)->assertOk());
    }

    public function test_outreach_companies_and_people_filter_by_place_a_person_by_their_own_place_else_their_companys(): void
    {
        $this->columns();
        $this->world();
        $gj = $this->stateId('GJ');

        $this->assertSame($this->sorted([$this->co['A'], $this->co['B'], $this->co['F']]), $this->companyIds('zone=west'));
        $this->assertSame([$this->co['E']], $this->companyIds('zone=east'));
        $this->assertSame([$this->co['D']], $this->companyIds('state=none'));
        $this->assertSame([$this->co['A']], $this->companyIds("state={$gj}&city=" . $this->cityId('Ahmedabad', 'GJ')));
        // Meera has no place of her own (her company's: Gujarat); Kiran has her own (Maharashtra, Pune) although the same company is in Gujarat.
        $this->assertSame([$this->who['Meera']], $this->peopleIds("state={$gj}"));
        $this->assertSame([$this->who['Kiran']], $this->peopleIds('state=' . $this->stateId('MH')));
        $this->assertSame($this->sorted([$this->who['Meera'], $this->who['Kiran']]), $this->peopleIds('zone=west'));
        $this->assertSame([$this->who['Anita']], $this->peopleIds('state=none'));
        // ANDed with the chips and the old Region filter, which is untouched.
        $this->assertSame([$this->who['Meera']], $this->peopleIds('zone=west&reach=ready'));
        $this->assertSame($this->sorted([$this->who['Meera']]), $this->peopleIds("state={$gj}&search=Meera"));
        $r = $this->api('/api/signals/outreach/companies?per_page=100&geo_facets=1')->assertOk();
        $this->assertArrayHasKey('regions', $r->json('facets'), 'the old Region facet is still sent, unchanged');
    }

    public function test_outreach_options_never_promise_rows_that_are_not_there_for_companies_and_people(): void
    {
        $this->columns();
        $this->world();
        $gj = (string) $this->stateId('GJ');
        foreach (['/api/signals/outreach/companies' => 'companyIds', '/api/signals/outreach/people' => 'peopleIds'] as $url => $list) {
            foreach (['', 'zone=west', "state={$gj}", "zone=west&state={$gj}", 'reach=ready', 'zone=west&reach=ready', 'search=a'] as $start) {
                $f = $this->api("{$url}?per_page=100&geo_facets=1&{$start}")->assertOk()->json('geo_facets');
                parse_str($start, $given);
                $others = http_build_query(array_diff_key($given, ['zone' => 1, 'state' => 1, 'city' => 1]));
                foreach ($f['zones'] as $o) {
                    $this->assertSame($o['count'], count($this->{$list}($others . '&zone=' . $o['value'])), "{$url} zone {$o['label']} after '{$start}'");
                }
                foreach ($f['states'] as $o) {
                    $this->assertSame($o['count'], count($this->{$list}($others . (isset($given['zone']) ? '&zone=' . $given['zone'] : '') . '&state=' . $o['value'])), "{$url} state {$o['label']} after '{$start}'");
                }
                foreach ($f['cities'] as $o) {
                    $keep = (isset($given['zone']) ? '&zone=' . $given['zone'] : '') . (isset($given['state']) ? '&state=' . $given['state'] : '');
                    $this->assertSame($o['count'], count($this->{$list}($others . $keep . '&city=' . $o['value'])), "{$url} city {$o['label']} after '{$start}'");
                }
            }
        }
        $f = $this->api('/api/signals/outreach/people?per_page=100&geo_facets=1')->json('geo_facets');
        $this->assertEquals(['west' => 2, 'north' => 1, 'east' => 1, 'none' => 1], array_column($f['zones'], 'count', 'value'), 'people: own place else company');
    }

    public function test_outreach_rows_carry_their_place_only_after_the_database_step_and_options_are_unavailable_before(): void
    {
        $this->world(false);
        $row = $this->api('/api/signals/outreach/companies?per_page=100')->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('state_id', $row);
        $this->assertArrayNotHasKey('geo_facets', $this->api('/api/signals/outreach/companies?per_page=100')->json());
        $this->assertFalse($this->api('/api/signals/outreach/companies?per_page=100&geo_facets=1&state=5')->assertOk()->json('geo_facets.available'));
        $this->assertCount(count($this->companyIds()), $this->companyIds('state=5&zone=west'), 'the filter is not applied');
    }

    public function test_outreach_rows_show_their_place_by_ids_and_words(): void
    {
        $this->columns();
        $this->world();

        $companies = collect($this->api('/api/signals/outreach/companies?per_page=100')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Ahmedabad', 'GJ'), 'IN', 'Ahmedabad, Gujarat'], [$companies[$this->co['A']]['state_id'], $companies[$this->co['A']]['city_id'], $companies[$this->co['A']]['country_code'], $companies[$this->co['A']]['place']]);
        $this->assertNull($companies[$this->co['D']]['place']);
        $people = collect($this->api('/api/signals/outreach/people?per_page=100')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('Ahmedabad, Gujarat', $people[$this->who['Meera']]['place'], 'her company\'s');
        $this->assertSame('Pune, Maharashtra', $people[$this->who['Kiran']]['place'], 'her own');
    }

    // ── Outreach: messages ───────────────────────────────────────────────────

    private function messageIds(string $query = ''): array
    {
        return $this->ids($this->api('/api/gtm/outreach?x=1&' . $query)->assertOk(), 'data.items');
    }

    public function test_the_messages_queue_filters_by_the_place_of_the_person_behind_each_message(): void
    {
        $this->columns();
        $this->world();
        $this->messagesWorld();
        $gj = $this->stateId('GJ');

        $this->assertSame($this->sorted(array_values($this->msg)), $this->messageIds(), 'no place filter: every message');
        $this->assertSame([$this->msg['Meera']], $this->messageIds("state={$gj}"));
        $this->assertSame([$this->msg['Kiran']], $this->messageIds('state=' . $this->stateId('MH')));
        $this->assertSame($this->sorted([$this->msg['Meera'], $this->msg['Kiran']]), $this->messageIds('zone=west'));
        $this->assertSame([$this->msg['Anita']], $this->messageIds('state=none'));
        $this->assertSame([$this->msg['Ravi']], $this->messageIds('zone=north&status=draft'));
        $this->assertSame([], $this->messageIds('zone=north&status=sent'), 'ANDed with the status tab');
        $counts = $this->api('/api/gtm/outreach?zone=west')->json('data.counts');
        $this->assertSame(2, array_sum($counts->toArray ?? (array) $counts), 'the tab counts follow the place filter');
    }

    public function test_the_messages_options_are_honest_and_sent_only_when_asked(): void
    {
        $this->columns();
        $this->world();
        $this->messagesWorld();
        $this->assertArrayNotHasKey('geo_facets', $this->api('/api/gtm/outreach')->json('data'));
        $gj = (string) $this->stateId('GJ');

        foreach (['', 'zone=west', "state={$gj}", "zone=west&state={$gj}"] as $start) {
            $f = $this->api('/api/gtm/outreach?geo_facets=1&' . $start)->assertOk()->json('data.geo_facets');
            parse_str($start, $given);
            foreach ($f['zones'] as $o) {
                $this->assertSame($o['count'], count($this->messageIds('zone=' . $o['value'])), "zone {$o['label']} after '{$start}'");
            }
            foreach ($f['states'] as $o) {
                $this->assertSame($o['count'], count($this->messageIds((isset($given['zone']) ? 'zone=' . $given['zone'] . '&' : '') . 'state=' . $o['value'])), "state {$o['label']} after '{$start}'");
            }
            foreach ($f['cities'] as $o) {
                $keep = (isset($given['zone']) ? 'zone=' . $given['zone'] . '&' : '') . (isset($given['state']) ? 'state=' . $given['state'] . '&' : '');
                $this->assertSame($o['count'], count($this->messageIds($keep . 'city=' . $o['value'])), "city {$o['label']} after '{$start}'");
            }
        }
    }

    public function test_the_messages_queue_on_a_host_without_the_columns_is_unchanged(): void
    {
        $this->world(false);
        $this->messagesWorld();

        $this->assertSame($this->sorted(array_values($this->msg)), $this->messageIds('state=5'), 'the place filter is not applied');
        $this->assertFalse($this->api('/api/gtm/outreach?geo_facets=1')->assertOk()->json('data.geo_facets.available'));
    }
}
