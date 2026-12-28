# Talent > Administration, slimmed to the Hiring team and Templates (25 Dec 2026)

Owner's words, translated: keep the Administration module, remove the tabs that already exist centrally (Workflows, Integrations, Configuration, Audit), keep the Hiring team and the offer letter Templates. No database change, no migration, nothing dropped.

## What was removed, and where each thing lives now

| Was a tab or control on the page | Lives now |
|---|---|
| Workflows (the four Talent approval points, stages and approvers) | Platform Services > Workflows |
| Audit & Compliance and the "Audit Logs" button (the Talent events of `g2g_event`) | Platform Services > Audit Log (needs the Audit right) |
| Integrations ("not available yet", no back end) | Communication (the accounts for mail, SMS and WhatsApp) |
| Configuration ("not available yet", no back end) | Master Setup |
| Communication templates | Communication |
| The three figures above the tabs (Active workflows, User roles, Audit events) | Gone with the tabs they counted |

Back end: `AdminWorkflowController` and its three `subject:hr_elevated` GET routes (`/api/talent/admin/workflows`, `/api/talent/admin/workflows/{id}`, `/api/talent/admin/audit-logs`) are deleted; the four `ResolvesTalentContext` helpers only it used (`talentPaging`, `talentEmployeeDirectory`, `talentInitialsOf`, `talentDateLabel`) went with it. Front end: `admin-center.tsx` was rewritten (883 lines to 75), `admin-data.ts` and `services/talent/admin-service.ts` are deleted.

## What stays

- The page `/module/talent-management/administration` (menu row 178), its rights in Role and Permissions and the `hiring-team` menu-rights rule: untouched. LMS row 85 "Administration & Governance" is a different screen and was not touched.
- Two tabs, **Hiring team** (default) and **Templates**. `?tab=hiring-team` and `?tab=templates` open them (the Employee Directory and the Onboarding steps link that way); an unknown value opens Hiring team. Choosing a tab writes it to the address without scrolling.
- The page has no refusal of its own any more. Each panel says so itself when the server refuses it.
- The offer letter template routes (`/api/talent/admin/offer-templates*`) and the hiring team routes (`/api/talent/hiring-team*`).
- The AI page purpose of this screen now reads "Manage who is on the hiring team and the offer letter templates." The source `talent.admin_audit_log` still reads `g2g_event` directly, not through the removed endpoint, and is left as it was.
- The Onboarding steps `talent.hiring_team` and `talent.offer_template` open the page on the right tab (`?tab=hiring-team`, `?tab=templates`) through their action link only; the gate keeps the bare menu link.

## Behaviour changes to know about

1. Executives and auditors lose the Talent-only audit tab. The central Audit Log needs the Audit right, which they may not hold.
2. A browser tab that was open on the old page gets 404 from the removed endpoints until it is reloaded.
3. Deploy the front end first, then the back end, so no old page asks for an endpoint that is already gone.

## Tests

`tests/Feature/TalentAdminWorkflowRoutesGoneTest.php` (the three routes are not in `route:list`, no route points at the controller, an administrator gets 404, the offer template, hiring team and dashboard routes are still routed); `tests/Feature/TalentAdministrationRouteSecurityTest.php` now pins the read tier on the offer template reads. Front end: `lib/talent/finish-r2-admin-center.test.tsx`.
