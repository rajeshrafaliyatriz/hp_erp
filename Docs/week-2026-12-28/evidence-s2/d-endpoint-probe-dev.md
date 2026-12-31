# D: the final dues endpoint on dev, end to end, rolled back (2026-12-30 07:50 server time)

Exit case 1 of organisation 3 (person 98). HR person 6, ordinary employee 7, administrator of organisation 1: 1.

| call | answer |
|---|---|
| HR person | 200 |
| ordinary employee | 403 |
| administrator of another organisation | 404 Exit case not found |
| no token | 401 |
| a case that does not exist (HR) | 404 |

The answer for HR: draft true, label "Draft, to be checked by HR", exit type involuntary, notice 2026-07-31, last working day 2026-08-30
- `notice` ok 0.00
- `leave_cash_in` needs_input needs: Leave policy is not turned on for your organisation. | The joining date is not filled in.
- total {"open":true,"amount":null,"amount_text":null,"so_far":0,"so_far_text":"0.00","reason":"1 line still needs HR input."}

Statements the requests ran: 93; the framework noting that a token was used: 3; every other statement is a plain read: yes (no other write)
Rolled back: cases, tokens, audit lines and people before and after are **identical** {"cases":3,"tokens":143,"events":9601,"tbluser_changed":0}
