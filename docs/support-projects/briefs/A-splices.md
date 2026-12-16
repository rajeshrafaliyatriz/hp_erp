# Splices for the files Track A may not edit (apply once, in this order)

**STATUS 16 Dec 2026 (lead): applied by `_evidence/e2e/sp_apply_splices.py` (idempotent): 1, 2, 4, 6 (DB-CHANGELOG rows 129-131, dev column filled in), 7, 8 a-c, 9, 10. NOT applied: 3 (owner's word, decision 6), 5 (optional), 8 d (owner's word, decision 8), 11 (optional). The anchors below are the text BEFORE the splice; to see what the files say now read the files.**

Written by Track A (backend), 15 Dec 2026. Every hunk below is for a file that another session has uncommitted work in, or that is outside the list of files Track A may edit. Line numbers are those of the working tree at the time of writing; the surrounding lines are the anchor.

Nothing below is needed for Track A's own tests to pass (the tests load `routes/support_projects.php` themselves, exactly as `routes/api.php` will, and run the three migrations). Splice 1 is needed for the feature to exist on a running server; splices 2, 4, 7, 8 (a to c), 9 and 10 are recommended (each closes a place that would name or accept a Support Project the person may not see, or lets a project authority act in one place and not in another); splices 3, 5, 8 (d) and 11 are optional; splice 6 is the DB-CHANGELOG. Section 12 lists the readers the census found that need nothing from me, and section 13 is for information. Summary table:

| # | File | Status |
|---|---|---|
| 1 | `routes/api.php` (one `require`) | REQUIRED |
| 2 | `WorkspaceController::canEditTask` | RECOMMENDED |
| 3 | `routes/api.php` milestone routes `milestone.manage` to `task.update` | OPTIONAL, owner's word |
| 4 | `GlobalSearchController` projects | RECOMMENDED |
| 5 | `BacklogController` project join and parent check | OPTIONAL |
| 6 | `docs/agentic-crm/DB-CHANGELOG.md` rows 129 to 131 | REQUIRED |
| 7 | `CrmOrganizationController::projects`, `CrmOpportunityController::projects` | RECOMMENDED |
| 8 | `CalendarFeedService` milestones, checkpoints (a to c); names on task chips and events (d) | RECOMMENDED (a to c); OPTIONAL (d) |
| 9 | `CalendarController::linkedTargetExists` | RECOMMENDED |
| 10 | `BulkTaskController::resolveProjectId` | RECOMMENDED |
| 11 | `WorkstreamRecordController` scope overrides | OPTIONAL (status code only) |

---

## 1. `routes/api.php` — the one `require` line (REQUIRED)

At the very end of the file, after the audit log's require (currently line 4829):

```php
// THE AUDIT LOG API (/api/audit/...): docs/platform-services/audit-log/CONTRACT.md. Its own file, so the routes of the audit log are read in one place.
require __DIR__.'/audit.php';
```

add:

```php

// SUPPORT PROJECTS AND THE GANTT (/api/support-projects/..., /api/task-management/gantt, /schedule/batch, /projects/{id}/implementations): Docs/support-projects/CONTRACT.md section 5.
// Its own file, so the routes of this effort are read in one place. Required last: it declares its own prefixes, and the existing `/task-management/...` routes above it are untouched.
require __DIR__.'/support_projects.php';
```

Why last and not inside the `task-management` group: the file declares its own `support-projects` prefix and its own `task-management` prefix group with `task.sanitize`; nothing in it can shadow an existing route (every path in it is new: `GET /task-management/gantt`, `POST /task-management/schedule/batch`, `GET /task-management/projects/{id}/implementations`, and the `/support-projects` family; `whereNumber('id')` keeps `/projects/{id}/implementations` away from `/projects/options`).

After the splice, run `php artisan route:list --path=support-projects` and `--path=task-management/gantt` to see them. `MenuRightsEnforcementRulesTest` (it reads every write route and asks which D1 rule would judge it) was checked by reading `config/menu_rights_enforcement.php`: no rule's `paths` matches `api/support-projects/*` or `api/task-management/*`, so no write route of this file is judged by two rules. The first request on a host that has not run the migrations answers 503 "Support Projects is not set up on this server yet." on the Support routes and works as before everywhere else.

## 2. `app/Http/Controllers/Api/TaskManagement/WorkspaceController.php` — the Dashboard save follows the one rule (RECOMMENDED; CONTRACT D5, owner decision 2)

`TaskEditAccess::can` now also admits the creator, manager or sponsor of a live project that holds the task. The schedule route and the Edit modal's save (`LegacyTaskController`) already call it. The Dashboard's own save has a private copy of the old rule, so a project manager could re-date a task from the Gantt and the Edit modal but not from the Dashboard. One rule, in one place: replace the body of `canEditTask` (currently lines 1029-1040):

```php
    private function canEditTask(array $context, object $task): bool
    {
        $userId = $context['user_id'];

        if ((int) $task->task_allocated_to === $userId
            || (int) $task->task_allocated === $userId
            || (int) $task->created_by === $userId) {
            return true;
        }

        return SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED);
    }
```

with

```php
    private function canEditTask(array $context, object $task): bool
    {
        // One rule for every writer of a task (CONTRACT D5): the task's own people, a privileged person, and the person who runs a live project that holds it.
        return \App\Services\TaskManagement\TaskEditAccess::can((int) $context['user_id'], $task);
    }
```

(`$task` there comes from `findTenantTask()`, a `task` row with every column, so `SYEAR` and `sub_institute_id` are present, which the project clause reads.) `SubjectAuthority` stays imported: it is used elsewhere in the file. Existing tests that exercise this method: `WorkspaceOngoingAndVisibilityTest`, `TaskDetailCanFlagsTest`, `TaskListAndSearchVisibilityTest`, `WorkspaceApprovalsTest`: re-run them after the splice.

## 3. `routes/api.php` — let the people who run a Support Project move its milestones (OPTIONAL; CONTRACT DT-26)

`DependencyController` now decides who may change a milestone: a privileged person (as before), or the creator, manager or sponsor of a SUPPORT project, for that project's milestones; nobody else, and for a main project nobody but a privileged person. The three milestone write routes still carry `task.permission:milestone.manage`, a privileged role, which stops a plain-role manager at the door. To open the door to them (the controller then refuses everyone it should), change lines 2350-2352:

```php
    Route::post('/milestones', [DependencyController::class, 'storeMilestone'])->middleware('task.permission:milestone.manage');
    Route::put('/milestones/{id}', [DependencyController::class, 'updateMilestone'])->middleware('task.permission:milestone.manage')->whereNumber('id');
    Route::delete('/milestones/{id}', [DependencyController::class, 'destroyMilestone'])->middleware('task.permission:milestone.manage')->whereNumber('id');
```

to use `task.permission:task.update` (any signed-in person) instead of `milestone.manage`. This is a permission WIDENING at the route and a NARROWING of nothing: the test `ScheduleScenariosTest::test_dt26_when_the_route_is_opened_to_the_project_the_controller_asks_for_project_authority_on_every_project` runs the controller behind exactly that open door and proves a stranger, a team member and a Support manager acting on a MAIN project are all refused. Do it only on the owner's word. If it is done, one line in `app/Services/TaskManagement/GanttFeedService.php` (`milestoneRow`, the `can.move` of a milestone) should say `$privileged || (the project is SUPPORT and the viewer creates, manages or sponsors it)` instead of `$privileged`; until then the feed says only privileged people can move a milestone, which is what the server does.

## 4. `app/Http/Controllers/Api/TaskManagement/GlobalSearchController.php` — search must not name a hidden Support Project (RECOMMENDED; census, CONTRACT D12)

The project part of the global search (currently lines 75-82) lists every project of the organisation by name or code:

```php
        $projects = DB::table('task_management_projects')
            ->where('sub_institute_id', $sid)
            ->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('code', 'like', $term))
            ->orderBy('name')
            ->limit($limit)
```

Change to (add one line before `->orderBy`):

```php
        $projectsQuery = DB::table('task_management_projects')
            ->where('sub_institute_id', $sid)
            ->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('code', 'like', $term));
        \App\Services\TaskManagement\ProjectVisibility::for((int) $context['user_id'], (int) $sid)->whereVisible($projectsQuery, 'task_management_projects');
        $projects = $projectsQuery
            ->orderBy('name')
            ->limit($limit)
```

(the rest of the chain, `->get([...])->map(...)`, stays). `whereVisible` writes its conditions against the alias it is given: here the table's own name, because this query has no alias. Without it, a person who may not see a Support Project can still learn that it exists and what it is called by searching for it.

## 5. `app/Http/Controllers/Api/TaskManagement/BacklogController.php` — a backlog item must not name a hidden Support Project (OPTIONAL; census)

`tenantQuery()` (line 281) left-joins the project to show its name. A backlog item filed under a Support Project the reader may not see would show that project's name and code. In `tenantQuery`, replace

```php
            ->leftJoin('task_management_projects as p', 'p.id', '=', 'b.project_id')
```

with a join that only matches a project the viewer may see:

```php
            ->leftJoin('task_management_projects as p', function ($join) use ($context) {
                $join->on('p.id', '=', 'b.project_id');
                $visible = \App\Services\TaskManagement\ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->visibleSql('p');
                if ($visible !== null) {
                    $join->whereRaw($visible[0], $visible[1]);
                }
            })
```

and, in `rejectForeignParents` (line 328), filing an item under a project the person cannot see should answer "could not be found" like another organisation's: add `&& ProjectVisibility::...->canSeeId((int) $projectId, $context['syear'])` to the `exists()` result.

## 6. `docs/agentic-crm/DB-CHANGELOG.md` — three rows (REQUIRED, one per migration; the numbers are the next free ones: renumber at splice time)

Add to the table, after the last row (currently 128):

```
| 129 | Support Projects (Docs/support-projects, NOT CRM), migration 1 of 3 | `2027_01_20_090000_add_support_project_columns_to_task_management_projects` | `task_management_projects` gains `project_kind` VARCHAR(20) NOT NULL DEFAULT 'STANDARD', `parent_project_id` BIGINT UNSIGNED NULL, KEY `tm_projects_tenant_kind_idx` (sub_institute_id, project_kind), KEY `tm_projects_parent_idx` (parent_project_id). No data is updated: every existing project reads STANDARD. Raw ALTER (one statement) for mysql/mariadb, Blueprint for sqlite; each column and key is checked on its own, so a re-run adds only what is missing | dev: not yet | live: not yet (needs the owner's go + the zz_probe_ rehearsal) | `SHOW CREATE TABLE task_management_projects` and `SELECT project_kind, COUNT(*) FROM task_management_projects GROUP BY 1` on both hosts, saved under Docs/support-projects/_evidence/db/ | `down()` drops the two keys and the two columns (tested on sqlite) | dev: no go needed; live: the owner's go |
| 130 | Support Projects, migration 2 of 3 | `2027_01_20_090100_create_task_management_project_tickets_table` | NEW `task_management_project_tickets` (id, sub_institute_id, project_id, ticket_id, created_by, created_at, updated_at; UNIQUE (sub_institute_id, ticket_id); KEY (sub_institute_id, project_id); no foreign keys; utf8mb4_unicode_ci stated; NULL DEFAULT NULL timestamps) | dev: not yet | live: not yet (go + probe) | `SHOW CREATE TABLE task_management_project_tickets` | `down()` drops the table | as above |
| 131 | Support Projects, migration 3 of 3 | `2027_01_20_090200_add_support_projects_menu_row` (data in a migration, like row 116) | ONE new leaf row in `tblmenumaster_g2g`: "Support Projects", `/module/crm/support/projects`, under the Support root (`/module/crm/support`), level root+1, status 1, tenant list ''. View/Add/Edit/Delete for the Administrator profile ONLY, in the organisations for which the Support root is visible (status 1 and an empty list or a list naming the organisation: on both real hosts, organisation 6 only). No ancestor row, no other profile, no existing right overwritten | dev: not yet | live: not yet (go + probe of both tables) | the leaf row and its rights rows by `access_link`; `SELECT profile_id, can_view, can_add, can_edit, can_delete FROM tblgroupwise_rights_g2g WHERE menu_id = <leaf id>` | `down()` removes the Administrators' grants and the row, and keeps both when another profile was given a right on it | as above |
```

## 7. CRM "linked projects" lists — they name every project of the customer, Support Projects included (RECOMMENDED; census, CONTRACT D12)

Found by the final census (grep of `task_management_projects` over all of `app/`, 15 Dec evening), outside the folders the brief named. Two readers that list the projects whose customer is "this organisation" / "this opportunity" to anyone who may open that CRM record, with no project visibility check. The customer of a Support Project is exactly the organisation, so the organisation page names every Support Project of that customer (id, code, name, status, priority) to every CRM user.

`app/Http/Controllers/Api/Crm/CrmOrganizationController.php`, method `projects()` (currently lines 730-734) — replace

```php
        $rows = DB::table('task_management_projects')
            ->where('crm_organization_id', $id)
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->orderByDesc('updated_at')
            ->get(['id', 'code', 'name', 'status', 'priority']);
```

with

```php
        $projectsQuery = DB::table('task_management_projects')
            ->where('crm_organization_id', $id)
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->orderByDesc('updated_at');
        // A Support Project is named only to the people who may see it (Docs/support-projects/CONTRACT.md D12); its customer is this very organisation.
        \App\Services\TaskManagement\ProjectVisibility::for((int) $identity['user_id'], (int) $identity['sub_institute_id'])->whereVisible($projectsQuery, 'task_management_projects');
        $rows = $projectsQuery->get(['id', 'code', 'name', 'status', 'priority']);
```

`app/Http/Controllers/Api/Crm/CrmOpportunityController.php`, method `projects()` (currently lines 979-983): the same replacement with `->where('crm_opportunity_id', $id)` in place of `crm_organization_id`. (`resolveApiIdentity()` returns `user_id` and `sub_institute_id`: read in `app/Http/Controllers/Api/Concerns/ResolvesApiIdentity.php`.) `whereVisible` adds nothing for a person who sees everything and nothing while the migration has not run, so a host before the migration answers as it does today. No test exists for these two endpoints today (grep of `tests/`): a fixture test should plant a Support Project on an organisation and ask as a CRM user with no part in it.

## 8. Calendar feed — milestones, checkpoints and event links name a hidden Support Project (RECOMMENDED for a, b, c; OPTIONAL for d; census, CONTRACT D12)

`app/Services/TaskManagement/CalendarFeedService.php` (same namespace as `ProjectVisibility`: no import needed). `milestones()` (line 238) lists the milestones of EVERY project of the organisation inside the date range and `checkpoints()` (line 280) the checkpoints of every workstream, each with its project's name; the only filter is the owner rule (`$visibleOwners`), which has nothing to do with project visibility. `events()` (line 160) names the project an event is linked to.

(a) In `range()` pass the viewer (lines 34-35):

```php
            ...$this->milestones($from, $to, $subInstituteId, $syear, $visibleOwners, $viewerId),
            ...$this->checkpoints($from, $to, $subInstituteId, $syear, $visibleOwners, $viewerId),
```

(b) `milestones()`: add `int $viewerId` as the last parameter of the signature, and directly after the `->select([...]);` statement that builds `$query` (before `if ($visibleOwners !== null)`):

```php
        ProjectVisibility::for($viewerId, $subInstituteId)->whereVisible($query, 'proj');
```

(c) `checkpoints()`: the same new parameter, and after its `->select([...]);`:

```php
        ProjectVisibility::for($viewerId, $subInstituteId)->whereVisible($query, 'p');
```

(d) OPTIONAL, owner decision (the contract is silent): the NAME of the project on a task chip (`tasks()` line 105, and `WorkspaceController::baseQuery()` line 1085 for the Dashboard list) is the name of the project that holds the viewer's own task. To withhold the name of a Support Project the viewer may not see, replace the plain left join with

```php
            ->leftJoin('task_management_projects as proj', function ($join) use ($viewerId, $subInstituteId) {
                $join->on('proj.id', '=', 'pt.project_id');
                $visible = ProjectVisibility::for($viewerId, $subInstituteId)->visibleSql('proj');
                if ($visible !== null) {
                    $join->whereRaw($visible[0], $visible[1]);
                }
            })
```

(in `WorkspaceController::baseQuery()` the same shape with `$context['user_id']` and `$context['sub_institute_id']` in place of the two variables, and `use ($context)`; in `events()`, the same shape for the join at line 160: add `use ($viewerId, $subInstituteId)` to the closure and the four lines after the `->where('e.linked_type', '=', 'PROJECT')` statement). The Gantt feed already behaves like this (a hidden project's name is withheld from a task row). Re-run `CalendarFeedLinkedEventsTest`, `CalendarFeedOngoingTest`, `CommandCenterCalendarTest` after (a) to (c).

## 9. Calendar events can be linked to a project the person cannot see (RECOMMENDED; census)

`app/Http/Controllers/Api/TaskManagement/CalendarController.php`, `linkedTargetExists()` (line 648): the `PROJECT` and `WORKSTREAM` arms only check tenant and year, so a person can link an event to a hidden Support Project by id (a valid id answers differently from an invalid one) and the calendar then shows the project's name on the event. Replace the two arms (lines 651-661) with

```php
            'PROJECT' => DB::table('task_management_projects')
                ->where('id', $id)
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->where('syear', $context['syear'])
                ->exists()
                && \App\Services\TaskManagement\ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->canSeeId($id, (string) $context['syear']),
            'WORKSTREAM' => tap(DB::table('task_management_workstreams as w')
                ->join('task_management_projects as p', 'p.id', '=', 'w.project_id')
                ->where('w.id', $id)
                ->where('p.sub_institute_id', $context['sub_institute_id'])
                ->where('p.syear', $context['syear']),
                fn ($query) => \App\Services\TaskManagement\ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->whereVisible($query, 'p'))->exists(),
```

(`$context` is the array every `ResolvesTaskContext` method receives: `user_id`, `sub_institute_id`, `syear`.) Re-run `CalendarFeedLinkedEventsTest` after.

## 10. The bulk task import files tasks into any project by code or name (RECOMMENDED; census, CONTRACT D12)

`app/Http/Controllers/front_desk/BulkTaskController.php`: `resolveProjectId()` (line 675) turns the CSV's project cell into a project of the organisation by code, then by name, and `attachTaskToProject()` (line 699) inserts the link directly into `task_management_project_tasks`. A person who knows (or guesses) the code of a Support Project they may not see can therefore file tasks into it, and the import answers "Project code not found" only for codes that do not exist. (The one-home rule, D2, cannot be broken here: the imported task is new and has no other home.) Change the signature and the end of `resolveProjectId`:

```php
    private function resolveProjectId($subInstituteId, string $projectRef, $userId = 0): ?int
```

and replace its last line, `return $project ? (int) $project->id : null;`, with

```php
        // A Support Project the importer may not see is "not found", like another organisation's (Docs/support-projects/CONTRACT.md D12).
        if ($project && ! \App\Services\TaskManagement\ProjectVisibility::for((int) $userId, (int) $subInstituteId)->canSee($project)) {
            return null;
        }

        return $project ? (int) $project->id : null;
```

and at the call site (line 164) pass the person: `$projectId = $this->resolveProjectId($sub_institute_id, $projectRef, $user_id);` (`$user_id` is set at line 43 of the same `import()` method, which spans lines 39-443, and is already used at line 417.) Caveat, read in source: line 43 takes `user_id` from the request (`$request->user_id`), as every other use in this legacy importer does, so this check is exactly as strong as the importer's own identity handling; hardening that is outside this effort. No test of this importer exists today.

## 11. `WorkstreamRecordController` still resolves a workstream by tenant only (OPTIONAL; census; status code only)

`app/Http/Controllers/Api/TaskManagement/WorkstreamRecordController.php` uses `ResolvesWorkstreamScope` unchanged. Its routes are all WRITES (members, statements, deliverables, checkpoints, KPIs, risks, workstream-level dependencies) behind `task.permission:workstream.manage` and the controller's own project-authority check, so a stranger is refused anyway; the only difference from "not found" is the status code (403 or 422 instead of 404) for a person who holds `workstream.manage` and names the id of a hidden Support Project's workstream. To make it the same answer as everywhere else, give it the same two overrides `WorkstreamController` has (lines 40-66 there): add `use App\Services\TaskManagement\ProjectVisibility;` and replace `use ResolvesWorkstreamScope;` with

```php
    use ResolvesWorkstreamScope {
        projectScope as private tenantProjectScope;
        workstreamScope as private tenantWorkstreamScope;
    }

    protected function projectScope(array $context, int $projectId): ?object
    {
        $project = $this->tenantProjectScope($context, $projectId);

        return $project !== null && ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->canSee($project) ? $project : null;
    }

    protected function workstreamScope(array $context, int $workstreamId): ?object
    {
        $scope = $this->tenantWorkstreamScope($context, $workstreamId);
        if ($scope === null) {
            return null;
        }

        $project = (object) ['id' => $scope->project_id, 'created_by' => $scope->project_created_by, 'manager_id' => $scope->manager_id, 'sponsor_id' => $scope->sponsor_id];

        return ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->canSee($project) ? $scope : null;
    }
```

No test of this controller exists today (grep of `tests/`).

## 12. Readers the census found and that need NO splice from me (listed so nobody searches for them again)

* `app/Domain/Reports/TaskManagement/TaskManagementReportModules.php` (line 197, the report builder's "projects" table): a report over projects lists Support Projects to anyone holding the Reports right. NOT touched: the file has another session's uncommitted changes. A row filter in the report definition (`ProjectVisibility::visibleSql('<alias>')`) is the fix; decide with the reports owner.
* `app/Domain/AI/Examples/Sources/TaskSources.php` (line 214, the AI examples source "Projects"): lists the non-archived projects of the organisation for the AI examples; administrator-scoped by `AiRequestScope`. Left.
* `app/Http/Controllers/Api/TaskManagement/AuditLogController.php` (line 175, the `project_id` filter): filters audit rows by the tasks a project holds; the audit viewer is for auditors, who see every task event anyway. Left.
* `app/Http/Controllers/Api/TaskManagement/MyTasksController.php::show` (line 198) and `LinkedTaskService::visibleToSql` (line 200): a task filed in ANY project of the organisation can be opened by id by anybody of the organisation ("the list's rule, so the detail is no stricter"). That includes the tasks of a Support Project. D12 hides the project RECORD, not its tasks; the Gantt feed already shows a task only to people who may see it by the Dashboard's own rules. `LinkedTaskService.php` is not mine to edit. See "Contract questions" 19 in the report (and 20 for the project name on a person's own task chip, splice 8 d).
* `WorkstreamRollup`, `DepartmentMergeService`, `DepartmentsDedupe`, `OrganisationReferences`: no route returns their project rows to a person (rollups are reached only through the already gated project and workstream routes; the other three are maintenance and reference-guard code).

## 13. For the lead's information, not splices

* `app/Services/TaskManagement/LinkedTaskService.php`, `TaskPublisher.php`, `ProcessController.php`, `DepartmentProcess*` were not touched (only `LinkedTaskService`'s public statics and methods are called).
* No change to `routes/platform.php` is needed: the new routes are required from `routes/api.php`, like `routes/audit.php`.
* `config/menu_rights_enforcement.php`: when the owner wants the D1 shadow log to count writes on the Support Projects screen, add one rule for `api/support-projects`, `api/support-projects/*` with `'menu' => '/module/crm/support/projects'`; the routes already ask for the right themselves (`platformright`), so this is only for the report.
