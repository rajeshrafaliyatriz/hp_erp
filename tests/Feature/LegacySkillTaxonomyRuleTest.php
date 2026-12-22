<?php

namespace Tests\Feature;

use App\Services\Competency\CompetencyTaxonomy;
use App\Services\Competency\CompetencyTaxonomySeed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-A, step L6: the catalogue category "Critical Core Skills" is the competency framework's own name for the Core group (owner decision 3, 7 Dec 2026), added to the
 * taxonomy seed as a REVIEWED rule (the lead's words: "printed as its own block in the seed dry run, and NEVER applied to organisation 1's 199 existing competencies").
 *
 * Measured first (SELECT, dev and live): the catalogue holds 40 skills in that category (24 of them O*NET), organisation 1 holds 16 and organisation 7 holds 25. What is pinned, and why:
 *  - a competency imported from skills whose skill category is "Critical Core Skills" is placed in the group Core, EXACTLY like the four older direct matches (nothing else about the seed changes);
 *  - the dry run prints the rule as its own block with the number it places, so the owner can read it before anything is applied;
 *  - organisation 1's competencies are REAL (DEC25: re-filing one needs a before-image and the owner's word): for it the rule is withheld - they stay in the "needs a category" queue - and the dry run says so;
 *  - a skill with two different categories is still not guessed (it stays in the queue), and apply, a second run and a rollback behave as they did.
 */
class LegacySkillTaxonomyRuleTest extends TestCase
{
    private const T = 8821;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/legacy-taxonomy-rule-' . bin2hex(random_bytes(4));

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
        (require database_path('migrations/2027_01_10_090700_create_competency_taxonomy_tables.php'))->up();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    /** @return array<string,int> competency ids by label, each imported from skills of the categories given */
    private function imported(int $tenant, array $byLabel): array
    {
        $ids = [];
        foreach ($byLabel as $label => $categories) {
            $id = (int) DB::table('competency')->insertGetId([
                'sub_institute_id' => $tenant, 'code' => 'SKILL-' . $label, 'name' => 'Skill ' . $label, 'competency_type' => 'migrated', 'version' => 1,
                'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
            ]);
            foreach ($categories as $category) {
                $skill = (int) DB::table('s_users_skills')->insertGetId(['category' => $category]);
                DB::table('competency_kasba_item')->insert(['sub_institute_id' => $tenant, 'competency_id' => $id, 'kasba_type' => 'skill', 'item_id' => $skill, 'item_label' => 'x', 'weight' => 1]);
            }
            $ids[$label] = $id;
        }

        return $ids;
    }

    private function runSeed(array $args): array
    {
        $exit = Artisan::call('capability:taxonomy-seed', array_merge(['--image-dir' => $this->imageDir], $args));

        return [$exit, Artisan::output()];
    }

    public function test_critical_core_skills_go_to_core_by_a_reviewed_rule_with_its_own_block_in_the_dry_run_and_the_older_rules_are_unchanged(): void
    {
        $ids = $this->imported(self::T, [
            'core1' => ['Critical Core Skills'],
            'core2' => ['  critical   core skills '],                      // capitals and spacing do not matter
            'mixed' => ['Critical Core Skills', 'Technical Skills'],       // two different groups: not obvious, still queued
            'compliance' => ['Compliance & Regulatory Skills'],            // still no obvious group
            'technical' => ['Technical Skills'],                           // the older direct matches are as they were
            'leadership' => ['Leadership & Management Skills'],
        ]);

        $plan = CompetencyTaxonomySeed::plan(self::T);

        $this->assertEqualsCanonicalizing([$ids['core1'], $ids['core2']], collect($plan['groups'])->firstWhere('name', 'Core')['competency_ids']);
        $this->assertSame([$ids['technical']], collect($plan['groups'])->firstWhere('name', 'Technical')['competency_ids']);
        $this->assertSame([$ids['leadership']], collect($plan['groups'])->firstWhere('name', 'Leadership')['competency_ids']);
        $this->assertSame(2, $plan['queue']['total'], 'the mixed one and the compliance one are not guessed');
        $this->assertSame(['category' => 'Critical Core Skills', 'group' => 'Core', 'competencies' => 2, 'withheld' => 0, 'protected' => false], collect($plan['reviewed_rule'])->only(['category', 'group', 'competencies', 'withheld', 'protected'])->all());

        // the dry run prints the rule as its own block and writes nothing
        $before = [DB::table('competency_taxonomy')->count(), DB::table('competency_taxonomy_link')->count()];
        [$exit, $text] = $this->runSeed(['--tenant' => (string) self::T]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Reviewed rule (owner decision 3 of the legacy skill migration, 7 Dec 2026): a skill in the category "Critical Core Skills" is filed under the group "Core": 2 competencies', $text);
        $this->assertSame($before, [DB::table('competency_taxonomy')->count(), DB::table('competency_taxonomy_link')->count()]);

        // apply files them under Core > General; a second run changes nothing; the rollback takes it back
        [$exit] = $this->runSeed(['--tenant' => (string) self::T, '--apply' => true]);
        $this->assertSame(0, $exit);
        $coreCategory = DB::table('competency_taxonomy as c')->join('competency_taxonomy as g', 'g.id', '=', 'c.parent_id')->where('g.name', 'Core')->where('c.name', 'General')->value('c.id');
        $this->assertEqualsCanonicalizing([$ids['core1'], $ids['core2']], DB::table('competency_taxonomy_link')->where('taxonomy_id', $coreCategory)->pluck('competency_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, DB::table('competency_taxonomy_link')->where('competency_id', $ids['mixed'])->count());
        $links = DB::table('competency_taxonomy_link')->count();
        $this->runSeed(['--tenant' => (string) self::T, '--apply' => true]);
        $this->assertSame($links, DB::table('competency_taxonomy_link')->count());
        $summary = glob($this->imageDir . '/taxonomy-seed-*-summary.json')[0];
        $this->runSeed(['--rollback' => $summary, '--apply' => true]);
        $this->assertSame(0, DB::table('competency_taxonomy_link')->count());
    }

    public function test_the_rule_is_never_applied_to_organisation_one_whose_competencies_are_real(): void
    {
        $ids = $this->imported(1, [
            'core' => ['Critical Core Skills'],
            'technical' => ['Technical Skills'],
        ]);

        $plan = CompetencyTaxonomySeed::plan(1);

        $this->assertSame([$ids['technical']], collect($plan['groups'])->firstWhere('name', 'Technical')['competency_ids'], 'the older rules still place organisation 1\'s competencies');
        $this->assertSame([], collect($plan['groups'])->firstWhere('name', 'Core')['competency_ids'], 'but nothing goes to Core by the new rule');
        $this->assertSame(1, $plan['queue']['total'], 'the one competency stays in the "needs a category" queue');
        $this->assertSame(['competencies' => 0, 'withheld' => 1, 'protected' => true], collect($plan['reviewed_rule'])->only(['competencies', 'withheld', 'protected'])->all());

        [$exit, $text] = $this->runSeed(['--tenant' => '1']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Reviewed rule "Critical Core Skills" -> "Core" is NOT applied here', $text);
        $this->assertStringContainsString('1 competency would match', $text);

        $this->runSeed(['--tenant' => '1', '--apply' => true]);
        $this->assertSame(0, DB::table('competency_taxonomy_link')->where('competency_id', $ids['core'])->count(), 'apply never files it');
        $this->assertSame(1, DB::table('competency_taxonomy_link')->where('competency_id', $ids['technical'])->count());
        $this->assertSame('migrated', DB::table('competency')->where('id', $ids['core'])->value('competency_type'), 'the competency row itself is untouched');
        $this->assertSame(CompetencyTaxonomy::needsCategoryCount(1), 1);
    }
}
