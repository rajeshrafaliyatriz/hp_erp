<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\LibraryController;
use App\Http\Controllers\Api\Competency\LibraryDependantsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A library item a competency is built from cannot be deleted (QF27, gap GAP20; owner "competencies lose a part").
 *
 * Before: `destroyResource` refused only a job role somebody holds. A Knowledge, Ability, Attitude or Behaviour item, a skill, or a job-role task was soft-deleted even when
 * competencies were built from it, and those competencies silently lost a part. On real data: tenant 6 (dev) has 20 of 60 competency items linked to a library row and tenant
 * 7 has 916 task-to-competency rows on 806 of its own tasks.
 *
 * The REAL delete path is driven (`destroyKasa` / `destroySkill` / `destroyJobroleTask`); only the login lookup and the activity log are replaced, by a subclass, because they
 * need a token and a user table. In-memory sqlite, with the few tables the path reads.
 */
class LibraryDeleteGuardTest extends TestCase
{
    private const T = 6101;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
        });
        Schema::create('jobrole_task_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
            $t->unsignedBigInteger('user_jobrole_task_id')->nullable();
            $t->unsignedBigInteger('competency_id');
        });
        foreach (['s_user_knowledge' => 'title', 's_users_skills' => 'title', 's_user_jobrole_task' => 'task'] as $table => $titleColumn) {
            Schema::create($table, function ($t) use ($titleColumn) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id')->nullable();
                $t->string($titleColumn);
                $t->unsignedBigInteger('deleted_by')->nullable();
                $t->dateTime('deleted_at')->nullable();
            });
        }
    }

    private function controller(): LibraryController
    {
        return new class extends LibraryController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6101, 'user_id' => 1];
            }

            protected function logCompetencyActivity(
                int $subInstituteId, ?int $userId, string $action, string $description, ?string $subjectType = null,
                ?int $subjectId = null, ?string $subjectName = null, ?array $changes = null
            ): void {
            }
        };
    }

    private function dependants(): LibraryDependantsController
    {
        return new class extends LibraryDependantsController {
            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => 6101, 'user_id' => 1];
            }
        };
    }

    private function competency(int $id, string $name, int $tenant = self::T, bool $deleted = false): void
    {
        DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'deleted_at' => $deleted ? '2026-12-01 10:00:00' : null]);
    }

    private function item(int $competencyId, string $kind, ?int $itemId, int $tenant = self::T): void
    {
        DB::table('competency_kasba_item')->insert(['sub_institute_id' => $tenant, 'competency_id' => $competencyId, 'kasba_type' => $kind, 'item_id' => $itemId, 'item_label' => 'x']);
    }

    private function knowledge(int $id, int $tenant = self::T): void
    {
        DB::table('s_user_knowledge')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'title' => 'Knowledge ' . $id]);
    }

    private function deletedAt(string $table, int $id): ?string
    {
        return DB::table($table)->where('id', $id)->value('deleted_at');
    }

    private function attemptDelete(string $kind, int $id)
    {
        $c = $this->controller();
        $r = Request::create('/x', 'DELETE');

        return match ($kind) {
            'skill' => $c->destroySkill($r, $id),
            'jobrole-task' => $c->destroyJobroleTask($r, $id),
            default => $c->destroyKasa($r, $kind, $id),
        };
    }

    public function test_an_item_nothing_uses_is_deleted_as_before(): void
    {
        $this->knowledge(5);

        $response = $this->attemptDelete('knowledge', 5);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($this->deletedAt('s_user_knowledge', 5));
    }

    public function test_an_item_a_competency_is_built_from_is_refused_with_409_and_stays(): void
    {
        $this->knowledge(5);
        $this->competency(1, 'Secure Software Engineering');
        $this->item(1, 'knowledge', 5);

        $response = $this->attemptDelete('knowledge', 5);
        $body = $response->getData(true);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(0, $body['status']);
        $this->assertStringContainsString('Secure Software Engineering', $body['message']);
        $this->assertStringContainsString('Remove it from that competency first', $body['message']);
        $this->assertSame(1, $body['data']['count']);
        $this->assertNull($this->deletedAt('s_user_knowledge', 5), 'the row must still be there');
    }

    public function test_seven_competencies_name_five_and_count_the_rest(): void
    {
        $this->knowledge(5);
        foreach (range(1, 7) as $n) {
            $this->competency($n, 'Comp ' . $n);
            $this->item($n, 'knowledge', 5);
        }

        $body = $this->attemptDelete('knowledge', 5)->getData(true);

        $this->assertSame(7, $body['data']['count']);
        $this->assertCount(5, $body['data']['competencies']);
        $this->assertStringContainsString('and 2 more', $body['message']);
    }

    public function test_one_competency_with_two_items_from_the_same_row_counts_once(): void
    {
        $this->knowledge(5);
        $this->competency(1, 'Only one');
        $this->item(1, 'knowledge', 5);
        $this->item(1, 'knowledge', 5);

        $this->assertSame(1, $this->attemptDelete('knowledge', 5)->getData(true)['data']['count']);
    }

    public function test_the_same_number_under_another_kind_does_not_block(): void
    {
        // A skill item with item_id 5 is not a knowledge item with id 5 - the old counter treated them as one.
        $this->knowledge(5);
        $this->competency(1, 'Uses skill 5');
        $this->item(1, 'skill', 5);

        $this->assertSame(200, $this->attemptDelete('knowledge', 5)->getStatusCode());
    }

    public function test_a_skill_a_competency_is_built_from_is_refused_too(): void
    {
        DB::table('s_users_skills')->insert(['id' => 9, 'sub_institute_id' => self::T, 'title' => 'Skill 9']);
        $this->competency(1, 'Back-End Design and Development');
        $this->item(1, 'skill', 9);

        $response = $this->attemptDelete('skill', 9);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('This skill is used by 1 competency', $response->getData(true)['message']);
        $this->assertNull($this->deletedAt('s_users_skills', 9));
    }

    public function test_a_deleted_competency_another_organisation_and_a_label_only_item_do_not_block(): void
    {
        $this->knowledge(5);
        $this->competency(1, 'Deleted one', self::T, true);
        $this->item(1, 'knowledge', 5);
        $this->competency(2, 'Other org', 6102);
        $this->item(2, 'knowledge', 5, 6102);
        $this->competency(3, 'Label only');
        $this->item(3, 'knowledge', null);

        $this->assertSame(200, $this->attemptDelete('knowledge', 5)->getStatusCode());
    }

    public function test_a_row_recorded_under_another_organisation_never_blocks_even_when_it_names_this_organisations_competency(): void
    {
        // Defence in depth: every query on these tables scopes the ROW's own organisation as well as the competency's, so a misfiled row cannot reach across.
        $this->knowledge(5);
        $this->competency(1, 'Mine');
        $this->item(1, 'knowledge', 5, 6102);
        DB::table('s_user_jobrole_task')->insert(['id' => 12, 'sub_institute_id' => self::T, 'task' => 'A task']);
        DB::table('jobrole_task_competency_map')->insert(['sub_institute_id' => 6102, 'user_jobrole_task_id' => 12, 'competency_id' => 1]);

        $this->assertSame(200, $this->attemptDelete('knowledge', 5)->getStatusCode());
        $this->assertSame(200, $this->attemptDelete('jobrole-task', 12)->getStatusCode());
    }

    public function test_a_job_role_task_mapped_to_a_competency_is_refused_but_a_catalogue_task_with_the_same_number_is_not_a_reason(): void
    {
        DB::table('s_user_jobrole_task')->insert(['id' => 12, 'sub_institute_id' => self::T, 'task' => 'Review a pull request']);
        DB::table('s_user_jobrole_task')->insert(['id' => 13, 'sub_institute_id' => self::T, 'task' => 'Write a runbook']);
        $this->competency(1, 'Code review');
        DB::table('jobrole_task_competency_map')->insert(['sub_institute_id' => self::T, 'user_jobrole_task_id' => 12, 'competency_id' => 1]);
        DB::table('jobrole_task_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_task_id' => 13, 'competency_id' => 1]);   // catalogue task 13

        $refused = $this->attemptDelete('jobrole-task', 12);
        $this->assertSame(409, $refused->getStatusCode());
        $this->assertStringContainsString('This job role task is used by 1 competency (Code review)', $refused->getData(true)['message']);
        $this->assertNull($this->deletedAt('s_user_jobrole_task', 12));

        $this->assertSame(200, $this->attemptDelete('jobrole-task', 13)->getStatusCode(), 'catalogue task 13 is a different table');
    }

    public function test_the_dependants_count_is_per_kind_and_reports_what_blocks(): void
    {
        $this->knowledge(5);
        $this->competency(1, 'Secure Software Engineering');
        $this->item(1, 'knowledge', 5);
        $this->item(1, 'skill', 5);   // must not be counted for the knowledge row

        $request = Request::create('/x', 'GET', ['kind' => 'knowledge', 'id' => 5]);
        $body = $this->dependants()->index($request)->getData(true);

        $this->assertSame(1, $body['data']['total']);
        $this->assertSame([['label' => 'competency items', 'count' => 1]], $body['data']['breakdown']);
        $this->assertSame(1, $body['data']['blocking']['count']);
        $this->assertSame('Secure Software Engineering', $body['data']['blocking']['competencies'][0]['name']);
    }

    public function test_the_dependants_of_an_unused_item_has_nothing_blocking(): void
    {
        $this->knowledge(6);

        $body = $this->dependants()->index(Request::create('/x', 'GET', ['kind' => 'knowledge', 'id' => 6]))->getData(true);

        $this->assertSame(0, $body['data']['total']);
        $this->assertNull($body['data']['blocking']);
    }
}
