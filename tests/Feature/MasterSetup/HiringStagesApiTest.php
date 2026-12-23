<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\HiringStagesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Services\Talent\HiringStages;
use Illuminate\Support\Facades\DB;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Hiring stages" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module is Talent), how it is saved and read back, each
 * refusal next to its own box, the audit in words, the preview, and that what the screen saves is what the reader finds. `test.policy` stands in for the Leave policy, whose module is HRMS.
 */
class HiringStagesApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'talent.hiring_stages';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [HiringStagesArea::class, TestPolicyArea::class]]);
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

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_only_the_talent_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $talent = $this->person('hr_manager', ['talent' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $talent)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'talent')->assertJsonPath('data.areas.0.title', 'Hiring stages')->assertJsonPath('data.areas.0.can_edit', true);

        $this->ms('GET', '/areas/test.policy', $talent)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $talent)->assertOk();
    }

    public function test_a_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('hr_executive', ['talent' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org(['labels' => ['hired' => 'Joined']]))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org(['labels' => ['hired' => 'Joined']]))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen(): void
    {
        $show = $this->ms('GET', '/areas/' . self::KEY, $this->msAdmin())->assertOk();

        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'talent')->assertJsonPath('data.title', 'Hiring stages')
            ->assertJsonPath('data.purpose', 'The words recruiters and reports use for each step of hiring. The steps and their order are fixed.')
            ->assertJsonPath('data.scopes', ['organisation'])
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.presets', [])
            ->assertJsonPath('data.pickers.category_field', false);

        $settings = $show->json('data.settings');
        $this->assertSame(['labels.applied', 'labels.screened', 'labels.assessment', 'labels.interview', 'labels.offer', 'labels.hired', 'labels.rejected'], array_column($settings, 'key'));
        $this->assertSame(['Applied', 'Screened', 'Assessment', 'Interview', 'Offer', 'Hired', 'Rejected'], array_column($settings, 'default'), 'the starting word equals "nothing saved"');
        $this->assertSame(['text'], array_values(array_unique(array_column($settings, 'type'))));
        $this->assertSame([[1, 30]], array_values(array_unique(array_map(fn (array $s) => [$s['min'], $s['max']], $settings), SORT_REGULAR)));
        $this->assertSame('Someone has applied', $settings[0]['help']);
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_in_words_read_back_and_listed_with_its_headline(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['labels' => ['screened' => '  Reviewed ', 'hired' => 'Joined', 'offer' => '']]))
            ->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload.labels.screened', 'Reviewed')
            ->assertJsonPath('data.version.payload.labels.hired', 'Joined')
            ->assertJsonPath('data.sentences.0.sentence', 'The steps of hiring are called Applied, Reviewed, Assessment, Interview, Offer, Joined and Rejected.')
            ->assertJsonPath('data.sentences.1.sentence', 'The steps and their order are fixed.');

        $this->assertSame('{"labels":{"screened":"Reviewed","hired":"Joined"}}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'), 'only the words that were typed, tidied; an empty box is not stored');

        $this->ms('GET', '/areas', $admin)->assertOk()
            ->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'The steps of hiring are called Applied, Reviewed, Assessment, Interview, Offer, Joined and Rejected.');
    }

    public function test_saving_every_box_empty_is_the_standard_words_and_is_a_version_like_any_other(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['labels' => ['applied' => '', 'screened' => '', 'hired' => null]]))->assertStatus(201)
            ->assertJsonPath('data.sentences.0.sentence', 'The steps of hiring are called Applied, Screened, Assessment, Interview, Offer, Hired and Rejected.');

        $this->assertSame('{"labels":[]}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'));
        $this->assertSame(HiringStages::DEFAULT_LABELS, app(HiringStages::class)->labels(self::T));
    }

    public function test_each_wrong_word_gets_a_sentence_next_to_its_own_box_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['labels' => [
            'applied' => str_repeat('a', 31),
            'screened' => 'A<B',
            'assessment' => 'Same',
            'interview' => 'SAME',
            'offer' => 'Offer',
            'hired' => ['x'],
            'rejected' => 'Declined',
            'sneaky' => 'x',
        ]]))->assertStatus(422);

        $errors = $refused->json('errors');
        $this->assertSame('Use at most 30 characters.', $errors['labels.applied']);
        $this->assertSame('Do not use < or > in a word.', $errors['labels.screened']);
        $this->assertSame('Two stages cannot have the same word.', $errors['labels.assessment']);
        $this->assertSame('Two stages cannot have the same word.', $errors['labels.interview']);
        $this->assertSame('Enter the word as text, 1 to 30 characters.', $errors['labels.hired']);
        $this->assertSame('This is not a step of hiring: the steps are fixed.', $errors['labels.sneaky']);
        $this->assertArrayNotHasKey('labels.offer', $errors, 'a word that is its own standard word is not a mistake');
        $this->assertArrayNotHasKey('labels.rejected', $errors, 'a good word is not named because its neighbours are wrong');
        $this->assertCount(6, $errors);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['labels' => ['hired' => 'Joined'], 'bands' => 1]))->assertStatus(422);

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['labels' => ['screened' => 'Reviewed']]))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['labels' => ['screened' => 'Checked', 'hired' => 'Joined']]))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get());
        $this->assertStringContainsString('The steps of hiring are called Applied, Reviewed, Assessment, Interview, Offer, Hired and Rejected.', $joined, 'what it said');
        $this->assertStringContainsString('The steps of hiring are called Applied, Checked, Assessment, Interview, Offer, Joined and Rejected.', $joined, 'what it says now');
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => ['labels' => ['hired' => 'Joined']]])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_what_the_screen_saves_is_what_the_reader_finds_and_another_organisation_is_not_touched(): void
    {
        $admin = $this->msAdmin();
        $reader = app(HiringStages::class);

        $this->assertSame(HiringStages::DEFAULT_LABELS, $reader->labels(self::T), 'nothing saved: the owner\'s seven words');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['labels' => ['hired' => 'Joined']]))->assertStatus(201);
        $reader->forget();   // the next request, which asks the policy afresh

        $this->assertSame(['labels' => ['hired' => 'Joined'], 'source' => 'organisation'], $reader->for(self::T));
        $this->assertSame('Joined', $reader->labelOf(self::T, 'hired'));
        $this->assertSame('Hired', $reader->labelOf(self::T2, 'hired'), 'another organisation has nothing saved');
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_words_the_seven_stages_with_the_function_the_modules_use_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['labels' => ['screened' => 'Reviewed']], 'as_of' => '2027-01-04'])->assertOk()
            ->assertJsonPath('data.payload.labels.screened', 'Reviewed')
            ->assertJsonPath('data.sentences.0.sentence', 'The steps of hiring are called Applied, Reviewed, Assessment, Interview, Offer, Hired and Rejected.')
            ->assertJsonPath('data.person.as_of', '2027-01-04')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonPath('data.person.sentence', 'A candidate who is shortlisted is in Reviewed.')
            ->assertJsonPath('data.person.examples.1', ['key' => 'screened', 'label' => 'Reviewed'])
            ->assertJsonCount(7, 'data.person.examples');

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['labels' => []]])->assertOk()
            ->assertJsonPath('data.person.sentence', 'A candidate who is shortlisted is in Screened.');

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['labels' => ['applied' => 'A>B']]])->assertStatus(422)->assertJsonStructure(['errors' => ['labels.applied']]);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
    }
}
