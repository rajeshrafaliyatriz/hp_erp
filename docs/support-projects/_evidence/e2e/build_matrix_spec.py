"""
build_matrix_spec.py - AUTHORING aid for matrix_spec.json (Track C, C4). It writes the spec; it does not decide anything the spec asserts at run time, and it never calls the code under test.

    python -I build_matrix_spec.py            -> writes matrix_spec.json next to this file, then run `python -I sp_matrix.py --lint`

THE TABLE BELOW IS WRITTEN BY HAND. Each expectation is derived from one of three sources, named in the case's `basis` and `strength`:
  contract   CONTRACT.md section 5 (the endpoints), section 6 (who may do what; "another tenant's id is always 404, never 403") and D12 (the menu right per verb, project authority = creator /
             manager / sponsor, visibility of a SUPPORT project: creator, manager, sponsor, members, a holder of the Support Projects view right, or a TASK_PRIVILEGED viewer)
  code       today's code, read in source (and so true now AND after the backend lands, unless the contract changes it): TaskPermissionMiddleware (ELEVATED = SubjectAuthority::TASK_PRIVILEGED:
             administrator, hr_manager, hr_executive, executive, reporting_manager, department_head), TaskEditAccess (assignee / giver / creator / privileged), ResolvesTaskContext (tenant from the
             token's user), RequirePlatformRight (403 without the right)
  inferred   my reading where the contract is silent; the runner reports a mismatch like any other, the lead decides which side is right
The RIGHTS of each persona are the lead's sp_sentinel_grant.php plan (tenants A, B, C) and Track C's sp_hier_grant.php plan (shape D), copied here by hand:
    Administrator   Support Projects: view add edit delete   Tickets: view add edit delete
    Department head Support Projects: view add edit          Tickets: view
    Employee        Support Projects: view                   Tickets: none
    "plain"         nothing at all
A delegate (d_ga_in_b1, d_ga_in_b2) is the group admin INSIDE a branch, on that branch's Administrator profile.
"""
import json
import os

HERE = os.path.dirname(os.path.abspath(__file__))
ADMIN_R = {"projects": ["view", "add", "edit", "delete"], "tickets": ["view", "add", "edit", "delete"]}
HEAD_R = {"projects": ["view", "add", "edit"], "tickets": ["view"]}
EMP_R = {"projects": ["view"], "tickets": []}
NONE_R = {"projects": [], "tickets": []}


def P(tenant, profile, role, rights, note=""):
    return {"tenant": tenant, "profile": profile, "role": role, "rights": rights, "note": note}


PERSONAS = {
    "a_admin": P(99601, "A_admin", "administrator", ADMIN_R, "creator of the world's project and tasks"),
    "a_lead": P(99601, "A_head", "department_head", HEAD_R, "manager of the project, giver of the tasks, heads Customer Support"),
    "a_agent1": P(99601, "A_emp", "employee", EMP_R, "assignee of the three tasks"),
    "a_agent2": P(99601, "A_emp", "employee", EMP_R, "member of the project, no relation to the tasks"),
    "a_sales": P(99601, "A_emp", "employee", EMP_R, "no relation"),
    "a_dev": P(99601, "A_emp", "employee", EMP_R, "no relation"),
    "a_plain": P(99601, "A_plain", "employee", NONE_R, "no rights at all"),
    "b_admin": P(99602, "B_admin", "administrator", ADMIN_R, "another tenant (no department called Support)"),
    "b_lead": P(99602, "B_head", "department_head", HEAD_R, ""),
    "b_agent": P(99602, "B_emp", "employee", EMP_R, ""),
    "b_eng": P(99602, "B_emp", "employee", EMP_R, ""),
    "c_admin": P(99603, "C_admin", "administrator", ADMIN_R, "a flat company: no departments"),
    "c_emp1": P(99603, "C_emp", "employee", EMP_R, ""),
    "c_emp2": P(99603, "C_emp", "employee", EMP_R, ""),
    "d_ga": P(99604, "HQ_admin", "administrator", ADMIN_R, "the group admin's HOME token: the parent tenant"),
    "d_pa": P(99604, "HQ_admin", "administrator", ADMIN_R, "an administrator of the parent who is NOT a group admin"),
    "d_pe": P(99604, "HQ_emp", "employee", EMP_R, "an employee of the parent"),
    "d1_admin": P(99605, "B1_admin", "administrator", ADMIN_R, "branch 1: creator of the world and of the Support Project, its sponsor"),
    "d1_lead": P(99605, "B1_head", "department_head", HEAD_R, "branch 1: heads Helpdesk, manager of the project, giver of the tasks"),
    "d1_agent1": P(99605, "B1_emp", "employee", EMP_R, "branch 1: assignee of the tasks, member of the Support Project"),
    "d1_agent2": P(99605, "B1_emp", "employee", EMP_R, "branch 1: member of the Support Project, no relation to the tasks"),
    "d1_impl": P(99605, "B1_emp", "employee", EMP_R, "branch 1: Implementation, not a member of the Support Project"),
    "d1_plain": P(99605, "B1_plain", "employee", NONE_R, "branch 1: no rights, not a member"),
    "d2_admin": P(99606, "B2_admin", "administrator", ADMIN_R, "branch 2"),
    "d2_lead": P(99606, "B2_head", "department_head", HEAD_R, "branch 2: heads Client Care"),
    "d2_agent": P(99606, "B2_emp", "employee", EMP_R, "branch 2: assignee of the tasks"),
    "d2_rollout": P(99606, "B2_emp", "employee", EMP_R, "branch 2: Rollout"),
    "d2_plain": P(99606, "B2_plain", "employee", NONE_R, "branch 2: no rights"),
    "d_ga_in_b1": P(99605, "B1_admin", "administrator", ADMIN_R, "the group admin as the DELEGATE of branch 1"),
    "d_ga_in_b2": P(99606, "B2_admin", "administrator", ADMIN_R, "the group admin as the DELEGATE of branch 2"),
}
A = ["a_admin", "a_lead", "a_agent1", "a_agent2", "a_sales", "a_dev", "a_plain"]
B = ["b_admin", "b_lead", "b_agent", "b_eng"]
C = ["c_admin", "c_emp1", "c_emp2"]
DP = ["d_ga", "d_pa", "d_pe"]
D1 = ["d1_admin", "d1_lead", "d1_agent1", "d1_agent2", "d1_impl", "d1_plain"]
D2 = ["d2_admin", "d2_lead", "d2_agent", "d2_rollout", "d2_plain"]
DEL = ["d_ga_in_b1", "d_ga_in_b2"]
ALL = A + B + C + DP + D1 + D2 + DEL
TENANT = {p: v["tenant"] for p, v in PERSONAS.items()}
WORLD = {  # whose tenant owns which world (so "everybody else" is the other tenants)
    99601: A, 99602: B, 99603: C, 99604: DP, 99605: D1 + ["d_ga_in_b1"], 99606: D2 + ["d_ga_in_b2"],
}


def others(tenant, only_privileged=False):
    out = [p for p in ALL if TENANT[p] != tenant]
    return [p for p in out if PERSONAS[p]["role"] == "administrator"] if only_privileged else out


def E(code, *groups):
    return {p: code for g in groups for p in g}


def merge(*ds):
    out = {}
    for d in ds:
        out.update(d)
    return out


VARIABLES = {
    "a_project": "lead:world.project", "a_task": "lead:world.tasks.due_only", "a_task_range": "lead:world.tasks.start_and_due",
    "dp_project": "hier:world.parent.project", "dp_task": "hier:world.parent.tasks.due_only",
    "d1_project": "hier:world.b1.project", "d1_task": "hier:world.b1.tasks.due_only", "d2_project": "hier:world.b2.project", "d2_task": "hier:world.b2.tasks.due_only",
    "d1_sp": "hier:support_world.b1.project", "d2_sp": "hier:support_world.b2.project", "d1_sp_task": "hier:support_world.b1.tasks.due_only",
    "d1_ticket": "hier:crm.tickets.B1A", "d2_ticket": "hier:crm.tickets.B2A", "d1_org": "hier:crm.organisations.B1A", "d2_org": "hier:crm.organisations.B2A",
    "d1_lead_id": "hier:users.d1_lead", "d1_admin_id": "hier:users.d1_admin",
}
CASES = []


def case(**kw):
    kw.setdefault("tags", [])
    CASES.append(kw)


# ================================================================================================= EXISTING ENDPOINTS (true now and after the backend lands)
case(id="EX-01", endpoint="GET /api/task-management/projects", method="GET", path="/api/task-management/projects", tags=["existing"], strength="code",
     basis="ProjectController::index has no rights check: every signed-in person of any tenant gets 200 for their OWN tenant's list",
     expect=E(200, ALL))
case(id="EX-01b", endpoint="GET /api/task-management/projects (isolation, branch 1 and its delegate)", method="GET", path="/api/task-management/projects", tags=["existing", "isolation"], strength="code",
     basis="the list is filtered by the token user's tenant: it shows branch 1's project and none of branch 2's, the parent's or tenant A's",
     expect=E(200, D1, ["d_ga_in_b1"]),
     asserts=[{"present": [{"path": "data.projects[*].id", "values": ["{d1_project}"]}], "absent": [{"path": "data.projects[*].id", "values": ["{d2_project}", "{dp_project}", "{a_project}"]}]}],
     needs=["d1_project", "d2_project", "dp_project"])
case(id="EX-01c", endpoint="GET /api/task-management/projects (isolation, branch 2 and its delegate)", method="GET", path="/api/task-management/projects", tags=["existing", "isolation"], strength="code",
     basis="same rule for branch 2", expect=E(200, D2, ["d_ga_in_b2"]),
     asserts=[{"present": [{"path": "data.projects[*].id", "values": ["{d2_project}"]}], "absent": [{"path": "data.projects[*].id", "values": ["{d1_project}", "{dp_project}", "{a_project}"]}]}],
     needs=["d1_project", "d2_project", "dp_project"])
case(id="EX-01d", endpoint="GET /api/task-management/projects (isolation, the parent and its group admin's home token)", method="GET", path="/api/task-management/projects", tags=["existing", "isolation"], strength="code",
     basis="the PARENT tenant does not see its branches' projects (CONTRACT section 9: invisible to the other branch and to the parent)", expect=E(200, DP),
     asserts=[{"present": [{"path": "data.projects[*].id", "values": ["{dp_project}"]}], "absent": [{"path": "data.projects[*].id", "values": ["{d1_project}", "{d2_project}"]}]}],
     needs=["d1_project", "d2_project", "dp_project"])
case(id="EX-01e", endpoint="GET /api/task-management/projects (isolation, tenant A)", method="GET", path="/api/task-management/projects", tags=["existing", "isolation"], strength="code",
     basis="tenant A sees its own project and none of shape D's", expect=E(200, A),
     asserts=[{"present": [{"path": "data.projects[*].id", "values": ["{a_project}"]}], "absent": [{"path": "data.projects[*].id", "values": ["{d1_project}", "{d2_project}", "{dp_project}"]}]}],
     needs=["a_project", "d1_project"])
case(id="EX-10", endpoint="GET /api/task-management/projects/options", method="GET", path="/api/task-management/projects/options", tags=["existing"], strength="code",
     basis="ProjectController::options: tenant-scoped, no rights check", expect=E(200, ALL))


def detail_pair(cid, label, var, own, tag="existing"):
    case(id=cid, endpoint=f"GET /api/task-management/projects/{{{label}}}", method="GET", path="/api/task-management/projects/{%s}" % var, tags=[tag], strength="code", needs=[var],
         basis="ProjectController::show: findProject is scoped to the token user's tenant and year; a STANDARD project has no visibility rule (CONTRACT D1: STANDARD projects keep working exactly as today)", expect=E(200, own))
    case(id=cid + "x", endpoint=f"GET /api/task-management/projects/{{{label}}} (another tenant's id)", method="GET", path="/api/task-management/projects/{%s}" % var, tags=[tag, "cross-tenant"], strength="contract", needs=[var],
         cross_tenant=True, basis="CONTRACT section 6: another tenant's id is always 404, never 403 (ProjectController::show answers 404 'Project not found.')", expect=E(404, [p for p in ALL if p not in own]))


detail_pair("EX-02", "d1_project", "d1_project", D1 + ["d_ga_in_b1"])
detail_pair("EX-03", "d2_project", "d2_project", D2 + ["d_ga_in_b2"])
detail_pair("EX-04", "dp_project", "dp_project", DP)
detail_pair("EX-05", "a_project", "a_project", A)
case(id="EX-06", endpoint="GET /api/task-management/projects/999999999 (no such project)", method="GET", path="/api/task-management/projects/999999999", tags=["existing"], strength="code",
     basis="an id that exists nowhere is answered exactly like another tenant's id: 404", expect=E(404, ["d1_admin", "d1_agent1", "d2_admin", "d_pa", "a_admin", "b_admin"]))


def schedule_cases(cid, var, tenant_label, ok, refused, creator_note):
    case(id=cid + "r", endpoint=f"GET /api/task-management/workspace/{{{var}}}/schedule", method="GET", path="/api/task-management/workspace/{%s}/schedule" % var, tags=["existing"], strength="code", needs=[var],
         basis="TaskScheduleController::show reads the task of the token user's tenant: 200 for anybody of that tenant, whatever their role", expect=E(200, ok, refused))
    case(id=cid + "rx", endpoint=f"GET /api/task-management/workspace/{{{var}}}/schedule (another tenant's task)", method="GET", path="/api/task-management/workspace/{%s}/schedule" % var, tags=["existing", "cross-tenant"],
         strength="contract", needs=[var], cross_tenant=True, basis="CONTRACT section 6, DT-08: another tenant's id is 404 ('Task not found.')", expect=E(404, [p for p in ALL if p not in ok + refused]))
    case(id=cid + "w", endpoint=f"PUT /api/task-management/workspace/{{{var}}}/schedule (own tenant)", method="PUT", path="/api/task-management/workspace/{%s}/schedule" % var, body={"estimated_hours": 2},
         tags=["existing", "schedule"], strength="code", needs=[var],
         basis=f"TaskEditAccess::can: the task's assignee, its giver, its creator, or a TASK_PRIVILEGED role may change its schedule; nobody else (403 'You can change a task only if it is yours, you gave it, or you created it.'). {creator_note}",
         expect=merge(E(200, ok), E(403, refused)))
    case(id=cid + "wx", endpoint=f"PUT /api/task-management/workspace/{{{var}}}/schedule (another tenant's task)", method="PUT", path="/api/task-management/workspace/{%s}/schedule" % var, body={"estimated_hours": 2},
         tags=["existing", "cross-tenant", "schedule"], strength="contract", needs=[var], cross_tenant=True,
         basis="CONTRACT section 6 and DT-08: a privileged stranger from another tenant still gets 404 (the task is looked up in the token user's own tenant, so it is not found)",
         expect=E(404, others(TENANT[ok[0]], True)))


schedule_cases("SCH-A", "a_task", "A", ["a_admin", "a_lead", "a_agent1"], ["a_agent2", "a_sales", "a_dev", "a_plain"], "A: creator a_admin, giver a_lead, assignee a_agent1.")
schedule_cases("SCH-D1", "d1_task", "D1", ["d1_admin", "d1_lead", "d1_agent1", "d_ga_in_b1"], ["d1_agent2", "d1_impl", "d1_plain"], "Branch 1: creator d1_admin, giver d1_lead, assignee d1_agent1; the delegate is the branch's administrator.")
schedule_cases("SCH-D2", "d2_task", "D2", ["d2_admin", "d2_lead", "d2_agent", "d_ga_in_b2"], ["d2_rollout", "d2_plain"], "Branch 2: creator d2_admin, giver d2_lead, assignee d2_agent.")
schedule_cases("SCH-DP", "dp_task", "DP", ["d_pa", "d_ga", "d_pe"], [], "Parent: creator d_pa, giver d_ga (the group admin's home user), assignee d_pe.")
case(id="SCH-06", endpoint="PUT /api/task-management/workspace/{d1_task}/schedule (start after due)", method="PUT", path="/api/task-management/workspace/{d1_task}/schedule",
     body={"planned_start_date": "2026-12-20", "due_date": "2026-12-18"}, tags=["existing", "schedule"], strength="contract", needs=["d1_task"],
     basis="DT-06: start after due is 422 and nothing is written. Asked only of people who pass the access rule, so the order of the checks does not matter", expect=E(422, ["d1_admin", "d1_lead", "d1_agent1", "d_ga_in_b1"]))
case(id="DEP-01", endpoint="GET /api/task-management/dependencies", method="GET", path="/api/task-management/dependencies", tags=["existing"], strength="code",
     basis="DependencyController::index is not gated (routes/api.php: 'workspace, my-tasks and dependencies are deliberately NOT gated')", expect=E(200, ALL))
PRIV = [p for p in ALL if PERSONAS[p]["role"] in ("administrator", "department_head")]
NOPRIV = [p for p in ALL if p not in PRIV]
case(id="DEP-02", endpoint="POST /api/task-management/dependencies (empty body)", method="POST", path="/api/task-management/dependencies", body={}, tags=["existing"], strength="code",
     basis="route middleware task.permission:dependency.manage: TaskPermissionMiddleware::PRIVILEGED lists dependency.manage, ELEVATED = SubjectAuthority::TASK_PRIVILEGED (administrator, hr_manager, hr_executive, executive, reporting_manager, department_head): an employee gets 403, a privileged person passes the gate and the empty body is a 422",
     expect=merge(E(422, PRIV), E(403, NOPRIV)))
case(id="MS-01", endpoint="POST /api/task-management/milestones (empty body)", method="POST", path="/api/task-management/milestones", body={}, tags=["existing"], strength="code",
     basis="task.permission:milestone.manage, same tiers as DEP-02", expect=merge(E(422, PRIV), E(403, NOPRIV)))
case(id="WS-01", endpoint="GET /api/task-management/workspace", method="GET", path="/api/task-management/workspace", tags=["existing"], strength="code",
     basis="WorkspaceController::index: tenant-scoped, not gated", expect=E(200, ALL))
case(id="WS-02", endpoint="GET /api/task-management/workspace/{d1_task}", method="GET", path="/api/task-management/workspace/{d1_task}", tags=["existing"], strength="code", needs=["d1_task"],
     basis="WorkspaceController::show: an ordinary (non-ticket) task is visible to its whole tenant", expect=E(200, D1, ["d_ga_in_b1"]))
case(id="WS-02x", endpoint="GET /api/task-management/workspace/{d1_task} (another tenant's task)", method="GET", path="/api/task-management/workspace/{d1_task}", tags=["existing", "cross-tenant"], strength="contract",
     needs=["d1_task"], cross_tenant=True, basis="CONTRACT section 6 (WorkspaceController::show answers 404 'Task not found.')", expect=E(404, others(99605)))
# the contract says 404; today's canManage() fails the same way for an id that is missing and one that belongs to somebody else, and the controller turns that into 403
case(id="GAP-01", endpoint="PUT /api/task-management/projects/{d1_project} (another tenant's project, by a privileged stranger)", method="PUT", path="/api/task-management/projects/{d1_project}",
     body={"name": "x"}, tags=["existing", "contract-gap", "cross-tenant"], strength="contract", needs=["d1_project"], cross_tenant=True,
     basis="CONTRACT section 6: another tenant's id is 404, never 403. ProjectController::update asks canManage() first, which is false for a foreign id, and answers 403 'You cannot manage this project.': the Support routes reuse this method, so the fix belongs to Track A",
     expect=E(404, ["d2_admin", "d_pa", "d_ga", "d_ga_in_b2", "a_admin", "b_admin"]))
case(id="GAP-02", endpoint="PATCH /api/task-management/projects/{d1_project}/archive (another tenant's project, by a privileged stranger)", method="PATCH", path="/api/task-management/projects/{d1_project}/archive",
     tags=["existing", "contract-gap", "cross-tenant"], strength="contract", needs=["d1_project"], cross_tenant=True,
     basis="same rule and the same cause as GAP-01 (ProjectController::archive)", expect=E(404, ["d2_admin", "d_pa", "d_ga", "d_ga_in_b2", "a_admin", "b_admin"]))

# ---- the two deliberately WRONG expectations: they must end as FAIL (run with --include-controls)
case(id="CTL-01", endpoint="CONTROL: another tenant's project is expected to answer 200 (it answers 404)", method="GET", path="/api/task-management/projects/{d1_project}", tags=["existing", "control"], strength="contract",
     needs=["d1_project"], control="wrong", basis="DELIBERATELY WRONG: the truth is 404 (EX-02x). If this row ever reports PASS the runner is broken.", expect=E(200, ["d2_admin"]))
case(id="CTL-02", endpoint="CONTROL: a persona with no relation to the task is expected to read another tenant's schedule (it is 404)", method="GET", path="/api/task-management/workspace/{d1_task}/schedule",
     tags=["existing", "control"], strength="contract", needs=["d1_task"], control="wrong", basis="DELIBERATELY WRONG: the truth is 404 (SCH-D1rx). If this row ever reports PASS the runner is broken.", expect=E(200, ["d_pa"]))

# ================================================================================================= SUPPORT PROJECTS (CONTRACT section 5; these routes do not exist until Track A lands: every row SKIPS until then)
VIEW = [p for p in ALL if "view" in PERSONAS[p]["rights"]["projects"]]
NOVIEW = [p for p in ALL if p not in VIEW]
ADD = [p for p in ALL if "add" in PERSONAS[p]["rights"]["projects"]]
NOADD = [p for p in ALL if p not in ADD]
EDIT = [p for p in ALL if "edit" in PERSONAS[p]["rights"]["projects"]]
NOEDIT_D1 = [p for p in D1 if p not in EDIT]
SP = ["support"]
case(id="SP-01", endpoint="GET /api/support-projects", method="GET", path="/api/support-projects", tags=SP, strength="contract", needs_right=[["projects", "view"]],
     basis="CONTRACT section 5 + D12: routed with platformright:/module/crm/support/projects,view. The grant plans give view to Administrator, Department head and Employee, nothing to the 'plain' profiles (RequirePlatformRight answers 403)",
     expect=merge(E(200, VIEW), E(403, NOVIEW)))
case(id="SP-01b", endpoint="GET /api/support-projects (isolation)", method="GET", path="/api/support-projects", tags=SP + ["isolation"], strength="contract", needs=["d1_sp", "d2_sp"],
     basis="CONTRACT section 6 and 9: a branch sees its own Support Projects and none of the other branch's or the parent's",
     expect=E(200, [p for p in D1 if p != "d1_plain"], ["d_ga_in_b1"], [p for p in D2 if p != "d2_plain"], ["d_ga_in_b2"], DP),
     asserts=[{"personas": [p for p in D1 if p != "d1_plain"] + ["d_ga_in_b1"], "present": [{"path": "data.projects[*].id", "values": ["{d1_sp}"]}], "absent": [{"path": "data.projects[*].id", "values": ["{d2_sp}"]}]},
              {"personas": [p for p in D2 if p != "d2_plain"] + ["d_ga_in_b2"], "present": [{"path": "data.projects[*].id", "values": ["{d2_sp}"]}], "absent": [{"path": "data.projects[*].id", "values": ["{d1_sp}"]}]},
              {"personas": DP, "absent": [{"path": "data.projects[*].id", "values": ["{d1_sp}", "{d2_sp}"]}]}])
case(id="SP-02", endpoint="GET /api/support-projects/{d1_sp}", method="GET", path="/api/support-projects/{d1_sp}", tags=SP, strength="contract", needs=["d1_sp"], needs_right=[["projects", "view"]],
     basis="CONTRACT D12: the view right opens the detail; a person with no right at all is refused by the route (403)", expect=merge(E(200, [p for p in D1 if p != "d1_plain"], ["d_ga_in_b1"]), E(403, ["d1_plain"])))
case(id="SP-02x", endpoint="GET /api/support-projects/{d1_sp} (another tenant's project)", method="GET", path="/api/support-projects/{d1_sp}", tags=SP + ["cross-tenant"], strength="contract", needs=["d1_sp"], cross_tenant=True,
     needs_right=[["projects", "view"]], basis="CONTRACT section 6 and 9: a branch-2 token (or the parent's, or the group admin's HOME token, or the delegate of the OTHER branch) reading a branch-1 project by id gets 404",
     expect=E(404, [p for p in ALL if p not in D1 + ["d_ga_in_b1"] and "view" in PERSONAS[p]["rights"]["projects"]]))
case(id="SP-02y", endpoint="GET /api/support-projects/{d2_sp} (the other direction)", method="GET", path="/api/support-projects/{d2_sp}", tags=SP + ["cross-tenant"], strength="contract", needs=["d2_sp"], cross_tenant=True,
     needs_right=[["projects", "view"]], basis="the same probe the other way round: branch 1 and its delegate read branch 2's project",
     expect=E(404, [p for p in D1 if p != "d1_plain"], ["d_ga_in_b1"], DP))
case(id="SP-03", endpoint="GET /api/support-projects/999999999 (no such project)", method="GET", path="/api/support-projects/999999999", tags=SP, strength="contract", needs_right=[["projects", "view"]],
     basis="an id that exists nowhere is 404, like another tenant's", expect=E(404, ["d1_admin", "d1_agent1", "d2_admin", "d_pa", "a_admin", "b_agent"]))
case(id="SP-04", endpoint="POST /api/support-projects (empty body)", method="POST", path="/api/support-projects", body={}, tags=SP, strength="contract", needs_right=[["projects", "add"]],
     basis="CONTRACT D12 and section 5: creating needs the 'add' verb (Administrator and Department head have it, Employee and 'plain' do not: 403); with the right, an empty body is a validation error (422), nothing is written",
     expect=merge(E(422, ADD), E(403, NOADD)))
case(id="SP-05", endpoint="POST /api/support-projects (a customer organisation of ANOTHER tenant)", method="POST", path="/api/support-projects", tags=SP, strength="inferred", needs=["d2_org", "d1_lead_id"],
     body={"name": "SP matrix: foreign customer", "description": "must be refused", "priority": "Medium", "start_date": "2026-12-20", "due_date": "2027-01-20", "manager_id": "{d1_lead_id}", "crm_organization_id": "{d2_org}"},
     needs_right=[["projects", "add"]],
     basis="CONTRACT D1: a SUPPORT project needs a customer organisation that exists in THIS tenant. The status for a refused body is a validation error (422); the contract does not name it, so this is my reading",
     expect=E(422, ["d1_admin", "d1_lead", "d_ga_in_b1"]))
case(id="SP-06", endpoint="POST /api/support-projects (a valid Support Project)", method="POST", path="/api/support-projects", tags=SP + ["writes"], strength="contract", needs=["d1_org", "d1_lead_id", "d1_project"],
     body={"name": "SP matrix: created by the runner", "description": "created by sp_matrix.py", "priority": "Medium", "start_date": "2026-12-20", "due_date": "2027-01-20", "manager_id": "{d1_lead_id}",
           "sponsor_id": "{d1_admin_id}", "crm_organization_id": "{d1_org}", "parent_project_id": "{d1_project}", "project_kind": "SUPPORT"},
     needs_right=[["projects", "add"]], capture={"new_sp": "data.id"},
     basis="CONTRACT section 5: POST /api/support-projects with name, customer, manager (+ optional parent, departments, members, dates) answers 201 with the new project",
     expect=E(201, ["d1_admin"]))
case(id="SP-07", endpoint="PUT /api/support-projects/{new_sp}", method="PUT", path="/api/support-projects/{new_sp}", tags=SP + ["writes"], strength="contract", needs=["new_sp", "d1_org", "d1_lead_id"],
     body={"name": "SP matrix: renamed", "description": "created by sp_matrix.py", "priority": "Medium", "start_date": "2026-12-20", "due_date": "2027-01-20", "manager_id": "{d1_lead_id}",
           "sponsor_id": "{d1_admin_id}", "crm_organization_id": "{d1_org}"},
     needs_right=[["projects", "edit"]], deny_other=["d1_admin"],
     basis="CONTRACT D12: editing needs the 'edit' verb AND project authority (creator / manager / sponsor): d1_admin created it and sponsors it, d1_lead manages it (Department head has 'edit'); an Employee has no 'edit' (403)",
     expect=merge(E(200, ["d1_admin", "d1_lead"]), E(403, ["d1_agent1", "d1_agent2", "d1_impl", "d1_plain"])))
case(id="SP-07x", endpoint="PUT /api/support-projects/{d1_sp} (another tenant's project, by a privileged stranger)", method="PUT", path="/api/support-projects/{d1_sp}", tags=SP + ["cross-tenant"], strength="contract", needs=["d1_sp"],
     body={"name": "x"}, cross_tenant=True, needs_right=[["projects", "edit"]], basis="CONTRACT section 6: 404, never 403 (see GAP-01: today's canManage() answers 403)",
     expect=E(404, ["d2_admin", "d2_lead", "d_pa", "d_ga", "d_ga_in_b2", "a_admin", "b_admin"]))
case(id="SP-08", endpoint="POST /api/support-projects/{new_sp}/archive", method="POST", path="/api/support-projects/{new_sp}/archive", tags=SP + ["writes"], strength="contract", needs=["new_sp"],
     needs_right=[["projects", "edit"]], basis="CONTRACT section 5: the existing archive, same authority as the edit: creator d1_admin may; an Employee may not", expect=merge(E(200, ["d1_admin"]), E(403, ["d1_agent1", "d1_impl"])))
case(id="SP-09", endpoint="GET /api/support-projects/{d1_sp}/tickets", method="GET", path="/api/support-projects/{d1_sp}/tickets", tags=SP, strength="contract", needs=["d1_sp", "d1_ticket"], needs_right=[["projects", "view"]],
     basis="CONTRACT D3 / brief A WP-A7: the project's tickets list opens with the project view right; the TEXT of a ticket is shown only to a person who holds Support -> Tickets view (Administrator and Department head), never to an Employee",
     expect=merge(E(200, ["d1_admin", "d1_lead", "d1_agent1", "d1_agent2", "d1_impl", "d_ga_in_b1"]), E(403, ["d1_plain"])),
     asserts=[{"personas": ["d1_admin", "d1_lead", "d_ga_in_b1"], "text_present": ["Branch switch says the delegate record is inconsistent"]},
              {"personas": ["d1_agent1", "d1_agent2", "d1_impl"], "text_absent": ["Branch switch says the delegate record is inconsistent"]}])
case(id="SP-10", endpoint="POST /api/support-projects/{d1_sp}/tickets (link a ticket)", method="POST", path="/api/support-projects/{d1_sp}/tickets", body={"ticket_id": "{d1_ticket}"}, tags=SP, strength="contract",
     needs=["d1_sp", "d1_ticket"], needs_right=[["projects", "edit"]], basis="CONTRACT D3: linking needs Support Projects 'edit' (and Tickets view): an Employee or a 'plain' person is refused at the gate (403)",
     expect=E(403, ["d1_agent1", "d1_agent2", "d1_impl", "d1_plain"]))
case(id="SP-10x", endpoint="POST /api/support-projects/{d1_sp}/tickets (another tenant's project)", method="POST", path="/api/support-projects/{d1_sp}/tickets", body={"ticket_id": "{d1_ticket}"}, tags=SP + ["cross-tenant"],
     strength="contract", needs=["d1_sp", "d1_ticket"], cross_tenant=True, needs_right=[["projects", "edit"]], basis="CONTRACT section 6: a project id of another tenant is 404",
     expect=E(404, ["d2_admin", "d_pa", "d_ga_in_b2", "a_admin"]))
case(id="SP-11", endpoint="DELETE /api/support-projects/{d1_sp}/tickets/{d1_ticket}", method="DELETE", path="/api/support-projects/{d1_sp}/tickets/{d1_ticket}", tags=SP, strength="contract", needs=["d1_sp", "d1_ticket"],
     needs_right=[["projects", "edit"]], basis="CONTRACT section 5: unlinking needs the same authority as linking", expect=E(403, ["d1_agent1", "d1_impl", "d1_plain"]))
case(id="SP-11x", endpoint="DELETE /api/support-projects/{d1_sp}/tickets/{d1_ticket} (another tenant)", method="DELETE", path="/api/support-projects/{d1_sp}/tickets/{d1_ticket}", tags=SP + ["cross-tenant"], strength="contract",
     needs=["d1_sp", "d1_ticket"], cross_tenant=True, needs_right=[["projects", "edit"]], basis="CONTRACT section 6", expect=E(404, ["d2_admin", "d_pa", "d_ga_in_b2"]))
case(id="SP-12", endpoint="GET /api/support-projects/options", method="GET", path="/api/support-projects/options", tags=SP, strength="contract", needs_right=[["projects", "view"]],
     basis="CONTRACT section 5: the picker lists (customers, main projects, departments, users) open with the view right", expect=merge(E(200, VIEW), E(403, NOVIEW)))
case(id="SP-13", endpoint="GET /api/task-management/projects/{d1_project}/implementations", method="GET", path="/api/task-management/projects/{d1_project}/implementations", tags=SP, strength="contract", needs=["d1_project"],
     basis="CONTRACT D4 and section 5: a main project's Support Projects with counts, read like the project itself: 200 for its tenant", expect=E(200, D1, ["d_ga_in_b1"]))
case(id="SP-13x", endpoint="GET /api/task-management/projects/{d1_project}/implementations (another tenant)", method="GET", path="/api/task-management/projects/{d1_project}/implementations", tags=SP + ["cross-tenant"],
     strength="contract", needs=["d1_project"], cross_tenant=True, basis="CONTRACT section 6", expect=E(404, others(99605)))
case(id="GF-01", endpoint="GET /api/task-management/gantt?project_id={d1_project}", method="GET", path="/api/task-management/gantt", query={"project_id": "{d1_project}"}, tags=SP, strength="contract", needs=["d1_project"],
     basis="CONTRACT D7 and section 5: one feed for any scope; a STANDARD project is open to its tenant", expect=E(200, D1, ["d_ga_in_b1"]))
case(id="GF-01x", endpoint="GET /api/task-management/gantt?project_id={d1_project} (another tenant)", method="GET", path="/api/task-management/gantt", query={"project_id": "{d1_project}"}, tags=SP + ["cross-tenant"],
     strength="contract", needs=["d1_project"], cross_tenant=True, basis="CONTRACT section 6: the feed takes a project id, so it is a reader that must say 404 for a foreign id", expect=E(404, others(99605)))
case(id="GF-02", endpoint="GET /api/task-management/gantt?project_id={d1_sp} (a SUPPORT project)", method="GET", path="/api/task-management/gantt", query={"project_id": "{d1_sp}"}, tags=SP + ["visibility"], strength="contract",
     needs=["d1_sp"], basis="CONTRACT D12: a SUPPORT project is visible to its creator, manager, sponsor, members, a holder of the Support Projects view right and a TASK_PRIVILEGED viewer: d1_plain is none of them, so the project does not exist for that person (404); every other branch-1 persona sees it",
     expect=merge(E(200, ["d1_admin", "d1_lead", "d1_agent1", "d1_agent2", "d1_impl", "d_ga_in_b1"]), E(404, ["d1_plain"])))
case(id="VIS-01", endpoint="GET /api/task-management/projects/{d1_sp} (the generic reader)", method="GET", path="/api/task-management/projects/{d1_sp}", tags=SP + ["visibility"], strength="contract", needs=["d1_sp"],
     basis="CONTRACT D12: the 'list stricter than detail' trap: the generic project detail must hide a SUPPORT project exactly as the Support route does",
     expect=merge(E(200, ["d1_admin", "d1_lead", "d1_agent1", "d1_agent2", "d1_impl", "d_ga_in_b1"]), E(404, ["d1_plain"])))
case(id="VIS-02", endpoint="GET /api/task-management/projects (the generic list)", method="GET", path="/api/task-management/projects", tags=SP + ["visibility"], strength="contract", needs=["d1_sp"],
     basis="CONTRACT D12: the generic list shows a SUPPORT project only to those who may see it", expect=E(200, D1),
     asserts=[{"personas": ["d1_admin", "d1_lead", "d1_agent1", "d1_agent2", "d1_impl"], "present": [{"path": "data.projects[*].id", "values": ["{d1_sp}"]}]}, {"personas": ["d1_plain"], "absent": [{"path": "data.projects[*].id", "values": ["{d1_sp}"]}]}])
case(id="VIS-03", endpoint="GET /api/task-management/dependencies?project_id={d1_sp} (a reader that takes a project id)", method="GET", path="/api/task-management/dependencies", query={"project_id": "{d1_sp}"}, tags=SP + ["visibility"],
     strength="inferred", needs=["d1_sp"], basis="CONTRACT D12 names DependencyController among the readers that must apply ProjectVisibility; a hidden project is 'not found' (404), which is my reading of 'hide'",
     expect=merge(E(200, ["d1_admin", "d1_lead", "d1_agent1"]), E(404, ["d1_plain"])))
case(id="SCH-SP", endpoint="PUT /api/task-management/workspace/{d1_sp_task}/schedule (a task filed in the Support Project)", method="PUT", path="/api/task-management/workspace/{d1_sp_task}/schedule", body={"estimated_hours": 2},
     tags=SP + ["schedule", "writes"], strength="contract", needs=["d1_sp_task"],
     basis="DT-08 / D5: the task's giver (d1_lead, also the project's manager), its creator (d1_admin) and the assignee (d1_agent1) may move it; d1_agent2 is a MEMBER of the project but is none of those and is an Employee (403); d1_impl and d1_plain likewise",
     expect=merge(E(200, ["d1_lead", "d1_admin", "d1_agent1"]), E(403, ["d1_agent2", "d1_impl", "d1_plain"])))

SPEC = {
    "_about": "Generated by build_matrix_spec.py (the table is hand-written there). See sp_matrix.py's docstring for the semantics. Rows whose route does not exist yet are SKIPPED, never PASS.",
    "manifests": {"lead": "sp_sentinel_manifest.json", "hier": "sp_hier_manifest.json", "perf": "sp_perf_manifest.json"},
    "variables": VARIABLES, "personas": PERSONAS, "cases": CASES,
}
if __name__ == "__main__":
    out = os.path.join(HERE, "matrix_spec.json")
    json.dump(SPEC, open(out, "w", encoding="utf-8"), indent=1)
    print(f"wrote {out}: {len(CASES)} cases, {sum(len(c['expect']) for c in CASES)} expectations, {len(PERSONAS)} personas")
