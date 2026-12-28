# Chain Track B work log (25 Dec 2026). Tags: [verified] ran and saw it, [source] read in code, [inferred], [unverified]

Nothing here ran on any real database host: PHPUnit (in-memory sqlite) is the only database that was touched. Nothing was sent. No commit, push, stash, checkout, reset, restore, clean or `git add`.

## Files of this folder
- 00-baseline.txt, tsc-baseline-start.txt, tsc-end.txt: the two tsc runs of g2gv0 (baseline 23 errors, end 25: see "tsc" below).
- phpunit-before/ (baseline, 18 files, all green BEFORE my first edit), phpunit-after1/, phpunit-after2/, phpunit-intel/, phpunit-gtmsweep/, phpunit-fields/: one text file per PHPUnit file (one file per call) + _summary.txt.
- fe-intelligence-center-run1/2.txt, fe-groups-run1.txt, fe-groups-final.txt, fe-eslint-run1.txt, fe-eslint-final.txt: front end runs.
- mutations.log: every mutation proof (what was broken, which named tests failed, file restored and cmp-ed).
- grep-backend-final.txt, grep-frontend-final.txt, route-list-summary.txt: the acceptance greps and `php artisan route:list --json`.

## FE (g2gv0, milan1)
- [verified] money() moved to components/domain/gtm/gtm-shared.tsx; the Command Center imports it from there.
- [verified] deleted: customers-{view,detail,renewals,agent}.tsx, services/gtm/customers.ts, lib/gtm/renewal-custom-fields.test.tsx; W4: deals-view.tsx (nothing else imported DealsView),
  components/domain/crm/consent-list-view.tsx; Monitoring: monitoring-view.tsx, services/gtm/monitoring.ts.
- [verified] redirect pages (307, replace, no query): app/gtm/customers -> /module/crm/marketing/organizations; app/gtm/deals -> /module/crm/sales/opportunities;
  app/gtm/monitoring -> /gtm/command-center; app/module/crm/marketing/consent -> /module/crm/marketing/leads (the target of the Consent page is my choice: the Leads list has the Consent filter).
- [verified] lib/gtm-retired-addresses.test.ts: 9 tests (4 redirects, only-file-in-folder, content map, deleted files, kept shared code, no offer of the removed screens).
- [verified] lib/intelligence-center/*: area customers-renewals, detector commercial.customer_renewals (15 -> 14 ids), entity kinds gtm_renewal + gtm_account, the chain stage and module link, and the `gtm_customers` surface
  (services/intelligence/types.ts) removed; row S22 of the coverage registry stays as a no-screen / not-assessed row (same convention as S11, S12, S21, S23); counts in 6 tests updated.
  242 tests of the folder pass. Before: pages.test.tsx and intelligence-components.test.tsx could not load at all (they imported ../signal-review/router-harness, a folder that no longer exists):
  I changed the import to ../signals/router-harness in both (pre-existing breakage, in the folder I own; it also removes 2 of the baseline tsc errors).
- [verified] lib/workflows labels/sentence + app/platform-services/workflow/_components/automations/record-sources.ts: renewal entries removed; labels.test.ts adjusted.
- [source] lib/automation/builder/real-registry.fixture.json: nothing to change (its only "renewal" is the LMS certification reminder).
- [source] hooks/content-map-crm.ts (shared): Customers, Consent and Monitoring imports and entries replaced by one-line comments in the file's own convention.
- [verified] eslint 0 on every touched file (fe-eslint-final.txt). FE groups lib/gtm, lib/workflows, lib/automation/builder, lib/intelligence-center, lib/platform/module-scope, lib/gtm-retired-addresses,
  workflow-redirects, signals-outreach-redirects: 1024 tests, 0 fail (fe-groups-final.txt).
- [verified] tsc: baseline 23 errors (8 stale .next validator, 2 router-harness, 12 region_* typing and others in lib/signals, hrms, help-guides). End: 25. Compared by file and text:
  mine = 0 new; fixed 2 (router-harness); the two TS7053 in lib/signals/outreach-filters-*.test.tsx are the SAME baseline errors with the union members re-ordered in the message;
  the +4 are all in lib/crm/ticket-task-card.test.tsx, a new file of another track (TS7006 implicit any).

## BE (hp_erp, Milan-2)
- [verified] deleted: CustomerController, RenewalController, MonitoringController, Domain/Gtm/Customers/{CustomerService,CustomerHealth}, Domain/Gtm/Monitoring/MonitoringService, Agents/CustomerSuccessAgent,
  CustomerRenewalDetector, RenewalInvoiceOverlapDetector, Http/Controllers/Api/Crm/CrmOutreachApprovalController (orphan: no route, no test, no class reference; row 482 and the table stay),
  tests CustomerHealthTest, CustomerRenewalDetectorTest, FieldGtmRenewalTest, Integration/Gtm/{customers,forecast,monitoring}.php.
- [verified] edited: routes/gtm.php, routes/api.php (account gate + 1 comment), GtmScheduler (daily: deal flags only), GtmAgentService (4 agents), G2gAgentProvider (GTM_SLUGS), WorkflowCatalog + WorkflowContext,
  GtmEvents, EventCatalogue, Gtm\Reports\ReportService (2 reports, the band filter, the renewal statuses of the shared status list, constructor), Reports\Gtm\GtmReportModules (gtm.renewals),
  OverviewController (customers count), Intelligence (DetectorRegistry 23 -> 21 detectors, CommercialAccess, Taxonomy, Evidence, Thresholds, config/intelligence.php), config/{gtm,fields,platform_services,task_link_sources}.php,
  CrmGroupSidebarCommand, AgentSelector (2 keywords), OpportunityWon (docblocks only), Audit/Routes/Crm.php (comment only), docs (OPS-SCHEDULER, crm-start-here, ROLLOUT-RUNBOOK, tests/Integration/Gtm/README).
- [verified] kept on purpose: Audit/Catalogue/Crm.php lines of gtm.renewal.* and gtm.customer.at_risk (history wording; GtmCustomerSuccessRemovedRoutesTest pins that AuditCatalogue::has() is still true),
  OpportunityWon::raiseGtmAccount, the two `csm` system playbooks in SystemPlaybooks.php (see the report), history migrations.
- [verified] new: GtmRetireGtmScreensCommand (+ test, 29 tests), 2027_02_02_090000_drop_gtm_health_snapshots_and_renewals (+ test, 6 tests), GtmCustomerSuccessRemovedRoutesTest (11 tests), a guard test in CrmGroupSidebarCommandTest.
- [verified] GtmEventsTest scans app/ for gtm.* strings: it flagged the five removed event names inside the retire command (they are only used to find saved workflows); the command file is now exempt in that scan, with a comment.
- [verified] PHPUnit: phpunit-before (18 files) green before; every file I edited or added green after, except the failures in "not mine" below. Counts changed by the removal:
  G2gAgentRegistrySnapshotTest 18 -> 17 agents, InsightServiceTest and 4 Adversarial/Platform tests 23 -> 21 detectors, ReportSafetyTest 15 -> 13 reports, DataIntegrityEdgeCasesTest 41 -> 39 tests (two provider rows of dropped tables).
- NOT MINE (fail without my change): ForbiddenDataStaticScanTest 2 tests (flags app/Domain/Intelligence/Findings/FindingComposer.php `Log::` and Findings/Sources/CompetencyRelationshipCandidateFindingSource.php `DB::`,
  committed 24 Dec in f693e4992, files unmodified; the scan test dates from 24 Nov); SchedulerPreflightTest 1 test ("a command scheduled twice: kg:ingest-hr-activity", routes/console.php lines 239 and 245, committed);
  OutreachMailersGateTest 1 test (known: APP_URL).
