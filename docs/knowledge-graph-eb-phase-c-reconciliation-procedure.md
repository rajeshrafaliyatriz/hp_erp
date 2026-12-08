# Phase C Reconciliation Procedure (prepared, not yet executed)

## The core methodological problem this is designed around

A writer other than this integration is active on the shared Neo4j instance
(confirmed, still unattributed — see the ops handoff doc). **A naive
global-count delta (`:G2gNode` count before vs. after `--execute`) is not
trustworthy** — it would conflate this integration's writes with whatever
that other writer does in the same window. Every check below is therefore
**attribution-based**: it queries for exactly what this integration's own
code identifies as its own (the same 5-condition ownership filter
`EbCrossRefRollbackCommand` uses), not a before/after subtraction. Global
counts are still captured, but only as secondary, contextual information.

## Procedure

### 0. Immediately before `--execute`
- Capture global `:G2gNode` count and `:G2gNode`<->`:G2gNode` relationship
  count (contextual only, not the pass/fail check).
- Capture per-tenant counts (Organization/Department/Person/JobRole/
  Competency, or whichever labels are relevant) for all 16 tenants listed
  below.
- Capture the exact properties of any node already known to be an edge
  target (e.g. `g2g:Person:22:611`, `g2g:Department:22:{2250,2255}`).
- Confirm (attribution query) that zero nodes/relationships matching this
  integration's ownership filter exist yet.

### 1. Run `--execute` (one touchpoint at a time, as already established)

### 2. Immediately after `--execute`

**Primary checks — attribution-based, robust to concurrent unrelated writes:**

```cypher
// New node counts by label — compare to the expected table below
MATCH (n:G2gNode)
WHERE n.source_product = 'enterprise_brain'
  AND n.source_table IN ['hpbrain_signals','hpbrain_evidence','hpbrain_reasoning_steps','hpbrain_entity_mappings']
  AND n.source_schema_version = 'hpbrain-v1'
  AND n.uid STARTS WITH 'eb:'
RETURN labels(n) AS l, count(n) AS c
```

```cypher
// New relationship counts by type
MATCH ()-[r]->()
WHERE r.source_product = 'enterprise_brain'
  AND r.source_table IN ['hpbrain_signals','hpbrain_evidence','hpbrain_reasoning_steps','hpbrain_entity_mappings']
RETURN type(r) AS t, count(r) AS c
```

| Label | Expected | Relationship type | Expected |
|---|---|---|---|
| `EbSignal` | 5 | `ABOUT` | 5 |
| `EbEvidence` | 413 | `IN_DEPARTMENT` | 5 |
| `EbReasoningStep` | 34 | `EVIDENCE_FOR` | 5 |
| `EbEntityMapping` | 843 | `REASONING_FOR` | 9 |
| **Total** | **1,295** | **Total** | **24** |

Any count that doesn't match exactly is investigated before anything else —
since this query is scoped to exactly what the adapter/projector stamps,
a mismatch here means this integration's own write had a problem, not that
an unrelated writer is "polluting" the number.

**Source-row-to-node tenant matching** — for every new `eb:` node, its
`sub_institute_id` must equal the tenant its SQL source row resolved to:

```cypher
MATCH (n:G2gNode)
WHERE n.source_product = 'enterprise_brain' AND n.source_table = 'hpbrain_signals'
RETURN n.uid, n.sub_institute_id
```
cross-checked against the known tenant breakdown (signals: tenant 22 only;
evidence: 1,2,3,4,6,7,22; reasoning_steps: 1,7,22; entity_mappings: all 16
listed in the execution plan).

**Existing G2G data, per affected tenant (all 16: 1,2,3,4,5,6,7,8,9,10,13,
14,15,16,17,22)** — before/after count of every pre-existing label for that
tenant must be identical. This check, unlike the attribution-based ones
above, **is** a before/after delta — but it's delta-ing G2G's OWN labels
(Organization/Department/Person/JobRole/Competency/etc.), which this
integration never writes to under any circumstance, so a change here points
at something else entirely (the unrelated writer, or a real regression) and
should be investigated as such, not attributed to Enterprise Brain.

**Sentinel node/property check** — re-read `g2g:Person:22:611`,
`g2g:Department:22:{2250,2255}` (and any other node a new edge targets) and
diff every property against the pre-execute snapshot — must be byte-for-byte
identical except for the relationship COUNT increasing by exactly the
number of new edges landing on it.

**Detecting the unrelated writer's activity in the same window** — run the
same global count check, but EXCLUDE this integration's own attributed
nodes/relationships from it:
```cypher
MATCH (n:G2gNode)
WHERE NOT (n.source_product = 'enterprise_brain' AND n.uid STARTS WITH 'eb:')
RETURN count(n) AS c
```
If this number changed by anything other than zero, the other writer was
active during this window too — report it as a separate, parallel
observation, not folded into Enterprise Brain's own reconciliation result.

### 3. Report format
For each of the 4 touchpoints: expected vs. actual node count, expected vs.
actual relationship count by type, any tenant mismatch, any sentinel
property change, and the "excluding our own writes" delta from the step
above (even if zero — report that it was checked).
