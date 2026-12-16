"""
Applies the splices of Docs/support-projects/briefs/A-splices.md that the lead accepted on 16 Dec 2026 (1, 2, 4, 6, 7, 8 a-c, 9, 10) to files that are NOT part of the Track A set.

    python -I Docs/support-projects/_evidence/e2e/sp_apply_splices.py [--dry-run]

Every edit is "old text must occur exactly once, new text replaces it". A file keeps its own line endings and BOM (routes/api.php and the two CRM controllers are CRLF; the rest LF). An edit
whose new text is already present is reported as "already applied" and skipped, so a second run changes nothing. Nothing is written when any old text is missing or ambiguous.
Not applied on purpose (owner's word or optional): 3 (milestone routes), 5 (backlog), 8 d (names on a person's own chips), 11 (workstream record controller).
"""
import sys

ROOT = "C:/Users/MILAN/Downloads/hp_erp/"
DRY = "--dry-run" in sys.argv

EDITS = []  # (relative path, label, old, new)


def edit(path, label, old, new):
    EDITS.append((path, label, old, new))


# ---- 1. routes/api.php: the one require line --------------------------------------------------------------------------------------------------------------------------------
edit(
    "routes/api.php", "splice 1: require routes/support_projects.php",
    "require __DIR__.'/audit.php';",
    "require __DIR__.'/audit.php';\n"
    "\n"
    "// SUPPORT PROJECTS AND THE GANTT (/api/support-projects/..., /api/task-management/gantt, /schedule/batch, /projects/{id}/implementations): Docs/support-projects/CONTRACT.md section 5.\n"
    "// Its own file, so the routes of this effort are read in one place. Required last: it declares its own prefixes, and the existing `/task-management/...` routes above it are untouched.\n"
    "require __DIR__.'/support_projects.php';",
)

# ---- 2. WorkspaceController::canEditTask follows the one rule -------------------------------------------------------------------------------------------------------------------
edit(
    "app/Http/Controllers/Api/TaskManagement/WorkspaceController.php", "splice 2: Dashboard save uses TaskEditAccess::can",
    "    private function canEditTask(array $context, object $task): bool\n"
    "    {\n"
    "        $userId = $context['user_id'];\n"
    "\n"
    "        if ((int) $task->task_allocated_to === $userId\n"
    "            || (int) $task->task_allocated === $userId\n"
    "            || (int) $task->created_by === $userId) {\n"
    "            return true;\n"
    "        }\n"
    "\n"
    "        return SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED);\n"
    "    }\n",
    "    private function canEditTask(array $context, object $task): bool\n"
    "    {\n"
    "        // One rule for every writer of a task (Docs/support-projects/CONTRACT.md D5): the task's own people, a privileged person, and the person who runs a live project that holds it.\n"
    "        return \\App\\Services\\TaskManagement\\TaskEditAccess::can((int) $context['user_id'], $task);\n"
    "    }\n",
)

# ---- 4. global search ----------------------------------------------------------------------------------------------------------------------------------------------------------
edit(
    "app/Http/Controllers/Api/TaskManagement/GlobalSearchController.php", "splice 4: global search names only visible projects",
    "        $projects = DB::table('task_management_projects')\n"
    "            ->where('sub_institute_id', $sid)\n"
    "            ->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('code', 'like', $term))\n"
    "            ->orderBy('name')\n"
    "            ->limit($limit)\n",
    "        $projectsQuery = DB::table('task_management_projects')\n"
    "            ->where('sub_institute_id', $sid)\n"
    "            ->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('code', 'like', $term));\n"
    "        // A Support Project is named only to the people who may see it (Docs/support-projects/CONTRACT.md D12).\n"
    "        \\App\\Services\\TaskManagement\\ProjectVisibility::for((int) $context['user_id'], (int) $sid)->whereVisible($projectsQuery, 'task_management_projects');\n"
    "        $projects = $projectsQuery\n"
    "            ->orderBy('name')\n"
    "            ->limit($limit)\n",
)

# ---- 7. CRM linked-projects lists ------------------------------------------------------------------------------------------------------------------------------------------------
for path, column, whose in (
    ("app/Http/Controllers/Api/Crm/CrmOrganizationController.php", "crm_organization_id", "its customer is this very organisation"),
    ("app/Http/Controllers/Api/Crm/CrmOpportunityController.php", "crm_opportunity_id", "its customer is this opportunity's organisation"),
):
    edit(
        path, f"splice 7: CRM linked projects ({column})",
        "        $rows = DB::table('task_management_projects')\n"
        f"            ->where('{column}', $id)\n"
        "            ->where('sub_institute_id', $identity['sub_institute_id'])\n"
        "            ->orderByDesc('updated_at')\n"
        "            ->get(['id', 'code', 'name', 'status', 'priority']);\n",
        "        $projectsQuery = DB::table('task_management_projects')\n"
        f"            ->where('{column}', $id)\n"
        "            ->where('sub_institute_id', $identity['sub_institute_id'])\n"
        "            ->orderByDesc('updated_at');\n"
        f"        // A Support Project is named only to the people who may see it (Docs/support-projects/CONTRACT.md D12); {whose}.\n"
        "        \\App\\Services\\TaskManagement\\ProjectVisibility::for((int) $identity['user_id'], (int) $identity['sub_institute_id'])->whereVisible($projectsQuery, 'task_management_projects');\n"
        "        $rows = $projectsQuery->get(['id', 'code', 'name', 'status', 'priority']);\n",
    )

# ---- 8 a-c. calendar feed milestones and checkpoints -------------------------------------------------------------------------------------------------------------------------------
CAL = "app/Services/TaskManagement/CalendarFeedService.php"
edit(
    CAL, "splice 8a: range() passes the viewer to milestones and checkpoints",
    "            ...$this->milestones($from, $to, $subInstituteId, $syear, $visibleOwners),\n"
    "            ...$this->checkpoints($from, $to, $subInstituteId, $syear, $visibleOwners),\n",
    "            ...$this->milestones($from, $to, $subInstituteId, $syear, $visibleOwners, $viewerId),\n"
    "            ...$this->checkpoints($from, $to, $subInstituteId, $syear, $visibleOwners, $viewerId),\n",
)
edit(
    CAL, "splice 8b: milestones() hides a Support Project the viewer may not see",
    "    private function milestones(string $from, string $to, int $subInstituteId, string $syear, ?array $visibleOwners): array\n",
    "    private function milestones(string $from, string $to, int $subInstituteId, string $syear, ?array $visibleOwners, int $viewerId): array\n",
)
edit(
    CAL, "splice 8b: milestones() visibility condition",
    "                DB::raw('COALESCE(proj_department.department, creator_department.department) as department_name'),\n"
    "            ]);\n"
    "\n"
    "        if ($visibleOwners !== null) {\n"
    "            $query->whereIn('m.created_by', $visibleOwners);\n",
    "                DB::raw('COALESCE(proj_department.department, creator_department.department) as department_name'),\n"
    "            ]);\n"
    "\n"
    "        // A Support Project's milestones are shown only to the people who may see the project (Docs/support-projects/CONTRACT.md D12).\n"
    "        ProjectVisibility::for($viewerId, $subInstituteId)->whereVisible($query, 'proj');\n"
    "\n"
    "        if ($visibleOwners !== null) {\n"
    "            $query->whereIn('m.created_by', $visibleOwners);\n",
)
edit(
    CAL, "splice 8c: checkpoints() hides a Support Project the viewer may not see",
    "    private function checkpoints(string $from, string $to, int $subInstituteId, string $syear, ?array $visibleOwners): array\n",
    "    private function checkpoints(string $from, string $to, int $subInstituteId, string $syear, ?array $visibleOwners, int $viewerId): array\n",
)
edit(
    CAL, "splice 8c: checkpoints() visibility condition",
    "                DB::raw('COALESCE(w.owner_id, c.created_by) as effective_owner_id'),\n"
    "            ]);\n"
    "\n"
    "        if ($visibleOwners !== null) {\n"
    "            $query->whereIn(DB::raw('COALESCE(w.owner_id, c.created_by)'), $visibleOwners);\n",
    "                DB::raw('COALESCE(w.owner_id, c.created_by) as effective_owner_id'),\n"
    "            ]);\n"
    "\n"
    "        // A Support Project's checkpoints are shown only to the people who may see the project (Docs/support-projects/CONTRACT.md D12).\n"
    "        ProjectVisibility::for($viewerId, $subInstituteId)->whereVisible($query, 'p');\n"
    "\n"
    "        if ($visibleOwners !== null) {\n"
    "            $query->whereIn(DB::raw('COALESCE(w.owner_id, c.created_by)'), $visibleOwners);\n",
)

# ---- 9. calendar event links ---------------------------------------------------------------------------------------------------------------------------------------------------
edit(
    "app/Http/Controllers/Api/TaskManagement/CalendarController.php", "splice 9: an event cannot be linked to a project the person may not see",
    "            'PROJECT' => DB::table('task_management_projects')\n"
    "                ->where('id', $id)\n"
    "                ->where('sub_institute_id', $context['sub_institute_id'])\n"
    "                ->where('syear', $context['syear'])\n"
    "                ->exists(),\n"
    "            'WORKSTREAM' => DB::table('task_management_workstreams as w')\n"
    "                ->join('task_management_projects as p', 'p.id', '=', 'w.project_id')\n"
    "                ->where('w.id', $id)\n"
    "                ->where('p.sub_institute_id', $context['sub_institute_id'])\n"
    "                ->where('p.syear', $context['syear'])\n"
    "                ->exists(),\n",
    "            'PROJECT' => DB::table('task_management_projects')\n"
    "                ->where('id', $id)\n"
    "                ->where('sub_institute_id', $context['sub_institute_id'])\n"
    "                ->where('syear', $context['syear'])\n"
    "                ->exists()\n"
    "                && \\App\\Services\\TaskManagement\\ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->canSeeId($id, (string) $context['syear']),\n"
    "            'WORKSTREAM' => tap(DB::table('task_management_workstreams as w')\n"
    "                ->join('task_management_projects as p', 'p.id', '=', 'w.project_id')\n"
    "                ->where('w.id', $id)\n"
    "                ->where('p.sub_institute_id', $context['sub_institute_id'])\n"
    "                ->where('p.syear', $context['syear']),\n"
    "                fn ($query) => \\App\\Services\\TaskManagement\\ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->whereVisible($query, 'p'))->exists(),\n",
)

# ---- 10. bulk task import -----------------------------------------------------------------------------------------------------------------------------------------------------
BULK = "app/Http/Controllers/front_desk/BulkTaskController.php"
edit(
    BULK, "splice 10a: resolveProjectId takes the person",
    "    private function resolveProjectId($subInstituteId, string $projectRef): ?int\n",
    "    private function resolveProjectId($subInstituteId, string $projectRef, $userId = 0): ?int\n",
)
edit(
    BULK, "splice 10b: a Support Project the importer may not see is 'not found'",
    "        return $project ? (int) $project->id : null;\n"
    "    }\n"
    "\n"
    "    /**\n"
    "     * Link an imported task to its project",
    "        // A Support Project the importer may not see is \"not found\", like another organisation's (Docs/support-projects/CONTRACT.md D12).\n"
    "        if ($project && ! \\App\\Services\\TaskManagement\\ProjectVisibility::for((int) $userId, (int) $subInstituteId)->canSee($project)) {\n"
    "            return null;\n"
    "        }\n"
    "\n"
    "        return $project ? (int) $project->id : null;\n"
    "    }\n"
    "\n"
    "    /**\n"
    "     * Link an imported task to its project",
)
edit(
    BULK, "splice 10c: the call site passes the person",
    "$projectId = $this->resolveProjectId($sub_institute_id, $projectRef);",
    "$projectId = $this->resolveProjectId($sub_institute_id, $projectRef, $user_id);",
)

# ---- 6. DB-CHANGELOG rows (appended after row 128) -----------------------------------------------------------------------------------------------------------------------------
ROWS = [
    "| 129 | Support Projects (Docs/support-projects, NOT CRM), migration 1 of 3 | `2027_01_20_090000_add_support_project_columns_to_task_management_projects` | `task_management_projects` gains `project_kind` VARCHAR(20) NOT NULL DEFAULT 'STANDARD', `parent_project_id` BIGINT UNSIGNED NULL, KEY `tm_projects_tenant_kind_idx` (sub_institute_id, project_kind), KEY `tm_projects_parent_idx` (parent_project_id). No data is updated: every existing project reads STANDARD. Raw ALTER (one statement) for mysql/mariadb, Blueprint for sqlite; each column and key is checked on its own, so a re-run adds only what is missing | dev: not yet | live: not yet (needs the owner's go + the zz_probe_ rehearsal) | `SHOW CREATE TABLE task_management_projects` and `SELECT project_kind, COUNT(*) FROM task_management_projects GROUP BY 1` on both hosts, saved under Docs/support-projects/_evidence/db/ | `down()` drops the two keys and the two columns (tested on sqlite) | dev: no go needed; live: the owner's go |",
    "| 130 | Support Projects, migration 2 of 3 | `2027_01_20_090100_create_task_management_project_tickets_table` | NEW `task_management_project_tickets` (id, sub_institute_id, project_id, ticket_id, created_by, created_at, updated_at; UNIQUE (sub_institute_id, ticket_id); KEY (sub_institute_id, project_id); no foreign keys; utf8mb4_unicode_ci stated; NULL DEFAULT NULL timestamps) | dev: not yet | live: not yet (go + probe) | `SHOW CREATE TABLE task_management_project_tickets` | `down()` drops the table | as above |",
    "| 131 | Support Projects, migration 3 of 3 | `2027_01_20_090200_add_support_projects_menu_row` (data in a migration, like row 116) | ONE new leaf row in `tblmenumaster_g2g`: \"Support Projects\", `/module/crm/support/projects`, under the Support root (`/module/crm/support`), level root+1, status 1, tenant list ''. View/Add/Edit/Delete for the Administrator profile ONLY, in the organisations for which the Support root is visible (status 1 and an empty list or a list naming the organisation: on both real hosts, organisation 6 only). No ancestor row, no other profile, no existing right overwritten | dev: not yet | live: not yet (go + probe of both tables) | the leaf row and its rights rows by `access_link`; `SELECT profile_id, can_view, can_add, can_edit, can_delete FROM tblgroupwise_rights_g2g WHERE menu_id = <leaf id>` | `down()` removes the Administrators' grants and the row, and keeps both when another profile was given a right on it | as above |",
]


def read(path):
    raw = open(ROOT + path, "rb").read()
    crlf = raw.count(b"\r\n")
    eol = "\r\n" if crlf > 0 and crlf >= raw.count(b"\n") - crlf else "\n"
    bom = raw.startswith(b"\xef\xbb\xbf")
    text = raw[3:].decode("utf-8") if bom else raw.decode("utf-8")
    return text, eol, bom


def write(path, text, bom):
    data = text.encode("utf-8")
    open(ROOT + path, "wb").write((b"\xef\xbb\xbf" if bom else b"") + data)


problems = []
plan = {}  # path -> (text, eol, bom, [labels applied])
for path, label, old, new in EDITS:
    if path not in plan:
        text, eol, bom = read(path)
        plan[path] = [text, eol, bom, []]
    text, eol, bom, done = plan[path]
    old_f, new_f = old.replace("\n", eol), new.replace("\n", eol)
    # Already applied = the NEW text is present. (The first version tested "new present and old absent", which re-applied every edit whose old text is a prefix or a line of its new
    # text: splices 1 and 10b were applied twice on the 16 Dec 2026 second run and repaired by hand. Never test idempotence on the old text.)
    if text.count(new_f) >= 1:
        print(f"already applied: {label}")
        continue
    if text.count(old_f) != 1:
        problems.append(f"{label}: old text occurs {text.count(old_f)} times in {path}")
        continue
    plan[path][0] = text.replace(old_f, new_f, 1)
    done.append(label)

# DB-CHANGELOG
CL = "docs/agentic-crm/DB-CHANGELOG.md"
text, eol, bom = read(CL)
if "| 129 | Support Projects (Docs/support-projects" in text:
    print("already applied: splice 6 DB-CHANGELOG rows")
else:
    lines = text.split(eol)
    idx = [i for i, l in enumerate(lines) if l.startswith("| 128 |")]
    if len(idx) != 1:
        problems.append(f"DB-CHANGELOG: row 128 found {len(idx)} times")
    elif any(l.startswith("| 129 |") for l in lines):
        problems.append("DB-CHANGELOG: a row 129 already exists (another session): renumber the three rows by hand")
    else:
        lines[idx[0] + 1:idx[0] + 1] = ROWS
        plan[CL] = [eol.join(lines), eol, bom, ["splice 6: DB-CHANGELOG rows 129-131"]]

if problems:
    print("NOTHING WRITTEN. Problems:")
    for p in problems:
        print("  -", p)
    sys.exit(1)

for path, (text, eol, bom, done) in plan.items():
    if not done:
        continue
    if not DRY:
        write(path, text, bom)
    print(("would write " if DRY else "wrote ") + f"{path} ({'CRLF' if eol == chr(13) + chr(10) else 'LF'}): " + "; ".join(done))
print("dry run: nothing written" if DRY else "done")
