<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoColumnsMigration;
use App\Domain\Geo\GeoWriter;
use App\Domain\Gtm\Outreach\OutreachDrafts;
use App\Domain\Signals\Opportunities\SignalContactStore;
use App\Domain\Signals\Outreach\OutreachWriter;
use App\Domain\Signals\Outreach\SignalContactBridge;
use App\Domain\Signals\Support\SignalPlace;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsGeoWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * The places the signals flow COPIES and the places a person types or picks in the Outreach tab (GEO-CONTRACT parts 2.3, 3 and 7), on the tiny geography of tests/Fixtures/geo:
 *   - a person found for a company takes the company's place when they are added; a company with no place gives them none;
 *   - the prospect account the send engine keeps for a company carries the company's place (a new one with it, an existing one gets its EMPTY place filled, never replaced);
 *   - a company or person added or edited by hand: ids picked from the list replace everything, typed words are read again and clear stale ids when they name nothing, a request that
 *     says nothing about the place leaves it alone; an unknown or mismatched id is refused and nothing is written;
 *   - turning a signal into a lead hands the signal's place (else its company's) to the lead;
 *   - a host that has not run the database step behaves as before.
 */
class GeoSignalOutreachPlaceTest extends TestCase
{
    use BuildsFactsWorld;
    use BuildsGeoWorld;
    use BuildsLeadsWorld;

    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();
        $this->buildSignalsWorld();
        foreach (['2026_12_28_100000_create_g2g_signal_contacts_table', '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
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

    // ── helpers ──────────────────────────────────────────────────────────────

    private function columns(array $entities = ['signal', 'company', 'signal_contact', 'gtm_account', 'lead']): void
    {
        foreach ($entities as $entity) {
            GeoColumnsMigration::up($entity);
        }
        GeoWriter::flush();
        SignalPlace::flush();
    }

    private function company(array $over = []): int
    {
        return (int) DB::table('g2g_companies')->insertGetId($over + ['sub_institute_id' => self::T, 'name' => 'Co ' . uniqid(), 'normalized_name' => 'co' . uniqid(), 'domain' => 'co' . uniqid() . '.example.org',
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function surat(array $over = []): array
    {
        return $over + ['state_id' => $this->stateId('GJ'), 'city_id' => $this->cityId('Surat', 'GJ'), 'country_code' => 'IN', 'geo_source' => 'evidence'];
    }

    /** @return array{0: ?int, 1: ?int, 2: ?string} state id, city id, country */
    private function place(string $table, int $id): array
    {
        $r = DB::table($table)->find($id);

        return [$r->state_id !== null ? (int) $r->state_id : null, $r->city_id !== null ? (int) $r->city_id : null, $r->country_code];
    }

    private function writer(): OutreachWriter
    {
        return new OutreachWriter();
    }

    // ── a person found for a company ─────────────────────────────────────────

    public function test_a_person_found_for_a_company_takes_the_companys_place_and_a_company_with_none_gives_none(): void
    {
        $this->columns();
        $placed = $this->company($this->surat());
        $bare = $this->company();

        SignalContactStore::save(self::T, $placed, null, [['full_name' => 'Meera Patel', 'email' => 'meera@riverdale.example.org']]);
        SignalContactStore::save(self::T, $bare, null, [['full_name' => 'Kiran Desai', 'email' => 'kiran@bare.example.org']]);

        $meera = DB::table('g2g_signal_contacts')->where('company_id', $placed)->first();
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'evidence'], [(int) $meera->state_id, (int) $meera->city_id, $meera->country_code, $meera->geo_source]);
        $kiran = DB::table('g2g_signal_contacts')->where('company_id', $bare)->first();
        $this->assertSame([null, null, null, null], [$kiran->state_id, $kiran->city_id, $kiran->country_code, $kiran->geo_source], 'a place is copied, never worked out');
    }

    public function test_a_host_without_the_columns_adds_a_person_exactly_as_before(): void
    {
        $company = $this->company(['state' => 'Gujarat', 'location' => 'Surat']);

        $n = SignalContactStore::save(self::T, $company, null, [['full_name' => 'Meera Patel', 'email' => 'meera@riverdale.example.org', 'location' => 'Surat']]);

        $this->assertSame(1, $n);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('g2g_signal_contacts', 'state_id'));
        $this->assertSame('Surat', DB::table('g2g_signal_contacts')->value('location'));
    }

    // ── the prospect account of the send engine ──────────────────────────────

    private function accountFor(object $company)
    {
        $bridge = new SignalContactBridge(app(OutreachDrafts::class));
        $m = new \ReflectionMethod($bridge, 'accountFor');
        $m->setAccessible(true);

        return $m->invoke($bridge, self::T, 1, $company);
    }

    public function test_the_prospect_account_carries_the_companys_place_and_an_existing_one_is_only_filled_where_empty(): void
    {
        $this->columns();
        $a = $this->company($this->surat(['name' => 'Placed Co', 'normalized_name' => 'placed co', 'domain' => 'placed.example.org']));
        $account = $this->accountFor(DB::table('g2g_companies')->find($a));

        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN'], $this->place('gtm_accounts', $account->id), 'a new account is made with the place');

        // An account that already exists (adopted by domain) with NO place gets it; one that has its own place keeps it.
        $b = $this->company($this->surat(['name' => 'Adopt Co', 'normalized_name' => 'adopt co', 'domain' => 'adopt.example.org']));
        $existing = DB::table('gtm_accounts')->insertGetId(['sub_institute_id' => self::T, 'name' => 'Adopt Co', 'domain' => 'adopt.example.org', 'stage' => 'target', 'created_at' => now(), 'updated_at' => now()]);
        $this->accountFor(DB::table('g2g_companies')->find($b));
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN'], $this->place('gtm_accounts', $existing), 'an empty place is filled');

        $c = $this->company($this->surat(['name' => 'Keep Co', 'normalized_name' => 'keep co', 'domain' => 'keep.example.org']));
        $own = DB::table('gtm_accounts')->insertGetId(['sub_institute_id' => self::T, 'name' => 'Keep Co', 'domain' => 'keep.example.org', 'stage' => 'target', 'state_id' => $this->stateId('MH'),
            'city_id' => $this->cityId('Pune', 'MH'), 'country_code' => 'IN', 'created_at' => now(), 'updated_at' => now()]);
        $this->accountFor(DB::table('g2g_companies')->find($c));
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH'), 'IN'], $this->place('gtm_accounts', $own), 'a place already recorded is never replaced');
    }

    // ── a company added or edited by hand ────────────────────────────────────

    public function test_a_company_typed_by_hand_is_placed_from_its_words_or_its_picked_ids_and_a_bad_id_writes_nothing(): void
    {
        $this->columns();
        $w = $this->writer();

        $typed = $w->addCompany(self::T, 1, ['name' => 'Typed Traders', 'state' => 'Gujarat', 'location' => 'Surat']);
        $picked = $w->addCompany(self::T, 1, ['name' => 'Picked Traders', 'state_id' => $this->stateId('KA'), 'city_id' => $this->cityId('Mysuru', 'KA')]);
        $nowhere = $w->addCompany(self::T, 1, ['name' => 'Nowhere Traders']);
        $bad = $w->addCompany(self::T, 1, ['name' => 'Bad Traders', 'state_id' => $this->stateId('GJ'), 'city_id' => $this->cityId('Pune', 'MH')]);

        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN'], $this->place('g2g_companies', $typed['id']));
        $this->assertSame('Gujarat', DB::table('g2g_companies')->find($typed['id'])->state, 'the words the person typed stay');
        $this->assertSame([$this->stateId('KA'), $this->cityId('Mysuru', 'KA'), 'IN'], $this->place('g2g_companies', $picked['id']));
        $this->assertSame('Karnataka', DB::table('g2g_companies')->find($picked['id'])->state, 'a picked place: the words follow the catalogue');
        $this->assertSame([null, null, null], $this->place('g2g_companies', $nowhere['id']), 'nothing named, nothing stored');
        $this->assertFalse($bad['ok']);
        $this->assertSame([422, 'bad_place'], [$bad['http'], $bad['code']]);
        $this->assertSame(0, DB::table('g2g_companies')->where('name', 'Bad Traders')->count(), 'a refused place writes nothing');
    }

    public function test_editing_a_company_by_hand_replaces_clears_or_leaves_the_place(): void
    {
        $this->columns();
        $w = $this->writer();
        $id = $w->addCompany(self::T, 1, ['name' => 'Edit Traders', 'state' => 'Gujarat', 'location' => 'Surat'])['id'];

        $w->updateCompany(self::T, $id, ['phone' => '9876543210']);
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN'], $this->place('g2g_companies', $id), 'a request that says nothing about the place leaves it alone');

        $w->updateCompany(self::T, $id, ['location' => 'Pune', 'state' => 'Maharashtra']);
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH'), 'IN'], $this->place('g2g_companies', $id), 'changed words are read again');

        $w->updateCompany(self::T, $id, ['location' => 'Head office, Plot 7', 'state' => 'Atlantis']);
        $row = DB::table('g2g_companies')->find($id);
        $this->assertSame([null, null], [$row->state_id, $row->city_id], 'words that name nothing we know clear the ids, so they never point at an old place');
        $this->assertSame(['Atlantis', 'Head office, Plot 7'], [$row->state, $row->location], 'and the words stay exactly as typed');

        $w->updateCompany(self::T, $id, ['state_id' => $this->stateId('KA')]);
        $this->assertSame([$this->stateId('KA'), null, 'IN'], $this->place('g2g_companies', $id), 'a picked place replaces');
        $this->assertSame('Karnataka', DB::table('g2g_companies')->find($id)->state);

        $refused = $w->updateCompany(self::T, $id, ['state_id' => 999999]);
        $this->assertSame([false, 'bad_place'], [$refused['ok'], $refused['code']]);
        $this->assertSame([$this->stateId('KA'), null, 'IN'], $this->place('g2g_companies', $id), 'a refused edit changes nothing');
    }

    public function test_a_company_signals_found_keeps_the_place_those_signals_gave_it(): void
    {
        $this->columns();
        $found = $this->company($this->surat(['source' => 'found']));

        $this->writer()->updateCompany(self::T, $found, ['state_id' => $this->stateId('KA'), 'location' => 'Mysuru']);

        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN'], $this->place('g2g_companies', $found));
    }

    // ── a person added or edited by hand ─────────────────────────────────────

    public function test_a_person_added_by_hand_takes_the_companys_place_unless_given_their_own(): void
    {
        $this->columns();
        $company = $this->company($this->surat());
        $w = $this->writer();

        $plain = $w->addPerson(self::T, 1, ['company_id' => $company, 'full_name' => 'Plain Person', 'email' => 'plain@riverdale-school.org']);
        $this->assertTrue($plain['ok'], json_encode($plain));
        $own = $w->addPerson(self::T, 1, ['company_id' => $company, 'full_name' => 'Pune Person', 'email' => 'pune@riverdale-school.org', 'location' => 'Pune, Maharashtra']);
        $picked = $w->addPerson(self::T, 1, ['company_id' => $company, 'full_name' => 'Picked Person', 'email' => 'picked@riverdale-school.org', 'state_id' => $this->stateId('KA')]);
        $refused = $w->addPerson(self::T, 1, ['company_id' => $company, 'full_name' => 'Refused Person', 'email' => 'refused@riverdale-school.org', 'city_id' => 987654]);

        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN'], $this->place('g2g_signal_contacts', $plain['id']));
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH'), 'IN'], $this->place('g2g_signal_contacts', $own['id']));
        $this->assertSame([$this->stateId('KA'), null, 'IN'], $this->place('g2g_signal_contacts', $picked['id']));
        $this->assertSame('bad_place', $refused['code']);
        $this->assertSame(0, DB::table('g2g_signal_contacts')->where('full_name', 'Refused Person')->count());
    }

    public function test_editing_a_person_rereads_a_changed_location_and_leaves_the_place_alone_otherwise(): void
    {
        $this->columns();
        $company = $this->company($this->surat());
        $w = $this->writer();
        $id = $w->addPerson(self::T, 1, ['company_id' => $company, 'full_name' => 'Edit Person', 'email' => 'edit@riverdale-school.org'])['id'];

        $w->updatePerson(self::T, $id, ['designation' => 'Principal']);
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN'], $this->place('g2g_signal_contacts', $id));

        $w->updatePerson(self::T, $id, ['location' => 'Patna']);
        $this->assertSame([$this->stateId('BR'), $this->cityId('Patna', 'BR'), 'IN'], $this->place('g2g_signal_contacts', $id));

        $w->updatePerson(self::T, $id, ['location' => 'Somewhere on the coast']);
        $row = DB::table('g2g_signal_contacts')->find($id);
        $this->assertSame([null, null], [$row->state_id, $row->city_id], 'words naming nothing clear the ids');
        $this->assertSame('Somewhere on the coast', $row->location);
    }

    public function test_a_host_without_the_columns_adds_companies_and_people_as_before(): void
    {
        $w = $this->writer();

        $c = $w->addCompany(self::T, 1, ['name' => 'Old Host Traders', 'state' => 'Gujarat', 'location' => 'Surat']);
        $p = $w->addPerson(self::T, 1, ['company_id' => $c['id'], 'full_name' => 'Old Host Person', 'email' => 'old@riverdale-school.org', 'location' => 'Surat']);
        $ids = $w->addCompany(self::T, 1, ['name' => 'Ids Ignored', 'state_id' => $this->stateId('GJ')]);

        $this->assertTrue($c['ok'] && $p['ok'] && $ids['ok'], 'ids are simply not used where there is no column');
        $this->assertSame(['Gujarat', 'Surat'], [DB::table('g2g_companies')->find($c['id'])->state, DB::table('g2g_companies')->find($c['id'])->location]);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('g2g_companies', 'state_id'));
    }

    // ── a signal turned into a lead ──────────────────────────────────────────

    private function promote(int $signalId)
    {
        return $this->postJson("/api/signals/opportunities/{$signalId}/promote-to-crm", [], $this->admin['h']);
    }

    public function test_a_signal_turned_into_a_lead_hands_over_its_own_place_else_its_companys_and_none_when_it_has_none(): void
    {
        $this->columns();
        $own = $this->makeSignal(self::T, [], ['name' => 'Own Place School']);
        DB::table('g2g_company_opportunities')->where('id', $own->id)->update($this->surat());
        $viaCompany = $this->makeSignal(self::T, [], ['name' => 'Company Place School']);
        DB::table('g2g_companies')->where('id', $viaCompany->company_id)->update($this->surat(['state_id' => $this->stateId('MH'), 'city_id' => $this->cityId('Pune', 'MH')]));
        $nowhere = $this->makeSignal(self::T, [], ['name' => 'Nowhere School']);

        $a = DB::table('crm_leads')->find((int) $this->promote($own->id)->assertCreated()->json('data.lead_id'));
        $b = DB::table('crm_leads')->find((int) $this->promote($viaCompany->id)->assertCreated()->json('data.lead_id'));
        $c = DB::table('crm_leads')->find((int) $this->promote($nowhere->id)->assertCreated()->json('data.lead_id'));

        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'evidence', 'Gujarat', 'Surat', 'India'], [(int) $a->state_id, (int) $a->city_id, $a->country_code, $a->geo_source, $a->state, $a->city, $a->country]);
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH'), 'Maharashtra', 'Pune'], [(int) $b->state_id, (int) $b->city_id, $b->state, $b->city], 'the signal named none: its company\'s place');
        $this->assertSame([null, null, null, null], [$c->state_id, $c->city_id, $c->state, $c->city], 'no place anywhere, none invented');
    }

    public function test_a_signal_turned_into_a_lead_on_a_host_without_the_columns_is_as_before(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Old Host School']);

        $lead = DB::table('crm_leads')->find((int) $this->promote($signal->id)->assertCreated()->json('data.lead_id'));

        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('crm_leads', 'state_id'));
        $this->assertNull($lead->state);
        $this->assertNull($lead->city);
    }
}
