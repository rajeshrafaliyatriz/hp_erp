# W10 Agent Run Log links (track C1, 25 Dec 2026)

Tags: verified = I ran it and read the output.

## What was built
- BE `app/Domain/AgentGateway/AgentPresenter.php::runDetail`: new top-level `organisation` (the entry `organisations()` already builds: `id`, `name`, `href_hint`, `removed`), `null` for a run whose subject is not an `org_account` (an Ask run's subject is a conversation) and for an identity that is not this tenant's. `subject` is untouched. (verified)
- FE `lib/agent/run-links.ts` (new, pure): `stepResult(resultRef, outcome, organisation)` and `organisationOf(run)`; `components/domain/crm/agent-run-detail.tsx` prints each step's result with it (`StepDetail`).
- Mapping: `task_management_calendar_events:*` -> "added a task" + link "Open task" (`<org page>?tab=schedule`); `crm_organization_comments:*` -> "added a note" + "Open comments" (`?tab=comments`); `g2g_org_accounts:N` -> "linked the records as one organisation" + "Open organisation" ONLY when N is the run's own identity; `g2g_agent_runs:*` -> "brief saved" (no link); `rows:N` -> "read N rows" (no link, never "wrote"); an unknown ref says "wrote <ref>" only when the step's outcome was `applied`, otherwise the ref as sent. A link exists only when `href_hint` is a plain path and the organisation is not removed.

## Tests (verified)
- `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Feature/AgentGatewayApiTest.php`: before 18 tests (HEAD), after OK (20 tests, 206 assertions): 3 key-list pins now include `organisation`, 2 new tests.
- Neighbours, all green: AgentProposalQueueTest 13, AgentGatewayTenantSweepTest 10, AgentOrganisationRunCommandTest 7, AskApiTest 17.
- `node --import tsx --test lib/agent/run-result-links.test.tsx`: 15 tests (new). `agent-runs.test.tsx` 26/26 (pin at :245 changed), `run-log-page.test.tsx` 6/6, `org-agent-panel.test.tsx` 53/53.

## Mutation proofs (verified, files restored and `cmp`-identical each time)
- Front end: `w10-mutations-frontend.log` (7 mutations, 7 killed). Back end: `w10-mutations-backend.log` (3 mutations, 3 killed).
