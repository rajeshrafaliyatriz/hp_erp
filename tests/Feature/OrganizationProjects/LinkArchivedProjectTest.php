<?php

namespace Tests\Feature\OrganizationProjects;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An archived project cannot be connected to an Organization. "Archived" is how the project module says it (archived_at is set AND the status is ARCHIVED, which is what its own archive action
 * writes), and either one alone counts: a row made by an import or an older release may have only one of them. Nothing is written.
 *
 * Disconnecting is the other way round: a project that was connected and was archived afterwards must still be possible to take off the Organization (the tab would otherwise keep it forever).
 */
class LinkArchivedProjectTest extends TestCase
{
    use OrganizationProjectsWorld;

    private int $acme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    /** @return array<string, array{0: array<string,mixed>}> */
    public static function archivedShapes(): array
    {
        return [
            'the way the archive action writes it' => [['status' => 'ARCHIVED', 'archived_at' => '2026-12-01 10:00:00', 'archived_by' => 1]],
            'archived_at only' => [['archived_at' => '2026-12-01 10:00:00']],
            'status only' => [['status' => 'ARCHIVED']],
        ];
    }

    #[DataProvider('archivedShapes')]
    public function test_an_archived_project_is_refused_and_nothing_is_written(array $shape): void
    {
        $project = $this->project(['name' => 'Old plan', 'code' => 'PRJ-OLD-9'] + $shape);
        $before = $this->projectRow($project);
        $neighbours = $this->neighbours();

        $this->linkProject($this->acme, $project, $this->edie)
            ->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'An archived project cannot be linked.']);

        $this->assertSame($before, $this->projectRow($project));
        $this->assertSame($neighbours, $this->neighbours());
    }

    public function test_a_project_archived_after_it_was_connected_can_still_be_disconnected(): void
    {
        $project = $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-ROLL-1']);
        $this->linkProject($this->acme, $project, $this->edie)->assertOk();
        DB::table('task_management_projects')->where('id', $project)->update(['status' => 'ARCHIVED', 'archived_at' => now()]);

        $this->assertSame([(string) $project], $this->listedIds($this->acme, $this->edie), 'the tab still lists it: the list never hid archived projects');
        $this->unlinkProject($this->acme, $project, $this->edie)->assertOk();

        $this->assertNull($this->heldBy($project));
    }
}
