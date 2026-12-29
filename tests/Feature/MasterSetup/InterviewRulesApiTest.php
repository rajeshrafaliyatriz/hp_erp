<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\InterviewRulesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Services\Talent\InterviewPolicy;
use Illuminate\Support\Facades\DB;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Interview rules" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module is Talent), how it is saved and read back, each
 * refusal next to its own box, the audit in words, the preview, and that what the screen saves is what the reader of the interviewer programme finds, for that organisation and no other.
 * `test.policy` stands in for the Leave policy, whose module is HRMS.
 *
 * The only table the save writes is `g2g_ms_policy_version` (through `PolicyStore::append`, the framework's own writer), and the audit tables (`g2g_event`, `g2g_audit_change`) through the
 * framework's `MasterSetupAudit`; this test asserts both and the absence of both on a refusal.
 */
class InterviewRulesApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'talent.interview_rules';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [InterviewRulesArea::class, TestPolicyArea::class]]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> every rule, as a person would save it, with `$over` changed */
    private function rules(array $over = []): array
    {
        return array_replace([
            'scorecard_visibility' => 'after_own', 'edit_window_hours' => 24, 'overdue_after_hours' => 24, 'first_after_minutes' => 60, 'repeat_every_hours' => 24, 'max' => 7,
            'window_start' => '08:00', 'window_end' => '20:00', 'manual_nudge_hours' => 6, 'guest_access_days' => 3,
        ], $over);
    }

    /** @return array<string, mixed> */
    private function org(array $payload, array $extra = []): array
    {
        return ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => $payload] + $extra;
    }

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_only_the_talent_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $talent = $this->person('hr_manager', ['talent' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $talent)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'talent')->assertJsonPath('data.areas.0.title', 'Interview rules')->assertJsonPath('data.areas.0.can_edit', true)->assertJsonPath('data.areas.0.status', 'not_set_up');

        $this->ms('GET', '/areas/test.policy', $talent)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $talent)->assertOk();
    }

    public function test_a_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('hr_executive', ['talent' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org($this->rules(['max' => 2])))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org($this->rules()))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen(): void
    {
        $show = $this->ms('GET', '/areas/' . self::KEY, $this->msAdmin())->assertOk();

        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'talent')->assertJsonPath('data.title', 'Interview rules')
            ->assertJsonPath('data.purpose', 'How interview scorecards are asked for, read and changed, and how long an outside guest can open an interview.')
            ->assertJsonPath('data.scopes', ['organisation'])
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.presets', [])
            ->assertJsonPath('data.pickers.category_field', false);

        $settings = $show->json('data.settings');
        $this->assertSame(InterviewRulesArea::FIELDS, array_column($settings, 'key'));
        $this->assertSame(['choice', 'whole', 'whole', 'whole', 'whole', 'whole', 'time', 'time', 'whole', 'whole'], array_column($settings, 'type'));
        $this->assertSame(['after_own', 24, 24, 60, 24, 7, '08:00', '20:00', 6, 3], array_column($settings, 'default'), 'the starting values equal "nothing saved"');
        $this->assertSame([null, 1, 1, 0, 1, 0, null, null, 1, 1], array_column($settings, 'min'));
        $this->assertSame([null, 168, 720, 1440, 168, 30, null, null, 168, 30], array_column($settings, 'max'));
        $this->assertSame([null, 'hours', 'hours', 'minutes', 'hours', 'reminders', null, null, 'hours', 'days'], array_column($settings, 'unit'));
        $this->assertSame(['after_own', 'never', 'always'], array_column($settings[0]['options'], 'value'));
        $this->assertSame(['After they have submitted their own', 'Never: each person writes alone and only HR reads them all', 'Always'], array_column($settings[0]['options'], 'label'));
        $this->assertSame('Who can read the other interviewers\' scorecards', $settings[0]['label']);
        foreach ($settings as $one) {
            $this->assertNotSame('', trim((string) $one['help']), $one['key'] . ' says in a sentence what it does');
        }
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_whole_in_the_order_of_the_form_read_back_and_listed_with_its_headline(): void
    {
        $admin = $this->msAdmin();
        $mine = $this->rules(['scorecard_visibility' => 'never', 'edit_window_hours' => 48, 'overdue_after_hours' => 12, 'first_after_minutes' => 30, 'repeat_every_hours' => 12, 'max' => 3, 'window_start' => '09:00', 'window_end' => '17:30', 'manual_nudge_hours' => 2, 'guest_access_days' => 10]);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($mine))
            ->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload.scorecard_visibility', 'never')
            ->assertJsonPath('data.version.payload.edit_window_hours', 48)
            ->assertJsonPath('data.sentences.0.sentence', 'Interviewers never read the other interviewers\' scorecards. Only HR reads them all.')
            ->assertJsonPath('data.sentences.1.sentence', 'A submitted scorecard can be changed for 48 hours, then it is locked.')
            ->assertJsonPath('data.sentences.3.sentence', 'The first reminder is sent 30 minutes after the interview ends, then every 12 hours, at most 3 reminders, between 9:00 AM and 5:30 PM.');

        $this->assertSame(
            '{"scorecard_visibility":"never","edit_window_hours":48,"overdue_after_hours":12,"first_after_minutes":30,"repeat_every_hours":12,"max":3,"window_start":"09:00","window_end":"17:30","manual_nudge_hours":2,"guest_access_days":10}',
            DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'),
        );

        $this->ms('GET', '/areas', $admin)->assertOk()
            ->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'Interviewers never read the other interviewers\' scorecards. Only HR reads them all.');
    }

    public function test_what_a_person_typed_is_stored_the_way_the_programme_reads_it(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->rules(['scorecard_visibility' => ' Always ', 'edit_window_hours' => ' 36 ', 'max' => '0', 'window_start' => '8:30', 'window_end' => '21:00:00'])))->assertStatus(201);

        $stored = json_decode((string) DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'), true);
        $this->assertSame(['always', 36, 0, '08:30', '21:00'], [$stored['scorecard_visibility'], $stored['edit_window_hours'], $stored['max'], $stored['window_start'], $stored['window_end']]);
    }

    public function test_each_wrong_value_gets_a_sentence_next_to_its_own_box_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->rules([
            'scorecard_visibility' => 'sometimes',
            'edit_window_hours' => 0,
            'overdue_after_hours' => 721,
            'first_after_minutes' => -1,
            'repeat_every_hours' => 2.5,
            'max' => 31,
            'window_start' => '25:00',
            'window_end' => 'late',
            'manual_nudge_hours' => 'a lot',
            'guest_access_days' => 31,
            'sneaky' => 'x',
        ])))->assertStatus(422);

        $errors = $refused->json('errors');
        $this->assertSame('Choose who can read the other interviewers\' scorecards: after they have submitted their own, never, or always.', $errors['scorecard_visibility']);
        $this->assertSame('Enter the number of hours, a whole number from 1 to 168.', $errors['edit_window_hours']);
        $this->assertSame('Enter the number of hours, a whole number from 1 to 720.', $errors['overdue_after_hours']);
        $this->assertSame('Enter the number of minutes, a whole number from 0 to 1440.', $errors['first_after_minutes']);
        $this->assertSame('Enter the number of hours, a whole number from 1 to 168.', $errors['repeat_every_hours']);
        $this->assertSame('Enter how many reminders at most, a whole number from 0 to 30.', $errors['max']);
        $this->assertSame('Enter the time reminders may start, on the 24-hour clock, like 08:00.', $errors['window_start']);
        $this->assertSame('Enter the time reminders stop, on the 24-hour clock, like 20:00.', $errors['window_end']);
        $this->assertSame('Enter the number of hours, a whole number from 1 to 168.', $errors['manual_nudge_hours']);
        $this->assertSame('Enter the number of days, a whole number from 1 to 30.', $errors['guest_access_days']);
        $this->assertSame('This is not a setting of the interview rules.', $errors['sneaky']);
        $this->assertCount(11, $errors);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['edit_window_hours' => 48]))->assertStatus(422);   // a box left out is not a default

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->rules(['edit_window_hours' => 48])))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->rules(['edit_window_hours' => 72, 'guest_access_days' => 1])))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get());
        $this->assertStringContainsString('A submitted scorecard can be changed for 48 hours, then it is locked.', $joined, 'what it said');
        $this->assertStringContainsString('A submitted scorecard can be changed for 72 hours, then it is locked.', $joined, 'what it says now');
        $this->assertStringContainsString('An outside guest can open an interview for 1 day after it ends.', $joined);
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => $this->rules()])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_what_the_screen_saves_is_what_the_programmes_reader_finds_and_another_organisation_is_not_touched(): void
    {
        $admin = $this->msAdmin();
        $policy = app(InterviewPolicy::class);

        $this->assertSame([24, 'after_own', 3], [InterviewPolicy::editWindowHours(self::T), InterviewPolicy::scorecardVisibility(self::T), InterviewPolicy::guestAccessDays(self::T)], 'nothing saved: what everybody had');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->rules(['edit_window_hours' => 96, 'scorecard_visibility' => 'never', 'guest_access_days' => 9, 'max' => 2, 'window_start' => '10:00'])))->assertStatus(201);
        $policy->forget();   // the next request, which asks the policy afresh

        $this->assertSame([96, 'never', 9], [InterviewPolicy::editWindowHours(self::T), InterviewPolicy::scorecardVisibility(self::T), InterviewPolicy::guestAccessDays(self::T)]);
        $this->assertSame([2, '10:00'], [InterviewPolicy::reminders(self::T)['max'], InterviewPolicy::reminders(self::T)['window_start']]);
        $this->assertSame([24, 'after_own', 3], [InterviewPolicy::editWindowHours(self::T2), InterviewPolicy::scorecardVisibility(self::T2), InterviewPolicy::guestAccessDays(self::T2)], 'another organisation has nothing saved');
        $this->assertSame([24, 'after_own'], [InterviewPolicy::editWindowHours(), InterviewPolicy::scorecardVisibility()], 'and a call with no organisation is as it was');
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_works_one_interview_out_with_the_functions_the_programme_uses_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();

        $preview = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->rules(), 'as_of' => '2027-01-04'])->assertOk()
            ->assertJsonPath('data.person.as_of', '2027-01-04')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonCount(6, 'data.sentences')
            ->assertJsonCount(4, 'data.person.examples');

        $this->assertSame([
            ['key' => 'amend', 'at' => '2027-01-05 11:30', 'sentence' => 'A scorecard handed in on Mon 4 Jan at 11:30 AM can be changed until Tue 5 Jan at 11:30 AM.'],
            ['key' => 'overdue', 'at' => '2027-01-05 11:00', 'sentence' => 'If the interview ends on Mon 4 Jan at 11:00 AM, a missing scorecard is overdue from Tue 5 Jan at 11:00 AM.'],
            ['key' => 'reminders', 'at' => null, 'times' => ['2027-01-04 12:00', '2027-01-05 12:00', '2027-01-06 12:00'], 'sentence' => 'Reminders are sent on Mon 4 Jan at 12:00 PM, Tue 5 Jan at 12:00 PM and Wed 6 Jan at 12:00 PM, and so on.'],
            ['key' => 'guests', 'at' => '2027-01-07 11:00', 'sentence' => 'An outside guest can open this interview until Thu 7 Jan at 11:00 AM.'],
        ], $preview->json('data.person.examples'));

        // rules that are not saved are previewed all the same, and what is saved is not touched by looking
        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->rules(['max' => 0, 'edit_window_hours' => 6]), 'as_of' => '2027-01-04'])->assertOk()
            ->assertJsonPath('data.person.examples.0.sentence', 'A scorecard handed in on Mon 4 Jan at 11:30 AM can be changed until Mon 4 Jan at 5:30 PM.')
            ->assertJsonPath('data.person.examples.2.sentence', 'No reminder is sent for this interview.');

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->rules(['max' => 99])])->assertStatus(422)->assertJsonStructure(['errors' => ['max']]);

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
        $this->assertSame(24, InterviewPolicy::editWindowHours(self::T), 'looking changed nothing the programme reads');
    }
}
