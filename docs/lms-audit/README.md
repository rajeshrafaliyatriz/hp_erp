# LMS audit: where everything is (2026-12-09)

Start with `02-OWNER-GATE.md` (one page, decisions needed). Resume a session with `00-PROGRESS.md`, then `00-REQUIREMENTS.md`.

| File | What it is |
|---|---|
| `02-OWNER-GATE.md` | The decision page: seven P0 security bugs, decisions D1-D9, current vs proposed sidebar, fix slices |
| `01-FINDINGS-REGISTER.md` / `.csv` | Every finding (`LMS-nnn`) with the 10 categories and the 11 fields; the CSV opens in a spreadsheet |
| `05-BENCHMARK-G2G.md` | G2G LMS against 9 platforms on 40 capabilities, plus the navigation patterns |
| `03-TREE-TEST-SCRIPT.md` | 10-task script for the sidebar tree test with 5+ real staff |
| `04-METHOD-NOTES.md` | Where this audit was wrong before it was right, and what it cannot claim |
| `00-PROGRESS.md` | Status log, requirement checklist, decisions, test results |
| `00-REQUIREMENTS.md` | Your text, verbatim, plus the research-only narrowing for external platforms |
| `PROMPT.md` | The sharpened prompt (evidence first), reusable for a fresh session |
| `phase1/blind-auditor-report.md` | Independent second audit of 3 screens, written without seeing this audit (33 findings, imported as LMS-041..072) |
| `phase1/screens-A/B/C.json` + `-summary.md` | Per-screen source audits of the other 7 screens (197 findings), imported automatically into the register |
| `phase2/R1-coursera-mcp-standards.md` | Coursera, the Claude connector, xAPI / cmi5 / LTI / SCORM / Open Badges / MCP |
| `phase2/R2-udemy-linkedin-unacademy-others.md` | Udemy, LinkedIn Learning, Unacademy, Skillsoft, NPTEL / SWAYAM |
| `phase2/R3-benchmark-rubric.md` | The 40-capability rubric, 9-platform score matrix with evidence ledger, navigation study, entity checklist |
| `_evidence/` | Raw material and replayable scripts (route list, schema SQL, rights rows, probe outputs). `scripts/` re-creates every number |
| `_evidence/probes/` | PHPUnit probes (in-memory SQLite, 3 files, 12 tests) behind LMS-034, 038, 076 and 137. Run: `vendor/bin/phpunit Docs/lms-audit/_evidence/probes/<file>.php` |

Rules in force: no code, menu or database change before the owner's go; external learning platforms are research only; `live` (db3) is read-only; nothing is committed (a second session has uncommitted files in this tree; commit by explicit path only).
