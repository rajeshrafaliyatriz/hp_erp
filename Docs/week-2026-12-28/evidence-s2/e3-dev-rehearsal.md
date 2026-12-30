# E: the two doors on dev, end to end, rolled back (2026-12-30 07:13 server time)

Organisation 1 (its own day today: 2026-12-30). Roles: HR person id 1, the person who leaves id 2, a colleague id 3 (an ordinary employee who stays). Real HTTP kernel, real tokens, ONE transaction, rolled back.

Exit case 7 opened for person 2: notice 2026-11-27, last working day 2026-12-27.

## 1. Before anything is closed

**the person who is about to leave**

| route | answer |
|---|---|
| work route  GET /api/me/talent/interviews | 200 |
| My HR  GET /api/my-hr/summary | 200 |
| My HR  GET /api/my-hr/payslips | 200 |

## 2. An ordinary employee on the exit case endpoints

| call (with the colleague's own token) | answer |
|---|---|
| GET  .../cases/7/access | 403 |
| POST .../cases/7/access/close-work | 403 |

## 3. The card as HR sees it, and the daily command's dry run

GET .../access as HR: HTTP 200; available true; work access `due`; login `on`; can: {"close_work":true,"switch_off_login":true,"restore":false}
applyDue(dry) for organisation 1: {"work_closed":1,"login_closed":0,"skipped":0,"blocked":0,"failed":0}; our case: ["work would close"]
Written by the dry run: person status 1, leaving date null (must be unchanged).

## 4. HR presses "Close work access"

POST .../access/close-work: HTTP 200. Work access closed for <name>. They can still open their payslips and documents until 26 Jan 2027.
**the same person's OLD token after Door 1**

| route | answer |
|---|---|
| work route  GET /api/me/talent/interviews | 403 former_employee |
| My HR  GET /api/my-hr/summary | 200 |
| My HR  GET /api/my-hr/payslips | 200 |

| Directory call (HR) | the person is... |
|---|---|
| former=hide (the default) | not listed (HTTP 200) |
| former=show | listed, is_former true, last_working_day "2026-12-27" (HTTP 200) |
| former=only | listed, is_former true, last_working_day "2026-12-27" (HTTP 200) |

## 5. Time passes: the last working day is now 40 days ago, the window is 30 days; the DAILY JOB runs

applyDue(real) for organisation 1: {"work_closed":1,"login_closed":1,"skipped":0,"blocked":0,"failed":0}; our case: ["work closed","login closed"]
Person row: status 0, leaving date 2026-11-20, deleted_at null (the person is kept); sign-in tokens left: 0
**the same person's old token after Door 2**

| route | answer |
|---|---|
| work route  GET /api/me/talent/interviews | 401 |
| My HR  GET /api/my-hr/summary | 401 |
| My HR  GET /api/my-hr/payslips | 401 |

The colleague who stays: `GET /api/me/talent/interviews` -> 200 (must still work).

## 6. The independent check

`php artisan access:audit-leavers --tenant=1` exit code 0:

```
A  sign-ins alive for a person whose account is switched off or deleted: 0
B  sign-ins alive for a person whose grace window is over: 0
C  (information) people past their grace window whose account is still on: 0; exit cases whose last working day has passed and whose first door is still open: 0
All doors hold: no sign-in is alive that should be dead.
```

## 7. Rolled back

Person row, tokens, exit cases and audit lines before and after: **identical** {"worker":{"status":1,"terminated_date":null,"relieving_date":null,"deleted_at":null},"tokens":0,"cases":3,"events":9587}
