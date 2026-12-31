# E: who would the new gate act on? (LIVE, read-only, 2026-12-30 06:34 UTC)

A leaver = status 1, not deleted, and a leaving date (`terminated_date`) that is a real date earlier than today (2026-12-30).
A zero date (`0000-00-00`) or an empty value is NO leaving date. "With an exit case" = the person has a live exit case in `talent_offboarding_cases`, not withdrawn.

| organisation | active people | no date | zero date | date in the future | **date in the past (the gate acts)** |
|---|---|---|---|---|---|
| 1 | 5 | 5 | 0 | 0 | 0 |
| 2 | 44 | 44 | 0 | 0 | 0 |
| 3 | 108 | 8 | 100 | 0 | 0 |
| 4 | 2 | 2 | 0 | 0 | 0 |
| 5 | 2 | 2 | 0 | 0 | 0 |
| 6 | 12 | 12 | 0 | 0 | 0 |
| 7 | 94 | 94 | 0 | 0 | 0 |
| 8 | 2 | 2 | 0 | 0 | 0 |
| 9 | 1 | 1 | 0 | 0 | 0 |
| 10 | 1 | 1 | 0 | 0 | 0 |
| 13 | 7 | 7 | 0 | 0 | 0 |
| 14 | 1 | 1 | 0 | 0 | 0 |
| 15 | 1 | 1 | 0 | 0 | 0 |
| 16 | 1 | 1 | 0 | 0 | 0 |
| 17 | 80 | 80 | 0 | 0 | 0 |
| 18 | 23 | 23 | 0 | 0 | 0 |
| 19 | 15 | 15 | 0 | 0 | 0 |
| 20 | 27 | 27 | 0 | 0 | 0 |
| 21 | 14 | 14 | 0 | 0 | 0 |
| 22 | 19 | 19 | 0 | 0 | 0 |
| 23 | 1 | 1 | 0 | 0 | 0 |
| 24 | 7 | 7 | 0 | 0 | 0 |
| 25 | 5 | 5 | 0 | 0 | 0 |
| 26 | 1 | 1 | 0 | 0 | 0 |
| 27 | 1 | 1 | 0 | 0 | 0 |
| 28 | 1 | 1 | 0 | 0 | 0 |
| **all** | 475 | 375 | 100 | 0 | 0 |

Switched off by hand (status 0, not deleted, not a group delegate): the gate already refused these on most routes; it now refuses them on every route.

| organisation | people |
|---|---|
| 1 | 1 |
| 6 | 11 |

Read-only: yes (session is READ ONLY)

