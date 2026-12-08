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
2. **Legacy non-`:G2gNode` records on `:7687`**: Port `:7687` also retains pre-existing non-`:G2gNode` nodes (`:Content` 13,697, `:Ability` 2,497, `:Skill` 5,641, `:Knowledge` 2,254, `:Misconception` 3,662, `:Student` 129, and ~30.4M `:OFFERS` edges), plus `:Signal`, `:Evidence`, `:Case`, `:Hypothesis`, and `:Recommendation` nodes, which belong to **Enterprise Brain** (`hp-enterprise-brain`, internal code `eb`) — a separate product that shares this app's MySQL database under an `hpbrain_*` table prefix but has its own codebase elsewhere. Therefore:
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
   ▼  (g2g:graph-drain via scheduler + optional watch/queue worker; SELECT...FOR UPDATE, no SKIP LOCKED — deliberate, for MariaDB 10.1 compatibility)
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

---

## 7. Enterprise Brain Cross-Reference Layer

### 7.1 Source availability (confirmed, not assumed)

"Enterprise Brain" is a separate product (`hpbrain_backend`) that shares this
physical MySQL database but owns a disjoint `hpbrain_*` table set. Its own
codebase, repo and migrations are **not present in this environment** — `G2G
owns everything except hpbrain_*; Enterprise Brain owns hpbrain_* and
nothing else`, and the documented integration principle is **API-contract
only, never shared tables** (`docs/phase3/02-domain-model.md`,
`10-open-questions.md` Q-C4).

Before this layer, exactly 2 `hpbrain_*` columns shapes were code-confirmed
by direct usage, and 2 more were only partially confirmed:

| Touchpoint | Confirmed columns | Confirmed by |
|---|---|---|
| `hpbrain_signals` | `id` (UUID), `tenant_id`, `related_entity_type`, `related_entity_id` | `ContextGraphController::resolveKgAnchor()` |
| `hpbrain_evidence` | `signal_id`, `evidence_type`, `content`, `provenance`, `confidence`, `hash`, `ledger_sequence` | `RecommendationRepository`, `CapabilityController` |
| `hpbrain_reasoning_steps` | `signal_id` only | `ContextGraphController::resolveKgAnchor()`'s own docblock |
| `hpbrain_entity_mappings` | `universal_entity`, `universal_field`, `source_system`, `source_entity`, `source_field`, `tenant_id` (STRING, `'*'` wildcard) | `ModuleDataSourceCatalog` |

No migration for any of these 4 tables exists in `hp_erp`; `EnterpriseBrainGraphAdapter`
reads every column beyond the confirmed ones defensively, via `SchemaCache`,
and degrades (skips the property, or the whole touchpoint) rather than
assuming a shape that was never actually verified against a live schema from
this codebase.

### 7.1a Phase 2 live verification (2026-12-08) — real schema, real data, real bugs found and fixed

A follow-up validation pass got live, read-only access to the actual
database (`information_schema` + sample rows) and Neo4j (a `MATCH (n:G2gNode)
RETURN count(n)` ping) that Phase 1 could not reach. Three real discrepancies
between the Phase 1 adapter and the live schema were found and fixed before
any write was attempted:

1. **The real timestamp column is `created_date`, not `created_at`.** Every
   one of the 4 touchpoints has `created_date`; none has `created_at`. The
   Phase 1 adapter checked for `created_at` and always missed, silently
   falling back to the riskier id-only cursor on every single run. Fixed —
   `paginate()` now orders by `created_date`.
2. **`hpbrain_reasoning_steps`'s real optional columns are `case_id`,
   `mental_model_id`, `step_order`, `description`, `confidence_score`** —
   the Phase 1 guesses (`step_type`, `conclusion`, `confidence`) do not
   exist on the table at all. Fixed.
3. **Most `hpbrain_evidence`/`hpbrain_entity_mappings` rows belong to a
   tenant that does not exist in this G2G instance.** `hpbrain_signals` is
   clean (5/5 rows, all `tenant_id=22`, a real `school_setup.id`), but
   `hpbrain_evidence` is 25,540/25,953 rows (98.4%) and
   `hpbrain_entity_mappings` 240/1,083 rows (22.2%) stamped with tenant ids
   like `1000000`/`1000010` — Enterprise Brain's own standalone pilot
   datasets (FiberValley, Lions School, etc. — matches the sales-training
   content's own description of EB's pilots), sharing this physical database
   but belonging to no real G2G tenant at all. **Fixed**:
   `EnterpriseBrainGraphAdapter::resolveTenant()` validates every `tenant_id`
   against a live `school_setup` snapshot and SKIPS a row whose tenant
   doesn't exist here, rather than fabricating a node tagged with a
   `sub_institute_id` that names no real tenant.
4. **Most `hpbrain_evidence`/`hpbrain_reasoning_steps` rows reference a
   `signal_id` with no corresponding `hpbrain_signals` row at all** — only
   5/25,953 evidence rows and 9/41 reasoning-step rows point at one of the 5
   real signals; the rest dangle (a larger EB universe this table is only a
   fragment of). `G2gGraphProjector`'s `MERGE ... ON CREATE SET` would
   otherwise have silently created an empty stub `EbSignal` node just to
   satisfy the edge target. **Fixed**: the target is verified to exist
   before the edge is emitted; the row itself still syncs as a real node,
   just without that one edge (`CrossRefBatch::edgeOmissionReasons`, kept
   deliberately separate from a true row skip).

A real `--dry-run` against the live database, after the fixes (`php artisan
g2g:eb-crossref-sync --batch-size=2000`):

```
hpbrain_signals              eligible(rows_seen)=5        supported=5        skipped=0
hpbrain_evidence             eligible(rows_seen)=25953    supported=413      skipped=25540
    skipped[foreign_tenant] = 25540
    supported_but_edge_omitted[dangling_signal_id] = 408
hpbrain_reasoning_steps      eligible(rows_seen)=41       supported=34       skipped=7
    skipped[foreign_tenant] = 7
    supported_but_edge_omitted[dangling_signal_id] = 25
hpbrain_entity_mappings      eligible(rows_seen)=1083     supported=843      skipped=240
    skipped[foreign_tenant] = 240
```

Tenant 22 ("V1 Academy") is the one tenant with a fully clean, traceable
chain: 5 real signals, each with exactly one matching evidence row and one
or two reasoning steps, and every `related_entity_id`/`department_id` they
name resolves to a real `tbluser`/`hrms_departments` row for that same
tenant (verified directly, not assumed) — see §7.6 for the full chain.

A pre-existing, unrelated gap was also found and fixed in the process:
`App\Domain\AI\Support\SchemaCache` (used by every AI-domain reader,
including this adapter) only ever answered `information_schema` queries —
on the PHPUnit sqlite connection, where `information_schema` does not
exist, every `hasTable()`/`hasColumn()` call silently returned `false`
regardless of the real answer, which made this adapter's own logic
untestable (a passing test could not be told apart from one that never got
a chance to run). Fixed additively (an sqlite branch using `sqlite_master`/
`PRAGMA table_info`, byte-for-byte unchanged MySQL/MariaDB behaviour),
confirmed against its other 4 existing test-file consumers plus 44 of their
own tests, all still green.

### 7.2 Ontology: a bounded cross-reference, not an ingestion of EB's own model

This layer does **not** import Enterprise Brain's own domain model (its
ontology, ten-stage intelligence loop, KASBA scoring, etc. — undocumented
and inaccessible from here). It adds exactly 4 new `:G2gNode` labels,
registered in `GraphSchema::crossReferenceLabels()` under a 7th family,
`FAMILY_ENTERPRISE_BRAIN` (`GraphSchema::families()`), deliberately **not**
added to `GraphSchema::nodes()`/`edges()` — those two stay exclusively the
48-table trigger/outbox/backfill/reconcile universe.

| Label | Source touchpoint | `uid` pattern | Edges |
|---|---|---|---|
| `EbSignal` | `hpbrain_signals` | `eb:EbSignal:{tenant\|global}:{id}` | `-[ABOUT]->` the pre-existing `g2g:Person:...`/`g2g:Department:...` node named by `related_entity_type`/`related_entity_id` (same anchor `ContextGraphController` already resolves) |
| `EbEvidence` | `hpbrain_evidence` | `eb:EbEvidence:{tenant\|global}:{id}` | `-[EVIDENCE_FOR]->` `EbSignal` |
| `EbReasoningStep` | `hpbrain_reasoning_steps` | `eb:EbReasoningStep:{tenant\|global}:{id}` | `-[REASONING_FOR]->` `EbSignal` |
| `EbEntityMapping` | `hpbrain_entity_mappings` | `eb:EbEntityMapping:{tenant\|global}:{id}` | none (standalone catalog entry) |

**Product-scoped `uid` prefix**: `eb:` instead of `g2g:`, reserved so a
future Enterprise Brain label can never collide with (and silently merge
onto) an existing G2G-native node of a similarly-named label — the two
products keep independent `Domain\Graph\GraphVocabulary` definitions today
("kept in sync by hand"), so this is not a hypothetical risk. The 32
existing labels' `g2g:` uids are untouched; there is no retroactive
migration.

**Provenance** (new, stamped only on these 4 labels — NOT backfilled onto
the 48-table universe's existing live nodes, by explicit decision): every
cross-reference node/edge carries `source_product` (`'enterprise_brain'`),
`source_schema_version` (`EnterpriseBrainGraphAdapter::schemaVersion()`,
currently `'hpbrain-v1'`), `synced_at`, plus the existing `source_table`/
`source_pk` convention (now pointing at the `hpbrain_*` touchpoint and row,
reused unchanged for delete-targeting).

**Tenant scoping**: `hpbrain_entity_mappings`'s `tenant_id` is a STRING with
a `'*'` wildcard meaning "every tenant" — the one touchpoint whose
convention genuinely differs from `sub_institute_id` everywhere else.
`EnterpriseBrainGraphAdapter::pullEntityMappings()` maps `'*'` to
`tenantId: null` (a node with no `sub_institute_id` — visible only to an
unscoped/platform-owner read, never leaked into a specific tenant's view);
a numeric string becomes that tenant; anything else is skipped with a
logged warning rather than silently mis-scoped.

### 7.3 Write path: a scheduled poll, not an outbox drain

hp_erp cannot place a trigger on a table it doesn't own, so there is no
event feed to drain — only a resumable cursor to poll forward from. New
table `eb_crossref_sync_state` (one row per touchpoint: `last_cursor`,
`processed_rows`, `failed_rows`, JSON failure map in `last_error`, same
shape/discipline as `g2g_graph_backfill_state` — forward cursor and "did
this row succeed" are tracked separately, so a transient failure is
retried, never silently skipped forever). New command
`php artisan g2g:eb-crossref-sync` drives it, reusing
`G2gGraphProjector`'s existing idempotent `MERGE` Cypher via two new public
methods (`upsertCrossReferenceNode()`, `deleteCrossReferenceRecord()`) —
no second Cypher-writing code path. Scheduled hourly in `routes/console.php`
(**never** `app/Console/Kernel.php::schedule()` — see that file's own
docblock for why that method is dead code on this application), guarded by
`SchedulerGuards::tableIsThere('eb_crossref_sync_state')` exactly like
`g2g:graph-drain` is guarded for `g2g_graph_outbox`.

### 7.4 Read path: the existing Knowledge Graph browser, plus a templated path check

No new browsing endpoints beyond one: registering the 4 labels under
`FAMILY_ENTERPRISE_BRAIN` makes `/ai/knowledge-graph/modules`,
`/modules/enterprise_brain/graph`, `/modules/enterprise_brain/sync-health`,
`/search`, `/nodes/{label}/{uid}` etc. work for them automatically — one
engine, as already designed.

One genuinely new endpoint: `GET /ai/knowledge-graph/path/organization-role-capability`
(`GraphBrowserController::templatedPath()` → `GraphModuleBrowser::findTemplatedPath()`).
The existing generic `/path` only checks that `from_label`/`to_label`/any
`relationship_types` filter are *known* to the schema and tenant-scoped — it
runs an unconstrained `shortestPath()` and will return a path through any
combination of labels that happens to connect them. It does **not** check
the resolved label *sequence* is a legal chain. `findTemplatedPath()` adds
that check against `GraphPathTemplates::ORGANIZATION_TO_CAPABILITY`
(`Organization -> Department -> Person -> JobRole -> Competency`, built
directly from FK relationships `GraphSchema::nodes()` already declares),
rejecting a found path whose label sequence isn't a contiguous sub-chain of
it. The generic `/path` is left untouched, since EB cross-reference
traversals (`EbSignal -> Person`) aren't part of that chain and still need
it unconstrained.

### 7.5 Authorization: a second, independently-grantable right

Enterprise Brain-sourced data (signal/evidence text, provenance,
confidence) is more sensitive and cross-product than G2G's own org/role/
competency data, so it sits behind its own right,
`/ai/knowledge-graph/enterprise-brain`, seeded administrator-only
(`2026_12_09_000100_add_enterprise_brain_knowledge_graph_menu_entry.php`,
default-deny for everyone else until an admin grants it — same posture
`RequirePlatformRight`'s own docblock describes).

This could not be expressed as route middleware alone: the 4 cross-reference
labels are reachable through several *generic*, label-parameterized routes
(`/search`, `/labels/{label}/graph`, `/path`, `/nodes/{label}/{uid}`) shared
with the other 6 families, not a route of their own — middleware-gating
those routes by family would also have gated the other 6 families' access
through the exact same shared actions. `GraphBrowserController` checks the
second right itself, per request, only when the resolved label(s) actually
are one of the 4 (see its class docblock) — by calling
`RequirePlatformRight::handle()` directly (same precedence rules, same
identity resolution as every other `platformright:` gate), never a
duplicated copy of that logic. A blanket `/search` with no explicit `labels`
filter silently excludes the 4 labels for a caller without the right,
rather than leaking them into an "everything" result or hard-denying a
request that never asked for them specifically.

### 7.6 Representative workflow — verified against real data (2026-12-08)

Tenant 22 ("V1 Academy") is the actual pilot: its 5 `hpbrain_signals` rows
are the ONLY rows in that table, and are the sole source of every real
`EVIDENCE_FOR`/`REASONING_FOR` edge this layer can currently produce (see
§7.1a's dry-run numbers). The chain, confirmed row by row against the live
database before any write:

| Signal | `related_entity_type`/`id` | Resolves to | `department_id` | Evidence | Reasoning steps |
|---|---|---|---|---|---|
| `102e80ec…` | Person / 611 | `tbluser` "Rajesh", tenant 22 | 2250 (same dept) | 1 (`capability_assessment`) | 2 (`case cd9dbb76…`) |
| `25371b86…` | Department / 2255 | `hrms_departments`, tenant 22 | 2255 | 1 (`fee_ledger`) | 2 (`case 9b99513b…`) |
| `2952276f…` | Department / 2250 | `hrms_departments`, tenant 22 | 2250 | 1 (`participation_records`) | 2 (`case a1cbd422…`) |
| `3c165948…` | Department / 2250 | `hrms_departments`, tenant 22 | 2250 | 1 (`assessment_records`) | 1 (`case 569b2dfe…`) |
| `94edbb55…` | Department / 2250 | `hrms_departments`, tenant 22 | 2250 | 1 (`assessment_records`) | 2 (`case e3000c33…`) |

Every `related_entity_id` and every `department_id` above was directly
verified to resolve to a real `tbluser`/`hrms_departments` row for tenant
22 — none dangle. This table IS the Organization(22) → Department →
Person/JobRole/Competency ↔ EbSignal → EbEvidence/EbReasoningStep chain the
brief asked for, built from actually-available source data, nothing
invented. (The wider Organization → Department → Role → Capability → Task
half of the chain is G2G's own pre-existing graph for tenant 22 —
`hrms_departments`(2250/2255) → `tbluser`(611) → `HOLDS_JOBROLE` →
`JobRole` → `REQUIRES_COMPETENCY` → `Competency`, already live and
unaffected by this layer.)

Steps to run end to end (steps 1-2 already executed read-only; 3-6 are
pending migration/execute approval — see §7.7):

1. `php artisan g2g:eb-crossref-sync --batch-size=2000` (dry-run, default) —
   real output against live data, reported in §7.1a.
2. Confirmed via a live Cypher ping that Neo4j currently holds 0
   `EbSignal`/`EbEvidence`/`EbReasoningStep`/`EbEntityMapping` nodes and 0
   nodes with an `eb:` uid prefix — a clean baseline, nothing to collide
   with.
3. *(pending approval)* `php artisan migrate --path=database/migrations/2026_12_09_000000_create_eb_crossref_sync_state.php`
   and `..._000100_add_enterprise_brain_knowledge_graph_menu_entry.php`.
4. *(pending approval)* `php artisan g2g:eb-crossref-sync --execute --batch-size=2000` —
   expected result per the dry-run: 5 `EbSignal`, 413 `EbEvidence`, 34
   `EbReasoningStep`, 843 `EbEntityMapping` nodes; 5 `ABOUT`, 5
   `IN_DEPARTMENT`, 5 `EVIDENCE_FOR`, 9 `REASONING_FOR` edges.
5. *(pending approval)* `php artisan g2g:eb-crossref-sync --reconcile` —
   count-only check against live Neo4j (not the bookkeeping counter).
6. *(pending approval)* `GET /ai/knowledge-graph/modules/enterprise_brain/graph?sample_size=12`
   (with the EB right granted) and `GET /ai/knowledge-graph/nodes/EbSignal/{uid}`
   on `uid=eb:EbSignal:22:102e80ec-67d9-5aca-bde5-7ca67cda3365` to see its
   `ABOUT` edge land on `g2g:Person:22:611`, the *pre-existing* node, not a
   duplicate.

### 7.7 Remaining module dependencies (explicit)

- **No EB-side API, webhook, or versioned read contract exists.** This
  layer is a direct-SQL poll against tables `hp_erp` doesn't own, consistent
  with the existing `ContextGraphController` precedent but fragile to any
  undocumented Enterprise Brain-side schema change. Closing this properly
  needs the EB team to either expose a real API, or commit to a documented,
  versioned contract for these 4 tables.
- **Only 1 of 20 real G2G tenants (22) has any usable Enterprise Brain
  data at all.** 98.4% of `hpbrain_evidence` and 22.2% of
  `hpbrain_entity_mappings` belong to tenants that don't exist in this G2G
  instance (§7.1a) — this isn't a bug to fix in the adapter, it's the
  actual current state of EB's pilot data relative to this G2G instance.
  Whether those foreign-tenant rows matter to anyone depends on
  context this layer doesn't have (are those EB's OWN direct pilot
  customers, unrelated to G2G? A migration in progress? Dead data?) — an
  EB-team question, not a code question.
- **Most `hpbrain_evidence`/`hpbrain_reasoning_steps` rows reference a
  `signal_id` with no corresponding `hpbrain_signals` row** (408/413 and
  25/34 of the tenant-valid rows respectively) — those rows still sync as
  real nodes, just without the edge that row would otherwise carry. Whether
  `hpbrain_signals` is itself incomplete (missing rows that exist
  elsewhere in EB's own larger universe) is, again, an EB-team question.
- Ontology-level unification between this G2G graph and `hpbrain_backend`'s
  own, independently-maintained `GraphVocabulary` is **not** addressed by
  this layer — it bridges data (a handful of cross-reference nodes), not
  shared ontology definitions. That remains a separate, larger initiative
  requiring EB-team buy-in.
- The pre-existing legacy-duplicate-writer defect (`Neo4jProjector` + old
  `GraphVocabulary` writing untagged duplicate nodes, 510 confirmed live for
  `:JobRole` alone) and `Neo4jService::createNode()`'s raw-interpolated
  Cypher are **not** fixed by this layer — explicitly out of scope, called
  out here so they are never conflated with Enterprise Brain work. No code
  added by this layer calls either legacy path.
- **Migrations have not been run and `--execute` has not been invoked** —
  both are pending explicit approval (this is a deliberate stop, not an
  oversight; see the acceptance-criteria table this document's change
  history / the task's own final report carries).
