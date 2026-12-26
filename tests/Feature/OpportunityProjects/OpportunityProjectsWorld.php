<?php

namespace Tests\Feature\OpportunityProjects;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\OrganizationProjects\OrganizationProjectsWorld;

/**
 * The world of the "connect a project to an Opportunity" tests. Not a test itself.
 *
 * It is the world of the Organization project tests (OrganizationProjectsWorld: the Project Management world, the CRM organisations, the customer products table) with what the Opportunity
 * routes read and the base world lacks: the deal's Organization column, and three more people, because the routes under test hang on the RIGHTS of the Opportunities screen and the base world
 * gives every profile the VIEW right only:
 *
 *   olly     view + edit on Opportunities (tenant 1): the person who may connect and disconnect
 *   nell     no right on the Opportunities screen at all (tenant 1)
 *   otto     view + edit on Opportunities of the OTHER tenant (tenant 2): the person who must never reach tenant 1
 *   rita     (base world) view only: may read the picker and the tab, may not change anything
 *
 * Today is 16 Dec 2026 09:00 (the base world freezes the clock); a test that needs "later" moves it with Carbon::setTestNow. Tear down with tearDownOrganizationProjectsWorld().
 */
trait OpportunityProjectsWorld
{
    use OrganizationProjectsWorld;

    protected const OPPORTUNITIES_LINK = '/module/crm/sales/opportunities';

    protected int $P_OPP_EDITOR = 97301;

    protected int $P_NO_OPP_RIGHT = 97302;

    protected int $P_OTHER_OPP_EDITOR = 97303;

    protected int $olly;

    protected int $nell;

    protected int $otto;

    private int $nextOpportunity = 1;

    protected function buildOpportunityProjectsWorld(): void
    {
        $this->buildOrganizationProjectsWorld();

        // The base world's opportunity has a name and an organisation (tenant); the link rules read the deal's Organization too.
        Schema::table('crm_opportunities', function (Blueprint $t) {
            $t->unsignedBigInteger('organization_id')->nullable();
        });
        $this->createCustomerProductsTable();

        DB::table('tbluserprofilemaster')->insert([
            ['id' => $this->P_OPP_EDITOR, 'name' => 'Opportunity editor', 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->T],
            ['id' => $this->P_NO_OPP_RIGHT, 'name' => 'No opportunity right', 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->T],
            ['id' => $this->P_OTHER_OPP_EDITOR, 'name' => 'Opportunity editor', 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->OTHER_T],
        ]);
        $this->grantMenu($this->P_OPP_EDITOR, self::OPPORTUNITIES_LINK, ['view', 'edit']);
        $this->grantMenu($this->P_OTHER_OPP_EDITOR, self::OPPORTUNITIES_LINK, ['view', 'edit']);

        $this->olly = $this->person('Olly', 'Opportunity', $this->P_OPP_EDITOR, $this->T);
        $this->nell = $this->person('Nell', 'Nobody', $this->P_NO_OPP_RIGHT, $this->T);
        $this->otto = $this->person('Otto', 'Elsewhere', $this->P_OTHER_OPP_EDITOR, $this->OTHER_T);
    }

    // ── rows ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** One deal of the tenant (or of `$tenant`), on `$organizationId` (none by default). */
    protected function opportunity(?int $organizationId = null, ?string $name = null, ?int $tenant = null): int
    {
        $n = $this->nextOpportunity++;

        return (int) DB::table('crm_opportunities')->insertGetId([
            'name' => $name ?? "Deal {$n}", 'sub_institute_id' => $tenant ?? $this->T, 'organization_id' => $organizationId,
        ]);
    }

    // ── requests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    protected function linkOpportunityProject(int $opportunityId, mixed $projectId, int $as)
    {
        return $this->api('POST', "crm/opportunities/{$opportunityId}/projects", $as, ['project_id' => $projectId]);
    }

    protected function unlinkOpportunityProject(int $opportunityId, int $projectId, int $as)
    {
        return $this->api('DELETE', "crm/opportunities/{$opportunityId}/projects/{$projectId}", $as);
    }

    protected function opportunityProjectOptions(int $opportunityId, int $as, array $query = [])
    {
        return $this->api('GET', "crm/opportunities/{$opportunityId}/projects/options", $as, $query);
    }

    protected function projectsOfOpportunity(int $opportunityId, int $as)
    {
        return $this->api('GET', "crm/opportunities/{$opportunityId}/projects", $as);
    }

    // ── what is stored ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    protected function heldByOpportunity(int $projectId): ?int
    {
        $value = DB::table('task_management_projects')->where('id', $projectId)->value('crm_opportunity_id');

        return $value === null ? null : (int) $value;
    }

    /** @return list<string> the ids of the rows of the Projects section of a deal, as the existing list answers them */
    protected function listedIdsOfOpportunity(int $opportunityId, int $as): array
    {
        return collect($this->projectsOfOpportunity($opportunityId, $as)->assertOk()->json('data'))->pluck('id')->all();
    }
}
