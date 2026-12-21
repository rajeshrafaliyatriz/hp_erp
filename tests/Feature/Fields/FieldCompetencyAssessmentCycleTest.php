<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldCompetencyAssessmentCycleTest extends TestCase
{
    use BuildsFieldsWorld;

    /** The screen the host's own `capgate:<link>@<verb>` middleware asks about (routes/api.php: POST /competency/assessment-cycles = @add, PUT /competency/assessment-cycles/{id} = @edit). */
    private const LINK = '/module/lms/assessments';

    private const MENU = 561;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        // The real migration builds the cycle table, the framework table (the create route checks `framework_id` against it) and the activity log. Three later additions are written here by hand
        // because their own migrations are MySQL-only (an `ALTER TABLE ... AFTER` and an information_schema read): `type` and `framework_id` on the cycles, `subject_name` / `changes` on the log.
        (require base_path('database/migrations/2026_07_28_100100_create_competency_module_tables.php'))->up();
        Schema::table('s_competency_assessment_cycles', function ($table): void {
            $table->string('type', 100)->nullable();
            $table->unsignedBigInteger('framework_id')->nullable();
        });
        Schema::table('s_competency_activity_log', function ($table): void {
            $table->string('subject_name', 191)->nullable();
            $table->text('changes')->nullable();
        });

        DB::table('tblmenumaster_g2g')->insert(['id' => self::MENU, 'menu_name' => 'Competency Assessments', 'access_link' => self::LINK, 'status' => 1]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_cycle_registry_names_the_existing_cycle_write_routes_and_the_hosts_screen(): void
    {
        $entity = app(EntityRegistry::class)->find('s_competency_assessment_cycles');

        $this->assertNotNull($entity, 's_competency_assessment_cycles is not in the registry');
        // the entry is healthy against the real table of this world: its columns and surfaces exist, so the registry names nothing wrong about it
        $this->assertSame([], array_values(array_filter(app(EntityRegistry::class)->problems(), static fn (string $line): bool => str_starts_with($line, 's_competency_assessment_cycles: '))));
        $this->assertSame('s_competency_assessment_cycles', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('competency', $entity->module);
        // the host's gate is the rights matrix on the Competency Assessments screen, so the record's rule asks the same screen
        $this->assertSame('menu_right', $entity->policy['type']);
        $this->assertSame([self::LINK], $entity->policy['links']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/competency/assessment-cycles', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/competency/assessment-cycles/{id}', 'surface' => 'edit'],
        ], $entity->guard);
        $this->assertSame('competency', config('platform_services.custom_field_tables.s_competency_assessment_cycles.module'));
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_cycle(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();

        $response = $this->postJson('/api/competency/assessment-cycles', ['name' => 'Q4 review'], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('s_competency_assessment_cycles')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_cycle(): void
    {
        $admin = $this->administrator(self::A);
        $field = $this->requiredField();

        $id = (int) $this->postJson('/api/competency/assessment-cycles', [
            'name' => 'Q4 review',
            'custom_fields' => [(string) $field => 'Review with the owner'],
        ], $admin['h'])->assertCreated()->json('data.id');

        $this->assertGreaterThan(0, $id);
        $this->assertSame('Review with the owner', $this->storedAnswer($id, $field));

        $this->putJson("/api/competency/assessment-cycles/{$id}", [
            'name' => 'Q4 review (revised)',
            'custom_fields' => [(string) $field => 'Approved by the owner'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Q4 review (revised)', DB::table('s_competency_assessment_cycles')->where('id', $id)->value('name'));
        $this->assertSame('Approved by the owner', $this->storedAnswer($id, $field));
    }

    public function test_another_organisation_cannot_read_or_write_the_answer_of_a_cycle(): void
    {
        $admin = $this->administrator(self::A);
        $field = $this->requiredField();
        $id = $this->cycleWithAnswer($admin, $field, 'CYCLE-SECRET-7714');

        $adminB = $this->administrator(self::B);

        $this->putJson("/api/competency/assessment-cycles/{$id}", ['name' => 'Tampered', 'custom_fields' => [(string) $field => 'Tampered answer']], $adminB['h'])->assertNotFound();
        $this->assertSame('Q4 review', DB::table('s_competency_assessment_cycles')->where('id', $id)->value('name'));
        $this->assertSame('CYCLE-SECRET-7714', $this->storedAnswer($id, $field));

        $other = $this->fieldsAdmin(self::B);
        $this->fapi('GET', "/values/s_competency_assessment_cycles/{$id}", $other)->assertStatus(404);
        $this->assertStringNotContainsString('CYCLE-SECRET-7714', $this->fapi('GET', "/values/s_competency_assessment_cycles?ids={$id}", $other)->getContent());
        $this->fapi('POST', "/values/s_competency_assessment_cycles/{$id}", $other, ['values' => [(string) $field => 'Tampered answer']])->assertStatus(404);
        $this->assertSame('CYCLE-SECRET-7714', $this->storedAnswer($id, $field));
    }

    public function test_a_person_without_the_hosts_right_is_refused_exactly_as_the_host_refuses(): void
    {
        $admin = $this->administrator(self::A);
        $field = $this->requiredField();
        $id = $this->cycleWithAnswer($admin, $field, 'Owner note');

        // HR manager holding only the VIEW right on the screen: the host's capgate says 403 to add and to edit
        $viewer = $this->person('hr_manager', [], self::A);
        $this->grant($viewer, self::A, ['view']);

        $this->postJson('/api/competency/assessment-cycles', ['name' => 'Sneaky cycle', 'custom_fields' => [(string) $field => 'Sneaky']], $viewer['h'])->assertStatus(403);
        $this->assertSame(1, DB::table('s_competency_assessment_cycles')->count());

        $this->putJson("/api/competency/assessment-cycles/{$id}", ['name' => 'Sneaky edit', 'custom_fields' => [(string) $field => 'Sneaky']], $viewer['h'])->assertStatus(403);
        $this->assertSame('Q4 review', DB::table('s_competency_assessment_cycles')->where('id', $id)->value('name'));
        $this->assertSame('Owner note', $this->storedAnswer($id, $field));

        // the generic route asks the same screen: may look, may not change
        $this->fapi('GET', "/values/s_competency_assessment_cycles/{$id}", $viewer)->assertOk();
        $this->fapi('POST', "/values/s_competency_assessment_cycles/{$id}", $viewer, ['values' => [(string) $field => 'Sneaky']])->assertStatus(403);
        $this->assertSame('Owner note', $this->storedAnswer($id, $field));

        // a person whose profile holds no row on the screen at all is refused by the host, and may not even look
        $nobody = $this->person('hr_manager', [], self::A);
        $this->postJson('/api/competency/assessment-cycles', ['name' => 'Sneaky cycle', 'custom_fields' => [(string) $field => 'Sneaky']], $nobody['h'])->assertStatus(403);
        $this->fapi('GET', "/values/s_competency_assessment_cycles/{$id}", $nobody)->assertStatus(403);
        $this->assertSame(1, DB::table('s_competency_assessment_cycles')->count());

        // and the same HR manager once the matrix gives them add and edit: the host lets them in, and so do the answers
        $editor = $this->person('hr_manager', [], self::A);
        $this->grant($editor, self::A, ['view', 'add', 'edit']);
        $newId = (int) $this->postJson('/api/competency/assessment-cycles', ['name' => 'HR cycle', 'custom_fields' => [(string) $field => 'From HR']], $editor['h'])->assertCreated()->json('data.id');
        $this->assertSame('From HR', $this->storedAnswer($newId, $field));
        $this->putJson("/api/competency/assessment-cycles/{$newId}", ['name' => 'HR cycle v2', 'custom_fields' => [(string) $field => 'From HR again']], $editor['h'])->assertOk();
        $this->assertSame('From HR again', $this->storedAnswer($newId, $field));
    }

    public function test_an_administrator_the_matrix_has_no_edit_row_for_is_told_when_an_edit_could_not_keep_the_answers(): void
    {
        // The host lets an administrator in whatever the matrix says ("admin always in"); a record's custom-field rule cannot say "or an administrator", so on an EDIT it asks the matrix
        // and refuses. The reply says so; the answers are never lost without a word.
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $id = $this->cycleWithAnswer($admin, $field, 'Owner note');

        $response = $this->putJson("/api/competency/assessment-cycles/{$id}", ['name' => 'Renamed', 'custom_fields' => [(string) $field => 'Changed']], $admin['h'])->assertOk();

        $this->assertSame('Renamed', DB::table('s_competency_assessment_cycles')->where('id', $id)->value('name'));
        $this->assertSame('Owner note', $this->storedAnswer($id, $field));
        $this->assertNotEmpty($response->json('custom_fields.error'), 'the reply says the answers were not saved');
    }

    /** An administrator the way the seeded matrix leaves one: all four rights on the screen. @return array{id: int, profile: int, h: array<string, string>} */
    private function administrator(int $org): array
    {
        $person = $this->person('administrator', [], $org);
        $this->grant($person, $org, ['view', 'add', 'edit', 'delete']);

        return $person;
    }

    /** @param array{profile: int} $person  @param list<string> $verbs */
    private function grant(array $person, int $org, array $verbs): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert([
            'sub_institute_id' => $org, 'menu_id' => self::MENU, 'profile_id' => $person['profile'],
        ] + array_combine(array_map(fn ($verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1)));
    }

    private function storedAnswer(int $id, int $field): ?string
    {
        return DB::table('g2g_custom_field_values')->where(['record_table' => 's_competency_assessment_cycles', 'record_id' => $id, 'field_id' => $field])->value('value');
    }

    /** @param array{h: array<string, string>} $admin */
    private function cycleWithAnswer(array $admin, int $field, string $answer): int
    {
        return (int) $this->postJson('/api/competency/assessment-cycles', [
            'name' => 'Q4 review',
            'custom_fields' => [(string) $field => $answer],
        ], $admin['h'])->assertCreated()->json('data.id');
    }

    private function requiredField(): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 's_competency_assessment_cycles', 'field_name' => 'cycle_owner_note', 'field_label' => 'Cycle owner note', 'field_type' => 'text',
            'status' => 1, 'is_deleted' => 'N', 'common_to_all' => 0, 'required' => 1, 'sort_order' => 1, 'sub_institute_id' => self::A,
            'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
