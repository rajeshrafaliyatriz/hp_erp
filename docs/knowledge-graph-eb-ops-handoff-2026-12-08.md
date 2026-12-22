# Neo4j Shared-Instance Write Investigation — Operations Handoff

**Target**: `bolt://dev.triz.co.in:7687`, database `neo4j`.
**Status**: relationship-count drift is **UNKNOWN / UNATTRIBUTED**. Do not
treat anything below as a conclusion — it is the evidence gathered so far
and the specific questions that remain open.

## What's already confirmed, from this session, and how

| Finding | Evidence |
|---|---|
| Drift is real and ongoing, not query noise | 5 stable, immediate repeated reads of the same count; 5 separate observations over the session: 112,980 → 112,981 → 112,982 → 112,983 → **112,988** (the last jump was +5 in one step, not +1 like the prior four — noted, not yet interpreted) |
| Node count is flat throughout | 124,561 at every observation — new *relationships* between *existing* nodes, not new nodes |
| Not the documented outbox drain | `g2g_graph_outbox.processed_at` MAX = `2026-12-04 11:31:42` — zero rows processed on the day of observation |
| Not the legacy `g2g_event`/`Neo4jProjector` pathway | `g2g_event.recorded_at` MAX = `2026-12-07 12:18:49` — zero events recorded on the day of observation, and that pathway requires an event to exist before anything can be projected |
| Not this session's own actions | Every Neo4j call made was a bare `MATCH...RETURN`; neither Enterprise Brain migration contains any Neo4j code; `--execute` was never run |
| Internal relationship `id()` does NOT indicate recency here | The highest-`id()` relationship in the graph traces to a MySQL row created 2026-10-01, with no matching `g2g_graph_outbox` record (written by a manual backfill, which bypasses the outbox) — **do not use `id()` ordering as a recency proxy in this instance** |
| K12/LMS is correctly isolated | Locally checked out `next_lms_erp`/`next_lms_erp_old` both hardcode `NEO4J_URI=bolt://dev.triz.co.in:7688`, matching the documented isolation guarantee. A third, separate instance also exists: `NEO4J_LMSPAL_URI=bolt://dev.triz.co.in:7689` |

**Explicit correction**: the local-deployment check above covers only what's
checked out on the one Windows machine this session ran on. It does **not**
prove every remote staging/production deployment is correctly isolated or
configured — that requires the checks below, which need access this session
does not have.

## Checks requiring remote infrastructure / Neo4j administrator access

None of the following were possible from this session — they need someone
with access to the Neo4j server itself and/or the broader deployment
inventory:

1. **`CALL dbms.listConnections()`** — the single most useful first step:
   every currently-open Bolt connection's client address, user agent and
   connect time. Compare against known app-server IPs.
2. **`CALL dbms.listTransactions()` / `CALL dbms.listQueries()`** — anything
   actively running right now.
3. **Query log** (`dbms.logs.query.log`, path from `neo4j.conf`'s
   `dbms.logs.query.enabled`/path setting) — scan for any `MERGE`/`CREATE`/
   `SET` in the observation window that does not carry a `source_table`
   stamp matching one of the 48 known G2G trigger-fed tables or the 4
   Enterprise Brain touchpoints.
4. **Full deployment inventory** — every application server's
   `NEO4J_URI`/equivalent config, specifically checking for **a staging or
   production G2G deployment pointed at a different MySQL database but
   this same Neo4j instance** (which would explain writes with zero trace in
   *this* session's `g2g_graph_outbox`/`g2g_event` tables, since those are
   per-database).
5. **Scheduler/cron inventory across every host** that can reach this
   instance — this session confirmed there is no active `schedule:run`/
   `schedule:work` process on the one machine it ran on, but cannot see any
   other host.
6. **Direct confirmation from developers/administrators**: did anyone run a
   manual `graph-backfill`, `graph-reconcile`, or ad hoc Cypher session
   (Neo4j Browser, `cypher-shell`, a one-off script) against this instance
   in the observation window (2026-12-08, roughly the last few hours)?

## Explicit request to operations

Please confirm, for `bolt://dev.triz.co.in:7687` specifically:
- Every application and environment (staging, production, anything else)
  currently configured to write to this instance.
- Every scheduled job (cron, Task Scheduler, CI/CD step) that can write to
  it, on any host.
- Any manual/administrative write activity in the observation window.

Until this is answered, the drift stays classified UNKNOWN/UNATTRIBUTED —
it is not being assumed benign, and it is not being assumed to be this
Enterprise Brain integration's doing (confirmed above: it isn't — EB sync
has never been executed).
