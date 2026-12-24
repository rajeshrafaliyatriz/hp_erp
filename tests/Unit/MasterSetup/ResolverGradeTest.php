<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\GradeFacts;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use Tests\TestCase;

/**
 * The resolver's TRUTH TABLE with the grade level, written by hand (the older table is `ResolverTest`, which stays as it was).
 *
 * Precedence, narrowest first: employee > department > grade > category > organisation. The people (organisation 10; every one has the grade written as the CODE of a step of the grade list):
 *
 *   u1  department 5, category contract, grade g3      u2  department 5, no category, grade g3
 *   u3  department 6, category contract, grade g3      u4  department 6, category contract, grade g2 (no rule is ever saved for g2)
 *   u5  no department, category contract, grade g3     u6  department 6, no category, no grade
 *   u7  department 5, category contract, grade g3, AND a personal exception
 *   u8  department 6, category contract, and a source that says nothing about grades for this person (no `grade` key at all)
 *   u99 belongs to ANOTHER organisation (and has grade g3)
 *
 * The second half is about the optional second door of a facts source (`GradeFacts`): it is asked ONLY when the area being resolved holds a version at the grade level (or the caller says one
 * is about to be saved), which is what makes an organisation with no grade rule cost exactly what it cost before grades existed.
 */
class ResolverGradeTest extends TestCase
{
    private const T = 10;

    private const TODAY = '2027-04-01';

    private const AREA = 'people.probation_notice';

    private PolicyStore $store;

    private Resolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        $this->store = new PolicyStore();

        // the facts carry the grade themselves, as a source that already knows it may
        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                $all = [
                    10 => [
                        1 => ['department' => 5, 'category' => 'contract', 'grade' => 'g3'],
                        2 => ['department' => 5, 'category' => null, 'grade' => 'g3'],
                        3 => ['department' => 6, 'category' => 'contract', 'grade' => 'g3'],
                        4 => ['department' => 6, 'category' => 'contract', 'grade' => 'g2'],
                        5 => ['department' => null, 'category' => 'contract', 'grade' => 'g3'],
                        6 => ['department' => 6, 'category' => null, 'grade' => null],
                        7 => ['department' => 5, 'category' => 'contract', 'grade' => 'g3'],
                        8 => ['department' => 6, 'category' => 'contract'],
                    ],
                    11 => [99 => ['department' => 5, 'category' => null, 'grade' => 'g3']],
                ];

                return array_intersect_key($all[$tenant] ?? [], array_flip($userIds));
            }
        };
        $this->resolver = new Resolver($this->store, $facts);
    }

    private function set(string $scope, string $id, string $label, string $from = self::TODAY, int $tenant = self::T, string $area = self::AREA): void
    {
        $this->store->append($tenant, $area, $scope, $id, Version::SET, ['label' => $label], $from, self::TODAY, null, 1);
    }

    /** @return array{0: string, 1: ?string} the level that supplied the policy and its label */
    private function sourceAndLabel(int $user, string $asOf = '2027-04-02', int $tenant = self::T): array
    {
        $r = $this->resolver->resolve($tenant, self::AREA, $user, $asOf);

        return [$r->source, $r->version?->payload['label'] ?? null];
    }

    /** @return list<string> `type:id:outcome` of every level asked, narrowest first */
    private function why(int $user, ?Resolver $resolver = null, string $asOf = '2027-04-02'): array
    {
        $r = ($resolver ?? $this->resolver)->resolve(self::T, self::AREA, $user, $asOf);

        return array_map(static fn (array $c): string => $c['scope_type'] . ':' . $c['scope_id'] . ':' . $c['outcome'], $r->considered);
    }

    private function everyLevel(): void
    {
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::CATEGORY, 'contract', 'cat');
        $this->set(Scope::GRADE, 'g3', 'grd');
        $this->set(Scope::DEPARTMENT, '5', 'dept');
        $this->set(Scope::EMPLOYEE, '7', 'emp');
    }

    // ── the order ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_narrowest_level_wins_with_a_grade_in_the_chain(): void
    {
        $this->everyLevel();

        $this->assertSame(['employee', 'emp'], $this->sourceAndLabel(7), 'a personal exception beats department, grade and category');
        $this->assertSame(['department', 'dept'], $this->sourceAndLabel(1), 'DEPARTMENT BEATS GRADE: department 5 has a rule');
        $this->assertSame(['department', 'dept'], $this->sourceAndLabel(2), 'department 5, no category: department');
        $this->assertSame(['grade', 'grd'], $this->sourceAndLabel(3), 'GRADE BEATS CATEGORY: a Contract person who is G3 follows the G3 rule');
        $this->assertSame(['grade', 'grd'], $this->sourceAndLabel(5), 'no department at all: the grade still applies, and again it beats the category');
        $this->assertSame(['category', 'cat'], $this->sourceAndLabel(4), 'G2 has no rule: the person falls through to the category rule');
        $this->assertSame(['organisation', 'org'], $this->sourceAndLabel(6), 'no grade, no category, department 6 has no rule: the organisation');
        $this->assertSame(['category', 'cat'], $this->sourceAndLabel(8), 'a source that gives no grade for the person: the grade level is not asked, the old answer');
    }

    public function test_with_only_a_grade_a_category_and_the_organisation_the_grade_beats_the_category(): void
    {
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::CATEGORY, 'contract', 'cat');
        $this->set(Scope::GRADE, 'g3', 'grd');

        $this->assertSame(['grade', 'grd'], $this->sourceAndLabel(1), 'Contract and G3: the grade rule');
        $this->assertSame(['grade', 'grd'], $this->sourceAndLabel(2), 'no category, G3: the grade rule');
        $this->assertSame(['category', 'cat'], $this->sourceAndLabel(4), 'Contract and G2: the category rule');
        $this->assertSame(['organisation', 'org'], $this->sourceAndLabel(6), 'neither: the organisation');
    }

    public function test_a_grade_rule_alone_applies_to_that_grade_and_to_nobody_else(): void
    {
        $this->set(Scope::GRADE, 'g3', 'grd');

        $this->assertSame(['grade', 'grd'], $this->sourceAndLabel(1));
        $this->assertSame(['grade', 'grd'], $this->sourceAndLabel(5));
        $this->assertSame(['none', null], $this->sourceAndLabel(4), 'G2');
        $this->assertSame(['none', null], $this->sourceAndLabel(6), 'no grade');
        $this->assertSame(['none', null], $this->sourceAndLabel(8), 'no grade key at all');
    }

    public function test_a_grade_rule_never_reaches_a_person_of_another_organisation(): void
    {
        $this->set(Scope::GRADE, 'g3', 'ten-grade', self::TODAY, 10);
        $this->set(Scope::GRADE, 'g3', 'eleven-grade', self::TODAY, 11);

        $this->assertSame(['grade', 'ten-grade'], $this->sourceAndLabel(1, '2027-04-02', 10));
        $this->assertSame(['grade', 'eleven-grade'], $this->sourceAndLabel(99, '2027-04-02', 11));
        $this->assertSame('none', $this->resolver->resolve(10, self::AREA, 99, '2027-04-02')->source, 'user 99 is not in organisation 10');
    }

    // ── the why ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_why_lists_the_grade_between_the_department_and_the_category(): void
    {
        $this->everyLevel();

        $this->assertSame(['employee:3:nothing', 'department:6:nothing', 'grade:g3:set'], $this->why(3), 'it stops at the level that supplied the policy');
        $this->assertSame(['employee:4:nothing', 'department:6:nothing', 'grade:g2:nothing', 'category:contract:set'], $this->why(4), 'G2 has nothing: the question goes on to the category');
        $this->assertSame(['employee:1:nothing', 'department:5:set'], $this->why(1));
    }

    public function test_a_person_with_no_grade_has_no_grade_line_in_the_why(): void
    {
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::GRADE, 'g3', 'grd');

        $this->assertSame(['employee:6:nothing', 'department:6:nothing', 'organisation::set'], $this->why(6), 'no grade, no category: only the levels the person has');
        $this->assertSame(['employee:8:nothing', 'department:6:nothing', 'category:contract:nothing', 'organisation::set'], $this->why(8), 'no grade key: exactly the four levels there always were');
    }

    public function test_an_inherit_version_at_the_grade_level_passes_the_question_to_the_category(): void
    {
        $this->everyLevel();
        $this->store->append(self::T, self::AREA, Scope::GRADE, 'g3', Version::INHERIT, null, '2027-04-05', self::TODAY, 'rule ended', 1);

        $this->assertSame(['grade', 'grd'], $this->sourceAndLabel(3, '2027-04-04'), 'in force until it is ended');
        $this->assertSame(['category', 'cat'], $this->sourceAndLabel(3, '2027-04-05'), 'once ended, the category rule applies to the Contract G3 person again');
        $this->assertSame(['employee:3:nothing', 'department:6:nothing', 'grade:g3:inherit', 'category:contract:set'], $this->why(3, null, '2027-04-05'));
    }

    // ── dates ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_scheduled_grade_rule_does_not_apply_before_its_date(): void
    {
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::GRADE, 'g3', 'grd-from-june', '2027-06-01');

        $this->assertSame(['organisation', 'org'], $this->sourceAndLabel(3, '2027-05-31'));
        $this->assertSame(['grade', 'grd-from-june'], $this->sourceAndLabel(3, '2027-06-01'));
    }

    public function test_a_persons_timeline_changes_where_the_rule_of_their_own_grade_changes_and_nowhere_else(): void
    {
        $this->set(Scope::ORGANISATION, '', 'org-1');
        $this->set(Scope::GRADE, 'g2', 'other-grade', '2027-07-01');        // not person 3's grade
        $this->set(Scope::GRADE, 'g3', 'g3-from-august', '2027-08-01');     // person 3's grade

        $timeline = $this->resolver->timeline(self::T, self::AREA, 3, '2027-04-01', '2027-12-31');

        $this->assertSame(['2027-04-01', '2027-08-01'], array_column($timeline, 'from'), 'the other grade\'s change on 1 July does not split this person\'s timeline');
        $this->assertSame(['org-1', 'g3-from-august'], array_map(fn ($e) => $e['version']->payload['label'], $timeline));
        $this->assertSame(['organisation', 'grade'], array_column($timeline, 'source'));
    }

    public function test_resolving_many_people_gives_the_same_answers_as_one_at_a_time_with_grades_in_the_chain(): void
    {
        $this->everyLevel();

        $many = $this->resolver->resolveMany(self::T, self::AREA, [1, 2, 3, 4, 5, 6, 7, 8, 99], '2027-04-02');
        foreach ([1, 2, 3, 4, 5, 6, 7, 8, 99] as $user) {
            $one = $this->resolver->resolve(self::T, self::AREA, $user, '2027-04-02');
            $this->assertSame($one->toArray(), $many[$user]->toArray(), "person $user");
        }
    }

    // ── the old answers, to the letter ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_source_with_no_grade_key_gives_exactly_the_old_answers_even_when_a_grade_rule_exists(): void
    {
        // the double every older test uses: department and category only, no grade key
        $old = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return array_intersect_key([
                    1 => ['department' => 5, 'category' => 'contract'],
                    4 => ['department' => null, 'category' => null],
                ], array_flip($userIds));
            }
        };
        $resolver = new Resolver($this->store, $old);
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::CATEGORY, 'contract', 'cat');
        $this->set(Scope::GRADE, 'g3', 'grd');   // nobody can be on it: the source knows no grades

        $one = $resolver->resolve(self::T, self::AREA, 1, '2027-04-02')->toArray();
        $this->assertSame('category', $one['source']);
        $this->assertSame([
            ['scope_type' => 'employee', 'scope_id' => '1', 'outcome' => 'nothing'],
            ['scope_type' => 'department', 'scope_id' => '5', 'outcome' => 'nothing'],
            ['scope_type' => 'category', 'scope_id' => 'contract', 'outcome' => 'set'],
        ], $one['considered'], 'the why of the old four levels, with no grade line');

        $this->assertSame(['employee:4:nothing', 'organisation::set'], $this->why(4, $resolver));
        $this->assertSame('organisation', $resolver->resolve(self::T, self::AREA, 4, '2027-04-02')->source);
    }

    // ── the second door: asked only when it matters ──────────────────────────────────────────────────────────────────────────────

    /** A source that gives no grade in `many()` and gives grades through the optional door, and remembers every time the door was asked. */
    private function doorFacts(): object
    {
        return new class implements GradeFacts, SubjectFacts {
            /** @var list<array{0: int, 1: list<int>}> */
            public array $asked = [];

            public function many(int $tenant, array $userIds): array
            {
                $all = [
                    10 => [
                        1 => ['department' => 5, 'category' => 'contract'],
                        2 => ['department' => 5, 'category' => null],
                        3 => ['department' => 6, 'category' => 'contract'],
                        4 => ['department' => 6, 'category' => 'contract'],
                    ],
                ];

                return array_intersect_key($all[$tenant] ?? [], array_flip($userIds));
            }

            public function grades(int $tenant, array $userIds): array
            {
                $this->asked[] = [$tenant, $userIds];

                return array_intersect_key([1 => 'g3', 3 => 'g3', 4 => 'g2'], array_flip($userIds));
            }
        };
    }

    public function test_the_second_door_is_not_asked_while_the_area_holds_no_grade_rule(): void
    {
        $facts = $this->doorFacts();
        $resolver = new Resolver($this->store, $facts);
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::CATEGORY, 'contract', 'cat');
        $this->set(Scope::DEPARTMENT, '5', 'dept');

        $answers = [];
        foreach ([1, 2, 3, 4] as $user) {
            $answers[$user] = $resolver->resolve(self::T, self::AREA, $user, '2027-04-02')->source;
        }
        $resolver->resolveMany(self::T, self::AREA, [1, 2, 3, 4], '2027-04-02');
        $resolver->timeline(self::T, self::AREA, 3, '2027-04-01', '2027-12-31');

        $this->assertSame([], $facts->asked, 'nobody\'s grade is looked up: nothing could use it');
        $this->assertSame([1 => 'department', 2 => 'department', 3 => 'category', 4 => 'category'], $answers, 'the answers are the ones of the four older levels');
        $this->assertSame(['employee:3:nothing', 'department:6:nothing', 'category:contract:set'], $this->why(3, $resolver), 'and so is the why');
    }

    public function test_the_second_door_is_asked_once_for_the_whole_call_when_the_area_holds_a_grade_rule(): void
    {
        $facts = $this->doorFacts();
        $resolver = new Resolver($this->store, $facts);
        $this->set(Scope::CATEGORY, 'contract', 'cat');
        $this->set(Scope::GRADE, 'g3', 'grd');
        $this->set(Scope::DEPARTMENT, '5', 'dept');

        $out = $resolver->resolveMany(self::T, self::AREA, [1, 2, 3, 4], '2027-04-02');

        $this->assertCount(1, $facts->asked, 'one question for all the people, however many there are');
        $this->assertSame([self::T, [1, 2, 3, 4]], $facts->asked[0]);
        $this->assertSame(
            ['department', 'department', 'grade', 'category'],
            array_map(fn (int $u) => $out[$u]->source, [1, 2, 3, 4]),
            'u1 and u2 are in department 5 (it has a rule); u3 is G3 in department 6; u4 is G2, which has no rule, so the category rule applies',
        );
    }

    public function test_a_grade_rule_of_another_area_does_not_make_this_area_ask(): void
    {
        $facts = $this->doorFacts();
        $resolver = new Resolver($this->store, $facts);
        $this->set(Scope::GRADE, 'g3', 'grd', self::TODAY, self::T, 'some.other_area');
        $this->set(Scope::ORGANISATION, '', 'org');

        $this->assertSame('organisation', $resolver->resolve(self::T, self::AREA, 3, '2027-04-02')->source);
        $this->assertSame([], $facts->asked);
    }

    public function test_a_grade_rule_of_another_organisation_does_not_make_this_organisation_ask(): void
    {
        $facts = $this->doorFacts();
        $resolver = new Resolver($this->store, $facts);
        $this->set(Scope::GRADE, 'g3', 'grd', self::TODAY, 11);
        $this->set(Scope::ORGANISATION, '', 'org');

        $this->assertSame('organisation', $resolver->resolve(self::T, self::AREA, 3, '2027-04-02')->source);
        $this->assertSame([], $facts->asked);
    }

    public function test_a_grade_rule_that_has_not_started_is_not_asked_for_until_its_day(): void
    {
        $facts = $this->doorFacts();
        $resolver = new Resolver($this->store, $facts);
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::GRADE, 'g3', 'grd-from-june', '2027-06-01');

        $this->assertSame('organisation', $resolver->resolve(self::T, self::AREA, 3, '2027-05-31')->source);
        $this->assertSame([], $facts->asked, 'before its day the area holds no grade rule');

        $this->assertSame('grade', $resolver->resolve(self::T, self::AREA, 3, '2027-06-01')->source);
        $this->assertCount(1, $facts->asked);
    }

    public function test_a_grade_rule_that_was_ended_still_makes_the_source_ask_so_that_the_why_is_complete(): void
    {
        $facts = $this->doorFacts();
        $resolver = new Resolver($this->store, $facts);
        $this->set(Scope::CATEGORY, 'contract', 'cat');
        $this->set(Scope::GRADE, 'g3', 'grd');
        $this->store->append(self::T, self::AREA, Scope::GRADE, 'g3', Version::INHERIT, null, '2027-04-05', self::TODAY, 'ended', 1);

        $this->assertSame(['employee:3:nothing', 'department:6:nothing', 'grade:g3:inherit', 'category:contract:set'], $this->why(3, $resolver, '2027-04-05'));
        $this->assertCount(1, $facts->asked);
    }

    public function test_a_caller_can_ask_for_grades_before_any_grade_rule_exists(): void
    {
        $facts = $this->doorFacts();
        $resolver = new Resolver($this->store, $facts);
        $this->set(Scope::ORGANISATION, '', 'org');

        $plain = $resolver->resolveMany(self::T, self::AREA, [3], '2027-04-02');
        $this->assertSame([], $facts->asked);
        $this->assertNotContains('grade', array_column($plain[3]->considered, 'scope_type'));

        $asked = $resolver->resolveMany(self::T, self::AREA, [3], '2027-04-02', true);
        $this->assertCount(1, $facts->asked, 'who would a grade rule reach? needs the grades although no rule is saved yet');
        $this->assertContains('grade', array_column($asked[3]->considered, 'scope_type'), 'the person is in the chain of a grade rule');
        $this->assertSame('organisation', $asked[3]->source, 'and the answer itself is still the organisation\'s');
    }

    public function test_the_facts_own_grade_comes_before_the_second_door(): void
    {
        $both = new class implements GradeFacts, SubjectFacts {
            public int $asked = 0;

            public function many(int $tenant, array $userIds): array
            {
                return array_intersect_key([3 => ['department' => 6, 'category' => 'contract', 'grade' => 'g3']], array_flip($userIds));
            }

            public function grades(int $tenant, array $userIds): array
            {
                $this->asked++;

                return array_fill_keys($userIds, 'g2');
            }
        };
        $resolver = new Resolver($this->store, $both);
        $this->set(Scope::GRADE, 'g3', 'grd-3');
        $this->set(Scope::GRADE, 'g2', 'grd-2');

        $this->assertSame('grd-3', $resolver->resolve(self::T, self::AREA, 3, '2027-04-02')->version?->payload['label'], 'the grade the facts carry is the person\'s');
    }

    public function test_a_person_the_second_door_does_not_list_has_no_grade_and_a_stranger_is_never_sent_to_it(): void
    {
        $facts = $this->doorFacts();
        $resolver = new Resolver($this->store, $facts);
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::GRADE, 'g3', 'grd');

        $out = $resolver->resolveMany(self::T, self::AREA, [2, 3, 77], '2027-04-02');

        $this->assertSame('organisation', $out[2]->source, 'person 2 has no grade');
        $this->assertSame('grade', $out[3]->source);
        $this->assertSame('not_in_organisation', $out[77]->problem);
        $this->assertSame([[self::T, [2, 3]]], $facts->asked, 'only the people the source knows are sent to the second door');
    }

    public function test_a_source_without_the_second_door_is_never_asked_for_one(): void
    {
        // the older doubles implement SubjectFacts only: a grade rule changes nothing for them and nothing fails
        $old = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return array_intersect_key([3 => ['department' => 6, 'category' => 'contract']], array_flip($userIds));
            }
        };
        $resolver = new Resolver($this->store, $old);
        $this->set(Scope::GRADE, 'g3', 'grd');

        $this->assertSame('none', $resolver->resolve(self::T, self::AREA, 3, '2027-04-02')->source);
        $this->assertSame('none', $resolver->resolveMany(self::T, self::AREA, [3], '2027-04-02', true)[3]->source, 'even when the caller asks');
    }
}
