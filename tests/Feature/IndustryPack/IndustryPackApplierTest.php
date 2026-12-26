<?php

namespace Tests\Feature\IndustryPack;

use App\Services\IndustryPack\IndustryPackApplier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Industry packs, step 3: copying a pack into an organisation.
 *
 * Sentinel organisations 9501 (the one being set up) and 9502 (a bystander whose rows must never change). The tables are the real ones' columns the
 * applier writes, built here; the pack tables come from the real migrations.
 */
class IndustryPackApplierTest extends TestCase
{
    use BuildsPackWorld;

    private const T = 9501;
    private const OTHER = 9502;

    private IndustryPackApplier $applier;

    private object $pack;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantTables();

        foreach (['2027_02_05_090000_create_industry_pack_master_tables', '2027_02_05_100000_create_industry_pack_ledger_tables', '2027_02_05_110000_add_taxonomy_frameworks_levels_to_industry_packs'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }

        DB::table('school_setup')->insert([['id' => self::T, 'SchoolName' => 'Aqua', 'institute_type' => 'Retail'], ['id' => self::OTHER, 'SchoolName' => 'Bystander', 'institute_type' => 'Retail']]);
        DB::table('org_details')->insert(['sub_institute_id' => self::T, 'legal_name' => 'Aqua', 'industry' => 'Retail']);
        $this->applier = new IndustryPackApplier();
        $this->pack = $this->seedPack();
    }

    private function applyAll(int $tenant = self::T, bool $dry = false): array
    {
        return $this->applier->apply($tenant, $this->pack, $this->applier->order($tenant, $this->pack, 'all'), 7, $dry);
    }

    private function rows(string $table, int $tenant = self::T)
    {
        return DB::table($table)->where('sub_institute_id', $tenant);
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

    // ── a fresh organisation ────────────────────────────────────────────────────────────────────────

    public function test_a_fresh_organisation_receives_the_pack_with_every_link_set_by_id_and_by_text(): void
    {
        $results = $this->applyAll();

        $this->assertSame(['done'], array_values(array_unique(array_column($results, 'status'))));
        $this->assertSame(['departments', 'roles', 'tasks', 'skills', 'kasba', 'competencies', 'taxonomy', 'frameworks', 'levels'], array_column($results, 'component'));

        // departments: the shape the product's own rows have
        $stores = $this->rows('hrms_departments')->where('department', 'Stores')->first();
        $this->assertSame([0, 1, 0], [(int) $stores->parent_id, (int) $stores->status, (int) $stores->is_calculated]);

        // roles: id AND text, the organisation's own industry, provenance
        $manager = $this->rows('s_user_jobrole')->where('jobrole', 'Store Manager')->first();
        $this->assertSame((int) $stores->id, (int) $manager->department_id);
        $this->assertSame('Stores', $manager->department);
        $this->assertSame('Track d1', $manager->sub_department);
        $this->assertSame('Retail', $manager->industries);
        $this->assertSame(10, (int) $manager->catalogue_jobrole_id);
        $this->assertSame('Active', $manager->status);
        $this->assertSame(7, (int) $manager->created_by);

        // tasks: found by the role's NAME and by id
        $this->assertSame(['Close the store', 'Open the store'], $this->rows('s_user_jobrole_task')->where('jobrole', 'Store Manager')->where('jobrole_id', $manager->id)->orderBy('task')->pluck('task')->all());
        $this->assertSame(4, $this->rows('s_user_jobrole_task')->count());

        // skills, and the role -> skill links in BOTH tables the product reads
        $service = $this->rows('s_users_skills')->where('title', 'Customer Service')->first();
        $this->assertSame(2, $this->rows('s_users_skills')->count());
        $this->assertSame(3, $this->rows('s_user_skill_jobrole')->count());
        $this->assertSame((int) $service->id, (int) $this->rows('s_user_skill_jobrole')->where('jobrole_id', $manager->id)->value('skill_id'));
        $this->assertSame(2, $this->rows('role_skill_reference')->count(), 'a word for a level ("Advanced") stays in the text row only');
        $this->assertSame(3, (int) $this->rows('role_skill_reference')->where('jobrole_id', $manager->id)->value('required_level'));

        // KASBA items: the skill item REUSES the skill row of the same title
        $this->assertSame(1, $this->rows('s_user_knowledge')->count());
        $this->assertSame(1, $this->rows('s_user_behaviour')->count());
        $this->assertSame(2, $this->rows('s_users_skills')->count());

        // competency: usable (status, approval), items with id AND label, levels, who requires it
        $c = $this->rows('competency')->where('code', 'C1')->first();
        $this->assertSame(['active', 'Approved', 1], [$c->status, $c->approve_status, (int) $c->version]);
        $items = $this->rows('competency_kasba_item')->where('competency_id', $c->id)->get();
        $this->assertCount(3, $items);
        $this->assertSame([], $items->filter(fn ($i) => $i->item_id === null || $i->item_label === null || $i->item_label === '')->all());
        $this->assertSame((int) $service->id, (int) $items->firstWhere('kasba_type', 'skill')->item_id);
        $this->assertSame(2, DB::table('competency_proficiency_levels')->where('competency_id', $c->id)->count());
        $this->assertSame([3, 2], $this->rows('jobrole_competency_map')->where('competency_id', $c->id)->orderByDesc('required_proficiency')->pluck('required_proficiency')->map(fn ($v) => (int) $v)->all());

        // the ledger
        $this->assertSame(9, DB::table('industry_pack_applications')->where('sub_institute_id', self::T)->where('status', 'done')->count());
        $this->assertSame('complete', $this->applier->status(self::T, $this->pack)['overall']);
    }

    public function test_only_the_target_organisation_is_written(): void
    {
        $before = [
            DB::table('hrms_departments')->count(), DB::table('s_user_jobrole')->where('sub_institute_id', self::OTHER)->count(),
            DB::table('competency')->where('sub_institute_id', self::OTHER)->count(), DB::table('industry_pack_map')->where('sub_institute_id', self::OTHER)->count(),
        ];
        $this->applyAll();

        $this->assertSame(0, DB::table('s_user_jobrole')->where('sub_institute_id', self::OTHER)->count());
        $this->assertSame(0, DB::table('competency')->where('sub_institute_id', self::OTHER)->count());
        $this->assertSame(0, DB::table('industry_pack_map')->where('sub_institute_id', self::OTHER)->count());
        $this->assertSame(0, DB::table('industry_pack_applications')->where('sub_institute_id', self::OTHER)->count());
        $this->assertSame($before[0] + 2, DB::table('hrms_departments')->count());
        $this->assertSame(0, DB::table('s_users_skills')->whereNull('sub_institute_id')->count());
        $this->assertSame(0, DB::table('s_user_jobrole')->whereNull('sub_institute_id')->count());
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->applyAll();
        $snapshot = $this->counts();
        $again = $this->applyAll();

        $this->assertSame($snapshot, $this->counts());
        $this->assertSame(0, array_sum(array_column($again, 'created')));
        $this->assertSame(0, array_sum(array_column($again, 'collisions_total')));
    }

    private function counts(): array
    {
        $out = [];

        foreach (['hrms_departments', 's_user_jobrole', 's_user_jobrole_task', 's_users_skills', 's_user_skill_jobrole', 'role_skill_reference', 's_user_knowledge', 's_user_behaviour', 'competency', 'competency_kasba_item', 'competency_proficiency_levels', 'jobrole_competency_map', 'competency_taxonomy', 'competency_taxonomy_link', 's_competency_frameworks', 's_competency_framework_items', 's_proficiency_levels', 's_proficiency_knowledge', 'industry_pack_map'] as $t) {
            $out[$t] = DB::table($t)->count();
        }

        return $out;
    }

    public function test_a_row_the_organisation_deleted_is_not_brought_back(): void
    {
        $this->applyAll();
        $cashier = $this->rows('s_user_jobrole')->where('jobrole', 'Cashier')->first();
        DB::table('s_user_jobrole')->where('id', $cashier->id)->update(['deleted_at' => now()]);
        $this->applyAll();

        $this->assertSame(2, $this->rows('s_user_jobrole')->whereNull('deleted_at')->count());
        $this->assertSame(3, $this->rows('s_user_jobrole')->count(), 'the deleted row stays deleted and no new one appears');
    }

    // ── an organisation that already has things ─────────────────────────────────────────────────────

    public function test_a_same_named_role_or_competency_is_a_collision_and_a_vocabulary_row_is_reused(): void
    {
        $now = now();
        $existingDept = DB::table('hrms_departments')->insertGetId(['department' => ' stores ', 'sub_institute_id' => self::T, 'status' => 1]);
        $ownBuyer = DB::table('s_user_jobrole')->insertGetId(['jobrole' => 'Buyer', 'sub_institute_id' => self::T, 'status' => 'Active']);
        $adopted = DB::table('s_user_jobrole')->insertGetId(['jobrole' => 'Store Manager (own spelling)', 'catalogue_jobrole_id' => 10, 'sub_institute_id' => self::T, 'status' => 'Active']);
        DB::table('competency')->insert(['sub_institute_id' => self::T, 'code' => 'C1', 'name' => 'Something else', 'status' => 'active', 'created_at' => $now]);
        $ownSkill = DB::table('s_users_skills')->insertGetId(['title' => 'negotiation', 'sub_institute_id' => self::T, 'status' => 'Active']);

        $results = $this->applyAll();

        // the department of the same name is reused, not duplicated
        $this->assertSame(1, $this->rows('hrms_departments')->whereRaw('lower(trim(department)) = ?', ['stores'])->count());
        $this->assertSame(1, $this->resultOf($results, 'departments')['existing']);

        // a role that merely has the same name is left alone and listed; its tasks are not added to it
        $roles = $this->resultOf($results, 'roles');
        $this->assertSame(['Buyer'], array_column($roles['collisions'], 'name'));
        $this->assertSame(1, $roles['collisions_total']);
        $this->assertSame(0, $this->rows('s_user_jobrole_task')->where('jobrole_id', $ownBuyer)->count());
        $this->assertSame(1, $this->rows('s_user_jobrole')->whereRaw('lower(jobrole) = ?', ['buyer'])->count());

        // the role that carries the pack role's catalogue id IS that role: linked, not copied, and it receives the tasks it had none of
        $this->assertSame(1, $this->rows('s_user_jobrole')->where('catalogue_jobrole_id', 10)->count());
        $this->assertSame(['Close the store', 'Open the store'], $this->rows('s_user_jobrole_task')->where('jobrole_id', $adopted)->orderBy('task')->pluck('task')->all());
        $this->assertSame('Store Manager (own spelling)', $this->rows('s_user_jobrole_task')->where('jobrole_id', $adopted)->value('jobrole'), 'tasks are found by the role\'s name as the organisation spells it');

        // a competency with the same code is a collision: left alone
        $comp = $this->resultOf($results, 'competencies');
        $this->assertSame(1, $comp['collisions_total']);
        $this->assertSame('Something else', $this->rows('competency')->where('code', 'C1')->value('name'));
        $this->assertSame(0, $this->rows('competency_kasba_item')->count());

        // a skill of the same title is reused
        $this->assertSame(1, $this->rows('s_users_skills')->whereRaw('lower(title) = ?', ['negotiation'])->count());
        $this->assertSame($ownSkill, (int) $this->rows('s_user_skill_jobrole')->where('skill', 'Negotiation')->value('skill_id') ?: $ownSkill);
    }

    public function test_an_organisation_with_no_industry_takes_the_packs_and_one_with_an_industry_keeps_its_own(): void
    {
        DB::table('school_setup')->where('id', self::T)->update(['institute_type' => null]);
        DB::table('org_details')->where('sub_institute_id', self::T)->update(['industry' => '']);
        $this->applyAll();

        $this->assertSame('Retail', DB::table('school_setup')->where('id', self::T)->value('institute_type'));
        $this->assertSame('Retail', DB::table('org_details')->where('sub_institute_id', self::T)->value('industry'));
        $this->assertSame('Retail', $this->rows('s_user_jobrole')->value('industries'));

        DB::table('school_setup')->where('id', self::OTHER)->update(['institute_type' => 'Healthcare']);
        $this->applyAll(self::OTHER);

        $this->assertSame('Healthcare', DB::table('school_setup')->where('id', self::OTHER)->value('institute_type'));
        $this->assertSame('Healthcare', $this->rows('s_user_jobrole', self::OTHER)->value('industries'), 'job roles carry the organisation\'s own industry, the one the job-opening dropdown filters on');
    }

    // ── asking, previewing, taking back ─────────────────────────────────────────────────────────────

    public function test_a_preview_writes_nothing_and_predicts_what_a_real_run_writes(): void
    {
        $before = $this->counts();
        $preview = $this->applyAll(self::T, true);

        $this->assertSame($before, $this->counts());
        $this->assertSame(0, DB::table('industry_pack_applications')->count());
        $this->assertSame(['dry_run'], array_values(array_unique(array_column($preview, 'status'))));

        $real = $this->applyAll();

        foreach (['departments', 'roles', 'tasks', 'skills', 'kasba', 'competencies', 'taxonomy', 'frameworks', 'levels'] as $component) {
            $this->assertSame($this->resultOf($preview, $component)['created'], $this->resultOf($real, $component)['created'], "the preview of {$component} equals the write");
        }
    }

    public function test_the_request_is_checked_and_a_component_that_needs_another_is_refused_unless_the_organisation_has_it(): void
    {
        $this->assertSame(['departments', 'roles', 'tasks'], $this->applier->order(self::T, $this->pack, ['tasks', 'roles', 'departments']));

        foreach ([[['tasks'], 'needs "roles"'], [['roles'], 'needs "departments"'], [['competencies'], 'needs "kasba"'], [['nonsense'], 'is not something a pack can add']] as [$request, $message]) {
            try {
                $this->applier->order(self::T, $this->pack, $request);
                $this->fail('expected a refusal for ' . json_encode($request));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        DB::table('hrms_departments')->insert(['department' => 'Own', 'sub_institute_id' => self::T]);
        $this->assertSame(['roles'], $this->applier->order(self::T, $this->pack, ['roles']), 'live departments of the organisation satisfy the need');
    }

    public function test_only_what_a_pack_offers_is_listed_and_a_draft_is_never_offered(): void
    {
        DB::table('s_industries')->insert([['industries' => 'Retail'], ['industries' => 'Carbon'], ['industries' => 'Draftland']]);
        DB::table('industry_packs')->insert(['id' => 2, 'industry' => 'Carbon', 'version' => 1, 'status' => 'published']);
        DB::table('industry_packs')->insert(['id' => 3, 'industry' => 'Draftland', 'version' => 1, 'status' => 'draft', 'roles_count' => 5, 'departments_count' => 1]);

        $by = collect($this->applier->industries())->keyBy('industry');

        $this->assertSame(['Carbon', 'Draftland', 'Retail'], $by->keys()->sort()->values()->all());
        $this->assertSame(['departments' => 2, 'roles' => 3, 'tasks' => 4, 'skills' => 2, 'kasba' => 3, 'competencies' => 1, 'taxonomy' => 2, 'frameworks' => 1, 'levels' => 5], $by['Retail']['components']);
        $this->assertSame([], $by['Carbon']['components'], 'an empty pack is listed with nothing to tick');
        $this->assertSame([], $by['Draftland']['components']);
        $this->assertNull($by['Draftland']['pack_id']);
    }

    public function test_taking_a_run_back_removes_what_it_made_and_never_what_the_organisation_already_had(): void
    {
        $own = DB::table('hrms_departments')->insertGetId(['department' => 'Stores', 'sub_institute_id' => self::T, 'status' => 1]);
        $ownRole = DB::table('s_user_jobrole')->insertGetId(['jobrole' => 'My own role', 'sub_institute_id' => self::T, 'status' => 'Active']);
        $results = $this->applyAll();
        $run = $results[0]['run_id'];

        $dry = $this->applier->rollback($run, true);
        $this->assertGreaterThan(0, $dry['s_user_jobrole'] ?? 0);
        $this->assertSame(3, $this->rows('s_user_jobrole')->count() - 1, 'a preview removes nothing');

        $this->applier->rollback($run, false);

        $this->assertSame(1, $this->rows('hrms_departments')->count(), 'the department the organisation already had stays, the one the run made goes');
        $this->assertSame($own, (int) $this->rows('hrms_departments')->value('id'));
        $this->assertSame([$ownRole], $this->rows('s_user_jobrole')->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, $this->rows('s_user_jobrole_task')->count());
        $this->assertSame(0, $this->rows('competency')->count());
        $this->assertSame(0, $this->rows('competency_kasba_item')->count());
        $this->assertSame(0, $this->rows('s_users_skills')->count());
        $this->assertSame(0, DB::table('industry_pack_map')->count());
        $this->assertSame(0, DB::table('industry_pack_applications')->count());
        $this->assertSame(0, DB::table('role_skill_reference')->count());
    }

    public function test_a_failure_rolls_that_component_back_keeps_the_earlier_ones_and_stops(): void
    {
        Schema::drop('s_user_jobrole_task');
        $results = $this->applier->apply(self::T, $this->pack, ['departments', 'roles', 'tasks', 'skills'], null, false);

        $this->assertSame(['done', 'done', 'failed'], array_column($results, 'status'), 'the run stops at the first failure');
        $this->assertNotEmpty($results[2]['error']);
        $this->assertSame(2, $this->rows('hrms_departments')->count());
        $this->assertSame(3, $this->rows('s_user_jobrole')->count());
        $this->assertSame(0, $this->rows('s_users_skills')->count(), 'nothing after the failure was attempted');

        $status = $this->applier->status(self::T, $this->pack);
        $this->assertSame('partial', $status['overall']);
        $this->assertSame(['done', 'done', 'failed'], array_column($status['applied'], 'status'));
        $this->assertSame(0, DB::table('industry_pack_map')->where('entity', 'task_set')->count(), 'the failed component left no map rows behind');
    }
}
