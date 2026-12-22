<?php

namespace Tests\Feature\OrganizationProjects;

use Tests\TestCase;

/**
 * Who may do what, decided by the rights of the Organizations screen and nothing else (the routes are gated like every other write of the Organization):
 *   - the EDIT right connects and disconnects;
 *   - the VIEW right alone reads the picker and the tab, and gets 403 on connect and disconnect, with nothing written;
 *   - no right at all gets 403 everywhere, and no token gets 401;
 *   - holding a high role of the Task Management module (the privileged tier) is not an Organizations right: it does not connect anything.
 */
class ProjectLinkRightsTest extends TestCase
{
    use OrganizationProjectsWorld;

    private int $acme;

    private int $free;

    private int $linked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
        $this->free = $this->project(['name' => 'Free plan', 'code' => 'PRJ-FREE-1']);
        $this->linked = $this->project(['name' => 'Linked plan', 'code' => 'PRJ-LINK-1', 'crm_organization_id' => $this->acme]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    public function test_a_person_with_only_the_view_right_gets_403_on_connect_and_disconnect_and_nothing_is_written(): void
    {
        $before = [$this->projectRow($this->free), $this->projectRow($this->linked)];

        foreach ([$this->rita, $this->admin, $this->hana] as $viewer) {
            $this->linkProject($this->acme, $this->free, $viewer)->assertStatus(403);
            $this->unlinkProject($this->acme, $this->linked, $viewer)->assertStatus(403);
        }

        $this->assertSame($before, [$this->projectRow($this->free), $this->projectRow($this->linked)]);
    }

    public function test_the_view_right_alone_reads_the_picker_and_the_tab(): void
    {
        $options = $this->projectOptions($this->acme, $this->rita)->assertOk();
        $this->assertEqualsCanonicalizing([(string) $this->free, (string) $this->linked], collect($options->json('data'))->pluck('id')->all());

        $this->assertSame([(string) $this->linked], $this->listedIds($this->acme, $this->rita));
    }

    public function test_a_person_with_no_right_on_the_screen_gets_403_everywhere(): void
    {
        $this->projectOptions($this->acme, $this->nia)->assertStatus(403);
        $this->projectsOfOrganization($this->acme, $this->nia)->assertStatus(403);
        $this->linkProject($this->acme, $this->free, $this->nia)->assertStatus(403);
        $this->unlinkProject($this->acme, $this->linked, $this->nia)->assertStatus(403);

        $this->assertNull($this->heldBy($this->free));
        $this->assertSame($this->acme, $this->heldBy($this->linked));
    }

    public function test_without_a_token_it_is_401(): void
    {
        $this->postJson("/api/crm/organizations/{$this->acme}/projects", ['project_id' => $this->free])->assertStatus(401);
        $this->deleteJson("/api/crm/organizations/{$this->acme}/projects/{$this->linked}")->assertStatus(401);
        $this->getJson("/api/crm/organizations/{$this->acme}/projects/options")->assertStatus(401);

        $this->assertNull($this->heldBy($this->free));
    }

    public function test_the_edit_right_connects_and_disconnects(): void
    {
        $this->linkProject($this->acme, $this->free, $this->edie)->assertOk();
        $this->assertSame($this->acme, $this->heldBy($this->free));

        $this->unlinkProject($this->acme, $this->linked, $this->edie)->assertOk();
        $this->assertNull($this->heldBy($this->linked));
    }

    public function test_the_edit_right_is_the_organizations_not_the_projects(): void
    {
        // Edie is not on the project, does not manage it and holds no Task Management right: connecting it to an Organization is an edit of the ORGANIZATION, which she may do.
        $this->assertNotContains($this->edie, [(int) $this->projectRow($this->free)['manager_id'], (int) $this->projectRow($this->free)['sponsor_id'], (int) $this->projectRow($this->free)['created_by']]);

        $this->linkProject($this->acme, $this->free, $this->edie)->assertOk();
    }
}
