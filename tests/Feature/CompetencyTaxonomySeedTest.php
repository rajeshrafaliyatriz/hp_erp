<?php

namespace Tests\Feature;

use App\Services\Competency\CompetencyTaxonomy;
use App\Services\Competency\CompetencyTaxonomySeed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Starting the Competency Taxonomy from today's competency types (FO2; decisions DEC5 = A and DEC16 = A, 5 Dec 2026): `php artisan capability:taxonomy-seed`.
 *
 * Measured on live (SELECT, 5 Dec): the free-text `competency.competency_type` holds technical / Functional / clinical / leadership ..., a spelling pair "Behavior" + "behavioural" in organisation 3,
 * two blanks in organisation 6, and the marker "migrated" on 199 competencies of organisation 1 (a provenance marker, not a category). The owner decided: a two-level tree seeded from the types,
 * the "migrated" ones go to a visible "needs a category" queue, and spellings are merged ONLY after a dry run he can read.
 *
 * The REAL command and the REAL service run on in-memory tables (the taxonomy tables are built by the DRAFT migration itself). Organisation ids 7201 / 7202 are sentinels.
 *
 * What is pinned, and why:
 *  - the merge rule: capitals and spacing fold together; the one known spelling variant merges only when asked to (--case-only keeps it apart); "migrated" and blanks never become a group;
 *  - the proposal equals a hand-computed fixture (16 competencies: 3 groups, 3 categories, 10 filed, 6 in the queue);
 *  - a DRY RUN writes nothing and sends nothing but SELECT statements (the default, and the only thing the lead may run on live before the owner's go);
 *  - --apply creates the groups, one "General" category each, and the links; never touches the competency rows; never overwrites a competency that is already filed; running it again changes nothing;
 *  - the before-image is saved first, the audit row is written in the same transaction as the work, and --rollback removes exactly what the seed created but keeps what a person added since.
 */
class CompetencyTaxonomySeedTest extends TestCase
{
    private const T = 7201;

    private const OTHER = 7202;

    private const MIGRATION = '2027_01_10_090700_create_competency_taxonomy_tables.php';

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/taxonomy-seed-test-' . bin2hex(random_bytes(4));

        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('competency_type')->nullable();
            $t->string('criticality')->nullable();
            $t->string('status')->default('active');
            $t->string('approve_status')->nullable();
            $t->integer('version')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // 7 Dec 2026: competencies imported from skills are placed by the skill's own category
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type');
            $t->unsignedBigInteger('item_id');
            $t->string('item_label')->nullable();
            $t->integer('weight')->default(1);
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->bigIncrements('id');
            $t->string('category')->nullable();
        });
        Schema::create('s_competency_frameworks', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
        });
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
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    private function withTaxonomyTables(): void
    {
        $real = database_path('migrations/' . self::MIGRATION);
        $path = is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/I-fo2/migration-draft/' . self::MIGRATION);
        (require $path)->up();
    }

    /** @return array<string,list<int>> ids by the type text they were stored with */
    private function fixture(): array
    {
        $ids = [];
        $add = function (string $key, ?string $type, int $tenant = self::T, array $over = []) use (&$ids) {
            $ids[$key][] = (int) DB::table('competency')->insertGetId($over + [
                'sub_institute_id' => $tenant, 'code' => 'C' . (DB::table('competency')->count() + 1), 'name' => 'Competency ' . (DB::table('competency')->count() + 1),
                'competency_type' => $type, 'approve_status' => 'Approved', 'version' => 4, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00',
            ]);
        };
        foreach ([1, 2, 3] as $_) {
            $add('technical', 'technical');
        }
        $add('Technical', 'Technical');
        $add('Technical', '  Technical ');
        $add('archived', 'technical', self::T, ['approve_status' => 'Cancelled']);          // archived competencies are still competencies: they are filed too
        $add('Behavior', 'Behavior');
        $add('behavioural', 'behavioural');
        $add('behavioural', 'behavioural');
        $add('Soft Skills', 'Soft Skills');
        foreach ([1, 2, 3, 4] as $_) {
            $add('migrated', 'migrated');
        }
        $add('blank', null);
        $add('blank', '   ');
        $add('deleted', 'technical', self::T, ['deleted_at' => '2026-02-01 00:00:00']);    // a deleted competency counts for nothing
        $add('other', 'technical', self::OTHER);
        $add('other', 'technical', self::OTHER);
        $add('other', 'Clinical', self::OTHER);

        return $ids;
    }

    private function seedCommand(array $args)
    {
        return $this->artisan('capability:taxonomy-seed', array_merge(['--image-dir' => $this->imageDir], $args));
    }

    /** @return array<string,mixed> the plan of one group by its name */
    private function groupOf(array $plan, string $name): array
    {
        foreach ($plan['groups'] as $group) {
            if ($group['name'] === $name) {
                return $group;
            }
        }
        $this->fail("the plan has no group called {$name}: " . implode(', ', array_column($plan['groups'], 'name')));
    }

    private function imageFiles(string $kind): array
    {
        return glob($this->imageDir . '/taxonomy-seed-*-' . $kind . '.json') ?: [];
    }

    // ---------------------------------------------------------------- the merge rule (no database)

    public function test_the_merge_rule_folds_capitals_and_spacing_keeps_markers_and_blanks_out_and_merges_the_known_spelling_only_when_asked(): void
    {
        $this->assertSame('technical', CompetencyTaxonomySeed::fold('  TeChNiCal '));
        $this->assertSame('soft skills', CompetencyTaxonomySeed::fold("Soft \t  Skills"));
        $this->assertSame('', CompetencyTaxonomySeed::fold(null));

        $this->assertSame('technical', CompetencyTaxonomySeed::classify('Technical')['key']);
        $this->assertSame('technical', CompetencyTaxonomySeed::classify(' technical')['key'], 'capitals and outer spaces fold together');
        $this->assertFalse(CompetencyTaxonomySeed::classify('Technical')['spelling']);

        $behavior = CompetencyTaxonomySeed::classify('Behavior');
        $this->assertSame(['type', 'behavioural', true], [$behavior['kind'], $behavior['key'], $behavior['spelling']]);
        $this->assertSame('behavioural', CompetencyTaxonomySeed::classify('Behaviour')['key']);
        $this->assertSame('behavioural', CompetencyTaxonomySeed::classify('behavioural')['key']);
        $this->assertFalse(CompetencyTaxonomySeed::classify('behavioural')['spelling']);

        $apart = CompetencyTaxonomySeed::classify('Behavior', true);
        $this->assertSame(['behavior', false], [$apart['key'], $apart['spelling']], '--case-only: only capitals and spacing are merged');

        $this->assertSame('marker', CompetencyTaxonomySeed::classify('migrated')['kind']);
        $this->assertSame('marker', CompetencyTaxonomySeed::classify(' Migrated ')['kind']);
        $this->assertSame('blank', CompetencyTaxonomySeed::classify(null)['kind']);
        $this->assertSame('blank', CompetencyTaxonomySeed::classify("  \t ")['kind']);
    }

    // ---------------------------------------------------------------- the proposal

    public function test_the_proposal_equals_a_hand_computed_fixture_and_the_other_organisation_is_not_in_it(): void
    {
        $this->withTaxonomyTables();
        $ids = $this->fixture();

        $plan = CompetencyTaxonomySeed::plan(self::T);

        $this->assertSame(self::T, $plan['tenant']);
        $this->assertSame(16, $plan['competencies'], '6 technical + 3 behavioural + 1 soft skills + 4 migrated + 2 blank; the deleted one and the other organisation\'s are not counted');
        $this->assertSame(['Behavioural', 'Soft Skills', 'Technical'], array_column($plan['groups'], 'name'), 'sorted by name');

        $technical = $this->groupOf($plan, 'Technical');
        $this->assertSame(6, $technical['competencies'], '3 technical + 2 Technical + 1 archived');
        $this->assertSame('capitals', $technical['merge']);
        $this->assertSame([['text' => 'technical', 'count' => 4], ['text' => 'Technical', 'count' => 2]], $technical['spellings']);

        $behavioural = $this->groupOf($plan, 'Behavioural');
        $this->assertSame(3, $behavioural['competencies']);
        $this->assertSame('spelling', $behavioural['merge'], 'Behavior is a different spelling, not a different capital');
        $this->assertSame([['text' => 'behavioural', 'count' => 2], ['text' => 'Behavior', 'count' => 1]], $behavioural['spellings']);

        $soft = $this->groupOf($plan, 'Soft Skills');
        $this->assertSame([1, null], [$soft['competencies'], $soft['merge']], 'one spelling, kept as it was typed');

        $this->assertSame(['total' => 6, 'blank' => 2, 'markers' => ['migrated' => 4]], $plan['queue']);
        $this->assertSame(['groups_to_create' => 3, 'categories_to_create' => 3, 'to_file' => 10, 'already_filed' => 0], $plan['totals']);
        $this->assertSame(CompetencyTaxonomySeed::DEFAULT_CATEGORY, 'General');

        $this->assertEqualsCanonicalizing(array_merge($ids['technical'], $ids['Technical'], $ids['archived']), $technical['competency_ids']);
        $this->assertNotContains($ids['deleted'][0], $technical['competency_ids']);
        foreach ($plan['groups'] as $group) {
            $this->assertNotContains($ids['other'][0], $group['competency_ids']);
        }
    }

    public function test_case_only_keeps_the_two_spellings_apart(): void
    {
        $this->withTaxonomyTables();
        $this->fixture();

        $plan = CompetencyTaxonomySeed::plan(self::T, true);

        $this->assertSame(['Behavior', 'Behavioural', 'Soft Skills', 'Technical'], array_column($plan['groups'], 'name'));
        $this->assertSame(1, $this->groupOf($plan, 'Behavior')['competencies']);
        $this->assertSame(2, $this->groupOf($plan, 'Behavioural')['competencies']);
        $this->assertNull($this->groupOf($plan, 'Behavioural')['merge']);
        $this->assertSame('capitals', $this->groupOf($plan, 'Technical')['merge'], 'capitals are merged either way');
    }

    // ---------------------------------------------------------------- the dry run

    public function test_a_dry_run_is_the_default_writes_nothing_and_sends_only_select_statements(): void
    {
        $this->withTaxonomyTables();
        $this->fixture();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower(ltrim($query->sql));
        });
        $before = [DB::table('competency')->count(), DB::table('competency_taxonomy')->count(), DB::table('competency_taxonomy_link')->count(), DB::table('s_competency_activity_log')->count()];
        $statements = [];

        // The text itself is read from the captured output: several of these phrases sit on ONE line, and the console test helper lets only the first matching expectation fire.
        $exit = Artisan::call('capability:taxonomy-seed', ['--image-dir' => $this->imageDir, '--tenant' => '7201,7202']);
        $text = Artisan::output();
        $this->assertSame(0, $exit);
        foreach ([
            'DRY RUN (nothing is written)',
            'Organisation 7201 - 16 competencies (not deleted)',
            'Technical    6 competencies  [merged: capitals]  "technical" x4 + "Technical" x2',
            'Behavioural  3 competencies  [merged: different spelling]  "behavioural" x2 + "Behavior" x1',
            'Soft Skills  1 competency',
            'Needs a category (they stay in the queue; nothing is guessed): 6',
            '"migrated" says how they were imported, not what they are: 4',
            'no category recorded: 2',
            'a run would create 3 groups and 3 categories and file 10 competencies; 0 already filed.',
            'Organisation 7202',
            'Nothing was written.',
        ] as $line) {
            $this->assertStringContainsString($line, $text);
        }

        $this->assertSame($before, [DB::table('competency')->count(), DB::table('competency_taxonomy')->count(), DB::table('competency_taxonomy_link')->count(), DB::table('s_competency_activity_log')->count()]);
        $this->assertNotEmpty($statements, 'it did read');
        foreach ($statements as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^(insert|update|delete|replace|create|alter|drop|truncate)\b/', $sql, "a dry run sent: {$sql}");
        }
        $this->assertSame([], $this->imageFiles('before'), 'a dry run saves no before-image');
        $this->assertFalse(is_dir($this->imageDir));
    }

    public function test_a_dry_run_before_the_migration_still_reads_and_says_the_tables_are_not_there_yet(): void
    {
        $this->fixture();

        $this->seedCommand(['--tenant' => '7201'])
            ->expectsOutputToContain('are not on this connection yet')
            ->expectsOutputToContain('a run would create 3 groups and 3 categories and file 10 competencies')
            ->assertExitCode(0);
    }

    public function test_all_organisations_can_be_read_but_never_applied_and_bad_arguments_are_refused(): void
    {
        $this->withTaxonomyTables();
        $this->fixture();

        $this->seedCommand(['--all' => true])->expectsOutputToContain('Organisation 7201')->expectsOutputToContain('Organisation 7202')->assertExitCode(0);
        $this->seedCommand(['--all' => true, '--apply' => true])->expectsOutputToContain('--all is a dry run only')->assertExitCode(2);
        $this->seedCommand(['--apply' => true])->assertExitCode(2);
        $this->seedCommand(['--tenant' => 'six'])->assertExitCode(2);
        $this->seedCommand(['--tenant' => '7201', '--connection' => 'no-such-connection'])->expectsOutputToContain('no database connection named')->assertExitCode(2);

        $this->assertSame(0, DB::table('competency_taxonomy')->count());
        $this->assertSame(0, DB::table('competency_taxonomy_link')->count());
    }

    // ---------------------------------------------------------------- apply

    public function test_apply_creates_the_groups_one_general_category_each_and_files_the_competencies_without_touching_them(): void
    {
        $this->withTaxonomyTables();
        $ids = $this->fixture();
        $before = DB::table('competency')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->seedCommand(['--tenant' => '7201', '--apply' => true])->expectsOutputToContain('DONE')->assertExitCode(0);

        // post then read, through the same service the screen uses
        $tree = CompetencyTaxonomy::tree(self::T);
        $this->assertSame(['Behavioural', 'Soft Skills', 'Technical'], array_column($tree, 'name'));
        foreach ($tree as $group) {
            $this->assertSame(['General'], array_column($group['categories'], 'name'), 'one starting category in each group');
        }
        $counts = array_column($tree, 'competencies', 'name');
        $this->assertSame(['Behavioural' => 3, 'Soft Skills' => 1, 'Technical' => 6], $counts);
        $this->assertSame(6, CompetencyTaxonomy::needsCategoryCount(self::T), 'the 4 migrated and the 2 blank are the queue');

        $filed = CompetencyTaxonomy::assignmentsFor(self::T, array_merge($ids['technical'], $ids['archived']));
        $this->assertCount(4, $filed);
        $this->assertSame('Technical', $filed[0]['group']);
        $this->assertSame('General', $filed[0]['category']);
        $this->assertSame([], CompetencyTaxonomy::assignmentsFor(self::T, $ids['migrated']), 'a provenance marker is never guessed into a category');
        $this->assertSame([], CompetencyTaxonomy::assignmentsFor(self::T, $ids['blank']));
        $this->assertSame([], CompetencyTaxonomy::assignmentsFor(self::T, $ids['deleted']));

        $this->assertSame($before, DB::table('competency')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'not one competency row changed: the old text, the approval state and the version stay');
        $this->assertSame(0, DB::table('competency_taxonomy')->where('sub_institute_id', self::OTHER)->count(), 'the other organisation was not named');

        $audit = DB::table('s_competency_activity_log')->where('action', 'created_competency_taxonomy')->get();
        $this->assertCount(1, $audit, 'one audit row for the whole start of the organisation\'s taxonomy');
        $this->assertSame(self::T, (int) $audit[0]->sub_institute_id);
        $this->assertStringContainsString('3 groups', $audit[0]->description);
        $this->assertStringContainsString('10 competencies', $audit[0]->description);
    }

    public function test_apply_with_case_only_files_behavior_in_a_group_of_its_own(): void
    {
        $this->withTaxonomyTables();
        $this->fixture();

        $this->seedCommand(['--tenant' => '7201', '--apply' => true, '--case-only' => true])->assertExitCode(0);

        $names = array_column(CompetencyTaxonomy::tree(self::T), 'name');
        $this->assertSame(['Behavior', 'Behavioural', 'Soft Skills', 'Technical'], $names);
    }

    public function test_a_second_run_changes_nothing_and_a_competency_that_is_already_filed_is_never_moved(): void
    {
        $this->withTaxonomyTables();
        $ids = $this->fixture();
        $hand = (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => 0, 'name' => 'Hand made', 'created_at' => now(), 'updated_at' => now()]);
        $handCategory = (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => $hand, 'name' => 'Mine', 'created_at' => now(), 'updated_at' => now()]);
        $moved = $ids['technical'][0];
        DB::table('competency_taxonomy_link')->insert(['sub_institute_id' => self::T, 'competency_id' => $moved, 'taxonomy_id' => $handCategory, 'created_at' => now(), 'updated_at' => now()]);

        $this->seedCommand(['--tenant' => '7201', '--apply' => true])->expectsOutputToContain('DONE')->assertExitCode(0);

        $this->assertSame($handCategory, (int) DB::table('competency_taxonomy_link')->where('competency_id', $moved)->value('taxonomy_id'), 'a competency a person already filed stays where they put it');
        $this->assertSame(9, DB::table('competency_taxonomy_link')->where('taxonomy_id', '!=', $handCategory)->count(), 'the other 9 of the 10 were filed');

        $nodes = DB::table('competency_taxonomy')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $links = DB::table('competency_taxonomy_link')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $audit = DB::table('s_competency_activity_log')->count();

        $this->seedCommand(['--tenant' => '7201', '--apply' => true])->expectsOutputToContain('Nothing to do')->assertExitCode(0);

        $this->assertSame($nodes, DB::table('competency_taxonomy')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($links, DB::table('competency_taxonomy_link')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($audit, DB::table('s_competency_activity_log')->count(), 'a run that does nothing leaves no audit row');
    }

    public function test_an_existing_group_and_category_are_reused_by_name_ignoring_capitals(): void
    {
        $this->withTaxonomyTables();
        $ids = $this->fixture();
        $group = (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => 0, 'name' => 'TECHNICAL', 'created_at' => now(), 'updated_at' => now()]);
        $general = (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => $group, 'name' => 'general', 'created_at' => now(), 'updated_at' => now()]);

        $plan = CompetencyTaxonomySeed::plan(self::T);
        $this->assertTrue($this->groupOf($plan, 'Technical')['group_exists']);
        $this->assertTrue($this->groupOf($plan, 'Technical')['category_exists']);
        $this->assertSame(['groups_to_create' => 2, 'categories_to_create' => 2, 'to_file' => 10, 'already_filed' => 0], $plan['totals']);

        $this->seedCommand(['--tenant' => '7201', '--apply' => true])->assertExitCode(0);

        $this->assertSame(1, DB::table('competency_taxonomy')->where('sub_institute_id', self::T)->whereRaw('LOWER(name) = ?', ['technical'])->count(), 'no second "Technical"');
        $this->assertSame(6, DB::table('competency_taxonomy_link')->where('taxonomy_id', $general)->count());
        $this->assertSame('TECHNICAL', DB::table('competency_taxonomy')->where('id', $group)->value('name'), 'what a person typed is not renamed');
        $this->assertNotEmpty($ids);
    }

    // ---------------------------------------------------------------- before-image, summary, rollback

    public function test_apply_saves_a_before_image_first_and_a_summary_and_rollback_removes_exactly_what_the_seed_created(): void
    {
        $this->withTaxonomyTables();
        $ids = $this->fixture();
        $groupX = (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => 0, 'name' => 'Existing group', 'created_at' => now(), 'updated_at' => now()]);

        $this->seedCommand(['--tenant' => '7201', '--apply' => true])->assertExitCode(0);

        $before = $this->imageFiles('before');
        $summary = $this->imageFiles('summary');
        $this->assertCount(1, $before);
        $this->assertCount(1, $summary);
        $image = json_decode((string) file_get_contents($before[0]), true);
        $this->assertSame('capability-taxonomy-seed/1', $image['format']);
        $this->assertSame('before-image', $image['kind']);
        $this->assertSame([$groupX], array_column($image['nodes'], 'id'), 'the image holds what was there before: one hand-made group, no links');
        $this->assertSame([], $image['links']);
        $done = json_decode((string) file_get_contents($summary[0]), true);
        $this->assertSame('summary', $done['kind']);
        $this->assertStringContainsString('--rollback=', $done['undo']);
        $this->assertCount(6, $done['tenants'][self::T]['created_nodes'], '3 groups + 3 categories');
        $this->assertCount(10, $done['tenants'][self::T]['created_links']);

        // a person works in the tree afterwards: files one more competency under Technical > General
        $technicalGeneral = DB::table('competency_taxonomy as c')->join('competency_taxonomy as g', 'g.id', '=', 'c.parent_id')->where('g.name', 'Technical')->where('c.name', 'General')->value('c.id');
        DB::table('competency_taxonomy_link')->insert(['sub_institute_id' => self::T, 'competency_id' => $ids['blank'][0], 'taxonomy_id' => $technicalGeneral, 'created_at' => now(), 'updated_at' => now()]);

        // dry run of the rollback shows and writes nothing
        $links = DB::table('competency_taxonomy_link')->count();
        $this->seedCommand(['--rollback' => $summary[0]])->expectsOutputToContain('Nothing was written')->assertExitCode(0);
        $this->assertSame($links, DB::table('competency_taxonomy_link')->count());

        $this->seedCommand(['--rollback' => $summary[0], '--apply' => true])->expectsOutputToContain('DONE')->assertExitCode(0);

        $left = DB::table('competency_taxonomy')->where('sub_institute_id', self::T)->orderBy('name')->pluck('name')->all();
        $this->assertSame(['Existing group', 'General', 'Technical'], $left, 'the hand-made group stays, and so does Technical > General: a person filed a competency there after the seed');
        $this->assertSame([$ids['blank'][0]], DB::table('competency_taxonomy_link')->pluck('competency_id')->all(), 'only the seed\'s own links went; the one a person made stays');
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('action', 'deleted_competency_taxonomy')->count(), 'the rollback is audited too');
    }

    public function test_a_failure_inside_one_organisation_leaves_nothing_of_it_behind(): void
    {
        $this->withTaxonomyTables();
        $this->fixture();
        Schema::drop('s_competency_activity_log');

        $this->seedCommand(['--tenant' => '7201', '--apply' => true])->expectsOutputToContain('FAILED')->assertExitCode(1);

        $this->assertSame(0, DB::table('competency_taxonomy')->count(), 'the audit row could not be written, so the whole organisation was taken back');
        $this->assertSame(0, DB::table('competency_taxonomy_link')->count());
        $this->assertSame([], $this->imageFiles('summary'), 'nothing was created, so there is nothing to undo');
    }

    public function test_apply_is_refused_while_the_tables_are_not_there_and_writes_nothing(): void
    {
        $this->fixture();

        $this->seedCommand(['--tenant' => '7201', '--apply' => true])->expectsOutputToContain('migration')->assertExitCode(2);

        $this->assertFalse(Schema::hasTable('competency_taxonomy'));
        $this->assertSame([], $this->imageFiles('before'));
    }

    public function test_a_rollback_file_that_is_not_a_summary_of_this_command_is_refused(): void
    {
        $this->withTaxonomyTables();
        if (! is_dir($this->imageDir)) {
            mkdir($this->imageDir, 0775, true);
        }
        $stranger = $this->imageDir . '/something.json';
        file_put_contents($stranger, json_encode(['format' => 'other', 'kind' => 'summary']));

        $this->seedCommand(['--rollback' => $stranger, '--apply' => true])->expectsOutputToContain('is not a summary written by this command')->assertExitCode(2);
        $this->seedCommand(['--rollback' => $this->imageDir . '/missing.json', '--apply' => true])->expectsOutputToContain('is not a summary written by this command')->assertExitCode(2);
    }

    // ---------------------------------------------------------------- 7 Dec 2026: competencies imported from skills are placed by the skill's own category

    /** @return array<string,int> competency ids by label */
    private function importedFromSkills(): array
    {
        $skill = fn (string $category) => (int) DB::table('s_users_skills')->insertGetId(['category' => $category]);
        $make = function (string $label, ?string $type, array $categories, int $tenant = self::T) use ($skill) {
            $id = (int) DB::table('competency')->insertGetId([
                'sub_institute_id' => $tenant, 'code' => 'S-' . $label, 'name' => 'Skill ' . $label, 'competency_type' => $type, 'approve_status' => null,
                'version' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
            ]);
            foreach ($categories as $category) {
                DB::table('competency_kasba_item')->insert([
                    'sub_institute_id' => $tenant, 'competency_id' => $id, 'kasba_type' => 'skill', 'item_id' => $skill($category), 'item_label' => 'x', 'weight' => 1,
                ]);
            }

            return $id;
        };

        return [
            'functional' => $make('functional', 'migrated', ['Functional Skills']),
            'technical'  => $make('technical', 'migrated', ['Technical Skills']),
            'digital'    => $make('digital', 'migrated', ['Digital & Data Skills']),
            'leadership' => $make('leadership', 'migrated', ['Leadership & Management Skills']),
            'compliance' => $make('compliance', 'migrated', ['Compliance & Regulatory Skills']),   // no standard group is an obvious match: stays in the queue
            'noitem'     => $make('noitem', 'migrated', []),                                          // nothing says what it is: stays in the queue
            'mixed'      => $make('mixed', 'migrated', ['Functional Skills', 'Technical Skills']),     // two different groups: not obvious: stays in the queue
            'typed'      => $make('typed', 'Clinical', ['Functional Skills']),                         // it HAS a type: the type wins, the skill category is not consulted
            'theirs'     => $make('theirs', 'migrated', ['Technical Skills'], self::OTHER),
        ];
    }

    public function test_an_imported_competency_is_placed_by_its_skills_category_only_where_the_match_is_direct_and_the_five_standard_groups_are_offered(): void
    {
        $this->withTaxonomyTables();
        $ids = $this->importedFromSkills();

        $plan = CompetencyTaxonomySeed::plan(self::T);

        $this->assertSame(['Behavioural', 'Clinical', 'Core', 'Functional', 'Leadership', 'Technical'], array_column($plan['groups'], 'name'), 'the five standard groups, all offered, plus the typed one');
        $this->assertSame([$ids['functional']], $this->groupOf($plan, 'Functional')['competency_ids']);
        $this->assertEqualsCanonicalizing([$ids['technical'], $ids['digital']], $this->groupOf($plan, 'Technical')['competency_ids'], 'Digital & Data Skills are technical skills');
        $this->assertSame([$ids['leadership']], $this->groupOf($plan, 'Leadership')['competency_ids']);
        $this->assertSame([$ids['typed']], $this->groupOf($plan, 'Clinical')['competency_ids'], 'a competency that has a type keeps it');
        $this->assertSame([], $this->groupOf($plan, 'Core')['competency_ids']);
        $this->assertSame([], $this->groupOf($plan, 'Behavioural')['competency_ids']);
        $this->assertSame(3, $plan['queue']['total'], 'compliance, the one with no skill item and the mixed one are not guessed');
        $this->assertSame(['migrated' => 3], $plan['queue']['markers']);
    }

    public function test_the_standard_groups_are_not_offered_to_an_organisation_with_no_imported_competencies(): void
    {
        $this->withTaxonomyTables();
        $this->fixture();

        $names = array_column(CompetencyTaxonomySeed::plan(self::OTHER)['groups'], 'name');

        $this->assertSame(['Clinical', 'Technical'], $names, 'only its own types: the five standard groups appear only where competencies were imported from skills');
    }

    public function test_apply_creates_the_five_groups_files_only_the_direct_matches_and_a_second_run_and_a_rollback_behave(): void
    {
        $this->withTaxonomyTables();
        $ids = $this->importedFromSkills();
        $before = DB::table('competency')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->seedCommand(['--tenant' => '7201', '--apply' => true])->expectsOutputToContain('DONE')->assertExitCode(0);

        $tree = CompetencyTaxonomy::tree(self::T);
        $this->assertSame(['Behavioural', 'Clinical', 'Core', 'Functional', 'Leadership', 'Technical'], array_column($tree, 'name'));
        $this->assertSame(['Behavioural' => 0, 'Clinical' => 1, 'Core' => 0, 'Functional' => 1, 'Leadership' => 1, 'Technical' => 2], array_column($tree, 'competencies', 'name'));
        foreach ($tree as $group) {
            $this->assertSame(['General'], array_column($group['categories'], 'name'));
        }
        $this->assertSame(3, CompetencyTaxonomy::needsCategoryCount(self::T));
        $this->assertSame([], CompetencyTaxonomy::assignmentsFor(self::T, [$ids['compliance'], $ids['noitem'], $ids['mixed']]), 'nothing was guessed for the three');
        $this->assertSame(0, DB::table('competency_taxonomy')->where('sub_institute_id', self::OTHER)->count(), 'the other organisation was not named');
        $this->assertSame($before, DB::table('competency')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'not one competency row changed');

        $nodes = DB::table('competency_taxonomy')->where('sub_institute_id', self::T)->count();
        $links = DB::table('competency_taxonomy_link')->where('sub_institute_id', self::T)->count();
        $this->seedCommand(['--tenant' => '7201', '--apply' => true])->assertExitCode(0);
        $this->assertSame($nodes, DB::table('competency_taxonomy')->where('sub_institute_id', self::T)->count(), 'a second run creates nothing');
        $this->assertSame($links, DB::table('competency_taxonomy_link')->where('sub_institute_id', self::T)->count());

        $summary = $this->imageFiles('summary')[0];
        $this->seedCommand(['--rollback' => $summary, '--apply' => true])->assertExitCode(0);
        $this->assertSame(0, DB::table('competency_taxonomy')->where('sub_institute_id', self::T)->count(), 'the rollback takes back exactly what the seed created, empty standard groups included');
        $this->assertSame(0, DB::table('competency_taxonomy_link')->where('sub_institute_id', self::T)->count());
    }
}
