<?php

namespace Tests\Feature\OrganizationProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A project belongs to ONE Organization. Connecting it to a second one is refused with a plain sentence that names the first, and NOTHING is written (the project, its holder, the neighbours).
 * Moving it is two steps on purpose: disconnect it there, connect it here.
 *
 * One more case, decided and pinned here: a holder that no longer exists (the Organization was deleted, so it is in the recycle bin) holds nothing. Naming it would send people to a record
 * they cannot open, so such a project is free to take.
 */
class LinkConflictTest extends TestCase
{
    use OrganizationProjectsWorld;

    private int $acme;

    private int $beta;

    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
        $this->beta = $this->org(null, 'Beta College');
        $this->project = $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-ROLL-1', 'crm_organization_id' => $this->beta]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    public function test_a_project_held_by_another_organization_is_refused_by_name_and_nothing_is_written(): void
    {
        $before = $this->projectRow($this->project);
        $neighbours = $this->neighbours();

        $this->linkProject($this->acme, $this->project, $this->edie)
            ->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'This project is already linked to Beta College. Unlink it there first.']);

        $this->assertSame($before, $this->projectRow($this->project), 'the project row, its updated_at and updated_by included');
        $this->assertSame($neighbours, $this->neighbours());
        $this->assertSame([], $this->listedIds($this->acme, $this->edie));
        $this->assertSame([(string) $this->project], $this->listedIds($this->beta, $this->edie), 'still on the first organization\'s tab');
    }

    public function test_moving_it_is_disconnect_there_then_connect_here(): void
    {
        $this->unlinkProject($this->beta, $this->project, $this->edie)->assertOk();
        $this->linkProject($this->acme, $this->project, $this->edie)->assertOk();

        $this->assertSame($this->acme, $this->heldBy($this->project));
        $this->assertSame([], $this->listedIds($this->beta, $this->edie));
    }

    public function test_a_holder_in_the_recycle_bin_holds_nothing_so_the_project_can_be_taken(): void
    {
        DB::table('crm_organizations')->where('id', $this->beta)->update(['deleted_at' => now()]);

        $this->linkProject($this->acme, $this->project, $this->edie)->assertOk();

        $this->assertSame($this->acme, $this->heldBy($this->project));
    }

    public function test_a_holder_that_is_gone_altogether_holds_nothing_either(): void
    {
        DB::table('crm_organizations')->where('id', $this->beta)->delete();

        $this->linkProject($this->acme, $this->project, $this->edie)->assertOk();

        $this->assertSame($this->acme, $this->heldBy($this->project));
    }

    public function test_a_holder_of_another_organisation_is_not_named_to_this_one(): void
    {
        // Corrupt data that no screen can make: the project points at an organisation of the OTHER tenant. Its name must never be told, and it does not hold the project.
        $foreign = $this->org($this->OTHER_T, 'Foreign Secret Ltd');
        DB::table('task_management_projects')->where('id', $this->project)->update(['crm_organization_id' => $foreign]);

        $response = $this->linkProject($this->acme, $this->project, $this->edie);

        $response->assertOk();
        $this->assertStringNotContainsString('Foreign Secret', $response->getContent());
        $this->assertSame($this->acme, $this->heldBy($this->project));
    }
}
