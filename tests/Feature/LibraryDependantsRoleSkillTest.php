<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\LibraryDependantsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsLegacyRatingWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * L1, track L1-B, consumer C1 (7 Dec 2026): "where is this skill used" before a delete. The count of role links used to read `s_user_skill_jobrole.skill_id`, a column that is NULL on all 87,804
 * old rows, so a skill with 100 role links looked unused. It now counts the role links through `role_skill_reference` (the migrated, de-duplicated reference), by key and inside the caller's
 * organisation. The old table stays as the by-name comparison that already feeds the "divergence" note, so held rows (a retired role, a skill not in the library) still show up as a difference.
 *
 * Pinned: the count is by key, another organisation's references are never counted, the competency items still count, a host without the new table answers as it did, and the number shown is the
 * number of references (not of old rows).
 */
class LibraryDependantsRoleSkillTest extends TestCase
{
    use BuildsLegacyRatingWorld;
    use CreatesEventStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRatingTables();
        $this->ratingWorld();
        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->string('skill')->nullable();
            $t->string('proficiency_level', 20)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // skill 101: three OLD rows by name in RT (skill_id NULL, as on every real row) = two references (roles 301, 302; the third old row is a duplicate of the first); one more old row in RO with the SAME title
        foreach ([['Auditor', 301], ['Chemist', 302], ['Auditor', 301]] as [$role, $roleId]) {
            DB::table('s_user_skill_jobrole')->insert(['jobrole' => $role, 'jobrole_id' => $roleId, 'skill' => 'Auditing and Assurance Standards', 'proficiency_level' => '3', 'sub_institute_id' => self::RT, 'skill_id' => null]);
        }
        DB::table('s_user_skill_jobrole')->insert(['jobrole' => 'Auditor', 'jobrole_id' => 401, 'skill' => 'Auditing and Assurance Standards', 'proficiency_level' => '3', 'sub_institute_id' => self::RO, 'skill_id' => null]);
        DB::table('s_user_skill_jobrole')->insert(['jobrole' => 'Auditor', 'jobrole_id' => 301, 'skill' => 'Own skill', 'proficiency_level' => '3', 'sub_institute_id' => self::RT, 'skill_id' => null]);
        foreach ([[1, self::RT, 301, 101], [2, self::RT, 302, 101], [3, self::RO, 401, 201], [4, self::RT, 301, 103]] as [$id, $tenant, $role, $skill]) {
            DB::table('role_skill_reference')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'jobrole_id' => $role, 'skill_item_id' => $skill, 'required_level' => 3, 'run_id' => 'run-test', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('competency_kasba_item')->insert(['sub_institute_id' => self::RT, 'competency_id' => 5002, 'kasba_type' => 'skill', 'item_id' => 101, 'weight' => 1]);
        Schema::create('jobrole_task_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_jobrole_task_id');
            $t->unsignedBigInteger('competency_id');
        });
    }

    /** @return array<string,mixed> */
    private function ask(int $skill, int $tenant = self::RT): array
    {
        $controller = new class($tenant) extends LibraryDependantsController {
            public function __construct(private int $tenantOfCaller)
            {
            }

            protected function resolveApiIdentity(Request $request)
            {
                return ['user' => (object) ['id' => 63], 'user_id' => 63, 'sub_institute_id' => $this->tenantOfCaller];
            }
        };
        $response = $controller->index(new Request(['kind' => 'skill', 'id' => $skill]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true)['data'];
    }

    public function test_a_skill_with_role_links_no_longer_looks_unused(): void
    {
        $data = $this->ask(101);

        $roleLine = collect($data['breakdown'])->firstWhere('label', 'job role mappings');
        $this->assertSame(2, $roleLine['count'], 'two references (the roles 301 and 302), not 0 and not three old rows');
        $this->assertSame(1, collect($data['breakdown'])->firstWhere('label', 'competency items')['count']);
        $this->assertSame(3, $data['total']);
        $this->assertSame('key', $data['basis']);
    }

    public function test_the_old_rows_by_name_still_feed_the_divergence_note_inside_the_organisation_only(): void
    {
        $data = $this->ask(101);

        // by name: 3 old rows of RT carry the title (the RO row is never counted); by key: 2 references; the competency item counts on both sides
        $this->assertSame(['by_text' => 4, 'difference' => 1], ['by_text' => $data['divergence']['by_text'], 'difference' => $data['divergence']['difference']]);
        $this->assertNull($this->ask(103)['divergence'], 'a skill with no old rows by name has nothing to say');
    }

    public function test_another_organisations_references_are_never_counted_and_its_skill_is_not_found(): void
    {
        $this->assertSame(1, collect($this->ask(201, self::RO)['breakdown'])->firstWhere('label', 'job role mappings')['count']);

        $controller = new class(self::RT) extends LibraryDependantsController {
            public function __construct(private int $tenantOfCaller)
            {
            }

            protected function resolveApiIdentity(Request $request)
            {
                return ['user' => (object) ['id' => 63], 'user_id' => 63, 'sub_institute_id' => $this->tenantOfCaller];
            }
        };
        $this->assertSame(404, $controller->index(new Request(['kind' => 'skill', 'id' => 201]))->getStatusCode(), 'organisation RT asking about the skill of RO: not found');
    }

    public function test_a_host_without_the_reference_table_answers_with_the_competency_items_only(): void
    {
        Schema::drop('role_skill_reference');
        Schema::drop('legacy_skill_map');

        $data = $this->ask(101);

        $this->assertNull(collect($data['breakdown'])->firstWhere('label', 'job role mappings'), 'the line is left out where its table is not installed');
        $this->assertSame(1, $data['total']);
    }
}
