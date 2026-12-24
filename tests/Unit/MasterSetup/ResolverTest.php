<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use Tests\TestCase;

/**
 * The resolver's TRUTH TABLE, written by hand: which level supplies the policy for whom on which date.
 *
 * Precedence, narrowest first: employee > department > category > organisation. An `inherit` version or an empty level passes the question wider; no level at all is `none`.
 * The people (organisation 10):
 *
 *   u1  department 5, category contract      u2  department 5, no category      u3  department 6, category contract
 *   u4  no department, no category           u7  department 5, category contract, AND a personal exception
 *   u99 belongs to ANOTHER organisation
 */
class ResolverTest extends TestCase
{
    private const T = 10;

    private const TODAY = '2027-04-01';

    private PolicyStore $store;

    private Resolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        $this->store = new PolicyStore();

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                $all = [
                    10 => [
                        1 => ['department' => 5, 'category' => 'contract'],
                        2 => ['department' => 5, 'category' => null],
                        3 => ['department' => 6, 'category' => 'contract'],
                        4 => ['department' => null, 'category' => null],
                        7 => ['department' => 5, 'category' => 'contract'],
                    ],
                    11 => [99 => ['department' => 5, 'category' => null]],
                ];

                return array_intersect_key($all[$tenant] ?? [], array_flip($userIds));
            }
        };
        $this->resolver = new Resolver($this->store, $facts);
    }

    private function set(string $scope, string $id, string $label, string $from = self::TODAY, int $tenant = self::T): void
    {
        $this->store->append($tenant, 'leave.policy', $scope, $id, Version::SET, ['label' => $label], $from, self::TODAY, null, 1);
    }

    private function sourceAndLabel(int $user, string $asOf = '2027-04-02', int $tenant = self::T): array
    {
        $r = $this->resolver->resolve($tenant, 'leave.policy', $user, $asOf);

        return [$r->source, $r->version?->payload['label'] ?? null];
    }

    private function fullHierarchy(): void
    {
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::CATEGORY, 'contract', 'cat');
        $this->set(Scope::DEPARTMENT, '5', 'dept');
        $this->set(Scope::EMPLOYEE, '7', 'emp');
    }

    public function test_the_narrowest_level_wins(): void
    {
        $this->fullHierarchy();

        $this->assertSame(['employee', 'emp'], $this->sourceAndLabel(7), 'a personal exception beats department and category');
        $this->assertSame(['department', 'dept'], $this->sourceAndLabel(1), 'department beats category');
        $this->assertSame(['department', 'dept'], $this->sourceAndLabel(2), 'no category: department');
        $this->assertSame(['category', 'cat'], $this->sourceAndLabel(3), 'another department with no policy: category');
        $this->assertSame(['organisation', 'org'], $this->sourceAndLabel(4), 'no department, no category: the organisation default');
    }

    public function test_an_inherit_version_passes_the_question_to_the_next_wider_level(): void
    {
        $this->fullHierarchy();
        $this->store->append(self::T, 'leave.policy', Scope::EMPLOYEE, '7', Version::INHERIT, null, '2027-04-05', self::TODAY, 'exception ended', 1);

        $this->assertSame(['employee', 'emp'], $this->sourceAndLabel(7, '2027-04-04'), 'the exception is in force until it is ended');
        $this->assertSame(['department', 'dept'], $this->sourceAndLabel(7, '2027-04-05'), 'once ended, the department policy applies again');
        $r = $this->resolver->resolve(self::T, 'leave.policy', 7, '2027-04-05');
        $this->assertSame(['inherit', 'set'], array_column($r->considered, 'outcome'), 'the "why" shows the ended exception and then the department');
    }

    public function test_a_scheduled_version_does_not_apply_before_its_date(): void
    {
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->set(Scope::DEPARTMENT, '5', 'dept-from-june', '2027-06-01');

        $this->assertSame(['organisation', 'org'], $this->sourceAndLabel(2, '2027-05-31'));
        $this->assertSame(['department', 'dept-from-june'], $this->sourceAndLabel(2, '2027-06-01'));
    }

    public function test_an_organisation_change_applies_from_its_date_and_not_before(): void
    {
        $this->set(Scope::ORGANISATION, '', 'v1');
        $this->set(Scope::ORGANISATION, '', 'v2', '2027-07-01');

        $this->assertSame(['organisation', 'v1'], $this->sourceAndLabel(4, '2027-06-30'));
        $this->assertSame(['organisation', 'v2'], $this->sourceAndLabel(4, '2027-07-01'));
    }

    public function test_nothing_configured_is_none_so_the_module_keeps_its_old_behaviour(): void
    {
        $this->assertSame(['none', null], $this->sourceAndLabel(1));

        $this->set(Scope::ORGANISATION, '', 'org', '2027-06-01');
        $this->assertSame(['none', null], $this->sourceAndLabel(1, '2027-05-31'), 'a policy that has not started is not a policy');
    }

    public function test_a_person_from_another_organisation_is_never_resolved(): void
    {
        $this->fullHierarchy();

        $r = $this->resolver->resolve(self::T, 'leave.policy', 99, '2027-04-02');
        $this->assertSame('none', $r->source);
        $this->assertSame('not_in_organisation', $r->problem);
        $this->assertFalse($r->hasPolicy());
    }

    public function test_one_organisations_policy_never_reaches_another_organisations_people(): void
    {
        $this->set(Scope::ORGANISATION, '', 'ten', self::TODAY, 10);
        $this->set(Scope::ORGANISATION, '', 'eleven', self::TODAY, 11);

        $this->assertSame(['organisation', 'ten'], $this->sourceAndLabel(4, '2027-04-02', 10));
        $this->assertSame(['organisation', 'eleven'], $this->sourceAndLabel(99, '2027-04-02', 11));
        $this->assertSame('none', $this->resolver->resolve(10, 'leave.policy', 99, '2027-04-02')->source, 'user 99 is not in organisation 10');
    }

    public function test_resolving_many_people_gives_the_same_answers_as_one_at_a_time(): void
    {
        $this->fullHierarchy();

        $many = $this->resolver->resolveMany(self::T, 'leave.policy', [1, 2, 3, 4, 7, 99], '2027-04-02');
        foreach ([1, 2, 3, 4, 7, 99] as $user) {
            $one = $this->resolver->resolve(self::T, 'leave.policy', $user, '2027-04-02');
            $this->assertSame($one->toArray(), $many[$user]->toArray(), "person $user");
        }
    }

    public function test_a_persons_timeline_changes_only_where_their_own_policy_changes(): void
    {
        $this->set(Scope::ORGANISATION, '', 'org-1');
        $this->set(Scope::ORGANISATION, '', 'org-2', '2027-07-01');
        $this->set(Scope::DEPARTMENT, '6', 'other-dept', '2027-08-01');       // not person 2's department
        $this->set(Scope::DEPARTMENT, '5', 'dept-5', '2027-09-01');            // person 2's department

        $timeline = $this->resolver->timeline(self::T, 'leave.policy', 2, '2027-04-01', '2027-12-31');

        $this->assertSame(['2027-04-01', '2027-07-01', '2027-09-01'], array_column($timeline, 'from'), 'the other department\'s change on 1 August does not split this person\'s timeline');
        $this->assertSame(['org-1', 'org-2', 'dept-5'], array_map(fn ($e) => $e['version']->payload['label'], $timeline));
        $this->assertSame(['organisation', 'organisation', 'department'], array_column($timeline, 'source'));

        // A person with no department of their own (user 4) sees only organisation changes.
        $other = $this->resolver->timeline(self::T, 'leave.policy', 4, '2027-04-01', '2027-12-31');
        $this->assertSame(['2027-04-01', '2027-07-01'], array_column($other, 'from'));
    }

    public function test_a_timeline_before_anything_starts_is_empty_of_policy_and_a_stranger_gets_none(): void
    {
        $this->set(Scope::ORGANISATION, '', 'org-1', '2027-06-01');

        $t = $this->resolver->timeline(self::T, 'leave.policy', 4, '2027-04-01', '2027-12-31');
        $this->assertSame(['2027-04-01', '2027-06-01'], array_column($t, 'from'));
        $this->assertNull($t[0]['version'], 'nothing applies before the first version starts');
        $this->assertSame('org-1', $t[1]['version']->payload['label']);

        $stranger = $this->resolver->timeline(self::T, 'leave.policy', 99, '2027-04-01', '2027-12-31');
        $this->assertCount(1, $stranger);
        $this->assertNull($stranger[0]['version'], 'a person of another organisation is never given this organisation\'s policy');
    }

    public function test_the_organisation_default_alone(): void
    {
        $this->assertNull($this->resolver->organisationDefault(self::T, 'leave.policy', '2027-04-02'));
        $this->set(Scope::ORGANISATION, '', 'org');
        $this->assertSame('org', $this->resolver->organisationDefault(self::T, 'leave.policy', '2027-04-02')?->payload['label']);
    }
}
