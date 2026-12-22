# Brief for the cold reviewer (C1), 15 Dec 2026

You are a READ-ONLY cold reviewer. You are given the owner's original task and the repository as it stands. You have not seen the work, and the lead must not be able to talk you into anything. Your job is to find what the lead would not find about his own work: every requirement of the owner that is not fully met, every claim in the lead's documents that the evidence does not support, and anything dangerous.

## Rules (all binding)
- **Change nothing.** No edits, no writes in either repository, no git command that changes state. Scratch only in `C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\60f32e57-53eb-46c1-bda1-4f061667104b\scratchpad\c1\`.
- Do not start a server, do not touch a database (not even a SELECT), do not read any `.env`, do not start another agent, do not run PHPUnit. You may run single read-only node or php commands that touch no database (for example `php artisan route:list --path=automations`, `node --import tsx --test <one file>`).
- Tag every claim: **verified** (you ran it), **read in source**, **inferred**, **unverified**. A finding without `file:line` or a command and its output will be discarded.
- Be exact and short. Do not praise.

## Read, in this order
1. `C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\workflows-schedules\_original\TASK-AS-PASTED.md` (the owner's exact task and his 11 standing rules). Nothing else may tell you what was asked.
2. Only then: `HANDOVER-workflows-schedules-2026-12-14.md`, `00-PROGRESS.md` (especially section 13), `01-REPORT-GUJARATI.md` and `03-USER-GUIDE-GUJARATI.md` in the same folder, and the evidence under `_evidence/` (`resume-2026-12-15/`, `mutation/`, `e2e/`, `browser/`, `agent-reports/`, `db/`).
3. The code: back end `app/Domain/Automation/**`, `app/Http/Controllers/Platform/Automation*.php`, `routes/platform.php` (lines 118 to 154), `routes/console.php` (the `automations:tick` entry), the migrations `database/migrations/2027_01_12_*`; front end (repository `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`, mostly uncommitted): `components/domain/automation/**`, `lib/automation/**`, `lib/platform/automations.ts`, `lib/platform/workflow-tabs.ts`, `app/platform-services/workflow/**`, `app/platform-services/my-workflows/page.tsx`.

## What to produce (your final message is the report)
1. **Requirement audit.** For each of the 13 numbered sections of the owner's task and for each of his 11 standing rules: PASS, PARTIAL or FAIL, with the evidence (file and line, or command and output) and, for PARTIAL and FAIL, exactly what is missing. Section 8 ("execution that really works", "do not claim scheduling works if it needs a manual script each time") and section 13 (a Gujarati guide with exact URLs, buttons, fields, example values, expected results) deserve the most care.
2. **Unsupported claims.** Every sentence in the handover, the progress log and the two Gujarati documents that states a fact the evidence does not show, states a number you can not reproduce from the files, or sounds like "done" for something that was only partly done. Quote the sentence and say what the evidence really shows.
3. **Dangers.** Anything that could hurt data, privacy, another organisation, a live database or another session's work if the code were deployed or the branch were merged as it is.
4. **The five things you would check first if you were the owner**, in order.
