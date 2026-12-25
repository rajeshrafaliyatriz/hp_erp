<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Gtm\DealController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * Converting a GTM deal to a CRM opportunity records the opportunity's FIRST stage-history row at the stage and probability the opportunity was
 * actually created with: a won deal as "Closed Won" at 100, but a lost one as "Closed Lost" at 0 and an open one at its own stage and probability.
 * (The row used to say "Closed Won" at 100 for every deal.) The real controller method is called with a real token; in-memory sqlite only.
 */
class GtmDealConversionTest extends TestCase
{
    use BuildsGeoWorld;

    private const T = 1;
    private const T2 = 2;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
        });
        foreach ([
            '2026_10_10_100000_create_gtm_foundation_tables', '2026_10_10_400000_create_gtm_deals_tables', '2026_11_20_090100_create_crm_organizations_table', '2026_11_20_090400_create_crm_campaigns_table',
            '2026_11_24_080300_create_crm_opportunities_table', '2026_11_24_080600_create_crm_opportunity_stage_history_table',
            '2026_11_24_081100_add_crm_organization_id_to_gtm_accounts_table',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
    }

    private function token(int $tenant = self::T): string
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => 1]);

        return tbluserModel::find($id)->createToken('t')->plainTextToken;
    }

    private function deal(string $stage, int $tenant = self::T, ?string $amount = '5000.00'): int
    {
        $account = DB::table('gtm_accounts')->insertGetId(['sub_institute_id' => $tenant, 'name' => 'Acme ' . uniqid(), 'stage' => 'target', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('gtm_deals')->insertGetId(['sub_institute_id' => $tenant, 'account_id' => $account, 'name' => "Deal at {$stage}", 'stage' => $stage,
            'amount' => $amount, 'currency' => 'INR', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function convert(int $dealId, ?string $token = null): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/api/gtm/deals/' . $dealId . '/convert-to-crm', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . ($token ?? $this->token()));

        return app(DealController::class)->convertToCrm($request, $dealId);
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> deal stage => [CRM stage, ..., probability] */
    public static function stages(): array
    {
        return [
            'won' => ['won', 'Closed Won', 100],
            'lost' => ['lost', 'Closed Lost', 0],
            'negotiation' => ['negotiation', 'Negotiation/Review', 80],
            'proposal' => ['proposal', 'Proposal/Price Quote', 60],
            'qualification' => ['qualification', 'Qualification', 40],
            'discovery (anything else)' => ['discovery', 'Needs Analysis', 20],
        ];
    }

    /** @dataProvider stages */
    public function test_the_first_history_row_records_the_stage_and_probability_the_opportunity_was_created_with(string $dealStage, string $crmStage, int $probability): void
    {
        $response = $this->convert($this->deal($dealStage));

        $this->assertSame(201, $response->getStatusCode());
        $opportunityId = (int) $response->getData(true)['data']['crm_opportunity_id'];
        $opportunity = DB::table('crm_opportunities')->find($opportunityId);
        $this->assertSame([$crmStage, $probability], [$opportunity->sales_stage, (int) $opportunity->probability], 'the opportunity itself');

        $history = DB::table('crm_opportunity_stage_history')->where('opportunity_id', $opportunityId)->get();
        $this->assertCount(1, $history);
        $this->assertNull($history[0]->from_stage, 'it is the first entry');
        $this->assertSame($crmStage, $history[0]->to_stage, 'the history says the stage the opportunity really has');
        $this->assertSame($probability, (int) $history[0]->probability, 'and its real probability');
        $this->assertSame($opportunity->sales_stage, $history[0]->to_stage);
        $this->assertEquals($opportunity->amount, $history[0]->amount);
    }

    public function test_the_accounts_people_go_with_the_deal_and_are_not_made_twice(): void
    {
        foreach (['2026_11_20_090200_create_crm_contacts_table', '2026_11_24_080400_create_crm_opportunity_contacts_table'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        $deal = $this->deal('proposal');
        $account = (int) DB::table('gtm_deals')->where('id', $deal)->value('account_id');
        $person = fn (string $name, string $status) => DB::table('gtm_contacts')->insertGetId(['sub_institute_id' => self::T, 'account_id' => $account, 'full_name' => $name,
            'email' => strtolower(strtok($name, ' ')) . '@acme.example', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $person('Asha Rao', 'active');
        $person('Ravi Shah', 'do_not_contact');

        $opportunityId = (int) $this->convert($deal)->getData(true)['data']['crm_opportunity_id'];

        $linked = DB::table('crm_opportunity_contacts as oc')->join('crm_contacts as c', 'c.id', '=', 'oc.contact_id')->where('oc.opportunity_id', $opportunityId)->orderBy('oc.id')->get(['c.last_name', 'c.email_opt_out']);
        $this->assertSame([['Rao', 0], ['Shah', 1]], $linked->map(fn ($r) => [$r->last_name, (int) $r->email_opt_out])->all());

        $second = DB::table('gtm_deals')->insertGetId(['sub_institute_id' => self::T, 'account_id' => $account, 'name' => 'Second', 'stage' => 'proposal', 'created_at' => now(), 'updated_at' => now()]);
        $this->convert($second);
        $this->assertSame(2, DB::table('crm_contacts')->count());
    }

    public function test_the_accounts_place_goes_onto_the_organisation_and_opportunity_and_an_organisation_with_a_place_is_left_alone(): void
    {
        $this->buildGeoWorld();
        foreach (['gtm_account', 'organization', 'opportunity'] as $entity) {
            \App\Domain\Geo\GeoColumnsMigration::up($entity);
        }
        \App\Domain\Geo\GeoWriter::flush();
        $gj = $this->stateId('GJ');
        $ahmedabad = $this->cityId('Ahmedabad', 'GJ');

        // 1. a new organisation and the opportunity take the place of the account
        $deal = $this->deal('proposal');
        $accountId = (int) DB::table('gtm_deals')->where('id', $deal)->value('account_id');
        DB::table('gtm_accounts')->where('id', $accountId)->update(['state_id' => $gj, 'city_id' => $ahmedabad, 'country_code' => 'IN', 'geo_source' => 'text']);
        $data = $this->convert($deal)->getData(true)['data'];
        $org = DB::table('crm_organizations')->find((int) $data['crm_organization_id']);
        $opp = DB::table('crm_opportunities')->find((int) $data['crm_opportunity_id']);
        $this->assertSame([$gj, $ahmedabad], [(int) $org->billing_state_id, (int) $org->billing_city_id]);
        $this->assertSame([$gj, $ahmedabad], [(int) $opp->state_id, (int) $opp->city_id]);
        $this->assertSame('Gujarat', $org->billing_state, 'the words follow the ids');

        // 2. an existing organisation that already records a place is never overwritten (the account says Gujarat, the organisation says Maharashtra)
        $deal2 = $this->deal('won');
        $account2 = (int) DB::table('gtm_deals')->where('id', $deal2)->value('account_id');
        $name2 = (string) DB::table('gtm_accounts')->where('id', $account2)->value('name');
        DB::table('gtm_accounts')->where('id', $account2)->update(['state_id' => $gj, 'city_id' => $ahmedabad, 'geo_source' => 'text']);
        $existing = DB::table('crm_organizations')->insertGetId(['sub_institute_id' => self::T, 'name' => $name2, 'account_no' => 'ORG-X', 'billing_state' => 'Maharashtra',
            'billing_state_id' => $this->stateId('MH'), 'billing_city_id' => $this->cityId('Pune', 'MH'), 'geo_source' => 'selected', 'created_at' => now(), 'updated_at' => now()]);
        $this->convert($deal2);
        $kept = DB::table('crm_organizations')->find($existing);
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH')], [(int) $kept->billing_state_id, (int) $kept->billing_city_id], 'the organisation keeps its own place');
        $this->assertSame('Maharashtra', $kept->billing_state);
    }

    public function test_converting_twice_creates_one_opportunity_and_one_history_row(): void
    {
        $deal = $this->deal('proposal');
        $token = $this->token();
        $first = $this->convert($deal, $token);
        $second = $this->convert($deal, $token);

        $this->assertSame([201, 200], [$first->getStatusCode(), $second->getStatusCode()]);
        $this->assertFalse($second->getData(true)['data']['created']);
        $this->assertSame(1, DB::table('crm_opportunities')->where('converted_from_gtm_deal_id', $deal)->count());
        $this->assertSame(1, DB::table('crm_opportunity_stage_history')->count());
    }

    public function test_another_organisations_deal_is_not_found_and_nothing_is_created(): void
    {
        $theirs = $this->deal('won', self::T2);
        $response = $this->convert($theirs, $this->token(self::T));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(0, DB::table('crm_opportunities')->count());
        $this->assertSame(0, DB::table('crm_opportunity_stage_history')->count());
    }

    public function test_the_controller_file_has_no_leftover_of_the_old_insert(): void
    {
        $src = file_get_contents(base_path('app/Http/Controllers/Api/Gtm/DealController.php'));

        $this->assertStringNotContainsString('on win."', $src, 'the old description line is gone');
        $this->assertSame(1, substr_count($src, "'converted_from_gtm_deal_id' => \$deal->id,"), 'one insert, not two');
        $this->assertStringNotContainsString("'to_stage' => 'Closed Won'", $src, 'the history stage is not hard-coded');
    }
}
