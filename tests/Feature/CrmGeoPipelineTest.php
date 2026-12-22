<?php

namespace Tests\Feature;

use App\Domain\Crm\Leads\ConversionRecords;
use App\Domain\Crm\Leads\LeadConverter;
use App\Domain\Crm\Sales\OpportunityGtmSyncBridge;
use App\Domain\Signals\Outreach\OutreachLeadConverter;
use App\Domain\Signals\SignalOpportunityConverter;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsCrmGeoWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsGeoWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * Region > State > City through the CRM chain (GEO-CONTRACT 3 and 8, T2): a place is COPIED at every conversion - signal company > Outreach lead > opportunity > organisation and
 * contact - so the state and city ids are the SAME at every step, and nothing is guessed on the way:
 *
 *   - the whole chain keeps one pair of ids (one test follows a company all the way to the customer's organisation and its contact);
 *   - an organisation that already exists is given the place it lacks and never a different one (gaps only; an organisation that names a place in WORDS is left to the backfill);
 *   - a lead that names its place only in words is not given ids from another record (they could disagree);
 *   - a signal's own place wins over its company's, a company's is used when the signal has none, and a signal that names no state or city gives nothing (not even India);
 *   - the social-listening inbox, the public form, the Organisation 360 and the GTM bridge carry a place the same way;
 *   - a host that has not run the database step converts exactly as before.
 * The hand-built crm tables of CrmFullLifecycleGoldenPathTest have no place columns and stay green (that test is part of the suites run with this one).
 */
class CrmGeoPipelineTest extends TestCase
{
    use BuildsCrmGeoWorld;
    use BuildsFactsWorld;
    use BuildsGeoWorld;
    use BuildsLeadsWorld;
    use BuildsPipelineWorld;

    /** @var array{id: int, h: array<string, string>} */
    private array $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCrmGeoWorld();
        $this->user = $this->crmUser();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * A signal, its company and a person at that company, all at one place (the Outreach flow's own rows: ids, the country code the signals flow keeps, and the source of the place).
     *
     * @return array{signal: \App\Domain\Signals\Opportunities\CompanyOpportunity, company: int, person: int}
     */
    private function placedSignal(string $state = 'GJ', ?string $city = 'Ahmedabad', string $name = 'Riverdale School'): array
    {
        $signal = $this->makeSignal(self::T, ['title' => 'Opens a new campus'], ['name' => $name, 'normalized_name' => strtolower($name), 'website' => 'https://riverdale.example', 'industry' => 'Education']);
        $at = fn (string $entity) => $this->placeOf($entity, $state, $city) + ['country_code' => 'IN', 'geo_source' => 'evidence'];
        DB::table('g2g_companies')->where('id', $signal->company_id)->update($at('company'));
        DB::table('g2g_company_opportunities')->where('id', $signal->id)->update($at('signal'));
        $person = (int) DB::table('g2g_signal_contacts')->insertGetId($at('signal_contact') + [
            'sub_institute_id' => self::T, 'company_id' => $signal->company_id, 'full_name' => 'Meera Joshi', 'designation' => 'Principal', 'email' => 'meera@riverdale.example', 'phone' => '+919876543210',
            'verification_status' => 'unverified', 'source' => 'found', 'consent_status' => 'unknown', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['signal' => $signal->fresh(), 'company' => (int) $signal->company_id, 'person' => $person];
    }

    /** The [state id, city id] pair of a row. @return array{0: int|null, 1: int|null} */
    private function pair(string $entity, int $id): array
    {
        return array_values($this->idsOf($entity, $id));
    }

    /** What every step of the Ahmedabad chain must hold. @return array{0: int, 1: int} */
    private function ahmedabad(): array
    {
        return [$this->stateId('GJ'), $this->cityId('Ahmedabad', 'GJ')];
    }

    private function convertLead(int $leadId, array $body)
    {
        return $this->postJson("/api/crm/leads/{$leadId}/convert", $body + ['assignedTo' => $this->user['id']], $this->user['h']);
    }

    // ── the whole chain ──────────────────────────────────────────────────────

    public function test_the_same_state_and_city_ids_travel_from_the_signal_company_to_the_customers_organisation_and_contact(): void
    {
        $s = $this->placedSignal();

        // 1. Outreach: the company (and its person) becomes a lead
        $made = app(OutreachLeadConverter::class)->convert(self::T, $this->user['id'], $s['company'], $s['person']);
        $this->assertTrue($made['ok']);
        $lead = DB::table('crm_leads')->find($made['lead_id']);
        $this->assertSame($this->ahmedabad(), $this->pair('lead', (int) $lead->id), 'the lead has the company\'s ids');
        $this->assertSame(['IN', 'evidence', 'Ahmedabad', 'Gujarat', 'India'], [$lead->country_code, $lead->geo_source, $lead->city, $lead->state, $lead->country], 'and the words that go with them');

        // 2. the lead becomes a contact and an opportunity (no organisation yet: the customer converts when it WINS)
        $r = $this->convertLead((int) $lead->id, ['createOrganization' => false, 'createContact' => true, 'createOpportunity' => true])->assertOk();
        $oppId = (int) $r->json('data.opportunityId');
        $contactId = (int) $r->json('data.contactId');
        $this->assertSame($this->ahmedabad(), $this->pair('opportunity', $oppId), 'the opportunity is where the lead is');
        $this->assertSame($this->ahmedabad(), $this->pair('contact', $contactId), 'the person\'s mailing place is where the lead is');
        $this->assertSame(0, DB::table('crm_organizations')->count());

        // 3. the opportunity is won: the customer's organisation is made, with the same ids
        $this->putJson("/api/crm/opportunities/{$oppId}/stage", ['salesStage' => 'Closed Won'], $this->user['h'])->assertOk();
        $org = DB::table('crm_organizations')->sole();
        $this->assertSame($this->ahmedabad(), $this->pair('organization', (int) $org->id), 'the organisation has the same ids');
        $this->assertSame(['Ahmedabad', 'Gujarat', 'India'], [$org->billing_city, $org->billing_state, $org->billing_country]);
        $this->assertSame((int) $org->id, (int) DB::table('crm_contacts')->where('id', $contactId)->value('organization_id'), 'the person is filed under it');

        // every step of the chain, side by side
        $this->assertSame([$this->ahmedabad()], array_values(array_unique([
            $this->pair('company', $s['company']), $this->pair('signal', (int) $s['signal']->id), $this->pair('signal_contact', $s['person']), $this->pair('lead', (int) $lead->id),
            $this->pair('opportunity', $oppId), $this->pair('contact', $contactId), $this->pair('organization', (int) $org->id),
        ], SORT_REGULAR)), 'one pair of ids, seven records');

        // and the screens read them back (camelCase, ids as numbers)
        $this->getJson("/api/crm/organizations/{$org->id}", $this->user['h'])->assertOk()->assertJsonPath('data.billingStateId', $this->ahmedabad()[0])->assertJsonPath('data.billingCityId', $this->ahmedabad()[1]);
        $this->getJson("/api/crm/opportunities/{$oppId}", $this->user['h'])->assertOk()->assertJsonPath('data.stateId', $this->ahmedabad()[0])->assertJsonPath('data.cityId', $this->ahmedabad()[1]);
        $this->getJson("/api/crm/contacts/{$contactId}", $this->user['h'])->assertOk()->assertJsonPath('data.mailingStateId', $this->ahmedabad()[0])->assertJsonPath('data.mailingCityId', $this->ahmedabad()[1]);
        $this->getJson("/api/crm/leads/{$lead->id}", $this->user['h'])->assertOk()->assertJsonPath('data.stateId', $this->ahmedabad()[0])->assertJsonPath('data.cityId', $this->ahmedabad()[1]);
    }

    public function test_a_company_with_no_place_gives_its_lead_no_place_and_no_country(): void
    {
        $s = $this->makeSignal(self::T, [], ['name' => 'Mystery Co', 'normalized_name' => 'mystery co']);
        DB::table('g2g_companies')->where('id', $s->company_id)->update(['country_code' => 'IN']);   // India-wide: the signals flow's default, no state, no city

        $made = app(OutreachLeadConverter::class)->convert(self::T, $this->user['id'], (int) $s->company_id, null);

        $lead = DB::table('crm_leads')->find($made['lead_id']);
        $this->assertSame([null, null, null, null], [$lead->state_id, $lead->city_id, $lead->country_code, $lead->geo_source], 'an India-wide default is not a place of the CRM');
        $this->assertNull($lead->city);
    }

    // ── Convert Lead ─────────────────────────────────────────────────────────

    public function test_convert_lead_gives_the_organisation_the_lead_place_and_cuts_the_words_to_the_width_of_its_columns(): void
    {
        $lead = $this->makeLead(self::T, $this->placeOf('lead', 'MH', 'Pune') + ['country_code' => 'IN', 'geo_source' => 'selected', 'city' => str_repeat('P', 80), 'state' => 'Maharashtra', 'country' => 'India', 'postal_code' => '411001']);

        $this->convertLead($lead, ['createOrganization' => true, 'createContact' => true, 'createOpportunity' => true])->assertOk();

        $org = DB::table('crm_organizations')->sole();
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH')], $this->pair('organization', (int) $org->id), 'the ids are the lead\'s');
        $this->assertSame(50, mb_strlen($org->billing_city), 'the organisation\'s city word is 50 wide: the lead\'s 80 characters are cut in code (live cuts silently)');
        $contact = DB::table('crm_contacts')->sole();
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH')], $this->pair('contact', (int) $contact->id));
        $this->assertSame(50, mb_strlen($contact->mailing_city));
        $this->assertSame($this->pair('lead', $lead), $this->pair('opportunity', (int) DB::table('crm_opportunities')->sole()->id));
        $this->assertSame('411001', $org->billing_code);
    }

    public function test_a_lead_with_no_ids_copies_none_and_its_words_go_across_as_before(): void
    {
        $lead = $this->makeLead(self::T, ['city' => 'Navrangpura', 'state' => 'Gujarat', 'country' => 'India']);   // an old lead: words only

        $this->convertLead($lead, ['createOrganization' => true, 'createContact' => false, 'createOpportunity' => true])->assertOk();

        $org = DB::table('crm_organizations')->sole();
        $this->assertSame([null, null], $this->pair('organization', (int) $org->id), 'no ids were invented from the words (geo:backfill reads those)');
        $this->assertSame(['Navrangpura', 'Gujarat', 'India'], [$org->billing_city, $org->billing_state, $org->billing_country], 'the words are copied exactly as they always were');
        $this->assertSame([null, null], $this->pair('opportunity', (int) DB::table('crm_opportunities')->sole()->id));
    }

    // ── an organisation that exists ──────────────────────────────────────────

    public function test_an_existing_organisation_with_no_place_is_given_the_leads_place_and_one_that_has_a_place_is_never_changed(): void
    {
        $bare = $this->makeOrganization(self::T, ['name' => 'Alpha School']);
        $placed = $this->makeOrganization(self::T, ['name' => 'Beta School'] + $this->placeOf('organization', 'MH', 'Pune') + ['billing_city' => 'Pune', 'billing_state' => 'Maharashtra', 'geo_source' => 'selected']);
        $worded = $this->makeOrganization(self::T, ['name' => 'Gamma School', 'billing_city' => 'Delhi', 'billing_state' => 'Delhi']);   // an old row: its place is in words only
        foreach (['Alpha School', 'Beta School', 'Gamma School'] as $company) {
            $lead = $this->makeLead(self::T, $this->placeOf('lead', 'GJ', 'Ahmedabad') + ['company' => $company, 'city' => 'Ahmedabad', 'state' => 'Gujarat', 'country_code' => 'IN']);
            $this->convertLead($lead, ['createOrganization' => true, 'createContact' => false, 'createOpportunity' => false])->assertOk();
        }

        $this->assertSame($this->ahmedabad(), $this->pair('organization', $bare), 'the empty place is filled with the lead\'s ids');
        $this->assertSame('Ahmedabad', DB::table('crm_organizations')->where('id', $bare)->value('billing_city'), 'and its words');
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH')], $this->pair('organization', $placed), 'a place that is recorded is never replaced');
        $this->assertSame('Pune', DB::table('crm_organizations')->where('id', $placed)->value('billing_city'));
        $this->assertSame([null, null], $this->pair('organization', $worded), 'an organisation that says where it is in WORDS gets no ids from a lead that may disagree');
        $this->assertSame('Delhi', DB::table('crm_organizations')->where('id', $worded)->value('billing_city'));
        $this->assertSame(3, DB::table('crm_organizations')->count(), 'none of them was duplicated');
    }

    public function test_the_conversion_records_writer_fills_gaps_only_whoever_calls_it(): void
    {
        $existing = $this->makeOrganization(self::T, ['name' => 'Delta School', 'billing_state_id' => $this->stateId('GJ')]);   // a state but no city

        ConversionRecords::organization(self::T, 1, 1, 'Delta School', $this->placeOf('organization', 'GJ', 'Surat') + ['billing_city' => 'Surat']);

        $this->assertSame([$this->stateId('GJ'), null], $this->pair('organization', $existing), 'a partly recorded place is left as it is: it is not an empty place, so nothing is added');
    }

    // ── a signal straight to an opportunity ──────────────────────────────────

    public function test_a_signals_own_place_goes_to_the_organisation_the_new_person_and_the_opportunity(): void
    {
        $s = $this->placedSignal('GJ', 'Ahmedabad');
        DB::table('g2g_company_opportunities')->where('id', $s['signal']->id)->update($this->placeOf('signal', 'GJ', 'Surat'));   // the signal names Surat; its company says Ahmedabad
        $signal = $s['signal']->fresh();

        $out = SignalOpportunityConverter::convert($signal, self::T, $this->user['id'], ['person' => ['firstName' => 'Asha', 'lastName' => 'Rao', 'email' => 'asha@riverdale.example']]);

        $this->assertSame(201, $out['http']);
        $surat = [$this->stateId('GJ'), $this->cityId('Surat', 'GJ')];
        $this->assertSame($surat, $this->pair('opportunity', (int) $out['body']['data']['opportunity_id']), 'the signal\'s own place wins over its company\'s');
        $this->assertSame($surat, $this->pair('organization', (int) $out['body']['data']['organization_id']));
        $this->assertSame($surat, $this->pair('contact', (int) $out['body']['data']['contact_id']), 'a new person works where the signal is');
        $this->assertSame('Surat', DB::table('crm_organizations')->sole()->billing_city);
    }

    public function test_a_signal_with_no_place_of_its_own_takes_its_companys_and_one_with_nothing_gives_nothing(): void
    {
        $s = $this->placedSignal('GJ', 'Ahmedabad');
        DB::table('g2g_company_opportunities')->where('id', $s['signal']->id)->update(['state_id' => null, 'city_id' => null, 'country_code' => 'IN']);

        $out = SignalOpportunityConverter::convert($s['signal']->fresh(), self::T, $this->user['id'], ['createOrganization' => false]);

        $this->assertSame($this->ahmedabad(), $this->pair('opportunity', (int) $out['body']['data']['opportunity_id']), 'the company\'s place stands in for a signal that names none');

        $bare = $this->makeSignal(self::T, ['country_code' => 'IN'], ['name' => 'Nowhere Ltd', 'normalized_name' => 'nowhere ltd']);
        $out2 = SignalOpportunityConverter::convert($bare, self::T, $this->user['id'], []);
        $oppId = (int) $out2['body']['data']['opportunity_id'];
        $this->assertSame([null, null], $this->pair('opportunity', $oppId));
        $this->assertNull(DB::table('crm_opportunities')->where('id', $oppId)->value('country_code'), 'a country alone (the signals flow\'s India default) is not copied: the CRM has no default country');
        $this->assertSame([null, null], $this->pair('organization', (int) $out2['body']['data']['organization_id']));
    }

    // ── the win ──────────────────────────────────────────────────────────────

    public function test_a_win_with_no_lead_takes_the_opportunitys_place_else_the_signal_companys(): void
    {
        $s = $this->placedSignal('KA', 'Bengaluru', 'Garden City College');
        $opp = $this->makeOpportunity(self::T, ['name' => 'Garden City College - Opportunity', 'source_company_opportunity_id' => $s['signal']->id]);   // made before the place existed: no place of its own
        $this->putJson("/api/crm/opportunities/{$opp}/stage", ['salesStage' => 'Closed Won'], $this->user['h'])->assertOk();

        $org = DB::table('crm_organizations')->where('name', 'Garden City College')->sole();
        $this->assertSame([$this->stateId('KA'), $this->cityId('Bengaluru', 'KA')], $this->pair('organization', (int) $org->id), 'the signal company\'s ids');

        $other = $this->placedSignal('KA', 'Bengaluru', 'Lake City College');
        $own = $this->makeOpportunity(self::T, ['name' => 'Lake City College - Opportunity', 'source_company_opportunity_id' => $other['signal']->id] + $this->placeOf('opportunity', 'GJ', 'Surat'));
        $this->putJson("/api/crm/opportunities/{$own}/stage", ['salesStage' => 'Closed Won'], $this->user['h'])->assertOk();
        $second = DB::table('crm_organizations')->where('name', 'Lake City College')->sole();
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ')], $this->pair('organization', (int) $second->id), 'the opportunity\'s own place (a person may have corrected it) before the company\'s');
    }

    public function test_a_lead_that_names_its_place_only_in_words_is_not_given_ids_from_another_record_at_the_win(): void
    {
        $s = $this->placedSignal('KA', 'Bengaluru', 'Garden City College');
        $lead = $this->makeLead(self::T, ['company' => 'Garden City College', 'city' => 'Mysuru', 'state' => 'Karnataka', 'source_company_opportunity_id' => $s['signal']->id]);   // words, no ids
        $out = LeadConverter::convert(DB::table('crm_leads')->find($lead), self::T, $this->user['id'], $this->user['id'], false, false, null, true);
        DB::table('crm_opportunities')->where('id', $out['opportunity_id'])->update($this->placeOf('opportunity', 'KA', 'Bengaluru'));   // the opportunity says Bengaluru, the lead's words say Mysuru

        $this->putJson("/api/crm/opportunities/{$out['opportunity_id']}/stage", ['salesStage' => 'Closed Won'], $this->user['h'])->assertOk();

        $org = DB::table('crm_organizations')->sole();
        $this->assertSame('Mysuru', $org->billing_city, 'the lead\'s words stand');
        $this->assertSame([null, null], $this->pair('organization', (int) $org->id), 'and no id from another record is put beside words that may say something else');
    }

    // ── the other ways in ────────────────────────────────────────────────────

    public function test_the_signal_inbox_promotes_with_the_place_of_the_organisation_it_is_linked_to_and_nothing_else(): void
    {
        $org = $this->makeOrganization(self::T, ['name' => 'Linked School'] + $this->placeOf('organization', 'GJ', 'Surat') + ['billing_city' => 'Surat', 'billing_state' => 'Gujarat']);
        $other = $this->makeOrganization(self::T, ['name' => 'Unplaced School']);
        $inbox = fn (?int $linked) => (int) DB::table('crm_signal_inbox')->insertGetId(['sub_institute_id' => self::T, 'signal_key' => 'k' . uniqid(), 'source_name' => 'manual', 'title' => 'A school is hiring', 'body' => 'text', 'status' => 'accepted',
            'classification' => 'buying_signal', 'linked_account_id' => $linked, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $lead = $this->postJson('/api/crm/signal-inbox/' . $inbox($org) . '/promote', ['promoted_to' => 'lead'], $this->user['h'])->assertOk()->json('data.promoted_id');
        $deal = $this->postJson('/api/crm/signal-inbox/' . $inbox($org) . '/promote', ['promoted_to' => 'opportunity'], $this->user['h'])->assertOk()->json('data.promoted_id');
        $none = $this->postJson('/api/crm/signal-inbox/' . $inbox($other) . '/promote', ['promoted_to' => 'lead'], $this->user['h'])->assertOk()->json('data.promoted_id');
        $unlinked = $this->postJson('/api/crm/signal-inbox/' . $inbox(null) . '/promote', ['promoted_to' => 'opportunity'], $this->user['h'])->assertOk()->json('data.promoted_id');

        $surat = [$this->stateId('GJ'), $this->cityId('Surat', 'GJ')];
        $this->assertSame($surat, $this->pair('lead', (int) $lead), 'the lead is where the linked organisation is');
        $this->assertSame('Surat', DB::table('crm_leads')->where('id', $lead)->value('city'));
        $this->assertSame($surat, $this->pair('opportunity', (int) $deal));
        $this->assertSame([null, null], $this->pair('lead', (int) $none), 'an organisation with no place gives none');
        $this->assertSame([null, null], $this->pair('opportunity', (int) $unlinked), 'a signal linked to nobody gives none');
    }

    public function test_the_public_form_stores_the_visitors_words_and_the_ids_only_when_the_words_name_a_real_place(): void
    {
        DB::table('crm_lead_capture_settings')->insert(['sub_institute_id' => self::T, 'is_enabled' => true, 'public_key' => 'abc123', 'default_lead_source' => 'Web', 'default_assigned_to' => $this->user['id'],
            'submissions_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $submit = fn (array $body) => $this->postJson('/api/public/lead-capture/abc123', $body + ['lastName' => 'Visitor' . uniqid()])->assertStatus(201);

        $submit(['company' => 'A', 'state' => 'Gujarat', 'city' => 'Ahmedabad']);
        $submit(['company' => 'B', 'state' => 'Bagmati Province', 'city' => 'Kathmandu']);
        $submit(['company' => 'C', 'city' => 'Aurangabad']);   // two states have an Aurangabad, and no state is given: no guess
        $submit(['company' => 'D']);

        $row = fn (string $company) => DB::table('crm_leads')->where('company', $company)->sole();
        $this->assertSame($this->ahmedabad(), $this->pair('lead', (int) $row('A')->id));
        $this->assertSame(['Ahmedabad', 'Gujarat'], [$row('A')->city, $row('A')->state]);
        $this->assertSame([null, null, 'Kathmandu', 'Bagmati Province'], [$row('B')->state_id, $row('B')->city_id, $row('B')->city, $row('B')->state], 'unknown words are kept and never matched to something near');
        $this->assertSame([null, null, 'Aurangabad'], [$row('C')->state_id, $row('C')->city_id, $row('C')->city], 'ambiguous: no ids, the word stays');
        $this->assertSame([null, null, null], [$row('D')->state_id, $row('D')->city_id, $row('D')->state], 'a form that sends no place stores none');
    }

    // ── GTM bridge and Organisation 360 ──────────────────────────────────────

    public function test_the_gtm_bridge_carries_the_place_to_the_account_it_makes_and_back_to_the_organisation_and_opportunity(): void
    {
        $org = $this->makeOrganization(self::T, ['name' => 'Bridge School'] + $this->placeOf('organization', 'GJ', 'Ahmedabad') + ['billing_city' => 'Ahmedabad', 'billing_state' => 'Gujarat']);
        $opp = $this->makeOpportunity(self::T, ['name' => 'Bridge deal', 'organization_id' => $org, 'sales_stage' => 'Prospecting'] + $this->placeOf('opportunity', 'GJ', 'Ahmedabad'));

        OpportunityGtmSyncBridge::syncOpportunityToGtm(self::T, $opp, $this->user['id']);

        $account = DB::table('gtm_accounts')->where('crm_organization_id', $org)->sole();
        $this->assertSame($this->ahmedabad(), $this->pair('gtm_account', (int) $account->id), 'the account made for the organisation is where it is');

        // the other way: a GTM deal on an account that has a place makes an organisation and an opportunity there
        $gtm = (int) DB::table('gtm_accounts')->insertGetId(['sub_institute_id' => self::T, 'name' => 'Pune Trust', 'stage' => 'target', 'created_at' => now(), 'updated_at' => now()] + $this->placeOf('gtm_account', 'MH', 'Pune'));
        $deal = $this->makeDeal(self::T, ['account_id' => $gtm, 'name' => 'Pune deal']);
        $oppId = OpportunityGtmSyncBridge::syncGtmDealToOpportunity(self::T, $deal, $this->user['id']);

        $pune = [$this->stateId('MH'), $this->cityId('Pune', 'MH')];
        $madeOrg = DB::table('crm_organizations')->where('name', 'Pune Trust')->sole();
        $this->assertSame($pune, $this->pair('organization', (int) $madeOrg->id));
        $this->assertSame($pune, $this->pair('opportunity', (int) $oppId));
    }

    public function test_the_gtm_bridge_never_puts_ids_on_an_account_or_organisation_that_says_another_place_in_words(): void
    {
        $org = $this->makeOrganization(self::T, ['name' => 'Words School'] + $this->placeOf('organization', 'GJ', 'Ahmedabad') + ['billing_city' => 'Ahmedabad']);
        $opp = $this->makeOpportunity(self::T, ['name' => 'Words deal', 'organization_id' => $org, 'sales_stage' => 'Prospecting']);
        DB::table('gtm_accounts')->insert(['sub_institute_id' => self::T, 'name' => 'Words School', 'stage' => 'target', 'location' => 'Pune', 'created_at' => now(), 'updated_at' => now()]);

        OpportunityGtmSyncBridge::syncOpportunityToGtm(self::T, $opp, $this->user['id']);

        $account = DB::table('gtm_accounts')->where('name', 'Words School')->sole();
        $this->assertSame([null, null, 'Pune'], [$account->state_id, $account->city_id, $account->location], 'the account says Pune in words: the organisation\'s Ahmedabad is not written beside it');

        $gtm = (int) DB::table('gtm_accounts')->insertGetId(['sub_institute_id' => self::T, 'name' => 'Placed Account', 'stage' => 'target', 'created_at' => now(), 'updated_at' => now()] + $this->placeOf('gtm_account', 'MH', 'Pune'));
        $existingOrg = $this->makeOrganization(self::T, ['name' => 'Placed Account', 'billing_city' => 'Surat']);   // the organisation of the same name says Surat in words
        $deal = $this->makeDeal(self::T, ['account_id' => $gtm]);
        $oppId = OpportunityGtmSyncBridge::syncGtmDealToOpportunity(self::T, $deal, $this->user['id']);

        $this->assertSame([null, null], $this->pair('organization', $existingOrg), 'an organisation that names a place in words is left alone');
        $this->assertSame([null, null], $this->pair('opportunity', (int) $oppId), 'and the opportunity does not take the account\'s ids beside the organisation\'s different words');
    }

    // ── a host without the database step ─────────────────────────────────────

    public function test_a_host_without_the_place_columns_converts_exactly_as_before_and_the_screens_say_null(): void
    {
        $lead = $this->makeLead(self::T, $this->placeOf('lead', 'GJ', 'Ahmedabad') + ['city' => 'Ahmedabad', 'state' => 'Gujarat', 'country' => 'India']);
        $this->dropPlaceColumns();   // the code is deployed, the tables are not changed yet

        $r = $this->convertLead($lead, ['createOrganization' => true, 'createContact' => true, 'createOpportunity' => true])->assertOk();

        $org = DB::table('crm_organizations')->sole();
        $this->assertSame(['Ahmedabad', 'Gujarat', 'India'], [$org->billing_city, $org->billing_state, $org->billing_country], 'the words are copied as they always were');
        $this->assertFalse(property_exists($org, 'billing_state_id'));
        $this->getJson("/api/crm/organizations/{$org->id}", $this->user['h'])->assertOk()->assertJsonPath('data.billingStateId', null)->assertJsonPath('data.billingCityId', null);
        $this->getJson('/api/crm/organizations?state=' . $this->stateId('GJ') . '&geo_facets=1', $this->user['h'])->assertOk()->assertJsonPath('geo_facets.available', false)->assertJsonPath('data.pagination.total', 1);
        $this->assertNotNull($r->json('data.opportunityId'));
    }

    public function test_a_host_without_the_geography_tables_converts_exactly_as_before(): void
    {
        $lead = $this->makeLead(self::T, $this->placeOf('lead', 'GJ', 'Ahmedabad') + ['city' => 'Ahmedabad', 'state' => 'Gujarat']);
        $this->dropGeography();

        $this->convertLead($lead, ['createOrganization' => true, 'createContact' => false, 'createOpportunity' => true])->assertOk();

        $org = DB::table('crm_organizations')->sole();
        $this->assertSame([null, null, 'Ahmedabad'], [$org->billing_state_id, $org->billing_city_id, $org->billing_city], 'with no geography the ids are not copied, the words are');
        $this->getJson('/api/crm/leads?geo_facets=1&state=1', $this->user['h'])->assertOk()->assertJsonPath('geo_facets.available', false);
    }
}
