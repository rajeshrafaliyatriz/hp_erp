<?php

namespace Tests\Feature\Competency;

use App\Services\Competency\AssessmentScoringService;
use App\Services\Competency\ProficiencyWords;
use App\Services\Competency\TaskCompetencyLinks;
use App\Services\DeepSeekService;
use App\Services\Lms\CourseQuizGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Fields\BuildsFieldsWorld;
use Tests\TestCase;

/**
 * The five WORDS of a capability level, written on the Levels screen and read everywhere else (Master Setup slice 2 of the Capability scale, the owner's answers D18 and D33, 23 Dec 2026),
 * through the REAL routes with REAL tokens on in-memory tables.
 *
 * Pinned, and why:
 *  - nothing reworded: every result screen shows the ONE default set (Awareness, Working Knowledge, Applied Expertise, Advanced Practice, Strategic Leadership), the numbers are today's;
 *  - level 5 reworded on the Levels screen (the real PUT): the next result answer carries the new word on level 5 and only there, for that organisation only, and the review screen and the
 *    quiz generator say the same;
 *  - the scale is FIXED at five levels in the API as well as on the screen: a level cannot be added or removed (one plain sentence, 422, nothing written), the gate still comes first, another
 *    organisation's level is not found, and rewording and the routes for a SKILL level behave as before;
 *  - the reader gives the words the Levels screen shows for the same rows (two rows of a level, a blank word, a removed row, a hidden sixth level, a row of a skill);
 *  - the sentences that name a level (a task cannot be evidence for level 5) say the organisation's word.
 * Organisations: 11 (A, the one that rewords) and 12 (B, which never does); 13 (C) has only rows that belong to a skill.
 */
class ProficiencyWordsReadersTest extends TestCase
{
    use BuildsFieldsWorld;

    /** The screen the host's own `capgate:<link>@<verb>` middleware asks about (routes/api.php: the three level routes are @add, @edit and @delete of it). */
    private const LINK = '/module/capability-intelligence/competency-framework';

    private const MENU = 560;

    private const TEST_ID = 8;

    private const FIXED = 'The scale is fixed at 1 to 5. A level can be reworded, not added or removed.';

    /** @var array<int, int> level => the id of organisation A's generic row, as made in setUp */
    private array $rowsOfA = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::create('s_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->text('description')->nullable();
            $t->string('proficiency_type')->nullable();
            $t->text('type_description')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        // the four descriptor tables the Levels screen's read also answers (the screen's own route reads them beside the scale)
        foreach (['s_proficiency_knowledge', 's_proficiency_ability', 's_proficiency_attitude', 's_proficiency_behaviour'] as $table) {
            Schema::create($table, function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id')->nullable();
                $t->string('level')->nullable();
                $t->text('descriptor')->nullable();
                $t->text('indicators')->nullable();
            });
        }
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('action');
            $t->text('description')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name')->nullable();
            $t->text('changes')->nullable();
            $t->timestamps();
        });
        $this->assessmentTables();

        DB::table('tblmenumaster_g2g')->insert(['id' => self::MENU, 'menu_name' => 'Frameworks & Requirements', 'access_link' => self::LINK, 'status' => 1]);
        Cache::flush();

        // organisation A has the scale as dev has it: the five default words and the hidden sixth; B and C have nothing of the kind
        foreach ([1 => 'Awareness', 2 => 'Working Knowledge', 3 => 'Applied Expertise', 4 => 'Advanced Practice', 5 => 'Strategic Leadership', 6 => 'Ecosystem Influence'] as $level => $word) {
            $this->rowsOfA[$level] = $this->level(self::A, $level, $word, ['description' => 'About ' . $word]);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    // ── the world ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The tables the employee's own result and the review screen read: one superset of the columns they touch. */
    private function assessmentTables(): void
    {
        Schema::create('competency_assessment_test', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('title')->nullable();
            $t->decimal('pass_percent', 5, 2)->nullable();
            $t->string('scope_type')->default('competency');
            $t->unsignedInteger('time_limit_minutes')->nullable();
        });
        Schema::create('competency_assessment_attempt', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('started_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->decimal('total_score', 8, 2)->nullable();
            $t->decimal('max_score', 8, 2)->nullable();
            $t->decimal('percent', 5, 2)->nullable();
            $t->unsignedSmallInteger('awaiting_review')->default(0);
            $t->string('status')->default('submitted');
            $t->timestamps();
        });
        Schema::create('competency_assessment_question', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('test_id');
            $t->text('question_text');
            $t->string('format');
            $t->decimal('max_score', 5, 2);
            $t->string('cited_item_label')->nullable();
            $t->string('cited_kasba_type')->nullable();
            $t->string('cited_competency_name')->nullable();
            $t->unsignedSmallInteger('sort_order')->default(0);
        });
        Schema::create('competency_assessment_response', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('question_id');
            $t->unsignedBigInteger('user_id');
            $t->decimal('score', 5, 2)->nullable();
            $t->string('scored_by')->nullable();
            $t->timestamp('answered_at')->nullable();
        });
        Schema::create('competency_assessment_rating_proposal', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('attempt_id');
            $t->unsignedBigInteger('test_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('subject_type', 20)->default('employee');
            $t->string('kasba_type', 20)->nullable();
            $t->string('item_label')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedSmallInteger('questions')->default(0);
            $t->decimal('scored_percent', 5, 2)->nullable();
            $t->unsignedTinyInteger('proposed_rating')->nullable();
            $t->unsignedTinyInteger('current_rating')->nullable();
            $t->string('status', 20)->default('pending');
            $t->timestamp('decided_at')->nullable();
        });
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
        });
        // MySQL's CONCAT_WS (the review screen's name column) is not in this sqlite: teach it the same behaviour, NULLs skipped
        DB::connection()->getPdo()->sqliteCreateFunction('concat_ws', static fn (?string $separator, ?string ...$parts): string => implode((string) $separator, array_filter($parts, static fn (?string $p): bool => $p !== null)), -1);
    }

    /**
     * One row of an organisation's generic scale (no skill) or, with `skill_id` in `$over`, of a skill.
     *
     * @param  array<string, mixed>  $over
     */
    private function level(?int $org, int|string $level, ?string $word, array $over = []): int
    {
        return (int) DB::table('s_proficiency_levels')->insertGetId($over + [
            'skill_id' => null, 'proficiency_level' => 'Level ' . $level, 'proficiency_type' => (string) $level, 'type_description' => $word, 'sub_institute_id' => $org,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** An administrator the way the seeded matrix leaves one: all four rights on the Levels screen's menu row. @return array{id: int, profile: int, h: array<string, string>} */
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

    /** A call to the Levels screen's API as a person. @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    private function studio(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, '/api/competency/studio/proficiency-scale' . $path, $body);
    }

    /** An employee of an organisation who has submitted a test, and what their own result answers (the bands every result screen is shown). @return array<string, array{min: float, label: string}> */
    private function resultBands(int $org): array
    {
        $employee = $this->person('employee', [], $org);
        DB::table('competency_assessment_test')->insertOrIgnore(['id' => self::TEST_ID + $org, 'sub_institute_id' => $org, 'title' => 'Scale test', 'pass_percent' => 60]);
        DB::table('competency_assessment_attempt')->insert([
            'sub_institute_id' => $org, 'test_id' => self::TEST_ID + $org, 'user_id' => $employee['id'], 'submitted_at' => '2026-12-10 10:15:00', 'percent' => 75, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->withHeaders($employee['h'])->getJson('/api/competency/ai-assessment/my-result?test_id=' . (self::TEST_ID + $org));
        $response->assertOk();

        return $response->json('data.bands');
    }

    /** @param  array<string, array{min: float, label: string}>  $bands  @return list<string> the label of each level, 5 to 1 */
    private function labels(array $bands): array
    {
        return array_values(array_map(static fn (array $band): string => $band['label'], $bands));
    }

    private const DEFAULT_LABELS = [
        'Strategic Leadership - near-complete mastery',
        'Advanced Practice - solid working command',
        'Applied Expertise - dependable on routine work',
        'Working Knowledge - has the foundations',
        'Awareness - aware of it, not yet able',
    ];

    // ── what the result screens show ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_reworded_the_result_shows_the_one_default_set_with_todays_numbers(): void
    {
        $bands = $this->resultBands(self::A);

        $this->assertSame([5, 4, 3, 2, 1], array_keys($bands));
        $this->assertSame(self::DEFAULT_LABELS, $this->labels($bands));
        $this->assertSame([90, 75, 60, 40, 0], array_map(static fn (array $band): int => (int) $band['min'], array_values($bands)));
        $this->assertSame(self::DEFAULT_LABELS, $this->labels($this->resultBands(self::B)), 'an organisation with no row of its own shows the same default set');
    }

    public function test_rewording_level_5_on_the_levels_screen_shows_on_the_next_result_for_that_organisation_only(): void
    {
        $admin = $this->administrator(self::A);
        $this->assertSame(self::DEFAULT_LABELS, $this->labels($this->resultBands(self::A)));

        $this->studio('PUT', '/' . $this->rowsOfA[5], $admin, ['name' => 'Principal', 'description' => 'Sets the standard for others'])
            ->assertOk()
            ->assertJsonPath('message', 'Level updated successfully');

        $mine = $this->resultBands(self::A);
        $this->assertSame('Principal - near-complete mastery', $mine['5']['label'], 'the new word, then what the band means');
        $this->assertSame(array_slice(self::DEFAULT_LABELS, 1), array_slice($this->labels($mine), 1), 'the other four levels keep the default words');
        $this->assertSame(90.0, (float) $mine['5']['min'], 'a word is display only: the numbers do not move');
        $this->assertSame(self::DEFAULT_LABELS, $this->labels($this->resultBands(self::B)), 'another organisation shows its own, which is the default set');
    }

    public function test_the_word_of_the_label_is_everything_before_its_last_separator_even_when_the_organisation_wrote_one(): void
    {
        $admin = $this->administrator(self::A);
        $this->studio('PUT', '/' . $this->rowsOfA[4], $admin, ['name' => 'Level 4 - Senior'])->assertOk();

        $label = $this->resultBands(self::A)['4']['label'];

        $this->assertSame('Level 4 - Senior - solid working command', $label);
        $this->assertSame('Level 4 - Senior', substr($label, 0, (int) strrpos($label, ' - ')), 'the meaning never contains the separator, so the last one splits the label');
    }

    public function test_a_word_the_screen_cannot_use_falls_back_to_the_default_on_the_result_too(): void
    {
        DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[3])->update(['type_description' => '   ']);
        DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[2])->update(['deleted_at' => now()]);
        DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[1])->update(['type_description' => '  Novice ']);

        $labels = $this->labels($this->resultBands(self::A));

        $this->assertSame('Applied Expertise - dependable on routine work', $labels[2], 'a blank word');
        $this->assertSame('Working Knowledge - has the foundations', $labels[3], 'a removed row');
        $this->assertSame('Novice - aware of it, not yet able', $labels[4], 'outer spaces are tidied when read');
    }

    public function test_the_review_screen_and_the_quiz_generator_say_the_same_words_as_the_result(): void
    {
        $admin = $this->administrator(self::A);
        $this->studio('PUT', '/' . $this->rowsOfA[5], $admin, ['name' => 'Principal'])->assertOk();

        $review = $this->withHeaders($admin['h'])->getJson('/api/competency/ai-assessment/proposals');
        $review->assertOk();
        $viaGenerator = (new CourseQuizGenerator($this->createMock(DeepSeekService::class)))->bands(self::A);

        $expected = $this->labels($this->resultBands(self::A));
        $this->assertSame('Principal - near-complete mastery', $expected[0]);
        $this->assertSame($expected, $this->labels($review->json('bands')), 'the review screen');
        $this->assertSame($expected, $this->labels($viaGenerator), 'the quiz generator');
        $this->assertSame($expected, $this->labels(app(AssessmentScoringService::class)->publishedBands(self::A)));
        $this->assertSame(self::DEFAULT_LABELS, $this->labels(app(AssessmentScoringService::class)->publishedBands(self::B)), 'and organisation B has its own');
        $this->assertSame(self::DEFAULT_LABELS, $this->labels((new CourseQuizGenerator($this->createMock(DeepSeekService::class)))->bands()), 'with no organisation: the constant, which is the default set');
    }

    // ── the reader and the Levels screen agree ───────────────────────────────────────────────────────────────────────────────────

    /** What the Levels screen shows for each of the five levels, worked out from the answer of its own route the way the screen does (`engineScale` of the front end). @return array<int, string> */
    private function whatTheScreenShows(array $as): array
    {
        $rows = $this->studio('GET', '', $as)->assertOk()->json('data.levels');
        $shown = [];
        foreach (ProficiencyWords::LEVELS as $level) {
            $first = null;
            foreach ($rows as $row) {
                if ((int) $row['level'] === $level) {
                    $first = $row;
                    break;
                }
            }
            $name = trim((string) ($first['name'] ?? ''));
            $shown[$level] = $name !== '' ? $name : ProficiencyWords::DEFAULTS[$level];
        }

        return $shown;
    }

    public function test_the_words_are_the_ones_the_levels_screen_shows_for_the_same_rows_however_messy(): void
    {
        $admin = $this->administrator(self::A);
        // level 3 has a second row, level 4's first row is blank and its second is not, level 2's row was removed, a skill has a row, level 5 is reworded with outer spaces
        $this->level(self::A, 3, 'Second row of level 3');
        DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[4])->update(['type_description' => '   ']);
        $this->level(self::A, 4, 'Second row of level 4');
        DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[2])->update(['deleted_at' => now()]);
        $this->level(self::A, 2, 'Live row of level 2', ['skill_id' => 90]);
        DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[5])->update(['type_description' => '  Principal  ']);
        $this->level(self::B, 5, 'Another organisation');
        $this->level(null, 1, 'The platform');

        $reader = (new ProficiencyWords())->words(self::A);

        $this->assertSame($this->whatTheScreenShows($admin), $reader);
        $this->assertSame([1 => 'Awareness', 2 => 'Working Knowledge', 3 => 'Applied Expertise', 4 => 'Advanced Practice', 5 => 'Principal'], $reader);
    }

    public function test_the_one_difference_is_the_screens_fall_back_to_any_row_which_the_words_do_not_copy(): void
    {
        // an organisation whose only rows belong to skills: the screen's route answers with them (it always did), but they are not the names of the levels of the scale
        $this->level(self::C, 3, 'Autonomy', ['skill_id' => 41]);
        $this->level(self::C, 5, 'Influence', ['skill_id' => 41]);
        $admin = $this->administrator(self::C);

        $this->assertSame(['Autonomy', 'Influence'], array_column($this->studio('GET', '', $admin)->assertOk()->json('data.levels'), 'name'), 'the route is unchanged');
        $this->assertSame(ProficiencyWords::DEFAULTS, (new ProficiencyWords())->words(self::C));
        $this->assertSame(self::DEFAULT_LABELS, $this->labels($this->resultBands(self::C)));
    }

    // ── the scale is fixed at five levels ────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_level_cannot_be_added_through_the_api_and_nothing_is_written(): void
    {
        $admin = $this->administrator(self::A);
        $rows = DB::table('s_proficiency_levels')->count();

        $this->studio('POST', '', $admin, ['name' => 'Seventh', 'description' => 'More', 'level' => 7])
            ->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => self::FIXED]);
        $this->studio('POST', '', $admin, ['name' => 'Next free number'])->assertStatus(422)->assertJsonPath('message', self::FIXED);
        $this->studio('POST', '', $admin, [])->assertStatus(422)->assertJsonPath('message', self::FIXED);

        $this->assertSame($rows, DB::table('s_proficiency_levels')->count());
        $this->assertSame(0, DB::table('s_competency_activity_log')->count(), 'no "added a level" is recorded either');
    }

    public function test_a_level_of_the_scale_cannot_be_removed_through_the_api_and_nothing_is_written(): void
    {
        $admin = $this->administrator(self::A);

        foreach ([3, 6] as $level) {   // the hidden sixth is kept on purpose too
            $this->studio('DELETE', '/' . $this->rowsOfA[$level], $admin)->assertStatus(422)->assertExactJson(['status' => 0, 'message' => self::FIXED]);
            $this->assertNull(DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[$level])->value('deleted_at'), "level {$level} is still there");
        }
        $this->assertSame(0, DB::table('s_competency_activity_log')->count());
        $this->assertSame(self::DEFAULT_LABELS, $this->labels($this->resultBands(self::A)), 'and the screens still show the five words');
    }

    public function test_the_gate_still_comes_first_and_another_organisations_level_is_not_found(): void
    {
        $viewer = $this->person('hr_manager', [], self::A);
        $this->grant($viewer, self::A, ['view']);

        // a person who may only look is refused by the host's own lock, before the controller says anything about the scale
        $this->studio('POST', '', $viewer, ['name' => 'Seventh'])->assertStatus(403);
        $this->studio('DELETE', '/' . $this->rowsOfA[3], $viewer)->assertStatus(403);
        $this->studio('PUT', '/' . $this->rowsOfA[3], $viewer, ['name' => 'Sneaky'])->assertStatus(403);
        $this->assertSame('Applied Expertise', DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[3])->value('type_description'));

        // an administrator of ANOTHER organisation: the level is not theirs, so it is not found (and not "fixed": nothing is said about a scale that is not theirs)
        $other = $this->administrator(self::B);
        $this->studio('DELETE', '/' . $this->rowsOfA[3], $other)->assertStatus(404)->assertJsonPath('message', 'Level not found');
        $this->studio('PUT', '/' . $this->rowsOfA[3], $other, ['name' => 'Sneaky'])->assertStatus(404);
        $this->assertSame('Applied Expertise', DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[3])->value('type_description'));
    }

    public function test_rewording_still_works_and_is_recorded_and_keeps_the_number_and_the_label_of_the_level(): void
    {
        $admin = $this->administrator(self::A);

        $this->studio('PUT', '/' . $this->rowsOfA[3], $admin, ['name' => 'Practitioner', 'description' => 'Works alone'])->assertOk()->assertJsonPath('message', 'Level updated successfully');

        $row = DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[3])->first();
        $this->assertSame(['Practitioner', 'Works alone', '3', 'Level 3'], [$row->type_description, $row->description, $row->proficiency_type, $row->proficiency_level]);
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('action', 'updated_proficiency_level')->count());
        $this->assertSame('Practitioner', $this->whatTheScreenShows($admin)[3]);
        $this->assertSame('Practitioner', (new ProficiencyWords())->word(self::A, 3));

        // the screen's own read of the scale is the same answer as before: five levels and the hidden sixth, the first row of a level first
        $levels = $this->studio('GET', '', $admin)->assertOk()->json('data.levels');
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($levels, 'level'));
        $this->assertSame('Practitioner', $levels[2]['name']);
    }

    public function test_a_route_for_a_level_of_a_skill_behaves_as_it_did(): void
    {
        $admin = $this->administrator(self::A);
        $skillRow = $this->level(self::A, 2, 'Skill word', ['skill_id' => 90]);

        $this->studio('PUT', '/' . $skillRow, $admin, ['name' => 'Skill reworded'])->assertOk();
        $this->assertSame('Skill reworded', DB::table('s_proficiency_levels')->where('id', $skillRow)->value('type_description'));

        $this->studio('DELETE', '/' . $skillRow, $admin)->assertOk()->assertJsonPath('message', 'Level deleted successfully');
        $this->assertNotNull(DB::table('s_proficiency_levels')->where('id', $skillRow)->value('deleted_at'), 'removed, as before');
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('action', 'deleted_proficiency_level')->count());
        $this->assertNull(DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[2])->value('deleted_at'), 'the organisation\'s own level 2 was never touched');

        $this->assertSame(ProficiencyWords::DEFAULTS, (new ProficiencyWords())->words(self::A), 'and none of it changed a word of the scale');
    }

    public function test_no_route_of_the_scale_was_added_or_taken_away_and_the_three_writes_keep_their_lock(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/competency/studio/proficiency-scale'));

        $this->assertSame([
            'DELETE api/competency/studio/proficiency-scale/{id}',
            'GET api/competency/studio/proficiency-scale',
            'POST api/competency/studio/proficiency-scale',
            'PUT api/competency/studio/proficiency-scale/{id}',
        ], $routes->map(fn ($route) => implode('|', array_diff($route->methods(), ['HEAD'])) . ' ' . $route->uri())->sort()->values()->all());

        $locks = [];
        foreach ($routes as $route) {
            $locks[implode('|', array_diff($route->methods(), ['HEAD']))] = array_values(array_filter($route->gatherMiddleware(), fn ($name) => is_string($name) && str_starts_with($name, 'capgate:')));
        }
        $this->assertSame([
            'GET' => [],
            'POST' => ['capgate:' . self::LINK . '@add'],
            'PUT' => ['capgate:' . self::LINK . '@edit'],
            'DELETE' => ['capgate:' . self::LINK . '@delete'],
        ], $locks);
    }

    // ── the sentences ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_task_cannot_be_evidence_for_level_5_and_the_sentence_says_the_organisations_word_for_it(): void
    {
        Schema::create('task', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task_competency_link', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('level')->nullable();
            $t->string('origin', 12)->default('manual');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('task')->insert([['id' => 101, 'sub_institute_id' => self::A], ['id' => 102, 'sub_institute_id' => self::B]]);
        $links = new TaskCompetencyLinks();

        $default = $links->sync(self::A, 101, [['competency_id' => 5, 'level' => 5]], 1);
        $this->assertFalse($default['ok']);
        $this->assertSame('The level must be 1 to 4, or left empty. Level 5 (Strategic Leadership) is only ever set by a person, never by a task.', $default['errors'][0]);

        DB::table('s_proficiency_levels')->where('id', $this->rowsOfA[5])->update(['type_description' => 'Principal']);
        $reworded = $links->sync(self::A, 101, [['competency_id' => 5, 'level' => 5], ['competency_id' => 6, 'level' => 9]], 1);
        $this->assertSame('The level must be 1 to 4, or left empty. Level 5 (Principal) is only ever set by a person, never by a task.', $reworded['errors'][0]);
        $this->assertSame($reworded['errors'][0], $reworded['errors'][1], 'every level that is not 1 to 4 gets the one sentence');

        $other = $links->sync(self::B, 102, [['competency_id' => 5, 'level' => 5]], 1);
        $this->assertStringContainsString('Level 5 (Strategic Leadership)', $other['errors'][0], 'another organisation says its own word');
    }
}
