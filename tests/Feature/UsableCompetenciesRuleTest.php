<?php

namespace Tests\Feature;

use App\Support\Competency\UsableCompetencies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * FO11: the ONE rule "may this competency count?" (App\Support\Competency\UsableCompetencies), tested alone, before any reader uses it.
 *
 *   - the pure rule: archived never counts; a competency that is not approved stops counting only while the organisation's approval gate is ON;
 *   - against the database: which ids are hidden, for ONE organisation only, with the gate off and on, narrowed to a list;
 *   - the query scope: with nothing hidden the query is returned UNTOUCHED (same SQL, same bindings), which is what makes every reader's answer byte-identical until something is archived;
 *   - a rule that cannot be read (no table, no column) hides nothing instead of throwing.
 *
 * In-memory tables, the organisation's gate written the way the real store holds it (scope `approval`, key `gate_on`). Helpers are not called put / call / run / delete / seed.
 */
class UsableCompetenciesRuleTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        Schema::table('competency', function ($t) {
            $t->string('approve_status', 20)->nullable();
        });

        // organisation 6101: 1 never submitted (NULL), 2 archived, 3 approved, 4 pending, 5 archived with different case and a space.   6102: 11 archived, 12 approved.
        $this->state(1, null);
        $this->state(2, 'Cancelled');
        $this->state(3, 'Approved');
        $this->state(4, 'Pending');
        $this->state(5, ' cancelled ');
        $this->state(11, 'Cancelled', self::OTHER_TENANT);
        $this->state(12, 'Approved', self::OTHER_TENANT);
    }

    private function state(int $id, ?string $status, int $tenant = self::TENANT): void
    {
        DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'code' => 'C' . $id, 'name' => 'Competency ' . $id, 'approve_status' => $status]);
    }

    private function gate(bool $on, int $tenant = self::TENANT): void
    {
        DB::table('s_competency_settings')->insert([
            'sub_institute_id' => $tenant, 'scope' => 'approval', 'scope_id' => null, 'key' => 'gate_on', 'value' => $on ? '1' : '0',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ── the pure rule ──────────────────────────────────────────────────────────────────────

    public function test_the_pure_rule_archived_never_counts_and_not_approved_only_while_the_gate_is_on(): void
    {
        // gate OFF: only the archive hides a competency (whatever the case or spacing of the stored marker)
        $this->assertTrue(UsableCompetencies::usable(null, false));
        $this->assertTrue(UsableCompetencies::usable('Pending', false));
        $this->assertTrue(UsableCompetencies::usable('Rejected', false));
        $this->assertTrue(UsableCompetencies::usable('Approved', false));
        $this->assertFalse(UsableCompetencies::usable('Cancelled', false));
        $this->assertFalse(UsableCompetencies::usable(' cancelled ', false));

        // gate ON: approved only; an approved-looking value cannot rescue an archived one
        $this->assertTrue(UsableCompetencies::usable('Approved', true));
        $this->assertTrue(UsableCompetencies::usable(' approved', true));
        $this->assertFalse(UsableCompetencies::usable(null, true));
        $this->assertFalse(UsableCompetencies::usable('Pending', true));
        $this->assertFalse(UsableCompetencies::usable('Rejected', true));
        $this->assertFalse(UsableCompetencies::usable('Cancelled', true));

        $this->assertNull(UsableCompetencies::reason('Approved', true));
        $this->assertNull(UsableCompetencies::reason(null, false));
        $this->assertSame('archived', UsableCompetencies::reason('Cancelled', false));
        $this->assertSame('archived', UsableCompetencies::reason('Cancelled', true));
        $this->assertSame('not_approved', UsableCompetencies::reason('Pending', true));
    }

    public function test_the_pure_predicate_filters_arrays_and_objects_and_keeps_keys_and_order(): void
    {
        $rows = ['a' => ['id' => 1, 'approve_status' => null], 'b' => ['id' => 2, 'approve_status' => 'Cancelled'], 'c' => (object) ['id' => 3, 'approve_status' => 'Approved'], 'd' => ['id' => 4]];

        $this->assertSame(['a', 'c', 'd'], array_keys(UsableCompetencies::filterRows($rows, false)));
        $this->assertSame(['c'], array_keys(UsableCompetencies::filterRows($rows, true)), 'gate on: only the approved one; a row with no state is not approved');
    }

    // ── against the database ───────────────────────────────────────────────────────────────

    public function test_with_the_gate_off_only_this_organisations_archived_competencies_are_hidden(): void
    {
        $this->assertSame([2 => 'archived', 5 => 'archived'], UsableCompetencies::hiddenReasons(self::TENANT));
        $this->assertSame([11 => 'archived'], UsableCompetencies::hiddenReasons(self::OTHER_TENANT), 'the other organisation sees only its own');
        $this->assertSame([2, 5], UsableCompetencies::hiddenIds(self::TENANT));
    }

    public function test_it_can_be_narrowed_to_a_list_and_a_long_list_is_chunked(): void
    {
        $this->assertSame([], UsableCompetencies::hiddenIds(self::TENANT, [1, 3, 4]));
        $this->assertSame([2], UsableCompetencies::hiddenIds(self::TENANT, [1, 2, 3]));
        $this->assertSame([], UsableCompetencies::hiddenIds(self::TENANT, []), 'an empty list hides nothing');
        $this->assertSame([2, 5], UsableCompetencies::hiddenIds(self::TENANT, range(1, 1300)), 'more ids than one IN list holds');
    }

    public function test_with_the_gate_on_a_competency_that_is_not_approved_is_hidden_for_that_organisation_only(): void
    {
        $this->gate(true);

        $this->assertSame([1 => 'not_approved', 2 => 'archived', 4 => 'not_approved', 5 => 'archived'], UsableCompetencies::hiddenReasons(self::TENANT));
        $this->assertSame([11 => 'archived'], UsableCompetencies::hiddenReasons(self::OTHER_TENANT), 'the gate is per organisation: 6102 never turned it on');

        // a gate written as an explicit OFF row is off
        DB::table('s_competency_settings')->truncate();
        $this->gate(false);
        $this->assertSame([2, 5], UsableCompetencies::hiddenIds(self::TENANT));
    }

    public function test_a_restored_competency_counts_again(): void
    {
        $this->assertContains(2, UsableCompetencies::hiddenIds(self::TENANT));

        DB::table('competency')->where('id', 2)->update(['approve_status' => 'Approved']);

        $this->assertNotContains(2, UsableCompetencies::hiddenIds(self::TENANT));
    }

    // ── the query scope ────────────────────────────────────────────────────────────────────

    public function test_with_nothing_hidden_the_query_is_returned_untouched(): void
    {
        DB::table('competency')->whereIn('id', [2, 5])->update(['approve_status' => null]);

        $plain = DB::table('competency as c')->where('c.sub_institute_id', self::TENANT)->orderBy('c.name');
        $scoped = UsableCompetencies::scope(DB::table('competency as c')->where('c.sub_institute_id', self::TENANT)->orderBy('c.name'), self::TENANT, 'c.id');

        $this->assertSame($plain->toSql(), $scoped->toSql(), 'the SQL is the SQL it was');
        $this->assertSame($plain->getBindings(), $scoped->getBindings());
    }

    public function test_the_scope_leaves_out_the_hidden_rows_and_nothing_else(): void
    {
        $all = DB::table('competency as c')->where('c.sub_institute_id', self::TENANT)->orderBy('c.id')->pluck('c.id')->all();
        $kept = UsableCompetencies::scope(DB::table('competency as c')->where('c.sub_institute_id', self::TENANT)->orderBy('c.id'), self::TENANT, 'c.id')->pluck('c.id')->all();

        $this->assertSame([1, 2, 3, 4, 5], $all);
        $this->assertSame([1, 3, 4], $kept);

        // a caller that already holds the ids passes them and no read is repeated
        $given = UsableCompetencies::scope(DB::table('competency as c')->orderBy('c.id'), self::TENANT, 'c.id', [3])->pluck('c.id')->all();
        $this->assertNotContains(3, $given);
        $this->assertContains(2, $given, 'the ids handed in are the ones used');
    }

    // ── a rule that cannot be read hides nothing ───────────────────────────────────────────

    public function test_a_missing_review_state_column_or_table_hides_nothing_instead_of_throwing(): void
    {
        Schema::drop('competency');
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });
        DB::table('competency')->insert(['id' => 1, 'sub_institute_id' => self::TENANT, 'name' => 'No review state here']);

        $this->assertSame([], UsableCompetencies::hiddenIds(self::TENANT), 'a world without approve_status counts everything, as it always did');

        Schema::drop('competency');
        $this->assertSame([], UsableCompetencies::hiddenIds(self::TENANT), 'no competency table at all');
    }
}
