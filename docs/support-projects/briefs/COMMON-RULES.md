# Common rules for every agent on the Support Projects effort

Read this, then your own brief. These rules come from the owner's `SESSION-RULES.md` and his standing instructions; they are not optional.

## What the effort is (so you can judge relevance)

hp_erp (Laravel API, `c:\Users\MILAN\Downloads\hp_erp`) and g2gv0 (Next.js 16.2.6 / React 19 / Tailwind 4 / shadcn + base-ui + radix, `C:\Users\MILAN\Downloads\g2gv0`) are one ERP. We are adding **Support Projects**: an implementation project for one customer organisation, run by a tenant's support team (whatever that department is called), connected to an existing "main" Task Management project, with tasks and tickets inside it, and a **real interactive Gantt** (drag to move, resize to change duration, saved to the database; also visible in My Tasks, Task Calendar and Task Management). The Gantt must be one reusable component. The full requirement text is in `Docs/support-projects/_original/TASK-AS-PASTED.md`; the sharpened version is `Docs/support-projects/PROMPT.md`. Read `PROMPT.md` first.

Stack facts you may need (verified in `package.json` on 15 Dec 2026): `next 16.2.6`, `react ^19`, `tailwindcss ^4.2`, `@fullcalendar/{core,daygrid,interaction,react,timegrid} ^6.1.21` (free packages only, no timeline plugin), `date-fns ^4.4`, `@xyflow/react ^12`, `@dagrejs/dagre`, `@tanstack/react-table ^9`, `react-day-picker ^9`, `recharts ^3`, `framer-motion ^14`, `gsap`, no Gantt library, no virtualisation library, tests = `node --import tsx --test` + jsdom, no browser-test dependency.

## Boundaries (hard)

1. **Read-only research.** The only file you may create is your own report at the path in your brief. Do not edit, move or delete any other file. Do not run git commands that change anything. Do not run `npm install`, `npm ci`, `npm add` or anything that writes `package.json`, a lockfile or `node_modules` in hp_erp or g2gv0 (`npm view`, `npm search`, `npm pack --dry-run` are fine). If you need to build a throwaway test, do it in a new folder under `D:/dev/sp-scratch/<your-letter>/`, never in the repos.
2. **No database access, no servers, no ports.** Do not read `.env` files or print any secret, token or key.
3. **Do not start other agents.** (Memory note: sub-agents blew the usage limit once.) Do the work yourself with your own tools.
4. **Nothing is sent anywhere**: no email, SMS or message, no form submissions, no sign-ups. Public web pages and public repositories only; do not create accounts.
5. **Other Claude sessions are working in the same repos.** Do not touch their files (uncommitted work in `routes/api.php`, `routes/platform.php`, `LinkedTaskService.php`, `TaskPublisher.php`, `ProcessController.php`, `DepartmentProcess*`, `components/domain/process/`, `lib/process/`, etc.).

## Evidence rules

- Tag **every** claim: `verified` (you read or ran the primary source yourself, say which), `read in source` (you read repo code), `inferred` (your reasoning from facts, say from what), `unverified` (heard, remembered or from a secondary page).
- Primary sources first: LICENSE files, `package.json`, official documentation and help-centre pages, standards text, the project's own repository and issue tracker. Marketing pages and blog "top 10" lists are `unverified` unless the fact is also in a primary source. For every web claim give the URL and the date you accessed it (today is 2026-12-15).
- Quote sparingly (at most 25 words per quote); paraphrase otherwise.
- If you cannot verify something, say so plainly. Do not fill gaps with plausible text. A short honest report beats a long confident one.
- Be economical: aim for at most about 35 tool calls. Stop when the brief is answered.

## Your last message

Reply with: the report path, five lines of summary, and a list of anything you could not verify. Your report is `agent-read` until the lead re-checks two of its claims.
