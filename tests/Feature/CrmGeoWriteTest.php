<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoSchema;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsCrmGeoWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsGeoWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * Writing a place on a Lead, an Organization, a Contact or an Opportunity (GEO-CONTRACT 2.3, T2 items 1 and 4), through the controllers' create, update and CSV import. The rules, in order:
 *
 *   1. ids sent (the picker)          -> they are checked (a city must belong to its state; an unknown id is a 422, never ignored), replace what was there, and the words follow the catalogue;
 *   2. no ids, the place WORDS changed -> the words are resolved again and the ids follow them; words that resolve to nothing CLEAR the ids (a stale id never points at an old place);
 *      the words stay exactly as typed;
 *   3. nothing about the place said    -> the record's place is left alone (a whole form re-sent with the same words, blank ids, a phone number edited, a postal code on its own).
 * And precision: a wrong place is worse than none - unknown words, a country alone ("India", "Nepal"), a city two states share, and "N/A" give no ids and no invented words.
 * Leads, organisations and contacts run the same table of cases through their own keys (stateId / billingStateId / mailingStateId ...).
 */
class CrmGeoWriteTest extends TestCase
{
    use BuildsCrmGeoWorld;
    use BuildsFactsWorld;
    use BuildsGeoWorld;
    use BuildsLeadsWorld;
    use BuildsPipelineWorld;

    /** @var array{id: int, h: array<string, string>} */
    private array $user;

    /** Each record kind's request keys. 'make' is what a create needs besides the place. */
    private const KEYS = [
        'lead' => ['url' => '/api/crm/leads', 'state_id' => 'stateId', 'city_id' => 'cityId', 'state' => 'state', 'city' => 'city', 'country' => 'country', 'postal' => 'postalCode', 'name' => 'lastName'],
        'organization' => ['url' => '/api/crm/organizations', 'state_id' => 'billingStateId', 'city_id' => 'billingCityId', 'state' => 'billingState', 'city' => 'billingCity', 'country' => 'billingCountry', 'postal' => 'billingCode', 'name' => 'name'],
        'contact' => ['url' => '/api/crm/contacts', 'state_id' => 'mailingStateId', 'city_id' => 'mailingCityId', 'state' => 'mailingState', 'city' => 'mailingCity', 'country' => 'mailingCountry', 'postal' => 'mailingCode', 'name' => 'lastName'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCrmGeoWorld();
        $this->user = $this->crmUser();
    }

    /** @return list<list<string>> */
    public static function kinds(): array
    {
        return [['lead'], ['organization'], ['contact']];
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** A request body of this kind with generic place keys (state_id, city_id, state, city, country, postal) translated to its own. @param array<string, mixed> $place @return array<string, mixed> */
    private function body(string $kind, array $place = [], array $more = []): array
    {
        $k = self::KEYS[$kind];
        $out = [$k['name'] => $kind === 'organization' ? 'Org ' . uniqid() : 'Rao', 'assignedTo' => $this->user['id']] + $more;
        foreach ($place as $generic => $value) {
            $out[$k[$generic]] = $value;
        }

        return $out;
    }

    /** What a row holds about its place, with generic names. @return array<string, mixed> */
    private function row(string $kind, int $id): array
    {
        $def = GeoSchema::of($kind);
        $r = DB::table($def['table'])->where('id', $id)->first();
        $own = fn (string $key) => isset($def[$key]) ? $r->{$def[$key]} : null;

        return ['state_id' => $own('state') !== null ? (int) $own('state') : null, 'city_id' => $own('city') !== null ? (int) $own('city') : null, 'state' => $own('text_state'), 'city' => $own('text_city'),
            'country' => $own('text_country'), 'country_code' => $own('country'), 'source' => $r->geo_source, 'postal' => $own('text_postal')];
    }

    private function create(string $kind, array $place = [], array $more = []): int
    {
        return (int) $this->postJson(self::KEYS[$kind]['url'], $this->body($kind, $place, $more), $this->user['h'])->assertStatus(201)->json('data.id');
    }

    private function update(string $kind, int $id, array $place, array $more = [])
    {
        $k = self::KEYS[$kind];
        $body = $more;
        foreach ($place as $generic => $value) {
            $body[$k[$generic]] = $value;
        }

        return $this->putJson($k['url'] . "/{$id}", $body, $this->user['h']);
    }

    private function gj(): array
    {
        return ['state_id' => $this->stateId('GJ'), 'city_id' => $this->cityId('Ahmedabad', 'GJ')];
    }

    private function pune(): array
    {
        return ['state_id' => $this->stateId('MH'), 'city_id' => $this->cityId('Pune', 'MH')];
    }

    // ── create ───────────────────────────────────────────────────────────────

    #[DataProvider('kinds')]
    public function test_a_pick_creates_the_record_with_the_ids_and_the_words_follow_the_catalogue(string $kind): void
    {
        $id = $this->create($kind, $this->pune() + ['state' => 'Wrong State', 'city' => 'Wrong City']);

        $row = $this->row($kind, $id);
        $this->assertSame($this->pune(), ['state_id' => $row['state_id'], 'city_id' => $row['city_id']]);
        $this->assertSame(['Maharashtra', 'Pune', 'India', 'selected'], [$row['state'], $row['city'], $row['country'], $row['source']], 'the words follow the picked ids, not what was typed beside them');
        $this->getJson(self::KEYS[$kind]['url'] . "/{$id}", $this->user['h'])->assertOk()
            ->assertJsonPath('data.' . self::KEYS[$kind]['state_id'], $this->pune()['state_id'])->assertJsonPath('data.' . self::KEYS[$kind]['city_id'], $this->pune()['city_id']);
    }

    #[DataProvider('kinds')]
    public function test_words_alone_create_the_record_with_ids_and_the_words_stay_as_typed(string $kind): void
    {
        $plain = $this->create($kind, ['state' => 'gujarat', 'city' => 'ahmedabad']);
        $alias = $this->create($kind, ['state' => 'Karnataka', 'city' => 'Bangalore']);

        $a = $this->row($kind, $plain);
        $this->assertSame($this->gj(), ['state_id' => $a['state_id'], 'city_id' => $a['city_id']]);
        $this->assertSame(['gujarat', 'ahmedabad', 'text'], [$a['state'], $a['city'], $a['source']], 'typed words are kept exactly; the source says the ids were read from text');
        $b = $this->row($kind, $alias);
        $this->assertSame([$this->stateId('KA'), $this->cityId('Bengaluru', 'KA')], [$b['state_id'], $b['city_id']], 'Bangalore is Bengaluru');
        $this->assertSame(['Bangalore', 'alias'], [$b['city'], $b['source']], 'and the word is still the one typed');
    }

    #[DataProvider('kinds')]
    public function test_a_create_with_no_place_stores_no_place(string $kind): void
    {
        $row = $this->row($kind, $this->create($kind));

        $this->assertSame([null, null, null, null, null], [$row['state_id'], $row['city_id'], $row['state'], $row['city'], $row['source']]);
    }

    // ── precision: a wrong place is worse than none ──────────────────────────

    #[DataProvider('kinds')]
    public function test_words_the_reference_data_does_not_know_keep_their_words_and_get_no_ids(string $kind): void
    {
        $id = $this->create($kind, ['country' => 'Nepal', 'state' => 'Bagmati Province', 'city' => 'Kathmandu']);   // a real organisation on the live data stays unmatched

        $row = $this->row($kind, $id);
        $this->assertSame([null, null, null], [$row['state_id'], $row['city_id'], $row['source']]);
        $this->assertSame(['Nepal', 'Bagmati Province', 'Kathmandu'], [$row['country'], $row['state'], $row['city']], 'the words are exactly as typed, nothing was added or replaced');
    }

    #[DataProvider('kinds')]
    public function test_a_country_alone_gives_no_state_or_city(string $kind): void
    {
        $india = $this->create($kind, ['country' => 'India']);
        $nepal = $this->create($kind, ['country' => 'Nepal']);

        foreach ([$india, $nepal] as $id) {
            $row = $this->row($kind, $id);
            $this->assertSame([null, null, null, null], [$row['state_id'], $row['city_id'], $row['state'], $row['city']], 'a country says nothing about the state');
        }
        $this->assertSame('India', $this->row($kind, $india)['country']);
    }

    #[DataProvider('kinds')]
    public function test_a_city_two_states_share_is_not_guessed_and_is_found_inside_the_state_that_is_named(string $kind): void
    {
        $lone = $this->create($kind, ['country' => 'India', 'city' => 'Aurangabad']);
        $named = $this->create($kind, ['state' => 'Bihar', 'city' => 'Aurangabad']);

        $this->assertSame([null, null], [$this->row($kind, $lone)['state_id'], $this->row($kind, $lone)['city_id']], 'Aurangabad is in Bihar and in Maharashtra: no guess');
        $this->assertSame('Aurangabad', $this->row($kind, $lone)['city']);
        $this->assertSame([$this->stateId('BR'), $this->cityId('Aurangabad', 'BR')], [$this->row($kind, $named)['state_id'], $this->row($kind, $named)['city_id']], 'with the state named, it is Bihar\'s');
    }

    #[DataProvider('kinds')]
    public function test_placeholder_words_are_no_place(string $kind): void
    {
        $id = $this->create($kind, ['state' => 'N/A', 'city' => 'Identified from Source']);

        $row = $this->row($kind, $id);
        $this->assertSame([null, null, null], [$row['state_id'], $row['city_id'], $row['source']]);
        $this->assertSame(['N/A', 'Identified from Source'], [$row['state'], $row['city']], 'what was typed is kept as typed');
    }

    // ── update ───────────────────────────────────────────────────────────────

    #[DataProvider('kinds')]
    public function test_a_pick_replaces_the_place_and_the_words_follow(string $kind): void
    {
        $id = $this->create($kind, $this->gj());

        $this->update($kind, $id, $this->pune())->assertOk();

        $row = $this->row($kind, $id);
        $this->assertSame($this->pune(), ['state_id' => $row['state_id'], 'city_id' => $row['city_id']]);
        $this->assertSame(['Maharashtra', 'Pune', 'selected'], [$row['state'], $row['city'], $row['source']]);
    }

    #[DataProvider('kinds')]
    public function test_a_pick_of_a_state_alone_clears_the_old_city(string $kind): void
    {
        $id = $this->create($kind, $this->gj());

        $this->update($kind, $id, ['state_id' => $this->stateId('MH')])->assertOk();

        $row = $this->row($kind, $id);
        $this->assertSame([$this->stateId('MH'), null], [$row['state_id'], $row['city_id']], 'Ahmedabad is not a city of Maharashtra: it does not stay beside it');
        $this->assertSame(['Maharashtra', null], [$row['state'], $row['city']]);
    }

    #[DataProvider('kinds')]
    public function test_changed_words_are_resolved_again_and_a_stale_id_never_stays(string $kind): void
    {
        $id = $this->create($kind, $this->gj());

        $this->update($kind, $id, ['city' => 'Surat'])->assertOk();   // only the city word is sent; the state word stored is Gujarat
        $row = $this->row($kind, $id);
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ')], [$row['state_id'], $row['city_id']], 'the city id follows the new word');
        $this->assertSame(['Gujarat', 'Surat', 'text'], [$row['state'], $row['city'], $row['source']]);

        $this->update($kind, $id, ['city' => 'Nowhereville'])->assertOk();   // Gujarat is still named; the city is not a city we know
        $row = $this->row($kind, $id);
        $this->assertSame([$this->stateId('GJ'), null], [$row['state_id'], $row['city_id']], 'the old city id is gone: it would point at Surat while the word says something else');
        $this->assertSame('Nowhereville', $row['city'], 'and the word is as typed');

        $this->update($kind, $id, ['state' => 'Atlantis', 'city' => 'Nowhereville'])->assertOk();
        $row = $this->row($kind, $id);
        $this->assertSame([null, null, null], [$row['state_id'], $row['city_id'], $row['source']], 'words that resolve to nothing leave no id at all');
        $this->assertSame(['Atlantis', 'Nowhereville'], [$row['state'], $row['city']]);
    }

    #[DataProvider('kinds')]
    public function test_clearing_the_words_clears_the_ids(string $kind): void
    {
        $id = $this->create($kind, $this->gj());

        $this->update($kind, $id, ['state' => '', 'city' => ''])->assertOk();

        $row = $this->row($kind, $id);
        $this->assertSame([null, null, null], [$row['state_id'], $row['city_id'], $row['source']]);
    }

    #[DataProvider('kinds')]
    public function test_a_form_re_sent_with_the_same_words_blank_ids_or_an_unrelated_edit_leaves_the_place_alone(string $kind): void
    {
        $id = $this->create($kind, $this->gj());
        $before = $this->row($kind, $id);

        $this->update($kind, $id, ['state' => 'Gujarat', 'city' => 'Ahmedabad', 'state_id' => null, 'city_id' => ''])->assertOk();   // what a whole form sends: the words, and empty picks
        $this->assertSame($before, $this->row($kind, $id), 'the same words and no pick: nothing about the place changed');

        $this->update($kind, $id, ['postal' => '380009'])->assertOk();
        $after = $this->row($kind, $id);
        $this->assertSame(['380009', $before['state_id'], $before['city_id'], $before['source']], [$after['postal'], $after['state_id'], $after['city_id'], $after['source']], 'a postal code on its own never touches the ids');

        $this->update($kind, $id, [], ['description' => 'Called on Monday'])->assertOk();
        $this->assertSame($after, $this->row($kind, $id), 'an edit that says nothing about the place leaves it');
    }

    #[DataProvider('kinds')]
    public function test_ids_that_do_not_exist_or_do_not_fit_are_refused_and_nothing_is_written(string $kind): void
    {
        $id = $this->create($kind, $this->gj());
        $before = $this->row($kind, $id);
        $count = DB::table(GeoSchema::table($kind))->count();

        $this->update($kind, $id, ['state_id' => 99999])->assertStatus(422)->assertJsonPath('message', 'Choose a state and a city from the list (the city must belong to the state).');
        $this->update($kind, $id, ['state_id' => $this->stateId('GJ'), 'city_id' => $this->cityId('Pune', 'MH')])->assertStatus(422);   // Pune is not in Gujarat
        $this->postJson(self::KEYS[$kind]['url'], $this->body($kind, ['city_id' => 99999]), $this->user['h'])->assertStatus(422);

        $this->assertSame($before, $this->row($kind, $id), 'the record is as it was');
        $this->assertSame($count, DB::table(GeoSchema::table($kind))->count(), 'and nothing was created');
    }

    public function test_the_widths_of_the_organisation_columns_are_checked_in_code(): void
    {
        $this->postJson('/api/crm/organizations', $this->body('organization', ['city' => str_repeat('c', 51)]), $this->user['h'])->assertStatus(422);
        $this->postJson('/api/crm/organizations', $this->body('organization', ['state' => str_repeat('s', 51)]), $this->user['h'])->assertStatus(422);
        $this->postJson('/api/crm/organizations', $this->body('organization', ['country' => str_repeat('k', 51)]), $this->user['h'])->assertStatus(422);
        $this->postJson('/api/crm/organizations', $this->body('organization', ['postal' => str_repeat('9', 31)]), $this->user['h'])->assertStatus(422);
        $this->postJson('/api/crm/contacts', $this->body('contact', ['city' => str_repeat('c', 51)]), $this->user['h'])->assertStatus(422);
        $this->postJson('/api/crm/organizations', $this->body('organization', ['city' => str_repeat('c', 50), 'state' => str_repeat('s', 50)]), $this->user['h'])->assertStatus(201);   // exactly 50 is fine
        $this->assertSame(1, DB::table('crm_organizations')->count());
    }

    // ── CSV import ───────────────────────────────────────────────────────────

    #[DataProvider('kinds')]
    public function test_an_import_stores_each_rows_place_and_reports_a_row_that_names_a_place_that_does_not_exist(string $kind): void
    {
        $rows = [
            $this->body($kind, $this->pune()),
            $this->body($kind, ['state' => 'Gujarat', 'city' => 'Surat']),
            $this->body($kind, ['country' => 'Nepal', 'state' => 'Bagmati Province', 'city' => 'Kathmandu']),
            $this->body($kind, ['state_id' => '', 'city_id' => '']),   // blank picks of a CSV cell
            $this->body($kind, ['state_id' => 99999]),
        ];

        $res = $this->postJson(self::KEYS[$kind]['url'] . '/import', ['rows' => $rows], $this->user['h'])->assertOk();

        $this->assertSame([true, true, true, true, false], array_column($res->json('data.results'), 'ok'));
        $this->assertSame('Choose a state and a city from the list (the city must belong to the state).', $res->json('data.results.4.reason'));
        $table = GeoSchema::table($kind);
        $this->assertSame(4, DB::table($table)->count());
        $ids = DB::table($table)->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertSame($this->pune(), ['state_id' => $this->row($kind, $ids[0])['state_id'], 'city_id' => $this->row($kind, $ids[0])['city_id']]);
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ')], [$this->row($kind, $ids[1])['state_id'], $this->row($kind, $ids[1])['city_id']]);
        $this->assertSame([null, null, 'Kathmandu'], [$this->row($kind, $ids[2])['state_id'], $this->row($kind, $ids[2])['city_id'], $this->row($kind, $ids[2])['city']]);
        $this->assertSame([null, null], [$this->row($kind, $ids[3])['state_id'], $this->row($kind, $ids[3])['city_id']]);
    }

    // ── opportunities ────────────────────────────────────────────────────────

    public function test_an_opportunity_takes_a_picked_place_else_its_organisations_and_a_pick_replaces_it(): void
    {
        $org = $this->makeOrganization(self::T, ['name' => 'Placed Org'] + $this->placeOf('organization', 'GJ', 'Surat'));
        $bare = $this->makeOrganization(self::T, ['name' => 'Bare Org']);
        $post = fn (array $body) => (int) $this->postJson('/api/crm/opportunities', $body + ['name' => 'Deal ' . uniqid(), 'assignedTo' => $this->user['id']], $this->user['h'])->assertStatus(201)->json('data.id');

        $picked = $post($this->pune() + ['organizationId' => $org]);
        $inherited = $post(['organizationId' => $org]);
        $none = $post(['organizationId' => $bare]);
        $alone = $post([]);

        $this->assertSame(array_values($this->pune()), array_values($this->idsOf('opportunity', $picked)), 'a pick wins over the organisation\'s place');
        $this->assertSame('IN', DB::table('crm_opportunities')->where('id', $picked)->value('country_code'));
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ')], array_values($this->idsOf('opportunity', $inherited)), 'with none sent, the deal is where its customer is');
        $this->assertSame([null, null], array_values($this->idsOf('opportunity', $none)), 'an organisation with no place gives none');
        $this->assertSame([null, null], array_values($this->idsOf('opportunity', $alone)));

        $this->putJson("/api/crm/opportunities/{$inherited}", ['name' => 'Renamed'], $this->user['h'])->assertOk();
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ')], array_values($this->idsOf('opportunity', $inherited)), 'an edit that says nothing about the place leaves it');
        $this->putJson("/api/crm/opportunities/{$inherited}", $this->pune(), $this->user['h'])->assertOk()->assertJsonPath('data.stateId', $this->pune()['state_id'])->assertJsonPath('data.cityId', $this->pune()['city_id']);
        $this->assertSame(array_values($this->pune()), array_values($this->idsOf('opportunity', $inherited)), 'a pick replaces it');
        $this->putJson("/api/crm/opportunities/{$inherited}", ['stateId' => 99999], $this->user['h'])->assertStatus(422);
        $this->assertSame(array_values($this->pune()), array_values($this->idsOf('opportunity', $inherited)), 'a place that does not exist changes nothing');
    }

    public function test_an_opportunity_import_row_takes_its_organisations_place_when_it_names_none(): void
    {
        $org = $this->makeOrganization(self::T, ['name' => 'Placed Org'] + $this->placeOf('organization', 'MH', 'Pune'));

        $res = $this->postJson('/api/crm/opportunities/import', ['rows' => [
            ['name' => 'From org', 'assignedTo' => $this->user['id'], 'organizationId' => $org],
            ['name' => 'Own pick', 'assignedTo' => $this->user['id'], 'organizationId' => $org, 'stateId' => $this->stateId('GJ'), 'cityId' => $this->cityId('Surat', 'GJ')],
        ]], $this->user['h'])->assertOk();

        $this->assertSame([true, true], array_column($res->json('data.results'), 'ok'));
        $ids = DB::table('crm_opportunities')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH')], array_values($this->idsOf('opportunity', $ids[0])));
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ')], array_values($this->idsOf('opportunity', $ids[1])));
    }

    // ── a host that has not run the database step ────────────────────────────

    #[DataProvider('kinds')]
    public function test_on_a_host_without_the_place_columns_the_ids_are_ignored_and_the_words_are_stored_as_before(string $kind): void
    {
        $this->dropPlaceColumns([$kind]);

        $id = $this->create($kind, $this->pune() + ['state' => 'Maharashtra', 'city' => 'Pune']);
        $this->update($kind, $id, ['city' => 'Nashik'])->assertOk();
        $this->create($kind, ['state_id' => 99999]);   // an id that cannot be checked here is ignored, not refused: the host behaves exactly as before

        $def = GeoSchema::of($kind);
        $row = DB::table($def['table'])->find($id);
        $this->assertSame(['Maharashtra', 'Nashik'], [$row->{$def['text_state']}, $row->{$def['text_city']}], 'the words are saved exactly as they always were');
        $this->assertFalse(property_exists($row, $def['state']));
        $this->getJson(self::KEYS[$kind]['url'] . "/{$id}", $this->user['h'])->assertOk()->assertJsonPath('data.' . self::KEYS[$kind]['state_id'], null);
    }
}
