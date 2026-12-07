# G2G Knowledge Graph — Architecture & SQL-to-Neo4j Data Model

> **Status**: Phase 2 Documented Model (verified against live `hp_erp` MySQL schema and `dev.triz.co.in:7687` Neo4j 4.4.40 instance on 2026-12-03).  
> **Scope**: G2G Backend (`C:\xampp\htdocs\hp_erp`) and G2G Frontend (`C:\g2gv0`).

---

## 1. Verified Neo4j Environment & Connection Routing

G2G and K12 LMS+PAL run on **two completely separate Neo4j Community 4.4.40 instances** on `dev.triz.co.in` with distinct HTTP Browser ports, distinct Bolt ports, and distinct data directories:

| Environment | Browser HTTP URL | Verified Bolt Endpoint | Neo4j Database | Data Directory | Contents Verified (2026-12-03) |
|---|---|---|---|---|---|
| **G2G (`hp_erp`)** | `http://dev.triz.co.in:7474/browser/preview/` | `bolt://dev.triz.co.in:7687` (`neo4j://dev.triz.co.in:7687`) | `neo4j` (`online`, `default: true`; note `development-erp-new` is `offline`) | `/var/lib/neo4j/data` | **153,983** total nodes, **30,595,209** rels; includes **124,266 `:G2gNode`** records |
| **K12 / LMS+PAL (`next_lms_erp`)** | `http://dev.triz.co.in:7475/browser/preview/` | `bolt://dev.triz.co.in:7688` (`neo4j://dev.triz.co.in:7688`) | `neo4j` (`online`, `default: true`) | `data` | **1,558,809** total nodes, **3,743,920** rels; **0 `:G2gNode`**, **0 `:CrmLead`**, **192,299 `:Student`** |

### Isolation Guarantees

1. **`hp_erp` connects exclusively to `bolt://dev.triz.co.in:7687` (database `neo4j`)**, matching Browser port `7474`. It must **never** target `:7688` (K12).
2. **Legacy non-`:G2gNode` records on `:7687`**: Port `:7687` also retains pre-existing non-`:G2gNode` nodes (`:Content` 13,697, `:Ability` 2,497, `:Skill` 5,641, `:Knowledge` 2,254, `:Misconception` 3,662, `:Student` 129, and ~30.4M `:OFFERS` edges). Therefore:
   - Every G2G node **MUST** carry the `:G2gNode` label alongside its domain label (e.g., `:Person:G2gNode`, `:JobRole:G2gNode`) and a deterministic `uid` (`g2g:<Label>:<sub_institute_id>:[<type>:]<pk>`).
   - Every G2G read, sync, constraint/index, and `DETACH DELETE` **MUST** match `:G2gNode` (and `sub_institute_id`) so legacy non-`:G2gNode` records on `:7687` are never touched or leaked.
3. **Environment Configuration Recommendations (`hp_erp`)**:
   - Store all Neo4j connection settings in `config/neo4j.php` (never call `env()` directly inside `Neo4jService`, which breaks under `php artisan config:cache`).
   - Required `.env` variables:
     - `NEO4J_URI=bolt://dev.triz.co.in:7687`
     - `NEO4J_DATABASE=neo4j`
     - `NEO4J_USERNAME=` (from environment only; never hardcoded)
     - `NEO4J_PASSWORD=` (from environment only; never hardcoded)
     - `G2G_GRAPH_SYNC_ENABLED=true`
     - `G2G_GRAPH_EXPECTED_PORT=7687` (safety guard in `Neo4jService` / sync commands to abort if pointed at K12 port `7688`).

---

## 2. Architecture Overview

```
SQL Writes (Controllers, Imports, Commands, Raw SQL)
   │
   ▼  (144 AFTER INSERT/UPDATE/DELETE triggers: g2g_kg_* when @g2g_graph_sync_off = 0)
g2g_graph_outbox (MySQL transactional outbox)
   │
   ▼  (g2g:graph-drain via scheduler + optional watch/queue worker; FOR UPDATE SKIP LOCKED)
G2gGraphProjector (re-reads current SQL row by source_table + record_id)
   │
   ▼  (Idempotent MERGE / DETACH DELETE on :G2gNode {uid} over Bolt :7687)
Neo4j G2G Graph (:G2gNode + Domain Labels + Typed Relationships)
   │
   ├──► Centralized Graph Explorer (/ai/knowledge-graph -> GraphBrowserController)
   ├──► Decentralized Module Graphs (AI Stack tab + Domain Panels -> GraphBrowserController)
   └──► Graph Intelligence Foundation (Gap/Learning Lineage, Org Impact, CRM Lineage)
```

### Unification with `g2g_event` / `Neo4jProjector`

- `App\Services\Events\Neo4jProjector` currently projects 21 `g2g_event` types using bare keys (`{orgId}`, `{deptId}`, `{jobRoleId}`, `{personId}`) without `:G2gNode`, `uid`, or `sub_institute_id`.
- In Phase 3, `Neo4jProjector` will be unified onto `G2gGraphProjector` (or delegate to `G2gGraphProjector::syncRecord($table, $id)`), eliminating non-`:G2gNode` drift while keeping `g2g_event` audit/reactor semantics intact.

---

## 3. Graph Identity, Tenant Scope & Delete Rules

1. **Primary Identity (`uid`)**:
   - Standard entities: `g2g:<Label>:<sub_institute_id>:<pk>` (e.g., `g2g:Person:3:7`, `g2g:Organization:1:1`).
   - Composite-type KASBA entities (`KasbaItem`): `g2g:KasbaItem:<sub_institute_id>:<kasbaType>:<pk>` (because `s_users_skills`, `s_user_knowledge`, `s_user_ability`, `s_user_attitude`, and `s_user_behaviour` are five separate auto-increment PK spaces that collide on numeric ID).
   - `school_setup` (no `sub_institute_id` column): `sub_institute_id` on node = `school_setup.id`, `uid = g2g:Organization:<id>:<id>`.
   - `s_mobility_talent_pool_members` (no `sub_institute_id` column): tenant resolved via parent `s_mobility_talent_pools.sub_institute_id`.
2. **Required Base Properties on Every `:G2gNode`**:
   - `uid` (`string`, UNIQUE via `g2g_node_uid_unique`)
   - `sub_institute_id` (`integer`, indexed via `g2g_node_tenant_idx`)
   - `source_table` (`string`, indexed with `source_pk` via `g2g_node_source_idx`)
   - `source_pk` (`integer`)
3. **Update & Delete Behavior**:
   - **INSERT / UPDATE (active row)**: Re-read row from SQL; `MERGE (n:G2gNode:<Label> {uid: $uid}) SET n += $props`; full-replace or upsert outgoing FK relationships where authoritative.
   - **Soft Delete (`deleted_at IS NOT NULL`) or Hard `DELETE`**:
     - Node tables: `MATCH (n:G2gNode {source_table: $table, source_pk: $pk}) DETACH DELETE n` (also deletes `:G2gNode` relationships cleanly; never touches non-`:G2gNode` nodes).
     - Edge-only / join tables: `MATCH (:G2gNode)-[r {source_table: $table, source_pk: $pk}]->(:G2gNode) DELETE r` (plus `jobrole_competency_map` / `course_competency_map` / `jobrole_task_competency_map` reconciliation).
   - **Sensitive Data Exclusion**: Never project `password`, `plain_password`, `otp`, `fcm_token`, `login_ip`, `account_no`, `ifsc_code`, `pan_no`, `aadhar_no`, `pf_no`, `esic_no`, `uan_no`, `endpoint_headers`, or `system_prompt` secrets to Neo4j.

---

## 4. Documented Node Entities (34 Core `:G2gNode` Labels + 2 Planned Extensions)

### 4.1 Organizational Management Module

| # | SQL Table | PK | Neo4j Labels | `uid` Pattern | Tenant Scope | Required Properties & Types | Update / Delete |
|---|---|---|---|---|---|---|---|
| 1 | `school_setup` | `id` | `:Organization:G2gNode` | `g2g:Organization:{id}:{id}` | `id` as `sub_institute_id` | `orgId:int`, `name:string`, `legalName:string`, `schoolName:string`, `shortCode:string`, `industry:string`, `instituteType:string`, `organizationType:string`, `contactEmail:string`, `website:string` (enriched from `org_details` 1:1) | Upsert on `school_setup` or `org_details` change; `DETACH DELETE` on soft/hard delete |
| 2 | `org_details` | `id` | Enriches `:Organization:G2gNode` | `g2g:Organization:{sub_institute_id}:{sub_institute_id}` | `sub_institute_id` | `legalName:string`, `organizationType:string`, `industry:string`, `website:string`, `contactEmail:string` | Re-projects parent `:Organization:G2gNode` |
| 3 | `hrms_departments` | `id` | `:Department:G2gNode` | `g2g:Department:{sub_institute_id}:{id}` | `sub_institute_id` | `deptId:int`, `name:string`, `code:string`, `status:string`, `parentId:int` | Re-links `BELONGS_TO_ORG`, `HAS_PARENT`, `HEADED_BY`; `DETACH DELETE` on `deleted_at`/delete |
| 4 | `tbluser` | `id` | `:Person:G2gNode` | `g2g:Person:{sub_institute_id}:{id}` | `sub_institute_id` | `personId:int`, `name:string`, `email:string`, `employeeNo:string`, `status:int`, `joinedDate:string` | Re-links `BELONGS_TO_ORG`, `WORKS_IN`, `HOLDS_JOBROLE`, `REPORTS_TO`, `HAS_PROFILE`; `DETACH DELETE` on `deleted_at`/delete |
| 5 | `tbluserprofilemaster` | `id` | `:RoleProfile:G2gNode` | `g2g:RoleProfile:{sub_institute_id}:{id}` | `sub_institute_id` | `profileId:int`, `name:string`, `roleKey:string`, `dataScope:string`, `status:int` | `DETACH DELETE` on `deleted_at`/delete |
| 6 *(Ext)* | `org_locations` | `id` | `:Location:G2gNode` | `g2g:Location:{sub_institute_id}:{id}` | `sub_institute_id` | `locationId:int`, `name:string`, `code:string`, `city:string`, `state:string`, `status:int` | Planned Phase 3 addition (`LOCATED_AT` from `Department`/`Person`) |

### 4.2 Capability Intelligence Module

| # | SQL Table | PK | Neo4j Labels | `uid` Pattern | Tenant Scope | Required Properties & Types | Update / Delete |
|---|---|---|---|---|---|---|---|
| 7 | `s_user_jobrole` | `id` | `:JobRole:G2gNode` | `g2g:JobRole:{sub_institute_id}:{id}` | `sub_institute_id` | `jobRoleId:int`, `title:string`, `category:string`, `jobLevel:string`, `status:string`, `catalogueJobRoleId:int`, `performance_expectation:string`, `description:string` | Re-links `BELONGS_TO_ORG`, `IS_IN_DEPT`; `DETACH DELETE` on `deleted_at`/delete |
| 8 | `s_user_jobrole_task` | `id` | `:JobRoleTask:G2gNode` | `g2g:JobRoleTask:{sub_institute_id}:{id}` | `sub_institute_id` | `taskId:int`, `title:string`, `taskType:string`, `criticalWorkFunction:string`, `catalogueTaskId:int`, `source:string` (`'tenant'`) | Re-links `HAS_TASK` from `JobRole`; `DETACH DELETE` on `deleted_at`/delete |
| 9 | `s_competency_frameworks` | `id` | `:Framework:G2gNode` | `g2g:Framework:{sub_institute_id}:{id}` | `sub_institute_id` | `frameworkId:int`, `name:string`, `version:string`, `status:string` | Re-links `FOR_JOBROLE`, `FOR_DEPARTMENT`; `DETACH DELETE` on `deleted_at`/delete |
| 10 | `competency` | `id` | `:Competency:G2gNode` | `g2g:Competency:{sub_institute_id}:{id}` | `sub_institute_id` | `competencyId:int`, `code:string`, `name:string`, `competencyType:string`, `criticality:string`, `status:string`, `approveStatus:string`, `version:int` | `DETACH DELETE` on `deleted_at`/delete |
| 11 | `s_users_skills` | `id` | `:KasbaItem:G2gNode` | `g2g:KasbaItem:{sub_institute_id}:skill:{id}` | `sub_institute_id` | `kasbaType:'skill'`, `itemId:int`, `title:string`, `category:string`, `subCategory:string`, `status:string` | `DETACH DELETE` on `deleted_at`/delete |
| 12 | `s_user_knowledge` | `id` | `:KasbaItem:G2gNode` | `g2g:KasbaItem:{sub_institute_id}:knowledge:{id}` | `sub_institute_id` | `kasbaType:'knowledge'`, `itemId:int`, `title:string`, `category:string`, `subCategory:string` | `DETACH DELETE` on `deleted_at`/delete |
| 13 | `s_user_ability` | `id` | `:KasbaItem:G2gNode` | `g2g:KasbaItem:{sub_institute_id}:ability:{id}` | `sub_institute_id` | `kasbaType:'ability'`, `itemId:int`, `title:string`, `category:string`, `subCategory:string` | `DETACH DELETE` on `deleted_at`/delete |
| 14 | `s_user_attitude` | `id` | `:KasbaItem:G2gNode` | `g2g:KasbaItem:{sub_institute_id}:attitude:{id}` | `sub_institute_id` | `kasbaType:'attitude'`, `itemId:int`, `title:string`, `category:string`, `subCategory:string` | `DETACH DELETE` on `deleted_at`/delete |
| 15 | `s_user_behaviour` | `id` | `:KasbaItem:G2gNode` | `g2g:KasbaItem:{sub_institute_id}:behaviour:{id}` | `sub_institute_id` | `kasbaType:'behaviour'`, `itemId:int`, `title:string`, `category:string`, `subCategory:string` | `DETACH DELETE` on `deleted_at`/delete |
| 16 | `competency_proficiency_levels` | `id` | `:ProficiencyLevel:G2gNode` | `g2g:ProficiencyLevel:{sub_institute_id}:{id}` | `sub_institute_id` | `levelId:int`, `competencyId:int`, `level:int`, `descriptor:string`, `indicators:string` | Linked via `HAS_PROFICIENCY_LEVEL`; deleted if blank or row deleted |

### 4.3 Talent Management Module

| # | SQL Table | PK | Neo4j Labels | `uid` Pattern | Tenant Scope | Required Properties & Types | Update / Delete |
|---|---|---|---|---|---|---|---|
| 17 | `talent_job_postings` | `id` | `:JobPosting:G2gNode` | `g2g:JobPosting:{sub_institute_id}:{id}` | `sub_institute_id` | `postingId:int`, `title:string`, `employmentType:string`, `workMode:string`, `priorityLevel:string`, `positions:int`, `status:string` | Re-links `IN_DEPARTMENT`, `FOR_JOBROLE`; `DETACH DELETE` on `deleted_at`/delete |
| 18 | `talent_job_applications` | `id` | `:JobApplication:G2gNode` | `g2g:JobApplication:{sub_institute_id}:{id}` | `sub_institute_id` | `applicationId:int`, `candidateName:string`, `status:string`, `appliedDate:string` | Re-links `APPLIED_FOR` -> `JobPosting`; `DETACH DELETE` on `deleted_at`/delete |
| 19 | `talent_offers` | `id` | `:Offer:G2gNode` | `g2g:Offer:{sub_institute_id}:{id}` | `sub_institute_id` | `offerId:int`, `position:string`, `status:string`, `startDate:string` | Re-links `FOR_APPLICATION` -> `JobApplication`; `DETACH DELETE` on delete |
| 20 | `s_performance_goals` | `id` | `:Goal:G2gNode` | `g2g:Goal:{sub_institute_id}:{id}` | `sub_institute_id` | `goalId:int`, `title:string`, `category:string`, `status:string`, `progress:int` | Re-links `HAS_GOAL` (from `Person`), `TARGETS` (to `Competency`); `DETACH DELETE` on `deleted_at`/delete |
| 21 | `s_performance_reviews` | `id` | `:PerformanceReview:G2gNode` | `g2g:PerformanceReview:{sub_institute_id}:{id}` | `sub_institute_id` | `reviewId:int`, `stage:string`, `status:string`, `overallRating:float` | Re-links `REVIEWED` (from `Person`), `REVIEWED_BY` (to `Person`); `DETACH DELETE` on `deleted_at`/delete |
| 22 | `s_mobility_talent_pools` | `id` | `:TalentPool:G2gNode` | `g2g:TalentPool:{sub_institute_id}:{id}` | `sub_institute_id` | `poolId:int`, `name:string`, `status:string` | `DETACH DELETE` on `deleted_at`/delete |
| 23 *(Ext)* | `s_competency_certifications` | `id` | `:Certification:G2gNode` | `g2g:Certification:{sub_institute_id}:{id}` | `sub_institute_id` | `certificationId:int`, `name:string`, `status:string`, `expiryDate:string` | Planned Phase 3 (`HOLDS_CERTIFICATION`, `CERTIFIES_COMPETENCY`) |

### 4.4 LMS & Training Module

| # | SQL Table | PK | Neo4j Labels | `uid` Pattern | Tenant Scope | Required Properties & Types | Update / Delete |
|---|---|---|---|---|---|---|---|
| 24 | `sub_std_map` | `id` | `:Course:G2gNode` | `g2g:Course:{sub_institute_id}:{id}` | `sub_institute_id` | `courseId:int`, `name:string`, `subjectCode:string`, `subjectCategory:string`, `status:int` | Re-links `FOR_DEPARTMENT`; `DETACH DELETE` on `deleted_at`/delete |
| 25 | `lms_virtual_classroom` | `id` | `:Training:G2gNode` | `g2g:Training:{sub_institute_id}:{id}` | `sub_institute_id` | `sessionId:int`, `roomName:string`, `sessionType:string`, `eventDate:string`, `status:string` | Re-links `FOR_COURSE` / `DEVELOPED`; `DETACH DELETE` on `deleted_at`/delete |

### 4.5 HRIT & Task Management Modules

| # | SQL Table | PK | Neo4j Labels | `uid` Pattern | Tenant Scope | Required Properties & Types | Update / Delete |
|---|---|---|---|---|---|---|---|
| 26 | `hrms_emp_leaves` | `id` | `:LeaveRequest:G2gNode` | `g2g:LeaveRequest:{sub_institute_id}:{id}` | `sub_institute_id` | `leaveId:int`, `fromDate:string`, `toDate:string`, `days:float`, `status:string` | Re-links `REQUESTED_LEAVE`, `IN_DEPARTMENT`; `DETACH DELETE` on `deleted_at`/delete |
| 27 | `task` | `id` | `:Task:G2gNode` | `g2g:Task:{sub_institute_id}:{id}` | `sub_institute_id` | `taskId:int`, `title:string`, `taskType:string`, `status:string`, `approveStatus:string`, `taskDate:string` | Re-links `ASSIGNED_TASK`, `CREATED_TASK`, `EXECUTES_TASK`; `DETACH DELETE` on `deleted_at`/delete |

### 4.6 Sales, Marketing & GTM Intelligence Module

| # | SQL Table | PK | Neo4j Labels | `uid` Pattern | Tenant Scope | Required Properties & Types | Update / Delete |
|---|---|---|---|---|---|---|---|
| 28 | `crm_organizations` | `id` | `:CrmOrganization:G2gNode` | `g2g:CrmOrganization:{sub_institute_id}:{id}` | `sub_institute_id` | `crmOrgId:int`, `name:string`, `accountType:string`, `industry:string`, `rating:string` | Re-links `OWNED_BY`; `DETACH DELETE` on `deleted_at`/delete |
| 29 | `crm_contacts` | `id` | `:CrmContact:G2gNode` | `g2g:CrmContact:{sub_institute_id}:{id}` | `sub_institute_id` | `contactId:int`, `name:string`, `title:string`, `isPrimary:bool`, `consentStatus:string` | Re-links `WORKS_FOR`, `REPORTS_TO`; `DETACH DELETE` on `deleted_at`/delete |
| 30 | `crm_campaigns` | `id` | `:CrmCampaign:G2gNode` | `g2g:CrmCampaign:{sub_institute_id}:{id}` | `sub_institute_id` | `campaignId:int`, `name:string`, `campaignType:string`, `campaignStatus:string` | Re-links `OWNED_BY`; `DETACH DELETE` on `deleted_at`/delete |
| 31 | `crm_leads` | `id` | `:CrmLead:G2gNode` | `g2g:CrmLead:{sub_institute_id}:{id}` | `sub_institute_id` | `leadId:int`, `name:string`, `company:string`, `leadScore:int`, `leadStatus:string`, `lifecycleStatus:string` | Re-links `OWNED_BY`, `FROM_CAMPAIGN`, `CONVERTED_TO_*`; `DETACH DELETE` on `deleted_at`/delete |
| 32 | `crm_opportunities` | `id` | `:CrmOpportunity:G2gNode` | `g2g:CrmOpportunity:{sub_institute_id}:{id}` | `sub_institute_id` | `opportunityId:int`, `name:string`, `salesStage:string`, `amount:float`, `currency:string`, `closingDate:string` | Re-links `FOR_ACCOUNT`, `FROM_CAMPAIGN`, `OWNED_BY`; `DETACH DELETE` on `deleted_at`/delete |
| 33 | `crm_quotes` | `id` | `:CrmQuote:G2gNode` | `g2g:CrmQuote:{sub_institute_id}:{id}` | `sub_institute_id` | `quoteId:int`, `quoteNo:string`, `subject:string`, `quoteStage:string`, `total:float` | Re-links `FOR_ACCOUNT`, `QUOTED_FOR`; `DETACH DELETE` on `deleted_at`/delete |
| 34 | `crm_sales_orders` | `id` | `:CrmSalesOrder:G2gNode` | `g2g:CrmSalesOrder:{sub_institute_id}:{id}` | `sub_institute_id` | `salesOrderId:int`, `soNo:string`, `subject:string`, `soStage:string`, `total:float` | Re-links `FOR_ACCOUNT`, `FOR_OPPORTUNITY`, `FROM_QUOTE`; `DETACH DELETE` on `deleted_at`/delete |
| 35 | `crm_invoices` | `id` | `:CrmInvoice:G2gNode` | `g2g:CrmInvoice:{sub_institute_id}:{id}` | `sub_institute_id` | `invoiceId:int`, `invoiceNo:string`, `subject:string`, `invoiceStage:string`, `total:float`, `amountPaid:float` | Re-links `FOR_ACCOUNT`, `FOR_SALES_ORDER`; `DETACH DELETE` on `deleted_at`/delete |
| 36 | `crm_signal_inbox` | `id` | `:MarketSignal:G2gNode` | `g2g:MarketSignal:{sub_institute_id}:{id}` | `sub_institute_id` | `signalId:int`, `title:string`, `sourceName:string`, `classification:string`, `relevanceScore:float`, `status:string` | Re-links `SIGNAL_FOR_ACCOUNT`; `DETACH DELETE` on `deleted_at`/delete |
| 37 | `gtm_accounts` | `id` | `:GtmAccount:G2gNode` | `g2g:GtmAccount:{sub_institute_id}:{id}` | `sub_institute_id` | `accountId:int`, `name:string`, `stage:string`, `icpFitScore:int` | Re-links `LINKED_CRM_ORG`, `OWNED_BY`; `DETACH DELETE` on `deleted_at`/delete |
| 38 | `gtm_deals` | `id` | `:GtmDeal:G2gNode` | `g2g:GtmDeal:{sub_institute_id}:{id}` | `sub_institute_id` | `dealId:int`, `name:string`, `stage:string`, `amount:float` | Re-links `HAS_DEAL` (from `GtmAccount`); `DETACH DELETE` on `deleted_at`/delete |

### 4.7 Agentic AI Module

| # | SQL Table | PK | Neo4j Labels | `uid` Pattern | Tenant Scope | Required Properties & Types | Update / Delete |
|---|---|---|---|---|---|---|---|
| 39 | `agentic_agents` | `id` | `:Agent:G2gNode` | `g2g:Agent:{sub_institute_id}:{id}` | `sub_institute_id` | `agentId:int`, `name:string`, `agentType:string`, `status:string` | Re-links `OWNED_BY_ORG`; `DETACH DELETE` on `deleted_at`/delete |

---

## 5. Documented Edge-Only & Derived Relationships (All FK / Verified-Rule Backed)

### 5.1 Edge-Only SQL Join / Transaction Tables (Triggered)

| SQL Table | Relationship | Cardinality | Edge Properties (`source_table`, `source_pk`, ...) | Delete Behavior |
|---|---|---|---|---|
| `competency_kasba_item` | `(Competency)-[:HAS_KASBA_ITEM]->(KasbaItem)` | N:M | `weight:float`, `source_table`, `source_pk` | Skipped when `item_id IS NULL` (label-only state); `DELETE r` on SQL delete |
| `jobrole_competency_map` | `(JobRole)-[:REQUIRES_COMPETENCY]->(Competency)` | N:M | `requiredProficiency:int`, `isMandatory:bool`, `source_table`, `source_pk` | `DELETE r` on SQL delete |
| `s_user_skill_jobrole` | `(JobRole)-[:REQUIRES_SKILL]->(KasbaItem {kasbaType:'skill'})` | N:M | `requiredProficiency:string`, `source_table`, `source_pk` | Requires valid `jobrole_id` & `skill_id`; `DELETE r` on `deleted_at`/delete |
| `jobrole_task_competency_map` | `(JobRoleTask)-[:EXERCISES_COMPETENCY]->(Competency)` | N:M | `source_table`, `source_pk` | Resolves `user_jobrole_task_id` (`tenant`) or `jobrole_task_id` (`catalogue`); `DELETE r` on delete |
| `s_competency_framework_items` | `(Framework)-[:HAS_COMPETENCY]->(Competency)` | N:M | `requiredProficiency:int`, `source_table`, `source_pk` | `DELETE r` on `deleted_at`/delete |
| `competency_kasba_rating` | `(Person)-[:RATED]->(KasbaItem)` | N:M | `rating:int`, `source:string`, `ratedAt:string`, `source_table`, `source_pk` | Resolves direct `(kasba_type, item_id)` or via `competency_kasba_item.id`; skips label-only |
| `course_competency_map` | `(Course)-[:DEVELOPS]->(Competency)` | N:M | `proficiencyLevel:int`, `isPrimary:bool`, `source_table`, `source_pk` | `DELETE r` on delete |
| `lms_course_enroll` | `(Person)-[:ENROLLED_IN]->(Course)` | N:M | `enrollmentId:int`, `status:string`, `startDate:string`, `source_table`, `source_pk` | `DELETE r` on `deleted_at`/delete |
| `lms_assignments` | `(Person)-[:ASSIGNED_LEARNING]->(Competency\|KasbaItem)` | N:M | `assignmentId:int`, `courseId:int`, `status:string`, `assignmentType:string`, `source:string`, `source_table`, `source_pk` | Resolves `competency_id` against `competency` then `s_users_skills` within tenant; `DELETE r` on `deleted_at`/delete |
| `lms_session_registrations` | `(Person)-[:ATTENDED]->(Training)` + `(Training)-[:DEVELOPED]->(Competency)` | N:M | `source_table`, `source_pk` | Edge exists only when `status = 'attended'`; deleted on revert or `deleted_at` |
| `s_mobility_talent_pool_members` | `(Person)-[:MEMBER_OF]->(TalentPool)` | N:M | `addedOn:string`, `source_table`, `source_pk` | Tenant resolved via `s_mobility_talent_pools`; `DELETE r` on delete |

### 5.2 Column-Driven FK Relationships (Maintained by Source Entity Projector)

- `Department -[:BELONGS_TO_ORG]-> Organization` (`hrms_departments.sub_institute_id -> school_setup.id`, N:1)
- `Department -[:HAS_PARENT]-> Department` (`hrms_departments.parent_id -> hrms_departments.id`, N:1)
- `Department -[:HEADED_BY]-> Person` (`hrms_departments.head_user_id -> tbluser.id`, N:1)
- `Person -[:BELONGS_TO_ORG]-> Organization` (`tbluser.sub_institute_id -> school_setup.id`, N:1)
- `Person -[:WORKS_IN]-> Department` (`tbluser.department_id -> hrms_departments.id`, N:1)
- `Person -[:HOLDS_JOBROLE]-> JobRole` (`tbluser.jobtitle_id -> s_user_jobrole.id`, N:1)
- `Person -[:REPORTS_TO]-> Person` (`tbluser.reporting_manager_id -> tbluser.id`, N:1)
- `Person -[:HAS_PROFILE]-> RoleProfile` (`tbluser.user_profile_id -> tbluserprofilemaster.id`, N:1)
- `JobRole -[:BELONGS_TO_ORG]-> Organization`, `JobRole -[:IS_IN_DEPT]-> Department` (`s_user_jobrole.department_id`)
- `JobRole -[:HAS_TASK]-> JobRoleTask` (`s_user_jobrole_task.jobrole_id -> s_user_jobrole.id`, 1:N)
- `Framework -[:FOR_JOBROLE]-> JobRole`, `Framework -[:FOR_DEPARTMENT]-> Department`
- `Course -[:FOR_DEPARTMENT]-> Department` (`sub_std_map.standard_id -> hrms_departments.id`)
- `Person -[:REQUESTED_LEAVE]-> LeaveRequest -[:IN_DEPARTMENT]-> Department`
- `Person -[:CREATED_TASK]-> Task`, `Person -[:ASSIGNED_TASK]-> Task`, `Task -[:EXECUTES_TASK]-> JobRoleTask`
- `JobPosting -[:IN_DEPARTMENT]-> Department`, `JobPosting -[:FOR_JOBROLE]-> JobRole`
- `JobApplication -[:APPLIED_FOR]-> JobPosting`, `Offer -[:FOR_APPLICATION]-> JobApplication`
- `Person -[:HAS_GOAL]-> Goal -[:TARGETS]-> Competency`
- `Person -[:REVIEWED]-> PerformanceReview -[:REVIEWED_BY]-> Person`
- `CrmContact -[:WORKS_FOR]-> CrmOrganization`, `CrmContact -[:REPORTS_TO]-> CrmContact`
- `CrmLead -[:OWNED_BY]-> Person`, `CrmLead -[:FROM_CAMPAIGN]-> CrmCampaign`, `CrmLead -[:CONVERTED_TO_ORG|CONVERTED_TO_CONTACT|CONVERTED_TO_OPPORTUNITY]-> ...`
- `CrmOrganization -[:OWNED_BY]-> Person`, `CrmCampaign -[:OWNED_BY]-> Person`
- `CrmOpportunity -[:FOR_ACCOUNT]-> CrmOrganization`, `-[:FROM_CAMPAIGN]-> CrmCampaign`, `-[:OWNED_BY]-> Person`
- `CrmQuote -[:FOR_ACCOUNT]-> CrmOrganization`, `-[:QUOTED_FOR]-> CrmOpportunity`
- `CrmSalesOrder -[:FOR_ACCOUNT]-> CrmOrganization`, `-[:FOR_OPPORTUNITY]-> CrmOpportunity`, `-[:FROM_QUOTE]-> CrmQuote`
- `CrmInvoice -[:FOR_ACCOUNT]-> CrmOrganization`, `-[:FOR_SALES_ORDER]-> CrmSalesOrder`
- `MarketSignal -[:SIGNAL_FOR_ACCOUNT]-> CrmOrganization`
- `GtmAccount -[:LINKED_CRM_ORG]-> CrmOrganization`, `-[:OWNED_BY]-> Person`, `-[:HAS_DEAL]-> GtmDeal`
- `Agent -[:OWNED_BY_ORG]-> Organization`

---

## 6. Neo4j Constraints & Indexes (Target `:7687` Only, `IF NOT EXISTS`)

Already verified present on `dev.triz.co.in:7687`:
- `g2g_node_uid_unique` (`UNIQUE` on `:G2gNode(uid)`)
- `g2g_node_tenant_idx` (`:G2gNode(sub_institute_id)`)
- `g2g_node_source_idx` (`:G2gNode(source_table, source_pk)`)
- `g2g_person_id_idx`, `g2g_competency_id_idx`, `g2g_kasba_item_idx`, `g2g_framework_id_idx`, `g2g_course_id_idx`, `g2g_task_id_idx`, `g2g_crm_org_id_idx`, `g2g_crm_opp_id_idx`.

Planned additive indexes (Neo4j 4.4 `CREATE INDEX ... IF NOT EXISTS`) on `:7687` in Phase 3:
- `g2g_node_name_idx` / label-specific `(sub_institute_id)` indexes for fast tenant-scoped search across `:Person`, `:JobRole`, `:Department`, `:Competency`, `:Task`, `:CrmLead`, `:CrmOrganization`, `:CrmOpportunity`.
