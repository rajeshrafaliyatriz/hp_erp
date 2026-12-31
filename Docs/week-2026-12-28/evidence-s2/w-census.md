# Working days: census and consistency on dev, 2026-11-01 to 2026-11-30

Tags: [verified] I ran it. Host: dev (MariaDB), SELECT only in a READ ONLY session. Ids and numbers only.

## 1. Census: which source answers a person's week today, and which weekly pattern

| organisation | people | assignment snapshot | live roster columns | department default | nothing (Sunday fallback) | Mon-Fri | Mon-Sat | other pattern | no pattern |
|---|---|---|---|---|---|---|---|---|---|
| 1 | 5 | 0 | 3 | 0 | 2 | 3 | 0 | 0 | 2 |
| 2 | 44 | 0 | 44 | 0 | 0 | 43 | 1 | 0 | 0 |
| 3 | 108 | 0 | 108 | 0 | 0 | 60 | 48 | 0 | 0 |
| 4 | 2 | 0 | 2 | 0 | 0 | 2 | 0 | 0 | 0 |
| 5 | 2 | 0 | 2 | 0 | 0 | 2 | 0 | 0 | 0 |
| 6 | 11 | 0 | 11 | 0 | 0 | 10 | 1 | 0 | 0 |
| 7 | 94 | 0 | 94 | 0 | 0 | 1 | 93 | 0 | 0 |
| 8 | 2 | 0 | 2 | 0 | 0 | 2 | 0 | 0 | 0 |
| 9 | 1 | 0 | 1 | 0 | 0 | 1 | 0 | 0 | 0 |
| 10 | 1 | 0 | 1 | 0 | 0 | 1 | 0 | 0 | 0 |
| 13 | 7 | 0 | 6 | 0 | 1 | 5 | 1 | 0 | 1 |
| 14 | 1 | 0 | 0 | 0 | 1 | 0 | 0 | 0 | 1 |
| 15 | 19 | 0 | 1 | 0 | 18 | 1 | 0 | 0 | 18 |
| 16 | 1 | 0 | 0 | 0 | 1 | 0 | 0 | 0 | 1 |
| 17 | 1 | 0 | 0 | 0 | 1 | 0 | 0 | 0 | 1 |
| 18 | 1 | 0 | 0 | 0 | 1 | 0 | 0 | 0 | 1 |
| 19 | 7 | 0 | 0 | 0 | 7 | 0 | 0 | 0 | 7 |
| 20 | 7 | 0 | 0 | 0 | 7 | 0 | 0 | 0 | 7 |
| 21 | 7 | 0 | 0 | 0 | 7 | 0 | 0 | 0 | 7 |
| 22 | 24 | 0 | 0 | 0 | 24 | 0 | 0 | 0 | 24 |
| 99201 | 7 | 0 | 0 | 0 | 7 | 0 | 0 | 0 | 7 |
| 99202 | 2 | 0 | 0 | 0 | 2 | 0 | 0 | 0 | 2 |
| 99501 | 6 | 0 | 0 | 0 | 6 | 0 | 0 | 0 | 6 |
| 99502 | 2 | 0 | 0 | 0 | 2 | 0 | 0 | 0 | 2 |
| 99503 | 2 | 0 | 0 | 0 | 2 | 0 | 0 | 0 | 2 |
| 99504 | 2 | 0 | 0 | 0 | 2 | 0 | 0 | 0 | 2 |
| 99601 | 7 | 0 | 0 | 0 | 7 | 0 | 0 | 0 | 7 |
| 99602 | 4 | 0 | 0 | 0 | 4 | 0 | 0 | 0 | 4 |
| 99603 | 3 | 0 | 0 | 0 | 3 | 0 | 0 | 0 | 3 |
| 99604 | 3 | 0 | 0 | 0 | 3 | 0 | 0 | 0 | 3 |
| 99605 | 6 | 0 | 0 | 0 | 6 | 0 | 0 | 0 | 6 |
| 99606 | 5 | 0 | 0 | 0 | 5 | 0 | 0 | 0 | 5 |
| 99610 | 40 | 0 | 0 | 0 | 40 | 0 | 0 | 0 | 40 |
| **all** | 434 | 0 | 275 | 0 | 159 | 131 | 144 | 0 | 159 |

"nothing" = no snapshot, no roster columns and no department default: payroll keeps Sunday as the weekly off for these people (the old rule), so their pay does not move.

## 2. Consistency with the Attendance module's own reading (every active person, every date)

Pairs compared: 13020. Pairing = what the service says / what `RosterTimeline::evaluate` (the Attendance grid) says for a day with no punch.

- absent / absent: 6305
- holiday / holiday: 46
- unset / unset: 4770
- weekend / weekend: 1899

**Disagreements: 0** (none).

Statements the server was sent, by verb: {"SELECT":551}. Session READ ONLY at the end: yes
