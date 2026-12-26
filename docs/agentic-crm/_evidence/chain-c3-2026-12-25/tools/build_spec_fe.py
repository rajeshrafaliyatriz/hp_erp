import json
import sys

ROOT = 'D:/dev/chain-merge/g2gv0'

TABS = 'lib/org-accounts/detail-tabs.ts'
ORGPAGE = 'components/domain/crm/organization-detail-page.tsx'
PRODUCTS = 'components/domain/customer-products/organization-products-tab.tsx'
TAB = 'components/domain/crm/crm-projects-tab.tsx'
PICKER = 'components/domain/crm/crm-project-link-picker.tsx'
OPPPAGE = 'components/domain/crm/opportunity-detail-page.tsx'
SERVICE = 'services/crm/index.ts'

T_TABS = 'lib/org-accounts/detail-tabs.test.ts'
T_ORG = 'lib/crm/org-projects-link.test.tsx'
T_OPP_TAB = 'lib/opportunities/opportunity-projects-tab.test.tsx'
T_OPP_LINK = 'lib/opportunities/opportunity-projects-link.test.tsx'

M = []


def add(label, target, replace, test, restore='copy'):
    M.append({'label': label, 'target': target, 'replace': replace, 'test': test, 'restore': restore})


# ── detail-tabs.ts (a shared file: restored by undoing only the replaced text) ───────────────────────────────────────────────────────────
add('fe-tabs-alias-removed', TABS, [(r"""const asked = wanted === 'projects' ? 'products' : wanted""", r"""const asked = wanted ?? null""")], T_TABS, 'inverse')
add('fe-tabs-alias-too-wide', TABS, [(r"""const asked = wanted === 'projects' ? 'products' : wanted""", r"""const asked = wanted?.startsWith('projects') ? 'products' : wanted""")], T_TABS, 'inverse')
add('fe-tabs-label-is-products-only', TABS, [(r"""{ id: 'products', label: 'Products & Projects' },""", r"""{ id: 'products', label: 'Products' },""")], T_TABS, 'inverse')
add('fe-tabs-separate-projects-tab-back', TABS, [(r"""  { id: 'history', label: 'History' },
]""", r"""  { id: 'history', label: 'History' },
  { id: 'projects', label: 'Projects' },
]""")], T_TABS, 'inverse')

# ── organization page ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
add('fe-org-delivery-filter-removed', ORGPAGE, [(r"""return linkedProjects.filter((project) => !delivery.has(String(project.id)))""", r"""return linkedProjects""")], T_ORG)
add('fe-org-delivery-compare-not-as-text', ORGPAGE, [(r"""!delivery.has(String(project.id))""", r"""!delivery.has(project.id as unknown as string)""")], T_ORG)
add('fe-org-no-flash-gate-removed', ORGPAGE, [(r"""projects={products === undefined ? [] : otherProjects}""", r"""projects={otherProjects}""")], T_ORG)
add('fe-org-loading-gate-removed', ORGPAGE, [(r"""loading={linkedProjectsLoading || products === undefined}""", r"""loading={linkedProjectsLoading}""")], T_ORG)
add('fe-org-products-callback-not-wired', ORGPAGE, [(r"""canEdit={organizationRights.edit} onProducts={setProducts} />""", r"""canEdit={organizationRights.edit} />""")], T_ORG)
add('fe-org-section-editable-by-everyone', ORGPAGE, [(r"""canEdit={organizationRights.edit}
              owner={{ kind: 'organization', id: organization.id }}""", r"""canEdit={true}
              owner={{ kind: 'organization', id: organization.id }}""")], T_ORG)
add('fe-org-section-owner-is-a-deal', ORGPAGE, [(r"""owner={{ kind: 'organization', id: organization.id }}""", r"""owner={{ kind: 'opportunity', id: organization.id }}""")], T_ORG)

# ── the products tab reports what it read ───────────────────────────────────────────────────────────────────────────────────────────────
add('fe-products-ready-reports-nothing-known', PRODUCTS, [(r"""if (state.phase === 'ready') onProducts?.(state.rows)""", r"""if (state.phase === 'ready') onProducts?.(null)""")], T_ORG)
add('fe-products-unavailable-never-reported', PRODUCTS, [(r"""else if (state.phase !== 'loading') onProducts?.(null)""", r"""else if (state.phase !== 'loading') { void 0 }""")], T_ORG)
add('fe-products-loading-reported-as-unavailable', PRODUCTS, [(r"""else if (state.phase !== 'loading') onProducts?.(null)""", r"""else onProducts?.(null)""")], T_ORG)

# ── the shared projects section ─────────────────────────────────────────────────────────────────────────────────────────────────────────
add('fe-tab-delivery-row-keeps-unlink', TAB, [(r"""{editable && !delivers(project) && (""", r"""{editable && (""")], T_OPP_LINK)
add('fe-tab-delivery-label-removed', TAB, [(r"""{delivers(project) ? ' · Delivery project' : ''}""", r"""{''}""")], T_OPP_LINK)
add('fe-tab-delivery-compare-not-as-text', TAB, [(r"""deliveryProjectIds?.has(String(project.id)) === true""", r"""deliveryProjectIds?.has(project.id as unknown as string) === true""")], T_OPP_LINK)
add('fe-tab-empty-state-words-of-an-organization-for-a-deal', TAB, [(r"""owner?.kind === 'opportunity' ? 'Link a Task Management project to this opportunity.' : """, '')], T_OPP_TAB)
add('fe-tab-unlink-goes-to-the-organization', TAB, [(r"""await projectCalls(kind).unlink(getLaravelContext(), id, project.id)""", r"""await projectCalls('organization').unlink(getLaravelContext(), id, project.id)""")], T_OPP_LINK)

# ── the picker ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
add('fe-picker-elsewhere-state-removed', PICKER, [(r"""  if (option.other_organization) return { kind: 'elsewhere', organization: option.other_organization.name }
""", '')], T_OPP_LINK)
add('fe-picker-belongs-to-words-removed', PICKER, [(r"""{state.kind === 'elsewhere' && ` · Belongs to ${state.organization}`}""", r"""{state.kind === 'elsewhere' && ' · Elsewhere'}""")], T_OPP_LINK)
add('fe-picker-deal-options-from-the-organization', PICKER, [(r"""  : { options: crmService.getOpportunityProjectOptions, link: crmService.linkOpportunityProject, unlink: crmService.unlinkOpportunityProject })""", r"""  : { options: crmService.getOrganizationProjectOptions, link: crmService.linkOpportunityProject, unlink: crmService.unlinkOpportunityProject })""")], T_OPP_LINK)
add('fe-picker-deal-link-goes-to-the-organization', PICKER, [(r"""  : { options: crmService.getOpportunityProjectOptions, link: crmService.linkOpportunityProject, unlink: crmService.unlinkOpportunityProject })""", r"""  : { options: crmService.getOpportunityProjectOptions, link: crmService.linkOrganizationProject, unlink: crmService.unlinkOpportunityProject })""")], T_OPP_LINK)
add('fe-picker-organization-options-from-the-deal', PICKER, [(r"""  ? { options: crmService.getOrganizationProjectOptions, link: crmService.linkOrganizationProject, unlink: crmService.unlinkOrganizationProject }""", r"""  ? { options: crmService.getOpportunityProjectOptions, link: crmService.linkOrganizationProject, unlink: crmService.unlinkOrganizationProject }""")], T_ORG)

# ── the opportunity page ────────────────────────────────────────────────────────────────────────────────────────────────────────────────
add('fe-opp-rights-read-from-the-organizations-row', OPPPAGE, [(r"""const OPPORTUNITY_ACCESS_LINKS: readonly string[] = ['/module/crm/sales/opportunities']""", r"""const OPPORTUNITY_ACCESS_LINKS: readonly string[] = ['/module/crm/marketing/organizations']""")], T_OPP_TAB)
add('fe-opp-section-editable-by-everyone', OPPPAGE, [(r"""canEdit={canEditOpportunity}""", r"""canEdit={true}""")], T_OPP_TAB)
add('fe-opp-products-asked-before-the-tab-is-open', OPPPAGE, [(r"""if (!productsTabOpen || !opportunity.organizationId || !isLaravelContextReady(context)) return""", r"""if (!opportunity.organizationId || !isLaravelContextReady(context)) return""")], T_OPP_LINK)
add('fe-opp-products-asked-for-a-deal-without-organization', OPPPAGE, [(r"""if (!productsTabOpen || !opportunity.organizationId || !isLaravelContextReady(context)) return""", r"""if (!productsTabOpen || !isLaravelContextReady(context)) return""")], T_OPP_LINK)
add('fe-opp-products-asked-for-every-organization', OPPPAGE, [(r"""customerProductsService.list(context, { organizationId: opportunity.organizationId, perPage: 100 })""", r"""customerProductsService.list(context, { perPage: 100 })""")], T_OPP_LINK)
add('fe-opp-delivery-ids-always-empty', OPPPAGE, [(r"""  return new Set(ids)
}""", r"""  void ids
  return new Set<string>()
}""")], T_OPP_LINK)
add('fe-opp-products-failure-unhandled', OPPPAGE, [(r"""      .catch(() => { /* no markers: the tab is as it is without them */ })
""", '')], T_OPP_LINK)
add('fe-opp-section-owner-is-an-organization', OPPPAGE, [(r"""owner={{ kind: 'opportunity', id: opportunity.id }}""", r"""owner={{ kind: 'organization', id: opportunity.id }}""")], T_OPP_LINK)
add('fe-opp-delivery-ids-not-passed-to-the-section', OPPPAGE, [(r"""            deliveryProjectIds={deliveryProjectIds}
""", '')], T_OPP_LINK)

# ── the service (a shared file: restored by undoing only the replaced text) ─────────────────────────────────────────────────────────────
add('fe-service-link-sends-the-id-as-text', SERVICE, [(r"""`/crm/opportunities/${id}/projects`, { project_id: Number(projectId), ...baseParams(context) })""", r"""`/crm/opportunities/${id}/projects`, { project_id: projectId, ...baseParams(context) })""")], T_OPP_LINK, 'inverse')
add('fe-service-options-search-dropped', SERVICE, [(r"""`/crm/opportunities/${id}/projects/options`, {
      ...baseParams(context),
      ...(search?.trim() ? { search: search.trim() } : {}),""", r"""`/crm/opportunities/${id}/projects/options`, {
      ...baseParams(context),""")], T_OPP_LINK, 'inverse')
add('fe-service-unlink-address-wrong', SERVICE, [(r"""(`/crm/opportunities/${id}/projects/${projectId}`, baseParams(context)),""", r"""(`/crm/opportunities/${id}/project/${projectId}`, baseParams(context)),""")], T_OPP_LINK, 'inverse')

if len(sys.argv) > 2:
    only = sys.argv[2:]
    M = [m for m in M if any(o in m['label'] for o in only)]

# Pre-check: every text to replace occurs exactly once in its file (CRLF files are matched with CRLF), and the file's saved copy is not touched.
bad = []
for m in M:
    data = open(ROOT + '/' + m['target'], 'rb').read().decode('utf-8')
    crlf = '\r\n' in data
    for old, new in m['replace']:
        probe = old.replace('\n', '\r\n') if crlf else old
        n = data.count(probe)
        if n != 1:
            bad.append(f"{m['label']}: {n} occurrences of {old[:70]!r}")
        if m['restore'] == 'inverse' and new:
            probe_new = new.replace('\n', '\r\n') if crlf else new
            after = data.replace(probe, probe_new)
            if after.count(probe_new) != 1:
                bad.append(f"{m['label']}: after the mutation the mutated text occurs {after.count(probe_new)} times (inverse restore would be ambiguous)")
json.dump({'runner': 'node', 'root': ROOT, 'mutations': M}, open(sys.argv[1], 'w', encoding='utf-8'), indent=1)
print(len(M), 'mutations written to', sys.argv[1])
if bad:
    print('PROBLEMS:')
    for b in bad:
        print(' -', b)
    sys.exit(1)
print('every text to replace occurs exactly once')
