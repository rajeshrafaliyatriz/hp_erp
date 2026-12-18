# S12 real-screen scenario evidence

Run: 2026-12-16T10:34:34.569Z (DEV sentinel project 84, task 6839; no live browser writes)

| Step | Screen proof | Invariants |
|---:|---|---:|
| 1 | Support Projects list shows the UI-created project | 0 violations / 14 checks |
| 2 | Support Project detail keeps organisation and main project | 0 violations / 14 checks |
| 3 | Support Project Timeline shows the same task row | 0 violations / 14 checks |
| 4 | Tasks tab shows the staged task and team state | 0 violations / 14 checks |
| 5 | Tickets tab shows the post-unlink empty state | 0 violations / 14 checks |
| 6 | Main project lists this Support Project under Customer implementations | 0 violations / 14 checks |
| 7 | Main project Timeline includes child Support Project work | 0 violations / 14 checks |
| 8 | Dependencies filter and Timeline show the same project task | 0 violations / 14 checks |
| 9 | Assigned person sees the task in My Tasks | 0 violations / 14 checks |
| 10 | Assigned person sees Task Calendar | 0 violations / 14 checks |
| 11 | Task Management Dashboard opens for the same signed-in person | 0 violations / 14 checks |
| 12 | Support Project Gantt route remains reachable after other screens | 0 violations / 14 checks |
| 13 | Support Project still exposes the Tickets tab after the round trip | 0 violations / 14 checks |
| 14 | Two or more Support Projects are visible under the same main project | 0 violations / 14 checks |

Mutation evidence used with this connected-screen read-through:
- `sp_proof_support_projects.cjs`: UI create with customer/main project/manager/department/team/dates; task/team repair; ticket link and unlink; main-project section; Dependencies Timeline; ours axe findings zero.
- `sp_proof_gantt_parity.cjs`: Gantt ↔ Task Calendar ↔ My Tasks date parity in Asia/Kolkata and America/Los_Angeles, and 390px layout.
- `sp_proof_gantt_edit.cjs` and `sp_proof_gantt_failures.cjs`: real resize/typed date, invalid date refusal, 409, rollback and slow-save behaviour.

Result: PASS.
