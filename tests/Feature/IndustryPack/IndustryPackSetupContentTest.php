<?php

namespace Tests\Feature\IndustryPack;

use App\Services\IndustryPack\IndustryPackApplier;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Industry packs, step 3: the taxonomy, the frameworks, the proficiency levels and the responsibilities of a role, and above all that none of them is ever written twice.
 *
 * The product has no unique key on frameworks and on the scale rows, and the taxonomy's key only stops a duplicate by the luck of the collation, so each rule here is the applier's own:
 * every test names the second source of the same thing (a person, `capability:taxonomy-seed`, an earlier run) that a careless copy would have doubled.
 */
class IndustryPackSetupContentTest extends TestCase
{
    use BuildsPackWorld;

    private const T = 9501;

    private IndustryPackApplier $applier;

    private object $pack;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantTables();

        foreach (['2027_02_05_090000_create_industry_pack_master_tables', '2027_02_05_100000_create_industry_pack_ledger_tables', '2027_02_05_110000_add_taxonomy_frameworks_levels_to_industry_packs'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }

        DB::table('school_setup')->insert(['id' => self::T, 'SchoolName' => 'Aqua', 'institute_type' => 'Retail']);
        $this->applier = new IndustryPackApplier();
        $this->pack = $this->seedPack();
    }

    /** @param list<string> $components */
    private function apply(array $components, bool $dry = false): array
    {
        return $this->applier->apply(self::T, $this->pack, $this->applier->order(self::T, $this->pack, $components), 7, $dry);
    }

    private function applyAll(): array
    {
        return $this->applier->apply(self::T, $this->pack, $this->applier->order(self::T, $this->pack, 'all'), 7, false);
    }

    private function resultOf(array $results, string $component): array
    {
        foreach ($results as $r) {
            if ($r['component'] === $component) {
                return $r;
            }
        }

        $this->fail("no result for {$component}");
    }

    private function rows(string $table)
    {
        return DB::table($table)->where('sub_institute_id', self::T);
    }

    // ── what a fresh organisation receives ──────────────────────────────────────────────────────────

    public function test_the_taxonomy_the_framework_the_levels_and_the_responsibilities_arrive_filed_and_linked(): void
    {
        $this->applyAll();

        $group = $this->rows('competency_taxonomy')->where('parent_id', 0)->first();
        $category = $this->rows('competency_taxonomy')->where('parent_id', $group->id)->first();
        $competency = $this->rows('competency')->where('code', 'C1')->first();

        $this->assertSame(['Functional', 'Customer'], [$group->name, $category->name]);
        $this->assertSame((int) $category->id, (int) $this->rows('competency_taxonomy_link')->where('competency_id', $competency->id)->value('taxonomy_id'), 'the competency is filed under its category');

        $buyer = $this->rows('s_user_jobrole')->where('jobrole', 'Buyer')->first();
        $framework = $this->rows('s_competency_frameworks')->first();
        $this->assertSame(['Customer Framework', 'active', 'v1.0', 'Buyer', (int) $buyer->id], [$framework->name, $framework->status, $framework->version, $framework->jobrole, (int) $framework->jobrole_id]);
        $this->assertSame((int) $framework->id, (int) $competency->framework_id, 'a competency belongs to its framework');
        $item = $this->rows('s_competency_framework_items')->where('framework_id', $framework->id)->first();
        $this->assertSame([(int) $competency->id, 3], [(int) $item->competency_id, (int) $item->required_proficiency]);

        $scale = $this->rows('s_proficiency_levels')->whereNull('skill_id')->orderBy('proficiency_type')->get();
        $this->assertCount(5, $scale);
        $this->assertSame(['Level 1', '1', 'Awareness', 'Awareness means level 1'], [$scale[0]->proficiency_level, $scale[0]->proficiency_type, $scale[0]->type_description, $scale[0]->description]);
        $this->assertSame(['Strategic', '5'], [$scale[4]->type_description, $scale[4]->proficiency_type]);

        foreach (['knowledge', 'ability', 'attitude', 'behaviour'] as $kind) {
            $this->assertSame(5, $this->rows("s_proficiency_{$kind}")->count(), "{$kind} descriptors");
        }

        $this->assertSame('Run', $this->rows('s_user_jobrole')->where('jobrole', 'Store Manager')->value('responsibilities'), 'the role\'s critical work functions, one per line, once each');
    }

    // ── duplicates: the second source of the same thing ─────────────────────────────────────────────

    public function test_a_group_and_a_category_that_already_exist_under_another_spelling_are_reused_not_written_again(): void
    {
        // what `capability:taxonomy-seed` or a person would have made: same words, other capitals
        $group = DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => 0, 'name' => ' functional ']);
        $category = DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => $group, 'name' => 'CUSTOMER']);

        $results = $this->applyAll();

        $this->assertSame(2, $this->rows('competency_taxonomy')->count(), 'no second "Functional" and no second "Customer"');
        $this->assertSame([0, 2], [$this->resultOf($results, 'taxonomy')['created'], $this->resultOf($results, 'taxonomy')['existing']]);
        $this->assertSame($category, (int) $this->rows('competency_taxonomy_link')->value('taxonomy_id'), 'the competency is filed under the category that was already there');
    }

    public function test_an_organisation_whose_competencies_are_all_its_own_gets_no_empty_groups_or_categories(): void
    {
        // the organisation already holds the competency the pack carries (same code): the pack leaves it alone, so there is nothing of the pack's to file
        DB::table('competency')->insert(['sub_institute_id' => self::T, 'code' => 'C1', 'name' => 'Its own', 'status' => 'active']);
        $before = $this->rows('competency_taxonomy')->count();

        $results = $this->apply(['kasba', 'competencies', 'taxonomy']);

        $this->assertSame(1, $this->resultOf($results, 'competencies')['collisions_total']);
        $this->assertSame(0, $this->resultOf($results, 'taxonomy')['created']);
        $this->assertSame($before, $this->rows('competency_taxonomy')->count(), 'no category the organisation never asked for');
        $this->assertSame(0, $this->rows('competency_taxonomy_link')->count());
        $this->assertStringContainsString('so no group or category was added', implode(' ', $this->resultOf($results, 'taxonomy')['notes']));
    }

    public function test_a_competency_that_is_already_filed_is_never_moved(): void
    {
        $this->apply(['departments', 'roles', 'tasks', 'skills', 'kasba', 'competencies']);
        $competency = (int) $this->rows('competency')->where('code', 'C1')->value('id');
        $other = DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => 0, 'name' => 'My own group']);
        DB::table('competency_taxonomy_link')->insert(['sub_institute_id' => self::T, 'competency_id' => $competency, 'taxonomy_id' => $other]);

        $this->apply(['taxonomy']);

        $this->assertSame([$other], $this->rows('competency_taxonomy_link')->where('competency_id', $competency)->pluck('taxonomy_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1, $this->rows('competency_taxonomy_link')->count());
    }

    public function test_a_framework_of_the_same_name_is_a_collision_and_a_competency_in_another_framework_is_not_taken(): void
    {
        $this->apply(['departments', 'roles', 'tasks', 'skills', 'kasba', 'competencies']);
        $competency = (int) $this->rows('competency')->where('code', 'C1')->value('id');
        DB::table('s_competency_frameworks')->insert(['sub_institute_id' => self::T, 'name' => ' CUSTOMER framework ', 'status' => 'active']);

        $same = $this->apply(['frameworks']);
        $this->assertSame(1, $this->resultOf($same, 'frameworks')['collisions_total']);
        $this->assertSame(1, $this->rows('s_competency_frameworks')->count(), 'nothing was added beside the organisation\'s own');
        $this->assertNull($this->rows('competency')->where('id', $competency)->value('framework_id'));

        DB::table('s_competency_frameworks')->truncate();
        DB::table('competency')->where('id', $competency)->update(['framework_id' => 777]);
        $taken = $this->apply(['frameworks']);

        $this->assertSame(0, $this->resultOf($taken, 'frameworks')['created']);
        $this->assertStringContainsString('already belongs to a framework', implode(' ', $this->resultOf($taken, 'frameworks')['notes']));
        $this->assertSame(777, (int) $this->rows('competency')->where('id', $competency)->value('framework_id'), 'a competency has one framework and it is not taken from it');
        $this->assertSame(0, $this->rows('s_competency_frameworks')->count());
    }

    public function test_an_organisation_that_already_has_a_scale_or_descriptors_keeps_them_and_gets_no_second_copy(): void
    {
        DB::table('s_proficiency_levels')->insert(['sub_institute_id' => self::T, 'skill_id' => null, 'proficiency_level' => 'Level 1', 'proficiency_type' => '1', 'type_description' => 'Novice', 'description' => 'Its own words']);
        DB::table('s_proficiency_knowledge')->insert(['sub_institute_id' => self::T, 'level' => '1', 'descriptor' => 'Its own', 'indicators' => 'Its own text']);

        $results = $this->apply(['levels']);

        $this->assertSame(1, $this->rows('s_proficiency_levels')->count(), 'the scale it has is the scale it keeps, not shadowed by a second set');
        $this->assertSame([0, 5], [$this->resultOf($results, 'levels')['created'], $this->resultOf($results, 'levels')['existing']]);
        $this->assertSame(1, $this->rows('s_proficiency_knowledge')->count(), 'its knowledge descriptors are left alone');
        $this->assertSame(5, $this->rows('s_proficiency_ability')->count(), 'the ones it did not have are added');
        $this->assertSame(5, $this->rows('s_proficiency_behaviour')->count());
    }

    public function test_a_per_skill_row_is_not_the_organisation_scale(): void
    {
        DB::table('s_proficiency_levels')->insert(['sub_institute_id' => self::T, 'skill_id' => 55, 'proficiency_level' => '3', 'description' => 'One skill\'s own level']);

        $this->apply(['levels']);

        $this->assertSame(5, $this->rows('s_proficiency_levels')->whereNull('skill_id')->count());
    }

    public function test_the_responsibilities_of_a_role_the_organisation_already_had_are_not_touched(): void
    {
        $adopted = DB::table('s_user_jobrole')->insertGetId(['jobrole' => 'Store Manager (own spelling)', 'catalogue_jobrole_id' => 10, 'responsibilities' => 'Typed by the organisation', 'sub_institute_id' => self::T, 'status' => 'Active']);

        $this->apply(['departments', 'roles']);

        $this->assertSame('Typed by the organisation', DB::table('s_user_jobrole')->where('id', $adopted)->value('responsibilities'));
        $this->assertSame('Run', $this->rows('s_user_jobrole')->where('jobrole', 'Buyer')->value('responsibilities'));
        $this->assertSame('Run', $this->rows('s_user_jobrole')->where('jobrole', 'Cashier')->value('responsibilities'), 'a role the pack creates receives its functions');
    }

    // ── taking it back, and the preview ─────────────────────────────────────────────────────────────

    public function test_taking_the_run_back_removes_the_new_taxonomy_frameworks_and_levels_and_keeps_what_was_there(): void
    {
        $own = DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => 0, 'name' => 'Functional']);
        $run = $this->applyAll()[0]['run_id'];

        $this->assertSame(2, $this->rows('competency_taxonomy')->count());
        $this->applier->rollback($run, false);

        $this->assertSame([$own], $this->rows('competency_taxonomy')->pluck('id')->map(fn ($v) => (int) $v)->all(), 'the group the organisation had stays; the category the run made goes');
        $this->assertSame(0, $this->rows('competency_taxonomy_link')->count());
        $this->assertSame(0, $this->rows('s_competency_frameworks')->count());
        $this->assertSame(0, $this->rows('s_competency_framework_items')->count());
        $this->assertSame(0, $this->rows('s_proficiency_levels')->count());
        $this->assertSame(0, $this->rows('s_proficiency_attitude')->count());
        $this->assertSame(0, DB::table('industry_pack_map')->count());
    }

    public function test_a_category_a_person_has_since_used_survives_a_rollback(): void
    {
        $run = $this->applyAll()[0]['run_id'];
        $category = (int) $this->rows('competency_taxonomy')->where('name', 'Customer')->value('id');
        DB::table('competency')->insert(['sub_institute_id' => self::T, 'code' => 'MINE', 'name' => 'Mine']);
        DB::table('competency_taxonomy_link')->insert(['sub_institute_id' => self::T, 'competency_id' => (int) DB::table('competency')->where('code', 'MINE')->value('id'), 'taxonomy_id' => $category]);

        $this->applier->rollback($run, false);

        $this->assertSame(1, $this->rows('competency_taxonomy')->where('id', $category)->count(), 'a category with somebody\'s competency in it is not deleted');
    }

    public function test_the_preview_of_the_new_components_equals_the_write_and_a_rerun_adds_nothing(): void
    {
        $preview = $this->apply(['departments', 'roles', 'tasks', 'skills', 'kasba', 'competencies', 'taxonomy', 'frameworks', 'levels'], true);
        $this->assertSame(0, $this->rows('competency_taxonomy')->count());
        $this->assertSame(0, $this->rows('s_proficiency_levels')->count());

        $real = $this->applyAll();

        foreach (['taxonomy', 'frameworks', 'levels'] as $component) {
            $this->assertSame($this->resultOf($preview, $component)['created'], $this->resultOf($real, $component)['created'], "the preview of {$component} equals the write");
        }

        $count = fn () => $this->rows('competency_taxonomy')->count() + $this->rows('s_competency_frameworks')->count() + $this->rows('s_proficiency_levels')->count() + $this->rows('s_proficiency_ability')->count() + $this->rows('s_competency_framework_items')->count() + $this->rows('competency_taxonomy_link')->count();
        $before = $count();
        $again = $this->applyAll();

        $this->assertSame($before, $count());
        $this->assertSame(0, array_sum(array_column($again, 'created')));
    }

    public function test_the_new_components_need_competencies_and_an_organisation_that_holds_some_satisfies_it(): void
    {
        foreach (['taxonomy', 'frameworks'] as $component) {
            try {
                $this->applier->order(self::T, $this->pack, [$component]);
                $this->fail("expected a refusal for {$component}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('needs "competencies"', $e->getMessage());
            }
        }

        $this->assertSame(['levels'], $this->applier->order(self::T, $this->pack, ['levels']), 'the scale needs nothing');

        DB::table('competency')->insert(['sub_institute_id' => self::T, 'code' => 'OWN', 'name' => 'Own']);
        $this->assertSame(['taxonomy', 'frameworks'], $this->applier->order(self::T, $this->pack, ['frameworks', 'taxonomy']));
    }
}
