<?php

namespace Tests\Unit\Onboarding;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

/**
 * The shapes the engine refuses at the moment the catalogue is built: a step that is not well formed, a journey that holds another module's step, a key defined twice, a
 * prerequisite nobody defines and prerequisites that run in a circle. (What the REAL catalogue says is the catalogue integrity test's business, not this one's.)
 */
class CatalogueStructureTest extends TestCase
{
    protected function tearDown(): void
    {
        CatalogueRegistry::reset();
        parent::tearDown();
    }

    private function step(string $key = 'hrms.a', array $over = []): Step
    {
        $args = $over + [
            'key' => $key, 'kind' => 'setup', 'scope' => 'org', 'title' => 'Do a', 'why' => 'Because', 'doneWhen' => 'It is done',
            'gate' => Gate::view('/x/a'), 'actionLabel' => 'Open', 'actionLink' => '/x/a', 'audience' => ['*'], 'proof' => Proof::manual(), 'after' => [], 'skippable' => false,
        ];

        return new Step(...$args);
    }

    public function test_a_step_refuses_a_bad_key_kind_scope_audience_and_a_personal_proof_on_an_organisation_step(): void
    {
        $bad = [
            'key without a module' => fn () => $this->step('nodot'),
            'key in capitals' => fn () => $this->step('Hrms.A'),
            'key too long' => fn () => $this->step('hrms.' . str_repeat('a', 100)),
            'kind' => fn () => $this->step('hrms.a', ['kind' => 'configure']),
            'scope' => fn () => $this->step('hrms.a', ['scope' => 'team']),
            'empty audience' => fn () => $this->step('hrms.a', ['audience' => []]),
            'unknown role' => fn () => $this->step('hrms.a', ['audience' => ['wizard']]),
            'star with a role' => fn () => $this->step('hrms.a', ['audience' => ['*', 'employee']]),
            'org step with a per-user proof' => fn () => $this->step('hrms.a', ['proof' => Proof::rows('t', 1, userColumn: 'user_id')]),
            'after itself' => fn () => $this->step('hrms.a', ['after' => ['hrms.a']]),
        ];

        foreach ($bad as $name => $make) {
            try {
                $make();
                $this->fail("{$name} was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_gate_is_a_menu_link_and_one_of_three_rights(): void
    {
        $this->assertSame(['/a/b', 'edit'], [Gate::edit('/a/b')->link, Gate::edit('/a/b')->right]);
        $this->assertSame('add', Gate::add('/a')->right);
        $this->assertSame('view', (new Gate('/a'))->right);

        foreach ([fn () => new Gate('no-slash'), fn () => new Gate(''), fn () => new Gate('/a', 'delete'), fn () => new Gate('/a', 'own')] as $make) {
            try {
                $make();
                $this->fail('a bad gate was accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_step_knows_its_module_its_audience_and_whether_data_proves_it(): void
    {
        $everyone = $this->step('hrms.a');
        $hr = $this->step('hrms.b', ['audience' => ['hr_manager', 'hr_manager', 'administrator'], 'proof' => Proof::rows('t')]);

        $this->assertSame('hrms', $hr->module());
        $this->assertTrue($everyone->isForEveryone());
        $this->assertTrue($everyone->isForRole(null) && $everyone->isForRole('employee'));
        $this->assertSame(['hr_manager', 'administrator'], $hr->audience);
        $this->assertTrue($hr->isForRole('hr_manager'));
        $this->assertFalse($hr->isForRole('employee'));
        $this->assertFalse($hr->isForRole(null), 'a role nobody can name is for nothing but "everyone"');
        $this->assertFalse($everyone->isDerived());
        $this->assertTrue($hr->isDerived());
    }

    public function test_a_journey_refuses_a_foreign_step_a_repeated_step_and_an_unknown_module(): void
    {
        $this->assertCount(1, (new Journey('hrms', 'HRMS', 'x', [$this->step('hrms.a')]))->steps);

        foreach ([
            fn () => new Journey('hrms', 'HRMS', 'x', [$this->step('crm.a')]),
            fn () => new Journey('hrms', 'HRMS', 'x', [$this->step('hrms.a'), $this->step('hrms.a')]),
            fn () => new Journey('billing', 'x', 'x', []),
            fn () => new Journey('hrms', 'HRMS', 'x', ['not a step']),
        ] as $make) {
            try {
                $make();
                $this->fail('a bad journey was accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_registry_orders_journeys_finds_steps_and_lists_every_link_once(): void
    {
        $registry = CatalogueRegistry::using([
            new Journey('platform', 'P', 'p', [$this->step('platform.a', ['gate' => Gate::view('/x/p')])]),
            new Journey('hrms', 'H', 'h', [$this->step('hrms.a'), $this->step('hrms.b', ['after' => ['hrms.a']])]),
        ]);

        $this->assertSame(['hrms', 'platform'], array_map(fn (Journey $journey) => $journey->module, $registry->journeys()), 'the catalogue order, not the order given');
        $this->assertSame('hrms.b', $registry->step('hrms.b')->key);
        $this->assertNull($registry->step('hrms.zzz'));
        $this->assertNull($registry->journey('crm'));
        $this->assertSame(['/x/a', '/x/p'], $registry->gateLinks(), 'two steps share a link: it is listed once');
        $this->assertSame($registry, CatalogueRegistry::current());

        CatalogueRegistry::reset();
        $this->assertNotSame($registry, CatalogueRegistry::current());
        $this->assertSame(CatalogueRegistry::default(), CatalogueRegistry::current());
    }

    public function test_the_registry_refuses_a_journey_or_a_step_defined_twice(): void
    {
        $this->expectException(LogicException::class);
        CatalogueRegistry::using([new Journey('hrms', 'H', 'h', []), new Journey('hrms', 'H again', 'h', [])]);
    }

    public function test_the_registry_refuses_a_prerequisite_nobody_defines(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("'hrms.ghost'");
        CatalogueRegistry::using([new Journey('hrms', 'H', 'h', [$this->step('hrms.a', ['after' => ['hrms.ghost']])])]);
    }

    public function test_the_registry_refuses_prerequisites_that_run_in_a_circle_even_across_journeys(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('circle');
        CatalogueRegistry::using([
            new Journey('hrms', 'H', 'h', [$this->step('hrms.a', ['after' => ['crm.b']])]),
            new Journey('crm', 'C', 'c', [$this->step('crm.b', ['after' => ['hrms.a']])]),
        ]);
    }

    public function test_a_prerequisite_in_another_journey_is_fine(): void
    {
        $registry = CatalogueRegistry::using([
            new Journey('hrms', 'H', 'h', [$this->step('hrms.a')]),
            new Journey('crm', 'C', 'c', [$this->step('crm.b', ['after' => ['hrms.a']])]),
        ]);

        $this->assertSame(['hrms.a'], $registry->step('crm.b')->after);
    }
}
