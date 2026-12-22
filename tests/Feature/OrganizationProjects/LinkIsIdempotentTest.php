<?php

namespace Tests\Feature\OrganizationProjects;

use Carbon\Carbon;
use Tests\TestCase;

/**
 * Connecting a project that is ALREADY connected to this Organization succeeds and changes nothing (a double click, a retry after a lost answer): the same answer, the stored row exactly as
 * it was (not even "who touched it and when" moves), and the answer says `replayed` so that nobody counts it as a second action.
 */
class LinkIsIdempotentTest extends TestCase
{
    use OrganizationProjectsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    public function test_a_second_connection_of_the_same_project_to_the_same_organization_changes_nothing(): void
    {
        $acme = $this->org(null, 'Acme School');
        $project = $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-ROLL-1']);

        $first = $this->linkProject($acme, $project, $this->edie)->assertOk();
        $this->assertArrayNotHasKey('replayed', $first->json(), 'the first call did something: it is not a replay');
        $stored = $this->projectRow($project);
        $neighbours = $this->neighbours();

        Carbon::setTestNow('2026-12-17 08:00:00');
        $second = $this->linkProject($acme, $project, $this->edie)->assertOk();

        $this->assertSame($first->json('data'), $second->json('data'), 'the same row shape and values');
        $this->assertSame('Project linked.', $second->json('message'));
        $this->assertTrue($second->json('replayed'), 'the answer says that nothing was done');
        $this->assertSame($stored, $this->projectRow($project), 'the row, its updated_at and updated_by included, is exactly as the first call left it');
        $this->assertSame($neighbours, $this->neighbours());
        $this->assertSame([(string) $project], $this->listedIds($acme, $this->edie), 'still listed once');
    }

    public function test_another_person_repeating_it_changes_nothing_either(): void
    {
        $acme = $this->org(null, 'Acme School');
        $project = $this->project();
        $this->linkProject($acme, $project, $this->edie)->assertOk();
        $stored = $this->projectRow($project);
        $eli = $this->person('Eli', 'Editor', $this->P_ORG_EDITOR, $this->T);

        $this->linkProject($acme, $project, $eli)->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame($stored, $this->projectRow($project));
        $this->assertSame($this->edie, (int) $stored['updated_by'], 'still the person who really did it');
    }
}
