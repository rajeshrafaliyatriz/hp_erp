# STEP 7: Centers screen

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 7: Centers screen` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 7 (M) — Centers screen
- **Files:** §8.2 "Centers screen" (all new except the 2 edits). Open `shift-master.tsx` and `services/organization/shifts.ts` first.
- **Do:** copy → rename → fields name, code, address, city, state, pincode, phone, email, manager (employee picker like other screens), status; table columns as the wireframe; delete shows the 409 message from the server.
- **Don't:** add a Next.js route file; add props to the screen; invent new UI primitives (use `DataTable`, `Dialog`, `ConfirmDialog`, `SearchableSelect`).
- **Check (2 min):** open the Centers menu → create Adajan → it appears → edit → delete is refused when it has people.
- **Done when:** create / edit / deactivate / delete work and errors show.
