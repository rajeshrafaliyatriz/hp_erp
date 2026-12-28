<?php

namespace Tests\Feature\IndustryPack;

use App\Services\IndustryPack\PackBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Industry packs, step 1: the builder turns the global catalogue into a clean pack and says what it left out.
 *
 * Every test names a defect that was MEASURED on the live catalogue (db3, 26 Dec 2026), in a small catalogue built here.
 * The same migration that creates the pack tables on live creates them here, so the test builds the very tables.
 */
class PackBuilderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('s_industries', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('industries');
            $t->string('department')->nullable();
            $t->string('sub_department')->nullable();
            $t->string('type', 1)->nullable();
        });

        Schema::create('s_jobrole', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('sector')->nullable();
            $t->string('track')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('common', 1)->nullable();
            $t->text('description')->nullable();
            $t->string('jobrole_category', 50)->nullable();
            $t->text('performance_expectation')->nullable();
            $t->text('related_jobrole')->nullable();
            $t->string('education')->nullable();
            $t->string('experience')->nullable();
            $t->string('training')->nullable();
            $t->string('status')->default('Active');
            $t->string('type', 1)->default('S');
            $t->string('code', 20)->nullable();
        });

        Schema::create('s_jobrole_task', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('sector', 50)->nullable();
            $t->string('track', 50)->nullable();
            $t->string('jobrole')->nullable();
            $t->string('critical_work_function')->nullable();
            $t->string('task')->nullable();
            $t->string('task_type', 25)->nullable();
            $t->string('type', 1)->nullable();
        });

        Schema::create('s_jobrole_skills', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('sector')->nullable();
            $t->string('track')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('skill')->nullable();
            $t->string('type', 1)->nullable();
            $t->string('proficiency_level', 20)->nullable();
            $t->string('skill_code', 50)->nullable();
        });

        Schema::create('master_skills', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->string('micro_category')->nullable();
            $t->string('skill_code', 50)->nullable();
            $t->string('skill_type', 50)->nullable();
            $t->string('title')->nullable();
            $t->text('description')->nullable();
            $t->string('status')->default('Active');
        });

        foreach (['2027_02_05_090000_create_industry_pack_master_tables', '2027_02_05_110000_add_taxonomy_frameworks_levels_to_industry_packs'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }
    }

    // ── the small catalogue every test reads ────────────────────────────────────────────────────────

    private function retail(): void
    {
        foreach ([
            ['Stores', 'Stores'], ['Sales Ops', 'Sales Ops'], ['Merchandising', 'Merchandising'],
            ['Stores / Sales Ops / Merchandising', 'Stores / Sales Ops / Merchandising'],
            ['None', 'None'], ['Empty Dept', 'Empty Dept'],
        ] as [$department, $sub]) {
            DB::table('s_industries')->insert(['industries' => 'Retail', 'department' => $department, 'sub_department' => $sub, 'type' => 'S']);
        }

        // a second industry that must never leak in
        DB::table('s_industries')->insert(['industries' => 'Other', 'department' => 'Elsewhere', 'sub_department' => 'Elsewhere', 'type' => 'S']);

        $role = fn (int $id, string $name, ?string $track, string $type = 'S', string $status = 'Active') => DB::table('s_jobrole')->insert([
            'id' => $id, 'sector' => 'Retail', 'track' => $track, 'jobrole' => $name, 'type' => $type, 'status' => $status,
            'description' => $name . ' description', 'education' => 'Diploma',
        ]);
        $role(1, 'Store Manager', 'Sales Ops');
        $role(2, 'Buyer', 'Merchandising');
        $role(3, 'Regional Head', 'Stores / Sales Ops / Merchandising');   // several tracks, as the catalogue marks it
        $role(4, 'Store Manager', 'Merchandising');                        // the same title in a second department
        $role(5, 'Ghost', 'None');
        $role(6, 'Temp', null, 'E');
        $role(7, 'Floor Walker', 'Unlisted Track');
        $role(8, 'Idle Role', 'Stores');                                   // no task at all
        $role(9, 'Retired Role', 'Stores', 'S', 'Inactive');

        $task = fn (string $role, ?string $track, ?string $text) => DB::table('s_jobrole_task')->insert([
            'sector' => 'Retail', 'track' => $track, 'jobrole' => $role, 'task' => $text, 'critical_work_function' => 'Run', 'task_type' => 'Core',
        ]);
        $task('Store Manager', 'Sales Ops', 'Open the store');
        $task('Store Manager', 'Sales Ops', 'Close the store');
        $task('Store Manager', 'Sales Ops', '  Open   the store ');            // the same text, padded
        $task('Store Manager', 'Merchandising', 'CLOSE THE STORE');             // the same text in the second department
        $task('Store Manager', 'Merchandising', 'Plan the display');            // only the second department has it
        $task('Buyer', 'Merchandising', 'Negotiate prices');
        $task('Regional Head', 'Stores', 'Visit stores');                       // task track is ONE of the several
        $task('Ghost', 'None', 'Do nothing');
        $task('Nobody', 'Stores', 'Orphan task');
        $task('Buyer', 'Merchandising', '');

        DB::table('master_skills')->insert(['id' => 1, 'title' => 'Customer Service', 'skill_code' => 'CS-1', 'category' => 'People', 'description' => 'Serving customers']);
        DB::table('master_skills')->insert(['id' => 2, 'title' => 'Negotiation', 'skill_code' => 'NG-1', 'category' => 'Commercial']);

        $skill = fn (string $role, ?string $name, ?string $level) => DB::table('s_jobrole_skills')->insert([
            'sector' => 'Retail', 'track' => 'x', 'jobrole' => $role, 'skill' => $name, 'type' => 'S', 'proficiency_level' => $level, 'skill_code' => 'C-' . $level,
        ]);
        $skill('Store Manager', 'Customer Service', '3');
        $skill('Store Manager', 'customer service ', '3');                      // the same link, written differently
        $skill('Store Manager', 'Stock Control', 'Advanced');                   // a word for a level, and not in master_skills
        $skill('Buyer', 'Negotiation', '4');
        $skill('Nobody', 'Anything', '2');
        $skill('Buyer', '', '2');
    }

    private function exclusion(array $draft, string $component, string $needle): ?array
    {
        foreach ($draft['report']['exclusions'] as $row) {
            if ($row['component'] === $component && str_contains($row['reason'], $needle)) {
                return $row;
            }
        }

        return null;
    }

    // ── what a pack holds ───────────────────────────────────────────────────────────────────────────

    public function test_a_catalogue_becomes_departments_roles_tasks_skills_and_links(): void
    {
        $this->retail();

        $draft = (new PackBuilder())->build('Retail');

        $this->assertSame(['Merchandising', 'Sales Ops', 'Stores'], array_column($draft['departments'], 'name'));
        $this->assertSame([1, 2, 3], array_column($draft['departments'], 'sort_order'));
        $this->assertSame(['Buyer', 'Regional Head', 'Store Manager'], collect($draft['roles'])->pluck('jobrole')->sort()->values()->all());
        $this->assertCount(5, $draft['tasks']);
        $this->assertCount(3, $draft['role_skills']);
        $this->assertSame(['Customer Service', 'Negotiation', 'Stock Control'], collect($draft['skills'])->pluck('title')->sort()->values()->all());
        $this->assertSame([], $draft['competencies'], 'competencies come from reviewed curation files, never from the catalogue');
    }

    public function test_every_row_points_at_its_parent_by_the_packs_own_ref(): void
    {
        $this->retail();
        $draft = (new PackBuilder())->build('Retail');

        $departments = array_column($draft['departments'], 'ref');
        $roles = array_column($draft['roles'], 'ref');
        $skills = array_column($draft['skills'], 'ref');

        foreach ($draft['roles'] as $role) {
            $this->assertContains($role['department_ref'], $departments);
        }

        foreach ($draft['tasks'] as $task) {
            $this->assertContains($task['role_ref'], $roles);
        }

        foreach ($draft['role_skills'] as $link) {
            $this->assertContains($link['role_ref'], $roles);
            $this->assertContains($link['skill_ref'], $skills);
        }

        $this->assertCount(count($roles), array_unique($roles), 'a role ref is unique in a pack');
    }

    public function test_the_catalogue_row_a_thing_came_from_is_kept_as_provenance_only(): void
    {
        $this->retail();
        $draft = (new PackBuilder())->build('Retail');

        $buyer = collect($draft['roles'])->firstWhere('jobrole', 'Buyer');
        $this->assertSame(2, $buyer['catalogue_jobrole_id']);
        $this->assertSame('r2', $buyer['ref']);
        $this->assertSame('Diploma', $buyer['education']);

        $service = collect($draft['skills'])->firstWhere('title', 'Customer Service');
        $this->assertSame('s1', $service['ref']);
        $this->assertSame('CS-1', $service['skill_code']);
        $this->assertSame('People', $service['category']);
        $this->assertSame(1, $service['catalogue_skill_id']);
    }

    // ── the cleaning rules, one measured defect each ────────────────────────────────────────────────

    public function test_roles_with_no_department_or_of_type_e_or_inactive_or_on_an_unlisted_track_are_left_out_and_said_so(): void
    {
        $this->retail();
        $draft = (new PackBuilder())->build('Retail');
        $names = collect($draft['roles'])->pluck('jobrole')->all();

        foreach (['Ghost', 'Temp', 'Floor Walker', 'Retired Role'] as $left) {
            $this->assertNotContains($left, $names);
        }

        $this->assertSame(1, $this->exclusion($draft, 'roles', 'None')['count']);
        $this->assertSame(1, $this->exclusion($draft, 'roles', 'type E')['count']);
        $this->assertSame(1, $this->exclusion($draft, 'roles', 'not a department of this industry')['count']);
        $this->assertSame(1, $this->exclusion($draft, 'roles', 'inactive')['count']);
        $this->assertSame(['Floor Walker / Unlisted Track'], $this->exclusion($draft, 'roles', 'not a department of this industry')['examples']);
    }

    public function test_the_same_title_in_two_departments_is_one_role_and_keeps_the_tasks_of_both(): void
    {
        $this->retail();
        $draft = (new PackBuilder())->build('Retail');

        $managers = collect($draft['roles'])->where('jobrole', 'Store Manager');
        $this->assertCount(1, $managers, 'a role name is unique inside an organisation');
        $this->assertSame('r1', $managers->first()['ref'], 'the first department wins');

        $tasks = collect($draft['tasks'])->where('role_ref', 'r1')->pluck('task')->sort()->values()->all();
        $this->assertSame(['Close the store', 'Open the store', 'Plan the display'], $tasks, 'the second department\'s own task is not lost');

        $this->assertNotNull($this->exclusion($draft, 'roles', 'merged into the role of the same name'));
    }

    public function test_a_list_of_departments_is_not_a_department_and_its_role_goes_to_the_first_one_named(): void
    {
        $this->retail();
        $draft = (new PackBuilder())->build('Retail');

        $names = array_column($draft['departments'], 'name');
        $this->assertNotContains('Stores / Sales Ops / Merchandising', $names);
        $this->assertNotNull($this->exclusion($draft, 'departments', 'a list of other departments'));

        $head = collect($draft['roles'])->firstWhere('jobrole', 'Regional Head');
        $stores = collect($draft['departments'])->firstWhere('name', 'Stores');
        $this->assertSame($stores['ref'], $head['department_ref']);

        // and its task is found by the role's NAME, although the task's own track is only one of the several
        $this->assertSame(['Visit stores'], collect($draft['tasks'])->where('role_ref', $head['ref'])->pluck('task')->all());
    }

    public function test_a_list_the_catalogue_cut_at_191_characters_is_still_a_list_and_a_real_slash_name_stays_a_department(): void
    {
        $this->retail();

        $head = 'Stores / Sales Ops / Merchandising / ';
        $cut = $head . str_repeat('Q', 191 - strlen($head));    // the last part is a fragment, as in the live list
        DB::table('s_industries')->insert(['industries' => 'Retail', 'department' => $cut, 'sub_department' => $cut]);
        DB::table('s_industries')->insert(['industries' => 'Retail', 'department' => 'Click / Collect', 'sub_department' => 'Click / Collect']);

        DB::table('s_jobrole')->insert(['id' => 30, 'sector' => 'Retail', 'track' => $cut, 'jobrole' => 'Area Head', 'type' => 'S', 'status' => 'Active']);
        DB::table('s_jobrole')->insert(['id' => 31, 'sector' => 'Retail', 'track' => 'Click / Collect', 'jobrole' => 'Pickup Lead', 'type' => 'S', 'status' => 'Active']);
        DB::table('s_jobrole_task')->insert(['sector' => 'Retail', 'track' => substr($cut, 0, 50), 'jobrole' => 'Area Head', 'task' => 'Walk the area']);
        DB::table('s_jobrole_task')->insert(['sector' => 'Retail', 'track' => 'Click / Collect', 'jobrole' => 'Pickup Lead', 'task' => 'Hand over parcels']);

        $draft = (new PackBuilder())->build('Retail');
        $names = array_column($draft['departments'], 'name');

        $this->assertNotContains($cut, $names, 'a cut list is not a department');
        $this->assertContains('Click / Collect', $names, 'a name with a slash whose parts are not departments is one department');

        $stores = collect($draft['departments'])->firstWhere('name', 'Stores');
        $this->assertSame($stores['ref'], collect($draft['roles'])->firstWhere('jobrole', 'Area Head')['department_ref']);
        $this->assertStringContainsString('Click / Collect', implode(' ', $draft['report']['notes']));
    }

    public function test_a_department_nobody_sits_in_is_left_out_and_so_is_none(): void
    {
        $this->retail();
        $draft = (new PackBuilder())->build('Retail');

        $this->assertNotContains('Empty Dept', array_column($draft['departments'], 'name'));
        $this->assertNotNull($this->exclusion($draft, 'departments', 'no role of the pack sits in it'));
        $this->assertNotNull($this->exclusion($draft, 'departments', '"None"'));
    }

    public function test_a_role_with_no_task_left_is_not_a_starter_role(): void
    {
        $this->retail();
        $draft = (new PackBuilder())->build('Retail');

        $this->assertNotContains('Idle Role', collect($draft['roles'])->pluck('jobrole')->all());
        $this->assertSame(['Idle Role / Stores'], $this->exclusion($draft, 'roles', 'no task left')['examples']);
    }

    public function test_tasks_are_deduplicated_and_orphans_and_tasks_of_left_out_roles_are_counted_not_dropped_silently(): void
    {
        $this->retail();
        $draft = (new PackBuilder())->build('Retail');

        $this->assertSame(2, $this->exclusion($draft, 'tasks', 'same text as another task of the same role')['count'], 'a padded copy and a copy in the merged department');
        $this->assertSame(1, $this->exclusion($draft, 'tasks', 'orphan')['count']);
        $this->assertSame(1, $this->exclusion($draft, 'tasks', 'its role was left out')['count']);
        $this->assertSame(1, $this->exclusion($draft, 'tasks', 'task text is empty')['count']);
    }

    public function test_a_skill_listed_again_for_a_role_at_another_level_is_one_link_at_the_highest_level(): void
    {
        $this->retail();
        // The catalogue lists Negotiation for the Buyer at 4 (above), and again at 6 and 2 under other codes; a word for a level never beats a number.
        foreach ([['6', 'C-6'], ['2', 'C-2']] as [$level, $code]) {
            DB::table('s_jobrole_skills')->insert(['sector' => 'Retail', 'track' => 'x', 'jobrole' => 'Buyer', 'skill' => 'Negotiation', 'type' => 'S', 'proficiency_level' => $level, 'skill_code' => $code]);
        }
        DB::table('s_jobrole_skills')->insert(['sector' => 'Retail', 'track' => 'x', 'jobrole' => 'Store Manager', 'skill' => 'Stock Control', 'type' => 'S', 'proficiency_level' => '3', 'skill_code' => 'C-3']);

        $draft = (new PackBuilder())->build('Retail');
        $ref = fn (string $name) => collect($draft['roles'])->firstWhere('jobrole', $name)['ref'];
        $buyer = collect($draft['role_skills'])->where('role_ref', $ref('Buyer'))->where('skill', 'Negotiation');
        $this->assertCount(1, $buyer, 'one link per role and skill, not one per level');
        $this->assertSame('6', $buyer->first()['proficiency_level']);
        $this->assertSame('C-6', $buyer->first()['skill_code'], 'the row that won brings its own code');

        $manager = collect($draft['role_skills'])->where('role_ref', $ref('Store Manager'))->where('skill', 'Stock Control');
        $this->assertCount(1, $manager);
        $this->assertSame('3', $manager->first()['proficiency_level'], 'a number beats a word');
        $this->assertStringNotContainsString('word for a level', implode(' ', $draft['report']['notes']), 'no link carries a word for a level any more');

        $pairs = collect($draft['role_skills'])->map(fn ($l) => $l['role_ref'] . '|' . strtolower(trim($l['skill'])));
        $this->assertSame($pairs->count(), $pairs->unique()->count(), 'no role holds a skill twice');
    }

    public function test_role_skill_links_are_matched_by_title_deduplicated_and_a_word_for_a_level_is_noted_not_guessed(): void
    {
        $this->retail();
        $draft = (new PackBuilder())->build('Retail');

        $manager = collect($draft['role_skills'])->where('role_ref', 'r1');
        $this->assertCount(2, $manager, 'the repeated Customer Service at level 3 is one link');
        $this->assertSame('Advanced', $manager->firstWhere('skill', 'Stock Control')['proficiency_level']);

        $this->assertNotNull($this->exclusion($draft, 'role_skills', 'same skill already linked'));
        $this->assertNotNull($this->exclusion($draft, 'role_skills', 'no role of this name'));
        $this->assertNotNull($this->exclusion($draft, 'role_skills', 'skill name is empty'));

        $notes = implode(' ', $draft['report']['notes']);
        $this->assertStringContainsString('not in master_skills', $notes);
        $this->assertStringContainsString('word for a level', $notes);

        $stock = collect($draft['skills'])->firstWhere('title', 'Stock Control');
        $this->assertNull($stock['catalogue_skill_id']);
        $this->assertStringStartsWith('x_', $stock['ref']);
    }

    public function test_another_industry_never_leaks_in(): void
    {
        $this->retail();
        DB::table('s_jobrole')->insert(['id' => 50, 'sector' => 'Other', 'track' => 'Elsewhere', 'jobrole' => 'Stranger', 'type' => 'S', 'status' => 'Active']);
        DB::table('s_jobrole_task')->insert(['sector' => 'Other', 'track' => 'Elsewhere', 'jobrole' => 'Stranger', 'task' => 'Wander']);

        $draft = (new PackBuilder())->build('Retail');

        $this->assertNotContains('Stranger', collect($draft['roles'])->pluck('jobrole')->all());
        $this->assertNotContains('Wander', collect($draft['tasks'])->pluck('task')->all());
        $this->assertSame(['Other', 'Retail'], (new PackBuilder())->industries());
    }

    public function test_the_catalogues_two_spellings_resolve_education_to_early_childhood_and_it_skills_to_infocomm(): void
    {
        DB::table('s_industries')->insert(['industries' => 'Education', 'department' => 'Early Childhood Education', 'sub_department' => 'Early Childhood Education']);
        DB::table('s_jobrole')->insert(['id' => 70, 'sector' => 'Early Childhood', 'track' => 'Early Childhood Education', 'jobrole' => 'Teacher', 'type' => 'S', 'status' => 'Active']);
        DB::table('s_jobrole_task')->insert(['sector' => 'Early Childhood', 'track' => 'Early Childhood Education', 'jobrole' => 'Teacher', 'task' => 'Teach a class']);
        DB::table('s_jobrole_skills')->insert(['sector' => 'Early Childhood', 'track' => 'Early Childhood Education', 'jobrole' => 'Teacher', 'skill' => 'Lesson Planning', 'type' => 'S', 'proficiency_level' => '2']);

        DB::table('s_industries')->insert(['industries' => 'Information Technology', 'department' => 'Software', 'sub_department' => 'Software']);
        DB::table('s_jobrole')->insert(['id' => 80, 'sector' => 'Information Technology', 'track' => 'Software', 'jobrole' => 'Developer', 'type' => 'S', 'status' => 'Active']);
        DB::table('s_jobrole_task')->insert(['sector' => 'Information Technology', 'track' => 'Software', 'jobrole' => 'Developer', 'task' => 'Write code']);
        DB::table('s_jobrole_skills')->insert(['sector' => 'Infocomm Technology', 'track' => 'Software', 'jobrole' => 'Developer', 'skill' => 'Programming', 'type' => 'S', 'proficiency_level' => '4']);

        $education = (new PackBuilder())->build('Education');
        $this->assertCount(1, $education['roles']);
        $this->assertCount(1, $education['tasks']);
        $this->assertCount(1, $education['role_skills']);

        $it = (new PackBuilder())->build('Information Technology');
        $this->assertCount(1, $it['roles']);
        $this->assertCount(1, $it['role_skills'], 'the skills of IT sit under Infocomm Technology');
    }

    public function test_an_industry_with_nothing_usable_builds_an_empty_pack_and_says_why(): void
    {
        DB::table('s_industries')->insert(['industries' => 'Carbon', 'department' => 'None', 'sub_department' => 'None']);
        DB::table('s_jobrole')->insert(['id' => 90, 'sector' => 'Carbon', 'track' => 'None', 'jobrole' => 'Carbon Trader', 'type' => 'S', 'status' => 'Active']);
        DB::table('s_jobrole_task')->insert(['sector' => 'Carbon', 'track' => 'None', 'jobrole' => 'Carbon Trader', 'task' => 'Perform assigned duties']);

        $draft = (new PackBuilder())->build('Carbon');

        $this->assertSame([], $draft['roles']);
        $this->assertSame([], $draft['departments']);
        $this->assertNotNull($this->exclusion($draft, 'roles', 'None'));
    }

    // ── curated competencies ────────────────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $file */
    private function builderWithCuration(array|string $file, ?array $levels = null): PackBuilder
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'packs-' . uniqid();
        mkdir($base . DIRECTORY_SEPARATOR . 'curation', 0777, true);
        file_put_contents($base . DIRECTORY_SEPARATOR . 'curation' . DIRECTORY_SEPARATOR . 'retail.json', is_string($file) ? $file : json_encode($file));

        if ($levels !== null) {
            file_put_contents($base . DIRECTORY_SEPARATOR . 'standard-levels.json', json_encode($levels));
        }

        return new PackBuilder(null, $base . DIRECTORY_SEPARATOR . 'curation');
    }

    public function test_a_curation_file_gives_the_pack_competencies_items_and_role_requirements(): void
    {
        $this->retail();
        $draft = $this->builderWithCuration(['source_note' => 'Test note', 'competencies' => [
            ['code' => 'RT-1', 'name' => 'Customer care', 'description' => 'Looks after customers', 'competency_type' => 'Functional', 'items' => [
                ['type' => 'skill', 'label' => 'Greeting customers'], ['type' => 'knowledge', 'label' => 'Returns policy'], ['type' => 'behaviour', 'label' => 'Greeting customers'],
                ['type' => 'skill', 'label' => '  greeting   customers '], ['type' => 'nonsense', 'label' => 'Dropped'], ['type' => 'ability', 'label' => ''],
            ], 'roles' => [
                ['role' => 'buyer', 'level' => 4],
                ['role' => 'Nobody Here', 'level' => 3],
                ['match' => '(manager|head)', 'exclude' => 'regional', 'level' => 3, 'senior_level' => 5],
            ]],
            ['code' => 'RT-2', 'name' => 'Empty', 'items' => [['type' => 'skill', 'label' => '']]],
            ['code' => 'rt-1', 'name' => 'Duplicate code', 'items' => [['type' => 'skill', 'label' => 'x']]],
        ]])->build('Retail');

        $this->assertSame(['RT-1'], array_column($draft['competencies'], 'code'), 'a competency with no usable item and a repeated code are left out');
        $this->assertSame('functional', $draft['competencies'][0]['competency_type']);
        $this->assertSame('Test note', $draft['source_note']);

        // one item per (type, label): the padded repeat collapses, the same words as a behaviour stay a separate item, bad rows are not items
        $this->assertSame(['behaviour', 'knowledge', 'skill'], collect($draft['items'])->pluck('kasba_type')->sort()->values()->all());
        $this->assertCount(3, $draft['competency_items']);
        $refs = array_column($draft['items'], 'ref');
        foreach ($draft['competency_items'] as $ci) {
            $this->assertContains($ci['item_ref'], $refs);
        }

        // requirements: an exact name (case-insensitive), a rule, the senior level, and the one that names no role is counted
        $byRole = collect($draft['role_competencies'])->keyBy('role_ref');
        $buyer = collect($draft['roles'])->firstWhere('jobrole', 'Buyer');
        $manager = collect($draft['roles'])->firstWhere('jobrole', 'Store Manager');
        $regional = collect($draft['roles'])->firstWhere('jobrole', 'Regional Head');
        $this->assertSame(4, $byRole[$buyer['ref']]['required_proficiency']);
        $this->assertSame(5, $byRole[$manager['ref']]['required_proficiency'], 'a role whose name says manager takes the senior level');
        $this->assertFalse($byRole->has($regional['ref']), 'the exclude pattern keeps a role out');
        $this->assertNotNull($this->exclusion($draft, 'role_competencies', 'not in the pack'));
        $this->assertNotNull($this->exclusion($draft, 'competencies', 'no usable KASBA item'));
        $this->assertNotNull($this->exclusion($draft, 'competencies', 'the same code appears twice'));
    }

    public function test_curated_content_is_stored_with_the_pack_and_counted(): void
    {
        $this->retail();
        $builder = $this->builderWithCuration(['competencies' => [['code' => 'RT-1', 'name' => 'Customer care', 'items' => [['type' => 'skill', 'label' => 'Greeting customers']], 'levels' => [['level' => 1, 'descriptor' => 'Needs help'], ['level' => 9, 'descriptor' => 'Out of range']], 'roles' => [['role' => 'Buyer']]]]]);

        $id = $builder->persist($builder->build('Retail'), null, null, true);

        $pack = DB::table('industry_packs')->where('id', $id)->first();
        $this->assertSame([1, 1, 1, 1], [(int) $pack->competencies_count, (int) $pack->items_count, (int) $pack->competency_items_count, (int) $pack->role_competencies_count]);
        $this->assertSame(1, DB::table('industry_pack_competency_levels')->where('pack_id', $id)->count(), 'only levels 1 to 5 are kept');
        $this->assertSame(3, (int) DB::table('industry_pack_role_competencies')->where('pack_id', $id)->value('required_proficiency'), 'a requirement with no level means level 3');
    }

    public function test_competencies_are_filed_by_type_and_category_in_the_groups_the_seed_would_make(): void
    {
        $this->retail();
        $draft = $this->builderWithCuration(['competencies' => [
            ['code' => 'A1', 'name' => 'First', 'competency_type' => 'technical', 'category' => 'Sales', 'items' => [['type' => 'skill', 'label' => 'x1']]],
            ['code' => 'A2', 'name' => 'Second', 'competency_type' => 'Technical', 'category' => 'sales', 'items' => [['type' => 'skill', 'label' => 'x2']]],
            ['code' => 'B1', 'name' => 'Third', 'competency_type' => 'behavior', 'items' => [['type' => 'skill', 'label' => 'x3']]],
            ['code' => 'M1', 'name' => 'Fourth', 'competency_type' => 'migrated', 'category' => 'Ignored', 'items' => [['type' => 'skill', 'label' => 'x4']]],
            ['code' => 'N1', 'name' => 'Fifth', 'items' => [['type' => 'skill', 'label' => 'x5']]],
        ]])->build('Retail');

        $by = collect($draft['taxonomy'])->keyBy('name');
        $groups = collect($draft['taxonomy'])->whereNull('parent_ref')->pluck('name')->sort()->values()->all();
        $this->assertSame(['Behavioural', 'Technical'], $groups, 'Behavior is written Behavioural, as capability:taxonomy-seed merges it, and "technical" and "Technical" are one group');
        $this->assertCount(4, $draft['taxonomy'], 'Technical, Technical/Sales (once for Sales and sales), Behavioural, Behavioural/General');

        $ref = fn (string $code) => collect($draft['competencies'])->firstWhere('code', $code)['taxonomy_ref'];
        $this->assertSame($ref('A1'), $ref('A2'));
        $this->assertSame('General', collect($draft['taxonomy'])->firstWhere('ref', $ref('B1'))['name'], 'no category named: General, the category the seed uses');
        $this->assertNull($ref('M1'), 'a type that only says how the competency arrived is not a group');
        $this->assertNull($ref('N1'), 'a competency with no type is not filed');
        $this->assertSame('Technical', $by['Sales']['parent_ref'] === null ? '' : collect($draft['taxonomy'])->firstWhere('ref', $by['Sales']['parent_ref'])['name']);
    }

    public function test_frameworks_are_checked_a_competency_belongs_to_one_and_an_unknown_member_is_dropped(): void
    {
        $this->retail();
        $draft = $this->builderWithCuration(['competencies' => [
            ['code' => 'A1', 'name' => 'First', 'competency_type' => 'technical', 'items' => [['type' => 'skill', 'label' => 'x1']]],
            ['code' => 'A2', 'name' => 'Second', 'competency_type' => 'technical', 'items' => [['type' => 'skill', 'label' => 'x2']]],
        ], 'frameworks' => [
            ['name' => 'Buying', 'description' => 'For the buyer', 'version' => '1.0', 'jobrole' => 'buyer', 'competencies' => [['code' => 'A1', 'level' => 9], ['code' => 'GHOST', 'level' => 3]]],
            ['name' => 'Again', 'competencies' => [['code' => 'A1', 'level' => 3], ['code' => 'A2']]],
            ['name' => ' BUYING ', 'competencies' => [['code' => 'A2', 'level' => 3]]],
            ['name' => 'Empty', 'competencies' => [['code' => 'GHOST2']]],
            ['name' => '', 'competencies' => [['code' => 'A2']]],
        ]])->build('Retail');

        $this->assertSame(['Buying', 'Again'], array_column($draft['frameworks'], 'name'));
        $buyer = collect($draft['roles'])->firstWhere('jobrole', 'Buyer');
        $this->assertSame($buyer['ref'], $draft['frameworks'][0]['role_ref'], 'the role named by the framework is found by name');
        $items = collect($draft['framework_items']);
        $this->assertSame(5, $items->firstWhere('competency_code', 'A1')['required_proficiency'], 'a default level above 5 is held at 5');
        $this->assertSame(['A1', 'A2'], $items->pluck('competency_code')->sort()->values()->all(), 'A1 only in the first framework, A2 in the second, the ghost nowhere');
        $this->assertNotNull($this->exclusion($draft, 'frameworks', 'is not a competency of this pack'));
        $this->assertNotNull($this->exclusion($draft, 'frameworks', 'can belong to only one framework'));
        $this->assertNotNull($this->exclusion($draft, 'frameworks', 'the same framework name appears twice'));
        $this->assertNotNull($this->exclusion($draft, 'frameworks', 'no member left'));
        $this->assertNotNull($this->exclusion($draft, 'frameworks', 'no name'));
    }

    public function test_the_standard_levels_travel_with_the_pack_and_the_count_is_the_five_level_scale(): void
    {
        $this->retail();
        $level = fn (int $n, string $word) => ['level' => $n, 'word' => $word, 'description' => $word . ' text'];
        $builder = $this->builderWithCuration(['competencies' => []], [
            'org' => [$level(1, 'One'), $level(2, 'Two'), $level(3, 'Three'), $level(4, 'Four'), $level(5, 'Five'), $level(6, 'Six')],
            'knowledge' => [$level(1, 'K1'), $level(2, 'K2'), ['level' => 2, 'word' => 'again'], ['level' => 3, 'word' => '']],
        ]);

        $draft = $builder->build('Retail');
        $this->assertCount(7, $draft['levels'], 'org 1-5 and knowledge 1-2: a sixth level, a repeated level and a level with no word are not kept');

        $id = $builder->persist($draft);
        $pack = DB::table('industry_packs')->where('id', $id)->first();
        $this->assertSame(5, (int) $pack->levels_count, 'the number beside the tick is the scale, not the descriptors');
        $this->assertSame(7, DB::table('industry_pack_levels')->where('pack_id', $id)->count());
        $this->assertSame(['One', 'Five'], [DB::table('industry_pack_levels')->where('pack_id', $id)->where('scale', 'org')->where('level', 1)->value('word'), DB::table('industry_pack_levels')->where('pack_id', $id)->where('scale', 'org')->where('level', 5)->value('word')]);
    }

    public function test_a_curation_file_that_is_not_valid_stops_the_build(): void
    {
        $this->retail();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not valid JSON');
        $this->builderWithCuration('{ "competencies": [ ')->build('Retail');
    }

    public function test_education_gets_the_roles_of_early_childhood_and_of_training_and_adult_education(): void
    {
        DB::table('s_industries')->insert([
            ['industries' => 'Education', 'department' => 'Early Years', 'sub_department' => 'Early Years'],
            ['industries' => 'Training and Adult Education', 'department' => 'Adult Learning', 'sub_department' => 'Adult Learning'],
        ]);
        DB::table('s_jobrole')->insert([
            ['id' => 71, 'sector' => 'Early Childhood', 'track' => 'Early Years', 'jobrole' => 'Teacher', 'type' => 'S', 'status' => 'Active'],
            ['id' => 72, 'sector' => 'Training and Adult Education', 'track' => 'Adult Learning', 'jobrole' => 'Trainer', 'type' => 'S', 'status' => 'Active'],
        ]);
        DB::table('s_jobrole_task')->insert([
            ['sector' => 'Early Childhood', 'track' => 'Early Years', 'jobrole' => 'Teacher', 'task' => 'Teach a class'],
            ['sector' => 'Training and Adult Education', 'track' => 'Adult Learning', 'jobrole' => 'Trainer', 'task' => 'Run a workshop'],
        ]);

        $education = (new PackBuilder())->build('Education');
        $this->assertSame(['Adult Learning', 'Early Years'], array_column($education['departments'], 'name'));
        $this->assertSame(['Teacher', 'Trainer'], collect($education['roles'])->pluck('jobrole')->sort()->values()->all());

        $adult = (new PackBuilder())->build('Training and Adult Education');
        $this->assertSame(['Trainer'], collect($adult['roles'])->pluck('jobrole')->all(), 'that industry keeps its own pack');
    }

    // ── writing ─────────────────────────────────────────────────────────────────────────────────────

    public function test_persist_writes_a_draft_and_an_identical_rebuild_writes_nothing(): void
    {
        $this->retail();
        $builder = new PackBuilder();

        $first = $builder->persist($builder->build('Retail'), 7, 'test');

        $this->assertNotNull($first);
        $pack = DB::table('industry_packs')->where('id', $first)->first();
        $this->assertSame('draft', $pack->status);
        $this->assertSame(1, (int) $pack->version);
        $this->assertSame(7, (int) $pack->built_by);
        $this->assertSame(3, (int) $pack->roles_count);
        $this->assertSame(5, (int) $pack->tasks_count);
        $this->assertSame(3, (int) $pack->departments_count);
        $this->assertSame(3, DB::table('industry_pack_roles')->where('pack_id', $first)->count());
        $this->assertSame(5, DB::table('industry_pack_tasks')->where('pack_id', $first)->count());
        $this->assertSame(3, DB::table('industry_pack_role_skills')->where('pack_id', $first)->count());

        $this->assertNull($builder->persist($builder->build('Retail')), 'the same content is not written twice');
        $this->assertSame(1, DB::table('industry_packs')->count());
        $this->assertSame(3, DB::table('industry_pack_roles')->count());
    }

    public function test_a_changed_catalogue_becomes_the_next_version_and_a_published_pack_is_never_edited(): void
    {
        $this->retail();
        $builder = new PackBuilder();

        $v1 = $builder->persist($builder->build('Retail'), null, null, true);
        $this->assertSame('published', DB::table('industry_packs')->where('id', $v1)->value('status'));
        $this->assertNotNull(DB::table('industry_packs')->where('id', $v1)->value('published_at'));

        DB::table('s_jobrole_task')->insert(['sector' => 'Retail', 'track' => 'Merchandising', 'jobrole' => 'Buyer', 'task' => 'Review suppliers']);
        $v2 = $builder->persist($builder->build('Retail'));

        $this->assertNotSame($v1, $v2);
        $this->assertSame(2, (int) DB::table('industry_packs')->where('id', $v2)->value('version'));
        $this->assertSame(5, DB::table('industry_pack_tasks')->where('pack_id', $v1)->count(), 'version 1 is untouched');
        $this->assertSame(6, DB::table('industry_pack_tasks')->where('pack_id', $v2)->count());
    }

    public function test_publishing_an_unchanged_draft_freezes_it_without_a_new_version(): void
    {
        $this->retail();
        $builder = new PackBuilder();

        $draftId = $builder->persist($builder->build('Retail'));
        $this->assertNull($builder->persist($builder->build('Retail'), null, null, true));

        $this->assertSame(1, DB::table('industry_packs')->count());
        $this->assertSame('published', DB::table('industry_packs')->where('id', $draftId)->value('status'));
    }

    public function test_an_identical_rebuild_has_the_same_content_hash(): void
    {
        $this->retail();

        $this->assertSame((new PackBuilder())->build('Retail')['content_hash'], (new PackBuilder())->build('Retail')['content_hash']);
    }

    // ── the command ─────────────────────────────────────────────────────────────────────────────────

    public function test_the_command_is_a_dry_run_unless_told_otherwise_and_writes_a_report(): void
    {
        $this->retail();
        $report = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'industry-pack-report-' . uniqid() . '.md';

        $this->artisan('industry-pack:build', ['--industry' => 'Retail', '--report' => $report])
            ->expectsOutputToContain('DRY RUN')
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('industry_packs')->count(), 'a dry run writes nothing');
        $text = (string) file_get_contents($report);
        $this->assertStringContainsString('**DRY RUN**', $text);
        $this->assertStringContainsString('| Retail |', $text);
        $this->assertStringContainsString('merged into the role of the same name', $text);
        @unlink($report);
    }

    public function test_the_command_applies_only_when_asked_and_a_rerun_changes_nothing(): void
    {
        $this->retail();
        $report = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'industry-pack-report-' . uniqid() . '.md';

        $this->artisan('industry-pack:build', ['--industry' => 'Retail', '--apply' => true, '--report' => $report])->assertExitCode(0);
        $this->assertSame(1, DB::table('industry_packs')->count());

        $this->artisan('industry-pack:build', ['--industry' => 'Retail', '--apply' => true, '--report' => $report])
            ->expectsOutputToContain('unchanged')
            ->assertExitCode(0);
        $this->assertSame(1, DB::table('industry_packs')->count());
        @unlink($report);
    }

    public function test_the_command_refuses_publish_without_apply_and_an_industry_that_is_not_in_the_list(): void
    {
        $this->retail();

        $this->artisan('industry-pack:build', ['--publish' => true])->assertExitCode(2);
        $this->artisan('industry-pack:build', ['--industry' => 'Nowhere'])->assertExitCode(2);
        $this->assertSame(0, DB::table('industry_packs')->count());
    }
}
