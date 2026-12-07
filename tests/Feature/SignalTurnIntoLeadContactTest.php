<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * "Turn into lead" on a signal uses the person found for the signal's company (their real name, title, email, phone), and falls back to the company-based lead when there is
 * nobody, the person was removed, or the person is another organisation's. One lead per signal however often it is pressed. Outreach: a second person of the same company
 * does not get the first person's lead handed back.
 */
class SignalTurnIntoLeadContactTest extends TestCase
{
    use BuildsFactsWorld;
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
    }

    private function person(int $companyId, array $over = [], int $tenant = self::T): int
    {
        return (int) DB::table('g2g_signal_contacts')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'company_id' => $companyId, 'full_name' => 'Meera Patel', 'designation' => 'Principal', 'email' => 'meera@riverdale-school.org', 'phone' => '+919876543210',
            'verification_status' => 'unverified', 'source' => 'found', 'consent_status' => 'unknown', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function promote(int $signalId, array $body = [])
    {
        return $this->postJson("/api/signals/opportunities/{$signalId}/promote-to-crm", $body, $this->admin['h']);
    }

    private function lead(int $id): object
    {
        return DB::table('crm_leads')->where('id', $id)->first();
    }

    public function test_the_lead_uses_the_found_contacts_real_details(): void
    {
        $signal = $this->makeSignal(self::T, ['likely_stakeholder' => 'Head of IT'], ['name' => 'Riverdale School']);
        $pid = $this->person($signal->company_id);

        $res = $this->promote($signal->id)->assertCreated();
        $lead = $this->lead((int) $res->json('data.lead_id'));

        $this->assertTrue($res->json('data.created'));
        $this->assertSame(['Meera', 'Patel', 'Principal', 'meera@riverdale-school.org', '+919876543210', 'Riverdale School'], [$lead->first_name, $lead->last_name, $lead->designation, $lead->email, $lead->phone, $lead->company]);
        $this->assertSame(self::T, (int) $lead->sub_institute_id);
        $this->assertSame((int) $lead->id, (int) DB::table('g2g_signal_contacts')->where('id', $pid)->value('lead_id'), 'Outreach sees which lead the person became');
    }

    public function test_the_primary_person_is_preferred_and_a_chosen_contact_id_wins(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $this->person($signal->company_id, ['full_name' => 'Rich Person']);
        $this->person($signal->company_id, ['full_name' => 'Primary Person', 'email' => null, 'phone' => null, 'designation' => null, 'is_primary' => 1]);

        $id = (int) $this->promote($signal->id)->assertCreated()->json('data.lead_id');
        $this->assertSame(['Primary', 'Person'], [$this->lead($id)->first_name, $this->lead($id)->last_name]);

        $chosen = $this->makeSignal(self::T, [], ['name' => 'Chosen School']);
        $c1 = $this->person($chosen->company_id, ['full_name' => 'Aaa Bbb', 'is_primary' => 1]);
        $c2 = $this->person($chosen->company_id, ['full_name' => 'Ccc Ddd', 'email' => 'c@chosen.org']);
        $lead = $this->lead((int) $this->promote($chosen->id, ['contact_id' => $c2])->assertCreated()->json('data.lead_id'));
        $this->assertSame('Ccc', $lead->first_name);
        $this->assertNotNull(DB::table('g2g_signal_contacts')->where('id', $c2)->value('lead_id'));
        $this->assertNull(DB::table('g2g_signal_contacts')->where('id', $c1)->value('lead_id'));
    }

    public function test_with_no_contact_the_lead_is_company_based_as_before(): void
    {
        $signal = $this->makeSignal(self::T, ['likely_stakeholder' => 'Head of IT'], ['name' => 'Riverdale School']);

        $lead = $this->lead((int) $this->promote($signal->id)->assertCreated()->json('data.lead_id'));

        $this->assertSame(['Riverdale School', 'Riverdale School', 'Head of IT'], [$lead->last_name, $lead->company, $lead->designation]);
        $this->assertNull($lead->email);
    }

    public function test_a_removed_contact_is_not_used(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $this->person($signal->company_id, ['deleted_at' => now()]);

        $lead = $this->lead((int) $this->promote($signal->id)->assertCreated()->json('data.lead_id'));

        $this->assertSame('Riverdale School', $lead->last_name);
        $this->assertNull($lead->email);
    }

    public function test_a_chosen_contact_that_is_gone_or_not_this_companys_falls_back_to_the_company_lead(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $gone = $this->person($signal->company_id, ['deleted_at' => now()]);

        $this->assertSame('Riverdale School', $this->lead((int) $this->promote($signal->id, ['contact_id' => $gone])->assertCreated()->json('data.lead_id'))->last_name);

        $b = $this->makeSignal(self::T, [], ['name' => 'Beta School']);
        $stranger = $this->person($signal->company_id);
        $this->assertSame('Beta School', $this->lead((int) $this->promote($b->id, ['contact_id' => $stranger])->assertCreated()->json('data.lead_id'))->last_name);
    }

    public function test_another_organisations_contact_is_never_used(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $theirs = $this->person($signal->company_id, ['full_name' => 'Spy Person', 'email' => 'spy@x.org'], self::T2);

        $res = $this->promote($signal->id, ['contact_id' => $theirs])->assertCreated();
        $lead = $this->lead((int) $res->json('data.lead_id'));

        $this->assertSame('Riverdale School', $lead->last_name);
        $this->assertNull($lead->email);
        $this->assertNull(DB::table('g2g_signal_contacts')->where('id', $theirs)->value('lead_id'));
    }

    public function test_pressing_it_again_makes_no_second_lead_and_keeps_the_response_shape(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $this->person($signal->company_id);

        $first = $this->promote($signal->id)->assertCreated();
        $second = $this->promote($signal->id)->assertOk();

        $this->assertSame($first->json('data.lead_id'), $second->json('data.lead_id'));
        $this->assertTrue($first->json('data.created'));
        $this->assertFalse($second->json('data.created'));
        $this->assertSame(1, DB::table('crm_leads')->count());
    }

    public function test_a_person_who_opted_out_is_not_picked_automatically(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $this->person($signal->company_id, ['consent_status' => 'opted_out']);

        $this->assertSame('Riverdale School', $this->lead((int) $this->promote($signal->id)->assertCreated()->json('data.lead_id'))->last_name);
    }

    public function test_outreach_second_person_does_not_get_the_first_persons_lead(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $a = $this->person($signal->company_id, ['full_name' => 'Anita Rao', 'email' => 'anita@riverdale.org']);
        $b = $this->person($signal->company_id, ['full_name' => 'Bhavin Shah', 'email' => 'bhavin@riverdale.org', 'phone' => null]);

        $leadA = (int) $this->promote($signal->id, ['contact_id' => $a])->assertCreated()->json('data.lead_id');
        $res = $this->postJson("/api/signals/outreach/companies/{$signal->company_id}/convert-to-lead", ["person_id" => $b], $this->admin['h']);
        $leadB = (int) $res->json('data.lead_id');

        $this->assertNotSame($leadA, $leadB);
        $this->assertTrue($res->json('data.created'));
        $this->assertSame('Shah', $this->lead($leadB)->last_name);
        $this->assertNull($this->lead($leadB)->source_company_opportunity_id, 'the signal keeps its own single lead');
        $this->assertSame($leadA, (int) DB::table('crm_leads')->where('source_company_opportunity_id', $signal->id)->value('id'));
        $this->assertSame($leadB, (int) DB::table('g2g_signal_contacts')->where('id', $b)->value('lead_id'));
        $this->assertSame($leadA, (int) DB::table('g2g_signal_contacts')->where('id', $a)->value('lead_id'));

        $again = $this->postJson("/api/signals/outreach/companies/{$signal->company_id}/convert-to-lead", ["person_id" => $b], $this->admin['h']);
        $this->assertSame($leadB, (int) $again->json('data.lead_id'));
        $this->assertSame(2, DB::table('crm_leads')->count());
    }
}
