<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\RoleSkillReferenceController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsLegacyRatingWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-B: PROMOTE (7 Dec 2026). The old role-skill rows were migrated as a NON-ENFORCING reference (`role_skill_reference`): the engine does not read them. HR turns a
 * chosen reference into a real requirement with `POST /api/competency/role-skill-references/promote`, and only then does it count.
 *
 * What is pinned here (the REAL controller on in-memory tables; the login lookup is replaced by a subclass, the route lock is in RoleSkillPromoteGateTest):
 *  - a promoted reference becomes the skill's WRAPPER competency (made if needed, an existing `SKILL-<id>` reused) and ONE `jobrole_competency_map` row: required level = the reference level, NOT mandatory,
 *    written by the module's one requirement writer; the reference records the competency id; the graph is told (the role's complete list); one audit row per call; READ BACK from the tables;
 *  - idempotent: the second call changes nothing, and a requirement HR already had for that role and competency is never rewritten (the reference is only linked to it);
 *  - ALL OR NOTHING: one reference that cannot be promoted (archived wrapper, retired role, approval gate on and the competency not approved) refuses the whole call and writes NOTHING, not even the wrapper;
 *  - another organisation's reference id is "not found", mixed into a list or alone, and nothing is written.
 */
class RoleSkillPromoteTest extends TestCase
{
    use BuildsLegacyRatingWorld;
    use CreatesEventStore;

    private const ACTOR = 31;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRatingTables();
        $this->ratingWorld();
        Schema::create('s_competency_settings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('scope', 50);
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->string('key', 100);
            $t->text('value')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        foreach ([[301, 'Auditor', self::RT, null], [302, 'Chemist', self::RT, null], [303, 'Retired role', self::RT, '2026-02-01 00:00:00'], [401, 'Auditor', self::RO, null]] as [$id, $name, $tenant, $deleted]) {
            DB::table('s_user_jobrole')->insert(['id' => $id, 'jobrole' => $name, 'sub_institute_id' => $tenant, 'deleted_at' => $deleted]);
        }
        // id, tenant, role, skill, level
        foreach ([[1, self::RT, 301, 101, 3], [2, self::RT, 301, 102, 4], [3, self::RT, 302, 101, 2], [4, self::RO, 401, 201, 3], [5, self::RT, 301, 105, 3], [6, self::RT, 301, 107, 3], [7, self::RT, 303, 101, 3], [8, self::RT, 301, 103, 3]] as [$id, $tenant, $role, $skill, $level]) {
            DB::table('role_skill_reference')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'jobrole_id' => $role, 'skill_item_id' => $skill, 'required_level' => $level, 'run_id' => 'run-test', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function promote(array $ids, int $tenant = self::RT, ?array $body = null): array
    {
        $controller = new class($tenant, self::ACTOR) extends RoleSkillReferenceController {
            public function __construct(private int $tenantOfCaller, private int $actor)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenantOfCaller, 'user_id' => $this->actor];
            }
        };

        $response = $controller->promote(new Request($body ?? ['reference_ids' => $ids]));

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    private function wrapperId(string $code, int $tenant = self::RT): ?int
    {
        $id = DB::table('competency')->where('sub_institute_id', $tenant)->where('code', $code)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @return array<string,int> */
    private function counts(): array
    {
        return [
            'competency' => DB::table('competency')->count(), 'item' => DB::table('competency_kasba_item')->count(), 'requirement' => DB::table('jobrole_competency_map')->count(),
            'map' => DB::table('legacy_skill_map')->count(), 'event' => DB::table('g2g_event')->count(), 'audit' => DB::table('s_competency_activity_log')->count(),
        ];
    }

    public function test_promoting_three_references_makes_the_wrapper_and_the_requirement_and_links_the_reference_read_back(): void
    {
        [$status, $body] = $this->promote([1, 2, 3]);

        $this->assertSame(201, $status, json_encode($body));
        $this->assertSame(1, $body['status']);
        $this->assertSame(['promoted' => 3, 'linked_existing' => 0, 'already' => 0], $body['data']['counts']);

        $w101 = $this->wrapperId('SKILL-101');
        $this->assertNotNull($w101, 'the wrapper of skill 101 was made');
        $this->assertSame(1, DB::table('competency_kasba_item')->where('competency_id', $w101)->where('kasba_type', 'skill')->where('item_id', 101)->count(), 'ONE skill item');
        $this->assertSame(1, DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-102')->count(), 'the existing wrapper is reused, never duplicated');

        // the requirements (read back): level = the reference level, NOT mandatory, the actor recorded
        $rows = DB::table('jobrole_competency_map')->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $byKey = $rows->keyBy(fn ($r) => $r->jobrole_id . '|' . $r->competency_id);
        $this->assertSame([3, 0, self::ACTOR, self::RT], [(int) $byKey["301|{$w101}"]->required_proficiency, (int) $byKey["301|{$w101}"]->is_mandatory, (int) $byKey["301|{$w101}"]->created_by, (int) $byKey["301|{$w101}"]->sub_institute_id]);
        $this->assertSame(4, (int) $byKey['301|5002']->required_proficiency);
        $this->assertSame(2, (int) $byKey["302|{$w101}"]->required_proficiency);

        // the references record the competency; the map explains it
        $this->assertSame($w101, (int) DB::table('role_skill_reference')->where('id', 1)->value('competency_id'));
        $this->assertSame(5002, (int) DB::table('role_skill_reference')->where('id', 2)->value('competency_id'));
        $this->assertSame($w101, (int) DB::table('role_skill_reference')->where('id', 3)->value('competency_id'));
        $this->assertNull(DB::table('role_skill_reference')->where('id', 4)->value('competency_id'), "another organisation's reference is untouched");
        $this->assertSame($w101, (int) DB::table('legacy_skill_map')->where('sub_institute_id', self::RT)->where('entity', 'skill_competency')->where('legacy_id', 101)->value('new_id'));

        // the graph hears the COMPLETE list of each role; one audit row per call; no other organisation touched
        $events = DB::table('g2g_event')->where('type', 'jobrole_competency_map.changed')->orderBy('id')->get();
        $this->assertCount(2, $events, 'one event per role');
        $this->assertCount(2, json_decode($events[0]->payload, true)['items'], 'the role 301 now holds two requirements');
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('sub_institute_id', self::RT)->where('action', 'promoted_role_skills')->count());
        $this->assertSame(0, DB::table('competency')->where('sub_institute_id', self::RO)->count());
        $this->assertSame(0, DB::table('jobrole_competency_map')->where('sub_institute_id', self::RO)->count());
    }

    public function test_a_second_call_changes_nothing_and_a_requirement_hr_already_had_is_never_rewritten(): void
    {
        // HR had already set role 301 to need the wrapper 5002 at level 5, mandatory
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::RT, 'jobrole_id' => 301, 'competency_id' => 5002, 'required_proficiency' => 5, 'is_mandatory' => 1, 'created_by' => 9, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
        $mine = json_encode(DB::table('jobrole_competency_map')->where('competency_id', 5002)->first());

        [$status, $body] = $this->promote([1, 2]);
        $this->assertSame(201, $status, json_encode($body));
        $this->assertSame(['promoted' => 1, 'linked_existing' => 1, 'already' => 0], $body['data']['counts']);
        $this->assertSame($mine, json_encode(DB::table('jobrole_competency_map')->where('competency_id', 5002)->first()), 'level, mandatory flag, creator and times of an existing requirement are untouched');
        $this->assertSame(5002, (int) DB::table('role_skill_reference')->where('id', 2)->value('competency_id'));

        $after = $this->counts();
        [$status, $body] = $this->promote([1, 2]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(['promoted' => 0, 'linked_existing' => 0, 'already' => 2], $body['data']['counts']);
        $this->assertSame($after, $this->counts(), 'the second call writes nothing: no wrapper, no requirement, no event, no audit row');
    }

    public function test_one_reference_that_cannot_be_promoted_refuses_the_whole_call_and_writes_nothing(): void
    {
        $before = $this->counts();

        // 5: the wrapper of skill 105 is archived; 6: the wrapper of 107 holds no skill item; 7: the role is retired; each makes the call fail, and 1 (which could be promoted) must not be written either
        foreach ([5, 6, 7] as $bad) {
            [$status, $body] = $this->promote([1, $bad]);
            $this->assertSame(422, $status, "reference {$bad}: " . json_encode($body));
            $this->assertSame(0, $body['status']);
            $this->assertSame([$bad], array_column($body['data']['refused'], 'reference_id'));
            $this->assertSame($before, $this->counts(), "reference {$bad} refused: nothing was written");
        }
        $this->assertNull($this->wrapperId('SKILL-101'), 'not even the wrapper of the reference that was fine');
        $this->assertNull(DB::table('role_skill_reference')->where('id', 1)->value('competency_id'));
    }

    public function test_with_the_approval_gate_on_a_competency_that_is_not_approved_is_refused_and_with_it_off_it_is_allowed(): void
    {
        // skill 103 is Pending: its wrapper would be Pending
        [$status] = $this->promote([8]);
        $this->assertSame(201, $status, 'gate OFF: allowed');
        $this->assertNotNull($this->wrapperId('SKILL-103'));

        DB::table('jobrole_competency_map')->delete();
        DB::table('role_skill_reference')->where('id', 8)->update(['competency_id' => null]);
        DB::table('s_competency_settings')->insert(['sub_institute_id' => self::RT, 'scope' => 'approval', 'scope_id' => null, 'key' => 'gate_on', 'value' => '1']);
        $before = $this->counts();

        [$status, $body] = $this->promote([8]);

        $this->assertSame(422, $status, json_encode($body));
        $this->assertStringContainsString('Approval is switched on', $body['message']);
        $this->assertSame($before, $this->counts(), 'refused: nothing written');
        $this->assertNull(DB::table('role_skill_reference')->where('id', 8)->value('competency_id'));
        $this->assertSame(0, DB::table('jobrole_competency_map')->count());
    }

    public function test_another_organisations_reference_is_not_found_alone_or_in_a_list_and_nothing_is_written(): void
    {
        $before = $this->counts();

        [$status, $body] = $this->promote([4]);
        $this->assertSame(404, $status);
        $this->assertSame(0, $body['status']);

        [$status, $body] = $this->promote([1, 4]);
        $this->assertSame(404, $status, 'one foreign id refuses the whole call');
        $this->assertSame($before, $this->counts());
        $this->assertNull(DB::table('role_skill_reference')->where('id', 1)->value('competency_id'));

        // and the other organisation can promote its own
        [$status] = $this->promote([4], self::RO);
        $this->assertSame(201, $status);
        $this->assertNotNull($this->wrapperId('SKILL-201', self::RO));
        $this->assertNull($this->wrapperId('SKILL-201', self::RT));
        $this->assertSame(self::RO, (int) DB::table('jobrole_competency_map')->value('sub_institute_id'));
    }

    public function test_a_malformed_body_is_refused_with_a_sentence(): void
    {
        foreach ([[], ['reference_ids' => []], ['reference_ids' => 'x'], ['reference_ids' => [0]], ['reference_ids' => ['a']], ['reference_ids' => range(1, 101)]] as $body) {
            [$status, $answer] = $this->promote([], self::RT, $body);
            $this->assertSame(422, $status, json_encode($body));
            $this->assertSame(0, $answer['status']);
        }
        $this->assertSame(0, DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-101')->count());
    }
}
