<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CompetencyTaxonomyController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Competency Taxonomy: a small managed two-level tree (group, then category) that competencies are filed under (FO2; decisions DEC5 = A and DEC16 = A, 5 Dec 2026).
 *
 * The REAL controller is driven (only the login lookup is replaced by a subclass) on in-memory sqlite, with the two tables built by the DRAFT migration itself, so the code and the migration
 * cannot drift apart. Tenant ids 7101 / 7102 are sentinels.
 *
 * What is pinned, and why:
 *  - post then read: a group and a category are created and the tree comes back with them; a competency is filed, and the assignment, the queue and the counts all say so;
 *  - one name, once: two siblings cannot share a name even when only the capitals or the spacing differ (the seed's merge rule and this rule are the same idea);
 *  - two levels only, a node of another organisation is "not found" and nothing changes, and a bulk request that names one competency of another organisation changes nothing at all;
 *  - an empty node can be removed, one that still holds categories or competencies is refused with a sentence that names the count;
 *  - the old text is never touched: filing a competency leaves its `competency_type`, its approval state and its version exactly as they were (a category change does not re-open approval);
 *  - every change is audited in the same transaction (if the audit row cannot be written, the change is not kept);
 *  - the tables are NOT there yet (a back end deployed before the migration): every read answers "not available" and every write is refused with a sentence - no 500.
 */
class CompetencyTaxonomyTest extends TestCase
{
    private const T = 7101;

    private const OTHER = 7102;

    private const MIGRATION = '2027_01_10_090700_create_competency_taxonomy_tables.php';

    protected function setUp(): void
    {
        parent::setUp();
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
        DB::table('tbluser')->insert(['id' => 7, 'first_name' => 'Hira', 'last_name' => 'Manager']);
    }

    /** Builds the two tables with the DRAFT migration - or, once the lead has moved it, the real one. */
    private function withTaxonomyTables(): void
    {
        $real = database_path('migrations/' . self::MIGRATION);
        $path = is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/I-fo2/migration-draft/' . self::MIGRATION);
        (require $path)->up();
    }

    private function controller(int $tenant): CompetencyTaxonomyController
    {
        $controller = new class extends CompetencyTaxonomyController {
            public int $tenant = 0;

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 7];
            }
        };
        $controller->tenant = $tenant;

        return $controller;
    }

    private function reply($response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function tree(int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->index(Request::create('/x', 'GET')));
    }

    private function addNode(string $name, int $parent = 0, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->storeNode(Request::create('/x', 'POST', ['name' => $name, 'parent_id' => $parent])));
    }

    private function editNode(int $id, array $payload, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->updateNode(Request::create('/x', 'PUT', $payload), $id));
    }

    private function removeNode(int $id, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->destroyNode(Request::create('/x', 'DELETE'), $id));
    }

    private function file(array $competencyIds, ?int $categoryId, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->assign(Request::create('/x', 'POST', ['competency_ids' => $competencyIds, 'category_id' => $categoryId])));
    }

    private function assignmentsOf(array $ids, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->assignments(Request::create('/x', 'GET', ['ids' => implode(',', $ids)])));
    }

    private function queue(array $query = [], int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->competencies(Request::create('/x', 'GET', ['category_id' => 'none'] + $query)));
    }

    private function competency(string $name, int $tenant = self::T, array $over = []): int
    {
        return (int) DB::table('competency')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'code' => strtoupper(str_replace(' ', '-', $name)) . '-' . $tenant, 'name' => $name,
            'competency_type' => 'technical', 'approve_status' => 'Approved', 'version' => 3, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00',
        ]);
    }

    /** a group "Technical" with one category "Software", through the real endpoint; returns [groupId, categoryId] */
    private function groupAndCategory(int $tenant = self::T, string $group = 'Technical', string $category = 'Software'): array
    {
        $this->withTaxonomyTablesOnce();
        $g = $this->addNode($group, 0, $tenant);
        $this->assertSame(201, $g['status'], json_encode($g['body']));
        $c = $this->addNode($category, (int) $g['body']['data']['id'], $tenant);
        $this->assertSame(201, $c['status'], json_encode($c['body']));

        return [(int) $g['body']['data']['id'], (int) $c['body']['data']['id']];
    }

    private function withTaxonomyTablesOnce(): void
    {
        if (! Schema::hasTable('competency_taxonomy')) {
            $this->withTaxonomyTables();
        }
    }

    private function auditRows(string $action): array
    {
        return DB::table('s_competency_activity_log')->where('action', $action)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_a_group_and_a_category_are_created_and_come_back_in_the_tree_each_in_its_own_place(): void
    {
        $this->withTaxonomyTables();

        $group = $this->addNode('Technical');
        $this->assertSame(201, $group['status']);
        $this->assertSame(['id' => $group['body']['data']['id'], 'name' => 'Technical', 'parent_id' => 0, 'level' => 'group'], $group['body']['data']);

        $category = $this->addNode('Software engineering', (int) $group['body']['data']['id']);
        $this->assertSame(201, $category['status']);
        $this->assertSame('category', $category['body']['data']['level']);

        $read = $this->tree();
        $this->assertSame(200, $read['status']);
        $this->assertTrue($read['body']['data']['available']);
        $this->assertCount(1, $read['body']['data']['groups']);
        $g = $read['body']['data']['groups'][0];
        $this->assertSame('Technical', $g['name']);
        $this->assertSame(0, $g['competencies']);
        $this->assertSame([['id' => $category['body']['data']['id'], 'name' => 'Software engineering', 'competencies' => 0]], $g['categories']);

        $row = (array) DB::table('competency_taxonomy')->where('name', 'Software engineering')->first();
        $this->assertSame(self::T, (int) $row['sub_institute_id']);
        $this->assertSame((int) $group['body']['data']['id'], (int) $row['parent_id']);
        $this->assertSame(7, (int) $row['created_by']);
    }

    public function test_two_siblings_cannot_share_a_name_even_when_only_capitals_or_spacing_differ(): void
    {
        [$group] = $this->groupAndCategory();

        $this->assertSame(422, $this->addNode('technical')['status'], 'same group name, other capitals');
        $this->assertSame(422, $this->addNode('  TECHNICAL ')['status'], 'same group name, capitals and outer spaces');
        $this->assertSame(422, $this->addNode('Software', $group)['status'], 'the same category name in the same group');
        $this->assertSame(422, $this->addNode('SOFTWARE', $group)['status'], 'the same category name, other capitals');
        $this->assertSame(201, $this->addNode('Machine learning', $group)['status']);
        $this->assertSame(422, $this->addNode(' machine   LEARNING ', $group)['status'], 'inner runs of spaces count as one space');

        $this->assertSame(3, DB::table('competency_taxonomy')->count(), 'nothing was written by the refused ones');

        // the same word in ANOTHER group is fine - a category only has to be unique inside its group
        $other = $this->addNode('Functional');
        $this->assertSame(201, $this->addNode('Software', (int) $other['body']['data']['id'])['status']);
    }

    public function test_an_empty_or_over_long_name_is_refused_with_a_sentence(): void
    {
        $this->withTaxonomyTables();

        $blank = $this->addNode('   ');
        $this->assertSame(422, $blank['status']);
        $this->assertStringContainsString('name', strtolower($blank['body']['message']));

        $long = $this->addNode(str_repeat('a', 192));
        $this->assertSame(422, $long['status']);
        $this->assertSame(0, DB::table('competency_taxonomy')->count());
    }

    public function test_the_tree_has_two_levels_only_and_a_group_of_another_organisation_is_not_found(): void
    {
        [, $category] = $this->groupAndCategory();
        [$otherGroup] = $this->groupAndCategory(self::OTHER, 'Technical', 'Software');

        $deeper = $this->addNode('Too deep', $category);
        $this->assertSame(422, $deeper['status']);
        $this->assertStringContainsString('two levels', $deeper['body']['message']);

        $foreign = $this->addNode('Sneaky', $otherGroup);
        $this->assertSame(404, $foreign['status'], 'another organisation\'s group is "not found", never "forbidden"');
        $this->assertSame(0, DB::table('competency_taxonomy')->where('name', 'Sneaky')->count());
    }

    public function test_rename_and_move_change_only_what_was_sent_and_the_competencies_follow(): void
    {
        [$groupA, $category] = $this->groupAndCategory();
        $groupB = (int) $this->addNode('Functional')['body']['data']['id'];
        $one = $this->competency('Negotiation');
        $this->assertSame(200, $this->file([$one], $category)['status']);

        // a case-only rename of itself is allowed
        $renamed = $this->editNode($category, ['name' => 'SOFTWARE']);
        $this->assertSame(200, $renamed['status']);
        $this->assertSame('SOFTWARE', DB::table('competency_taxonomy')->where('id', $category)->value('name'));
        $this->assertSame((int) $groupA, (int) DB::table('competency_taxonomy')->where('id', $category)->value('parent_id'), 'a rename leaves the parent alone');

        // a move to another group
        $moved = $this->editNode($category, ['parent_id' => $groupB]);
        $this->assertSame(200, $moved['status']);
        $tree = $this->tree()['body']['data']['groups'];
        $byName = array_column($tree, null, 'name');
        $this->assertSame([], $byName['Technical']['categories']);
        $this->assertSame(1, $byName['Functional']['competencies'], 'the competency moved with its category');
        $this->assertSame('SOFTWARE', $byName['Functional']['categories'][0]['name']);

        // a group cannot be moved, and a rename onto a sibling is refused
        $this->assertSame(422, $this->editNode($groupA, ['parent_id' => $groupB])['status']);
        $second = (int) $this->addNode('Testing', $groupB)['body']['data']['id'];
        $this->assertSame(422, $this->editNode($second, ['name' => 'software'])['status']);
        $this->assertSame('Testing', DB::table('competency_taxonomy')->where('id', $second)->value('name'));
    }

    public function test_only_an_empty_node_can_be_removed_and_the_refusal_names_the_count(): void
    {
        [$group, $category] = $this->groupAndCategory();
        $a = $this->competency('Negotiation');
        $b = $this->competency('Coaching');
        $this->file([$a, $b], $category);

        $withCategories = $this->removeNode($group);
        $this->assertSame(409, $withCategories['status']);
        $this->assertStringContainsString('1 categor', $withCategories['body']['message']);

        $withCompetencies = $this->removeNode($category);
        $this->assertSame(409, $withCompetencies['status']);
        $this->assertStringContainsString('2 competencies', $withCompetencies['body']['message']);
        $this->assertSame(2, DB::table('competency_taxonomy_link')->count(), 'nothing was removed');

        // once the competencies are taken out (and one of them was deleted for real), the node goes
        $this->file([$a], null);
        DB::table('competency')->where('id', $b)->update(['deleted_at' => '2026-02-01 00:00:00']);
        $this->assertSame(200, $this->removeNode($category)['status']);
        $this->assertSame(0, DB::table('competency_taxonomy_link')->count(), 'the stale link of the deleted competency went with it');
        $this->assertSame(200, $this->removeNode($group)['status']);
        $this->assertSame(0, DB::table('competency_taxonomy')->count());
    }

    public function test_filing_competencies_is_posted_then_read_back_in_the_assignments_the_queue_and_the_counts(): void
    {
        [$group, $category] = $this->groupAndCategory();
        $a = $this->competency('Negotiation');
        $b = $this->competency('Coaching');
        $c = $this->competency('Budgeting');

        $this->assertSame(3, $this->tree()['body']['data']['needs_category'], 'everything starts in the queue');

        $filed = $this->file([$a, $b], $category);
        $this->assertSame(200, $filed['status']);
        $this->assertSame(2, $filed['body']['data']['changed']);
        $this->assertSame(0, $filed['body']['data']['unchanged']);

        $read = $this->assignmentsOf([$a, $b, $c]);
        $this->assertTrue($read['body']['data']['available']);
        $rows = array_column($read['body']['data']['assignments'], null, 'competency_id');
        $this->assertSame([$a, $b], array_keys($rows), 'only the two that were filed');
        $this->assertSame(['competency_id' => $a, 'category_id' => $category, 'category' => 'Software', 'group_id' => $group, 'group' => 'Technical'], $rows[$a]);

        $tree = $this->tree()['body']['data'];
        $this->assertSame(1, $tree['needs_category']);
        $this->assertSame(2, $tree['groups'][0]['competencies']);
        $this->assertSame(2, $tree['groups'][0]['categories'][0]['competencies']);

        $queue = $this->queue();
        $this->assertSame([$c], array_column($queue['body']['data'], 'id'), 'the queue lists only the one that has no category');
        $this->assertSame(1, $queue['body']['pagination']['total']);

        // the same request again changes nothing and says so
        $again = $this->file([$a, $b], $category);
        $this->assertSame(0, $again['body']['data']['changed']);
        $this->assertSame(2, $again['body']['data']['unchanged']);
        $this->assertSame(2, DB::table('competency_taxonomy_link')->count());

        // moving one to another category, and clearing one, are the same endpoint
        $other = (int) $this->addNode('Testing', $group)['body']['data']['id'];
        $this->assertSame(1, $this->file([$a], $other)['body']['data']['changed']);
        $this->assertSame(1, $this->file([$b], null)['body']['data']['changed']);
        $rows = array_column($this->assignmentsOf([$a, $b])['body']['data']['assignments'], null, 'competency_id');
        $this->assertSame('Testing', $rows[$a]['category']);
        $this->assertArrayNotHasKey($b, $rows);
        $this->assertSame(2, $this->tree()['body']['data']['needs_category']);
    }

    public function test_filing_refuses_a_group_another_organisations_category_and_a_competency_that_is_not_yours_and_changes_nothing(): void
    {
        [$group, $category] = $this->groupAndCategory();
        [, $foreignCategory] = $this->groupAndCategory(self::OTHER, 'Technical', 'Software');
        $mine = $this->competency('Negotiation');
        $theirs = $this->competency('Foreign skill', self::OTHER);

        $this->assertSame(422, $this->file([$mine], $group)['status'], 'a group is not a category');
        $this->assertSame(404, $this->file([$mine], $foreignCategory)['status'], 'another organisation\'s category is not found');
        $this->assertSame(404, $this->file([$mine, $theirs], $category)['status'], 'one foreign competency refuses the whole request');
        $this->assertSame(404, $this->file([999999], $category)['status']);
        $this->assertSame(422, $this->file([], $category)['status']);
        $this->assertSame(0, DB::table('competency_taxonomy_link')->count(), 'the valid one in the refused request was NOT filed either');

        DB::table('competency')->where('id', $mine)->update(['deleted_at' => '2026-02-01 00:00:00']);
        $this->assertSame(404, $this->file([$mine], $category)['status'], 'a deleted competency is not found');
    }

    public function test_one_organisation_never_sees_or_changes_the_other_organisations_tree_or_queue(): void
    {
        [$group, $category] = $this->groupAndCategory();
        $this->groupAndCategory(self::OTHER, 'Clinical', 'Nursing');
        $mine = $this->competency('Negotiation');
        $theirs = $this->competency('Triage', self::OTHER);
        $this->file([$mine], $category);

        $seen = $this->tree(self::OTHER)['body']['data'];
        $this->assertSame(['Clinical'], array_column($seen['groups'], 'name'));
        $this->assertSame(1, $seen['needs_category'], 'only the other organisation\'s own competency');

        $this->assertSame([$theirs], array_column($this->queue([], self::OTHER)['body']['data'], 'id'));
        $this->assertSame([], $this->assignmentsOf([$mine], self::OTHER)['body']['data']['assignments'], 'a colleague organisation\'s assignment is invisible');

        // writing to the other organisation's node
        $this->assertSame(404, $this->editNode($group, ['name' => 'Hijacked'], self::OTHER)['status']);
        $this->assertSame(404, $this->removeNode($category, self::OTHER)['status']);
        $this->assertSame('Technical', DB::table('competency_taxonomy')->where('id', $group)->value('name'));
        $this->assertSame(1, DB::table('competency_taxonomy')->where('id', $category)->count());
    }

    public function test_the_queue_leaves_out_archived_and_deleted_competencies_pages_and_searches_and_treats_a_dangling_link_as_unfiled(): void
    {
        [, $category] = $this->groupAndCategory();
        $ids = [];
        foreach (['Alpha', 'Bravo', 'Charlie', 'Delta'] as $name) {
            $ids[$name] = $this->competency($name);
        }
        $archived = $this->competency('Echo archived', self::T, ['approve_status' => 'Cancelled']);
        $deleted = $this->competency('Foxtrot deleted', self::T, ['deleted_at' => '2026-02-01 00:00:00']);
        $this->file([$ids['Alpha']], $category);

        $queue = $this->queue();
        $this->assertSame(['Bravo', 'Charlie', 'Delta'], array_column($queue['body']['data'], 'name'), 'in name order; not the filed, archived or deleted ones');
        $this->assertSame(3, $queue['body']['pagination']['total']);
        $this->assertNotContains($archived, array_column($queue['body']['data'], 'id'));
        $this->assertNotContains($deleted, array_column($queue['body']['data'], 'id'));
        $this->assertSame(3, $this->tree()['body']['data']['needs_category'], 'the count is the same population as the queue');

        $paged = $this->queue(['per_page' => 2, 'page' => 2]);
        $this->assertSame(['Delta'], array_column($paged['body']['data'], 'name'));
        $this->assertSame(2, $paged['body']['pagination']['last_page']);

        $this->assertSame(['Charlie'], array_column($this->queue(['search' => 'harl'])['body']['data'], 'name'));

        // a row shaped like a library list row, so the table can show it
        $row = $queue['body']['data'][0];
        foreach (['id', 'name', 'code', 'description', 'category', 'competency_type', 'proficiency_level', 'status', 'approve_status', 'created_at', 'updated_at', 'framework_id', 'taxonomy'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        $this->assertNull($row['taxonomy']);

        // a link whose category was removed by hand (no foreign keys here) counts as unfiled, never as filed under nothing
        DB::table('competency_taxonomy')->where('id', $category)->delete();
        $this->assertSame(4, $this->queue()['body']['pagination']['total']);
        $this->assertSame(4, $this->tree()['body']['data']['needs_category']);
    }

    public function test_the_competencies_of_one_category_can_be_listed_the_same_way(): void
    {
        [, $category] = $this->groupAndCategory();
        $a = $this->competency('Alpha');
        $b = $this->competency('Bravo');
        $archived = $this->competency('Echo archived', self::T, ['approve_status' => 'Cancelled']);
        $this->file([$a, $archived], $category);

        $read = $this->reply($this->controller(self::T)->competencies(Request::create('/x', 'GET', ['category_id' => $category])));
        $this->assertSame(200, $read['status']);
        $this->assertSame(['Alpha', 'Echo archived'], array_column($read['body']['data'], 'name'), 'a category lists everything filed in it, archived included (it is still filed there)');
        $this->assertSame('Software', $read['body']['data'][0]['taxonomy']['category']);
        $this->assertNotContains($b, array_column($read['body']['data'], 'id'));

        $missing = $this->reply($this->controller(self::T)->competencies(Request::create('/x', 'GET', ['category_id' => 999999])));
        $this->assertSame(404, $missing['status']);
    }

    public function test_filing_never_touches_the_competency_itself_so_it_cannot_reopen_approval(): void
    {
        [, $category] = $this->groupAndCategory();
        $id = $this->competency('Negotiation', self::T, ['competency_type' => 'migrated']);
        $before = (array) DB::table('competency')->where('id', $id)->first();

        $this->file([$id], $category);

        $this->assertSame($before, (array) DB::table('competency')->where('id', $id)->first(), 'type, approval state, version and dates are exactly as they were');
        $this->assertSame('migrated', DB::table('competency')->where('id', $id)->value('competency_type'), 'the old name stays');
    }

    public function test_every_change_leaves_one_audit_row_and_a_repeat_leaves_none(): void
    {
        [$group, $category] = $this->groupAndCategory();
        $this->assertCount(2, array_merge($this->auditRows('created_competency_group'), $this->auditRows('created_competency_category')), 'one row for the group, one for the category');

        $a = $this->competency('Negotiation');
        $b = $this->competency('Coaching');
        $this->file([$a, $b], $category);
        $rows = $this->auditRows('assigned_competency_category');
        $this->assertCount(2, $rows, 'one row per competency that really changed');
        $this->assertSame('competency', $rows[0]['subject_type']);
        $this->assertSame($a, (int) $rows[0]['subject_id']);
        $this->assertSame('Negotiation', $rows[0]['subject_name']);
        $this->assertStringContainsString('Technical › Software', $rows[0]['description']);
        $this->assertSame('Hira Manager', $rows[0]['actor_name']);
        $this->assertSame(self::T, (int) $rows[0]['sub_institute_id']);

        $this->file([$a, $b], $category);
        $this->assertCount(2, $this->auditRows('assigned_competency_category'), 'asking for what is already so writes nothing');

        $this->editNode($category, ['name' => 'Software engineering']);
        $this->assertCount(1, $this->auditRows('updated_competency_category'));
        $this->file([$a], null);
        $this->assertCount(3, $this->auditRows('assigned_competency_category'), 'clearing is one more row, and says it needs a category again');
        $cleared = $this->auditRows('assigned_competency_category')[2];
        $this->assertStringContainsString('needs a category', $cleared['description']);

        $this->removeNode((int) $this->addNode('Temporary', $group)['body']['data']['id']);
        $this->assertCount(1, $this->auditRows('deleted_competency_category'));
    }

    public function test_a_change_whose_audit_row_cannot_be_written_is_not_kept(): void
    {
        [, $category] = $this->groupAndCategory();
        $id = $this->competency('Negotiation');
        Schema::drop('s_competency_activity_log');

        try {
            $this->file([$id], $category);
            $this->fail('the audit row could not be written, so the request must not succeed');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }

        $this->assertSame(0, DB::table('competency_taxonomy_link')->count(), 'a state change with no audit row is worse than a refused one: it was rolled back');
    }

    public function test_before_the_migration_every_read_says_not_available_and_every_write_says_so_in_a_sentence(): void
    {
        $this->competency('Negotiation');

        $tree = $this->tree();
        $this->assertSame(200, $tree['status']);
        $this->assertFalse($tree['body']['data']['available']);
        $this->assertSame([], $tree['body']['data']['groups']);
        $this->assertNull($tree['body']['data']['needs_category'], 'no count: nothing is filed anywhere because nothing can be');

        $this->assertFalse($this->assignmentsOf([1])['body']['data']['available']);
        $queue = $this->queue();
        $this->assertSame(200, $queue['status']);
        $this->assertFalse($queue['body']['available']);
        $this->assertSame([], $queue['body']['data']);

        foreach ([$this->addNode('Technical'), $this->editNode(1, ['name' => 'x']), $this->removeNode(1), $this->file([1], 1)] as $write) {
            $this->assertSame(409, $write['status']);
            $this->assertStringContainsString('not set up', $write['body']['message']);
        }
    }

    public function test_a_same_named_table_of_another_shape_reads_as_absent(): void
    {
        Schema::create('competency_taxonomy', function ($t) {
            $t->bigIncrements('id');
            $t->string('label');
        });
        Schema::create('competency_taxonomy_link', function ($t) {
            $t->bigIncrements('id');
        });

        $this->assertFalse($this->tree()['body']['data']['available']);
        $this->assertSame(409, $this->addNode('Technical')['status']);
    }
}
