# E1: what a leaver's old token opens (dev, 2026-12-30 07:51 server time, rolled back)

Probe person: id 8 of organisation 4. Each cell is the HTTP status the running application answered. -1 = an exception that never became a response.

| route family | active (control) | status 0 | soft-deleted (status 1) | left 5 days ago, status 1 (Door 1 window) | left 90 days ago, status 1 (past the window) |
|---|---|---|---|---|---|
| resolver gate (`api.token`)  GET /api/me/talent/interviews | 200 | 401 | 401 | 403 | 401 |
| Sanctum guard (`auth:sanctum`, My HR payslips)  GET /api/my-hr/summary | 200 | 401 | 401 | 200 | 401 |
| Sanctum guard, the payslip list  GET /api/my-hr/payslips | 200 | 401 | 401 | 200 | 401 |
| controller that checks with Sanctum itself  GET /api/attendance-weekly | 200 | 401 | 401 | 403 | 401 |

Rolled back: person 8 is as it was (status 1, tokens named s2-e1-probe: 0).
