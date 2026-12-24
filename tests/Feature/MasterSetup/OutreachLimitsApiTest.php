<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\OutreachLimitsArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Services\Crm\OutreachLimits;
use Illuminate\Support\Facades\DB;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Outreach limits" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module is CRM), how it is saved and read back, the
 * example the server offers, the audit in words, the five worked times of the preview, and that what the screen saves is what the reader finds. `test.policy` stands in for the Leave
 * policy, whose module is HRMS.
 *
 * Nothing here sends anything: saving a limit is writing a row of the policy table.
 */
class OutreachLimitsApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'crm.outreach_limits';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [OutreachLimitsArea::class, TestPolicyArea::class], 'gtm.outreach.daily_cap' => 50, 'crm.email_daily_cap' => 50]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function org(array $payload, array $extra = []): array
    {
        return ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => $payload] + $extra;
    }

    /** @return array<string, mixed> the owner's recommended numbers */
    private function recommended(array $over = []): array
    {
        return array_replace(['daily_cap' => null, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00'], $over);
    }

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_only_the_crm_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $crm = $this->person('executive', ['crm' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $crm)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'crm')->assertJsonPath('data.areas.0.title', 'Outreach limits')->assertJsonPath('data.areas.0.can_edit', true);

        $this->ms('GET', '/areas/test.policy', $crm)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $crm)->assertOk();

        $admin = $this->msAdmin();
        $this->assertSame(['test.policy'], array_column($this->ms('GET', '/areas?module=hrms', $admin)->json('data.areas'), 'key'), 'filtered to another module it is not there');
        $this->assertSame([self::KEY], array_column($this->ms('GET', '/areas?module=crm', $admin)->json('data.areas'), 'key'));
    }

    public function test_a_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('executive', ['crm' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org($this->recommended()))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org($this->recommended()))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen_with_the_one_example_from_the_server(): void
    {
        $show = $this->ms('GET', '/areas/' . self::KEY, $this->msAdmin())->assertOk();

        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'crm')->assertJsonPath('data.title', 'Outreach limits')
            ->assertJsonPath('data.purpose', 'How many messages one contact may get, and when messages may not be sent.')
            ->assertJsonPath('data.scopes', ['organisation'])
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.pickers.category_field', false);
        $this->assertSame(['daily_cap', 'weekly_per_contact', 'quiet_from', 'quiet_to'], array_column($show->json('data.settings'), 'key'));
        $this->assertSame([null, null, null, null], array_column($show->json('data.settings'), 'default'), 'nothing saved means nothing set: the owner\'s numbers are an example, not a default');
        $this->assertSame(['whole', 'whole', 'time', 'time'], array_column($show->json('data.settings'), 'type'));

        $presets = $show->json('data.presets');
        $this->assertCount(1, $presets);
        $this->assertSame(['recommended', 'Recommended'], [$presets[0]['key'], $presets[0]['label']]);
        $this->assertSame(['daily_cap' => null, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00'], $presets[0]['rules']);
    }

    public function test_the_example_can_be_saved_exactly_as_the_server_offers_it(): void
    {
        $admin = $this->msAdmin();
        $rules = $this->ms('GET', '/areas/' . self::KEY, $admin)->json('data.presets.0.rules');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($rules))->assertStatus(201)->assertJsonPath('data.version.payload', $rules);
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_in_words_read_back_and_listed_with_its_headline(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->recommended(['weekly_per_contact' => '2', 'quiet_from' => ' 21:00 '])))
            ->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload.weekly_per_contact', 2)
            ->assertJsonPath('data.version.payload.quiet_from', '21:00')
            ->assertJsonPath('data.sentences.0.sentence', 'Each contact gets at most 2 messages in 7 days.')
            ->assertJsonPath('data.sentences.1.sentence', 'No messages are sent between 9:00 PM and 8:00 AM.')
            ->assertJsonPath('data.sentences.2.sentence', 'At most 50 messages are sent in a day.');

        $this->assertSame('{"daily_cap":null,"weekly_per_contact":2,"quiet_from":"21:00","quiet_to":"08:00"}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'), 'whole numbers and clean times, every key');

        $this->ms('GET', '/areas', $admin)->assertOk()
            ->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'Each contact gets at most 2 messages in 7 days.')->assertJsonPath('data.areas.0.more', 2);
    }

    public function test_every_box_may_be_left_empty_and_that_is_saved_as_nothing_set(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['daily_cap' => '', 'weekly_per_contact' => '', 'quiet_from' => '', 'quiet_to' => '']))
            ->assertStatus(201)
            ->assertJsonPath('data.sentences.0.sentence', 'There is no limit on how many messages one contact gets.')
            ->assertJsonPath('data.sentences.1.sentence', 'Messages can be sent at any hour of the day.');
        $this->assertSame('{"daily_cap":null,"weekly_per_contact":null,"quiet_from":null,"quiet_to":null}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'));
    }

    public function test_a_wrong_value_gets_a_sentence_next_to_its_own_box_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['daily_cap' => 0, 'weekly_per_contact' => 99, 'quiet_from' => 'late', 'quiet_to' => '']))->assertStatus(422)
            ->assertJsonPath('errors.daily_cap', 'Enter the most messages to send in a day, a whole number from 1 to 10000, or leave the box empty to use the system\'s number.')
            ->assertJsonPath('errors.weekly_per_contact', 'Enter the most messages one contact may get in 7 days, a whole number from 1 to 50, or leave the box empty for no limit.')
            ->assertJsonPath('errors.quiet_from', 'Enter a time on the 24-hour clock, like 21:00.')
            ->assertJsonPath('errors.quiet_to', 'Enter the time the quiet hours end, or empty both boxes for no quiet hours.');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->recommended(['quiet_from' => '08:00', 'quiet_to' => '08:00'])))->assertStatus(422)
            ->assertJsonPath('errors.quiet_to', 'The quiet hours must end at a different time than they start.');
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->recommended() + ['sneaky' => 'x']))->assertStatus(422)
            ->assertJsonPath('errors.sneaky', 'This is not a setting of the outreach limits.');

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->recommended()))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->recommended(['weekly_per_contact' => 3, 'daily_cap' => 80])))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get());
        $this->assertStringContainsString('Each contact gets at most 2 messages in 7 days.', $joined, 'what it said');
        $this->assertStringContainsString('Each contact gets at most 3 messages in 7 days.', $joined, 'what it says now');
        $this->assertStringContainsString('At most 80 messages are sent in a day.', $joined);
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => $this->recommended()])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_what_the_screen_saves_is_what_the_reader_finds_and_another_organisation_is_not_touched(): void
    {
        $admin = $this->msAdmin();

        $this->assertSame(OutreachLimits::defaults(), app(OutreachLimits::class)->for(self::T), 'nothing saved: nothing set');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->recommended(['daily_cap' => 80])))->assertStatus(201);

        $reader = app(OutreachLimits::class);
        $this->assertSame(['daily_cap' => 80, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00', 'source' => 'organisation'], $reader->for(self::T));
        $this->assertSame(OutreachLimits::defaults(), $reader->for(self::T2), 'another organisation has nothing saved');
        $this->assertSame(80, $reader->dailyCap(self::T, 50));
        $this->assertSame(50, $reader->dailyCap(self::T2, 50));
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_gives_the_five_worked_times_with_the_function_the_mailers_use_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->recommended(), 'as_of' => '2026-12-23'])->assertOk()
            ->assertJsonPath('data.payload', $this->recommended())
            ->assertJsonPath('data.sentences.1.sentence', 'No messages are sent between 9:00 PM and 8:00 AM.')
            ->assertJsonPath('data.person.as_of', '2026-12-23')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonPath('data.person.daily_cap', 50)
            ->assertJsonPath('data.person.weekly_per_contact', 2)
            ->assertJsonPath('data.person.quiet', ['from' => '21:00', 'to' => '08:00'])
            ->assertJsonPath('data.person.examples', [
                ['at' => '2026-12-24 07:30', 'allowed' => false, 'code' => 'quiet_hours'],
                ['at' => '2026-12-24 10:00', 'allowed' => true, 'code' => null],
                ['at' => '2026-12-24 20:59', 'allowed' => true, 'code' => null],
                ['at' => '2026-12-24 21:00', 'allowed' => false, 'code' => 'quiet_hours'],
                ['at' => '2026-12-24 23:30', 'allowed' => false, 'code' => 'quiet_hours'],
            ]);

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['daily_cap' => 80, 'quiet_from' => '', 'quiet_to' => ''], 'as_of' => '2026-12-25'])->assertOk()
            ->assertJsonPath('data.person.quiet', null)
            ->assertJsonPath('data.person.daily_cap', 80)
            ->assertJsonPath('data.person.weekly_per_contact', null)
            ->assertJsonPath('data.person.examples.0.at', '2026-12-28 07:30')
            ->assertJsonPath('data.person.examples.0.allowed', true);

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->recommended(['weekly_per_contact' => 0])])->assertStatus(422)->assertJsonStructure(['errors' => ['weekly_per_contact']]);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
    }
}
