# Enterprise Brain Cross-Reference — Dangling Reference Register (2026-12-08)

Full accounting of every `hpbrain_evidence`/`hpbrain_reasoning_steps` row that
belongs to a real G2G tenant but whose `signal_id` does not match any row in
`hpbrain_signals` — per the dry-run's `supported_but_edge_omitted` count.
These rows **still sync as real nodes** (their own content is genuine); only
the `EVIDENCE_FOR`/`REASONING_FOR` edge is omitted, because fabricating a
stub `EbSignal` node to satisfy it would violate "do not fabricate missing
nodes or relationships."

Full machine-readable lists (id, tenant_id, dangling_signal_id, plus the
type-specific columns):
- `docs/knowledge-graph-eb-dangling-reasoning-steps-2026-12-08.csv` (25 rows)
- `docs/knowledge-graph-eb-dangling-evidence-2026-12-08.csv` (408 rows)

## `hpbrain_reasoning_steps` — 25 rows, 11 distinct dangling `signal_id`s

| Tenant | Dangling `signal_id` | Row count | `case_id` |
|---|---|---|---|
| 1 | `3218a873-6dda-4740-825d-c35e95c65dc8` | 13 | always empty |
| 7 | `cf305a4d-fb65-4942-a50c-d3b99b34b044` | 2 | always empty |
| 7 | `7c39cb70-f436-41e1-8707-9db77278334f` | 2 | always empty |
| 7 | `fb2d59f7-b547-4296-8606-65a6ff957632` | 2 | always empty |
| 7 | `a85cd5d0-99e5-4a3a-a644-00ca1adb9805` | 2 | always empty |
| 7 | `761bf7a7-c0ae-44e9-b3e8-e25e9fe0c75e` | 1 | always empty |
| 7 | `badf995f-8d8a-4a8b-9689-be982e2ff8c2` | 1 | always empty |
| 7 | `e82ad4fc-a920-444e-8665-7d1aaa23d797` | 1 | always empty |
| 7 | `1cad8489-8ba6-4560-bd53-50088bd41b50` | 1 | always empty |

**Pattern worth flagging to the EB team**: every dangling reasoning step has
an **empty `case_id`**, unlike the 9 clean, tenant-22 reasoning steps (§7.6
of the architecture doc), which all carry a real `case_id`. This suggests
these 25 rows come from a different, perhaps incomplete, generation path —
not random corruption.

## `hpbrain_evidence` — 408 rows, 332 distinct dangling `signal_id`s

| Tenant | Row count | Notes |
|---|---|---|
| 1 | 5 | all reference the same dangling signal as 13 of the reasoning steps above |
| 2 | 6 | |
| 3 | 9 | |
| 4 | 6 | |
| 6 | 5 | |
| 7 | 377 | 92% of all dangling evidence |

**Every one of the 408 rows has `evidence_type = 'observation'`** — no other
evidence type (`fee_ledger`, `assessment_records`, `participation_records`,
`capability_assessment`, the 4 real types seen in tenant 22's clean data)
appears among the dangling set. This strongly suggests `'observation'`-type
evidence is generated through a bulk/batch process that does not always
have a matching signal row, while the other evidence types are generated
together with their signal.

## Why this isn't fixed in code, only documented

Per the explicit instruction "if a relationship is unavailable, document it
instead of inventing it": these are genuinely missing source rows, not an
adapter bug. The adapter's own behavior (sync the node, omit only the edge)
is already the correct, conservative response. Closing this for real needs
either:
1. Enterprise Brain's own `hpbrain_signals` table being more complete (these
   332 distinct signal ids presumably exist somewhere in EB's larger
   universe, just not reflected in the copy of this table reachable here), or
2. Confirmation from the EB team that these specific `'observation'`
   evidence rows are intentionally signal-less.

Either way, this is an EB-side data question, not something this
integration layer can resolve on its own.
