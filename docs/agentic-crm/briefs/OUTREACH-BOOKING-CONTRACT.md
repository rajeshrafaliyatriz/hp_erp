# Outreach: "Book a call" (contract, 31 Dec 2026)

Owner's words (31 Dec 2026): the "Book a 15-minute call" button of the Outreach e-mail must work and be part of our system. The call goes on **one common Outreach calendar**, with a **calendar view on the Outreach tab** (same library as the Social posts and Task calendars: FullCalendar), a **proper design**, **nobody can book the same day** (earliest = the next day), the **time and the working days come from the organisation's HR setup** (some work 9 to 6, some 10 to 7; some Monday to Saturday, some Monday to Sunday), the **call is 15 minutes**, and the **confirmation e-mail goes automatically**.

Three tracks, one contract. BE = back end (hp_erp, one person). FE-A = the public booking page (g2gv0). FE-B = the Outreach "Calls" view (g2gv0). Nobody edits another track's files. Nobody commits (the owner decides when). No agent starts another agent.

## 1. What the visitor and the staff see

```
Outreach e-mail  --button "Book a 15-minute call"-->  https://<front end>/book/<token>      (public, no sign-in)
   page: organisation logo + name, "Hi Meera, pick a time for a 15-minute call", days strip, time grid, a note box, Confirm
   -> booked: details, "Add to calendar", "Change or cancel"          -> the person gets the confirmation e-mail by itself
Outreach tab > Calls (new 4th view after Companies, People, Messages): a FullCalendar month / week / day view of the calls, click one for details and "Cancel call"
```

## 2. Rules (BE enforces; the screens only show what BE offers)

- Slot = 15 minutes. Offered times start every 15 minutes inside the office window of that weekday. **Earliest = tomorrow** in the organisation's time zone (never today). Horizon = 14 calendar days after today. A day that is not a working day, or is an organisation-wide holiday, is not offered.
- Office days and hours = HR: the most common weekly pattern of the organisation's active people (`tbluser` weekday flags and times), the same rule the shift merge used; hours it lacks fall back to the shift master, then to 09:00 to 18:00; no working day anywhere = Monday to Friday. `office.source` says which (`hr` or `default`).
- One call per slot for the whole organisation (the common calendar), one active call per person. Booking again replaces the person's earlier call.
- A call is `booked` or `cancelled`. Times are ISO-8601 with the organisation's offset (`2027-01-04T10:15:00+05:30`).
- Every public failure that is about the link (bad, expired, person gone, unsubscribed) is the SAME answer: HTTP 404, `code: "link_invalid"`, message "This link did not work, or it has ended. Please ask us for a new one."

## 3. Public API (no token, `/api/gtm/booking/...`, throttled; the browser calls it from the front end)

Envelope for all answers: `{ "success": boolean, "message": string, "code": string | null, "data": object | null }`.

`GET /api/gtm/booking/{token}` -> 200 `data`:
```json
{
  "organisation": { "name": "Scholar Clone Pvt. Ltd.", "logo_url": "https://.../logo.jpg" },   // the Organisation Profile's own name and logo; logo_url is a web address OR a data:image/...;base64 picture (embedded when the file is small and readable), or null
  "contact": { "first_name": "Meera" },
  "minutes": 15,
  "timezone": "Asia/Kolkata",
  "timezone_label": "IST (UTC+05:30)",
  "office": { "summary": "Monday to Saturday, 10:00 to 19:00", "source": "hr" },
  "earliest_date": "2027-01-04",
  "days": [
    { "date": "2027-01-04", "weekday": "Monday", "label": "Mon 4 Jan",
      "slots": [ { "start": "2027-01-04T10:00:00+05:30", "label": "10:00" } ] }
  ],
  "booking": null
}
```
`days` holds only days that have at least one free slot, at most 14 calendar days. `booking` is `null` or `{ "id": 12, "status": "booked", "starts_at": "...", "ends_at": "...", "label": "Tuesday 5 January 2027, 10:15 to 10:30 (IST)" }` when this person already has a call.

`POST /api/gtm/booking/{token}/book` body `{ "start": "2027-01-04T10:15:00+05:30", "note": "optional, at most 500 characters" }` -> 201 `data`: `{ "booking": {same shape as above}, "confirmation": "sent" | "skipped" }`. Errors: 409 `code: "slot_taken"` ("That time was just taken. Please choose another."), 422 `code: "slot_unavailable"` (not an offered time), 404 `link_invalid`, 429 `rate_limited`.

`POST /api/gtm/booking/{token}/cancel` (no body) -> 200 `data: { "booking": null }`. 404 `link_invalid` also when there is nothing to cancel.

`GET /api/gtm/booking/{token}/calendar.ics` -> `text/calendar` file of the person's active call (404 `link_invalid` when none).

## 4. Staff API (signed-in, the Outreach rights; `/api/signals/outreach/calls...`, same envelope as the other Outreach calls)

`GET /api/signals/outreach/calls?from=2027-01-01&to=2027-02-01` (dates inclusive, organisation time zone; default = this month) -> `data`:
```json
{
  "calls": [ {
    "id": 12, "status": "booked",
    "starts_at": "2027-01-05T10:15:00+05:30", "ends_at": "2027-01-05T10:30:00+05:30", "minutes": 15,
    "note": "Please call after the exam week",
    "contact": { "id": 172, "name": "Meera Shah", "email": "meera@school.example", "phone": "+91 98xxxxxx", "company": "Green Valley School" },
    "confirmation": "sent", "confirmation_note": null,
    "created_at": "2027-01-02T16:00:00+05:30", "cancelled_at": null, "cancelled_by": null
  } ],
  "office": { "summary": "Monday to Saturday, 10:00 to 19:00", "source": "hr", "timezone": "Asia/Kolkata",
              "business_hours": [ { "days_of_week": [1,2,3,4,5,6], "start_time": "10:00", "end_time": "19:00" } ] },
  "minutes": 15, "earliest_date": "2027-01-04"
}
```
`days_of_week` is FullCalendar's: 0 = Sunday ... 6 = Saturday. `cancelled` calls are included (the screen can grey or hide them).

`POST /api/signals/outreach/calls/{id}/cancel` body `{ "reason": "optional, 200 characters" }` -> 200 `data: { "call": {same shape} }`; the contact gets a short cancellation e-mail with a new booking link. 404 when it is not this organisation's.

## 5. The button in the e-mail

In an Outreach message the writer puts `Book a 15-minute call | {{booking_link}}` on a line of its own. At send time the mailer fills `{{booking_link}}` with that person's own link `<front end>/book/<token>` (the token is signed and expires in 45 days). It counts as the one link the gate allows. The send box offers a small "Booking button" helper that inserts that line.

## 6. Front-end files

FE-A (public page): `app/book/layout.tsx`, `app/book/[token]/page.tsx`, `components/domain/booking/*`, `lib/booking-api.ts`, `lib/booking-paths.ts` (+ tests `lib/booking-*.test.ts(x)`), the one-line additions in `components/portal/portal-boundary.tsx` and the headers in `next.config.mjs` (both copy what `/interview` does).
FE-B (Outreach Calls view): `components/domain/signals/outreach/outreach-calls.tsx` (+ `.css`, parts), `services/signals/outreach-calls.ts`, `lib/signals/outreach-calls-model.ts` (+ tests), the `calls` view in `lib/signals/outreach-model.ts` and in `outreach-page.tsx`, and the "Booking button" helper in the send box.

## 7. As built (31 Dec 2026, night)

- **Public errors.** 404 `link_invalid` for every bad link. 422 `slot_unavailable` = not a time of the office (today, a Sunday, off the 15-minute step, a holiday, beyond 14 days). 409 `slot_taken` = a real time that somebody already has (the page was showing it a moment ago). 429 `rate_limited` from the named limiters `booking-read` (60 a minute) and `booking-write` (12 a minute), in the same `{ success, message, code, data }` envelope.
- **Staff API** answers `{ status: 1, data }` / `{ status: 0, message, code? }` like the rest of the Outreach API; rights: view for the list, edit for cancel (`ModuleGate::signals('/gtm/outreach', ...)`). `503 not_set_up` while the table is missing.
- **The e-mail.** Confirmation: subject "Your call is booked: Tue 5 Jan, 10:15", the date and time in the organisation's zone, the person's phone when we have it, `Add to calendar` and `Change or cancel this call` buttons, an `.ics` attached, the organisation's own design and logo. Cancellation by the staff: "Your call on ... was cancelled", the reason when given, `Choose another time`. The person cancelling is not e-mailed. Both are skipped, with the reason stored, when the organisation's e-mail switch is off, the address is suppressed, no mailbox is set up or the unsubscribe address is not reachable; the call is booked anyway.
- **After a booking:** an inbound `meeting` activity in the CRM (it also stops the rest of a sequence), the person's waiting drafts are cancelled, three audit events (`gtm.outreach.call_booked`, `call_cancelled`, `call_cancel_mail`).
- **Not built (said plainly):** a notification to the staff when a call is booked (it shows on the Calls calendar and in the CRM), a reminder before the call, rescheduling in one step (the person cancels and books again, or books a new time which replaces the old), a choice of who takes the call (one common calendar, one call per slot), Google Calendar sync, a different call length per organisation (15 minutes), and the preview of the write dialog filling `{{booking_link}}` (it shows the raw token).
