# Track F (frontend) progress

Started and finished (build, not browser pass) 2026-12-21. Repo: `C:\Users\MILAN\Downloads\g2gv0`, branch milan1. Docs repo: `C:\Users\MILAN\Downloads\hp_erp`.
Tags: [R] read in source, [V] verified (command run), [I] inferred, [U] unverified.

## Deliverables

1. registry.ts [V]: the Talent hiring `platform.onboarding` entry replaced by the new own-route entry (slug `onboarding`, section `setup`, icon `ListChecks`, `decentralizedModules` = the seven slugs, status `live`, phase 3). Only `decentralizedModules` removed from `integration`. `TALENT_ONBOARDING` const removed (unused). `lib/platform/access-links.ts`: the `_OnboardingMatches` check removed with its import (it pinned a registry literal that no longer exists); `TALENT_ONBOARDING_ACCESS_LINK` stays in `lib/gtg-navigation.ts` for talent-dashboard and recruitment-center. `lib/platform/icons.tsx`: `onboarding: ListChecks`.
2. Launcher [V]: `isServiceVisible` extracted to the exported pure `isPlatformServiceVisible(service, access, resolveService)`; `onboarding` has its own case that returns `true`. Another session built on this function while I worked (it added a `help-guide` case and a `helpGuide` flag); my tests cast the access object so a new flag does not break them. `lib/process/launcher-tile.test.ts` (source regexes) still passes.
3. Services and helpers [V]: `services/onboarding-guide/{types,api}.ts`, `lib/onboarding-guide/{normalise,guide,return-memory,fixtures,test-kit}.ts`.
4. Screen [V in jsdom only]: `app/platform-services/onboarding/page.tsx`, `components/domain/onboarding-guide/*`.
5. Return bar [V in jsdom only]: `components/domain/onboarding-guide/return-bar.tsx`, mounted next to `<GroupBanner />` in `gtg-app-shell.tsx` and `gtg-page-shell.tsx` (both were clean in `git status`; one import line and one element line each).
6. Tests [V]: `lib/onboarding-guide/guide.test.ts` 24, `normalise.test.ts` 11, `onboarding-screen.test.tsx` 43, `return-bar.test.tsx` 16 (total 94), `lib/platform/registry-onboarding.test.tsx` 12, `lib/ui-regression/platform-launcher-panel.test.tsx` 19 (one new, fixture now derived from the registry).
7. Lead's correction (CONTRACT section 11) [V]: the tabs group by SCOPE (`org` = Organisation setup, `user` = My start), not by kind. `SCOPE_OF_TAB`, `stepsOfScope`, `tabOfScope`; fixtures `useOrgStep` (kind use, scope org) and `setupUserStep` (kind setup, scope user); a 404 on a step action reads "This step is no longer available to you" and the list is read again.
8. Design ledger [done]: `Docs/platform-services/onboarding/DESIGN-LEDGER.md` (direction written before the first component, audit, nine passes, 19-item checklist, Web Interface Guidelines review, build log).

## Not done

- No real browser render, no axe, no screenshots, no contrast measurement.
- No authenticated run against the real API: the backend on 8070 answers 401 `{"success":false,"message":"An authentication token is required.","data":null,"errors":null}` for overview, journeys, people and seen (so the routes exist and the envelope is the one the client reads), but there is no token this track may mint.
