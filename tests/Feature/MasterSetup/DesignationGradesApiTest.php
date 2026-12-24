<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Services\People\DesignationGrades;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Designations and grades" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module is Talent), how it is saved and read
 * back, the codes the server makes and keeps, the example the server offers, the audit in words, the preview, and that what the screen saves is what the reader finds AND what the real
 * `GET /api/mobility/filters` route answers. `test.policy` stands in for the Leave policy, whose module is HRMS.
 *
 * Nothing here sends anything: saving a ladder is writing a row of the policy table.
 */
class DesignationGradesApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'org.grades';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [DesignationGradesArea::class, TestPolicyArea::class]]);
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

    /** @return array<string, mixed> three grades typed in, the server makes the codes */
    private function typed(array $over = []): array
    {
        return array_replace(['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']]], $over);
    }

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_only_the_talent_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $talent = $this->person('hr_manager', ['talent' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $talent)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'talent')->assertJsonPath('data.areas.0.title', 'Designations and grades')->assertJsonPath('data.areas.0.can_edit', true)
            ->assertJsonPath('data.areas.0.status', 'not_set_up');

        $this->ms('GET', '/areas/test.policy', $talent)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $talent)->assertOk();

        $admin = $this->msAdmin();
        $this->assertSame(['test.policy'], array_column($this->ms('GET', '/areas?module=hrms', $admin)->json('data.areas'), 'key'), 'filtered to another module it is not there');
        $this->assertSame([self::KEY], array_column($this->ms('GET', '/areas?module=talent', $admin)->json('data.areas'), 'key'));
    }

    public function test_a_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('hr_executive', ['talent' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org($this->typed()))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org($this->typed()))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen_with_no_list_and_one_example_from_the_server(): void
    {
        $show = $this->ms('GET', '/areas/' . self::KEY, $this->msAdmin())->assertOk();

        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'talent')->assertJsonPath('data.title', 'Designations and grades')
            ->assertJsonPath('data.purpose', 'The grades of the organisation and the designation of each, in order.')
            ->assertJsonPath('data.scopes', ['organisation'])
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.pickers.category_field', false);

        $this->assertSame(['grades'], array_column($show->json('data.settings'), 'key'));
        $grades = $show->json('data.settings.0');
        $this->assertSame(['grade_list', 'characters', 1, 20, []], [$grades['type'], $grades['unit'], $grades['min'], $grades['max'], $grades['default']], 'nothing saved: no list');

        $presets = $show->json('data.presets');
        $this->assertCount(1, $presets);
        $this->assertSame(['g1_to_g5', 'G1 to G5'], [$presets[0]['key'], $presets[0]['label']]);
        $this->assertCount(5, $presets[0]['rules']['grades']);
    }

    public function test_the_example_can_be_saved_exactly_as_the_server_offers_it(): void
    {
        $admin = $this->msAdmin();
        $rules = $this->ms('GET', '/areas/' . self::KEY, $admin)->json('data.presets.0.rules');

        $saved = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($rules))->assertStatus(201);
        $this->assertSame(['g1', 'g2', 'g3', 'g4', 'g5'], array_column($saved->json('data.version.payload.grades'), 'code'), 'the server made the codes');
        $this->assertSame(['Trainee', 'Executive', 'Senior Executive', 'Manager', 'Senior Manager'], array_column($saved->json('data.version.payload.grades'), 'designation'));
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_with_the_codes_the_server_made_read_back_and_listed_with_its_headline(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['grades' => [['grade' => ' G1 ', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => '']]]))
            ->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload.grades.0', ['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'])
            ->assertJsonPath('data.version.payload.grades.1', ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive'])
            ->assertJsonPath('data.version.payload.grades.2', ['code' => 'g3', 'grade' => 'G3', 'designation' => null])
            ->assertJsonPath('data.sentences.0.sentence', 'The grades are G1, G2 and G3, in this order.')
            ->assertJsonPath('data.sentences.1.sentence', 'G1 is Trainee and G2 is Executive.');

        $this->assertSame(
            '{"grades":[{"code":"g1","grade":"G1","designation":"Trainee"},{"code":"g2","grade":"G2","designation":"Executive"},{"code":"g3","grade":"G3","designation":null}]}',
            DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'),
            'every key, the codes next to the words, nothing else',
        );

        $this->ms('GET', '/areas', $admin)->assertOk()
            ->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'The grades are G1, G2 and G3, in this order.')->assertJsonPath('data.areas.0.more', 1);

        $show = $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk();
        $this->assertTrue($show->json('data.has_organisation_policy'));
        $this->assertSame('g1', $show->json('data.levels.0.in_force.payload.grades.0.code'), 'the screen gets the codes back to send them again');
    }

    public function test_a_reworded_grade_keeps_its_code_through_a_second_save_and_a_removed_one_is_gone(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed()))->assertStatus(201);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['grades' => [
            ['code' => 'g3', 'grade' => 'M1', 'designation' => 'Manager'],
            ['code' => 'g1', 'grade' => 'G1', 'designation' => 'Graduate trainee'],
            ['grade' => 'G6', 'designation' => 'Director'],
        ]]))->assertStatus(201)
            ->assertJsonPath('data.version.payload.grades.0', ['code' => 'g3', 'grade' => 'M1', 'designation' => 'Manager'])
            ->assertJsonPath('data.version.payload.grades.2', ['code' => 'g6', 'grade' => 'G6', 'designation' => 'Director'])
            ->assertJsonPath('data.sentences.0.sentence', 'The grades are M1, G1 and G6, in this order.');

        $reader = app(DesignationGrades::class);
        $this->assertSame(['g3', 'g1', 'g6'], array_column($reader->steps(self::T), 'code'));
        $this->assertFalse($reader->has(self::T, 'G2'), 'G2 was taken out');
        $this->assertSame(2, DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->count(), 'a change is a new version');
    }

    public function test_a_code_a_client_makes_up_is_refused_next_to_its_row_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['grades' => [['grade' => 'G1'], ['code' => 'made_up', 'grade' => 'Made up']]]))->assertStatus(422);
        $this->assertSame(['grades.1.grade' => 'This grade is no longer available. Remove it and add it again.'], $refused->json('errors'));
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_an_empty_list_is_saved_as_no_list_and_it_is_the_way_back(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed()))->assertStatus(201);
        $this->assertCount(3, app(DesignationGrades::class)->steps(self::T));

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['grades' => []]))->assertStatus(201)
            ->assertJsonPath('data.sentences.0.sentence', 'Nothing is saved: grades are offered as they were typed.');
        $this->assertSame('{"grades":[]}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->orderByDesc('version_no')->value('payload'));

        $reader = app(DesignationGrades::class);
        $this->assertSame([], $reader->steps(self::T));
        $this->assertSame('organisation', $reader->for(self::T)['source'], 'a version applies, and it holds nothing');
    }

    public function test_a_wrong_value_gets_a_sentence_next_to_its_own_row_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['grades' => [['grade' => ''], ['grade' => 'Same'], ['grade' => 'SAME'], ['grade' => 'a<b'], ['grade' => str_repeat('x', 21)], ['grade' => '???'], ['grade' => 'G9', 'designation' => str_repeat('y', 61)]]]))->assertStatus(422);
        $errors = $refused->json('errors');
        $this->assertSame('Write the grade, or remove this row.', $errors['grades.0.grade']);
        $this->assertSame('Two grades cannot be the same.', $errors['grades.2.grade']);
        $this->assertSame('Do not use < or > in a grade.', $errors['grades.3.grade']);
        $this->assertSame('A grade can have at most 20 characters.', $errors['grades.4.grade']);
        $this->assertSame('Use at least one letter or number in this grade.', $errors['grades.5.grade']);
        $this->assertSame('A designation can have at most 60 characters.', $errors['grades.6.designation']);
        $this->assertArrayNotHasKey('grades.1.grade', $errors, 'the first of two equal grades is not the wrong one');
        $this->assertCount(6, $errors);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed() + ['sneaky' => 'x']))->assertStatus(422)
            ->assertJsonPath('errors.sneaky', 'This is not a setting of designations and grades.');

        $rows = array_map(fn (int $n) => ['grade' => 'Grade ' . $n], range(1, 31));
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['grades' => $rows]))->assertStatus(422)
            ->assertJsonPath('errors.grades', 'The ladder can have at most 30 grades.');

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads_and_a_changed_designation_shows(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed()))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Officer'], ['code' => 'g3', 'grade' => 'G3', 'designation' => 'Manager']]]))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get());
        $this->assertStringContainsString('G2 is Executive', $joined, 'what it said');
        $this->assertStringContainsString('G2 is Officer', $joined, 'what it says now: the designation changed and the grades did not');
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => $this->typed()])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_what_the_screen_saves_is_what_the_reader_finds_and_another_organisation_is_not_touched(): void
    {
        $admin = $this->msAdmin();

        $this->assertSame(DesignationGrades::defaults(), app(DesignationGrades::class)->for(self::T), 'nothing saved: no list');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed()))->assertStatus(201);

        $reader = app(DesignationGrades::class);
        $this->assertSame(
            ['steps' => [['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive'], ['code' => 'g3', 'grade' => 'G3', 'designation' => 'Manager']], 'source' => 'organisation'],
            $reader->for(self::T),
        );
        $this->assertSame(DesignationGrades::defaults(), $reader->for(self::T2), 'another organisation has nothing saved');
        $this->assertTrue($reader->has(self::T, 'g2'));
        $this->assertFalse($reader->has(self::T2, 'G2'));
        $this->assertSame('Executive', $reader->designationOf(self::T, 'G2'));
    }

    public function test_another_organisations_admin_sees_nothing_of_this_ones_ladder(): void
    {
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $this->msAdmin(), $this->org(['grades' => [['grade' => 'Q1', 'designation' => 'Chief wizard']]]))->assertStatus(201);

        $other = $this->msAdmin(self::T2);
        $show = $this->ms('GET', '/areas/' . self::KEY, $other)->assertOk();
        $this->assertFalse($show->json('data.has_organisation_policy'));
        $this->assertSame([], $show->json('data.levels'));
        $this->assertStringNotContainsString('Chief wizard', $show->getContent());
        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $other, $this->org(['grades' => [['code' => 'q1', 'grade' => 'Stolen']]]))->assertStatus(422);
        $this->assertSame(['grades.0.grade' => 'This grade is no longer available. Remove it and add it again.'], $refused->json('errors'), 'a code is the organisation\'s own');
    }

    // ── the first reader: the real Mobility route ────────────────────────────────────────────────────────────────────────────────

    public function test_what_the_screen_saves_is_what_the_real_mobility_route_offers(): void
    {
        (require base_path('database/migrations/2026_08_01_100000_create_internal_mobility_tables.php'))->up();
        Schema::create('s_user_jobrole', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)));
        DB::table('s_mobility_jobs')->insert(['sub_institute_id' => self::T, 'job_id' => 'INT-2026-001', 'title' => 'Typed one', 'grade' => 'Z9', 'location' => 'Surat', 'job_type' => 'Permanent', 'posted_on' => '2026-12-01', 'vacancies' => 1, 'relocation_required' => 'No', 'status' => 'Open', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);

        $hr = $this->person('hr_manager', ['talent' => ['view', 'edit']]);
        $before = $this->withHeaders($hr['h'])->getJson('/api/mobility/filters')->assertOk();
        $this->assertSame([['value' => 'Z9', 'label' => 'Z9']], $before->json('data.grades'), 'nothing saved: the grades already typed');
        $this->assertArrayNotHasKey('grade_ladder', $before->json('data'));

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $this->msAdmin(), $this->org($this->typed()))->assertStatus(201);

        $after = $this->withHeaders($hr['h'])->getJson('/api/mobility/filters')->assertOk();
        $this->assertSame([['value' => 'G1', 'label' => 'G1'], ['value' => 'G2', 'label' => 'G2'], ['value' => 'G3', 'label' => 'G3']], $after->json('data.grades'), 'the ladder, in its order');
        $this->assertSame(
            [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']],
            $after->json('data.grade_ladder'),
        );
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_gives_the_ladder_with_the_codes_the_server_would_make_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->typed(), 'as_of' => '2026-12-23'])->assertOk()
            ->assertJsonPath('data.payload.grades.0', ['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'])
            ->assertJsonPath('data.sentences.0.sentence', 'The grades are G1, G2 and G3, in this order.')
            ->assertJsonPath('data.sentences.1.sentence', 'G1 is Trainee, G2 is Executive and G3 is Manager.')
            ->assertJsonPath('data.person.as_of', '2026-12-23')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonPath('data.person.steps', [
                ['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'],
                ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive'],
                ['code' => 'g3', 'grade' => 'G3', 'designation' => 'Manager'],
            ]);

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['grades' => []], 'as_of' => '2026-12-25'])->assertOk()
            ->assertJsonPath('data.person.steps', [])
            ->assertJsonPath('data.sentences.0.sentence', 'Nothing is saved: grades are offered as they were typed.');

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['grades' => [['grade' => '']]]])->assertStatus(422)->assertJsonStructure(['errors' => ['grades.0.grade']]);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
    }
}
