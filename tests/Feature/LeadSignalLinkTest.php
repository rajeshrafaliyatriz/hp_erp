<?php

namespace Tests\Feature;

use App\Domain\Crm\Leads\LeadConverter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * Lead -> Opportunity -> Signal: the link is not lost on the way (chain effort, W2).
 *
 *   - Convert Lead carries the signal the lead came from onto the opportunity it makes (`crm_opportunities.source_company_opportunity_id`), ONLY while no live opportunity of the organisation
 *     carries that signal yet: one opportunity per signal.
 *   - A signal's own "Convert to opportunity" answers the opportunity of its already converted lead (`created: false`) instead of making a second one, even when that opportunity never carried
 *     the signal id (a conversion made before leads carried it).
 *   - The signal list shows that opportunity too (so the card hides "Convert to opportunity").
 *   - The opportunity's own page says where it came from: its lead and its signal (found by a reverse lookup on `crm_leads.converted_opportunity_id`), and its list rows say only the signal's id.
 *
 * Which KIND of check this is: a feature test on in-memory sqlite, every table from the real migration files (the world of SignalOpportunityConversionTest), real users with real rights.
 */
class LeadSignalLinkTest extends TestCase
{
    use BuildsFactsWorld;
    use BuildsLeadsWorld;
    use BuildsPipelineWorld;

    /** @var array{id: int, h: array<string, string>} the Signals tier with Opportunities add/view and Organizations add/view */
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPipelineWorld();
        (require base_path('database/migrations/2026_12_27_090100_add_source_signal_to_crm_opportunities.php'))->up();
        (require base_path('database/migrations/2026_12_26_100000_add_primary_and_role_to_crm_contacts.php'))->up();

        // the Signals tier (an administrator profile) with Opportunities view and add: what the signal's own "Convert to opportunity" and the deal's page ask for
        $user = $this->adminWithLeads(self::T, []);
        $profile = (int) DB::table('tbluser')->where('id', $user['id'])->value('user_profile_id');
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => self::T, 'menu_id' => 470, 'profile_id' => $profile, 'can_view' => 1, 'can_add' => 1]);
        $this->admin = $user;
    }

    // ---- helpers ----

    private function signal(array $over = [], array $company = []): \App\Domain\Signals\Opportunities\CompanyOpportunity
    {
        return $this->makeSignal(self::T, $over + ['title' => 'Opens a new campus'], $company + ['name' => 'Greenfield School', 'normalized_name' => 'greenfield' . uniqid(), 'website' => 'https://greenfield.example', 'industry' => 'Education']);
    }

    /** A lead made from a signal (the signal's id on it), as a person converts it. */
    private function leadOf(\App\Domain\Signals\Opportunities\CompanyOpportunity $signal, array $over = []): object
    {
        $id = $this->makePersonLead(self::T, $over + ['source_company_opportunity_id' => $signal->id]);

        return DB::table('crm_leads')->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    private function convertLead(object $lead): array
    {
        return LeadConverter::convert($lead, self::T, $this->admin['id'], $this->admin['id'], false, true, null, true);
    }

    private function convertSignal(int $signalId)
    {
        return $this->postJson("/api/signals/opportunities/{$signalId}/convert-to-opportunity", ['createOrganization' => false], $this->admin['h']);
    }

    private function carrying(int $signalId, int $tenant = self::T): int
    {
        return DB::table('crm_opportunities')->where('sub_institute_id', $tenant)->where('source_company_opportunity_id', $signalId)->whereNull('deleted_at')->count();
    }

    /** An opportunity as an older conversion left it: made from a lead, with NO signal id on it. */
    private function oldConversion(object $lead, array $over = []): int
    {
        $opp = $this->makeOpportunity(self::T, $over + ['name' => 'Greenfield School - Opportunity']);
        DB::table('crm_leads')->where('id', $lead->id)->update(['converted' => 1, 'converted_opportunity_id' => $opp]);

        return $opp;
    }

    // ---- Convert Lead carries the signal ----

    public function test_converting_a_lead_made_from_a_signal_carries_the_signal_onto_the_opportunity(): void
    {
        $signal = $this->signal();
        $lead = $this->leadOf($signal);

        $out = $this->convertLead($lead);

        $opp = DB::table('crm_opportunities')->where('id', $out['opportunity_id'])->first();
        $this->assertSame((int) $signal->id, (int) $opp->source_company_opportunity_id, 'the deal knows its signal');
        $this->assertSame((int) $out['opportunity_id'], (int) DB::table('crm_leads')->where('id', $lead->id)->value('converted_opportunity_id'));
    }

    public function test_a_lead_that_came_from_no_signal_makes_an_opportunity_with_no_signal(): void
    {
        $id = $this->makePersonLead(self::T);

        $out = $this->convertLead(DB::table('crm_leads')->where('id', $id)->first());

        $this->assertNull(DB::table('crm_opportunities')->where('id', $out['opportunity_id'])->value('source_company_opportunity_id'));
    }

    public function test_a_signal_that_already_has_a_live_opportunity_is_not_carried_a_second_time_but_the_conversion_still_makes_its_deal(): void
    {
        $signal = $this->signal();
        $first = (int) $this->convertSignal($signal->id)->assertCreated()->json('data.opportunity_id');
        $lead = $this->leadOf($signal);

        $out = $this->convertLead($lead);

        $second = (int) $out['opportunity_id'];
        $this->assertNotSame($first, $second, 'the lead still gets its own opportunity');
        $this->assertNull(DB::table('crm_opportunities')->where('id', $second)->value('source_company_opportunity_id'), 'but it does not carry the signal again');
        $this->assertSame(1, $this->carrying($signal->id), 'one opportunity per signal');
    }

    public function test_a_deleted_opportunity_does_not_hold_the_signal(): void
    {
        $signal = $this->signal();
        $first = (int) $this->convertSignal($signal->id)->assertCreated()->json('data.opportunity_id');
        DB::table('crm_opportunities')->where('id', $first)->update(['deleted_at' => now()]);

        $out = $this->convertLead($this->leadOf($signal));

        $this->assertSame((int) $signal->id, (int) DB::table('crm_opportunities')->where('id', $out['opportunity_id'])->value('source_company_opportunity_id'));
        $this->assertSame(1, $this->carrying($signal->id));
    }

    public function test_an_opportunity_of_another_organisation_does_not_hold_the_signal(): void
    {
        $signal = $this->signal();
        $this->makeOpportunity(self::T2, ['name' => 'Elsewhere', 'source_company_opportunity_id' => $signal->id]);

        $out = $this->convertLead($this->leadOf($signal));

        $this->assertSame((int) $signal->id, (int) DB::table('crm_opportunities')->where('id', $out['opportunity_id'])->value('source_company_opportunity_id'));
    }

    public function test_the_workflow_door_converts_with_the_same_carry(): void
    {
        $signal = $this->signal();
        $lead = $this->leadOf($signal, ['lead_status' => 'Qualified', 'email' => 'rahul@greenfield.example', 'assigned_to' => $this->admin['id']]);
        $actions = new \App\Domain\Gtm\Workflows\WorkflowActions();

        $result = $actions->run('convert_lead', ['create_opportunity' => true], ['values' => [], 'ids' => ['lead' => $lead->id]],
            (object) ['id' => 1, 'sub_institute_id' => self::T], (object) ['id' => 1, 'created_by' => $this->admin['id']]);

        $this->assertSame((int) $signal->id, (int) DB::table('crm_opportunities')->where('id', $result['opportunity_id'])->value('source_company_opportunity_id'));
    }

    // ---- a signal whose lead was converted ----

    public function test_a_signals_own_conversion_after_its_lead_answers_the_leads_opportunity_and_makes_nothing(): void
    {
        $signal = $this->signal();
        $out = $this->convertLead($this->leadOf($signal));
        $before = [DB::table('crm_opportunities')->count(), DB::table('crm_organizations')->count(), DB::table('g2g_signal_reviews')->count()];

        $res = $this->convertSignal($signal->id)->assertOk();

        $this->assertSame([(int) $out['opportunity_id'], false], [$res->json('data.opportunity_id'), $res->json('data.created')]);
        $this->assertSame($before, [DB::table('crm_opportunities')->count(), DB::table('crm_organizations')->count(), DB::table('g2g_signal_reviews')->count()]);
    }

    public function test_an_older_conversion_whose_deal_never_carried_the_signal_is_found_through_the_lead(): void
    {
        $signal = $this->signal();
        $old = $this->oldConversion($this->leadOf($signal));

        $res = $this->convertSignal($signal->id)->assertOk();

        $this->assertSame([$old, false], [$res->json('data.opportunity_id'), $res->json('data.created')]);
        $this->assertSame(1, DB::table('crm_opportunities')->count(), 'no second opportunity');
        $this->assertSame(0, $this->carrying($signal->id), 'and nothing is written onto the old one: this only reads');
    }

    public function test_a_deleted_lead_a_deleted_deal_and_another_organisations_lead_do_not_count(): void
    {
        // a deleted lead
        $a = $this->signal();
        $lead = $this->leadOf($a);
        $this->oldConversion($lead);
        DB::table('crm_leads')->where('id', $lead->id)->update(['deleted_at' => now()]);
        $this->convertSignal($a->id)->assertCreated();

        // a deleted deal
        $b = $this->signal();
        $this->oldConversion($this->leadOf($b), ['deleted_at' => now()]);
        $this->convertSignal($b->id)->assertCreated();

        // a lead of another organisation that names this signal id, converted into another organisation's deal
        $c = $this->signal();
        $other = $this->makePersonLead(self::T2, ['source_company_opportunity_id' => $c->id]);
        $foreignDeal = $this->makeOpportunity(self::T2, ['name' => 'Elsewhere']);
        DB::table('crm_leads')->where('id', $other)->update(['converted' => 1, 'converted_opportunity_id' => $foreignDeal]);
        $res = $this->convertSignal($c->id)->assertCreated();
        $this->assertNotSame($foreignDeal, $res->json('data.opportunity_id'));

        // each of the two organisation checks stands on its own (rows that point across organisations cannot be made through the screens, but a bad import or a hand edit could):
        // another organisation's lead whose deal is THIS organisation's...
        $d = $this->signal();
        $strayLead = $this->makePersonLead(self::T2, ['source_company_opportunity_id' => $d->id]);
        $ourDeal = $this->makeOpportunity(self::T, ['name' => 'Ours']);
        DB::table('crm_leads')->where('id', $strayLead)->update(['converted' => 1, 'converted_opportunity_id' => $ourDeal]);
        $made = $this->convertSignal($d->id)->assertCreated();
        $this->assertNotSame($ourDeal, $made->json('data.opportunity_id'), 'another organisation\'s lead is not this signal\'s lead');

        // ...and this organisation's lead whose deal is ANOTHER organisation's
        $e = $this->signal();
        $ourLead = $this->leadOf($e);
        $theirDeal = $this->makeOpportunity(self::T2, ['name' => 'Theirs']);
        DB::table('crm_leads')->where('id', $ourLead->id)->update(['converted' => 1, 'converted_opportunity_id' => $theirDeal]);
        $madeToo = $this->convertSignal($e->id)->assertCreated();
        $this->assertNotSame($theirDeal, $madeToo->json('data.opportunity_id'), 'another organisation\'s deal is never answered');
    }

    // ---- what the signal list says ----

    public function test_the_signal_list_shows_the_opportunity_of_a_converted_lead_and_the_signals_own_link_wins(): void
    {
        $viaLead = $this->signal();
        $old = $this->oldConversion($this->leadOf($viaLead), ['name' => 'Old deal']);
        $both = $this->signal();
        $own = (int) $this->convertSignal($both->id)->assertCreated()->json('data.opportunity_id');
        $this->oldConversion($this->leadOf($both), ['name' => 'Older deal']);
        $deletedLead = $this->signal();
        $gone = $this->leadOf($deletedLead);
        $this->oldConversion($gone);
        DB::table('crm_leads')->where('id', $gone->id)->update(['deleted_at' => now()]);
        $plain = $this->signal();
        // another organisation's lead that names this organisation's signal (and a deal of this organisation): not this signal's lead
        $strayed = $this->signal();
        $stray = $this->makePersonLead(self::T2, ['source_company_opportunity_id' => $strayed->id]);
        DB::table('crm_leads')->where('id', $stray)->update(['converted' => 1, 'converted_opportunity_id' => $this->makeOpportunity(self::T, ['name' => 'Ours'])]);

        $items = collect($this->getJson('/api/signals/opportunities?product=all&per_page=50', $this->admin['h'])->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(['id' => $old, 'name' => 'Old deal'], $items[$viaLead->id]['converted_opportunity'], 'found through the lead');
        $this->assertSame($own, $items[$both->id]['converted_opportunity']['id'], 'the deal that carries the signal wins');
        $this->assertNull($items[$deletedLead->id]['converted_opportunity'], 'a deleted lead no longer counts');
        $this->assertNull($items[$plain->id]['converted_opportunity']);
        $this->assertNull($items[$strayed->id]['converted_opportunity'], 'another organisation\'s lead does not count');
    }

    // ---- the opportunity's own page ----

    public function test_the_deals_own_page_says_its_lead_and_its_signal_and_its_list_row_only_the_signal(): void
    {
        $signal = $this->signal(['title' => 'Opens a new campus']);
        $lead = $this->leadOf($signal, ['lead_no' => 'L-1001']);
        $out = $this->convertLead($lead);
        $id = (int) $out['opportunity_id'];

        $show = $this->getJson("/api/crm/opportunities/{$id}", $this->admin['h'])->assertOk()->json('data');
        $this->assertSame([(string) $signal->id, 'Opens a new campus', ['id' => (string) $lead->id, 'leadNo' => 'L-1001']], [$show['sourceSignalId'], $show['sourceSignalTitle'], $show['sourceLead']]);

        $row = collect($this->getJson('/api/crm/opportunities?per_page=50', $this->admin['h'])->assertOk()->json('data.items'))->firstWhere('id', (string) $id);
        $this->assertSame((string) $signal->id, $row['sourceSignalId']);
        $this->assertArrayNotHasKey('sourceLead', $row, 'the list does not pay for the lookup');
        $this->assertArrayNotHasKey('sourceSignalTitle', $row);
    }

    public function test_an_older_deal_gets_its_signal_through_its_lead_and_a_deal_with_no_source_says_nothing(): void
    {
        $signal = $this->signal(['title' => 'Hiring a principal']);
        $lead = $this->leadOf($signal, ['lead_no' => 'L-2002']);
        $old = $this->oldConversion($lead);
        $bare = $this->makeOpportunity(self::T, ['name' => 'Walk-in']);

        $show = $this->getJson("/api/crm/opportunities/{$old}", $this->admin['h'])->assertOk()->json('data');
        $this->assertSame([(string) $signal->id, 'Hiring a principal', ['id' => (string) $lead->id, 'leadNo' => 'L-2002']], [$show['sourceSignalId'], $show['sourceSignalTitle'], $show['sourceLead']]);

        $none = $this->getJson("/api/crm/opportunities/{$bare}", $this->admin['h'])->assertOk()->json('data');
        $this->assertSame([null, null, null], [$none['sourceSignalId'], $none['sourceSignalTitle'], $none['sourceLead']]);
    }

    public function test_the_deals_page_never_shows_a_lead_or_a_signal_of_another_organisation_or_a_deleted_lead(): void
    {
        $signal = $this->signal();
        $foreignSignal = $this->makeSignal(self::T2, ['title' => 'Not yours']);
        $deal = $this->makeOpportunity(self::T, ['name' => 'Deal', 'source_company_opportunity_id' => $foreignSignal->id]);
        $lead = $this->leadOf($signal);
        DB::table('crm_leads')->where('id', $lead->id)->update(['converted' => 1, 'converted_opportunity_id' => $deal, 'deleted_at' => now()]);
        $foreignLead = $this->makePersonLead(self::T2);
        DB::table('crm_leads')->where('id', $foreignLead)->update(['converted' => 1, 'converted_opportunity_id' => $deal]);

        $show = $this->getJson("/api/crm/opportunities/{$deal}", $this->admin['h'])->assertOk()->json('data');

        $this->assertNull($show['sourceLead'], 'a deleted lead and another organisation\'s lead are not its lead');
        $this->assertNull($show['sourceSignalTitle'], 'the title of another organisation\'s signal is never read');
        $this->assertNull($show['sourceSignalId']);
    }

    public function test_the_signal_the_deal_carries_wins_over_the_one_its_lead_came_from(): void
    {
        $own = $this->signal(['title' => 'The deal\'s own signal']);
        $other = $this->signal(['title' => 'The lead\'s signal']);
        $lead = $this->leadOf($other);
        $deal = $this->oldConversion($lead, ['source_company_opportunity_id' => $own->id]);

        $show = $this->getJson("/api/crm/opportunities/{$deal}", $this->admin['h'])->assertOk()->json('data');

        $this->assertSame([(string) $own->id, 'The deal\'s own signal', (string) $lead->id], [$show['sourceSignalId'], $show['sourceSignalTitle'], $show['sourceLead']['id']]);
    }

    public function test_the_signal_list_still_draws_when_the_lead_lookup_cannot_be_answered(): void
    {
        $signal = $this->signal();
        $own = (int) $this->convertSignal($signal->id)->assertCreated()->json('data.opportunity_id');
        Schema::drop('crm_leads');

        $items = collect($this->getJson('/api/signals/opportunities?product=all&per_page=50', $this->admin['h'])->assertOk()->json('data'))->keyBy('id');

        $this->assertSame($own, $items[$signal->id]['converted_opportunity']['id'], 'what the deal itself says is still shown');
    }

    public function test_the_signals_row_is_locked_before_the_check_in_the_code(): void
    {
        // The in-memory database cannot hold a row lock, so the order of the code is pinned: lock the signal's row, ask whether a live deal carries it, only then say "carry it".
        $code = '';
        foreach (token_get_all((string) file_get_contents(base_path('app/Domain/Crm/Leads/LeadConverter.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $from = strpos($code, 'function signalToCarry(');
        $this->assertNotFalse($from);
        $body = substr($code, (int) $from, 900);

        $lock = strpos($body, 'lockForUpdate()');
        $check = strpos($body, "->where('source_company_opportunity_id', \$signalId)");
        $this->assertNotFalse($lock, 'the signal row is locked');
        $this->assertNotFalse($check);
        $this->assertTrue($lock < $check, 'lock first, then the check');
    }

    public function test_a_host_that_cannot_answer_the_lookup_still_draws_the_deal(): void
    {
        $signal = $this->signal();
        $out = $this->convertLead($this->leadOf($signal));
        Schema::drop('crm_leads');

        $show = $this->getJson("/api/crm/opportunities/{$out['opportunity_id']}", $this->admin['h'])->assertOk()->json('data');

        $this->assertSame((string) $out['opportunity_id'], $show['id']);
        $this->assertNull($show['sourceLead']);
    }
}
