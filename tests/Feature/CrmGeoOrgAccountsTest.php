<?php

namespace Tests\Feature;

use App\Domain\AgentGateway\OrgAgentContextBuilder;
use App\Domain\Ask\AskCaller;
use App\Domain\Ask\AskRecords;
use App\Domain\OrgAccounts\OrgAccount;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsCrmGeoWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsGeoWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * The place on the Organisation 360 list and on what the assistants are shown (GEO-CONTRACT 2.2 and 8 item 3, T2):
 *
 *   - the Discovered scope list takes `zone`, `state`, `city` and `geo_facets=1`; an identity is where its CRM organisation's own billing place says, otherwise where its Signals
 *     company is - one PAIR, never a state of one and a city of the other - and a deleted organisation or another organisation's row counts for nothing;
 *   - the place ANDs with the search, the lifecycle and "has a CRM organisation"; its options are honest (choosing one gives the count it showed);
 *   - "Create the CRM organisation" starts the organisation where the identity's company is (else its GTM account), and nothing is invented when neither says;
 *   - Ask and the Organisation agent are shown the place as words when it is recorded.
 * A host that has only some of the columns uses what it has; one with none ignores the parameters and says `available: false`.
 */
class CrmGeoOrgAccountsTest extends TestCase
{
    use BuildsCrmGeoWorld;
    use BuildsFactsWorld;
    use BuildsGeoWorld;
    use BuildsLeadsWorld;
    use BuildsPipelineWorld;

    private const P = '/api/org-accounts';

    /** @var array{id: int, h: array<string, string>} */
    private array $user;

    /** @var array<string, int> identity id by name */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCrmGeoWorld();
        $this->user = $this->crmUser();
    }

    // ── the world ────────────────────────────────────────────────────────────

    /** An identity, with the CRM organisation and / or the Signals company it points at, each with the place given (null = none recorded). @param array<string, mixed> $over */
    private function identity(string $name, ?array $crm, ?array $company, array $over = [], int $tenant = self::T): int
    {
        $pointers = [];
        if ($crm !== null) {
            $pointers['crm_organization_id'] = $this->makeOrganization($tenant, ['name' => $name] + $crm);
        }
        if ($company !== null) {
            $pointers['g2g_company_id'] = (int) DB::table('g2g_companies')->insertGetId(['sub_institute_id' => $tenant, 'name' => $name, 'normalized_name' => strtolower($name), 'created_at' => now(), 'updated_at' => now()] + $company);
        }

        return $this->id[$name] = (int) DB::table('g2g_org_accounts')->insertGetId($over + $pointers + ['sub_institute_id' => $tenant, 'name' => $name, 'normalized_name' => strtolower($name),
            'lifecycle' => 'discovered', 'created_at' => '2026-11-01 09:00:00', 'updated_at' => '2026-11-01 09:00:00']);
    }

    /**
     * School One    CRM Ahmedabad (own)  + company Pune         -> the CRM organisation's: Ahmedabad, Gujarat
     * School Two    CRM no place         + company Surat        -> the company's: Surat, Gujarat        (lifecycle target)
     * Trust Three   company Pune only                           -> Pune, Maharashtra
     * Trust Four    company with no place                       -> nowhere
     * School Five   CRM Patna only                              -> Patna, Bihar
     * Trust Six     CRM deleted          + company Delhi        -> Delhi (a deleted organisation says nothing)
     * School Eight  CRM Gujarat (no city)+ company Surat        -> Gujarat, no city (a PAIR: the company's Surat is not borrowed)
     * Foreign       another organisation's, Gujarat
     */
    private function world(): void
    {
        $crm = fn (string $s, ?string $c = null) => $this->placeOf('organization', $s, $c);
        $co = fn (string $s, ?string $c = null) => $this->placeOf('company', $s, $c) + ['country_code' => 'IN'];
        $this->identity('School One', $crm('GJ', 'Ahmedabad'), $co('MH', 'Pune'));
        $this->identity('School Two', [], $co('GJ', 'Surat'), ['lifecycle' => 'target']);
        $this->identity('Trust Three', null, $co('MH', 'Pune'));
        $this->identity('Trust Four', null, ['country_code' => 'IN']);
        $this->identity('School Five', $crm('BR', 'Patna'), null);
        $this->identity('Trust Six', ['deleted_at' => now()], $co('DL', 'Delhi'));
        $this->identity('School Eight', $crm('GJ'), $co('GJ', 'Surat'));
        $this->identity('Foreign', null, $co('GJ', 'Ahmedabad'), [], self::T + 1);
    }

    /** @return list<string> the names the list answers for a query string, sorted */
    private function names(string $query = ''): array
    {
        $rows = $this->getJson(self::P . '?per_page=50' . ($query === '' ? '' : '&' . $query), $this->user['h'])->assertOk()->json('data');
        $names = array_column($rows, 'name');
        sort($names);

        return $names;
    }

    // ── the filter ───────────────────────────────────────────────────────────

    public function test_an_identity_is_where_its_crm_organisation_says_else_where_its_company_is(): void
    {
        $this->world();
        $gj = $this->stateId('GJ');

        $this->assertCount(7, $this->names(), 'no filter: this organisation\'s seven identities');
        $this->assertSame(['School Eight', 'School One', 'School Two'], $this->names("state={$gj}"), 'One: its own Ahmedabad (not the company\'s Pune); Two: the company\'s Surat; Eight: Gujarat');
        $this->assertSame(['School One'], $this->names("state={$gj}&city=" . $this->cityId('Ahmedabad', 'GJ')));
        $this->assertSame(['School Two'], $this->names("state={$gj}&city=" . $this->cityId('Surat', 'GJ')), 'Eight\'s CRM organisation names only Gujarat: the company\'s Surat is not borrowed for it');
        $this->assertSame(['School Eight'], $this->names("state={$gj}&city=none"));
        $this->assertSame(['Trust Three'], $this->names('state=' . $this->stateId('MH')), 'One has a Pune company but its organisation says Ahmedabad');
        $this->assertSame(['Trust Six'], $this->names('state=' . $this->stateId('DL')), 'a deleted CRM organisation is no place: the company\'s Delhi');
        $this->assertSame(['School Eight', 'School One', 'School Two', 'Trust Three'], $this->names('zone=west'));
        $this->assertSame(['School Five'], $this->names('zone=east'));
        $this->assertSame(['Trust Four'], $this->names('state=none'));
        $this->assertSame(['School Five', 'Trust Four'], $this->names('zone=east,none'));
    }

    public function test_the_place_is_anded_with_the_search_the_lifecycle_and_having_a_crm_organisation(): void
    {
        $this->world();
        $gj = $this->stateId('GJ');

        $this->assertSame(['School Eight', 'School One', 'School Two'], $this->names("state={$gj}&q=School"));
        $this->assertSame([], $this->names("state={$gj}&q=Trust"), 'no Trust is in Gujarat');
        $this->assertSame(['School Two'], $this->names("state={$gj}&lifecycle=target"));
        $this->assertSame(['School Eight', 'School One', 'School Two'], $this->names("state={$gj}&has_crm=1"));
        $this->assertSame([], $this->names("state={$gj}&has_crm=0"));
        $this->assertSame(['School Five'], $this->names('q=School&zone=east&has_crm=1'));
        $this->assertSame(3, $this->getJson(self::P . "?state={$gj}&q=School", $this->user['h'])->json('meta.total'), 'and the page total is the same rows');
    }

    public function test_the_options_follow_the_other_filters_and_every_one_promises_what_it_gives(): void
    {
        $this->world();
        $gj = (string) $this->stateId('GJ');

        $plain = $this->getJson(self::P, $this->user['h'])->assertOk()->json();
        $this->assertArrayNotHasKey('geo_facets', $plain, 'not asked for, not sent: the exact keys of the answer are as they were');

        $none = $this->getJson(self::P . '?geo_facets=1', $this->user['h'])->assertOk()->json('geo_facets');
        $this->assertTrue($none['available']);
        $this->assertEquals(['west' => 4, 'east' => 1, 'north' => 1, 'none' => 1], array_column($none['zones'], 'count', 'value'));
        $inGujarat = $this->getJson(self::P . "?geo_facets=1&state={$gj}", $this->user['h'])->json('geo_facets');
        $this->assertEquals(['Ahmedabad' => 1, 'Surat' => 1, 'Not recorded' => 1], array_column($inGujarat['cities'], 'count', 'label'));
        $targets = $this->getJson(self::P . '?geo_facets=1&lifecycle=target', $this->user['h'])->json('geo_facets');
        $this->assertEquals(['west' => 1], array_column($targets['zones'], 'count', 'value'), 'only the target identity is counted when the lifecycle is chosen');

        foreach ([['', ''], ['q=School&', 'School'], ['has_crm=1&', 'crm']] as [$filter, $label]) {
            foreach ([[], ['zone' => 'west'], ['state' => $gj], ['zone' => 'west', 'state' => $gj]] as $start) {
                $facets = $this->getJson(self::P . '?geo_facets=1&' . $filter . http_build_query($start), $this->user['h'])->assertOk()->json('geo_facets');
                $total = fn (array $q) => $this->getJson(self::P . '?per_page=50&' . $filter . http_build_query($q), $this->user['h'])->json('meta.total');
                foreach ($facets['zones'] as $o) {
                    $this->assertSame($o['count'], $total(['zone' => $o['value']]), "zone {$o['value']} after " . json_encode($start) . " {$label}");
                }
                foreach ($facets['states'] as $o) {
                    $this->assertSame($o['count'], $total(array_intersect_key($start, ['zone' => 1]) + ['state' => $o['value']]), "state {$o['label']} after " . json_encode($start) . " {$label}");
                }
                foreach ($facets['cities'] as $o) {
                    $this->assertSame($o['count'], $total(array_intersect_key($start, ['zone' => 1, 'state' => 1]) + ['city' => $o['value']]), "city {$o['label']} after " . json_encode($start) . " {$label}");
                }
            }
        }
    }

    public function test_a_host_with_only_some_of_the_columns_uses_what_it_has_and_one_with_none_ignores_the_place(): void
    {
        $this->world();
        $gj = $this->stateId('GJ');

        $this->dropPlaceColumns(['company']);   // the organisation's columns are there, the company's are not yet
        $this->assertSame(['School Eight', 'School One'], $this->names("state={$gj}"), 'only the CRM organisation\'s own place can be read: Two (whose place is its company\'s) is not Gujarat here');

        $this->dropPlaceColumns(['organization']);   // neither
        $answer = $this->getJson(self::P . "?per_page=50&state={$gj}&geo_facets=1", $this->user['h'])->assertOk();
        $this->assertCount(7, $answer->json('data'), 'nothing can be filtered, so nothing is: the same list');
        $this->assertFalse($answer->json('geo_facets.available'));
    }

    // ── create the CRM organisation ──────────────────────────────────────────

    public function test_the_organisation_made_from_an_identity_starts_where_its_company_is_else_its_gtm_account_and_never_somewhere_made_up(): void
    {
        $company = $this->identity('Surat Academy', null, $this->placeOf('company', 'GJ', 'Surat') + ['country_code' => 'IN']);
        $gtm = (int) DB::table('gtm_accounts')->insertGetId(['sub_institute_id' => self::T, 'name' => 'Pune Trust', 'stage' => 'target', 'created_at' => now(), 'updated_at' => now()] + $this->placeOf('gtm_account', 'MH', 'Pune'));
        $viaGtm = $this->identity('Pune Trust', null, ['country_code' => 'IN'], ['gtm_account_id' => $gtm]);
        $bare = $this->identity('Nowhere Ltd', null, ['country_code' => 'IN']);
        $make = fn (int $identity) => $this->postJson(self::P . "/{$identity}/create-crm-organisation", [], $this->user['h'])->assertStatus(201)->json('data.crm_organization_id');

        $fromCompany = $make($company);
        $fromGtm = $make($viaGtm);
        $fromNothing = $make($bare);

        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ')], array_values($this->idsOf('organization', $fromCompany)));
        $this->assertSame(['Surat', 'Gujarat'], [DB::table('crm_organizations')->where('id', $fromCompany)->value('billing_city'), DB::table('crm_organizations')->where('id', $fromCompany)->value('billing_state')]);
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH')], array_values($this->idsOf('organization', $fromGtm)), 'a company that says nothing: the GTM account\'s place');
        $this->assertSame([null, null], array_values($this->idsOf('organization', $fromNothing)), 'India-wide is not a place');
        $this->assertNull(DB::table('crm_organizations')->where('id', $fromNothing)->value('billing_city'));
    }

    // ── what the assistants are shown ────────────────────────────────────────

    public function test_ask_shows_the_place_of_a_lead_a_contact_and_an_opportunity_when_it_is_recorded(): void
    {
        $this->makeLead(self::T, ['last_name' => 'Askable', 'company' => 'Askable Co', 'city' => 'Ahmedabad', 'state' => 'Gujarat'] + $this->placeOf('lead', 'GJ', 'Ahmedabad'));
        $this->makeContact(self::T, ['last_name' => 'Askable', 'mailing_city' => 'Pune', 'mailing_state' => 'Maharashtra'] + $this->placeOf('contact', 'MH', 'Pune'));
        $this->makeOpportunity(self::T, ['name' => 'Askable deal'] + $this->placeOf('opportunity', 'GJ', 'Surat'));
        $this->makeOpportunity(self::T, ['name' => 'Askable bare deal']);
        AskRecords::forgetSchema();
        $caller = new AskCaller(self::T, $this->user['id'], (int) DB::table('tbluser')->where('id', $this->user['id'])->value('user_profile_id'));

        $lead = AskRecords::search($caller, 'lead', 'Askable', 5)['rows'][0]->data;
        $contact = AskRecords::search($caller, 'contact', 'Askable', 5)['rows'][0]->data;
        $deals = collect(AskRecords::search($caller, 'opportunity', 'Askable', 5)['rows'])->mapWithKeys(fn ($r) => [$r->label => $r->data]);

        $this->assertSame(['Ahmedabad', 'Gujarat'], [$lead['city'], $lead['state']]);
        $this->assertSame(['Pune', 'Maharashtra'], [$contact['city'], $contact['state']]);
        $this->assertSame('Surat, Gujarat', $deals['Askable deal']['place'], 'an opportunity has no words of its own: its ids are read back as the place');
        $this->assertNull($deals['Askable bare deal']['place'], 'nothing recorded, nothing said');
    }

    public function test_the_organisation_agent_is_shown_the_signal_companys_state_as_words(): void
    {
        $this->world();
        DB::table('g2g_companies')->where('name', 'School Two')->update(['location' => 'Adajan', 'state' => 'Gujarat']);

        $context = (new OrgAgentContextBuilder())->build(self::T, OrgAccount::query()->findOrFail($this->id['School Two']));

        $company = $context->facts[0]['data']['signals_company'];
        $this->assertSame(['Adajan', 'Gujarat'], [$company['location'], $company['state']]);
    }
}
