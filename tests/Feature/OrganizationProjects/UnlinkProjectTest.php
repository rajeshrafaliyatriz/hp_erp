<?php

namespace Tests\Feature\OrganizationProjects;

use Carbon\Carbon;
use Tests\TestCase;

/**
 * DELETE /api/crm/organizations/{id}/projects/{projectId}: takes a project off THIS Organization (crm_organization_id back to NULL) and writes nothing else.
 * It works only for a project that is connected to this Organization: a free one, one held by another Organization and one that does not exist all answer the same 404 and are not written,
 * and so does the second call after a first one that worked.
 */
class UnlinkProjectTest extends TestCase
{
    use OrganizationProjectsWorld;

    private int $acme;

    private int $beta;

    private int $mine;

    private int $theirs;

    private int $free;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
        $this->beta = $this->org(null, 'Beta College');
        $this->mine = $this->project(['name' => 'Acme plan', 'code' => 'PRJ-ACME-1', 'crm_organization_id' => $this->acme, 'crm_opportunity_id' => 77]);
        $this->theirs = $this->project(['name' => 'Beta plan', 'code' => 'PRJ-BETA-1', 'crm_organization_id' => $this->beta]);
        $this->free = $this->project(['name' => 'Free plan', 'code' => 'PRJ-FREE-1']);

        $task = $this->task(['task_title' => 'Keep me']);
        $this->fileTask($this->mine, $task);
        $this->addMember($this->mine, $this->member);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    public function test_it_takes_the_project_off_and_writes_nothing_else(): void
    {
        $before = $this->projectRow($this->mine);
        $neighbours = $this->neighbours();
        Carbon::setTestNow('2026-12-16 11:00:00');

        $this->unlinkProject($this->acme, $this->mine, $this->edie)
            ->assertOk()
            ->assertExactJson(['status' => 1, 'message' => 'Project unlinked.', 'data' => ['id' => (string) $this->mine]]);

        $after = $this->projectRow($this->mine);
        $changed = array_keys(array_diff_assoc($after, $before));
        sort($changed);
        $this->assertSame(['crm_organization_id', 'updated_at', 'updated_by'], $changed);
        $this->assertNull($after['crm_organization_id']);
        $this->assertSame($this->edie, (int) $after['updated_by']);
        $this->assertSame(77, (int) $after['crm_opportunity_id'], 'the opportunity link is not touched');
        $this->assertSame($neighbours, $this->neighbours(), 'its tasks, its team, the organisations: untouched');
        $this->assertSame([], $this->listedIds($this->acme, $this->edie));
    }

    public function test_the_second_call_is_a_404_and_changes_nothing(): void
    {
        $this->unlinkProject($this->acme, $this->mine, $this->edie)->assertOk();
        $stored = $this->projectRow($this->mine);

        Carbon::setTestNow('2026-12-17 08:00:00');
        $this->unlinkProject($this->acme, $this->mine, $this->edie)
            ->assertStatus(404)
            ->assertExactJson(['status' => 0, 'message' => 'That project is not linked to this organization.']);

        $this->assertSame($stored, $this->projectRow($this->mine));
    }

    public function test_a_project_held_by_another_organization_is_not_unlinked_through_this_one(): void
    {
        $before = $this->projectRow($this->theirs);

        $this->unlinkProject($this->acme, $this->theirs, $this->edie)
            ->assertStatus(404)
            ->assertExactJson(['status' => 0, 'message' => 'That project is not linked to this organization.']);

        $this->assertSame($before, $this->projectRow($this->theirs));
        $this->assertSame($this->beta, $this->heldBy($this->theirs));
    }

    public function test_a_free_project_and_a_project_that_does_not_exist_are_the_same_404(): void
    {
        $before = $this->projectRow($this->free);

        $this->unlinkProject($this->acme, $this->free, $this->edie)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this organization.');
        $this->unlinkProject($this->acme, 987654, $this->edie)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this organization.');

        $this->assertSame($before, $this->projectRow($this->free));
    }

    public function test_an_organization_that_does_not_exist_is_404(): void
    {
        $this->unlinkProject(987654, $this->mine, $this->edie)->assertStatus(404)->assertJsonPath('message', 'Organization not found.');

        $this->assertSame($this->acme, $this->heldBy($this->mine));
    }

    public function test_connecting_it_again_afterwards_works(): void
    {
        $this->unlinkProject($this->acme, $this->mine, $this->edie)->assertOk();
        $this->linkProject($this->beta, $this->mine, $this->edie)->assertOk();

        $this->assertSame($this->beta, $this->heldBy($this->mine));
        $this->assertSame([], $this->listedIds($this->acme, $this->edie));
        $this->assertEqualsCanonicalizing([(string) $this->theirs, (string) $this->mine], $this->listedIds($this->beta, $this->edie));
    }
}
