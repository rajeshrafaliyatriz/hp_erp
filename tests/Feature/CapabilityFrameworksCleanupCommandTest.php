<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `php artisan capability:frameworks-cleanup` (10 Dec 2026, owner: "identify and remove the duplicate frameworks of tenant 7 from local and DB3, after checking their dependencies; hard delete").
 *
 * The real rows it was written for: tenant 7 had 4 original frameworks (no job role) and 660 copies, one per job role, all created in one second, none referred to by anything. Pinned HERE:
 *  - a DRY RUN is the default and writes nothing; it says what it would delete, what it keeps and what it holds back;
 *  - a copy is decided by the ROWS (live, bound to a role, UNTOUCHED - the same description, version and status as its original - more than a day old, with an older role-less undeleted original
 *    of the same name in the SAME organisation), never by a typed list of ids; a copy somebody wrote into, versioned or switched on, a soft-deleted one and a recent one are left alone;
 *  - anything that refers to a copy holds it back, whichever table it is (items, competency membership, assessments, the approval queue for a framework, and a table nobody listed: found
 *    in the schema), and an approval of another subject type does not;
 *  - another organisation's rows are never touched, in either direction;
 *  - --apply deletes in one transaction; a database that deletes a different number of rows than planned rolls EVERYTHING back;
 *  - a second run deletes nothing.
 * In-memory sqlite; tenant ids 7421 / 7422 are sentinels.
 */
class CapabilityFrameworksCleanupCommandTest extends TestCase
{
    private const T = 7421;

    private const OTHER = 7422;

    private const OLD = '2026-10-01 11:07:56';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('s_competency_frameworks', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name', 191);
            $t->text('description')->nullable();
            $t->string('version', 20)->default('v1.0');
            $t->string('status', 20)->default('active');
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('framework_id')->nullable();
        });
        foreach (['s_competency_framework_items', 's_competency_assessments'] as $table) {
            Schema::create($table, function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('framework_id')->nullable();
            });
        }
        Schema::create('s_competency_approvals', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('subject_type', 30);
            $t->unsignedBigInteger('subject_id');
        });
        // a table nobody listed, with a TEXT framework_id: found in the schema, compared as text
        Schema::create('legacy_notes', function ($t) {
            $t->bigIncrements('id');
            $t->string('framework_id')->nullable();
        });
    }

    /** @param array{description?:string, version?:string, status?:string} $own what makes this row differ from a plain copy of its original */
    private function fw(int $tenant, string $name, ?int $role, ?string $created = self::OLD, ?string $deletedAt = null, array $own = []): int
    {
        return (int) DB::table('s_competency_frameworks')->insertGetId([
            'sub_institute_id' => $tenant, 'name' => $name, 'jobrole_id' => $role, 'created_at' => $created ?? now()->toDateTimeString(), 'deleted_at' => $deletedAt, 'created_by' => 55,
            'description' => $own['description'] ?? "About {$name}", 'version' => $own['version'] ?? 'v1.0', 'status' => $own['status'] ?? 'active',
        ]);
    }

    /** @return array<string,int> */
    private function world(): array
    {
        $w = [];
        $w['alpha'] = $this->fw(self::T, 'Alpha', null, '2026-09-30 09:47:00');
        $w['beta'] = $this->fw(self::T, 'Beta', null, '2026-09-30 09:47:01');
        // four empty, old, role-bound copies of the two originals: the ones to delete
        $w['a10'] = $this->fw(self::T, 'Alpha', 10);
        $w['a11'] = $this->fw(self::T, 'Alpha', 11);
        $w['b10'] = $this->fw(self::T, 'Beta', 10);
        $w['b11'] = $this->fw(self::T, 'Beta', 11);
        // five copies that something refers to: held back, each for a different reason
        $w['withItem'] = $this->fw(self::T, 'Alpha', 12);
        DB::table('s_competency_framework_items')->insert(['framework_id' => $w['withItem']]);
        $w['withCompetency'] = $this->fw(self::T, 'Beta', 12);
        DB::table('competency')->insert(['sub_institute_id' => self::T, 'framework_id' => $w['withCompetency']]);
        $w['withAssessment'] = $this->fw(self::T, 'Alpha', 13);
        DB::table('s_competency_assessments')->insert(['framework_id' => $w['withAssessment']]);
        $w['withApproval'] = $this->fw(self::T, 'Beta', 14);
        DB::table('s_competency_approvals')->insert(['sub_institute_id' => self::T, 'subject_type' => 'framework', 'subject_id' => $w['withApproval']]);
        $w['withNote'] = $this->fw(self::T, 'Alpha', 15);
        DB::table('legacy_notes')->insert(['framework_id' => (string) $w['withNote']]);
        // not copies: made today; a name no original has; a role-bound row whose only "original" is deleted
        $w['today'] = $this->fw(self::T, 'Alpha', 16, null);
        $w['named'] = $this->fw(self::T, 'Alpha (Copy)', 10);
        $w['gamma'] = $this->fw(self::T, 'Gamma', 17);
        $w['deltaOriginal'] = $this->fw(self::T, 'Delta', null, '2026-09-30 09:47:02', '2026-10-02 00:00:00');
        $w['deltaCopy'] = $this->fw(self::T, 'Delta', 10);
        // copies that are NOT untouched, or not old enough, or already soft-deleted: somebody's, so they stay
        $w['customised'] = $this->fw(self::T, 'Alpha', 18, self::OLD, null, ['description' => 'Written by a person']);
        $w['versioned'] = $this->fw(self::T, 'Alpha', 20, self::OLD, null, ['version' => 'v2.0']);
        $w['switched'] = $this->fw(self::T, 'Beta', 19, self::OLD, null, ['status' => 'archived']);
        $w['softCopy'] = $this->fw(self::T, 'Alpha', 21, self::OLD, '2026-10-05 00:00:00');
        $w['recent'] = $this->fw(self::T, 'Beta', 22, now()->subHours(2)->toDateTimeString());
        // another organisation, with an original of its own and its own copies
        $w['oAlpha'] = $this->fw(self::OTHER, 'Alpha', null, '2026-09-30 09:47:03');
        $w['oCopy1'] = $this->fw(self::OTHER, 'Alpha', 10);
        $w['oCopy2'] = $this->fw(self::OTHER, 'Alpha', 11);
        // competencies filed under the two originals (must be the same afterwards), and an approval of ANOTHER subject type that must not hold copy a10
        DB::table('competency')->insert([
            ['sub_institute_id' => self::T, 'framework_id' => $w['alpha']], ['sub_institute_id' => self::T, 'framework_id' => $w['alpha']], ['sub_institute_id' => self::T, 'framework_id' => $w['beta']],
        ]);
        DB::table('s_competency_approvals')->insert(['sub_institute_id' => self::T, 'subject_type' => 'competency', 'subject_id' => $w['a10']]);

        return $w;
    }

    private function ids(): array
    {
        return DB::table('s_competency_frameworks')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    private function cleanup(array $args)
    {
        return $this->artisan('capability:frameworks-cleanup', $args);
    }

    public function test_a_dry_run_is_the_default_says_what_it_would_do_and_writes_nothing(): void
    {
        $w = $this->world();
        $before = $this->ids();

        $this->cleanup(['--tenant' => (string) self::T])
            ->expectsOutputToContain('DRY RUN (nothing is written)')
            ->expectsOutputToContain('Copies that would be deleted: 4 (ids ' . $w['a10'] . ' to ' . $w['b11'] . ', contiguous)')
            ->expectsOutputToContain('2 x Alpha')
            ->expectsOutputToContain('2 x Beta')
            ->expectsOutputToContain('Made between ' . self::OLD . ' and ' . self::OLD . ', in 1 distinct second, by 1 creator')
            ->expectsOutputToContain('Copies HELD BACK because something refers to them: 5')
            ->expectsOutputToContain('Originals kept (2): ids ' . $w['alpha'] . ', ' . $w['beta'] . '; competencies filed under them: 3')
            ->assertExitCode(0);

        $this->assertSame($before, $this->ids());
    }

    public function test_apply_deletes_exactly_the_empty_old_role_bound_copies_of_one_organisation_and_nothing_else(): void
    {
        $w = $this->world();
        $before = $this->ids();

        $this->cleanup(['--tenant' => (string) self::T, '--apply' => true])->expectsOutputToContain('DONE. Deleted 4 copies')->assertExitCode(0);

        $deleted = [$w['a10'], $w['a11'], $w['b10'], $w['b11']];
        $this->assertSame(array_values(array_diff($before, $deleted)), $this->ids());
        foreach (['alpha', 'beta', 'withItem', 'withCompetency', 'withAssessment', 'withApproval', 'withNote', 'today', 'named', 'gamma', 'deltaOriginal', 'deltaCopy', 'customised', 'versioned', 'switched', 'softCopy', 'recent', 'oAlpha', 'oCopy1', 'oCopy2'] as $keep) {
            $this->assertContains($w[$keep], $this->ids(), "{$keep} must survive");
        }
        $this->assertSame(3, DB::table('competency')->whereIn('framework_id', [$w['alpha'], $w['beta']])->count(), 'the competencies filed under the originals are untouched');
    }

    public function test_it_names_what_holds_a_copy_back_including_a_table_nobody_listed_and_an_approval_of_another_subject_does_not(): void
    {
        $w = $this->world();

        $this->cleanup(['--tenant' => (string) self::T])
            ->expectsOutputToContain('id ' . $w['withItem'] . ' is referred to by s_competency_framework_items.framework_id')
            ->expectsOutputToContain('id ' . $w['withCompetency'] . ' is referred to by competency.framework_id')
            ->expectsOutputToContain('id ' . $w['withAssessment'] . ' is referred to by s_competency_assessments.framework_id')
            ->expectsOutputToContain('id ' . $w['withApproval'] . ' is referred to by s_competency_approvals (framework)')
            ->expectsOutputToContain('id ' . $w['withNote'] . ' is referred to by legacy_notes.framework_id')
            ->assertExitCode(0);

        // a10 has an approval row of subject type "competency": that does not hold it
        $this->cleanup(['--tenant' => (string) self::T, '--apply' => true])->assertExitCode(0);
        $this->assertNotContains($w['a10'], $this->ids());
    }

    public function test_another_organisation_is_never_touched_in_either_direction(): void
    {
        $w = $this->world();

        $this->cleanup(['--tenant' => (string) self::OTHER, '--apply' => true])->expectsOutputToContain('DONE. Deleted 2 copies')->assertExitCode(0);

        $this->assertNotContains($w['oCopy1'], $this->ids());
        $this->assertNotContains($w['oCopy2'], $this->ids());
        foreach (['a10', 'a11', 'b10', 'b11', 'alpha', 'beta'] as $mine) {
            $this->assertContains($w[$mine], $this->ids(), "{$mine} belongs to the other organisation's run? no: it must survive");
        }
    }

    public function test_a_second_run_deletes_nothing(): void
    {
        $this->world();
        $this->cleanup(['--tenant' => (string) self::T, '--apply' => true])->assertExitCode(0);
        $after = $this->ids();

        $this->cleanup(['--tenant' => (string) self::T, '--apply' => true])->expectsOutputToContain('Nothing to delete.')->assertExitCode(0);
        $this->assertSame($after, $this->ids());
    }

    public function test_a_database_that_deletes_a_different_number_of_rows_than_planned_rolls_everything_back(): void
    {
        $w = $this->world();
        $before = $this->ids();
        // sqlite lets a trigger silently skip one delete: the command must notice the row count and undo the others
        DB::statement('CREATE TRIGGER keep_one BEFORE DELETE ON s_competency_frameworks WHEN OLD.id = ' . $w['b10'] . ' BEGIN SELECT RAISE(IGNORE); END');

        $this->cleanup(['--tenant' => (string) self::T, '--apply' => true])->expectsOutputToContain('ROLLED BACK, nothing was deleted')->assertExitCode(1);

        $this->assertSame($before, $this->ids());
    }

    public function test_it_refuses_without_a_tenant_and_on_a_connection_that_does_not_exist(): void
    {
        $this->world();
        $before = $this->ids();

        $this->cleanup([])->expectsOutputToContain('--tenant must be an organisation id')->assertExitCode(2);
        $this->cleanup(['--tenant' => 'seven'])->assertExitCode(2);
        $this->cleanup(['--tenant' => (string) self::T, '--connection' => 'no_such_connection', '--apply' => true])->expectsOutputToContain("There is no database connection named 'no_such_connection'")->assertExitCode(2);

        $this->assertSame($before, $this->ids());
    }
}
