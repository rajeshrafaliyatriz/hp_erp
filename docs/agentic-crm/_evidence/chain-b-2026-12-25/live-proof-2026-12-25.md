# D1 on live (db3, host 128.199.17.97), 25 Dec 2026: what was run and what an independent SELECT showed

Owner's word: "Go for removal steps now" (chat, 25 Dec 2026), after the plan was approved. Table drop (D3) is NOT part of this: it waits for his word that the backend is deployed.

## Sequence (verified = I saw the output myself)
1. Dev rehearsal on 202.47.117.220 (default `mysql` connection): dry run, apply, restore, apply. Files in `dev-rehearsal/`. The content hash (menu rows + rights + agent rows + runs, from the read-only probe `devstate-readonly-probe.php`) was `2d60907acd83f9ee0042e74131961ccd` before the first apply and the same after the restore (verified); `cfdb7076832d83c8f45dc4534c0b0f9d` after each apply (verified). A second dry run on dev printed "Nothing to do".
2. Live dry run (`live-dryrun-2026-12-25.txt`): 2 menu rows (466 "Customer Success" status 1, 469 "Monitoring" status 0), 30 rights (15 + 15), 0 individual rights, agent 40, 6 runs (all `error`, 1 on organisation 1, 5 on organisation 6, 19 Oct to 31 Oct), 0 refusals. Matches the numbers of the read-only flow-map study (verified).
3. Live apply (`live-apply-2026-12-25.txt`): before-image saved first (`live-d1/retire-gtm-screens-20261225-115848-5173.json`, 23 KB), then one transaction, then "DONE".

## Independent proof after the apply (read-only helper, SELECT only; not the command's own count)
| Query | Result |
|---|---|
| menu rows with access_link `/gtm/customers` or `/gtm/monitoring` | 0 |
| `tblgroupwise_rights_g2g` rows with menu_id 466 or 469 | 0 |
| `agentic_agents` with slug `gtm-customer-success` | 0 |
| `agentic_agent_runs` with agent_id 40 | 0 |
| GTM agents left | 36 gtm-prospecting, 37 gtm-outreach, 38 gtm-deal-coach, 39 gtm-revops, all `deployed` |
| other `/gtm/*` menu rows | 439 Command Center (1), 442 Playbooks (1), 443 Agents (0), 444 Deals (0), 445 Outreach (1), 465 Campaigns (0), 467 Workflows (0), 468 Products (0): all untouched |

## Not verified
- The live sidebar in a browser. The old front end still serves the `/gtm/customers` address until the new front end is deployed; what its API answers now that the menu row is gone is inferred (a missing row means no right), not tried.
- Whether the live server's menu-id cache (five minutes) has expired: nothing depends on it.

## Undo
`php artisan gtm:retire-gtm-screens --connection=live --restore=Docs/agentic-crm/_evidence/chain-b-2026-12-25/live-d1/retire-gtm-screens-20261225-115848-5173.json` (puts the rows back with their own ids; refuses if an id, address or slug is already taken).
