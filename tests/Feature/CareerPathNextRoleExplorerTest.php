<?php

namespace Tests\Feature;

use App\Services\Competency\EngineSwitches;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsCareerPathWorld;
use Tests\TestCase;

/**
 * PL3 (7 Dec 2026): career-path steps carry requirements, an admin sees which steps lack them, and a person sees an honest readiness label for the NEXT step.
 *
 * The REAL CareerPathController is driven on in-memory sqlite (only the login lookup is replaced by a subclass). Organisation 6101 is under test, 6102 is another organisation.
 *
 * What is pinned, and why:
 *  - the OLD answer is frozen: with every engine switch off, every key the explorer answered before this step is exactly what it was (a literal, taken from the code before the
 *    change); the new keys only ADD, so an older front end keeps working;
 *  - the per-step requirement counts count the rows the one engine reads (the same join: a row whose competency does not exist is not counted, and neither is another
 *    organisation's), on `index`, `show`, `roleOptions` and the explorer;
 *  - `next_role` is about the person ASKED FOR (not the caller), only for a person who is ON the path, and carries a label computed only from what the engine measured;
 *  - the QF21 / QF22 refusal stays (an employee cannot open a colleague's explorer), a person of another organisation is 404 before anything is read, another organisation's path
 *    is 404 / never shown;
 *  - when an engine switch is on a self-rated pass is not measured evidence: it lowers the measured share instead of making somebody "Ready now".
 */
class CareerPathNextRoleExplorerTest extends TestCase
{
    use BuildsCareerPathWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCareerPathWorld();
    }

    /** The explorer for Asha along path 501, as Asha herself. */
    private function ashaOnMainPath(): array
    {
        return $this->explorerAs(self::ASHA, ['employee_id' => self::ASHA, 'career_path_id' => self::P_MAIN]);
    }

    private function nextRole(array $reply): ?array
    {
        return $reply['body']['data']['next_role'] ?? null;
    }

    // ---- the old answer is frozen ----

    public function test_with_every_switch_off_every_old_key_of_the_explorer_is_what_it_was(): void
    {
        // Senior Developer needs two competencies; Asha is rated 3 on one (met) and 2 on the other (short)
        $this->needs(self::R_SENIOR, [3, 3], [3, 2]);

        $reply = $this->ashaOnMainPath();
        $this->assertSame(200, $reply['status']);
        $data = $reply['body']['data'];

        // the keys the NEW step adds are removed before the comparison; nothing else may differ
        foreach (['on_path', 'next_role', 'requirements_summary'] as $added) {
            $this->assertArrayHasKey($added, $data, "the new key {$added} is there");
            unset($data[$added]);
        }
        foreach ($data['nodes'] as $i => $node) {
            $this->assertArrayHasKey('requirement_count', $node);
            unset($data['nodes'][$i]['requirement_count']);
        }

        $step = fn (int $id, string $role, int $roleId, int $order, string $type, bool $current, ?array $match) => [
            'id' => $id, 'jobrole' => $role, 'jobrole_id' => $roleId, 'job_level' => null, 'step_order' => $order, 'step_type' => $type, 'description' => null,
            'is_current' => $current, 'competency_match' => $match, 'skill_match' => null, 'match_percent' => $current ? 100 : null, 'required_skills' => 0,
        ];

        $this->assertEquals([
            'career_path_id' => 501,
            'name' => 'Engineering path',
            'current_role' => 'Developer',
            'employee_id' => 11,
            'source' => 'career_path',
            'nodes' => [
                $step(1, 'Junior Developer', 1000, 0, 'past', false, null),
                $step(2, 'Developer', 1001, 1, 'current', true, null),
                $step(3, 'Senior Developer', 1002, 2, 'next', false, ['percent' => 50, 'coverage' => 1.0, 'measured' => 2, 'required' => 2]),
                $step(4, 'Lead', 1003, 3, 'future', false, null),
            ],
            'lateral_roles' => [],
        ], $data);
    }

    // ---- the admin's side: counts per step and one sentence per path ----

    public function test_steps_carry_the_number_of_requirements_the_engine_reads_and_the_path_says_which_lack_them(): void
    {
        $this->needs(self::R_DEV, [3, 3], [3, 3], self::ASHA, 3000);          // Developer: 2
        $this->needs(self::R_LEAD, [4, 4, 4], [null, null, null], null, 3100);  // Lead: 3
        // another organisation's rows on the SAME role id are not this organisation's requirements
        $this->needs(self::R_SENIOR, [3], [null], null, 3200, self::U);
        // a requirement whose competency does not exist (dev has two of these on Full Stack Developer) is not counted: the engine's join drops it
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_id' => self::R_JUNIOR, 'competency_id' => 9999, 'required_proficiency' => 3, 'is_mandatory' => 1]);

        // show: per step
        $shown = $this->showAs(self::HIRA, self::P_MAIN)['body']['data'];
        $this->assertSame(
            [['Junior Developer', 0], ['Developer', 2], ['Senior Developer', 0], ['Lead', 3]],
            array_map(fn ($s) => [$s['jobrole'], $s['requirement_count']], $shown['steps'])
        );
        $this->assertSame(['steps' => 4, 'with_requirements' => 2, 'without_requirements' => 2, 'sentence' => '2 of 4 steps have no requirements, so readiness cannot be measured for them.'], $shown['requirements_summary']);
        $this->assertSame('Engineering path', $shown['name'], 'the old keys of show are still there');

        // index: the one-line summary on each path, the old keys untouched
        $rows = collect($this->indexAs(self::HIRA)['body']['data'])->keyBy('id');
        $this->assertSame(['steps' => 4, 'with_requirements' => 2, 'without_requirements' => 2, 'sentence' => '2 of 4 steps have no requirements, so readiness cannot be measured for them.'], $rows[501]['requirements_summary']);
        $this->assertSame('1 of 2 steps has no requirements, so readiness cannot be measured for it.', $rows[502]['requirements_summary']['sentence']);
        $this->assertSame([4, ['Junior Developer', 'Developer', 'Senior Developer', 'Lead']], [$rows[501]['step_count'], $rows[501]['roles']]);
        $this->assertArrayNotHasKey(601, $rows->all(), "another organisation's path is not listed");

        // the explorer: each node and the same summary
        $explorer = $this->ashaOnMainPath()['body']['data'];
        $this->assertSame([0, 2, 0, 3], array_column($explorer['nodes'], 'requirement_count'));
        $this->assertSame('2 of 4 steps have no requirements, so readiness cannot be measured for them.', $explorer['requirements_summary']['sentence']);

        // the editor's role picker
        $options = collect($this->roleOptionsAs(self::HIRA)['body']['data'])->keyBy('jobrole');
        $this->assertSame([2, 0, 3, 0], [$options['Developer']['requirement_count'], $options['Senior Developer']['requirement_count'], $options['Lead']['requirement_count'], $options['Architect']['requirement_count']]);
        $this->assertArrayNotHasKey('Foreign Role', $options->all());
    }

    // ---- the person's side: the next step and an honest label ----

    public function test_next_role_for_a_person_who_meets_everything_two_short_three_short_and_mostly_unmeasured(): void
    {
        // Senior Developer needs five competencies at level 3; the ratings below are Asha's
        $cases = [
            'ready' => [[3, 4, 3, 5, 3], 'ready', 5, 5, 0],                 // all measured, all met
            'close' => [[3, 2, 3, 1, 3], 'close', 5, 5, 2],                 // two short
            'developing' => [[3, 2, 3, 1, 2], 'developing', 5, 5, 3],       // three short
            'few measured' => [[3, 3, null, null, null], 'not_enough_information', 5, 2, 0],   // 2 of 5 measured: under half
        ];

        foreach ($cases as $name => [$ratings, $label, $required, $measured, $unmet]) {
            DB::table('jobrole_competency_map')->delete();
            DB::table('competency_kasba_rating')->delete();
            DB::table('competency_kasba_item')->delete();
            DB::table('competency')->delete();
            $this->needs(self::R_SENIOR, [3, 3, 3, 3, 3], $ratings);

            $next = $this->nextRole($this->ashaOnMainPath());
            $this->assertNotNull($next, $name);
            $this->assertSame(['Senior Developer', 1002], [$next['jobrole'], $next['jobrole_id']], $name);
            $this->assertSame($label, $next['readiness'], $name);
            $this->assertSame([$required, $measured, $unmet], [$next['requirement_count'], $next['measured_count'], $next['unmet_count']], $name);
            $this->assertSame($measured - $unmet, $next['met_count'], $name);
            $this->assertCount($required - ($measured - $unmet), $next['not_met'], "{$name}: every requirement that is not met is listed");
            $this->assertSame('This is a reading of the ratings on file. It is not a promotion decision.', $next['note'], $name);
            $this->assertStringNotContainsStringIgnoringCase('year', json_encode($next), "{$name}: no time estimate anywhere");
        }

        // the worst shortfall comes first and carries the person's level against the bar
        DB::table('jobrole_competency_map')->delete();
        DB::table('competency_kasba_rating')->delete();
        DB::table('competency_kasba_item')->delete();
        DB::table('competency')->delete();
        $this->needs(self::R_SENIOR, [3, 4], [2, 1]);
        $notMet = $this->nextRole($this->ashaOnMainPath())['not_met'];
        $this->assertEquals([['Competency 2', 4, 1.0, 3.0, 'gap'], ['Competency 1', 3, 2.0, 1.0, 'gap']], array_map(fn ($r) => [$r['competency_name'], $r['required_level'], $r['measured_level'], $r['gap'], $r['state']], $notMet));
    }

    public function test_a_role_with_no_requirements_says_so_and_a_role_that_is_not_in_the_list_says_that(): void
    {
        // Senior Developer has no requirement rows at all (dev tenant 6's Senior Full Stack Developer is exactly this)
        $next = $this->nextRole($this->ashaOnMainPath());
        $this->assertSame(['not_enough_information', 'no_requirements', 0], [$next['readiness'], $next['reason'], $next['requirement_count']]);
        $this->assertSame([], $next['not_met']);

        // with no named path the explorer walks the role's related roles; "Backend Developer" is no role of this organisation (dev tenant 6's real shape)
        DB::table('s_user_jobrole')->where('id', self::R_DEV)->update(['related_jobrole' => 'Backend Developer, Frontend Developer']);
        $reply = $this->explorerAs(self::ASHA, ['employee_id' => self::ASHA]);
        $data = $reply['body']['data'];
        $this->assertSame(['related', null], [$data['source'], $data['career_path_id']]);
        $this->assertSame(['Backend Developer', null, 'not_enough_information', 'no_role'], [$data['next_role']['jobrole'], $data['next_role']['jobrole_id'], $data['next_role']['readiness'], $data['next_role']['reason']]);
        $this->assertNull($data['requirements_summary'], 'a derived chain is not an authored path: no summary');
    }

    public function test_a_person_who_is_not_on_the_path_or_has_no_role_or_is_at_the_top_gets_no_next_role(): void
    {
        $this->needs(self::R_ARCH, [3], [null], null);

        // Asha is a Developer: path 502 (Lead -> Architect) is not hers
        $off = $this->explorerAs(self::ASHA, ['employee_id' => self::ASHA, 'career_path_id' => self::P_OTHER]);
        $this->assertSame(200, $off['status']);
        $this->assertFalse($off['body']['data']['on_path']);
        $this->assertNull($off['body']['data']['next_role']);

        // Esha has no job role at all: the author's own "current" marking must not be taken for hers
        $none = $this->explorerAs(self::ESHA, ['employee_id' => self::ESHA, 'career_path_id' => self::P_MAIN]);
        $this->assertFalse($none['body']['data']['on_path']);
        $this->assertNull($none['body']['data']['next_role']);

        // Hira is a Lead: the last step of path 501, so there is nothing after her
        $top = $this->explorerAs(self::HIRA, ['employee_id' => self::HIRA, 'career_path_id' => self::P_MAIN]);
        $this->assertTrue($top['body']['data']['on_path']);
        $this->assertNull($top['body']['data']['next_role']);

        // nobody asked for: the generic explorer is as it always was - no person, so no reading
        $generic = $this->explorerAs(self::HIRA, ['career_path_id' => self::P_MAIN]);
        $this->assertNull($generic['body']['data']['on_path']);
        $this->assertNull($generic['body']['data']['next_role']);
    }

    public function test_the_reading_is_about_the_person_asked_for_not_about_the_caller(): void
    {
        // Senior Developer needs one competency at 3. Asha is rated 3 (met); Hira, the caller, is rated 1 on the same item (short)
        [$id] = $this->needs(self::R_SENIOR, [3], [3], self::ASHA);
        $itemId = (int) DB::table('competency_kasba_item')->where('competency_id', $id)->value('id');
        $this->rate(self::HIRA, $itemId, 1);

        $asAsha = $this->nextRole($this->explorerAs(self::HIRA, ['employee_id' => self::ASHA, 'career_path_id' => self::P_MAIN]));
        $this->assertSame([1, 1, 0, 'ready'], [$asAsha['requirement_count'], $asAsha['met_count'], $asAsha['unmet_count'], $asAsha['readiness']], "Hira reads Asha's ratings");

        $reply = $this->explorerAs(self::HIRA, ['employee_id' => self::ASHA, 'career_path_id' => self::P_MAIN]);
        $this->assertSame(self::ASHA, $reply['body']['data']['employee_id']);
    }

    // ---- who may ask, and across organisations ----

    public function test_the_refusal_stays_and_another_organisation_is_not_found_first(): void
    {
        $this->needs(self::R_SENIOR, [3], [3]);

        // an employee cannot open a colleague's explorer (QF21 / QF22), and gets nothing back to read
        $refused = $this->explorerAs(self::ESHA, ['employee_id' => self::ASHA, 'career_path_id' => self::P_MAIN]);
        $this->assertSame([403, 'You can only open your own career path.'], [$refused['status'], $refused['body']['message']]);
        $this->assertArrayNotHasKey('data', $refused['body']);
        $this->assertSame(403, $this->explorerAs(self::BEN, ['employee_id' => self::ASHA])['status'], 'a colleague, by employee_id alone');

        // her own, an HR manager and a reporting manager are fine
        foreach ([self::ASHA, self::HIRA, self::RAVI] as $caller) {
            $this->assertSame(200, $this->explorerAs($caller, ['employee_id' => self::ASHA, 'career_path_id' => self::P_MAIN])['status'], "caller {$caller}");
        }

        // a person of ANOTHER organisation: 404 for a reader and for an employee alike - never a 403 that confirms the id exists
        $this->assertSame([404, 'Employee not found.'], [$this->explorerAs(self::HIRA, ['employee_id' => self::ZED])['status'], $this->explorerAs(self::HIRA, ['employee_id' => self::ZED])['body']['message']]);
        $this->assertSame(404, $this->explorerAs(self::ESHA, ['employee_id' => self::ZED])['status']);
        $this->assertSame(404, $this->explorerAs(self::ZED, ['employee_id' => self::ASHA])['status'], 'and the other way round');

        // another organisation's path: show says 404, the explorer never draws it and never reads a foreign role
        $this->assertSame(404, $this->showAs(self::HIRA, self::P_FOREIGN)['status']);
        $foreign = $this->explorerAs(self::HIRA, ['employee_id' => self::ASHA, 'career_path_id' => self::P_FOREIGN])['body']['data'];
        $this->assertNotSame(self::P_FOREIGN, $foreign['career_path_id']);
        $this->assertNotContains('Foreign Role', array_column($foreign['nodes'], 'jobrole'));
    }

    // ---- an engine switch on: a self-rated pass is not measured evidence ----

    public function test_with_the_self_rating_switch_on_a_self_rated_pass_is_listed_as_unverified_and_cannot_make_anyone_ready(): void
    {
        // four requirements at level 3; Asha rated all four 4 - herself
        foreach ([0, 1, 2, 3] as $i) {
            [$item] = $this->competency(3300 + $i, 'Self rated ' . $i, [1]);
            $this->needsLevel(3300 + $i, 3, true, self::R_SENIOR);
            $this->rate(self::ASHA, $item, 4, 'self', self::ASHA);
        }

        $off = $this->nextRole($this->ashaOnMainPath());
        $this->assertSame(['ready', 4, 4], [$off['readiness'], $off['measured_count'], $off['met_count']], 'switch off: the old reading, four met');
        $this->assertSame([], $off['not_met']);

        $this->setSwitch(EngineSwitches::SELF_RATING, true);
        $on = $this->nextRole($this->ashaOnMainPath());
        $this->assertSame(['not_enough_information', 0, 0, 4], [$on['readiness'], $on['measured_count'], $on['met_count'], $on['requirement_count']]);
        $this->assertSame(['unverified', 'unverified', 'unverified', 'unverified'], array_column($on['not_met'], 'state'), "the engine's own word is carried to the screen");
        $this->assertSame(0, $on['unmet_count'], 'an unverified row is not a shortfall either');
    }

    public function test_reading_the_explorer_writes_nothing(): void
    {
        $this->needs(self::R_SENIOR, [3, 3], [3, 2]);
        $tables = ['s_competency_career_paths', 's_competency_career_path_steps', 's_competency_development_plans', 'jobrole_competency_map', 'competency_kasba_rating', 's_competency_settings'];
        $count = fn () => array_map(fn ($t) => DB::table($t)->count(), $tables);
        $before = $count();

        $this->ashaOnMainPath();
        $this->showAs(self::HIRA, self::P_MAIN);
        $this->indexAs(self::HIRA);
        $this->roleOptionsAs(self::HIRA);

        $this->assertSame($before, $count());
    }
}
