# Out-of-band writers: what writes data when no controller route is the cause (Audit Log, track P1-C)

Generated `2026-12-15T06:29:46+00:00` by `docs/platform-services/audit-log/_evidence/coverage/au_out_of_band.php` (110.7 s). Source = working tree (another session edits it live; files marked `[untracked]`, `[modified]` or `[added]` differ from HEAD, and several `Audit*` files are this project's own work in progress). Tags: counts are `verified` (the script printed them); a recorder verdict is `read in source` by the analyser (one level of delegation); `no-writes-found` is NOT proof of no write. Columns: raw / Eloq = write sites in handle() and its same-class helpers; via = write sites in the one-level callees; recorder = a primitive from the brief's list, or a direct insert into an audit table (`direct-insert`), `(callee)` = found one level down.

**Re-run:** `php docs/platform-services/audit-log/_evidence/coverage/au_out_of_band.php`

## 1. Artisan commands (154 application commands registered; framework and vendor commands left out)

By verdict: unrecorded-writes 96, no-writes-found 38, recorded 7, delegated 13. Scheduled entries in `routes/console.php`: **27** (closure commands there: inspire at routes/console.php:8; the only one found, `inspire`, writes nothing).

### 1a. Scheduled (run by the clock, no human)

| command | handle() file:lines | scheduled | raw | Eloq | via | tables written (first 4) | recorder | verdict |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `ai:sync-modules` | app/Console/Commands/AiSyncModules.php:26-56 | routes/console.php:502 dailyAt(03:00) | 0 | 0 | 2 | ai_modules | none | unrecorded-writes |
| `approvals:escalate` | app/Console/Commands/EscalateOverdueApprovals.php:40-93 | routes/console.php:321 hourly | 0 | 0 | 6 | g2g_platform_approval_steps | none | unrecorded-writes |
| `automations:tick` | app/Console/Commands/AutomationsTick.php:28-64 | routes/console.php:534 everyMinute (hooks: when) | 0 | 0 | 0 |  | none | no-writes-found |
| `calendar:fire-reminders` | app/Console/Commands/CalendarFireReminders.php:22-28 | routes/console.php:74 everyFiveMinutes | 0 | 0 | 2 | task_management_calendar_reminder_deliveries | none | unrecorded-writes |
| `calendar:materialize-recurrences` | app/Console/Commands/CalendarMaterializeRecurrences.php:30-43 | routes/console.php:61 dailyAt(02:15) | 0 | 0 | 5 | task_management_calendar_occurrences, task_management_calendar_recurrences, task, task_management_calendar_events | none | unrecorded-writes |
| `certifications:scan-expiry` | app/Console/Commands/ScanCertificationExpiry.php:107-285 | routes/console.php:224 dailyAt(07:00) | 1 | 0 | 0 |  | EventRecorder->record | recorded |
| `communications:dispatch` | app/Console/Commands/CommunicationsDispatch.php:23-40 | routes/console.php:554 everyMinute (hooks: when) | 0 | 0 | 0 |  | none | no-writes-found |
| `competency:scan-overdue-plans` | app/Console/Commands/ScanOverduePlans.php:53-183 | routes/console.php:240 dailyAt(07:00) | 0 | 0 | 0 |  | EventRecorder->record | recorded |
| `crm:tickets-escalate-sla` | app/Console/Commands/EscalateOverdueTicketSla.php:29-77 | routes/console.php:337 hourly | 0 | 0 | 2 | crm_tickets | EventRecorder->record (callee) | delegated |
| `documents:purge-trash` | app/Console/Commands/DocumentsPurgeTrash.php:49-79 | routes/console.php:393 dailyAt(03:00) | 1 | 0 | 0 | document_library | none | unrecorded-writes |
| `events:project` | app/Console/Commands/ProjectEvents.php:72-118 | routes/console.php:115 everyFiveMinutes | 0 | 0 | 0 |  | none | no-writes-found |
| `events:react` | app/Console/Commands/ReactEvents.php:140-284 | routes/console.php:205 everyTenMinutes | 0 | 0 | 0 |  | none | no-writes-found |
| `g2g:eb-crossref-sync` | app/Console/Commands/EbCrossRefSyncCommand.php:53-94 | routes/console.php:175 hourly (hooks: when) | 4 | 0 | 0 | eb_crossref_sync_state | none | unrecorded-writes |
| `g2g:graph-drain` | app/Console/Commands/GraphDrainCommand.php:37-115 | routes/console.php:147 everyMinute (hooks: when) | 5 | 0 | 0 | g2g_graph_outbox | none | unrecorded-writes |
| `group:reap` | app/Console/Commands/GroupReapCommand.php:22-33 | routes/console.php:515 hourly | 0 | 0 | 4 | group_delegates, personal_access_tokens, group_switch_audit | direct-insert: group_switch_audit | delegated |
| `gtm:tick` | app/Console/Commands/GtmTick.php:21-28 | routes/console.php:424 everyFiveMinutes | 0 | 0 | 5 | gtm_outreach_messages, gtm_outreach_attempts | GtmAudit::record (callee) | delegated |
| `idms:purge-trash` | app/Console/Commands/PurgeIdmsTrash.php:15-33 | routes/console.php:406 dailyAt(03:30) | 0 | 0 | 1 | document_history | direct-insert: document_history | delegated |
| `learning:scan-due-assignments` | app/Console/Commands/ScanLearningAssignmentsDue.php:74-171 | routes/console.php:258 dailyAt(07:30) | 0 | 0 | 0 |  | EventRecorder->record | recorded |
| `leave:escalate` | app/Console/Commands/EscalateOverdueLeaveApprovals.php:37-156 | routes/console.php:302 hourly | 0 | 0 | 6 | hrms_leave_approval_steps | EventRecorder->record (callee) | delegated |
| `opportunities:forecast-snapshot` | app/Console/Commands/OpportunitiesForecastSnapshotCommand.php:33-94 | routes/console.php:465 dailyAt(00:20) (hooks: when) | 0 | 0 | 2 | g2g_forecast_snapshots | none | unrecorded-writes |
| `process-runs:scan-due` | app/Console/Commands/ScanDepartmentProcessDueSteps.php:42-71 | routes/console.php:276 everyFifteenMinutes | 1 | 0 | 6 | department_process_run_events, department_process_run_steps, department_process_runs | EventRecorder->record, EventRecorder->record (callee) | recorded |
| `product-master:check` | app/Console/Commands/ProductMasterCheckCommand.php:40-189 | routes/console.php:484 dailyAt(01:40) (hooks: when,onFailure) | 0 | 0 | 1 |  | none | unrecorded-writes |
| `readiness:recompute` | app/Console/Commands/RecomputeReadinessGates.php:76-195 | routes/console.php:45 dailyAt(02:00) | 0 | 0 | 1 | tenant_readiness_gate | none | unrecorded-writes |
| `reports:send-scheduled` | app/Console/Commands/ReportsSendScheduled.php:38-69 | routes/console.php:448 everyFifteenMinutes | 1 | 0 | 0 | report_schedules | none | unrecorded-writes |
| `signals:connectors:sync-scheduled` | app/Console/Commands/ScheduleDataConnectorSyncs.php:20-105 | routes/console.php:371 everyMinute | 0 | 4 | 4 | g2g_data_connector_syncs, g2g_data_connectors, g2g_ingestion_analyses | none | unrecorded-writes |
| `signals:research` | app/Console/Commands/RunOpportunityResearch.php:27-61 | routes/console.php:361 everyFifteenMinutes | 0 | 0 | 20 | g2g_research_runs, g2g_target_accounts, g2g_research_sources, g2g_signal_scan_log +3 | none | unrecorded-writes |
| `tasks:sync-crm-assignments` | app/Console/Commands/SyncCrmAssignmentTasks.php:37-180 | routes/console.php:571 everyTenMinutes | 0 | 0 | 7 | task, task_links | none | unrecorded-writes |

### 1b. Manual commands that write (run by an operator; 93 of 154)

| command | handle() file:lines | scheduled | raw | Eloq | via | tables written (first 4) | recorder | verdict |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `agent:organisation-run` | app/Console/Commands/AgentOrganisationRunCommand.php:40-76 | - | 0 | 0 | 2 | g2g_agent_runs | none | unrecorded-writes |
| `ai:remove-seeded-examples` | app/Console/Commands/AiRemoveSeededExamples.php:39-117 | - | 7 | 0 | 0 | ai_generated_reports, ai_suggestions, ai_policies, ai_templates | none | unrecorded-writes |
| `ai:set-model-rate` | app/Console/Commands/AiSetModelRateCommand.php:46-63 | - | 1 | 0 | 0 | ai_models | none | unrecorded-writes |
| `audit:backfill` | app/Console/Commands/AuditBackfill.php:30-141 [untracked] | - | 0 | 0 | 2 | g2g_audit_legacy | none | unrecorded-writes |
| `audit:guards` | app/Console/Commands/AuditGuards.php:24-85 [untracked] | - | 1 | 0 | 0 |  | none | unrecorded-writes |
| `audit:seal` | app/Console/Commands/AuditSeal.php:15-29 [untracked] | - | 0 | 0 | 1 | g2g_audit_seal | none | unrecorded-writes |
| `audit:spool-drain` | app/Console/Commands/AuditSpoolDrain.php:17-59 [untracked] | - | 0 | 0 | 0 |  | EventRecorder->record | recorded |
| `campaigns:backfill-links` | app/Console/Commands/CampaignsBackfillLinksCommand.php:33-112 | - | 0 | 0 | 2 | crm_campaigns, crm_leads | none | unrecorded-writes |
| `capability:align-sidebar-rights` | app/Console/Commands/CapabilityAlignSidebarRightsCommand.php:90-226 | - | 2 | 2 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `capability:approve-existing` | app/Console/Commands/CapabilityApproveExistingCommand.php:37-63 | - | 3 | 0 | 2 | competency, s_competency_approvals, s_competency_activity_log | $this->logCompetencyActivity (callee) | recorded |
| `capability:engine-rollout` | app/Console/Commands/CapabilityEngineRolloutCommand.php:68-94 | - | 2 | 0 | 2 | s_competency_activity_log, s_competency_settings | direct-insert: s_competency_activity_log | recorded |
| `capability:frameworks-cleanup` | app/Console/Commands/CapabilityFrameworksCleanupCommand.php:55-83 | - | 1 | 0 | 0 | s_competency_frameworks | none | unrecorded-writes |
| `capability:grant-hr-rights` | app/Console/Commands/CapabilityGrantHrRightsCommand.php:55-173 | - | 1 | 1 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `capability:group-sidebar` | app/Console/Commands/CapabilityGroupSidebarCommand.php:118-149 [modified] | - | 2 | 7 | 0 | tblmenumaster_g2g, tblgroupwise_rights_g2g | none | unrecorded-writes |
| `capability:mark-test-ratings` | app/Console/Commands/MarkTestRatingsCommand.php:49-76 | - | 0 | 0 | 2 | competency_kasba_rating | none | unrecorded-writes |
| `capability:taxonomy-seed` | app/Console/Commands/CapabilityTaxonomySeedCommand.php:44-70 | - | 0 | 0 | 5 | competency_taxonomy_link, competency_taxonomy, s_competency_activity_log | direct-insert: s_competency_activity_log | delegated |
| `competency:normalize-assessment-options` | app/Console/Commands/NormalizeLegacyAssessmentOptionsCommand.php:26-148 | - | 2 | 0 | 0 | competency_assessment_question, competency_assessment_response | none | unrecorded-writes |
| `consent:reconcile` | app/Console/Commands/ConsentReconcileCommand.php:45-107 | - | 0 | 0 | 11 | gtm_contacts, crm_consent_preferences | none | unrecorded-writes |
| `crm:automation-tick` | app/Console/Commands/CrmAutomationTick.php:53-143 | - | 0 | 0 | 21 | gtm_workflow_runs, gtm_workflow_run_steps, crm_lead_followups, crm_emails +1 | GtmAudit::record (callee) | delegated |
| `crm:grant-sales-kit-rights` | app/Console/Commands/CrmGrantSalesKitRightsCommand.php:52-203 | - | 1 | 0 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `crm:group-sidebar` | app/Console/Commands/CrmGroupSidebarCommand.php:74-103 | - | 1 | 5 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `crm:lead-automation-install` | app/Console/Commands/CrmLeadAutomationInstall.php:22-43 | - | 0 | 0 | 1 | gtm_workflows | GtmAudit::record (callee) | delegated |
| `crm:retire-automation-rules-menu` | app/Console/Commands/CrmRetireAutomationRulesMenuCommand.php:43-72 | - | 0 | 4 | 0 |  | none | unrecorded-writes |
| `crm:retire-contacts-menu` | app/Console/Commands/CrmRetireContactsMenuCommand.php:43-72 | - | 0 | 4 | 0 |  | none | unrecorded-writes |
| `crm:retire-master-fields-menu` | app/Console/Commands/CrmRetireMasterFieldsMenuCommand.php:45-74 | - | 0 | 4 | 0 |  | none | unrecorded-writes |
| `crm:retire-price-books-menu` | app/Console/Commands/CrmRetirePriceBooksMenuCommand.php:37-66 | - | 0 | 4 | 0 |  | none | unrecorded-writes |
| `crm:retire-purchase-orders-vendors` | app/Console/Commands/CrmRetirePurchaseOrdersVendorsCommand.php:55-84 | - | 0 | 10 | 0 |  | none | unrecorded-writes |
| `crm:seed-contact-roles` | app/Console/Commands/CrmSeedContactRolesCommand.php:33-103 | - | 1 | 0 | 0 | crm_picklist_values | none | unrecorded-writes |
| `crm:seed-gst-rates` | app/Console/Commands/CrmSeedGstRatesCommand.php:39-105 | - | 0 | 1 | 0 |  | none | unrecorded-writes |
| `departments:dedupe` | app/Console/Commands/DepartmentsDedupe.php:107-173 | - | 0 | 0 | 12 | hrms_departments | none | unrecorded-writes |
| `documents:backfill-staff-documents` | app/Console/Commands/DocumentsBackfillStaffDocuments.php:72-203 | - | 0 | 2 | 0 |  | none | unrecorded-writes |
| `eso:classify` | app/Console/Commands/EsoClassify.php:57-177 | - | 0 | 0 | 4 | jobrole_task_execution | none | unrecorded-writes |
| `g2g:generate-access-links` | app/Console/Commands/GenerateG2gAccessLinks.php:27-60 | - | 0 | 1 | 0 | tblmenumaster_g2g | none | unrecorded-writes |
| `g2g:graph-backfill` | app/Console/Commands/GraphBackfillCommand.php:61-99 | - | 4 | 0 | 0 | g2g_graph_backfill_state | none | unrecorded-writes |
| `g2g:import-portfolio` | app/Console/Commands/ImportPortfolioCommand.php:15-40 | - | 0 | 0 | 2 | g2g_product_offers | none | unrecorded-writes |
| `g2g:seed-default-view-rights` | app/Console/Commands/SeedG2gDefaultViewRights.php:45-112 | - | 1 | 0 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `geo:backfill` | app/Console/Commands/GeoBackfillCommand.php:39-106 | - | 0 | 0 | 2 |  | none | unrecorded-writes |
| `geo:import` | app/Console/Commands/GeoImportCommand.php:39-88 | - | 0 | 0 | 6 | geo_zones, geo_states, geo_cities, geo_aliases | none | unrecorded-writes |
| `geo:refresh` | app/Console/Commands/GeoRefreshCommand.php:41-117 | - | 0 | 0 | 6 | geo_zones, geo_states, geo_cities, geo_aliases | none | unrecorded-writes |
| `graph:catch-up` | app/Console/Commands/GraphCatchUpCommand.php:24-39 | - | 0 | 0 | 2 | g2g_event_delivery | none | unrecorded-writes |
| `group:admin` | app/Console/Commands/GroupAdminCommand.php:36-50 | - | 3 | 0 | 3 | group_admins, group_switch_audit | direct-insert: group_switch_audit | delegated |
| `group:demo-seed` | app/Console/Commands/GroupDemoSeedCommand.php:59-81 | - | 12 | 0 | 13 | group_admins, personal_access_tokens, tbluser, school_setup +10 | direct-insert: group_switch_audit | delegated |
| `group:link` | app/Console/Commands/GroupLinkCommand.php:32-46 | - | 0 | 0 | 2 | school_setup | none | unrecorded-writes |
| `gtm:retire-prospecting-forecast` | app/Console/Commands/GtmRetireProspectingForecastCommand.php:42-71 | - | 0 | 4 | 0 |  | none | unrecorded-writes |
| `hrit:seed-demo` | app/Console/Commands/SeedHritDemoData.php:94-165 | - | 9 | 0 | 0 | hrms_expense_items, hrms_expense_claims, hrms_expense_advances, hrms_shifts +2 | none | unrecorded-writes |
| `hrms:ingest-futurevarsity-staff` | app/Console/Commands/IngestFuturevarsityStaffCommand.php:21-288 | - | 3 | 0 | 0 | hrms_departments, s_user_jobrole, tbluser | none | unrecorded-writes |
| `jobroles:backfill-ids` | app/Console/Commands/JobrolesBackfillIds.php:90-189 | - | 0 | 1 | 0 |  | none | unrecorded-writes |
| `leads:backfill-links` | app/Console/Commands/LeadsBackfillLinksCommand.php:33-109 | - | 0 | 0 | 1 |  | none | unrecorded-writes |
| `legacy-skills:migrate` | app/Console/Commands/LegacySkillMigrateCommand.php:42-51 | - | 0 | 0 | 8 | legacy_skill_map, role_skill_reference, s_competency_activity_log | direct-insert: s_competency_activity_log | delegated |
| `lms:backfill-enrolments` | app/Console/Commands/LmsBackfillEnrolments.php:46-149 | - | 0 | 0 | 2 | lms_course_enroll | none | unrecorded-writes |
| `lms:cleanup-employee-admin-rights` | app/Console/Commands/LmsCleanupEmployeeAdminRightsCommand.php:51-142 | - | 1 | 1 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `lms:grant-team-learning` | app/Console/Commands/LmsGrantTeamLearningCommand.php:73-213 | - | 2 | 2 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `lms:repair-tenant-data` | app/Console/Commands/LmsRepairTenantDataCommand.php:47-142 | - | 4 | 4 | 0 | lms_content_progress, lms_assignments, lms_course_enroll, lms_course_completion_history | none | unrecorded-writes |
| `lms:restructure-sidebar` | app/Console/Commands/LmsRestructureSidebarCommand.php:57-206 | - | 4 | 4 | 0 | tblmenumaster_g2g, tblgroupwise_rights_g2g | none | unrecorded-writes |
| `lms:seed-ai-demo` | app/Console/Commands/LmsSeedAiDemo.php:120-156 | - | 2 | 3 | 9 | ai_course_outlines, competency_assessment_test, tbluser, chapter_master +4 | none | unrecorded-writes |
| `lms:seed-capability-loop` | app/Console/Commands/LmsSeedCapabilityLoop.php:43-196 | - | 4 | 8 | 4 | sub_std_map, chapter_master, question_paper, lms_question_master +3 | none | unrecorded-writes |
| `lms:seed-demo-quiz` | app/Console/Commands/LmsSeedDemoQuiz.php:39-91 | - | 1 | 6 | 0 | lms_question_master | none | unrecorded-writes |
| `lms:seed-product-learning` | app/Console/Commands/LmsSeedProductLearning.php:53-128 | - | 1 | 1 | 2 | sub_std_map, lms_course_enroll | none | unrecorded-writes |
| `lms:sync-course-assessments` | app/Console/Commands/SyncCourseAssessmentsCommand.php:45-122 | - | 0 | 0 | 6 | lms_course_alerts, lms_course_enroll | EventRecorder->record (callee) | delegated |
| `opportunities:backfill-links` | app/Console/Commands/OpportunitiesBackfillLinksCommand.php:33-107 | - | 0 | 0 | 1 | crm_opportunities | none | unrecorded-writes |
| `org-accounts:backfill` | app/Console/Commands/OrgAccountsBackfillCommand.php:34-102 | - | 0 | 0 | 3 | g2g_org_accounts | none | unrecorded-writes |
| `org:demo-centers` | app/Console/Commands/OrgDemoCentersCommand.php:48-150 | - | 3 | 0 | 0 | org_locations, hrms_departments, tbluser | none | unrecorded-writes |
| `platform:owner` | app/Console/Commands/PlatformOwnerCommand.php:38-54 | - | 3 | 0 | 0 | platform_owners | none | unrecorded-writes |
| `portfolio:import-offers` | app/Console/Commands/ImportPortfolioOffers.php:38-173 | - | 6 | 0 | 0 | g2g_product_offers, g2g_icp_profiles | none | unrecorded-writes |
| `product-master:backfill` | app/Console/Commands/ProductMasterBackfillCommand.php:24-60 | - | 0 | 0 | 4 | g2g_product_master | none | unrecorded-writes |
| `product-master:isolate-tenants` | app/Console/Commands/ProductMasterIsolateTenantsCommand.php:44-91 | - | 0 | 0 | 9 | g2g_product_master, g2g_product_offers | none | unrecorded-writes |
| `product-master:rights-audit` | app/Console/Commands/ProductMasterRightsAuditCommand.php:50-156 | - | 0 | 0 | 1 |  | none | unrecorded-writes |
| `product-master:unify` | app/Console/Commands/ProductMasterUnifyCommand.php:50-117 | - | 0 | 0 | 10 | g2g_product_master, g2g_product_match_decisions | EventRecorder->record (callee) | delegated |
| `rbac:grant-capabilities` | app/Console/Commands/RbacGrantCapabilitiesCommand.php:52-139 | - | 1 | 0 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `sales-training:import-images` | app/Console/Commands/SalesTrainingImportImages.php:22-74 | - | 2 | 0 | 0 | sales_training_images | none | unrecorded-writes |
| `signals:backfill-date-status` | app/Console/Commands/SignalsBackfillDateStatusCommand.php:32-94 | - | 0 | 0 | 1 | g2g_company_opportunities | none | unrecorded-writes |
| `signals:backfill-product` | app/Console/Commands/BackfillSignalProducts.php:23-77 | - | 1 | 0 | 0 |  | none | unrecorded-writes |
| `signals:backfill-product-master` | app/Console/Commands/SignalsBackfillProductCommand.php:29-72 | - | 0 | 0 | 1 | g2g_company_opportunities | none | unrecorded-writes |
| `signals:backfill-reviews` | app/Console/Commands/SignalsBackfillReviewsCommand.php:29-76 | - | 0 | 0 | 1 | g2g_signal_reviews | none | unrecorded-writes |
| `signals:correct-dates` | app/Console/Commands/CorrectSignalDates.php:36-81 | - | 0 | 0 | 2 | g2g_company_opportunities, g2g_opportunity_events | none | unrecorded-writes |
| `signals:demo-fixture` | app/Console/Commands/SignalsDemoFixture.php:52-68 | - | 12 | 0 | 0 | g2g_research_runs, g2g_companies, g2g_company_opportunities, g2g_opportunity_events +2 | none | unrecorded-writes |
| `signals:grant-review` | app/Console/Commands/SignalsGrantReviewCommand.php:37-127 | - | 3 | 0 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `signals:icp-seed` | app/Console/Commands/SeedIcpProfile.php:31-78 | - | 0 | 4 | 0 | g2g_icp_profiles, g2g_icp_profile_versions, g2g_product_profiles | none | unrecorded-writes |
| `signals:import-account-facts` | app/Console/Commands/ImportAccountFacts.php:39-117 | - | 0 | 1 | 0 | g2g_target_accounts | none | unrecorded-writes |
| `signals:import-accounts` | app/Console/Commands/ImportTargetAccounts.php:45-157 | - | 0 | 2 | 0 | g2g_target_accounts | none | unrecorded-writes |
| `signals:import-ai-file` | app/Console/Commands/SignalsImportAiFile.php:29-115 | - | 0 | 0 | 6 | g2g_ai_deliveries | none | unrecorded-writes |
| `signals:import-market` | app/Console/Commands/ImportMarketSignals.php:29-176 | - | 0 | 3 | 14 | g2g_research_runs, g2g_signal_scan_log, g2g_signal_import_rejections, g2g_company_opportunities +2 | none | unrecorded-writes |
| `signals:load-accounts` | app/Console/Commands/LoadTargetAccounts.php:26-83 | - | 0 | 2 | 0 | g2g_target_accounts | none | unrecorded-writes |
| `signals:market-batch` | app/Console/Commands/SignalsMarketBatch.php:37-54 | - | 12 | 0 | 0 | g2g_research_runs, g2g_companies, g2g_company_opportunities, g2g_opportunity_events +2 | none | unrecorded-writes |
| `signals:market-signals-menu` | app/Console/Commands/SignalsMarketSignalsMenuCommand.php:60-89 | - | 0 | 6 | 0 |  | none | unrecorded-writes |
| `signals:verify-websites` | app/Console/Commands/VerifyAccountWebsites.php:50-82 | - | 0 | 1 | 0 | g2g_target_accounts | none | unrecorded-writes |
| `simulations:asset-add` | app/Console/Commands/SimulationAssetAdd.php:53-153 | - | 0 | 0 | 2 | g2g_simulation_asset | none | unrecorded-writes |
| `simulations:grant` | app/Console/Commands/GrantSimulationLearning.php:43-109 | - | 3 | 0 | 0 | tblgroupwise_rights_g2g | none | unrecorded-writes |
| `simulations:import` | app/Console/Commands/ImportSimulation.php:39-113 | - | 0 | 0 | 5 | g2g_simulation_version, g2g_simulation | none | unrecorded-writes |
| `simulations:promote` | app/Console/Commands/PromoteSimulationVersion.php:31-67 | - | 0 | 0 | 1 | g2g_simulation | none | unrecorded-writes |
| `talent:backfill-offer-links` | app/Console/Commands/TalentBackfillOfferLinks.php:44-137 | - | 0 | 0 | 2 | talent_offer_acceptances | none | unrecorded-writes |
| `task:backfill-extension-dates` | app/Console/Commands/BackfillExtensionDates.php:34-109 | - | 1 | 0 | 0 | task_deadline_extensions | none | unrecorded-writes |
| `travel:seed-demo` | app/Console/Commands/SeedTravelVisitDemo.php:36-92 | - | 4 | 0 | 0 | hrms_travel_visit_points, hrms_travel_visits | none | unrecorded-writes |

### 1c. Commands with no write found (34): `ai:audit-page-examples`, `app:sync-data-cron`, `audit:retention`, `audit:verify`, `capability:engine-preview`, `crm:contacts-audit`, `documents:backfill-federated`, `g2g:eb-crossref-rollback`, `g2g:graph-reconcile`, `graph:backfill-org-structure`, `legacy-skills:reconcile`, `legacy-skills:report`, `lms:backfill-evidence`, `opportunities:resync-gtm`, `org:check`, `portfolio:export-offers`, `product-master:repair`, `rights:shadow-report`, `scheduler:preflight`, `signals:backup-tables`, `signals:diagnose`, `signals:enrich-contacts`, `signals:export-accounts`, `signals:market-report`, `signals:migration-check`, `signals:preflight`, `signals:recheck-dates`, `signals:sources`, `signals:target-candidates`, `signals:verify-preflight`, `signals:verify-sources`, `signals:yield-report`, `tasks:backfill-evidence`, `tasks:reconcile-links`

**A gap of static reading, named so nobody trusts the `no-writes-found` of these three scheduled entries:** `events:project` reaches its writers through a constant list resolved at run time (`ProjectEvents::PROJECTORS`, app/Console/Commands/ProjectEvents.php:62, `app($class)->catchUp()` at :87), `events:react` the same way (`ReactEvents::REACTORS`, app/Console/Commands/ReactEvents.php:104, `app($class)` at :227), and `automations:tick` calls `(new Tick())->run()` (app/Console/Commands/AutomationsTick.php:50), two levels from the tables. Their writers are the classes in section 4 (projectors write `g2g_audit_log`, `task_status_history`, the graph; reactors assign learning, issue certificates, notify). `read in source`.

## 2. Queue jobs (`app/Jobs`)

| job | handle() file:lines | raw | Eloq | via | tables written | recorder | verdict | dispatched from (file:line) |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| AnalyzeIngestionSourceJob | app/Jobs/AnalyzeIngestionSourceJob.php:43-67 | 0 | 2 | 4 | g2g_ingestion_analyses, g2g_data_connector_syncs, g2g_ingestion_findings, g2g_ingestion_sources | none | unrecorded-writes | app/Domain/Signals/Ingestion/IngestionAnalysisReaper.php:109, app/Http/Controllers/Api/Signals/IngestionController.php:480 |
| ClassifyCrmSignalJob | app/Jobs/ClassifyCrmSignalJob.php:36-61 | 1 | 0 | 0 | crm_signal_inbox | none | unrecorded-writes | app/Http/Controllers/Api/Crm/CrmSignalInboxController.php:187 |
| EnrichSignalContactsJob | app/Jobs/EnrichSignalContactsJob.php:71-123 | 0 | 0 | 17 | g2g_contact_research_state, g2g_signal_contacts | none | unrecorded-writes | app/Console/Commands/SignalsEnrichContacts.php:41, app/Domain/Signals/Market/MarketImporter.php:194, app/Http/Controllers/Api/Signals/OpportunityController.php:1842 +1 |
| ProcessDocumentPipelineJob | app/Jobs/ProcessDocumentPipelineJob.php:58-125 | 7 | 0 | 0 | document_library, document_library_history | none | recorded | app/Http/Controllers/Documents/DocumentLibraryController.php:1044, app/Http/Controllers/Documents/DocumentLibraryController.php:1239 |
| ProcessIdmsDocumentJob | app/Jobs/ProcessIdmsDocumentJob.php:38-113 | 0 | 3 | 1 | document_master, document_history | none | delegated | app/Http/Controllers/Idms/IdmsDocumentController.php:148, app/Http/Controllers/Idms/IdmsDocumentController.php:397 |
| RunOpportunityResearchJob | app/Jobs/RunOpportunityResearchJob.php:41-48 | 0 | 0 | 20 | g2g_research_runs, g2g_target_accounts, g2g_research_sources, g2g_signal_scan_log +3 | none | unrecorded-writes | app/Http/Controllers/Api/Signals/OpportunityController.php:496 |
| SendNewsletterJob | app/Jobs/SendNewsletterJob.php:32-50 | 0 | 0 | 0 |  | none | no-writes-found | app/Http/Controllers/NewsletterController.php:65 |
| SendScheduledReportJob | app/Jobs/SendScheduledReportJob.php:24-45 | 0 | 0 | 0 |  | none | no-writes-found | app/Console/Commands/ReportsSendScheduled.php:62 |
| SyncDataConnectorJob | app/Jobs/SyncDataConnectorJob.php:83-318 | 0 | 29 | 21 | g2g_data_connector_syncs, g2g_ingestion_sources, g2g_data_connectors, g2g_ai_deliveries +7 | none | unrecorded-writes | app/Console/Commands/ScheduleDataConnectorSyncs.php:84, app/Domain/Signals/AiSignals/AiSyncStarter.php:48, app/Http/Controllers/Api/Signals/DataConnectorController.php:548 |

## 3. Listeners, observers, subscribers and model hooks

- **Observers:** `::observe(`, `#[ObservedBy]`, `$dispatchesEvents` and `static::saved/created/...` hooks searched in `app/`: 1 hit(s): app/Domain/Portfolio/ProductOffer.php:34  static::saving(function (ProductOffer $offer) {. `read in source` (regex over the file text; a hit in a comment is excluded by the pattern only when the line starts with `//`, `*` or `#`).
- **Framework event listeners** registered with `Event::listen` in `app/Providers/AppServiceProvider.php`: 
  - `app/Providers/AppServiceProvider.php:108  Event::listen(ScheduledTaskStarting::class, [RecordScheduledTaskRun::class, 'starting']);`
  - `app/Providers/AppServiceProvider.php:109  Event::listen(ScheduledTaskFinished::class, [RecordScheduledTaskRun::class, 'finished']);`
  - `app/Providers/AppServiceProvider.php:110  Event::listen(ScheduledTaskFailed::class, [RecordScheduledTaskRun::class, 'failed']);`
  - `app/Providers/AppServiceProvider.php:111  Event::listen(ScheduledTaskSkipped::class, [RecordScheduledTaskRun::class, 'skipped']);`
  - `app/Providers/AppServiceProvider.php:113  Event::listen(ScheduledBackgroundTaskFinished::class, [RecordScheduledTaskRun::class, 'handleBackgroundFinished']);`
  - `app/Providers/AppServiceProvider.php:158  Event::listen(function (ConnectionEstablished $event) use ($applyGrammar) {`

**`App\Listeners\RecordScheduledTaskRun`** (app/Listeners/RecordScheduledTaskRun.php):

| method | file:lines | raw | Eloq | via | tables written | recorder | verdict |
| --- | --- | --- | --- | --- | --- | --- | --- |
| starting | app/Listeners/RecordScheduledTaskRun.php:61-85 | 2 | 0 | 0 | g2g_platform_task_runs | none | unrecorded-writes |
| finished | app/Listeners/RecordScheduledTaskRun.php:87-96 | 3 | 0 | 0 | g2g_platform_task_runs | none | unrecorded-writes |
| failed | app/Listeners/RecordScheduledTaskRun.php:98-101 | 3 | 0 | 0 | g2g_platform_task_runs | none | unrecorded-writes |
| handleBackgroundFinished | app/Listeners/RecordScheduledTaskRun.php:104-109 | 3 | 0 | 0 | g2g_platform_task_runs | none | unrecorded-writes |
| skipped | app/Listeners/RecordScheduledTaskRun.php:111-141 | 2 | 0 | 0 | g2g_platform_task_runs | none | unrecorded-writes |

Its own docblock (RecordScheduledTaskRun.php) calls `g2g_platform_task_runs` a run ledger written by exactly this one listener: it records that a scheduled command ran, not what the command changed.

## 4. Event-bus projectors and reactors (`app/Services/Events`, run by `events:project` and `events:react`)

These consume `g2g_event` rows and write projections or side effects (`AuditLogProjector` writes `g2g_audit_log`). Per class, the sum over its own public methods:

| class | file | public methods | raw | Eloq | via | tables written | recorder |
| --- | --- | --- | --- | --- | --- | --- | --- |
| AchievementAwarder | app/Services/Events/AchievementAwarder.php | 6 | 5 | 0 | 0 | lms_user_achievement, g2g_event_delivery | none |
| AuditLogProjector | app/Services/Events/AuditLogProjector.php | 4 | 8 | 0 | 0 | g2g_event_delivery, g2g_audit_log | none |
| CapabilityEventDispatcher | app/Services/Events/CapabilityEventDispatcher.php | 1 | 0 | 0 | 24 | capability_course_request_subjects, capability_course_requests, g2g_event_delivery, lms_assignments, s_competency_plan_actions +3 | EventRecorder->record (callee) |
| CapabilityEvidenceProjector | app/Services/Events/CapabilityEvidenceProjector.php | 3 | 6 | 0 | 6 | g2g_event_delivery | none |
| CapabilityGapResponder | app/Services/Events/CapabilityGapResponder.php | 6 | 31 | 0 | 14 | capability_course_request_subjects, capability_course_requests, g2g_event_delivery, lms_assignments, s_competency_development_plans +2 | EventRecorder->record, EventRecorder->record (callee) |
| CertificateIssuer | app/Services/Events/CertificateIssuer.php | 6 | 5 | 0 | 4 | g2g_event_delivery, lms_course_enroll, lms_assignments | EventRecorder->record (callee) |
| GtmWorkflowRunner | app/Services/Events/GtmWorkflowRunner.php | 8 | 5 | 0 | 15 | g2g_event_delivery, gtm_workflow_runs, gtm_workflow_run_steps | GtmAudit::record (callee) |
| LearningAssigner | app/Services/Events/LearningAssigner.php | 7 | 5 | 0 | 4 | lms_assignments, g2g_event_delivery, lms_course_enroll | EventRecorder->record |
| Neo4jProjector | app/Services/Events/Neo4jProjector.php | 22 | 7 | 0 | 0 | g2g_event_delivery | none |
| NotificationDispatcher | app/Services/Events/NotificationDispatcher.php | 13 | 5 | 0 | 4 | g2g_event_delivery, g2g_notification | none |
| OfferLetterFiler | app/Services/Events/OfferLetterFiler.php | 6 | 7 | 0 | 0 | document_library, g2g_event_delivery, talent_onboarding_documents | none |
| OnboardingLauncher | app/Services/Events/OnboardingLauncher.php | 6 | 3 | 0 | 6 | g2g_event_delivery, talent_onboarding_journey_stages, talent_onboarding_tasks, talent_onboarding_journeys | $this->logOnboardingActivity (callee), EventRecorder->record (callee) |
| RemediationRecommender | app/Services/Events/RemediationRecommender.php | 7 | 7 | 0 | 0 | g2g_event_delivery, lms_assignments, suggested_course | EventRecorder->record |
| ReplayRunner | app/Services/Events/ReplayRunner.php | 3 | 4 | 0 | 0 | g2g_event_delivery | none |
| ResumeFiler | app/Services/Events/ResumeFiler.php | 6 | 5 | 0 | 0 | document_library, g2g_event_delivery | none |
| TaskStatusProjector | app/Services/Events/TaskStatusProjector.php | 3 | 4 | 0 | 0 | g2g_event_delivery | none |

## 5. Middleware that writes (global or grouped; runs on every matching request)

| middleware | method | file:lines | raw | Eloq | via | tables written | recorder |
| --- | --- | --- | --- | --- | --- | --- | --- |
| AuditChangeFloor [untracked] | terminate | app/Http/Middleware/AuditChangeFloor.php:26-33 | 0 | 0 | 0 |  | Audit::event (callee) |
| EnforceMenuRights | handle | app/Http/Middleware/EnforceMenuRights.php:26-66 | 0 | 0 | 2 | menu_right_shadow_log | none |
| EnforceMenuRights | terminate | app/Http/Middleware/EnforceMenuRights.php:69-92 | 0 | 0 | 2 | menu_right_shadow_log | none |
| MirrorCrmAssignments | terminate | app/Http/Middleware/MirrorCrmAssignments.php:59-86 | 0 | 0 | 7 | task, task_links | none |
| TouchTokenActivity | handle | app/Http/Middleware/TouchTokenActivity.php:70-75 | 2 | 0 | 0 | personal_access_tokens | none |

The request pipeline already runs global middleware that decide from the path (`EnforceMenuRights`, appended in `bootstrap/app.php`) and a terminable one (`MirrorCrmAssignments`); a capture middleware has precedent. `read in source`.

## 6. Importers

Classes whose file name contains `import` (outside `app/Console/Commands`), per public method:

| class::method | file:lines | raw | Eloq | via | tables written | recorder | verdict |
| --- | --- | --- | --- | --- | --- | --- | --- |
| GeoImporter::run | app/Domain/Geo/GeoImporter.php:31-57 | 6 | 0 | 0 | geo_zones, geo_states, geo_cities, geo_aliases | none | unrecorded-writes |
| ContactImporter::run | app/Domain/Gtm/ContactImporter.php:93-230 | 0 | 2 | 0 | gtm_accounts, gtm_contacts | GtmAudit::record | recorded |
| PortfolioImportService::import | app/Domain/Portfolio/PortfolioImportService.php:23-112 | 0 | 2 | 0 | g2g_product_offers | none | unrecorded-writes |
| AiDeliveryImporter::process | app/Domain/Signals/AiSignals/AiDeliveryImporter.php:34-70 | 0 | 5 | 16 | g2g_ai_deliveries, g2g_signal_scan_log, g2g_signal_import_rejections, g2g_company_opportunities +3 | none | unrecorded-writes |
| AiDeliveryImporter::importOne | app/Domain/Signals/AiSignals/AiDeliveryImporter.php:149-157 | 0 | 4 | 16 | g2g_ai_deliveries, g2g_signal_scan_log, g2g_signal_import_rejections, g2g_company_opportunities +3 | none | unrecorded-writes |
| MarketImporter::import | app/Domain/Signals/Market/MarketImporter.php:56-111 | 0 | 14 | 3 | g2g_signal_scan_log, g2g_signal_import_rejections, g2g_company_opportunities, g2g_opportunity_events +3 | none | unrecorded-writes |
| FrameworkImportController::dryRun | app/Http/Controllers/Api/Competency/FrameworkImportController.php:56-59 | 2 | 0 | 0 | competency, competency_kasba_item | none | unrecorded-writes |
| FrameworkImportController::commitImport | app/Http/Controllers/Api/Competency/FrameworkImportController.php:87-90 | 2 | 0 | 0 | competency, competency_kasba_item | none | unrecorded-writes |
| ContactImportController::import | app/Http/Controllers/Api/Gtm/ContactImportController.php:43-70 | 0 | 0 | 2 | gtm_accounts, gtm_contacts | GtmAudit::record (callee) | delegated |
| MarketImportController::import | app/Http/Controllers/Api/Signals/MarketImportController.php:36-87 | 0 | 0 | 14 | g2g_signal_scan_log, g2g_signal_import_rejections, g2g_company_opportunities, g2g_opportunity_events +1 | none | unrecorded-writes |
| UserImportController [modified]::importUsers | app/Http/Controllers/Api/UserImportController.php:31-175 | 1 | 0 | 0 | tbluser | Audit::event, EventRecorder->record (callee) | recorded |
| ImportController::customParseImport | app/Http/Controllers/Import/ImportController.php:29-102 | 2 | 0 | 0 | result_personalize_marks | none | unrecorded-writes |
| ImportController::matchFields | app/Http/Controllers/Import/ImportController.php:104-116 | 3 | 0 | 0 | csv_data | none | unrecorded-writes |
| ImportController::parseImport | app/Http/Controllers/Import/ImportController.php:118-213 | 1 | 0 | 0 | csv_data | none | unrecorded-writes |
| ImportController::processImport | app/Http/Controllers/Import/ImportController.php:215-708 | 15 | 0 | 0 | fees_receipt, tblstudent_enrollment | none | unrecorded-writes |

Mutating ROUTES whose controller, method or path says import / bulk / upload / excel / csv (97; each is also in `route-universe-dev.json`):

| methods | uri | action | raw | Eloq | via | tables | verdict |
| --- | --- | --- | --- | --- | --- | --- | --- |
| POST | `api/competency/approvals/bulk-approve` | Api\Competency\ApprovalController@bulkApprove | 2 | 0 | 0 | s_competency_approvals | recorded |
| POST | `api/competency/mapping-reviews/bulk-approve` | Api\Competency\MappingReviewController@bulkApprove | 1 | 0 | 0 |  | recorded |
| POST | `api/competency/certifications/bulk` | Api\Competency\CertificationController@bulk | 2 | 0 | 0 | s_competency_certifications | recorded |
| POST | `api/leave/requests/bulk-decision` | Api\Leave\LeaveRequestApiController@bulkDecision | 1 | 0 | 4 | hrms_emp_leaves | recorded |
| POST | `api/lmsAssignment/bulkUpdateStatus` | lms\assignment\assignmentController@bulkUpdateStatus | 0 | 1 | 0 |  | recorded |
| POST | `api/lmsAssignment/import` | lms\assignment\assignmentController@import | 1 | 0 | 2 | lms_assignments | unrecorded-writes |
| POST | `api/lmsAssignment/bulkReview` | lms\assignment\assignmentController@bulkReview | 1 | 0 | 3 | lms_assignments | unrecorded-writes |
| POST | `api/lms/governance/users/import` | Api\LmsGovernanceController@importUsers | 1 | 0 | 2 | tbluser | recorded |
| POST | `api/lms/simulations/assets` | Api\LmsSimulationController@uploadAsset | 0 | 0 | 2 |  | unrecorded-writes |
| POST | `api/lms/courses/bulk` | Api\LmsCourseController@bulk | 0 | 3 | 0 | sub_std_map | unrecorded-writes |
| POST | `api/lms/learning/content/upload` | Api\LmsLearningController@uploadContent | 0 | 0 | 0 |  | no-writes-found |
| POST | `api/employees-management/bulk-center` | HRMS\EmployeeDirectoryController@bulkCenter | 2 | 0 | 0 | tbluser, s_mobility_transfers | recorded |
| POST | `api/skill_library/competency-import` | libraries\skillLibraryController@competencyLibraryImport | 2 | 0 | 0 | s_users_skills, s_competency_activity_log | recorded |
| POST | `api/task-management/bulk-tasks/import` | front_desk\BulkTaskController@import | 1 | 1 | 0 | task_management_project_tasks, task | unrecorded-writes |
| POST | `api/task-management/workspace/bulk/reassign` | Api\TaskManagement\TaskBulkActionController@reassign | 1 | 0 | 0 | task | recorded |
| POST | `api/task-management/workspace/bulk/approve` | Api\TaskManagement\WorkspaceController@bulkApprove | 1 | 0 | 2 | task | recorded |
| DELETE | `api/task-management/workspace/bulk` | Api\TaskManagement\TaskBulkActionController@bulkDelete | 1 | 0 | 0 | task | recorded |
| POST | `api/task-management/deadline-extensions/bulk-decision` | Api\TaskManagement\DeadlineExtensionController@bulkDecide | 0 | 0 | 2 |  | delegated |
| POST | `api/task-management/calendar/import` | Api\TaskManagement\CalendarController@importIcs | 0 | 0 | 1 |  | unrecorded-writes |
| POST | `api/user-journey-logs/bulk` | Api\UserJourneyLogController@storeBulk | 0 | 1 | 0 | tbl_user_journey_logs | recorded |
| POST | `api/account/documents/{id}/versions` | Documents\DocumentLibraryController@uploadVersion | 3 | 0 | 0 | document_library, document_library_history | recorded |
| POST | `api/import-users` | Api\UserImportController@importUsers | 1 | 0 | 0 | tbluser | recorded |
| POST | `api/excel-agent/credentials` | Api\ExcelAutomationAgentController@saveCredentials | 4 | 0 | 0 | institute_google_credentials, excel_templates | unrecorded-writes |
| POST | `api/excel-agent/test-connection` | Api\ExcelAutomationAgentController@testConnection | 0 | 0 | 0 |  | no-writes-found |
| POST | `api/excel-agent/upload` | Api\ExcelAutomationAgentController@upload | 1 | 0 | 0 | agentic_agent_runs | unrecorded-writes |
| POST | `api/bulk-task/import` | front_desk\BulkTaskController@import | 1 | 1 | 0 | task_management_project_tasks, task | unrecorded-writes |
| POST | `api/performance/reviews/bulk` | Api\Performance\PerformanceReviewController@bulk | 0 | 1 | 0 | s_performance_reviews | recorded |
| POST | `api/performance/appraisals/bulk` | Api\Performance\PerformanceAppraisalController@bulk | 0 | 1 | 0 | s_performance_appraisals | recorded |
| POST | `api/performance/compensation/bulk` | Api\Performance\PerformanceCompensationController@bulk | 0 | 1 | 0 | s_performance_compensation_revisions | recorded |
| POST | `api/performance/bonus/bulk` | Api\Performance\PerformanceBonusController@bulk | 0 | 1 | 0 | s_performance_bonus_awards | recorded |
| POST | `api/onboarding/tasks/bulk` | Api\Onboarding\OnboardingTaskController@bulk | 0 | 3 | 0 | talent_onboarding_tasks | recorded |
| POST | `api/offboarding/cases/{id}/documents/{docId}/upload` | Api\Offboarding\OffboardingController@uploadDocument | 0 | 1 | 0 | talent_offboarding_cases | unrecorded-writes |
| POST | `api/reporting-line/bulk` | Api\Org\ReportingLineController@bulkAssign | 1 | 0 | 0 | tbluser | recorded |
| POST | `api/competency/framework-import/dry-run` | Api\Competency\FrameworkImportController@dryRun | 2 | 0 | 0 | competency, competency_kasba_item | unrecorded-writes |
| POST | `api/competency/framework-import/commit` | Api\Competency\FrameworkImportController@commitImport | 2 | 0 | 0 | competency, competency_kasba_item | unrecorded-writes |
| POST | `api/competency-library/competency-import` | Api\Competency\CompetencyLibraryCrudController@import | 1 | 0 | 0 | competency | unrecorded-writes |
| POST | `api/signals/market/import` | Api\Signals\MarketImportController@import | 0 | 0 | 14 |  | unrecorded-writes |
| POST | `api/signals/ingestion/upload` | Api\Signals\IngestionController@upload | 0 | 1 | 2 | g2g_ingestion_sources | unrecorded-writes |
| POST | `api/signals/ingestion/ai-signals/{provider}/files/{deliveryId}/import` | Api\Signals\AiSignalConnectorController@confirmPreview | 0 | 0 | 2 |  | unrecorded-writes |
| POST | `api/portfolio/import` | Api\Portfolio\PortfolioController@import | 0 | 0 | 7 |  | unrecorded-writes |

## 7. Database triggers and trigger mentions (`CREATE TRIGGER` and the like, in `database/migrations`, `app`, `routes`)

- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:28  * `SHOW CREATE TRIGGER` / `mysqldump --triggers --no-data --no-create-info``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:35  /** @var array<string, string> trigger name => exact CREATE TRIGGER statement (no DEFINER clause) */`
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:37  'g2g_kg_agentic_agents_ai' => 'CREATE  TRIGGER `g2g_kg_agentic_agents_ai` AFTER INSERT ON `agentic_agents``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:45  'g2g_kg_agentic_agents_au' => 'CREATE  TRIGGER `g2g_kg_agentic_agents_au` AFTER UPDATE ON `agentic_agents``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:53  'g2g_kg_agentic_agents_ad' => 'CREATE  TRIGGER `g2g_kg_agentic_agents_ad` AFTER DELETE ON `agentic_agents``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:61  'g2g_kg_competency_ai' => 'CREATE  TRIGGER `g2g_kg_competency_ai` AFTER INSERT ON `competency``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:69  'g2g_kg_competency_au' => 'CREATE  TRIGGER `g2g_kg_competency_au` AFTER UPDATE ON `competency``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:77  'g2g_kg_competency_ad' => 'CREATE  TRIGGER `g2g_kg_competency_ad` AFTER DELETE ON `competency``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:85  'g2g_kg_competency_kasba_item_ai' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_item_ai` AFTER INSERT ON `competency_kasba_item``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:93  'g2g_kg_competency_kasba_item_au' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_item_au` AFTER UPDATE ON `competency_kasba_item``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:101  'g2g_kg_competency_kasba_item_ad' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_item_ad` AFTER DELETE ON `competency_kasba_item``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:109  'g2g_kg_competency_kasba_rating_ai' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_rating_ai` AFTER INSERT ON `competency_kasba_rating``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:117  'g2g_kg_competency_kasba_rating_au' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_rating_au` AFTER UPDATE ON `competency_kasba_rating``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:125  'g2g_kg_competency_kasba_rating_ad' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_rating_ad` AFTER DELETE ON `competency_kasba_rating``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:133  'g2g_kg_competency_proficiency_levels_ai' => 'CREATE  TRIGGER `g2g_kg_competency_proficiency_levels_ai` AFTER INSERT ON `competency_profic`
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:141  'g2g_kg_competency_proficiency_levels_au' => 'CREATE  TRIGGER `g2g_kg_competency_proficiency_levels_au` AFTER UPDATE ON `competency_profic`
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:149  'g2g_kg_competency_proficiency_levels_ad' => 'CREATE  TRIGGER `g2g_kg_competency_proficiency_levels_ad` AFTER DELETE ON `competency_profic`
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:157  'g2g_kg_course_competency_map_ai' => 'CREATE  TRIGGER `g2g_kg_course_competency_map_ai` AFTER INSERT ON `course_competency_map``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:165  'g2g_kg_course_competency_map_au' => 'CREATE  TRIGGER `g2g_kg_course_competency_map_au` AFTER UPDATE ON `course_competency_map``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:173  'g2g_kg_course_competency_map_ad' => 'CREATE  TRIGGER `g2g_kg_course_competency_map_ad` AFTER DELETE ON `course_competency_map``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:181  'g2g_kg_crm_campaigns_ai' => 'CREATE  TRIGGER `g2g_kg_crm_campaigns_ai` AFTER INSERT ON `crm_campaigns``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:189  'g2g_kg_crm_campaigns_au' => 'CREATE  TRIGGER `g2g_kg_crm_campaigns_au` AFTER UPDATE ON `crm_campaigns``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:197  'g2g_kg_crm_campaigns_ad' => 'CREATE  TRIGGER `g2g_kg_crm_campaigns_ad` AFTER DELETE ON `crm_campaigns``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:205  'g2g_kg_crm_contacts_ai' => 'CREATE  TRIGGER `g2g_kg_crm_contacts_ai` AFTER INSERT ON `crm_contacts``
- `database/migrations/2026_12_04_000000_codify_g2g_graph_outbox_schema.php:213  'g2g_kg_crm_contacts_au' => 'CREATE  TRIGGER `g2g_kg_crm_contacts_au` AFTER UPDATE ON `crm_contacts``

`read in source`: the migration above and the comment in `routes/console.php` describe triggers that feed `g2g_graph_outbox` (capture by trigger already exists in this database for the knowledge graph). Nothing here says whether any trigger exists on the audit tables; that is a database question (track P1-A), `unverified` here.

## 8. Mutating routes with no middleware gate AND no identity lookup in the method (public or system callers)

30 of 1486 mutating routes. These are the writes that have no actor to name. First 25:

| methods | uri | action | write sites | tables | verdict |
| --- | --- | --- | --- | --- | --- |
| POST | `api/careers/{slug}/postings/{id}/apply` | talent\CareersController@apply | 4 | talent_job_applications, talent_candidates | unrecorded-writes |
| POST | `api/offer-response/{token}` | talent\OfferResponseController@respond | 9 |  | unrecorded-writes |
| POST | `api/candidate-assessment/{token}/answer` | talent\CandidateAssessmentResponseController@saveAnswer | 3 | competency_assessment_response, competency_assessment_attempt, talent_candidate_assessments | unrecorded-writes |
| POST | `api/candidate-assessment/{token}/submit` | talent\CandidateAssessmentResponseController@submit | 8 | talent_candidate_assessments, competency_assessment_attempt, competency_assessment_response | delegated |
| POST | `api/send-otp` | signupOtpController@sendOtp | 0 |  | no-writes-found |
| POST | `api/verify-otp` | signupOtpController@verifyOtp | 1 |  | unrecorded-writes |
| PUT\|PATCH | `api/skills/{skill}` | Api\skillcontroller@update | 1 | s_users_skills | unrecorded-writes |
| POST | `api/auth/set-password` | Api\Auth\PasswordController@setPassword | 4 | tbluser, personal_access_tokens | unrecorded-writes |
| POST | `api/auth/forgot-password` | Api\Auth\PasswordController@forgot | 2 |  | unrecorded-writes |
| POST | `api/nango/google/check-connection` | NangoController@checkConnection | 0 |  | no-writes-found |
| POST | `api/nango/google/oauth-url` | NangoController@getOauthUrl | 0 |  | no-writes-found |
| POST | `api/task/resync-google-calendar` | front_desk\taskController@resyncTaskToGoogleCalendar | 0 |  | method-missing |
| POST | `api/signals/webhooks/whatsapp/{id}` | Api\Signals\WhatsAppWebhookController@receive | 0 |  | no-writes-found |
| POST | `api/signals/webhooks/newsletter/{id}/{token}` | Api\Signals\NewsletterWebhookController@receive | 0 |  | no-writes-found |
| POST | `api/signals/ai-delivery` | Api\Signals\AiDeliveryController@receive | 4 |  | unrecorded-writes |
| POST | `api/gtm/inbound` | Api\Gtm\InboundController@webhook | 18 |  | delegated |
| POST | `api/crm/inbound` | Api\Crm\InboundController@webhook | 8 |  | delegated |
| POST | `api/public/lead-capture/{publicKey}` | Api\Crm\PublicLeadCaptureController@submit | 3 | crm_lead_capture_settings | delegated |
| POST | `api/whatsapp/webhook` | Api\WhatsappWebhookController@receive | 1 |  | unrecorded-writes |
| POST | `skill_dashboard` | dashboards\SkillDashboardController@store | 0 |  | method-missing |
| PUT\|PATCH | `skill_dashboard/{skill_dashboard}` | dashboards\SkillDashboardController@update | 0 |  | method-missing |
| DELETE | `skill_dashboard/{skill_dashboard}` | dashboards\SkillDashboardController@destroy | 0 |  | method-missing |
| POST | `user_login` | auth\authController@user_login | 1 | tbluser | unrecorded-writes |
| POST | `forget-password` | auth\ForgotPasswordController@submitForgetPasswordForm | 2 | password_reset_tokens | unrecorded-writes |
| POST | `reset-password` | auth\ForgotPasswordController@submitResetPasswordForm | 3 | password_reset_tokens, tbluser | unrecorded-writes |

## 9. What this file cannot say

- Commands built by closures (`Artisan::command`) other than `inspire`, jobs dispatched by string, listeners discovered by Laravel's naming convention (`handle...` methods) beyond the one class in `app/Listeners`, and anything outside `app/` (packages, `database/seeders`, `scripts`) are not read.
- A scheduled name that is not in section 1a may exist under a framework command (for example `schedule:*`); it is listed as missing there.
- `recorder: none` means no primitive from the brief's list and no direct insert into the audit tables were found within one level; some commands record through their own tables (see `tables written`).
