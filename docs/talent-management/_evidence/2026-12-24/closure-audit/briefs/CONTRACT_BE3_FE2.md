# Contract between BE-3 (hp_erp) and FE-2 (g2gv0), 24 Dec 2026

Both tracks work at the same time and never read each other's files. This page is the only thing they share. If a track finds the contract wrong, it says so in its report and keeps to the contract anyway; the lead settles it.

## C1. Nine-box names (T-B22)
`GET` of the nine-box (`NineBoxController`, `data.employees[]`): every element gets one new key, `name` (string): the person's first and last name from `tbluser`, read with the caller's organisation (`sub_institute_id`) in the join, trimmed, single-spaced. If a person has no usable name the key is `null` (never an empty string, never the id). Nothing else in the payload changes.
FE: `name` is typed in `services/competency/nine-box.ts`; the grid prints `name` when it is a non-empty string and falls back to the current "Employee {id}" text otherwise.

## C2. Calibration shares (T-B25)
The calibration session's `distribution_target` (created and updated through `PerformanceCalibrationController`): when it is present (not null) it must be an object of numbers, EACH between 0 and 100, adding up to exactly 100 (a difference under 0.01 is allowed). Otherwise the answer is HTTP 422 with `message` = `The shares must add up to 100. They add up to {sum}.` (sum with at most two decimals) or `Each share must be a number between 0 and 100.` Null stays allowed (no target). The keys are whatever the screen already sends today (the five rating words); the back end does not invent or rename keys.
FE: the same two rules are checked in the session form BEFORE the request is sent (the same two sentences, the running total shown next to the five boxes), and a 422 from the server is shown with its own `message`.

## C3. Succession (T-B19b)
`MobilitySuccessionController` store (and update, if the controller has one): `successor_user_id` must be a live person (`tbluser.deleted_at IS NULL`) of the caller's organisation, else HTTP 422 `The successor must be a person of your organisation.`; and must not already HOLD the critical role (use the same definition of "holds the job role" that the module already uses for the incumbent, read how `MobilityJobController`/readiness finds incumbents), else HTTP 422 `A person who already holds this role cannot be named as its successor.`. The existing duplicate rule (400) stays.
FE: the successor picker in `mobility-center.tsx` leaves out the people who hold the chosen critical role (it already knows the role and the people's job roles; if the people list carries no job role, say so in the report and rely on the server sentence), and any 422 is shown with the server's own `message`.

## C4. Journeys link an employee (T-B1)
No new route and no new field: `POST /onboarding/journeys` and `PUT /onboarding/journeys/{id}` already accept `employee_id` (BE-2 adds the organisation check and the duplicate check; a 422 carries a plain `message`). FE sends `employee_id` from a new "Employee" picker (people of the organisation, by name) in the New journey sheet and from a "Link employee" action on a journey that has no employee; it shows the server's `message` on a 422.
