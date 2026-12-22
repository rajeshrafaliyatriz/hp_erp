<?php

namespace Tests\Feature\OrganizationProjects;

use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;

/**
 * The world of the "connect a project to an Organization" tests. Not a test itself.
 *
 * It is the world of the Project Management tests (SpliceWorld: the project tables, the CRM organisations table, the menu and rights tables, real Sanctum tokens, the real routes) with four
 * more people, because the routes under test hang on the RIGHTS of the Organizations screen and the base world gives every profile the VIEW right only:
 *
 *   edie     view + edit on Organizations (tenant 1): the person who may connect and disconnect
 *   nia      no right on the Organizations screen at all (tenant 1)
 *   erin     view + edit on Organizations of the OTHER tenant (tenant 2): the person who must never reach tenant 1
 *   rita     (base world) view only: may read the picker, may not change anything
 *
 * Today is 16 Dec 2026 09:00 (the base world freezes the clock); a test that needs "later" moves it with Carbon::setTestNow.
 */
trait OrganizationProjectsWorld
{
    use SpliceWorld;

    protected const ORGANIZATIONS_LINK = '/module/crm/marketing/organizations';

    protected int $P_ORG_EDITOR = 97201;

    protected int $P_NO_ORG_RIGHT = 97202;

    protected int $P_OTHER_ORG_EDITOR = 97203;

    protected int $edie;

    protected int $nia;

    protected int $erin;

    protected function buildOrganizationProjectsWorld(): void
    {
        $this->buildSpliceWorld();

        DB::table('tbluserprofilemaster')->insert([
            ['id' => $this->P_ORG_EDITOR, 'name' => 'Organization editor', 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->T],
            ['id' => $this->P_NO_ORG_RIGHT, 'name' => 'No organization right', 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->T],
            ['id' => $this->P_OTHER_ORG_EDITOR, 'name' => 'Organization editor', 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->OTHER_T],
        ]);
        $this->grantMenu($this->P_ORG_EDITOR, self::ORGANIZATIONS_LINK, ['view', 'edit']);
        $this->grantMenu($this->P_OTHER_ORG_EDITOR, self::ORGANIZATIONS_LINK, ['view', 'edit']);

        $this->edie = $this->person('Edie', 'Editor', $this->P_ORG_EDITOR, $this->T);
        $this->nia = $this->person('Nia', 'Nobody', $this->P_NO_ORG_RIGHT, $this->T);
        $this->erin = $this->person('Erin', 'Elsewhere', $this->P_OTHER_ORG_EDITOR, $this->OTHER_T);
    }

    // ── requests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    protected function linkProject(int $organizationId, mixed $projectId, int $as)
    {
        return $this->api('POST', "crm/organizations/{$organizationId}/projects", $as, ['project_id' => $projectId]);
    }

    protected function unlinkProject(int $organizationId, int $projectId, int $as)
    {
        return $this->api('DELETE', "crm/organizations/{$organizationId}/projects/{$projectId}", $as);
    }

    protected function projectOptions(int $organizationId, int $as, array $query = [])
    {
        return $this->api('GET', "crm/organizations/{$organizationId}/projects/options", $as, $query);
    }

    protected function projectsOfOrganization(int $organizationId, int $as)
    {
        return $this->api('GET', "crm/organizations/{$organizationId}/projects", $as);
    }

    // ── what is stored ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> the whole project row */
    protected function projectRow(int $projectId): array
    {
        return (array) DB::table('task_management_projects')->where('id', $projectId)->first();
    }

    protected function heldBy(int $projectId): ?int
    {
        $value = DB::table('task_management_projects')->where('id', $projectId)->value('crm_organization_id');

        return $value === null ? null : (int) $value;
    }

    /** A fingerprint of every table a project row could drag along (tasks, filing, team, workstreams, milestones, the organisations): a link must leave all of them as they were. */
    protected function neighbours(): string
    {
        $out = [];
        foreach (['task', 'task_management_project_tasks', 'task_management_project_members', 'task_management_workstreams', 'task_management_milestones', 'crm_organizations', 'crm_opportunities'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return md5(json_encode($out));
    }

    /** @return list<string> the ids of the rows of the Projects tab of an organisation, as the existing list answers them */
    protected function listedIds(int $organizationId, int $as): array
    {
        return collect($this->projectsOfOrganization($organizationId, $as)->assertOk()->json('data'))->pluck('id')->all();
    }
}
