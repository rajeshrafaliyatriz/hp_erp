<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * "Contacted" records a real activity: a line in the signal's decision history (who, when, which signal, which person and how when they are given), the signal's status, and the
 * event, in ONE transaction. A repeat of the same contact inside the repeat window is one contact. A refused request writes nothing.
 */
class SignalContactedActivityTest extends TestCase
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

    private function contacted(int $signalId, array $body = [], ?array $as = null)
    {
        return $this->postJson("/api/signals/opportunities/{$signalId}/decisions", ['decision' => 'follow_up'] + $body, ($as ?? $this->admin)['h']);
    }

    private function history(int $signalId): array
    {
        return DB::table('g2g_signal_reviews')->where('opportunity_id', $signalId)->orderBy('id')->get()->all();
    }

    private function events(int $signalId): int
    {
        return DB::table('g2g_event')->where('type', 'signals.opportunity.contacted')->where('entity_id', $signalId)->count();
    }

    public function test_the_plain_button_still_works_and_records_who_and_when(): void
    {
        $signal = $this->makeSignal();

        $res = $this->contacted($signal->id)->assertOk();

        $this->assertSame('Follow-up', $res->json('data.review_status'));
        $rows = $this->history($signal->id);
        $this->assertCount(1, $rows);
        $this->assertSame(['follow_up', 'New', 'Follow-up', $this->admin['id']], [$rows[0]->decision, $rows[0]->from_status, $rows[0]->to_status, (int) $rows[0]->decided_by]);
        $this->assertNotNull($rows[0]->decided_at);
        $this->assertSame(1, $this->events($signal->id));
        $this->assertSame($this->admin['id'], (int) DB::table('g2g_company_opportunities')->where('id', $signal->id)->value('reviewed_by'));
    }

    public function test_it_records_the_person_contacted_and_the_channel_against_the_signal(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $pid = $this->person($signal->company_id);

        $res = $this->contacted($signal->id, ['contact_id' => $pid, 'channel' => 'call', 'note' => 'Asked for a demo.'])->assertOk();

        $this->assertSame('Contacted Meera Patel (Principal) by phone call. Asked for a demo.', $res->json('review.note'));
        $this->assertSame($this->admin['id'], $res->json('review.decided_by'));
        $this->assertSame('Asked for a demo.', $res->json('data.review_notes'), "the signal's own note stays the person's words");
        $payload = (string) DB::table('g2g_event')->where('type', 'signals.opportunity.contacted')->where('entity_id', $signal->id)->value('payload');
        $this->assertStringContainsString('"contact_id":' . $pid, $payload);
        $this->assertStringContainsString('"channel":"call"', $payload);
    }

    public function test_a_second_person_is_a_second_contact_but_the_same_request_twice_is_one(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $a = $this->person($signal->company_id);
        $b = $this->person($signal->company_id, ['full_name' => 'Kiran Desai', 'email' => 'k@riverdale-school.org']);

        $first = $this->contacted($signal->id, ['contact_id' => $a, 'channel' => 'email'])->assertOk();
        $again = $this->contacted($signal->id, ['contact_id' => $a, 'channel' => 'email'])->assertOk();
        $this->assertSame($first->json('review.id'), $again->json('review.id'));
        $this->assertCount(1, $this->history($signal->id));
        $this->assertSame(1, $this->events($signal->id));

        $this->contacted($signal->id, ['contact_id' => $b, 'channel' => 'email'])->assertOk();
        $this->assertCount(2, $this->history($signal->id), 'a different person is a different contact');
        $this->assertSame(2, $this->events($signal->id));
    }

    public function test_a_repeat_after_the_window_is_a_new_contact(): void
    {
        $signal = $this->makeSignal();
        $this->contacted($signal->id, ['channel' => 'call'])->assertOk();
        DB::table('g2g_signal_reviews')->update(['decided_at' => now()->subMinutes(5)->format('Y-m-d H:i:s')]);

        $this->contacted($signal->id, ['channel' => 'call'])->assertOk();

        $this->assertCount(2, $this->history($signal->id));
    }

    public function test_a_different_user_repeating_it_is_recorded_separately(): void
    {
        $signal = $this->makeSignal();
        $other = $this->signalsAdmin();
        $this->contacted($signal->id, ['channel' => 'call'])->assertOk();
        $this->contacted($signal->id, ['channel' => 'call'], $other)->assertOk();

        $this->assertSame([$this->admin['id'], $other['id']], array_map(fn ($r) => (int) $r->decided_by, $this->history($signal->id)));
    }

    public function test_history_is_kept_and_the_status_follows_later_decisions(): void
    {
        $signal = $this->makeSignal();
        $this->contacted($signal->id, ['channel' => 'whatsapp'])->assertOk();
        $this->postJson("/api/signals/opportunities/{$signal->id}/decisions", ['decision' => 'dismissed', 'reason_code' => 'stale'], $this->admin['h'])->assertOk();

        $this->assertSame(['follow_up', 'dismissed'], array_column($this->history($signal->id), 'decision'));
        $this->assertSame('Dismissed', DB::table('g2g_company_opportunities')->where('id', $signal->id)->value('review_status'));
    }

    public function test_a_refused_request_records_nothing_and_leaves_the_status(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $gone = $this->person($signal->company_id, ['deleted_at' => now()]);
        $strangers = $this->person($this->makeSignal()->company_id);
        $theirs = $this->person($signal->company_id, [], self::T2);

        foreach ([['contact_id' => $gone], ['contact_id' => $strangers], ['contact_id' => $theirs], ['contact_id' => 99999], ['contact_id' => 'abc'], ['channel' => 'carrier-pigeon']] as $bad) {
            $this->contacted($signal->id, $bad)->assertStatus(422);
        }
        $this->contacted($signal->id, ['expected_status' => 'Reviewed'])->assertStatus(409);

        $this->assertSame([], $this->history($signal->id));
        $this->assertSame(0, $this->events($signal->id));
        $this->assertSame('New', DB::table('g2g_company_opportunities')->where('id', $signal->id)->value('review_status'));
        $this->assertNull(DB::table('g2g_company_opportunities')->where('id', $signal->id)->value('reviewed_by'));
    }

    public function test_another_organisation_cannot_record_a_contact_on_this_signal(): void
    {
        $signal = $this->makeSignal(self::T, [], ['name' => 'Riverdale School']);
        $pid = $this->person($signal->company_id);
        $intruder = $this->signalsAdmin(self::T2);

        $this->contacted($signal->id, ['contact_id' => $pid], $intruder)->assertStatus(404);

        $this->assertSame([], $this->history($signal->id));
        $this->assertSame('New', DB::table('g2g_company_opportunities')->where('id', $signal->id)->value('review_status'));
    }

    public function test_a_failure_after_the_history_line_rolls_everything_back(): void
    {
        $signal = $this->makeSignal();
        DB::statement('DROP TABLE g2g_event');

        $this->contacted($signal->id, ['channel' => 'call'])->assertStatus(500);

        $this->assertSame([], $this->history($signal->id));
        $this->assertSame('New', DB::table('g2g_company_opportunities')->where('id', $signal->id)->value('review_status'));
    }

    public function test_the_original_screens_button_is_unchanged(): void
    {
        $signal = $this->makeSignal();

        $this->patchJson("/api/signals/opportunities/{$signal->id}/follow-up", [], $this->admin['h'])->assertOk();
        $this->patchJson("/api/signals/opportunities/{$signal->id}/follow-up", [], $this->admin['h'])->assertOk();

        $this->assertCount(1, $this->history($signal->id));
        $this->assertSame('Follow-up', DB::table('g2g_company_opportunities')->where('id', $signal->id)->value('review_status'));
    }
}
