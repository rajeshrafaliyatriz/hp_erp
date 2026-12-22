# Screens C audit summary (source only)

Total 72 new findings: Course Builder 37, Governance 24, Simulation Learning 11. Priorities: P0 2, P1 16, P2 40, P3 14.

| Category | Builder | Governance | Simulation |
|---|---|---|---|
| Backend Gap | 2 | 3 | 3 |
| Dead Component | 2 | 0 | 0 |
| Feature Gap | 3 | 0 | 1 |
| Frontend Gap | 1 | 3 | 1 |
| Functional Bug | 16 | 11 | 1 |
| Integration Gap | 1 | 2 | 1 |
| Synchronization Issue | 4 | 0 | 0 |
| UI/UX Issue | 4 | 4 | 1 |
| Workflow Gap | 4 | 1 | 3 |

**P0:** HR can grant the Administrator profile or reset an administrator's password; a role's name decides its privilege (both in Governance).

**Reconfirmed:** LMS-001, 003, 006, 007, 022, 023, 024, 025, 026, 027, 029, 031, 034, 040, 059, 071.

**Could not tell from source:**
- How many live profiles have a NULL role_key (sets how widely the role-name escalation applies).
- Whether the login accepts an email when user_name is NULL, and whether user names are unique across organisations.
- Whether a forgot-password route exists for imported users.
- The effective PHP upload limits against the 100 MB lesson cap.
- Whether AI-published courses fill lesson descriptions often enough for the quiz generator to cite real content.
- How the Select component renders a certificate validity that is not in its list.
- Whether DeepSeekService enforces a per-organisation budget beyond the balance floor.
- Which Employee profiles hold Simulation Learning view rights on each host (data, not code).
- Whether the simulation runtime frame saves anything of its own on tab close.
