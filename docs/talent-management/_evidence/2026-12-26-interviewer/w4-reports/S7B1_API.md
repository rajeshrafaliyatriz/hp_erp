# S7B1 API shapes (builder B1, 26 Dec 2026) - same names and shapes as CONTRACT_W4; this file adds the exact answers

All times are ISO-8601 UTC with a trailing Z (`2026-12-26T12:00:00Z`). `server_time` lets the browser correct a wrong clock.
A dead link is answered the same way by EVERY candidate route (show, start, answer, signal, submit): HTTP 410
`{"status":0,"message":"...","reason":"not_found|expired|used|closed"}`. A SUPERSEDED sitting (a retake replaced it) answers `used`.
A sitting whose application / requisition was deleted answers `closed`.

## Candidate routes (public, no token header; the link is the authority)

| Endpoint | Throttle (own named bucket) | Live link | Expired | Used (submitted or graded) | Superseded (retake) |
|---|---|---|---|---|---|
| `GET /api/candidate-assessment/{token}` | 20/1 `candidate-assessment-open` (unchanged) | 200 below | 410 `expired` | 410 `used` | 410 `used` |
| `POST /api/candidate-assessment/{token}/start` | 20/1 `candidate-assessment-start` (NEW) | 200 below | 410 `expired` | 410 `used` | 410 `used` |
| `POST /api/candidate-assessment/{token}/answer` | 120/1 `candidate-assessment-answer` (unchanged) | 200 saved, or 409 `time_over` | 410 `expired` | 410 `used` | 410 `used` |
| `POST /api/candidate-assessment/{token}/signal` | 60/1 `candidate-assessment-signal` (NEW) | 200 `{status:1}` always | 410 `expired` | 410 `used` | 410 `used` |
| `POST /api/candidate-assessment/{token}/submit` | 10/1 `candidate-assessment-submit` (unchanged) | 200 always (late submits are accepted, flagged for HR) | 410 `expired` | 410 `used` | 410 `used` |

### GET show, 200 (new keys marked NEW; nothing existing removed or renamed)
```json
{"status":1,"data":{
  "organisation":"Acme","candidate_name":"Meera","title":"...","instructions":"...",
  "time_limit_minutes":30,                  // the limit that is ENFORCED for this sitting (frozen on it); null = untimed
  "expires_at":"2026-12-30 10:00:00",       // the link's end, as before (raw database text)
  "round":{"no":1,"total":2,"name":"..."},
  "started":false,                          // NEW  bool: the attempt exists (the real start happened)
  "started_at":null,                        // NEW (value fixed)  ISO UTC or null BEFORE Start. It used to be invited_at.
  "deadline_at":null,                       // NEW  ISO UTC or null (null before Start, or an untimed test)
  "seconds_remaining":null,                 // NEW  int >= 0, or null when untimed / not started
  "server_time":"2026-12-26T12:00:00Z",     // NEW
  "total_marks":20,"questions":[...]
}}
```
After Start: `started:true, started_at:"...Z", deadline_at:"...Z" (= started_at + time_limit_minutes), seconds_remaining:1800`.
Past the deadline the answer is still 200 with `seconds_remaining: 0` (the page then only offers Submit).
A test that was already running before the server timer existed (no deadline stored): `started:true, deadline_at:null, seconds_remaining:null` (no timer, as before; nothing is ever shut on it).

### POST start, 200
```json
{"status":1,"data":{"started":true,"started_at":"2026-12-26T12:00:00Z","deadline_at":"2026-12-26T12:30:00Z","seconds_remaining":1800,"server_time":"2026-12-26T12:00:00Z"}}
```
Idempotent: a second call answers the same `started_at` / `deadline_at` (seconds_remaining is lower). An untimed test: attempt opened, `deadline_at:null, seconds_remaining:null`.
A host that has not run the rounds migration: attempt opened, `deadline_at:null` (there is no server timer there).

### POST answer, new refusal, HTTP 409
```json
{"status":0,"reason":"time_over","message":"The time for this test is over. Press Submit to finish."}
```
Only when `deadline_at + 30 s` has passed. The answer is NOT stored. Everything else as before (200 `{status:1,message:"Saved.",attempt_id}`, 404 foreign question, 422 bad body).
A timed test that was never started is started by its first saved answer (older page keeps working).

### POST signal, body `{"type":"left_page"|"pasted","count":1..20 (optional, default 1)}`
200 `{"status":1}` for ANY live link, whether or not it counted. 422 `{status:0,message}` for another `type` or a `count` outside 1..20.
Counts only while the sitting is started and not submitted / superseded; each counter is capped at 999; a host without the two columns answers 200 and does nothing.

## HR routes (`profile:admin,hr,recruiter`, token of the signed-in person, the organisation is the token's)

### POST /api/talent/assessment/sittings/{id}/extend, body `{"minutes":5..240,"reason":"<= 200 characters"}` (both required)
200:
```json
{"status":1,"message":"The candidate now has 15 more minutes.","data":{"deadline_at":"2026-12-26T12:45:00Z","token_expires_at":"2026-12-30T10:00:00Z"}}
```
`deadline_at` = (the later of now and the old deadline) + minutes. `token_expires_at` is moved only when the link would end before the new deadline plus the 30 s grace.
Refusals (all `{status:0,message,reason}`): 401 no token; 403 an employee profile; 404 a sitting of another organisation or none; 409 `not_ready` (rounds migration not applied: "This needs a database update that has not been applied yet."), 409 `replaced` (a retake replaced it), 409 `already_submitted` (submitted or graded), 409 `no_time_limit`, 409 `not_started` (the clock has not started); 422 bad `minutes` / missing `reason`.

### GET /api/talent/assessment/candidates, each row gains (always present; defaults on a host without the columns)
`integrity: {left_page:int, pasted:int}`, `deadline_at: ISO UTC | null`, `can_extend: bool`
(`can_extend` = status `started`, not replaced, and the test is timed).

### Candidate pack, HR audience ONLY, per round (the interviewer audience gets none of it)
`integrity: {left_page:int, pasted:int}` (zeros when the host lacks the columns) and the flags `left_page`, `pasted`, `timed_out`, `time_extended` inside the existing `flags` list.
`time_taken_s` = real start to hand-in; `overtime_s` = hand-in minus `deadline_at` (so an extension counts) when the sitting has a deadline, else the old rule.
