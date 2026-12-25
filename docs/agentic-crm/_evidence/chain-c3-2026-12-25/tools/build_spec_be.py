import json
import sys

ROOT = 'C:/Users/MILAN/Downloads/hp_erp'
ORG = 'app/Http/Controllers/Api/Crm/CrmOrganizationController.php'
OPP = 'app/Http/Controllers/Api/Crm/CrmOpportunityController.php'
ROUTES = 'routes/api.php'
AUDIT_ROUTES = 'app/Domain/Audit/Routes/Crm.php'
AUDIT_CAT = 'app/Domain/Audit/Catalogue/Crm.php'

T_ORG_GUARD = 'tests/Feature/OrganizationProjects/UnlinkDeliveryProjectTest.php'
T_ORG_OLD = 'tests/Feature/OrganizationProjects/UnlinkProjectTest.php'
T_LINK = 'tests/Feature/OpportunityProjects/LinkOpportunityProjectTest.php'
T_UNLINK = 'tests/Feature/OpportunityProjects/UnlinkOpportunityProjectTest.php'
T_OPTIONS = 'tests/Feature/OpportunityProjects/OpportunityProjectOptionsTest.php'
T_AUDIT = 'tests/Feature/OpportunityProjects/OpportunityProjectAuditTest.php'

M = []


def add(label, target, replace, test, restore='copy'):
    M.append({'label': label, 'target': target, 'replace': replace, 'test': test, 'restore': restore})


# ── organization controller: the delivery guard on unlink ─────────────────────────────────────────────────────────────────────────────
add('be-org-delivery-guard-removed', ORG, [(r"""        if ($this->isDeliveryProject($tenant, (int) $project->id)) {
            return response()->json(['status' => 0, 'message' => 'This project delivers a product the customer bought, so it stays linked. Remove the product to unlink it.'], 422);
        }
""", '')], T_ORG_GUARD)
add('be-org-delivery-tenant-filter-removed', ORG, [(r"""DB::table('crm_customer_products')->where('sub_institute_id', $tenantId)->where('project_id', $projectId)""", r"""DB::table('crm_customer_products')->where('project_id', $projectId)""")], T_ORG_GUARD)
add('be-org-delivery-deleted-filter-removed', ORG, [(r"""->where('project_id', $projectId)->whereNull('deleted_at')->exists();""", r"""->where('project_id', $projectId)->exists();""")], T_ORG_GUARD)
add('be-org-delivery-table-guard-removed', ORG, [(r"""return \Illuminate\Support\Facades\Schema::hasTable('crm_customer_products')
            && DB::table('crm_customer_products')""", r"""return DB::table('crm_customer_products')""")], T_ORG_OLD)

# ── opportunity controller: unlink ─────────────────────────────────────────────────────────────────────────────────────────────────────
add('be-opp-unlink-delivery-guard-removed', OPP, [(r"""        if ($this->isDeliveryProject($tenant, (int) $project->id)) {
            return response()->json(['status' => 0, 'message' => 'This project delivers a product the customer bought, so it stays linked. Remove the product to unlink it.'], 422);
        }
""", '')], T_UNLINK)
add('be-opp-delivery-tenant-filter-removed', OPP, [(r"""DB::table('crm_customer_products')->where('sub_institute_id', $tenantId)->where('project_id', $projectId)""", r"""DB::table('crm_customer_products')->where('project_id', $projectId)""")], T_UNLINK)
add('be-opp-delivery-deleted-filter-removed', OPP, [(r"""->where('project_id', $projectId)->whereNull('deleted_at')->exists();""", r"""->where('project_id', $projectId)->exists();""")], T_UNLINK)
add('be-opp-delivery-table-guard-removed', OPP, [(r"""return Schema::hasTable('crm_customer_products')
            && DB::table('crm_customer_products')""", r"""return DB::table('crm_customer_products')""")], T_UNLINK)
add('be-opp-unlink-not-linked-check-removed', OPP, [
    (r"""if (! $project || $project->crm_opportunity_id === null || (int) $project->crm_opportunity_id !== $id) {""", r"""if (! $project) {"""),
    (r"""->where('sub_institute_id', $tenant)->where('crm_opportunity_id', $id)
            ->update(['crm_opportunity_id' => null,""", r"""->where('sub_institute_id', $tenant)
            ->update(['crm_opportunity_id' => null,"""),
], T_UNLINK)
add('be-opp-unlink-writes-the-organization-too', OPP, [(r"""->update(['crm_opportunity_id' => null, 'updated_by' => $identity['user_id'], 'updated_at' => now()]);""", r"""->update(['crm_opportunity_id' => null, 'crm_organization_id' => null, 'updated_by' => $identity['user_id'], 'updated_at' => now()]);""")], T_UNLINK)
add('be-opp-audit-fact-unlink-removed', OPP, [(r"""        $this->handToAuditFloor($request, $project);
        $changed = DB::table('task_management_projects')->where('id', $project->id)->where('sub_institute_id', $tenant)->where('crm_opportunity_id', $id)""", r"""        $changed = DB::table('task_management_projects')->where('id', $project->id)->where('sub_institute_id', $tenant)->where('crm_opportunity_id', $id)""")], T_AUDIT)

# ── opportunity controller: link ───────────────────────────────────────────────────────────────────────────────────────────────────────
add('be-opp-link-delivery-guard-removed', OPP, [(r"""        if ($this->isDeliveryProject($tenant, (int) $project->id)) {
            return response()->json(['status' => 0, 'message' => 'This project delivers a product the customer bought. It stays with that product and cannot be linked to a deal.'], 422);
        }
""", '')], T_LINK)
add('be-opp-link-organization-mismatch-removed', OPP, [(r"""        if ($belongsTo !== null && (int) $belongsTo->id !== $dealOrganization) {
            $name = trim((string) $belongsTo->name);

            return response()->json(['status' => 0, 'message' => 'This project belongs to ' . ($name !== '' ? $name : 'another organization') . ', not to the organization of this opportunity.'], 422);
        }
""", '')], T_LINK)
add('be-opp-link-held-by-another-removed', OPP, [(r"""        if ($held !== null && ($holder = $this->ownRow($tenant, $held)) !== null) {
            return $this->alreadyLinkedAnswer($holder->name);
        }
""", '')], T_LINK)
add('be-opp-link-replay-removed', OPP, [(r"""        if ($held === $id) {
            return response()->json(['status' => 1, 'message' => 'Project linked.', 'data' => $this->projectLinkRow($project), 'replayed' => true]);
        }
""", '')], T_LINK)
add('be-opp-link-replayed-flag-removed', OPP, [(r"""'data' => $this->projectLinkRow($project), 'replayed' => true]);""", r"""'data' => $this->projectLinkRow($project)]);""")], T_AUDIT)
add('be-opp-link-update-guard-on-the-holder-removed', OPP, [(r"""            ->where(fn ($q) => $held === null ? $q->whereNull('crm_opportunity_id') : $q->where('crm_opportunity_id', $held))
""", '')], T_LINK)
add('be-opp-link-update-guard-on-the-organization-removed', OPP, [(r"""            ->where(fn ($q) => $project->crm_organization_id === null ? $q->whereNull('crm_organization_id') : $q->where('crm_organization_id', $project->crm_organization_id))
""", '')], T_LINK)
add('be-opp-link-archived-check-removed', OPP, [(r"""        if ($project->archived_at !== null || strtoupper((string) $project->status) === 'ARCHIVED') {
            return response()->json(['status' => 0, 'message' => 'An archived project cannot be linked.'], 422);
        }
""", '')], T_LINK)
add('be-opp-project-lookup-unscoped', OPP, [(r"""return DB::table('task_management_projects')->where('id', $projectId)->where('sub_institute_id', $tenantId)
            ->first(['id', 'code', 'name', 'status', 'priority', 'crm_organization_id', 'crm_opportunity_id', 'archived_at']);""", r"""return DB::table('task_management_projects')->where('id', $projectId)
            ->first(['id', 'code', 'name', 'status', 'priority', 'crm_organization_id', 'crm_opportunity_id', 'archived_at']);""")], T_LINK)
add('be-opp-link-writes-the-organization-too', OPP, [(r"""->update(['crm_opportunity_id' => $id, 'updated_by' => $identity['user_id'], 'updated_at' => now()]);""", r"""->update(['crm_opportunity_id' => $id, 'crm_organization_id' => $deal->organization_id, 'updated_by' => $identity['user_id'], 'updated_at' => now()]);""")], T_LINK)
add('be-opp-audit-fact-link-removed', OPP, [(r"""        $this->handToAuditFloor($request, $project);
        $held = $project->crm_opportunity_id === null ? null : (int) $project->crm_opportunity_id;""", r"""        $held = $project->crm_opportunity_id === null ? null : (int) $project->crm_opportunity_id;""")], T_AUDIT)

# ── opportunity controller: the picker ─────────────────────────────────────────────────────────────────────────────────────────────────
add('be-opp-options-other-organization-always-null', OPP, [(r"""'other_organization' => $row->org_id === null || (int) $row->org_id === $dealOrganization ? null : ['id' => (string) $row->org_id, 'name' => $row->org_name],""", r"""'other_organization' => null,""")], T_OPTIONS)
add('be-opp-options-organization-join-unscoped', OPP, [(r"""->on('org.id', '=', 'p.crm_organization_id')->where('org.sub_institute_id', $tenant)->whereNull('org.deleted_at'))""", r"""->on('org.id', '=', 'p.crm_organization_id')->whereNull('org.deleted_at'))""")], T_OPTIONS)
add('be-opp-options-holder-join-unscoped', OPP, [(r"""->on('holder.id', '=', 'p.crm_opportunity_id')->where('holder.sub_institute_id', $tenant)->whereNull('holder.deleted_at'))""", r"""->on('holder.id', '=', 'p.crm_opportunity_id')->whereNull('holder.deleted_at'))""")], T_OPTIONS)
add('be-opp-options-order-ignores-the-organization-rule', OPP, [(r""""CASE WHEN holder.id IS NULL AND NOT ({$elsewhere}) THEN 0 ELSE 1 END", $dealOrganization === null ? [] : [$dealOrganization])""", r""""CASE WHEN holder.id IS NULL THEN 0 ELSE 1 END")""")], T_OPTIONS)
add('be-opp-options-archived-date-filter-removed', OPP, [(r"""            ->whereNull('p.archived_at')
            ->where(fn ($q) => $q->whereNull('p.status')->orWhere('p.status', '!=', 'ARCHIVED'));

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('p.name', 'like', "%{$search}%")->orWhere('p.code', 'like', "%{$search}%"));
        }

        // A project belongs elsewhere""", r"""            ->where(fn ($q) => $q->whereNull('p.status')->orWhere('p.status', '!=', 'ARCHIVED'));

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('p.name', 'like', "%{$search}%")->orWhere('p.code', 'like', "%{$search}%"));
        }

        // A project belongs elsewhere""")], T_OPTIONS)
add('be-opp-options-archived-status-filter-removed', OPP, [(r"""            ->whereNull('p.archived_at')
            ->where(fn ($q) => $q->whereNull('p.status')->orWhere('p.status', '!=', 'ARCHIVED'));

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('p.name', 'like', "%{$search}%")->orWhere('p.code', 'like', "%{$search}%"));
        }

        // A project belongs elsewhere""", r"""            ->whereNull('p.archived_at');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('p.name', 'like', "%{$search}%")->orWhere('p.code', 'like', "%{$search}%"));
        }

        // A project belongs elsewhere""")], T_OPTIONS)
add('be-opp-options-tenant-filter-removed', OPP, [(r"""            ->where('p.sub_institute_id', $tenant)
            ->whereNull('p.archived_at')
            ->where(fn ($q) => $q->whereNull('p.status')->orWhere('p.status', '!=', 'ARCHIVED'));

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('p.name', 'like', "%{$search}%")->orWhere('p.code', 'like', "%{$search}%"));
        }

        // A project belongs elsewhere""", r"""            ->whereNull('p.archived_at')
            ->where(fn ($q) => $q->whereNull('p.status')->orWhere('p.status', '!=', 'ARCHIVED'));

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('p.name', 'like', "%{$search}%")->orWhere('p.code', 'like', "%{$search}%"));
        }

        // A project belongs elsewhere""")], T_OPTIONS)
add('be-opp-options-limit-removed', OPP, [(r"""->orderBy('p.name')->orderBy('p.id')->limit(50)
            ->get(['p.id', 'p.code', 'p.name', 'p.status', 'p.priority', 'holder.id as holder_id'""", r"""->orderBy('p.name')->orderBy('p.id')
            ->get(['p.id', 'p.code', 'p.name', 'p.status', 'p.priority', 'holder.id as holder_id'""")], T_OPTIONS)

# ── audit declarations and catalogue (own files) ─────────────────────────────────────────────────────────────────────────────────────────
add('be-audit-declaration-link-removed', AUDIT_ROUTES, [(r"""    'POST api/crm/opportunities/{id}/projects' => $opp + ['type' => 'crm.opportunity.project_linked'],
""", '')], T_AUDIT)
add('be-audit-declaration-unlink-removed', AUDIT_ROUTES, [(r"""    'DELETE api/crm/opportunities/{id}/projects/{projectId}' => $opp + ['type' => 'crm.opportunity.project_unlinked'],
""", '')], T_AUDIT)
add('be-audit-catalogue-link-removed', AUDIT_CAT, [(r"""    'crm.opportunity.project_linked' => $opp + ['label' => 'Project connected to an opportunity', 'changes' => false, 'summary' => '{actor} connected the project {with:project|(a project)} to the opportunity {subject}'],
""", '')], T_AUDIT)

# ── routes (shared file: restored by undoing only the replaced text) ───────────────────────────────────────────────────────────────────
add('be-route-link-needs-only-view', ROUTES, [(r"""Route::post('opportunities/{id}/projects', [$crmOpportunity, 'linkProject'])->whereNumber('id')->middleware("platformright:{$oppLink},edit");""", r"""Route::post('opportunities/{id}/projects', [$crmOpportunity, 'linkProject'])->whereNumber('id')->middleware("platformright:{$oppLink},view");""")], T_LINK, 'inverse')
add('be-route-unlink-needs-only-view', ROUTES, [(r"""Route::delete('opportunities/{id}/projects/{projectId}', [$crmOpportunity, 'unlinkProject'])->whereNumber(['id', 'projectId'])->middleware("platformright:{$oppLink},edit");""", r"""Route::delete('opportunities/{id}/projects/{projectId}', [$crmOpportunity, 'unlinkProject'])->whereNumber(['id', 'projectId'])->middleware("platformright:{$oppLink},view");""")], T_UNLINK, 'inverse')
add('be-route-options-needs-edit', ROUTES, [(r"""Route::get('opportunities/{id}/projects/options', [$crmOpportunity, 'projectOptions'])->whereNumber('id')->middleware("platformright:{$oppLink},view");""", r"""Route::get('opportunities/{id}/projects/options', [$crmOpportunity, 'projectOptions'])->whereNumber('id')->middleware("platformright:{$oppLink},edit");""")], T_OPTIONS, 'inverse')

only = sys.argv[2:] if len(sys.argv) > 2 else []
if only:
    M = [m for m in M if any(o in m['label'] for o in only)]
json.dump({'runner': 'phpunit', 'root': ROOT, 'mutations': M}, open(sys.argv[1], 'w', encoding='utf-8'), indent=1)
print(len(M), 'mutations written to', sys.argv[1])
