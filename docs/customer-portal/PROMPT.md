# The working prompt and the owner's decisions

The scope is the task in [_original/TASK-AS-PASTED.md](_original/TASK-AS-PASTED.md). The approved build plan is [PLAN.md](PLAN.md). Progress and resume point: [00-PROGRESS.md](00-PROGRESS.md). API and data contract: [CONTRACT.md](CONTRACT.md).

## Prompt (deeper, same scope; approved 25 Dec 2026)

Build the Customer Portal and implementation tracking in the original task. Add nothing to its scope and drop nothing.

1. **Start from raw material:** live rows and column shapes (read-only, counts only, no personal data in files), the code on each hop from lead to support, the owner's recorded decisions in the repo, and primary standards (NIST SP 800-63B-4, OWASP ASVS 5.0 and API Top 10, WCAG 2.2, NN/g status-tracker research). Summaries, migration files and agent reports are leads to check.
2. **Do what a senior team does unasked:** name the event that makes a customer own a product and record it once; hide everything from customers until published; keep the promised date beside the current one, with the reason and "waiting on you"; write abuse cases before screens; handle contact changes, leavers and merges; fix the defects the portal would expose.
3. **Use named methods:** one source of truth per fact; API contract before parallel work; abuse cases as tests; migrations rehearsed on the live database's version; design with `impeccable` and Anthropic `frontend-design`, review with `web-design-guidelines` and `dataviz` (never Unslop).
4. **Prove it with something other than you or the owner:** the database engine, the repo's guard tests, the compilers, pass/fail isolation tests, portal numbers reconciled with independent SQL, an accessibility scanner. Another agent's review does not count. Say what still needs a real customer.
5. **Decisions:** no separate Support Project; no dependence on department names; existing tickets and FAQ; all of a customer's contacts see quotes and invoices; additive migrations may go to db3 (dry run, one file at a time, no data writes, no menu rows); push to `Milan-2` / `milan1`; no merge, no deploy, no messages to real people.
6. **Work rules:** keep `00-PROGRESS.md` current and resume from it; at most 3 agents at once, one owner per file; minimal testing beyond item 4; never claim production verification. Finish with a short Gujarati (Latin letters) report on the eleven items in the task, with the builder's checks separate from the owner's testing.

## The owner's answers (25 Dec 2026)

First round (chosen options):

- Database: apply the additive migrations to live `db3` too (new tables / empty columns only, dry run first, one file at a time).
- Git: push to `Milan-2` (hp_erp) and `milan1` (g2gv0).
- Billing: every contact of a customer company sees its quotations and invoices.

Second round, on where the support team sees implementations (his words):

> mara mat mujab evu thay ke like jo apde pachu alg support project banavi ye to confuse thay g2g na users to ane task na project managment ma j add kri dai ee to pachi bija department na jetla emplooyes hoi ee loko pan ee project per kaam krta hoi che to ema pan ee loko na task batave to client devlopment na task pan dekhava mandse to , ane organization valu batavi to kai support person task managment na task calender threw ee potama dail crm task add kre ka to koi menager ene assign kre to ee organization ma to kai rite automatic jay ane badhi organi zation kai support j name no rakhe department nu badha na name rakhva na word alg alg hoi etle apde fix pan nthi mari salta have vicharvu pade tu vichar su best rese km k ticket kri ne sub module pn che apdi pase faq ne ee badha alredy support ma pn ej jova nu che apde dhyan thi g2g no user confuse na thay kai dublicate na bane ane aki sales , support thi lai ne task managment dvelopment ni process conected ane process ma chale ane g2g na user na customer ne pn khbr pade k ee loko nu implementetion kya pohchyu che pachi ticket ne ee loko tya thi add kri sake evu badhu hve to tne khbr che but hve research kr ane proper easy to usebut proper kr ane jate j tu decesion lai le su krvu em

What it requires: no second "support project" that confuses users; a customer must never see other departments' or development tasks; a task a support person adds (task calendar) or a manager assigns must reach the right customer organisation with no department-name rule; reuse the existing tickets and FAQ; nothing duplicated; one connected process from sales through support to task management and development; the customer sees how far implementation has reached and raises tickets from there; easy to use; the builder decides.

The decision taken is in [PLAN.md](PLAN.md) under "Tamara mate tunk ma", and was approved with the plan.
