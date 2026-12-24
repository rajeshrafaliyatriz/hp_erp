<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\DocumentRetentionArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Services\Documents\DocumentRetention;
use Illuminate\Support\Facades\DB;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Keeping time of documents" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module is Documents, which has no Platform
 * Services row of its own, so the hidden Master setup row is what opens it), how a number is saved, cleared and read back, each refusal next to its box, the audit in words, the preview,
 * and that what the screen saves is what the reader finds. `test.policy` stands in for the Leave policy, whose module is HRMS.
 */
class DocumentRetentionApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'documents.retention';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [DocumentRetentionArea::class, TestPolicyArea::class]]);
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

    private function stored(): ?string
    {
        $value = DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->orderByDesc('version_no')->value('payload');

        return $value === null ? null : (string) $value;
    }

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_holder_of_the_master_setup_row_sees_it_in_the_documents_module(): void
    {
        $admin = $this->msAdmin();

        $list = $this->ms('GET', '/areas', $admin)->assertOk();
        $this->assertContains(self::KEY, array_column($list->json('data.areas'), 'key'));

        $row = collect($list->json('data.areas'))->firstWhere('key', self::KEY);
        $this->assertSame('documents', $row['module']);
        $this->assertSame('Keeping time of documents', $row['title']);
        $this->assertSame('not_set_up', $row['status'], 'a new organisation has nothing saved');
        $this->assertTrue($row['can_edit']);
        $this->assertNull($row['headline']);

        $this->ms('GET', '/areas?module=documents', $admin)->assertOk()->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonCount(1, 'data.areas');
    }

    public function test_a_holder_of_the_seven_module_rows_alone_is_refused_because_documents_has_no_row_of_its_own(): void
    {
        $everyModule = [];
        foreach (self::MODULES as $module) {
            $everyModule[$module] = ['view', 'add', 'edit', 'delete'];
        }
        $manager = $this->person('hr_manager', $everyModule);

        $this->ms('GET', '/areas', $manager)->assertOk();
        $this->assertNotContains(self::KEY, array_column($this->ms('GET', '/areas', $manager)->json('data.areas'), 'key'), 'the door lets a module manager in, the area still says no');
        $this->ms('GET', '/areas/' . self::KEY, $manager)->assertStatus(403);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $manager, $this->org(['keep_days' => 365]))->assertStatus(403);
        $this->ms('POST', '/areas/' . self::KEY . '/preview', $manager, ['payload' => ['keep_days' => 365]])->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_a_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('hr_executive', []);
        $this->grantMs($viewer, ['view'], self::T);

        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org(['keep_days' => 365]))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $nobody, $this->org(['keep_days' => 365]))->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org(['keep_days' => 365]))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen(): void
    {
        $show = $this->ms('GET', '/areas/' . self::KEY, $this->msAdmin())->assertOk();

        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'documents')->assertJsonPath('data.title', 'Keeping time of documents')
            ->assertJsonPath('data.purpose', 'How many days a document is kept before it is marked for a person to look at. Nothing is deleted and nobody is told.')
            ->assertJsonPath('data.scopes', ['organisation'])
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.presets', [])
            ->assertJsonPath('data.pickers.category_field', false);

        $settings = $show->json('data.settings');
        $this->assertCount(1, $settings);
        $this->assertSame('keep_days', $settings[0]['key']);
        $this->assertSame('Mark a document for review this many days after it was added', $settings[0]['label']);
        $this->assertSame('whole', $settings[0]['type']);
        $this->assertSame([30, 36500, 'days', null], [$settings[0]['min'], $settings[0]['max'], $settings[0]['unit'], $settings[0]['default']], 'no default: an empty box is no keeping time');
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_as_a_whole_number_read_back_and_listed_with_its_headline(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => ' 365 ']))
            ->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload.keep_days', 365)
            ->assertJsonPath('data.sentences.0.sentence', 'A document is marked for review 365 days after it was added to the library. Nothing is deleted and nobody is told.');

        $this->assertSame('{"keep_days":365}', $this->stored());

        $this->ms('GET', '/areas', $admin)->assertOk()
            ->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'Marked after 365 days');

        $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk()->assertJsonPath('data.has_organisation_policy', true);
    }

    public function test_clearing_the_number_stores_no_number_at_all_and_the_organisation_has_no_keeping_time_again(): void
    {
        $admin = $this->msAdmin();
        $reader = app(DocumentRetention::class);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => 365]))->assertStatus(201);
        $this->assertSame(365, (new DocumentRetention())->keepDaysFor(self::T));

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => null]))->assertStatus(201)->assertJsonPath('data.sentences', []);

        $this->assertSame('[]', $this->stored(), 'a null is never stored: the version holds no key');
        $this->assertSame(2, (int) DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->count(), 'a clear is a version like any other: the history keeps the number that was there');
        $this->assertNull((new DocumentRetention())->keepDaysFor(self::T));
        $this->assertNull($reader->overBeforeFor(self::T));
    }

    public function test_an_empty_payload_and_an_empty_box_are_the_same_as_clearing(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org([]))->assertStatus(201);
        $this->assertSame('[]', $this->stored());

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => '']))->assertStatus(201);
        $this->assertSame('[]', $this->stored());
        $this->assertNull((new DocumentRetention())->keepDaysFor(self::T));
    }

    public function test_the_numbers_either_side_of_the_limits_are_accepted_and_refused_next_to_the_box(): void
    {
        $admin = $this->msAdmin();

        foreach ([29, 36501, 0, -5, 365.5, 'abc', '1 year', true, [365]] as $given) {
            $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => $given]))->assertStatus(422);

            $this->assertSame('Enter a whole number of days from 30 to 36500, or leave the box empty for no keeping time.', $refused->json('errors')['keep_days'], json_encode($given));
            $this->assertCount(1, $refused->json('errors'));
        }
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => 30]))->assertStatus(201);
        $this->assertSame('{"keep_days":30}', $this->stored());
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => 36500]))->assertStatus(201);
        $this->assertSame('{"keep_days":36500}', $this->stored());
    }

    public function test_another_setting_is_refused_by_name_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => 365, 'delete_after_days' => 30]))->assertStatus(422);

        $this->assertSame('This is not a setting of the keeping time of documents.', $refused->json('errors')['delete_after_days']);
        $this->assertCount(1, $refused->json('errors'));
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => 365]))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => 730]))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get());
        $this->assertStringContainsString('A document is marked for review 365 days after it was added to the library.', $joined, 'what it said');
        $this->assertStringContainsString('A document is marked for review 730 days after it was added to the library.', $joined, 'what it says now');
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => ['keep_days' => 365]])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_what_the_screen_saves_is_what_the_reader_finds_and_another_organisation_is_not_touched(): void
    {
        $admin = $this->msAdmin();

        $this->assertNull((new DocumentRetention())->keepDaysFor(self::T), 'nothing saved: no keeping time');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['keep_days' => 365]))->assertStatus(201);

        $this->assertSame(365, (new DocumentRetention())->keepDaysFor(self::T));
        $this->assertNull((new DocumentRetention())->keepDaysFor(self::T2), 'another organisation has nothing saved');

        $other = $this->msAdmin(self::T2);
        $this->ms('GET', '/areas/' . self::KEY, $other)->assertOk()->assertJsonPath('data.has_organisation_policy', false);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T2)->count());
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_works_out_the_example_with_the_function_the_library_uses_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['keep_days' => 365], 'as_of' => '2027-01-01'])->assertOk()
            ->assertJsonPath('data.payload.keep_days', 365)
            ->assertJsonPath('data.sentences.0.sentence', 'A document is marked for review 365 days after it was added to the library. Nothing is deleted and nobody is told.')
            ->assertJsonPath('data.person.as_of', '2027-01-01')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonPath('data.person.keep_days', 365)
            ->assertJsonPath('data.person.examples.0.added', '2027-01-01')
            ->assertJsonPath('data.person.examples.0.keep_until', '2028-01-01')
            ->assertJsonPath('data.person.examples.0.marked_from', '2028-01-02')
            ->assertJsonPath('data.person.examples.0.sentence', 'A document added on 1 Jan 2027 is kept until 1 Jan 2028 and marked from 2 Jan 2028.')
            ->assertJsonCount(1, 'data.person.examples');

        $empty = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['keep_days' => null], 'as_of' => '2027-01-01'])->assertOk()
            ->assertJsonPath('data.sentences.0.sentence', 'No keeping time is set, so no document is marked.')
            ->assertJsonPath('data.person.keep_days', null)
            ->assertJsonPath('data.person.examples', []);
        $this->assertSame([], $empty->json('data.payload'), 'what would be stored holds no key');

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['keep_days' => 12]])->assertStatus(422)->assertJsonStructure(['errors' => ['keep_days']]);

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
    }
}
