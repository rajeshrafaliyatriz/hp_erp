# Future Varsity / NAEMD dangling delegate - 14 Dec 2026

What this folder is: the evidence for DB-CHANGELOG row 111 (db3 only).

| File | What it is |
|---|---|
| `run-dry.txt` | read-only preflight, nothing written |
| `run-apply.txt` | the guarded DELETE, row counts before and after (delta: `group_delegates` -1, all else 0) |
| `before-image-group_delegates-id1.json` | the row that was deleted, as it was |
| `revert.sql` | one INSERT that puts it back (not needed: the app rebuilds the delegate on the next click) |
| `after-8-branches-read-only.txt` | the real `GroupAccess` code run read-only against db3 for all 8 branches after the repair |

Timestamps are the PC clock (IST). The probe scripts are not kept in the repo; they were SELECT/SHOW only with the session set READ ONLY.
